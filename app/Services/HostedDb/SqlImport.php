<?php

namespace App\Services\HostedDb;

use App\Models\HostedApp;
use App\Models\HostedAppFile;
use App\Models\HostedAppRefreshToken;
use App\Models\HostedAppTable;
use App\Models\HostedAppUser;
use App\Models\User;
use App\Services\HostedDb\Packs\FunctionPack;
use App\Services\HostedDb\Sql\PgPolicy;
use App\Services\HostedDb\Sql\PgScript;
use App\Services\HostedDb\Sql\PgSpecial;
use App\Services\HostedDb\Sql\PgValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Import a PostgreSQL file from Supabase into an app's database: an install
 * script (tables, keys, defaults, RLS policies, starter rows) and/or data
 * (INSERT … VALUES, COPY … FROM stdin, auth.users accounts).
 *
 *  merge    like running the file in Supabase's SQL editor: tables and their
 *           rules are set from the file, its rows are added; a row whose key
 *           already exists is replaced, unless the file says ON CONFLICT DO
 *           NOTHING (… DO UPDATE changes only the listed columns). Other data
 *           stays.
 *  replace  the app's database becomes exactly the file.
 *  upgrade  for a new version of a running app: tables and their rules
 *           follow the file, rows and accounts that don't exist yet are
 *           added, and nothing that exists is changed (whatever the file's
 *           ON CONFLICT says). Production data stays exactly as it is.
 *
 * An automatic copy of the current data is saved first. Functions and
 * triggers are not run (they are SQL); the report lists which ones the app's
 * function pack covers.
 */
final class SqlImport
{
    public const MODES = ['merge', 'replace', 'upgrade'];

    private array $notes = [];

    private array $tableReport = [];

    /** @var array<string, array{table: HostedAppTable, rows: array<string, array>}> */
    private array $state = [];

    private function __construct(
        private readonly HostedApp $app,
        private readonly PgScript $script,
        private readonly string $mode,
    ) {
    }

    /** @param bool $saveCopy false when the caller already saved a copy of the data just before */
    public static function run(HostedApp $app, string $sql, string $mode, ?User $by, bool $saveCopy = true): array
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Cara impor tidak dikenal.');
        }
        $script = self::parse($sql);
        $import = new self($app, $script, $mode);
        $plans = $import->plan();
        if ($saveCopy) {
            DataTransfer::snapshot($app, 'before_import', null, $by, skipIfEmpty: true);
        }

        // One attempt only: apply() builds its state in memory as it goes.
        return DB::transaction(fn () => $import->apply($plans));
    }

    /** The script, or an error saying why the file can't be used. */
    public static function parse(string $sql): PgScript
    {
        if (! PgScript::looksLikeSql($sql)) {
            throw new InvalidArgumentException('Isi file bukan SQL (tidak ada CREATE TABLE, INSERT, COPY, atau CREATE POLICY).');
        }
        $script = PgScript::parse($sql);
        if (! $script->tables && ! $script->ops && ! $script->users && ! $script->policies) {
            throw new InvalidArgumentException('File SQL tidak berisi tabel, aturan akses, atau data yang bisa dipakai.');
        }

        return $script;
    }

    /** An uploaded .sql or .sql.gz as text. */
    public static function readUpload(\Illuminate\Http\UploadedFile $file): string
    {
        $contents = (string) $file->get();
        if (str_starts_with($contents, "\x1f\x8b")) {
            $contents = @gzdecode($contents);
            if ($contents === false) {
                throw new InvalidArgumentException('File .gz rusak atau tidak bisa dibuka.');
            }
        }

        return $contents;
    }

    /** Keep the report with the app (Database page, "Hasil impor file SQL"), not in the session. */
    public static function remember(HostedApp $app, array $report, string $file, ?User $by): void
    {
        $app->refresh();
        $app->update(['db_settings' => array_merge($app->db_settings ?? [], ['last_import' => $report + [
            'file' => mb_strimwidth($file, 0, 120, '…'),
            'at' => now()->toIso8601String(),
            'by' => trim(preg_replace('/,.*$/', '', (string) $by?->name)),
        ]])]);
    }

    /** Rows added and updated, over all tables. */
    public static function rowsWritten(array $report): int
    {
        return array_sum(array_column($report['tables'], 'added')) + array_sum(array_column($report['tables'], 'updated'));
    }

    // ---- Plan: table settings from the file ------------------------------------------------

    /** @return array<string, array> table => settings (only for tables the file defines) */
    private function plan(): array
    {
        [$roleFunctions, $roleSource] = $this->roles();
        $plans = [];
        foreach ($this->script->tables as $name => $table) {
            if (! $table['defined'] && ! isset($this->script->policies[$name])) {
                continue;
            }
            if (! AppDatabase::validTableName($name)) {
                $this->notes[] = 'Tabel "' . $name . '" dilewati: nama tabel hanya boleh huruf kecil, angka, dan garis bawah.';
                continue;
            }
            $config = [];
            if ($table['defined']) {
                $config = $this->keySettings($name, $table);
                foreach ($table['unique_ci'] as $columns) {
                    $this->notes[] = 'Tabel "' . $name . '": kolom unik ' . $columns . ' di Supabase tidak membedakan huruf besar/kecil; di sini dibandingkan persis.';
                }
            }
            // Rules change only when the file says something about them: RLS
            // turned on/off, or policies (which mean RLS is on, perhaps turned on
            // by an earlier script). A table the file merely (re)creates keeps
            // its rules, as "create table if not exists" does in Postgres.
            $rls = $table['rls'] ?? (isset($this->script->policies[$name]) ? true : null);
            if ($rls !== null) {
                $access = PgPolicy::access($this->script->policies[$name] ?? [], $rls, $roleFunctions, $roleSource);
                $config['access'] = $access['access'];
                foreach ($access['notes'] as $note) {
                    $this->notes[] = 'Tabel "' . $name . '": ' . $note;
                }
                // A condition the translator can't read: the app's function pack
                // re-implements that policy (its rule plus checks in its triggers).
                $pack = FunctionPack::resolve($this->app->dbSetting('function_pack'));
                $packRules = $pack?->tables()[$name]['access'] ?? [];
                foreach ($access['unknown'] as $op => $notes) {
                    if (array_key_exists($op, $packRules)) {
                        $config['access'][$op] = $packRules[$op];
                        $this->notes[] = 'Tabel "' . $name . '": aturan ' . strtoupper($op) . ' memakai aturan paket ' . $pack->label()
                            . ' (' . HostedAppTable::describeRule($packRules[$op]) . '), karena syarat kebijakannya di SQL tidak bisa dibaca langsung.';
                    } else {
                        array_push($this->notes, ...array_map(fn ($note) => 'Tabel "' . $name . '": ' . $note, $notes));
                    }
                }
            }
            $plans[$name] = $config;
        }

        return $plans;
    }

    /** primary_key, id_type, unique_keys, defaults from a CREATE TABLE. */
    private function keySettings(string $name, array $table): array
    {
        $columns = $table['columns'];
        $pk = $table['pk'];
        if (! $pk) {
            $pk = [isset($columns['id']) ? 'id' : (string) array_key_first($columns)];
            $this->notes[] = 'Tabel "' . $name . '" tidak punya primary key di file; kolom "' . $pk[0] . '" dipakai sebagai kunci.';
        }

        $idType = 'manual';
        if (count($pk) === 1 && isset($columns[$pk[0]])) {
            $column = $columns[$pk[0]];
            $default = self::compact($column['default'] ?? []);
            if ($column['identity'] || str_starts_with($default, 'nextval(')) {
                $idType = 'bigint';
            } elseif (preg_match('/^(gen_random_uuid|(extensions\.)?uuid_generate_v4)\(\)$/', $default)) {
                $idType = 'uuid';
            }
        }

        $defaults = [];
        foreach ($columns as $column => $spec) {
            if ($spec['default'] === null || (count($pk) === 1 && $column === $pk[0] && $idType !== 'manual')) {
                continue;
            }
            $value = self::defaultSpec($spec['default'], $spec['type']);
            if ($value === PgSpecial::Unknown) {
                $this->notes[] = 'Tabel "' . $name . '", kolom "' . $column . '": nilai bawaan ' . PgScript::preview($spec['default'], 10) . ' tidak bisa dipakai; isi dari aplikasi.';
            } elseif ($value !== null) {
                $defaults[$column] = $value;
            }
        }

        $unique = [];
        foreach ($table['unique'] as $set) {
            if ($set !== $pk && ! in_array($set, $unique, true)) {
                $unique[] = $set;
            }
        }

        return ['primary_key' => implode(',', $pk), 'id_type' => $idType, 'unique_keys' => $unique, 'defaults' => $defaults];
    }

    /** A column default as RENTAK stores it: now(), today(), auth.uid(), auth.email(), uuid(), a literal, or null (none). */
    private static function defaultSpec(array $tokens, string $type): mixed
    {
        $value = PgValue::fromTokens($tokens);
        if ($value instanceof PgSpecial) {
            if ($value !== PgSpecial::Unknown && $value !== PgSpecial::Default) {
                return $value->value;
            }
            $text = self::compact($tokens);

            return match (true) {
                (bool) preg_match('/^\(*(select)?auth\.uid\(\)\)*$/', $text) => 'auth.uid()',
                (bool) preg_match('/^\(*(select)?auth\.email\(\)\)*$|^\(*auth\.jwt\(\)->>\'email\'\)*$/', $text) => 'auth.email()',
                (bool) preg_match('/^\(*now\(\)(attimezone\'[^\']*\')?\)*::date\)*$|^current_date$/', $text) => 'today()',
                (bool) preg_match('/^\(*now\(\)(attimezone\'[^\']*\')?\)*$|^timezone\(\'[^\']*\',now\(\)\)$/', $text) => 'now()',
                str_starts_with($text, 'nextval(') => null,
                default => PgSpecial::Unknown,
            };
        }

        return $value === null ? null : PgValue::convert($value, $type);
    }

    /** Tokens as one lower-case string without spaces, strings quoted: auth.uid(), now()attimezone'asia/jakarta'. */
    private static function compact(array $tokens): string
    {
        return strtolower(implode('', array_map(fn ($t) => $t[0] === 'str' ? "'" . $t[1] . "'" : $t[1], $tokens)));
    }

    /**
     * Functions that return the caller's role (like SIMPATI's peran()), and
     * where roles are kept: the app's role source setting, else what such a
     * function reads, else profiles.role when that table has a role column.
     *
     * @return array{0: string[], 1: ?array{0: string, 1: string}}
     */
    private function roles(): array
    {
        $functions = [];
        $detected = null;
        foreach ($this->script->functions as $name => $function) {
            if (preg_match('/\bselect\s+(?:[a-z_]+\.)?([a-z_][a-z0-9_]*)\s+from\s+(?:public\.)?([a-z_][a-z0-9_]*)(?:\s+(?:as\s+)?[a-z_]+)?\s+where\s+(?:[a-z_]+\.)?id\s*=\s*\(?\s*(?:select\s+)?auth\.uid\(\)/i', $function['body'], $m)
                && preg_match('/role|peran|level/i', $m[1])) {
                $functions[] = $name;
                $detected ??= [strtolower($m[2]), strtolower($m[1])];
            }
        }
        $setting = (string) $this->app->dbSetting('role_source');
        $source = str_contains($setting, '.') ? explode('.', $setting, 2) : $detected;
        if ($source === null && isset($this->script->tables['profiles']['columns']['role'])) {
            $source = ['profiles', 'role'];
        }

        return [$functions, $source];
    }

    // ---- Apply ----------------------------------------------------------------------------

    private function apply(array $plans): array
    {
        $appId = $this->app->id;
        if ($this->mode === 'replace') {
            DB::table('hosted_app_rows')->where('hosted_app_id', $appId)->delete();
            HostedAppTable::where('hosted_app_id', $appId)->delete();
        }

        foreach ($plans as $name => $config) {
            $this->settle($name, $config);
        }
        foreach ($this->script->ops as $op) {
            $this->writeRow($op);
        }
        $this->bumpCounters();
        foreach ($this->state as $name => $entry) {
            $entry['table']->save();
            DB::table('hosted_app_rows')->where('hosted_app_id', $appId)->where('table_name', $name)->delete();
            $now = now();
            foreach (array_chunk($entry['rows'], 300, true) as $chunk) {
                $insert = [];
                foreach ($chunk as $key => $row) {
                    $insert[] = ['hosted_app_id' => $appId, 'table_name' => $name, 'row_key' => (string) $key, 'data' => Json::encodeRow($row), 'created_at' => $now, 'updated_at' => $now];
                }
                DB::table('hosted_app_rows')->insert($insert);
            }
        }
        $users = $this->writeUsers();

        [, $roleSource] = $this->roles();
        if ($roleSource && ! $this->app->dbSetting('role_source') && isset($this->state[$roleSource[0]])) {
            $this->app->db_settings = array_merge($this->app->db_settings ?? [], ['role_source' => implode('.', $roleSource)]);
            $this->app->save();
        }
        // Data changes of the script that only the app's pack can make (UPDATE … is not run here).
        $pack = FunctionPack::resolve($this->app->dbSetting('function_pack'));
        array_push($this->notes, ...($pack?->afterSqlImport(AppDatabase::for($this->app)) ?? []));

        return [
            'mode' => $this->mode,
            'statements' => $this->script->statements,
            'tables' => $this->tableReport,
            'users' => $users,
            'functions' => $this->functionReport(),
            'skipped' => $this->script->skipped,
            'notes' => array_values(array_unique(array_merge($this->notes, $this->script->warnings, $this->usageNotes()))),
        ];
    }

    /** Load (or create) a table into $state, with the file's settings applied. */
    private function settle(string $name, array $config = []): void
    {
        if (isset($this->state[$name])) {
            return;
        }
        $table = HostedAppTable::where('hosted_app_id', $this->app->id)->where('name', $name)->first();
        $isNew = $table === null;
        if ($isNew) {
            $preset = FunctionPack::resolve($this->app->dbSetting('function_pack'))?->tables()[$name] ?? [];
            if (! $config && ! $preset) {
                // Data only (no CREATE TABLE in the file): key guessed from the rows, as for JSON imports.
                $preset = DataTransfer::guess(array_column(array_filter($this->script->ops, fn ($op) => $op['table'] === $name), 'row'));
            }
            if (! isset($config['access']) && ! isset($preset['access'])) {
                $this->notes[] = 'Tabel "' . $name . '": file tidak mengatur RLS; aksesnya diatur "Login" (cek di halaman tabel).';
            }
            $table = new HostedAppTable(array_merge([
                'primary_key' => 'id', 'id_type' => 'bigint', 'next_id' => 1, 'unique_keys' => [], 'defaults' => [],
                'access' => array_fill_keys(HostedAppTable::OPERATIONS, ['auth']),
            ], $preset, ['name' => $name]));
            $table->hosted_app_id = $this->app->id;
        }

        $db = new AppDatabase($this->app);
        $rows = $isNew ? [] : $db->rows($table);
        $oldKey = $table->primary_key;
        $table->fill(array_intersect_key($config, array_flip(['primary_key', 'id_type', 'unique_keys', 'defaults', 'access'])));

        if (! $isNew && $rows && $table->primary_key !== $oldKey) {
            $rekeyed = [];
            foreach ($rows as $row) {
                try {
                    $key = $db->keyOf($table, $row);
                } catch (ApiError) {
                    throw new InvalidArgumentException('Tabel "' . $name . '": kunci di file (' . $table->primary_key . ') kosong pada data yang sudah ada. Impor dibatalkan.');
                }
                if (isset($rekeyed[$key])) {
                    throw new InvalidArgumentException('Tabel "' . $name . '": kunci di file (' . $table->primary_key . ') tidak unik pada data yang sudah ada. Impor dibatalkan.');
                }
                $rekeyed[$key] = $row;
            }
            $rows = $rekeyed;
        }

        $this->state[$name] = ['table' => $table, 'rows' => $rows];
        $this->tableReport[$name] = ['status' => $isNew ? 'baru' : ($config ? 'diperbarui' : 'tetap'), 'rules' => isset($config['access']), 'added' => 0, 'updated' => 0, 'skipped' => 0];
    }

    private function writeRow(array $op): void
    {
        $name = $op['table'];
        if (! AppDatabase::validTableName($name)) {
            return;
        }
        if ($op['guard'] && $this->exists($op['guard'])) {
            $this->settle($name);
            $this->tableReport[$name]['skipped']++;

            return;
        }
        $this->settle($name);
        $entry = &$this->state[$name];
        $table = $entry['table'];
        $system = Caller::system();

        $row = $op['row'];
        foreach ($row as $column => $value) {
            if ($value instanceof PgSpecial) {
                $row[$column] = AppDatabase::defaultValue($value->value, $system);
            }
        }
        foreach (($table->defaults ?? []) as $column => $spec) {
            if (! array_key_exists($column, $row)) {
                $row[$column] = AppDatabase::defaultValue($spec, $system);
            }
        }
        $columns = $table->keyColumns();
        if (count($columns) === 1 && ($row[$columns[0]] ?? null) === null) {
            if ($table->id_type === 'bigint') {
                $row[$columns[0]] = $table->next_id++;
            } elseif ($table->id_type === 'uuid') {
                $row[$columns[0]] = (string) Str::uuid();
            }
        }
        try {
            $key = (new AppDatabase($this->app))->keyOf($table, $row);
        } catch (ApiError) {
            $this->notes[] = 'Tabel "' . $name . '": satu baris tanpa nilai kunci (' . $table->primary_key . ') dilewati.';
            $this->tableReport[$name]['skipped']++;

            return;
        }
        $this->bump($table, $row);

        $conflict = isset($entry['rows'][$key]) ? $key : $this->uniqueClash($table, $entry['rows'], $row);
        if ($conflict === null) {
            $entry['rows'][$key] = $row;
            $this->tableReport[$name]['added']++;
        } elseif ($this->mode === 'upgrade' || $op['conflict']['action'] === 'nothing') {
            // upgrade: a row that already exists is production data; never touched.
            $this->tableReport[$name]['skipped']++;
        } elseif ($op['conflict']['action'] === 'update') {
            foreach ($op['conflict']['set'] as $column) {
                if (array_key_exists($column, $row)) {
                    $entry['rows'][$conflict][$column] = $row[$column];
                }
            }
            $this->tableReport[$name]['updated']++;
        } elseif ($conflict === $key) {
            $entry['rows'][$key] = $row;
            $this->tableReport[$name]['updated']++;
        } else {
            $this->notes[] = 'Tabel "' . $name . '": baris dengan kunci ' . $key . ' bentrok dengan baris lain pada kolom unik; dilewati.';
            $this->tableReport[$name]['skipped']++;
        }
        unset($entry);
    }

    /** Key of an existing row with the same values in one of the table's unique column sets. */
    private function uniqueClash(HostedAppTable $table, array $rows, array $row): ?string
    {
        foreach (($table->unique_keys ?? []) as $columns) {
            $columns = (array) $columns;
            if (in_array(null, array_map(fn ($c) => $row[$c] ?? null, $columns), true)) {
                continue; // NULLs never clash, as in Postgres
            }
            foreach ($rows as $key => $other) {
                $same = true;
                foreach ($columns as $column) {
                    if (! Value::same($row[$column] ?? null, $other[$column] ?? null)) {
                        $same = false;
                        break;
                    }
                }
                if ($same) {
                    return (string) $key;
                }
            }
        }

        return null;
    }

    /** Whether a guard's row (e.g. pengaturan where kunci = 'tim_awal') exists at this point. */
    private function exists(array $guard): bool
    {
        if (! isset($this->state[$guard['table']])) {
            if (! AppDatabase::validTableName($guard['table'])) {
                return false;
            }
            $this->settle($guard['table']);
        }
        foreach ($this->state[$guard['table']]['rows'] as $row) {
            if ((string) ($row[$guard['column']] ?? '') === $guard['value']) {
                return true;
            }
        }

        return false;
    }

    private function bump(HostedAppTable $table, array $row): void
    {
        $columns = $table->keyColumns();
        if ($table->id_type === 'bigint' && count($columns) === 1 && is_numeric($row[$columns[0]] ?? null)) {
            $table->next_id = max((int) $table->next_id, (int) $row[$columns[0]] + 1);
        }
    }

    /** setval(…) in a dump: serial counters continue where Supabase was. */
    private function bumpCounters(): void
    {
        foreach ($this->script->sequences as $sequence => $next) {
            [$table] = $this->script->sequenceOwners[$sequence] ?? [null];
            if ($table === null) {
                foreach (array_keys($this->state) as $name) {
                    if (str_starts_with($sequence, $name . '_') && str_ends_with($sequence, '_seq')) {
                        $table = $name;
                    }
                }
            }
            if ($table !== null && isset($this->state[$table]) && $this->state[$table]['table']->id_type === 'bigint') {
                $t = $this->state[$table]['table'];
                $t->next_id = max((int) $t->next_id, $next);
            }
        }
    }

    /** Accounts from auth.users, with their password hashes (so old passwords keep working). */
    private function writeUsers(): ?array
    {
        if (! $this->script->users) {
            return null;
        }
        $appId = $this->app->id;
        $report = ['added' => 0, 'updated' => 0, 'skipped' => 0];
        if ($this->mode === 'replace') {
            HostedAppRefreshToken::where('hosted_app_id', $appId)->delete();
            HostedAppUser::where('hosted_app_id', $appId)->delete();
        }
        [, $roleSource] = $this->roles();
        $profiles = $roleSource ? ($this->state[$roleSource[0]]['rows'] ?? (new AppDatabase($this->app))->rows($roleSource[0])) : [];

        foreach ($this->script->users as $u) {
            $uid = (string) ($u['id'] ?? '');
            $email = mb_strtolower(trim((string) ($u['email'] ?? '')));
            if (! empty($u['deleted_at']) || ! empty($u['is_anonymous']) || $uid === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $report['skipped']++;
                continue;
            }
            $user = HostedAppUser::where('hosted_app_id', $appId)->where('uid', $uid)->first();
            if ($user && $this->mode === 'upgrade') {
                $report['skipped']++; // an existing account (and its password) stays as it is

                continue;
            }
            $clash = HostedAppUser::where('hosted_app_id', $appId)->where('email', $email)->where('uid', '!=', $uid)->exists();
            if ($clash) {
                $this->notes[] = 'Akun ' . $email . ' dilewati: email itu sudah dipakai akun lain di aplikasi ini.';
                $report['skipped']++;
                continue;
            }
            $report[$user ? 'updated' : 'added']++;
            $user ??= new HostedAppUser(['uid' => $uid]);
            $user->hosted_app_id = $appId;
            $user->email = $email;
            $user->password = ($u['encrypted_password'] ?? null) ?: null;
            $meta = $u['raw_user_meta_data'] ?? null;
            $user->user_metadata = $meta === null ? [] : (array) Json::plain($meta);
            $profile = $profiles[$uid] ?? null;
            if ($roleSource && isset($profile[$roleSource[1]])) {
                $user->role = (string) $profile[$roleSource[1]];
            }
            if (! empty($u['last_sign_in_at'])) {
                $user->last_sign_in_at = now()->parse($u['last_sign_in_at']);
            }
            if (! empty($u['created_at']) && ! $user->exists) {
                $user->created_at = now()->parse($u['created_at']);
            }
            $user->save();
        }

        return $report;
    }

    /** Which of the file's functions and triggers the app's function pack covers. */
    private function functionReport(): array
    {
        $pack = FunctionPack::resolve($this->app->dbSetting('function_pack'));
        $covered = $pack?->emulates() ?? [];
        [$roleFunctions] = $this->roles();
        $handled = [];
        $missing = [];
        foreach (array_keys($this->script->functions) as $name) {
            if (in_array($name, $covered, true) || in_array($name, $roleFunctions, true)) {
                $handled[] = $name;
            } else {
                $missing[] = $name;
            }
        }
        $suggest = null;
        if (! $pack && $missing) {
            foreach ((array) config('hosted_apps.function_packs', []) as $class) {
                $candidate = new $class();
                if (count(array_intersect($missing, $candidate->emulates())) * 2 >= count($missing)) {
                    $suggest = $candidate->label();
                }
            }
        }

        return ['pack' => $pack?->label(), 'handled' => $handled, 'missing' => $missing, 'suggest' => $suggest];
    }

    /**
     * Writes the app's own code makes that the imported rules allow nobody
     * (e.g. .from('pengaturan').insert(…) when the table has no INSERT policy).
     */
    private function usageNotes(): array
    {
        $notes = [];
        $code = '';
        foreach ($this->app->files()->select(HostedAppFile::META_COLUMNS)->get() as $file) {
            if (HostedAppFile::mayHoldDatabaseAddress($file->path)) {
                $code .= base64_decode((string) HostedAppFile::whereKey($file->id)->value('content'));
            }
        }
        preg_match_all('/\.from\(\s*[\'"]([a-z_][a-z0-9_]*)[\'"]\s*\)\s*\.(insert|update|upsert|delete)\(/', $code, $matches, PREG_SET_ORDER);
        $seen = [];
        foreach ($matches as [, $table, $call]) {
            if (! isset($this->state[$table]) || ! ($this->tableReport[$table]['rules'] ?? false)) {
                continue;
            }
            foreach ($call === 'upsert' ? ['insert', 'update'] : [$call] as $op) {
                if ($this->state[$table]['table']->rule($op) === [] && ! isset($seen["$table.$op"])) {
                    $seen["$table.$op"] = true;
                    $notes[] = 'Aplikasi memanggil ' . strtoupper($op) . ' pada tabel "' . $table . '", tetapi aturan dari file SQL tidak mengizinkan siapa pun (di Supabase pun akan ditolak). Tanyakan pembuat aplikasi, atau atur di halaman tabel.';
                }
            }
        }

        return $notes;
    }
}
