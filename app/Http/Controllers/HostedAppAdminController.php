<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HostedAppSidebar;
use App\Models\HostedApp;
use App\Models\HostedAppFile;
use App\Models\HostedAppRefreshToken;
use App\Models\HostedAppRow;
use App\Models\HostedAppSnapshot;
use App\Models\HostedAppTable;
use App\Models\HostedAppUser;
use App\Models\User;
use App\Services\HostedDb\AppAuth;
use App\Services\HostedDb\AppDatabase;
use App\Services\HostedDb\DataTransfer;
use App\Services\HostedDb\Packs\FunctionPack;
use App\Services\HostedDb\SqlImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Kelola Aplikasi Web" — IT staff upload HTML apps and decide who may open
 * them. The routes are behind the it_staff middleware.
 */
class HostedAppAdminController extends Controller
{
    use HostedAppSidebar;

    public function index(Request $request)
    {
        $filters = [
            'category' => (string) $request->query('category', ''),
            'year' => (string) $request->query('year', ''),
            'status' => (string) $request->query('status', ''),
            'q' => trim((string) $request->query('q', '')),
        ];

        $apps = HostedApp::query()
            ->withCount('files')
            ->withSum('files', 'size')
            ->with('updater:id,name')
            ->when($filters['category'] !== '', fn ($q) => $q->where('category', $filters['category']))
            ->when($filters['year'] !== '', fn ($q) => $q->where('year', (int) $filters['year']))
            ->when($filters['status'] === 'active', fn ($q) => $q->where('is_active', true))
            ->when($filters['status'] === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($filters['q'] !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%' . $filters['q'] . '%')
                ->orWhere('slug', 'like', '%' . $filters['q'] . '%')))
            ->orderByDesc('year')
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        return view('hosted-apps.admin.index', $this->withSidebar([
            'apps' => $apps,
            'filters' => $filters,
        ]));
    }

    public function create()
    {
        $app = new HostedApp([
            'category' => HostedApp::DEFAULT_CATEGORY,
            'year' => (int) now()->year,
            'visibility' => HostedApp::VISIBILITY_PUBLIC,
            'is_active' => true,
            'show_on_dashboard' => true,
        ]);

        return view('hosted-apps.admin.form', $this->withSidebar([
            'app' => $app,
            'files' => collect(),
            'missing' => [],
        ]));
    }

    /**
     * Upload a new app. Its data stays wherever its HTML sends it (Supabase,
     * DB_OUTSIDE), or, with "Database RENTAK", the app gets its database in
     * the same step: database on (with the matching function pack), the SQL
     * file imported, the HTML's Supabase addresses switched to it, and
     * optionally a first login account. All or nothing.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateApp($request, null);
        $uploads = $this->collectUploads($request);
        [$choice, $sql, $account] = $this->databaseInput($request, null);

        try {
            [$app, $setup] = DB::transaction(function () use ($request, $data, $uploads, $choice, $sql, $account) {
                $app = HostedApp::create($data + [
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                ]);
                foreach ($uploads as $path => [$contents, $mime]) {
                    $app->putFile($path, $contents, $mime);
                }

                return [$app, $choice === HostedApp::DB_RENTAK ? $this->setUpDatabase($app, $sql, $account, $request->user()) : null];
            });
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw ValidationException::withMessages(['sql_file' => 'Aplikasi belum dibuat: ' . $e->getMessage()]);
        }

        $message = 'Aplikasi "' . $app->name . '" berhasil diupload';
        if ($setup) {
            $message .= ' dengan Database RENTAK' . $this->setupMessage($setup);
        } else {
            $hosts = $app->outsideDatabaseHosts();
            $message .= '.' . ($hosts ? ' Datanya tetap di database yang dipanggil HTML-nya: ' . implode(', ', $hosts) . '.' : '');
        }

        return $this->savedResponse($app, $message);
    }

    public function edit(HostedApp $hostedApp)
    {
        $files = $hostedApp->files()->select(HostedAppFile::META_COLUMNS)->orderBy('path')->get();

        return view('hosted-apps.admin.form', $this->withSidebar([
            'app' => $hostedApp,
            'files' => $files,
            'missing' => $this->missingReferences($hostedApp),
            'dbStats' => $hostedApp->db_enabled ? DataTransfer::stats($hostedApp) : null,
            'dbChoice' => $hostedApp->databaseChoice(),
            'outsideHosts' => $hostedApp->outsideDatabaseHosts(),
        ]));
    }

    /**
     * Save a new version. A new HTML never touches the app's data. The
     * database choice can change both ways: "Supabase" turns the switch off
     * (the app's RENTAK data is kept), "Database RENTAK" sets the database up
     * (app without one yet, as in store()) or turns the switch on. An SQL file
     * for a running database only adds what is new (upgrade): tables, rules,
     * starter rows and accounts that don't exist yet. Existing rows never change.
     */
    public function update(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $data = $this->validateApp($request, $hostedApp);
        $uploads = $this->collectUploads($request);
        $removeIds = array_map('intval', (array) $request->input('remove_files', []));
        [$choice, $sql, $account] = $this->databaseInput($request, $hostedApp);

        // A new version of the app never touches its data, but keep a copy of
        // production data from just before the switch anyway ("Simpan Data Prod").
        $savedCopy = null;
        if ($hostedApp->db_enabled && (isset($uploads[HostedApp::ENTRY_FILE]) || $sql)) {
            try {
                $savedCopy = DataTransfer::snapshot($hostedApp, 'before_update', null, $request->user(), skipIfEmpty: true);
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages([($sql ? 'sql_file' : 'html_file') => 'Salinan data otomatis gagal, aplikasi tidak diganti: ' . $e->getMessage()]);
            }
        }

        try {
            $setup = DB::transaction(function () use ($request, $hostedApp, $data, $uploads, $removeIds, $choice, $sql, $account) {
                $by = $request->user();
                $hostedApp->update($data + ['updated_by' => $by->id]);

                if ($removeIds) {
                    // Never the HTML page itself: an app always keeps its index.html.
                    $hostedApp->files()
                        ->whereIn('id', $removeIds)
                        ->where('path', '!=', HostedApp::ENTRY_FILE)
                        ->delete();
                }
                foreach ($uploads as $path => [$contents, $mime]) {
                    $hostedApp->putFile($path, $contents, $mime);
                }
                if ($choice === HostedApp::DB_OUTSIDE) {
                    // Back to the HTML's own database. The RENTAK data stays, for a later switch back.
                    if (! $hostedApp->usesRentakSwitch()) {
                        return null;
                    }
                    $hostedApp->setRentakSwitch(false, $by);

                    return ['outside' => true];
                }
                if (! $sql && $choice !== HostedApp::DB_RENTAK) {
                    return null;
                }
                if (! $hostedApp->db_enabled) {
                    return $this->setUpDatabase($hostedApp, $sql, $account, $by);
                }
                $result = [];
                if ($sql) {
                    $result['report'] = SqlImport::run($hostedApp, $sql['contents'], 'upgrade', $by, saveCopy: false);
                    SqlImport::remember($hostedApp, $result['report'], $sql['name'], $by);
                }
                if ($choice === HostedApp::DB_RENTAK && ! $hostedApp->usesRentakSwitch() && $hostedApp->outsideDatabaseHosts()) {
                    $hostedApp->setRentakSwitch(true, $by);
                    $result['switched'] = true;
                }

                return $result ?: null;
            });
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw ValidationException::withMessages(['sql_file' => 'Tidak ada yang diubah: ' . $e->getMessage()]);
        }

        $message = 'Perubahan "' . $hostedApp->name . '" disimpan.';
        if (! empty($setup['setup'])) {
            $message .= ' Database RENTAK disiapkan' . $this->setupMessage($setup);
        } elseif ($setup) {
            if (isset($setup['report'])) {
                $added = array_sum(array_column($setup['report']['tables'], 'added'));
                $message .= ' File SQL diterapkan: tabel dan aturan akses mengikuti file, ' . number_format($added, 0, ',', '.') . ' baris baru ditambahkan; data yang sudah ada tidak diubah.'
                    . $this->missingFunctions($setup['report']);
            }
            if (! empty($setup['switched'])) {
                $message .= ' Aplikasi sekarang memakai Database RENTAK: alamat Supabase di HTML dialihkan ke sini (file HTML tidak diubah).';
            }
            if (! empty($setup['outside'])) {
                $message .= ' Aplikasi kembali memakai database yang dipanggil HTML-nya (Supabase). Data di Database RENTAK tetap tersimpan, tetapi tidak dikirim ke Supabase.';
            }
        }
        if ($savedCopy) {
            $message .= $setup
                ? ' Salinan data dari sebelum update sudah disimpan.'
                : ' Data produksi tidak berubah; salinannya dari sebelum update juga sudah disimpan.';
        }

        return $this->savedResponse($hostedApp, $message);
    }

    public function toggle(Request $request, HostedApp $hostedApp): RedirectResponse
    {
        $hostedApp->update([
            'is_active' => ! $hostedApp->is_active,
            'updated_by' => $request->user()->id,
        ]);

        return back()->with('success', '"' . $hostedApp->name . '" sekarang ' . ($hostedApp->is_active ? 'aktif.' : 'nonaktif.'));
    }

    public function destroy(HostedApp $hostedApp): RedirectResponse
    {
        $name = $hostedApp->name;

        DB::transaction(function () use ($hostedApp) {
            // The foreign keys cascade on MariaDB; deleted explicitly so nothing is left anywhere.
            foreach ([HostedAppFile::class, HostedAppRow::class, HostedAppTable::class, HostedAppUser::class, HostedAppRefreshToken::class, HostedAppSnapshot::class] as $model) {
                $model::where('hosted_app_id', $hostedApp->id)->delete();
            }
            $hostedApp->delete();
        });

        return redirect()->route('hosted-apps.admin.index')->with('success', 'Aplikasi "' . $name . '" dihapus.');
    }

    // ------------------------------------------------------------------------

    /** Validated app fields (not the files). */
    private function validateApp(Request $request, ?HostedApp $app): array
    {
        $request->merge([
            'category' => Str::lower(trim((string) $request->input('category'))),
            'slug' => Str::lower(trim((string) $request->input('slug'))),
        ]);

        $segment = '/^' . HostedApp::SEGMENT_PATTERN . '$/';
        $fileRule = ['file', 'max:' . HostedAppFile::MAX_KB];

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', 'max:50', 'regex:' . $segment, Rule::notIn(HostedApp::reservedCategories())],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'slug' => [
                'required', 'string', 'max:100', 'regex:' . $segment,
                Rule::unique('hosted_apps', 'slug')
                    ->where('category', $request->input('category'))
                    ->where('year', (int) $request->input('year'))
                    ->ignore($app?->id),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'dashboard_subtitle' => ['nullable', 'string', 'max:120'],
            'show_on_dashboard' => ['nullable', 'boolean'],
            'visibility' => ['required', Rule::in(array_keys(HostedApp::VISIBILITIES))],
            'allowed_roles' => ['array', 'required_if:visibility,' . HostedApp::VISIBILITY_ROLES],
            'allowed_roles.*' => [Rule::in(array_keys(HostedApp::ROLES))],
            'is_active' => ['nullable', 'boolean'],
            'html_file' => array_merge([$app ? 'nullable' : 'required'], $fileRule, [$this->extensionRule(['html', 'htm'])]),
            'assets' => ['nullable', 'array', 'max:50'],
            'assets.*' => array_merge($fileRule, [$this->extensionRule(array_keys(HostedAppFile::TYPES))]),
            'asset_folder' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+(\/[A-Za-z0-9_-]+)*$/'],
            'remove_files' => ['nullable', 'array'],
            'remove_files.*' => ['integer'],
        ], [
            'category.regex' => 'Kategori hanya boleh huruf kecil, angka, dan tanda hubung (contoh: app, survei).',
            'category.not_in' => 'Kategori ":input" sudah dipakai halaman RENTAK lain. Pilih nama lain.',
            'slug.regex' => 'Nama route hanya boleh huruf kecil, angka, dan tanda hubung (contoh: simpati-2171).',
            'slug.unique' => 'Route ini sudah dipakai aplikasi lain di kategori dan tahun yang sama.',
            'year.between' => 'Tahun harus antara 2000 dan 2100.',
            'allowed_roles.required_if' => 'Pilih minimal satu role yang boleh mengakses.',
            'html_file.required' => 'Pilih file HTML aplikasi.',
            'html_file.max' => 'File HTML maksimal ' . (HostedAppFile::MAX_KB / 1024) . ' MB.',
            'assets.*.max' => 'Setiap file pendukung maksimal ' . (HostedAppFile::MAX_KB / 1024) . ' MB.',
            'asset_folder.regex' => 'Folder hanya boleh huruf, angka, _ dan -, dipisah "/" (contoh: img atau assets/icons).',
        ], [
            'name' => 'nama aplikasi',
            'category' => 'kategori',
            'year' => 'tahun',
            'slug' => 'nama route',
            'dashboard_subtitle' => 'teks di Dashboard',
        ]);

        return [
            'name' => $data['name'],
            'category' => $data['category'],
            'year' => (int) $data['year'],
            'slug' => $data['slug'],
            'description' => $data['description'] ?? null,
            'dashboard_subtitle' => trim((string) ($data['dashboard_subtitle'] ?? '')) ?: null,
            'visibility' => $data['visibility'],
            'allowed_roles' => $data['visibility'] === HostedApp::VISIBILITY_ROLES
                ? array_values(array_unique($data['allowed_roles']))
                : null,
            'is_active' => $request->boolean('is_active'),
            'show_on_dashboard' => $request->boolean('show_on_dashboard'),
        ];
    }

    /**
     * Uploaded files keyed by their path in the app, as [contents, mime].
     * The HTML page is always stored as index.html.
     */
    private function collectUploads(Request $request): array
    {
        $uploads = [];

        if ($html = $request->file('html_file')) {
            $contents = $html->get();
            if (trim($contents) === '') {
                throw ValidationException::withMessages(['html_file' => 'File HTML kosong.']);
            }
            $uploads[HostedApp::ENTRY_FILE] = [$contents, HostedAppFile::mimeFor(HostedApp::ENTRY_FILE, $contents)];
        }

        $folder = trim((string) $request->input('asset_folder', ''), '/');
        foreach ((array) $request->file('assets', []) as $asset) {
            /** @var UploadedFile $asset */
            $name = basename(str_replace('\\', '/', $asset->getClientOriginalName()));
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._()+-]*$/', $name)) {
                throw ValidationException::withMessages(['assets' => 'Nama file "' . $name . '" tidak valid. Gunakan huruf, angka, spasi, titik, - atau _.']);
            }

            $path = ($folder !== '' ? $folder . '/' : '') . $name;
            if (strcasecmp(explode('/', $path)[0], '_db') === 0) {
                throw ValidationException::withMessages(['asset_folder' => '"_db" dipakai untuk database aplikasi; pilih nama folder lain.']);
            }
            if (strcasecmp($path, HostedApp::ENTRY_FILE) === 0) {
                throw ValidationException::withMessages(['assets' => 'Halaman utama diganti lewat kolom "File HTML", bukan file pendukung.']);
            }
            if (strlen($path) > 191) {
                throw ValidationException::withMessages(['assets' => 'Path "' . $path . '" terlalu panjang.']);
            }

            $contents = $asset->get();
            $uploads[$path] = [$contents, HostedAppFile::mimeFor($path, $contents)];
        }

        return $uploads;
    }

    /** Fails the upload unless its extension is one of $allowed. (Laravel 10 has no "extensions" rule.) */
    private function extensionRule(array $allowed): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) use ($allowed) {
            if ($value instanceof UploadedFile
                && ! in_array(strtolower($value->getClientOriginalExtension()), $allowed, true)) {
                $fail('Tipe file "' . $value->getClientOriginalName() . '" tidak didukung.');
            }
        };
    }

    /** Files the app's HTML loads by relative path that haven't been uploaded. */
    private function missingReferences(HostedApp $app): array
    {
        $html = $app->files()->where('path', HostedApp::ENTRY_FILE)->value('content');
        if ($html === null) {
            return [];
        }

        $references = HostedAppFile::localReferences(base64_decode($html));
        if (! $references) {
            return [];
        }

        $present = $app->files()->pluck('path')->map(fn ($p) => strtolower($p))->all();

        return array_values(array_filter($references, fn ($ref) => ! in_array(strtolower($ref), $present, true)));
    }

    /**
     * The database choice (HostedApp::DB_OUTSIDE / DB_RENTAK; null = leave as
     * is, or RENTAK when only an SQL file was sent), the optional SQL file
     * (read and checked now, so a bad file stops the save before anything
     * changes) and first login account.
     *
     * @return array{0: ?string, 1: ?array{contents: string, name: string, functions: string[]}, 2: ?array}
     */
    private function databaseInput(Request $request, ?HostedApp $app): array
    {
        $data = $request->validate([
            'db_choice' => ['nullable', Rule::in([HostedApp::DB_OUTSIDE, HostedApp::DB_RENTAK])],
            'sql_file' => ['nullable', 'file', 'max:51200', $this->extensionRule(['sql', 'gz'])],
            'first_email' => ['nullable', 'email', 'max:191'],
            'first_password' => ['nullable', 'required_with:first_email', 'string', 'min:6', 'max:100'],
            'first_nama' => ['nullable', 'string', 'max:150'],
            'first_role' => ['nullable', 'string', 'max:50'],
        ], [
            'sql_file.max' => 'File SQL maksimal 50 MB.',
            'first_password.required_with' => 'Isi kata sandi untuk akun pertama.',
        ], [
            'first_email' => 'email akun pertama',
            'first_password' => 'kata sandi akun pertama',
        ]);
        $file = $request->file('sql_file');
        $choice = $data['db_choice'] ?? ($file ? HostedApp::DB_RENTAK : null);
        if ($file && $choice === HostedApp::DB_OUTSIDE) {
            throw ValidationException::withMessages(['sql_file' => 'File SQL hanya dipakai untuk Database RENTAK. Pilih "Database RENTAK", atau kosongkan file SQL agar aplikasi tetap memakai Supabase.']);
        }
        $account = $choice === HostedApp::DB_RENTAK && ! empty($data['first_email']) && ! $app?->db_enabled ? [
            'email' => $data['first_email'],
            'password' => $data['first_password'],
            'nama' => $data['first_nama'] ?? null,
            'role' => ($data['first_role'] ?? '') !== '' ? $data['first_role'] : 'admin',
        ] : null;
        if (! $file) {
            return [$choice, null, $account];
        }
        try {
            $contents = SqlImport::readUpload($file);
            $script = SqlImport::parse($contents);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['sql_file' => $e->getMessage()]);
        }

        return [$choice, ['contents' => $contents, 'name' => (string) $file->getClientOriginalName(), 'functions' => array_keys($script->functions)], $account];
    }

    /**
     * Give an app its RENTAK database: on (with the function pack written for
     * the SQL file's functions, if any), the file imported, the HTML's
     * Supabase addresses switched to it, and the first login account. Without
     * an SQL file the database starts empty (tables made in the Database tab).
     * A database that was turned off earlier keeps its data: the file then
     * only adds what is new.
     */
    private function setUpDatabase(HostedApp $app, ?array $sql, ?array $account, User $by): array
    {
        $hadData = $app->dbTables()->exists();
        $pack = ($sql ? FunctionPack::detect($sql['functions']) : null) ?? $app->dbSetting('function_pack');
        AppDatabase::enable($app, $pack, $app->dbSetting('role_source'));
        $report = null;
        if ($sql) {
            $report = SqlImport::run($app, $sql['contents'], $hadData ? 'upgrade' : 'merge', $by, saveCopy: false);
            SqlImport::remember($app, $report, $sql['name'], $by);
        }

        $app->refresh();
        $switched = false;
        if ($app->outsideDatabaseHosts()) {
            if (! $app->usesRentakSwitch()) {
                $app->setRentakSwitch(true, $by);
            }
            $switched = true;
        }

        $email = null;
        if ($account) {
            $auth = new AppAuth($app->refresh());
            if (! $auth->findByEmail($account['email'])) {
                $email = $auth->createAccount($account['email'], $account['password'], $account['nama'], $account['role'])->email;
            }
        }

        return [
            'setup' => true,
            'report' => $report,
            'stats' => DataTransfer::stats($app),
            'pack' => FunctionPack::resolve($pack)?->label(),
            'switched' => $switched,
            'connected' => $app->usesRentakDatabase(),
            'account' => $email,
        ];
    }

    /** ": 19 tabel, 698 baris dari file SQL, … ." after "… Database RENTAK". */
    private function setupMessage(array $setup): string
    {
        $report = $setup['report'];
        $tables = count($setup['stats']['tables']);
        $what = match (true) {
            $report !== null => count($report['tables']) . ' tabel, ' . number_format(SqlImport::rowsWritten($report), 0, ',', '.') . ' baris dari file SQL',
            $tables > 0 => $tables . ' tabel, ' . number_format(array_sum($setup['stats']['tables']), 0, ',', '.') . ' baris yang sudah tersimpan',
            default => 'masih kosong (buat tabel atau impor file SQL di tab Database)',
        };
        $message = ': ' . $what
            . ($setup['pack'] ? ', fungsi khusus ' . $setup['pack'] : '')
            . ($setup['account'] ? ', akun ' . $setup['account'] . ' dibuat' : '') . '.';
        $message .= match (true) {
            $setup['switched'] => ' Aplikasi langsung memakai database ini (alamat Supabase di HTML dialihkan; file HTML tidak diubah).',
            $setup['connected'] => ' HTML sudah memakai baris koneksi RENTAK.',
            default => ' HTML tidak memuat alamat Supabase: sambungkan lewat tab Database, bagian 1.',
        };

        return $message . ($report ? $this->missingFunctions($report) : '');
    }

    private function missingFunctions(array $report): string
    {
        $missing = $report['functions']['missing'] ?? [];

        return $missing ? ' Perhatian: fungsi SQL ' . implode(', ', $missing) . ' belum ada padanannya di RENTAK (rincian di tab Database).' : '';
    }

    /** Back to the edit page, which shows the app's URL and any missing files. */
    private function savedResponse(HostedApp $app, string $message): RedirectResponse
    {
        return redirect()
            ->route('hosted-apps.admin.edit', $app)
            ->with('success', $message)
            ->with('saved_url', $app->url());
    }
}
