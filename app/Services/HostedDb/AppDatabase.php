<?php

namespace App\Services\HostedDb;

use App\Models\HostedApp;
use App\Models\HostedAppTable;
use App\Services\HostedDb\Packs\FunctionPack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One hosted app's database: its tables (hosted_app_tables) and their rows
 * (hosted_app_rows, one JSON object per row), with the behaviour a Supabase
 * app relies on: generated keys, column defaults, unique columns, upsert,
 * per-table access rules, and the app's own functions and triggers (its
 * function pack, e.g. SIMPATI's numbering).
 *
 * Every write locks the table's settings row first, so concurrent writes to
 * one table run one after another (no duplicate keys or numbers).
 */
final class AppDatabase
{
    public function __construct(
        public readonly HostedApp $app,
        public readonly ?FunctionPack $pack = null,
    ) {
    }

    public static function for(HostedApp $app): self
    {
        return new self($app, FunctionPack::resolve($app->dbSetting('function_pack')));
    }

    /**
     * Turn the app's database on (or change its pack). The pack's tables are
     * created with its suggested settings; existing tables and data are kept.
     */
    public static function enable(HostedApp $app, ?string $packKey, ?string $roleSource = null): self
    {
        $pack = FunctionPack::resolve($packKey);
        $app->db_enabled = true;
        $app->db_settings = array_merge($app->db_settings ?? [], [
            'function_pack' => $pack?->key(),
            'role_source' => $roleSource ?? $pack?->roleSource(),
        ]);
        $app->save();

        $db = new self($app, $pack);
        foreach (($pack?->tables() ?? []) as $name => $config) {
            if (! $db->findTable($name)) {
                $db->createTable($name, $config);
            }
        }

        return $db;
    }

    /**
     * A write transaction whose reads always see the latest committed rows.
     *
     * MariaDB's default (REPEATABLE READ) freezes a transaction's view at its
     * first read; a writer that then waits for a table lock would compute from
     * that stale view and could hand out a number another writer just took.
     * READ COMMITTED, plus the table lock, makes writers truly take turns.
     * Retried on deadlock.
     */
    public static function transaction(\Closure $callback): mixed
    {
        if (DB::transactionLevel() === 0 && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return DB::transaction($callback, 3);
    }

    public static function validTableName(string $name): bool
    {
        return (bool) preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name);
    }

    /** Current time as the app sees it in timestamps: UTC, microseconds, like Supabase. */
    public static function now(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s.uP');
    }

    // ---- Tables ---------------------------------------------------------------

    public function findTable(string $name): ?HostedAppTable
    {
        return HostedAppTable::where('hosted_app_id', $this->app->id)->where('name', $name)->first();
    }

    public function table(string $name): HostedAppTable
    {
        return $this->findTable($name) ?? throw self::missingTable($name);
    }

    public function createTable(string $name, array $config = []): HostedAppTable
    {
        $table = new HostedAppTable(array_merge([
            'primary_key' => 'id',
            'id_type' => 'bigint',
            'next_id' => 1,
            'unique_keys' => [],
            'defaults' => [],
            'access' => array_fill_keys(HostedAppTable::OPERATIONS, ['auth']),
        ], $config, ['name' => $name]));
        $table->hosted_app_id = $this->app->id;
        $table->save();

        return $table;
    }

    /**
     * Lock a table until the surrounding transaction ends, for functions that
     * read then write (e.g. computing the next number before inserting it).
     */
    public function lockTable(string $name): HostedAppTable
    {
        return $this->lock($name);
    }

    /** The table's settings row, locked until the surrounding transaction ends. */
    private function lock(string $name): HostedAppTable
    {
        return HostedAppTable::where('hosted_app_id', $this->app->id)
            ->where('name', $name)
            ->lockForUpdate()
            ->first() ?? throw self::missingTable($name);
    }

    private static function missingTable(string $name): ApiError
    {
        return new ApiError(404, 'PGRST205', "Could not find the table 'public.{$name}' in the schema cache");
    }

    // ---- Raw rows (no access rules) -----------------------------------------------

    /** All rows of a table, keyed by row key, in insertion order. */
    public function rows(HostedAppTable|string $table): array
    {
        $rows = [];
        foreach ($this->rowQuery(is_string($table) ? $table : $table->name)->orderBy('id')->get(['row_key', 'data']) as $record) {
            $rows[$record->row_key] = Json::decodeRow($record->data);
        }

        return $rows;
    }

    /** One row by its key, or null (also when the table doesn't exist). */
    public function find(string $table, string $key): ?array
    {
        $data = $this->rowQuery($table)->where('row_key', $key)->value('data');

        return $data === null ? null : Json::decodeRow($data);
    }

    public function count(string $table): int
    {
        return $this->rowQuery($table)->count();
    }

    public function keyOf(HostedAppTable $table, array $row): string
    {
        $values = [];
        foreach ($table->keyColumns() as $column) {
            $value = $row[$column] ?? null;
            if ($value === null) {
                throw new ApiError(400, '23502', 'null value in column "' . $column . '" of relation "' . $table->name . '" violates not-null constraint');
            }
            $values[] = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : Json::encode($value));
        }
        $key = count($values) === 1 ? $values[0] : Json::encode($values);
        if (strlen($key) > 191) {
            throw new ApiError(400, '22001', 'Key of a row in "' . $table->name . '" is too long (max 191 characters).');
        }

        return $key;
    }

    private function rowQuery(string $table)
    {
        return DB::table('hosted_app_rows')->where('hosted_app_id', $this->app->id)->where('table_name', $table);
    }

    // ---- Operations (access rules + triggers) -------------------------------------

    /** @return array{0: array, 1: int} the (projected) rows and the count before limit/offset */
    public function select(string $table, Query $query, Caller $caller): array
    {
        $t = $this->table($table);
        $rule = $t->rule('select');
        if (! $caller->mightPass($rule)) {
            return [[], 0]; // like row-level security: no error, just no rows
        }

        $keyColumns = $t->keyColumns();
        $key = count($keyColumns) === 1 ? $query->equalityOn($keyColumns[0]) : null;
        $source = $key !== null ? array_filter([$key => $this->find($table, $key)]) : $this->rows($t);

        $rows = [];
        foreach ($source as $row) {
            if ($query->matches($row) && $caller->passes($rule, $row) && ($this->pack === null || $caller->system || $this->pack->canRead($this, $t, $row, $caller))) {
                $rows[] = $row;
            }
        }
        $query->sort($rows);
        $total = count($rows);
        $rows = array_slice($rows, $query->offset, $query->limit);

        return [array_map(fn ($row) => $query->project($row), $rows), $total];
    }

    /** Insert (or upsert) rows; returns the stored rows. */
    public function insert(string $table, array $rows, Query $query, Prefer $prefer, Caller $caller): array
    {
        return self::transaction(function () use ($table, $rows, $query, $prefer, $caller) {
            $t = $this->lock($table);
            $existing = $this->rows($t);
            $out = [];

            foreach ($rows as $incoming) {
                $row = $incoming;
                // Bulk insert: a listed column missing from this row is NULL, as in PostgREST.
                if ($query->columns !== null && ! $prefer->missingDefault) {
                    foreach ($query->columns as $column) {
                        $row[$column] ??= null;
                    }
                }
                $row = $this->applyDefaults($t, $row, $caller);

                if ($prefer->resolution !== null) {
                    $match = $this->findConflict($existing, $query->onConflict ?: $t->keyColumns(), $row);
                    if ($match !== null) {
                        if ($prefer->resolution === 'merge-duplicates') {
                            [$oldKey, $old] = $match;
                            if (! $caller->passes($t->rule('update'), $old)) {
                                throw ApiError::forbidden($t->name);
                            }
                            $updated = $this->writeUpdate($t, $oldKey, $old, array_merge($old, $incoming), $caller, $existing);
                            if ($updated !== null) {
                                $out[] = $updated;
                            }
                        }
                        continue;
                    }
                }

                $this->pack?->beforeInsert($this, $t, $row, $caller);
                $row = $this->fillKey($t, $row);
                if (! $caller->passes($t->rule('insert'), $row)) {
                    throw ApiError::forbidden($t->name);
                }
                $key = $this->keyOf($t, $row);
                $this->assertUnique($t, $row, $key, $existing, null);
                $this->store($t, $key, $row);
                $existing[$key] = $row;
                $this->pack?->afterInsert($this, $t, $row, $caller);
                $out[] = $row;
            }
            $t->save(); // next_id

            return $out;
        });
    }

    /** Update every matching row the caller may change; returns the new rows. */
    public function update(string $table, Query $query, array $patch, Caller $caller): array
    {
        return self::transaction(function () use ($table, $query, $patch, $caller) {
            $t = $this->lock($table);
            $existing = $this->rows($t);
            $rule = $t->rule('update');
            $out = [];
            foreach ($existing as $key => $old) {
                if (! $query->matches($old) || ! $caller->passes($rule, $old)) {
                    continue; // not visible to this caller: silently untouched, like RLS
                }
                $updated = $this->writeUpdate($t, (string) $key, $old, array_merge($old, $patch), $caller, $existing);
                if ($updated !== null) {
                    $out[] = $updated;
                }
            }
            $t->save();

            return $out;
        });
    }

    /** Delete every matching row the caller may delete; returns the deleted rows. */
    public function delete(string $table, Query $query, Caller $caller): array
    {
        return self::transaction(function () use ($table, $query, $caller) {
            $t = $this->lock($table);
            $rule = $t->rule('delete');
            $out = [];
            foreach ($this->rows($t) as $key => $row) {
                if (! $query->matches($row) || ! $caller->passes($rule, $row)) {
                    continue;
                }
                if ($this->pack && ! $this->pack->beforeDelete($this, $t, $row, $caller)) {
                    continue;
                }
                $this->rowQuery($t->name)->where('row_key', (string) $key)->delete();
                $this->pack?->afterDelete($this, $t, $row, $caller);
                $out[] = $row;
            }

            return $out;
        });
    }

    /** Call one of the app's server functions (its function pack). */
    public function rpc(string $name, array $args, Caller $caller): mixed
    {
        if (! $this->pack || ! $this->pack->has($name)) {
            throw new ApiError(404, 'PGRST202', "Could not find the function public.{$name} in the schema cache");
        }

        return self::transaction(fn () => $this->pack->call($name, $args, $caller, $this));
    }

    // ---- Internals ---------------------------------------------------------------------

    private function applyDefaults(HostedAppTable $t, array $row, Caller $caller): array
    {
        foreach (($t->defaults ?? []) as $column => $spec) {
            if (! array_key_exists($column, $row)) {
                $row[$column] = self::defaultValue($spec, $caller);
            }
        }

        return $row;
    }

    /** now(), today(), auth.uid(), auth.email(), uuid(), or a literal value. */
    public static function defaultValue(mixed $spec, Caller $caller): mixed
    {
        if (! is_string($spec)) {
            return $spec;
        }

        return match ($spec) {
            'now()' => self::now(),
            'today()' => now('Asia/Jakarta')->toDateString(),
            'auth.uid()' => $caller->uid(),
            'auth.email()' => $caller->user?->email,
            'uuid()' => (string) Str::uuid(),
            default => $spec,
        };
    }

    /** Fill a missing single-column key (counter or uuid) and keep the counter ahead of given ids. */
    private function fillKey(HostedAppTable $t, array $row): array
    {
        $columns = $t->keyColumns();
        if (count($columns) === 1) {
            $column = $columns[0];
            $value = $row[$column] ?? null;
            if ($value === null && $t->id_type === 'bigint') {
                $row[$column] = $t->next_id;
                $t->next_id++;
            } elseif ($value === null && $t->id_type === 'uuid') {
                $row[$column] = (string) Str::uuid();
            } elseif ($t->id_type === 'bigint' && is_numeric($value) && (int) $value >= $t->next_id) {
                $t->next_id = (int) $value + 1;
            }
        }

        return $row;
    }

    private function writeUpdate(HostedAppTable $t, string $oldKey, array $old, array $new, Caller $caller, array &$existing): ?array
    {
        if ($this->pack && ! $this->pack->beforeUpdate($this, $t, $old, $new, $caller)) {
            return null;
        }
        if (! $caller->passes($t->rule('update'), $new)) {
            throw ApiError::forbidden($t->name); // e.g. handing your row to someone else
        }
        $new = $this->fillKey($t, $new);
        $key = $this->keyOf($t, $new);
        $this->assertUnique($t, $new, $key, $existing, $oldKey);
        $this->store($t, $key, $new, $oldKey);
        unset($existing[$oldKey]);
        $existing[$key] = $new;
        $this->pack?->afterUpdate($this, $t, $old, $new, $caller);

        return $new;
    }

    /** @return array{0: string, 1: array}|null the existing row whose $columns equal $row's */
    private function findConflict(array $existing, array $columns, array $row): ?array
    {
        foreach ($existing as $key => $other) {
            $same = true;
            foreach ($columns as $column) {
                if (! Value::same($row[$column] ?? null, $other[$column] ?? null)) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return [(string) $key, $other];
            }
        }

        return null;
    }

    private function assertUnique(HostedAppTable $t, array $row, string $key, array $existing, ?string $ignoreKey): void
    {
        if ($key !== $ignoreKey && array_key_exists($key, $existing)) {
            throw self::duplicate($t, $t->keyColumns(), $row);
        }
        foreach (($t->unique_keys ?? []) as $columns) {
            $columns = (array) $columns;
            foreach ($existing as $otherKey => $other) {
                if ((string) $otherKey === $ignoreKey || (string) $otherKey === $key) {
                    continue;
                }
                if ($this->findConflict([$otherKey => $other], $columns, $row) !== null) {
                    throw self::duplicate($t, $columns, $row);
                }
            }
        }
    }

    private static function duplicate(HostedAppTable $t, array $columns, array $row): ApiError
    {
        $values = array_map(fn ($c) => is_scalar($row[$c] ?? null) ? (string) $row[$c] : Json::encode($row[$c] ?? null), $columns);

        return new ApiError(
            409,
            '23505',
            'duplicate key value violates unique constraint "' . $t->name . '_' . implode('_', $columns) . '_key"',
            'Key (' . implode(', ', $columns) . ')=(' . implode(', ', $values) . ') already exists.'
        );
    }

    private function store(HostedAppTable $t, string $key, array $row, ?string $oldKey = null): void
    {
        $now = now();
        if ($oldKey === null) {
            DB::table('hosted_app_rows')->insert([
                'hosted_app_id' => $this->app->id,
                'table_name' => $t->name,
                'row_key' => $key,
                'data' => Json::encodeRow($row),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return;
        }
        $this->rowQuery($t->name)->where('row_key', $oldKey)->update([
            'row_key' => $key,
            'data' => Json::encodeRow($row),
            'updated_at' => $now,
        ]);
    }
}
