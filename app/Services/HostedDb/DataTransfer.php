<?php

namespace App\Services\HostedDb;

use App\Models\HostedApp;
use App\Models\HostedAppRefreshToken;
use App\Models\HostedAppRow;
use App\Models\HostedAppSnapshot;
use App\Models\HostedAppTable;
use App\Models\HostedAppUser;
use App\Models\User;
use App\Services\HostedDb\Packs\FunctionPack;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * Moving an app's whole database in and out: download, import (from a
 * RENTAK export or from Supabase), saved copies ("Simpan Data Prod") and
 * restoring them, and copying another app's data (to test a new version
 * on a copy of production).
 *
 * Every replace first saves an automatic copy of what is there, so nothing
 * is lost by importing or restoring the wrong file.
 */
final class DataTransfer
{
    public const FORMAT = 'rentak-app-db';

    /** SQL to run in Supabase's SQL editor; its single result cell is the import file. */
    public const SUPABASE_EXPORT_SQL = <<<'SQL'
create or replace function pg_temp.rentak_rows(t text) returns json language plpgsql as $$
declare r json;
begin
  execute format('select coalesce(json_agg(x), ''[]''::json) from public.%I x', t) into r;
  return r;
end $$;

select json_build_object(
  'source', 'supabase',
  'exported_at', now(),
  'tables', (select json_object_agg(c.relname, pg_temp.rentak_rows(c.relname::text))
             from pg_class c join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = 'public' and c.relkind in ('r', 'p')),
  'users', (select coalesce(json_agg(json_build_object(
              'id', u.id, 'email', u.email, 'encrypted_password', u.encrypted_password,
              'created_at', u.created_at, 'last_sign_in_at', u.last_sign_in_at,
              'user_metadata', u.raw_user_meta_data)), '[]'::json)
            from auth.users u)
)::text as rentak_export;
SQL;

    // ---- Export ----------------------------------------------------------------------

    /** The app's whole database (tables with their settings and rows, accounts, settings). */
    public static function export(HostedApp $app): array
    {
        $db = AppDatabase::for($app);
        $tables = [];
        foreach ($app->dbTables()->orderBy('name')->get() as $table) {
            $tables[$table->name] = [
                'primary_key' => $table->primary_key,
                'id_type' => $table->id_type,
                'next_id' => $table->next_id,
                'unique_keys' => $table->unique_keys ?? [],
                'defaults' => (object) ($table->defaults ?? []),
                'access' => (object) ($table->access ?? []),
                'rows' => array_map(fn ($row) => (object) $row, array_values($db->rows($table))),
            ];
        }

        $users = HostedAppUser::where('hosted_app_id', $app->id)->orderBy('id')->get()->map(fn (HostedAppUser $u) => [
            'id' => $u->uid,
            'email' => $u->email,
            'password_hash' => $u->password,
            'role' => $u->role,
            'user_metadata' => (object) ($u->user_metadata ?? []),
            'created_at' => optional($u->created_at)->toIso8601String(),
            'last_sign_in_at' => optional($u->last_sign_in_at)->toIso8601String(),
        ])->all();

        return [
            'format' => self::FORMAT,
            'version' => 1,
            'exported_at' => AppDatabase::now(),
            'app' => ['name' => $app->name, 'path' => $app->path()],
            'settings' => [
                'function_pack' => $app->dbSetting('function_pack'),
                'role_source' => $app->dbSetting('role_source'),
            ],
            'tables' => (object) $tables,
            'users' => $users,
        ];
    }

    /** Rows per table and number of accounts. */
    public static function stats(HostedApp $app): array
    {
        $counts = HostedAppRow::where('hosted_app_id', $app->id)
            ->selectRaw('table_name, COUNT(*) AS total')
            ->groupBy('table_name')
            ->pluck('total', 'table_name')
            ->map(fn ($n) => (int) $n)
            ->all();
        $tables = [];
        foreach ($app->dbTables()->orderBy('name')->pluck('name') as $name) {
            $tables[$name] = $counts[$name] ?? 0;
        }

        return ['tables' => $tables, 'users' => HostedAppUser::where('hosted_app_id', $app->id)->count()];
    }

    // ---- Parse an upload ----------------------------------------------------------------

    /**
     * Read an import file into ['tables' => [name => ['config' => ?array, 'rows' => [...]]],
     * 'users' => ?array, 'settings' => ?array]. Accepts a RENTAK export, or
     * Supabase's SQL-editor result as raw JSON, as "Copy as JSON", or as CSV.
     */
    public static function parse(string $contents): array
    {
        $contents = trim(preg_replace('/^\xEF\xBB\xBF/', '', $contents));
        if ($contents === '') {
            throw new InvalidArgumentException('File kosong.');
        }

        try {
            $data = str_starts_with($contents, '{') || str_starts_with($contents, '[')
                ? Json::decode($contents)
                : self::fromCsv($contents);
            // Supabase result exports wrap the value: [{"rentak_export": "…"}] or {"rentak_export": "…"}.
            if (is_array($data) && count($data) === 1 && ($data[0] ?? null) instanceof stdClass) {
                $data = $data[0];
            }
            if ($data instanceof stdClass && isset($data->rentak_export)) {
                $data = is_string($data->rentak_export) ? Json::decode($data->rentak_export) : $data->rentak_export;
            }
        } catch (\JsonException) {
            throw new InvalidArgumentException('Isi file bukan JSON yang valid.');
        }
        if (! $data instanceof stdClass || ! isset($data->tables) || ! $data->tables instanceof stdClass) {
            throw new InvalidArgumentException('Format file tidak dikenali. Gunakan file "Unduh data" dari RENTAK atau hasil SQL ekspor Supabase.');
        }

        $tables = [];
        foreach ($data->tables as $name => $value) {
            $name = (string) $name;
            if (is_array($value)) { // Supabase: rows only
                $tables[$name] = ['config' => null, 'rows' => array_map([Json::class, 'toRow'], $value)];
            } elseif ($value instanceof stdClass && isset($value->rows) && is_array($value->rows)) {
                $tables[$name] = [
                    'config' => [
                        'primary_key' => (string) ($value->primary_key ?? 'id'),
                        'id_type' => (string) ($value->id_type ?? 'bigint'),
                        'next_id' => (int) ($value->next_id ?? 1),
                        'unique_keys' => Json::plain($value->unique_keys ?? []),
                        'defaults' => Json::plain($value->defaults ?? new stdClass()) ?: [],
                        'access' => Json::plain($value->access ?? new stdClass()) ?: [],
                    ],
                    'rows' => array_map([Json::class, 'toRow'], $value->rows),
                ];
            } else {
                throw new InvalidArgumentException('Tabel "' . $name . '" di file tidak berisi daftar baris.');
            }
        }

        $users = null;
        if (isset($data->users) && is_array($data->users)) {
            $users = array_map(fn ($u) => [
                'uid' => (string) ($u->id ?? ''),
                'email' => mb_strtolower(trim((string) ($u->email ?? ''))),
                'password' => ($u->password_hash ?? $u->encrypted_password ?? null) ?: null,
                'role' => $u->role ?? null,
                'user_metadata' => Json::plain($u->user_metadata ?? new stdClass()) ?: [],
                'created_at' => $u->created_at ?? null,
                'last_sign_in_at' => $u->last_sign_in_at ?? null,
            ], $data->users);
        }

        $settings = isset($data->settings) && $data->settings instanceof stdClass ? Json::plain($data->settings) : null;

        return ['tables' => $tables, 'users' => $users, 'settings' => $settings];
    }

    // ---- Import (replace everything) ------------------------------------------------------

    /**
     * Make the app's database exactly the parsed file: its tables (settings
     * kept from RENTAK exports, else the current table settings, else the
     * app's pack presets, else guessed from the rows), rows, and accounts if
     * the file has any. Saves an automatic copy of the current data first.
     */
    public static function import(HostedApp $app, array $parsed, ?User $by, string $reason = 'before_import'): array
    {
        $plans = self::plan($app, $parsed['tables']);
        $users = $parsed['users'];
        if ($users !== null) {
            self::checkUsers($users);
        }

        self::snapshot($app, $reason, null, $by, skipIfEmpty: true);

        DB::transaction(function () use ($app, $plans, $users, $parsed) {
            HostedAppRow::where('hosted_app_id', $app->id)->delete();
            HostedAppTable::where('hosted_app_id', $app->id)->delete();

            foreach ($plans as $name => [$config, $rows]) {
                $table = new HostedAppTable(array_merge($config, ['name' => $name]));
                $table->hosted_app_id = $app->id;
                $table->save();

                $now = now();
                foreach (array_chunk($rows, 300, true) as $chunk) {
                    $insert = [];
                    foreach ($chunk as $key => $row) {
                        $insert[] = [
                            'hosted_app_id' => $app->id,
                            'table_name' => $name,
                            'row_key' => (string) $key,
                            'data' => Json::encodeRow($row),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                    DB::table('hosted_app_rows')->insert($insert);
                }
            }

            if ($users !== null) {
                HostedAppRefreshToken::where('hosted_app_id', $app->id)->delete();
                HostedAppUser::where('hosted_app_id', $app->id)->delete();
                foreach ($users as $u) {
                    $user = new HostedAppUser([
                        'uid' => $u['uid'],
                        'email' => $u['email'],
                        'password' => $u['password'],
                        'role' => $u['role'],
                        'user_metadata' => $u['user_metadata'],
                        'last_sign_in_at' => $u['last_sign_in_at'] ? now()->parse($u['last_sign_in_at']) : null,
                    ]);
                    $user->hosted_app_id = $app->id;
                    if ($u['created_at']) {
                        $user->created_at = now()->parse($u['created_at']);
                    }
                    $user->save();
                }
            }

            $settings = array_filter((array) ($parsed['settings'] ?? []), fn ($v) => $v !== null && $v !== '');
            if ($settings) {
                $app->db_settings = array_merge($app->db_settings ?? [], $settings);
                $app->save();
            }
        });

        return self::stats($app);
    }

    /** Copy another app's database into this one (e.g. production into a test copy). */
    public static function copyFrom(HostedApp $source, HostedApp $target, ?User $by): array
    {
        return self::import($target, self::parse(Json::encode(self::export($source))), $by, 'before_clone');
    }

    // ---- Saved copies ("Simpan Data Prod") -------------------------------------------------

    public static function snapshot(HostedApp $app, string $reason, ?string $label, ?User $by, bool $skipIfEmpty = false): ?HostedAppSnapshot
    {
        $stats = self::stats($app);
        if ($skipIfEmpty && array_sum($stats['tables']) === 0 && ! $stats['users']) { // empty tables hold nothing to save
            return null;
        }
        $payload = base64_encode(gzencode(Json::encode(self::export($app)), 6));
        if (strlen($payload) > (int) config('hosted_apps.max_snapshot_bytes')) {
            throw new RuntimeException('Data aplikasi terlalu besar untuk disimpan sebagai salinan di database (' . round(strlen($payload) / 1048576, 1) . ' MB). Gunakan "Unduh data" untuk menyimpannya sebagai file.');
        }

        $snapshot = new HostedAppSnapshot([
            'label' => $label,
            'reason' => $reason,
            'stats' => $stats,
            'size' => strlen($payload),
            'payload' => $payload,
            'created_by' => $by?->id,
        ]);
        $snapshot->hosted_app_id = $app->id;
        $snapshot->save();

        if ($reason !== 'manual') {
            $keep = (int) config('hosted_apps.keep_automatic_snapshots', 20);
            $old = HostedAppSnapshot::where('hosted_app_id', $app->id)
                ->where('reason', '!=', 'manual')
                ->orderByDesc('id')
                ->skip($keep)
                ->take(PHP_INT_MAX)
                ->pluck('id');
            HostedAppSnapshot::whereIn('id', $old)->delete();
        }

        return $snapshot;
    }

    /** The saved copy as an export file's contents. */
    public static function snapshotJson(HostedAppSnapshot $snapshot): string
    {
        $payload = HostedAppSnapshot::whereKey($snapshot->id)->value('payload');

        return (string) gzdecode(base64_decode((string) $payload));
    }

    public static function restore(HostedApp $app, HostedAppSnapshot $snapshot, ?User $by): array
    {
        return self::import($app, self::parse(self::snapshotJson($snapshot)), $by, 'before_restore');
    }

    // ------------------------------------------------------------------------

    /** @return array<string, array{0: array, 1: array}> name => [settings, rows keyed by row key] */
    private static function plan(HostedApp $app, array $tables): array
    {
        $current = $app->dbTables()->get()->keyBy('name');
        $presets = FunctionPack::resolve($app->dbSetting('function_pack'))?->tables() ?? [];
        $db = AppDatabase::for($app);
        $plans = [];

        foreach ($tables as $name => ['config' => $config, 'rows' => $rows]) {
            if (! AppDatabase::validTableName($name)) {
                throw new InvalidArgumentException('Nama tabel "' . $name . '" tidak valid (huruf kecil, angka, garis bawah).');
            }
            if ($config === null) {
                $existing = $current->get($name);
                $config = $existing
                    ? $existing->only(['primary_key', 'id_type', 'next_id', 'unique_keys', 'defaults', 'access'])
                    : array_merge(self::guess($rows), $presets[$name] ?? []);
            }
            $config += ['primary_key' => 'id', 'id_type' => 'bigint', 'next_id' => 1, 'unique_keys' => [], 'defaults' => [], 'access' => []];
            if (! $config['access']) {
                $config['access'] = array_fill_keys(HostedAppTable::OPERATIONS, ['auth']);
            }

            $table = new HostedAppTable($config);
            $keyed = [];
            $maxId = 0;
            foreach ($rows as $i => $row) {
                try {
                    $key = $db->keyOf($table, $row);
                } catch (ApiError) {
                    throw new InvalidArgumentException('Tabel "' . $name . '", baris ke-' . ($i + 1) . ': kolom kunci "' . $table->primary_key . '" kosong. Atur kolom kunci tabel ini lalu impor ulang.');
                }
                if (isset($keyed[$key])) {
                    throw new InvalidArgumentException('Tabel "' . $name . '": kunci "' . $key . '" muncul lebih dari sekali. Atur kolom kunci tabel ini (Database → tabel) lalu impor ulang.');
                }
                $keyed[$key] = $row;
                $id = $row[$table->keyColumns()[0] ?? 'id'] ?? null;
                if (is_numeric($id)) {
                    $maxId = max($maxId, (int) $id);
                }
            }
            if ($config['id_type'] === 'bigint') {
                $config['next_id'] = max((int) $config['next_id'], $maxId + 1);
            }
            $plans[$name] = [$config, $keyed];
        }

        return $plans;
    }

    /** Key settings guessed from the rows: "id" if present (counter or uuid), else the first column. */
    public static function guess(array $rows): array
    {
        $first = $rows[0] ?? [];
        if (! $rows || array_key_exists('id', $first)) {
            $ids = array_map(fn ($row) => $row['id'] ?? null, $rows);
            $type = match (true) {
                $ids === [] || ! in_array(false, array_map(fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)), $ids), true) => 'bigint',
                ! in_array(false, array_map(fn ($id) => is_string($id) && preg_match('/^[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}$/i', $id), $ids), true) => 'uuid',
                default => 'manual',
            };

            return ['primary_key' => 'id', 'id_type' => $type];
        }

        return ['primary_key' => (string) array_key_first($first), 'id_type' => 'manual'];
    }

    private static function checkUsers(array $users): void
    {
        $seen = [];
        foreach ($users as $u) {
            if ($u['uid'] === '' || strlen($u['uid']) > 36) {
                throw new InvalidArgumentException('Ada akun tanpa id yang valid di file.');
            }
            if (! filter_var($u['email'], FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Akun ' . $u['uid'] . ' tidak punya email yang valid.');
            }
            if (isset($seen[$u['email']])) {
                throw new InvalidArgumentException('Email ' . $u['email'] . ' muncul lebih dari sekali di file.');
            }
            $seen[$u['email']] = true;
        }
    }

    /** Supabase's CSV download: a header row "rentak_export" and one cell with the JSON. */
    private static function fromCsv(string $contents): mixed
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);
        $header = fgetcsv($stream, 0, ',', '"', '');
        $cells = fgetcsv($stream, 0, ',', '"', '');
        fclose($stream);
        $column = is_array($header) ? array_search('rentak_export', array_map('trim', $header), true) : false;
        if ($column === false || ! isset($cells[$column])) {
            throw new InvalidArgumentException('CSV tidak berisi kolom "rentak_export".');
        }

        return Json::decode($cells[$column]);
    }
}
