<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HostedAppSidebar;
use App\Models\HostedApp;
use App\Models\HostedAppRefreshToken;
use App\Models\HostedAppRow;
use App\Models\HostedAppSnapshot;
use App\Models\HostedAppTable;
use App\Models\HostedAppUser;
use App\Models\User;
use App\Services\HostedDb\ApiError;
use App\Services\HostedDb\AppAuth;
use App\Services\HostedDb\AppDatabase;
use App\Services\HostedDb\Caller;
use App\Services\HostedDb\DataTransfer;
use App\Services\HostedDb\Json;
use App\Services\HostedDb\Packs\FunctionPack;
use App\Services\HostedDb\Prefer;
use App\Services\HostedDb\Query;
use App\Services\HostedDb\Sql\PgScript;
use App\Services\HostedDb\SqlImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kelola Aplikasi → app → Database (IT staff): turn an app's own database
 * on, save and restore copies of its production data ("Simpan Data Prod"),
 * import from Supabase, copy data into a test app, and manage its tables,
 * rows and login accounts.
 */
class HostedAppDatabaseController extends Controller
{
    use HostedAppSidebar;

    private const IDENT = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    public function show(HostedApp $hostedApp)
    {
        $db = AppDatabase::for($hostedApp);
        $users = $hostedApp->dbUsers()->orderBy('email')->get();

        return view('hosted-apps.admin.database', $this->withSidebar([
            'app' => $hostedApp,
            'db' => $db,
            'stats' => DataTransfer::stats($hostedApp),
            'tables' => $hostedApp->dbTables()->orderBy('name')->get(),
            'users' => $users,
            'profiles' => $this->profiles($hostedApp, $db),
            'snapshots' => $hostedApp->snapshots()->select(HostedAppSnapshot::META_COLUMNS)->with('creator:id,name')->orderByDesc('id')->get(),
            'packs' => FunctionPack::available(),
            'sources' => HostedApp::where('id', '!=', $hostedApp->id)->where('db_enabled', true)->orderByDesc('year')->orderBy('name')->get(),
            'outsideHosts' => $hostedApp->outsideDatabaseHosts(),
            'connected' => $hostedApp->usesRentakDatabase(),
            'switchedBy' => User::whereKey($hostedApp->dbSetting('use_rentak_by'))->value('name'),
        ]));
    }

    public function settings(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $data = $request->validate([
            'function_pack' => ['nullable', Rule::in(array_keys(FunctionPack::available()))],
            'role_source' => ['nullable', 'regex:/^[a-z_][a-z0-9_]*\.[a-z_][a-z0-9_]*$/'],
        ], ['role_source.regex' => 'Sumber peran ditulis tabel.kolom, mis. profiles.role.']);

        $was = $hostedApp->db_enabled;
        $pack = $data['function_pack'] ?? null;
        $roleSource = $data['role_source'] ?? FunctionPack::resolve($pack)?->roleSource();
        AppDatabase::enable($hostedApp, $pack, $roleSource);

        return back()->with('success', $was ? 'Pengaturan database disimpan.' : 'Database RENTAK aktif untuk "' . $hostedApp->name . '".');
    }

    /**
     * The "Pakai Database RENTAK" switch (see HostedApp::usesRentakSwitch()).
     * Changes no data and no file: only where the served app sends its calls.
     */
    public function connect(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $on = $request->boolean('use_rentak');
        if ($on && ! $hostedApp->db_enabled) {
            return back()->with('error', 'Aktifkan Database RENTAK dulu.');
        }

        $hostedApp->setRentakSwitch($on, $request->user());

        return back()->with('success', $on
            ? '"' . $hostedApp->name . '" sekarang memakai Database RENTAK. File HTML tidak diubah; matikan tombolnya untuk kembali ke Supabase.'
            : '"' . $hostedApp->name . '" kembali memakai Supabase. Data di Database RENTAK tetap tersimpan.');
    }

    public function disable(HostedApp $hostedApp): RedirectResponse
    {
        $hostedApp->update(['db_enabled' => false]);

        return back()->with('success', 'Database dimatikan. Datanya tetap tersimpan dan kembali tersedia bila diaktifkan lagi.');
    }

    // ---- Saved copies ("Simpan Data Prod") ------------------------------------------------

    public function snapshotStore(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $label = trim((string) ($request->validate(['label' => ['nullable', 'string', 'max:150']])['label'] ?? '')) ?: null;
        try {
            $snapshot = DataTransfer::snapshot($hostedApp, 'manual', $label, $request->user());
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Data produksi disimpan (' . number_format($snapshot->rowCount(), 0, ',', '.') . ' baris, ' . ($snapshot->stats['users'] ?? 0) . ' akun).');
    }

    public function snapshotDownload(HostedApp $hostedApp, int $snapshot): Response
    {
        $copy = $this->snapshotOf($hostedApp, $snapshot);

        return $this->jsonDownload(DataTransfer::snapshotJson($copy), $hostedApp, 'salinan-' . $copy->created_at->format('Ymd-His'));
    }

    public function snapshotRestore(Request $request, HostedApp $hostedApp, int $snapshot): RedirectResponse
    {
        $copy = $this->snapshotOf($hostedApp, $snapshot);
        try {
            $stats = DataTransfer::restore($hostedApp, $copy, $request->user());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return back()->with('error', 'Pemulihan gagal: ' . $e->getMessage());
        }

        return back()->with('success', 'Data dipulihkan ke salinan ' . $copy->created_at->format('d/m/Y H:i') . ' (' . array_sum($stats['tables']) . ' baris). Data sebelumnya disimpan sebagai salinan otomatis.');
    }

    public function snapshotDestroy(HostedApp $hostedApp, int $snapshot): RedirectResponse
    {
        $this->snapshotOf($hostedApp, $snapshot)->delete();

        return back()->with('success', 'Salinan dihapus.');
    }

    // ---- Moving data in and out ---------------------------------------------------------------

    public function export(HostedApp $hostedApp): Response
    {
        return $this->jsonDownload(Json::encode(DataTransfer::export($hostedApp)), $hostedApp, 'data-' . now()->format('Ymd-His'));
    }

    /**
     * Step 5 "Impor dari file": a RENTAK export or Supabase's export result
     * (JSON/CSV, replaces everything), or a PostgreSQL file from Supabase
     * (install script or dump, .sql or .sql.gz; merged or replacing, see SqlImport).
     */
    public function import(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $data = $request->validate([
            'import_file' => ['required', 'file', 'max:51200'],
            'sql_mode' => ['nullable', Rule::in(SqlImport::MODES)],
        ], ['import_file.required' => 'Pilih file data.']);
        try {
            $contents = SqlImport::readUpload($request->file('import_file'));
            if (PgScript::looksLikeSql($contents)) {
                $report = SqlImport::run($hostedApp, $contents, $data['sql_mode'] ?? 'merge', $request->user());
                $rows = SqlImport::rowsWritten($report);
                SqlImport::remember($hostedApp, $report, (string) $request->file('import_file')->getClientOriginalName(), $request->user());

                return back()
                    ->with('success', 'File SQL diterapkan: ' . count($report['tables']) . ' tabel, ' . number_format($rows, 0, ',', '.') . ' baris ditambah/diperbarui'
                        . ($report['users'] ? ', ' . ($report['users']['added'] + $report['users']['updated']) . ' akun' : '')
                        . '. Data sebelumnya disimpan sebagai salinan otomatis. Rincian di "Hasil impor file SQL".')
                    ->with('sql_report_fresh', true);
            }
            $stats = DataTransfer::import($hostedApp, DataTransfer::parse($contents), $request->user());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw ValidationException::withMessages(['import_file' => $e->getMessage()]);
        }

        return back()->with('success', 'Impor selesai: ' . count($stats['tables']) . ' tabel, ' . array_sum($stats['tables']) . ' baris, ' . $stats['users'] . ' akun. Data sebelumnya disimpan sebagai salinan otomatis.');
    }

    public function copy(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $data = $request->validate(['source_app' => ['required', 'integer']], ['source_app.required' => 'Pilih aplikasi sumber.']);
        $source = HostedApp::where('db_enabled', true)->where('id', '!=', $hostedApp->id)->findOrFail($data['source_app']);
        try {
            $stats = DataTransfer::copyFrom($source, $hostedApp, $request->user());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return back()->with('error', 'Salin data gagal: ' . $e->getMessage());
        }

        return back()->with('success', 'Data "' . $source->name . ' ' . $source->year . '" disalin ke aplikasi ini (' . array_sum($stats['tables']) . ' baris, ' . $stats['users'] . ' akun). Data aplikasi sumber tidak berubah.');
    }

    // ---- Tables ---------------------------------------------------------------------------

    public function tableStore(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z_][a-z0-9_]*$/',
                Rule::unique('hosted_app_tables', 'name')->where('hosted_app_id', $hostedApp->id)],
            'primary_key' => ['required', 'string', 'max:191'],
            'id_type' => ['required', Rule::in(HostedAppTable::ID_TYPES)],
        ], [
            'name.regex' => 'Nama tabel: huruf kecil, angka, dan garis bawah (contoh: daftar_tamu).',
            'name.unique' => 'Tabel ini sudah ada.',
        ]);
        AppDatabase::for($hostedApp)->createTable($data['name'], [
            'primary_key' => $this->keyColumns($data['primary_key']),
            'id_type' => $data['id_type'],
        ]);

        return redirect()->route('hosted-apps.admin.db.tables.show', [$hostedApp, $data['name']])->with('success', 'Tabel "' . $data['name'] . '" dibuat.');
    }

    public function tableShow(Request $request, HostedApp $hostedApp, string $table)
    {
        $t = $this->tableOf($hostedApp, $table);
        $search = trim((string) $request->query('q', ''));
        $rows = DB::table('hosted_app_rows')
            ->where('hosted_app_id', $hostedApp->id)
            ->where('table_name', $t->name)
            ->when($search !== '', fn ($q) => $q->where('data', 'like', '%' . $search . '%'))
            ->orderByDesc('id')
            ->paginate(25, ['id', 'row_key', 'data', 'updated_at'])
            ->withQueryString();

        return view('hosted-apps.admin.database-table', $this->withSidebar([
            'app' => $hostedApp,
            'table' => $t,
            'rows' => $rows,
            'search' => $search,
            'total' => AppDatabase::for($hostedApp)->count($t->name),
        ]));
    }

    public function tableUpdate(Request $request, HostedApp $hostedApp, string $table): RedirectResponse
    {
        $t = $this->tableOf($hostedApp, $table);
        $data = $request->validate([
            'primary_key' => ['required', 'string', 'max:191'],
            'id_type' => ['required', Rule::in(HostedAppTable::ID_TYPES)],
            'next_id' => ['required', 'integer', 'min:1'],
            'unique_keys' => ['nullable', 'string', 'max:2000'],
            'defaults' => ['nullable', 'string', 'max:4000'],
            'access' => ['array'],
            'access.*.mode' => ['required', Rule::in(['public', 'auth', 'rules', 'none'])],
            'access.*.roles' => ['nullable', 'string', 'max:200'],
            'access.*.owner' => ['nullable', 'string', 'max:63'],
        ]);

        $config = [
            'primary_key' => $this->keyColumns($data['primary_key']),
            'id_type' => $data['id_type'],
            'next_id' => (int) $data['next_id'],
            'unique_keys' => $this->uniqueKeys($data['unique_keys'] ?? ''),
            'defaults' => $this->defaults($data['defaults'] ?? ''),
            'access' => $this->access($data['access'] ?? []),
        ];

        DB::transaction(function () use ($hostedApp, $t, $config) {
            $t->fill($config);
            if ($t->isDirty('primary_key')) {
                $this->rekey($hostedApp, $t);
            }
            $t->save();
        });

        return back()->with('success', 'Pengaturan tabel "' . $t->name . '" disimpan.');
    }

    public function tableDestroy(Request $request, HostedApp $hostedApp, string $table): RedirectResponse
    {
        $t = $this->tableOf($hostedApp, $table);
        try {
            DataTransfer::snapshot($hostedApp, 'before_table_delete', 'Sebelum hapus tabel ' . $t->name, $request->user(), skipIfEmpty: true);
        } catch (\RuntimeException $e) {
            return back()->with('error', 'Salinan otomatis gagal, tabel tidak dihapus: ' . $e->getMessage());
        }
        DB::transaction(function () use ($hostedApp, $t) {
            HostedAppRow::where('hosted_app_id', $hostedApp->id)->where('table_name', $t->name)->delete();
            $t->delete();
        });

        return redirect()->route('hosted-apps.admin.db.show', $hostedApp)->with('success', 'Tabel "' . $t->name . '" dihapus. Isinya tersimpan di salinan otomatis.');
    }

    // ---- Rows (direct fixes by IT staff; access rules and app triggers don't apply) -----

    public function rowStore(Request $request, HostedApp $hostedApp, string $table): RedirectResponse
    {
        $t = $this->tableOf($hostedApp, $table);
        $row = $this->rowFromRequest($request);
        try {
            AppDatabase::for($hostedApp)->insert($t->name, [$row], new Query(), new Prefer(), Caller::system());
        } catch (ApiError $e) {
            throw ValidationException::withMessages(['row_json' => $e->getMessage()]);
        }

        return back()->with('success', 'Baris ditambahkan.');
    }

    public function rowUpdate(Request $request, HostedApp $hostedApp, string $table, int $row): RedirectResponse
    {
        $t = $this->tableOf($hostedApp, $table);
        $record = HostedAppRow::where('hosted_app_id', $hostedApp->id)->where('table_name', $t->name)->findOrFail($row);
        $data = $this->rowFromRequest($request);
        $db = AppDatabase::for($hostedApp);

        try {
            DB::transaction(function () use ($db, $t, $record, $data) {
                $db->lockTable($t->name);
                $key = $db->keyOf($t, $data);
                $clash = HostedAppRow::where('hosted_app_id', $record->hosted_app_id)->where('table_name', $t->name)
                    ->where('row_key', $key)->where('id', '!=', $record->id)->exists();
                if ($clash) {
                    throw new ApiError(409, '23505', 'Sudah ada baris lain dengan kunci "' . $key . '".');
                }
                $record->update(['row_key' => $key, 'data' => Json::encodeRow($data)]);
            });
        } catch (ApiError $e) {
            throw ValidationException::withMessages(['row_json_' . $row => $e->getMessage()]);
        }

        return back()->with('success', 'Baris disimpan.');
    }

    public function rowDestroy(HostedApp $hostedApp, string $table, int $row): RedirectResponse
    {
        $t = $this->tableOf($hostedApp, $table);
        HostedAppRow::where('hosted_app_id', $hostedApp->id)->where('table_name', $t->name)->findOrFail($row)->delete();

        return back()->with('success', 'Baris dihapus.');
    }

    // ---- Login accounts ------------------------------------------------------------------

    public function userStore(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:191'],
            'nama' => ['nullable', 'string', 'max:150'],
            'password' => ['required', 'string', 'min:6', 'max:100'],
            'role' => ['nullable', 'string', 'max:50'],
        ], [], ['password' => 'kata sandi']);
        $auth = new AppAuth($hostedApp);
        if ($auth->findByEmail($data['email'])) {
            throw ValidationException::withMessages(['email' => 'Email ini sudah punya akun di aplikasi ini.']);
        }
        $user = $auth->createAccount($data['email'], $data['password'], $data['nama'] ?? null, $data['role'] ?? null);

        return back()->with('success', 'Akun ' . $user->email . ' dibuat.');
    }

    public function userPassword(Request $request, HostedApp $hostedApp, int $dbUser): RedirectResponse
    {
        $user = HostedAppUser::where('hosted_app_id', $hostedApp->id)->findOrFail($dbUser);
        $data = $request->validate(['password_' . $user->id => ['required', 'string', 'min:6', 'max:100']], [], ['password_' . $user->id => 'kata sandi']);
        $user->update(['password' => AppAuth::hashPassword($data['password_' . $user->id])]);

        return back()->with('success', 'Kata sandi ' . $user->email . ' diganti.');
    }

    public function userDestroy(HostedApp $hostedApp, int $dbUser): RedirectResponse
    {
        $user = HostedAppUser::where('hosted_app_id', $hostedApp->id)->findOrFail($dbUser);
        DB::transaction(function () use ($hostedApp, $user) {
            HostedAppRefreshToken::where('hosted_app_id', $hostedApp->id)->where('user_uid', $user->uid)->delete();
            [$table] = $this->roleSource($hostedApp);
            if ($table) {
                HostedAppRow::where('hosted_app_id', $hostedApp->id)->where('table_name', $table)->where('row_key', $user->uid)->delete();
            }
            $user->delete();
        });

        return back()->with('success', 'Akun ' . $user->email . ' dihapus. Data yang pernah dibuatnya tetap ada.');
    }

    // ------------------------------------------------------------------------

    private function snapshotOf(HostedApp $app, int $id): HostedAppSnapshot
    {
        return HostedAppSnapshot::select(HostedAppSnapshot::META_COLUMNS)->where('hosted_app_id', $app->id)->findOrFail($id);
    }

    private function tableOf(HostedApp $app, string $name): HostedAppTable
    {
        return HostedAppTable::where('hosted_app_id', $app->id)->where('name', $name)->firstOrFail();
    }

    /** @return array{0: ?string, 1: string} table and column of the app's role source */
    private function roleSource(HostedApp $app): array
    {
        $source = (string) $app->dbSetting('role_source');

        return str_contains($source, '.') ? explode('.', $source, 2) : [null, 'role'];
    }

    /** uid => ['nama' => …, 'role' => …] from the role-source table, for the accounts list. */
    private function profiles(HostedApp $app, AppDatabase $db): array
    {
        [$table, $column] = $this->roleSource($app);
        $out = [];
        foreach ($table ? $db->rows($table) : [] as $key => $row) {
            $out[(string) $key] = ['nama' => $row['nama'] ?? $row['name'] ?? null, 'role' => $row[$column] ?? null];
        }

        return $out;
    }

    private function jsonDownload(string $json, HostedApp $app, string $suffix): Response
    {
        return response($json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $app->slug . '-' . $app->year . '-' . $suffix . '.json"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function rowFromRequest(Request $request): array
    {
        $field = $request->has('row_json') ? 'row_json' : 'row_json_' . $request->route('row');
        $text = (string) $request->input($field, '');
        try {
            $value = Json::decode($text);
        } catch (\JsonException) {
            throw ValidationException::withMessages([$field => 'Bukan JSON yang valid.']);
        }
        if (! $value instanceof stdClass) {
            throw ValidationException::withMessages([$field => 'Isi baris harus berupa objek JSON, mis. {"nama": "…"}.']);
        }

        return Json::toRow($value);
    }

    private function keyColumns(string $value): string
    {
        $columns = array_values(array_filter(array_map('trim', explode(',', $value))));
        foreach ($columns as $column) {
            if (! preg_match(self::IDENT, $column)) {
                throw ValidationException::withMessages(['primary_key' => 'Kolom kunci "' . $column . '" tidak valid.']);
            }
        }
        if (! $columns) {
            throw ValidationException::withMessages(['primary_key' => 'Isi minimal satu kolom kunci.']);
        }

        return implode(',', $columns);
    }

    /** "nama" / "jenis, tahun" per line → [["nama"], ["jenis","tahun"]] */
    private function uniqueKeys(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $columns = array_values(array_filter(array_map('trim', explode(',', $line))));
            if (! $columns) {
                continue;
            }
            foreach ($columns as $column) {
                if (! preg_match(self::IDENT, $column)) {
                    throw ValidationException::withMessages(['unique_keys' => 'Kolom "' . $column . '" tidak valid.']);
                }
            }
            $out[] = $columns;
        }

        return $out;
    }

    /** "kolom = nilai" per line; the value is JSON (true, 0, "teks") or a function like now(). */
    private function defaults(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$column, $value] = array_map('trim', array_pad(explode('=', $line, 2), 2, ''));
            if (! preg_match(self::IDENT, $column)) {
                throw ValidationException::withMessages(['defaults' => 'Baris "' . $line . '": nama kolom tidak valid.']);
            }
            if (in_array($value, ['now()', 'today()', 'auth.uid()', 'auth.email()', 'uuid()'], true)) {
                $out[$column] = $value;
                continue;
            }
            try {
                $out[$column] = Json::plain(Json::decode($value));
            } catch (\JsonException) {
                $out[$column] = $value; // plain text
            }
        }

        return $out;
    }

    /** The access form (mode + roles + owner column per operation) → rule lists. */
    private function access(array $input): array
    {
        $out = [];
        foreach (HostedAppTable::OPERATIONS as $op) {
            $mode = $input[$op]['mode'] ?? 'auth';
            $rule = match ($mode) {
                'public' => ['public'],
                'auth' => ['auth'],
                'none' => [],
                default => [],
            };
            if ($mode === 'rules') {
                $roles = array_values(array_filter(array_map('trim', explode(',', (string) ($input[$op]['roles'] ?? '')))));
                if ($roles) {
                    $rule[] = 'role:' . implode(',', $roles);
                }
                // "dibuat_oleh" (holds the user's id) or "pembuat=nama" (holds the profile's nama)
                $owner = preg_replace('/\s*=\s*/', '=', trim((string) ($input[$op]['owner'] ?? '')));
                if ($owner !== '') {
                    $parts = explode('=', $owner);
                    if (count($parts) > 2 || in_array(false, array_map(fn ($p) => (bool) preg_match(self::IDENT, $p), $parts), true)) {
                        throw ValidationException::withMessages(["access.$op.owner" => 'Kolom pemilik tidak valid (mis. dibuat_oleh, atau pembuat=nama).']);
                    }
                    $rule[] = 'owner:' . $owner;
                }
                if (! $rule) {
                    throw ValidationException::withMessages(["access.$op.roles" => 'Isi role atau kolom pemilik, atau pilih mode lain.']);
                }
            }
            $out[$op] = $rule;
        }

        return $out;
    }

    /** After the key columns change: recompute every row's key, refusing duplicates. */
    private function rekey(HostedApp $app, HostedAppTable $t): void
    {
        $db = AppDatabase::for($app);
        $seen = [];
        $updates = [];
        foreach (HostedAppRow::where('hosted_app_id', $app->id)->where('table_name', $t->name)->get(['id', 'data']) as $record) {
            try {
                $key = $db->keyOf($t, Json::decodeRow($record->data));
            } catch (ApiError $e) {
                throw ValidationException::withMessages(['primary_key' => 'Ada baris tanpa nilai untuk kolom kunci baru: ' . $e->getMessage()]);
            }
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['primary_key' => 'Kunci baru tidak unik: "' . $key . '" muncul lebih dari sekali.']);
            }
            $seen[$key] = true;
            $updates[$record->id] = $key;
        }
        // Two passes so a swap of keys never trips the unique index halfway.
        foreach ($updates as $id => $key) {
            HostedAppRow::whereKey($id)->update(['row_key' => '~rekey~' . $id]);
        }
        foreach ($updates as $id => $key) {
            HostedAppRow::whereKey($id)->update(['row_key' => $key]);
        }
    }
}
