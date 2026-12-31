@extends('hosted-apps.admin.layout')

@php
    $haEditing = $app->exists;
    $haEntry = $files->firstWhere('path', \App\Models\HostedApp::ENTRY_FILE);
    $haAssets = $files->reject(fn ($f) => $f->isEntry());
    $haVisibility = old('visibility', $app->visibility);
    $haRoles = $errors->any() ? (array) old('allowed_roles', []) : $app->roleKeys();
    $haActive = $errors->any() ? (bool) old('is_active') : (bool) $app->is_active;
    $haOnDashboard = $errors->any() ? (bool) old('show_on_dashboard') : (bool) $app->show_on_dashboard;
    $haCategories = collect($sidebar['categories'])->keys()->push(\App\Models\HostedApp::DEFAULT_CATEGORY)->unique()->sort()->values();
    $haSize = function ($bytes) {
        $bytes = (int) $bytes;
        if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
        if ($bytes >= 1024) return number_format($bytes / 1024, 0, ',', '.') . ' KB';
        return $bytes . ' B';
    };
    $haMaxMb = \App\Models\HostedAppFile::MAX_KB / 1024;
    $haIcons = [
        'public' => '<circle cx="12" cy="12" r="10"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/><path d="M2 12h20"/>',
        'auth'   => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'roles'  => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    ];
    $haChoiceSub = [
        'public' => 'Siapa saja bisa membuka tanpa login.',
        'auth'   => 'Harus login RENTAK dulu. Semua pegawai bisa membuka.',
        'roles'  => 'Harus login, dan hanya role yang dipilih.',
    ];
@endphp

@section('title', ($haEditing ? 'Edit ' . $app->name : 'Upload Aplikasi') . ' — RENTAK')

@section('ha-content')
    <a href="{{ route('hosted-apps.admin.index') }}" class="inline-flex items-center gap-2 text-sm font-medium text-[color:var(--text-muted)] transition-colors hover:text-brand-600 dark:hover:text-brand-300">
        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
        Kembali ke daftar
    </a>

    <div class="rk-animate mt-4 flex flex-wrap items-end justify-between gap-4">
        <div class="min-w-0">
            <span class="rk-eyebrow">{{ $haEditing ? 'Edit Aplikasi' : 'Upload Baru' }}</span>
            <h1 class="rk-display mt-2 text-2xl font-bold text-[color:var(--text-strong)]">{{ $haEditing ? $app->name : 'Upload Aplikasi HTML' }}</h1>
        </div>
        @if($haEditing)
            <div class="ha-url max-w-md flex-1">
                <a href="{{ $app->url() }}" target="_blank" rel="noopener" class="ha-mono" title="{{ $app->url() }}">{{ $app->url() }}</a>
                <button type="button" class="ha-copy" data-copy="{{ $app->url() }}">
                    <svg class="h-3.5 w-3.5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    <span data-copy-label>Salin</span>
                </button>
            </div>
        @endif
    </div>

    @if($haEditing)
        @include('hosted-apps.admin._tabs', ['haTab' => 'app'])
        @if($dbChoice === \App\Models\HostedApp::DB_RENTAK)
            <p class="ha-hint mt-3">
                Aplikasi ini memakai Database RENTAK. Mengganti file HTML hanya mengubah tampilan/logika aplikasi;
                data produksi tetap, dan salinannya disimpan otomatis sebelum update.
                @if($app->usesRentakSwitch())
                    HTML versi baru boleh diupload apa adanya: alamat Supabase di dalamnya tetap dialihkan ke RENTAK.
                @endif
            </p>
        @elseif($app->db_enabled)
            <p class="ha-hint mt-3">
                Database RENTAK aplikasi ini sudah disiapkan ({{ count($dbStats['tables'] ?? []) }} tabel), tetapi belum dipakai: aplikasi masih memanggil database di HTML-nya. Pilih <b>Database RENTAK</b> di bagian 2 untuk memakainya.
            </p>
        @endif
    @endif

    @if($errors->any())
        <div class="ha-alert ha-alert-error mt-5">
            <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <div>
                <p class="font-semibold">Belum bisa disimpan:</p>
                <ul class="mt-1 list-disc pl-5 text-[0.82rem]">
                    @foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
                </ul>
                <p class="mt-2 text-[0.78rem] opacity-80">Isian lain tetap tersimpan, tetapi file yang tadi dipilih perlu dipilih ulang.</p>
            </div>
        </div>
    @endif

    @if($haEditing && $missing)
        <div class="ha-alert ha-alert-warn mt-5">
            <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
            <div>
                <p class="font-semibold">HTML ini memanggil {{ count($missing) }} file yang belum diupload</p>
                <p class="mt-1 text-[0.82rem]">Aplikasi tetap jalan, tapi bagian itu (mis. logo) tidak tampil. Upload di bagian <b>File Pendukung</b>:</p>
                <div class="ha-refs">@foreach($missing as $ref)<code>{{ $ref }}</code>@endforeach</div>
            </div>
        </div>
    @endif

    <form method="POST" enctype="multipart/form-data" id="ha-form"
          action="{{ $haEditing ? route('hosted-apps.admin.update', $app) : route('hosted-apps.admin.store') }}"
          class="ha-card rk-animate mt-6" style="animation-delay:.05s">
        @csrf
        @if($haEditing) @method('PUT') @endif

        {{-- 1. HTML file --}}
        <section class="ha-section">
            <div class="ha-section-head">
                <span class="ha-step">1</span>
                <div>
                    <h2 class="ha-section-title">File HTML</h2>
                    <p class="ha-section-sub">{{ $haEditing ? 'Kosongkan jika tidak ingin mengganti halaman.' : 'Halaman utama aplikasi (.html), maksimal ' . $haMaxMb . ' MB.' }}</p>
                </div>
            </div>

            @if($haEditing && $haEntry)
                <p class="mb-3 text-[0.8rem] text-[color:var(--text-muted)]">
                    Saat ini: <span class="ha-mono text-[color:var(--text-strong)]">index.html</span> · {{ $haSize($haEntry->size) }} · diperbarui {{ $haEntry->updated_at?->diffForHumans() }}
                </p>
            @endif

            <label class="ha-drop" data-drop>
                <input type="file" name="html_file" id="ha-html" accept=".html,.htm,text/html" {{ $haEditing ? '' : 'required' }}>
                <span class="ha-drop-icon">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="m10 13-2 2 2 2"/><path d="m14 17 2-2-2-2"/></svg>
                </span>
                <span class="min-w-0">
                    <span class="ha-drop-title block truncate" id="ha-html-name">{{ $haEditing ? 'Pilih file HTML baru (opsional)' : 'Pilih atau seret file HTML ke sini' }}</span>
                    <span class="ha-drop-sub block">Disimpan sebagai <span class="ha-mono">index.html</span>, isi file tidak diubah.</span>
                </span>
            </label>
            @error('html_file')<p class="ha-error">{{ $message }}</p>@enderror
            <div id="ha-html-refs" class="ha-hint" hidden></div>
            <p class="ha-hint">HTML berjalan di domain RENTAK dengan hak yang sama seperti halaman RENTAK. Upload hanya file dari sumber yang Anda percaya.</p>
        </section>

        {{-- 2. Database: Supabase (as in the HTML) or RENTAK --}}
        @php
            $haDbOn = $haEditing && $app->db_enabled;
            $haDbNow = $haEditing ? $dbChoice : \App\Models\HostedApp::DB_OUTSIDE;
            $haDbChoice = old('db_choice', $haDbNow);
            $haHosts = $haEditing ? $outsideHosts : [];
        @endphp
        <section class="ha-section" data-ha-db data-now="{{ $haDbNow }}" data-editing="{{ $haEditing ? '1' : '0' }}"
                 data-fw-base="{{ $haEditing ? $app->dbUrl() . '/cek-firewall' : '' }}">
            <div class="ha-section-head">
                <span class="ha-step">2</span>
                <div>
                    <h2 class="ha-section-title">Database</h2>
                    <p class="ha-section-sub">Tempat aplikasi menyimpan datanya. Bisa diganti kapan saja di halaman ini; file HTML tidak diubah.</p>
                </div>
            </div>

            <div class="ha-choices ha-choices-2">
                <label class="ha-choice">
                    <input type="radio" name="db_choice" value="{{ \App\Models\HostedApp::DB_OUTSIDE }}" {{ $haDbChoice === \App\Models\HostedApp::DB_OUTSIDE ? 'checked' : '' }}>
                    <span class="ha-choice-body">
                        <span class="ha-choice-title">
                            <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/></svg>
                            Supabase <span class="font-medium text-[color:var(--text-faint)]">(sesuai HTML)</span>
                        </span>
                        <span class="ha-choice-sub">RENTAK hanya menyajikan file. Aplikasi memakai database yang ditulis di HTML-nya, apa adanya (mis. Supabase milik pembuat aplikasi).</span>
                    </span>
                </label>
                <label class="ha-choice">
                    <input type="radio" name="db_choice" value="{{ \App\Models\HostedApp::DB_RENTAK }}" {{ $haDbChoice === \App\Models\HostedApp::DB_RENTAK ? 'checked' : '' }}>
                    <span class="ha-choice-body">
                        <span class="ha-choice-title">
                            <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/></svg>
                            Database RENTAK
                        </span>
                        <span class="ha-choice-sub">Tabel, data, dan akun login disimpan di server RENTAK. Diisi dari file SQL pembuat aplikasi; alamat Supabase di HTML dialihkan otomatis.</span>
                    </span>
                </label>
            </div>
            @error('db_choice')<p class="ha-error">{{ $message }}</p>@enderror

            {{-- What the HTML calls: from the stored file, replaced by the picked file's (JS) --}}
            <p class="ha-hint mt-2" data-db-calls @if(! $haHosts) hidden @endif>
                @if($haHosts)
                    HTML ini memanggil: @foreach($haHosts as $h)<code class="ha-mono">{{ $h }}</code>{{ $loop->last ? '' : ', ' }}@endforeach
                @endif
            </p>

            @if($haEditing && $haDbNow === \App\Models\HostedApp::DB_RENTAK)
                <div class="ha-alert ha-alert-warn mt-3" data-db-leaving hidden>
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                    <p class="text-[0.84rem]">Aplikasi akan kembali memakai Supabase. Data di Database RENTAK <b>tetap tersimpan</b> (bisa dipakai lagi dengan memilih Database RENTAK), tetapi data yang diisi selama memakai RENTAK <b>tidak ada di Supabase</b>.</p>
                </div>
            @endif

            <div data-db-rentak @if($haDbChoice !== \App\Models\HostedApp::DB_RENTAK) hidden @endif>
            @if($haEditing && $haDbNow !== \App\Models\HostedApp::DB_RENTAK)
                <div class="ha-alert ha-alert-warn mt-3">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                    <p class="text-[0.84rem]">
                        @if($haDbOn)
                            Aplikasi akan memakai data yang sudah disiapkan di Database RENTAK. Data yang masuk ke Supabase setelah impor terakhir
                            <b>tidak ikut pindah</b>; impor ulang dulu di <a href="{{ route('hosted-apps.admin.db.show', $app) }}" class="font-semibold underline">tab Database</a> bila perlu.
                        @else
                            Data yang sudah ada di Supabase <b>tidak ikut pindah</b> lewat pilihan ini. Kalau aplikasi ini sudah dipakai,
                            pindahkan datanya dulu di <a href="{{ route('hosted-apps.admin.db.show', $app) }}" class="font-semibold underline">tab Database</a>
                            (aktifkan, lalu impor data dari Supabase), baru pilih Database RENTAK di sini.
                        @endif
                    </p>
                </div>
            @endif

            @if($haDbOn && $dbStats)
                <p class="mb-3 mt-3 text-[0.8rem] text-[color:var(--text-muted)]">
                    Saat ini: {{ count($dbStats['tables']) }} tabel · {{ number_format(array_sum($dbStats['tables']), 0, ',', '.') }} baris · {{ $dbStats['users'] }} akun ·
                    <a href="{{ route('hosted-apps.admin.db.show', $app) }}" class="font-semibold text-brand-600 underline dark:text-brand-300">kelola di tab Database</a>
                </p>
                <p class="ha-hint mb-3">Data produksi <b>tidak diubah</b> oleh halaman ini. File SQL versi baru hanya <b>menambah yang belum ada</b>: tabel, kolom, aturan akses, dan data awal.</p>
            @else
                <p class="ha-hint mb-3 mt-3">File SQL dari pembuat aplikasi (mis. skrip instalasi Supabase): tabel, aturan akses, dan data awalnya dibuat di server RENTAK. Tanpa file SQL, database mulai kosong.</p>
            @endif

            <label class="ha-drop" data-drop>
                <input type="file" name="sql_file" id="ha-sql" accept=".sql,.gz,application/sql">
                <span class="ha-drop-icon">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/></svg>
                </span>
                <span class="min-w-0">
                    <span class="ha-drop-title block truncate" id="ha-sql-name">{{ $haDbOn ? 'Pilih file SQL versi baru (opsional)' : 'Pilih atau seret file SQL ke sini' }}</span>
                    <span class="ha-drop-sub block">.sql atau .sql.gz · skrip instalasi atau dump <span class="ha-mono">pg_dump</span>; tidak dijalankan, hanya dibaca</span>
                </span>
            </label>
            @error('sql_file')<p class="ha-error">{{ $message }}</p>@enderror

            @unless($haDbOn)
                <div class="ha-first-account" data-first-account>
                    <p class="rk-label">Akun login pertama <span class="font-normal text-[color:var(--text-faint)]">(opsional, untuk aplikasi yang memakai login)</span></p>
                    <div class="grid grid-cols-1 gap-3 md:grid-cols-[1.3fr_1.3fr_1fr_0.8fr]">
                        <div><label class="rk-label" for="ha-fe">Email</label><input id="ha-fe" type="email" name="first_email" value="{{ old('first_email') }}" class="rk-input" autocomplete="off"></div>
                        <div><label class="rk-label" for="ha-fn">Nama</label><input id="ha-fn" name="first_nama" value="{{ old('first_nama') }}" class="rk-input" placeholder="sesuai daftar pegawai aplikasi"></div>
                        <div><label class="rk-label" for="ha-fp">Kata sandi</label><input id="ha-fp" type="text" name="first_password" minlength="6" class="rk-input" autocomplete="off"></div>
                        <div><label class="rk-label" for="ha-fr">Peran</label><input id="ha-fr" name="first_role" value="{{ old('first_role', 'admin') }}" class="rk-input ha-mono"></div>
                    </div>
                    @error('first_email')<p class="ha-error">{{ $message }}</p>@enderror
                    @error('first_password')<p class="ha-error">{{ $message }}</p>@enderror
                    <p class="ha-hint">Akun lain bisa ditambah nanti di tab Database, atau oleh admin lewat aplikasinya sendiri.</p>
                </div>
            @endunless
            </div>
        </section>

        {{-- 2. Address --}}
        <section class="ha-section">
            <div class="ha-section-head">
                <span class="ha-step">3</span>
                <div>
                    <h2 class="ha-section-title">Nama &amp; Alamat</h2>
                    <p class="ha-section-sub">Alamat dibentuk dari kategori, tahun, dan nama route.</p>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="md:col-span-2">
                    <label for="ha-name" class="rk-label">Nama aplikasi</label>
                    <input type="text" id="ha-name" name="name" value="{{ old('name', $app->name) }}" maxlength="150" required class="rk-input" placeholder="SIMPATI - 2171">
                    @error('name')<p class="ha-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="ha-category" class="rk-label">Kategori</label>
                    <input type="text" id="ha-category" name="category" value="{{ old('category', $app->category) }}" maxlength="50" required list="ha-category-list" class="rk-input ha-mono" placeholder="app" autocomplete="off" spellcheck="false">
                    <datalist id="ha-category-list">@foreach($haCategories as $cat)<option value="{{ $cat }}">@endforeach</datalist>
                    @error('category')<p class="ha-error">{{ $message }}</p>@else<p class="ha-hint">Huruf kecil, angka, tanda hubung. Contoh: app, survei, dashboard.</p>@enderror
                </div>
                <div>
                    <label for="ha-year" class="rk-label">Tahun</label>
                    <input type="number" id="ha-year" name="year" value="{{ old('year', $app->year) }}" min="2000" max="2100" required class="rk-input">
                    @error('year')<p class="ha-error">{{ $message }}</p>@else<p class="ha-hint">Aplikasi dengan nama sama boleh ada di tahun berbeda.</p>@enderror
                </div>
                <div class="md:col-span-2">
                    <label for="ha-slug" class="rk-label">Nama route</label>
                    <input type="text" id="ha-slug" name="slug" value="{{ old('slug', $app->slug) }}" maxlength="100" required class="rk-input ha-mono" placeholder="simpati-2171" autocomplete="off" spellcheck="false" {{ $haEditing ? 'data-touched' : '' }}>
                    @error('slug')<p class="ha-error">{{ $message }}</p>@else<p class="ha-hint">Terisi otomatis dari nama file; boleh diubah.</p>@enderror
                </div>
            </div>

            <div class="ha-preview">
                <p class="ha-preview-label">Alamat aplikasi</p>
                <p class="ha-preview-url ha-mono">{{ rtrim(url('/'), '/') }}/<b id="ha-p-cat">{{ old('category', $app->category) ?: 'kategori' }}</b>/<b id="ha-p-year">{{ old('year', $app->year) ?: 'tahun' }}</b>/<b id="ha-p-slug">{{ old('slug', $app->slug) ?: 'nama-route' }}</b>/</p>
                @if($haEditing)
                    <p class="ha-hint">Jika kategori, tahun, atau nama route diubah, alamat lama tidak bisa dibuka lagi.</p>
                @endif
            </div>
        </section>

        {{-- 3. Access --}}
        <section class="ha-section">
            <div class="ha-section-head">
                <span class="ha-step">4</span>
                <div>
                    <h2 class="ha-section-title">Akses</h2>
                    <p class="ha-section-sub">Siapa yang boleh membuka aplikasi ini. IT Staff selalu bisa membuka untuk pengecekan.</p>
                </div>
            </div>

            <div class="ha-choices">
                @foreach(\App\Models\HostedApp::VISIBILITIES as $value => $label)
                    <label class="ha-choice">
                        <input type="radio" name="visibility" value="{{ $value }}" {{ $haVisibility === $value ? 'checked' : '' }}>
                        <span class="ha-choice-body">
                            <span class="ha-choice-title">
                                <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">{!! $haIcons[$value] !!}</svg>
                                {{ $label }}
                            </span>
                            <span class="ha-choice-sub">{{ $haChoiceSub[$value] }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            @error('visibility')<p class="ha-error">{{ $message }}</p>@enderror

            <div class="ha-roles" id="ha-roles" {{ $haVisibility === 'roles' ? '' : 'hidden' }}>
                <p class="rk-label">Role yang boleh membuka</p>
                @foreach(\App\Models\HostedApp::ROLES as $key => $label)
                    <label class="ha-check">
                        <input type="checkbox" name="allowed_roles[]" value="{{ $key }}" {{ in_array($key, $haRoles, true) ? 'checked' : '' }}>
                        {{ $label }}
                    </label>
                @endforeach
                @error('allowed_roles')<p class="ha-error">{{ $message }}</p>@enderror
            </div>
        </section>

        {{-- 4. Supporting files --}}
        <section class="ha-section">
            <div class="ha-section-head">
                <span class="ha-step">5</span>
                <div>
                    <h2 class="ha-section-title">File Pendukung <span class="font-medium text-[color:var(--text-faint)]">(opsional)</span></h2>
                    <p class="ha-section-sub">Gambar, CSS, JS, font, dsb. yang dipanggil HTML dengan path relatif, mis. <span class="ha-mono">logo-bps.png</span>.</p>
                </div>
            </div>

            @if($haAssets->isNotEmpty())
                <div class="mb-4 overflow-x-auto rounded-xl" style="border:1px solid var(--border)">
                    <table class="ha-files">
                        <thead><tr><th>File</th><th>Ukuran</th><th class="text-right">Hapus</th></tr></thead>
                        <tbody>
                            @foreach($haAssets as $file)
                                <tr>
                                    <td class="ha-mono"><a href="{{ $app->url() . implode('/', array_map('rawurlencode', explode('/', $file->path))) }}" target="_blank" rel="noopener">{{ $file->path }}</a></td>
                                    <td class="whitespace-nowrap text-[color:var(--text-muted)]">{{ $haSize($file->size) }}</td>
                                    <td class="text-right">
                                        <label class="ha-check mr-0"><input type="checkbox" name="remove_files[]" value="{{ $file->id }}"><span class="sr-only">Hapus {{ $file->path }}</span></label>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <div class="md:col-span-2">
                    <label class="ha-drop" data-drop>
                        <input type="file" name="assets[]" id="ha-assets" multiple>
                        <span class="ha-drop-icon">
                            <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.09-3.09a2 2 0 0 0-2.82 0L6 21"/></svg>
                        </span>
                        <span class="min-w-0">
                            <span class="ha-drop-title block">Tambah file pendukung</span>
                            <span class="ha-drop-sub block">Bisa pilih banyak sekaligus, maks. {{ $haMaxMb }} MB per file. Nama sama akan menimpa file lama.</span>
                        </span>
                    </label>
                    <div class="ha-picked" id="ha-assets-picked"></div>
                    @error('assets')<p class="ha-error">{{ $message }}</p>@enderror
                    @foreach($errors->get('assets.*') as $messages)<p class="ha-error">{{ $messages[0] }}</p>@endforeach
                </div>
                <div>
                    <label for="ha-folder" class="rk-label">Simpan ke folder</label>
                    <input type="text" id="ha-folder" name="asset_folder" value="{{ old('asset_folder') }}" maxlength="120" class="rk-input ha-mono" placeholder="(utama)" autocomplete="off" spellcheck="false">
                    @error('asset_folder')<p class="ha-error">{{ $message }}</p>@else<p class="ha-hint">Isi jika HTML memanggil mis. <span class="ha-mono">img/logo.png</span> → isi <span class="ha-mono">img</span>.</p>@enderror
                </div>
            </div>
        </section>

        {{-- 5. Description & status --}}
        <section class="ha-section">
            <div class="ha-section-head">
                <span class="ha-step">6</span>
                <div>
                    <h2 class="ha-section-title">Keterangan &amp; Status</h2>
                </div>
            </div>
            <label for="ha-desc" class="rk-label">Keterangan <span class="font-normal text-[color:var(--text-faint)]">(opsional, hanya terlihat oleh IT Staff)</span></label>
            <textarea id="ha-desc" name="description" rows="2" maxlength="1000" class="rk-input" placeholder="Mis. aplikasi layanan administrasi Subbagian Umum, pemilik: …">{{ old('description', $app->description) }}</textarea>
            @error('description')<p class="ha-error">{{ $message }}</p>@enderror

            <div class="mt-4">
                <label for="ha-dash-sub" class="rk-label">Teks di Dashboard <span class="font-normal text-[color:var(--text-faint)]">(opsional, terlihat semua pengguna)</span></label>
                <input id="ha-dash-sub" name="dashboard_subtitle" maxlength="120" class="rk-input" value="{{ old('dashboard_subtitle', $app->dashboard_subtitle) }}" placeholder="Mis. Nomor Surat, Keuangan & Layanan Umum">
                <p class="ha-hint">Baris kecil di bawah nama aplikasi pada kartunya di Dashboard RENTAK. Kosong = "Aplikasi Web".</p>
                @error('dashboard_subtitle')<p class="ha-error">{{ $message }}</p>@enderror
            </div>

            <label class="ha-switch mt-4">
                <input type="checkbox" name="is_active" value="1" {{ $haActive ? 'checked' : '' }}>
                <span class="ha-switch-track"></span>
                <span>
                    <span class="block text-sm font-semibold text-[color:var(--text-strong)]">Aktif</span>
                    <span class="block text-xs text-[color:var(--text-muted)]">Jika nonaktif, alamat hanya bisa dibuka IT Staff (pengguna lain mendapat 404).</span>
                </span>
            </label>

            <label class="ha-switch mt-4">
                <input type="checkbox" name="show_on_dashboard" value="1" {{ $haOnDashboard ? 'checked' : '' }}>
                <span class="ha-switch-track"></span>
                <span>
                    <span class="block text-sm font-semibold text-[color:var(--text-strong)]">Tampilkan di Dashboard RENTAK</span>
                    <span class="block text-xs text-[color:var(--text-muted)]">Muncul sebagai kartu di Dashboard bagi pengguna yang boleh membukanya (lihat Akses). Matikan untuk salinan uji.</span>
                </span>
            </label>
        </section>

        <div class="ha-form-foot">
            <a href="{{ route('hosted-apps.admin.index') }}" class="rk-btn rk-btn-ghost">Batal</a>
            <button type="submit" class="rk-btn rk-btn-primary">
                <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                {{ $haEditing ? 'Simpan Perubahan' : 'Upload & Terbitkan' }}
            </button>
        </div>
    </form>
@endsection

@section('ha-scripts')
@include('hosted-apps.admin._firewall-check')
<script>
(function () {
    var $ = function (id) { return document.getElementById(id); };
    var nameEl = $('ha-name'), catEl = $('ha-category'), yearEl = $('ha-year'), slugEl = $('ha-slug');

    function slugify(s) {
        return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '')
            .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 100);
    }

    // Live address preview ------------------------------------------------
    function preview() {
        $('ha-p-cat').textContent = slugify(catEl.value) || 'kategori';
        $('ha-p-year').textContent = (yearEl.value || '').trim() || 'tahun';
        $('ha-p-slug').textContent = slugify(slugEl.value) || 'nama-route';
    }
    [catEl, yearEl, slugEl].forEach(function (el) { el.addEventListener('input', preview); });
    catEl.addEventListener('blur', function () { catEl.value = slugify(catEl.value); preview(); });
    slugEl.addEventListener('input', function () { slugEl.setAttribute('data-touched', ''); });
    slugEl.addEventListener('blur', function () { slugEl.value = slugify(slugEl.value); preview(); });
    nameEl.addEventListener('input', function () {
        if (!slugEl.hasAttribute('data-touched')) { slugEl.value = slugify(nameEl.value); preview(); }
    });

    // Drop-zone highlight -------------------------------------------------
    document.querySelectorAll('[data-drop]').forEach(function (zone) {
        ['dragenter', 'dragover'].forEach(function (ev) { zone.addEventListener(ev, function () { zone.classList.add('is-over'); }); });
        ['dragleave', 'drop'].forEach(function (ev) { zone.addEventListener(ev, function () { zone.classList.remove('is-over'); }); });
    });

    // Local files an HTML page loads by relative path (mirrors HostedAppFile::localReferences).
    function localRefs(html) {
        var re = /\b(?:src|href)\s*=\s*(["'])(.*?)\1/gi, m, out = [];
        while ((m = re.exec(html))) {
            var ref = m[2].trim().replace(/[?#].*$/, '');
            try { ref = decodeURIComponent(ref); } catch (e) {}
            if (!ref || ref[0] === '/' || /^[a-z][a-z0-9+.-]*:/i.test(ref) || /[${}<>`\r\n]/.test(ref)) continue;
            ref = ref.replace(/^(\.\/)+/, '');
            if (ref && ref.indexOf('..') === -1 && out.indexOf(ref) === -1) out.push(ref);
        }
        return out;
    }

    // HTML picked: show name, prefill name/slug, list referenced files ----
    $('ha-html').addEventListener('change', function () {
        var file = this.files && this.files[0];
        var zone = this.closest('.ha-drop');
        zone.classList.toggle('has-file', !!file);
        $('ha-html-name').textContent = file ? file.name + ' · ' + Math.max(1, Math.round(file.size / 1024)) + ' KB' : 'Pilih atau seret file HTML ke sini';
        var refsBox = $('ha-html-refs');
        refsBox.hidden = true;
        if (!file) return;

        if (!slugEl.hasAttribute('data-touched')) {
            slugEl.value = slugify(file.name.replace(/\.[^.]+$/, ''));
        }
        var reader = new FileReader();
        reader.onload = function () {
            var html = String(reader.result || '');
            if (!nameEl.value.trim()) {
                var t = html.match(/<title[^>]*>([\s\S]*?)<\/title>/i);
                if (t) {
                    var tmp = document.createElement('textarea');
                    tmp.innerHTML = t[1].trim();
                    nameEl.value = tmp.value.slice(0, 150);
                }
            }
            showCalls(html);
            var refs = localRefs(html);
            if (refs.length) {
                refsBox.innerHTML = '';
                var p = document.createElement('p');
                p.textContent = 'HTML ini memanggil ' + refs.length + ' file lokal — upload juga di bagian File Pendukung agar tampil:';
                var list = document.createElement('div');
                list.className = 'ha-refs';
                refs.forEach(function (r) {
                    var c = document.createElement('span'); c.className = 'ha-tag ha-mono'; c.textContent = r; list.appendChild(c);
                });
                refsBox.appendChild(p); refsBox.appendChild(list);
                refsBox.hidden = false;
            }
            preview();
        };
        reader.readAsText(file);
    });

    // Database: Supabase (as in the HTML) or RENTAK ----------------------
    var dbBox = document.querySelector('[data-ha-db]');
    var dbNow = dbBox.getAttribute('data-now');
    var editing = dbBox.getAttribute('data-editing') === '1';
    var sqlEl = $('ha-sql');
    var sqlLabel = $('ha-sql-name').textContent;
    var dbChoice = function () { return (document.querySelector('input[name=db_choice]:checked') || {}).value; };
    function showDbChoice() {
        var rentak = dbChoice() === 'rentak';
        dbBox.querySelector('[data-db-rentak]').hidden = !rentak;
        var leaving = dbBox.querySelector('[data-db-leaving]');
        if (leaving) leaving.hidden = rentak;
        if (!rentak && sqlEl.value) { // an SQL file is only for the RENTAK database
            sqlEl.value = '';
            sqlEl.closest('.ha-drop').classList.remove('has-file');
            $('ha-sql-name').textContent = sqlLabel;
        }
    }
    document.querySelectorAll('input[name=db_choice]').forEach(function (r) { r.addEventListener('change', showDbChoice); });

    // Which database a picked HTML calls (mirrors HostedApp::OUTSIDE_DB and usesRentakDatabase()).
    function showCalls(html) {
        var re = /https?:\/\/([a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:supabase\.co|supabase\.in|workers\.dev))(?![a-z0-9-])/gi, m, hosts = [];
        while ((m = re.exec(html))) { var h = m[1].toLowerCase(); if (hosts.indexOf(h) === -1) hosts.push(h); }
        var direct = html.indexOf("new URL('_db'") !== -1;
        var box = dbBox.querySelector('[data-db-calls]');
        box.innerHTML = '';
        if (hosts.length) {
            box.appendChild(document.createTextNode('HTML ini memanggil: '));
            hosts.forEach(function (h, i) {
                var c = document.createElement('code'); c.className = 'ha-mono'; c.textContent = h; box.appendChild(c);
                if (i < hosts.length - 1) box.appendChild(document.createTextNode(', '));
            });
        } else {
            box.textContent = direct
                ? 'HTML ini memakai baris koneksi Database RENTAK, jadi datanya selalu di RENTAK.'
                : 'HTML ini tidak memanggil Supabase (tanpa database, atau database lain).';
        }
        box.hidden = false;
        if (direct && dbChoice() !== 'rentak') {
            document.querySelector('input[name=db_choice][value=rentak]').checked = true;
            showDbChoice();
        }
    }

    // SQL picked: show its name ---------------------------------------------
    sqlEl.addEventListener('change', function () {
        var file = this.files && this.files[0];
        this.closest('.ha-drop').classList.toggle('has-file', !!file);
        $('ha-sql-name').textContent = file ? file.name + ' · ' + Math.max(1, Math.round(file.size / 1024)) + ' KB' : sqlLabel;
    });

    // Saving: moving the app to RENTAK checks the firewall on this domain first;
    // going back to Supabase asks once.
    var form = $('ha-form');
    var submitBtn = form.querySelector('.ha-form-foot button[type=submit]');
    form.addEventListener('submit', function (e) {
        var choice = dbChoice();
        if (form.hasAttribute('data-confirmed') || choice === dbNow) return;
        if (choice !== 'rentak') {
            if (!confirm('Kembalikan aplikasi ke Supabase? Data di Database RENTAK tetap tersimpan, tetapi data yang diisi selama memakai RENTAK tidak ada di Supabase.')) e.preventDefault();
            return;
        }
        e.preventDefault();
        var base = dbBox.getAttribute('data-fw-base')
            || location.origin + '/' + (slugify(catEl.value) || 'app') + '/' + ((yearEl.value || '').trim() || new Date().getFullYear()) + '/' + (slugify(slugEl.value) || 'cek') + '/_db/cek-firewall';
        var label = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Mengecek firewall…';
        window.haFirewallCheck(base).then(function (results) {
            var warning = window.haFirewallWarning(results);
            var question = editing
                ? 'Pindahkan aplikasi ke Database RENTAK? Mulai sekarang aplikasi membaca dan menyimpan data di RENTAK, bukan di Supabase (data di Supabase tidak ikut pindah). File HTML tidak diubah.'
                : (warning ? 'Tetap simpan dengan Database RENTAK?' : '');
            submitBtn.disabled = false;
            submitBtn.innerHTML = label;
            if (question && !confirm(warning + question)) return;
            form.setAttribute('data-confirmed', '');
            if (form.requestSubmit) form.requestSubmit(submitBtn); else form.submit();
        });
    });

    // Assets picked: list them -------------------------------------------
    $('ha-assets').addEventListener('change', function () {
        var box = $('ha-assets-picked');
        box.innerHTML = '';
        Array.prototype.forEach.call(this.files || [], function (f) {
            var c = document.createElement('span'); c.className = 'ha-tag ha-mono'; c.textContent = f.name; box.appendChild(c);
        });
        this.closest('.ha-drop').classList.toggle('has-file', (this.files || []).length > 0);
    });

    // Role checkboxes only for "Role Tertentu" --------------------------------
    document.querySelectorAll('input[name=visibility]').forEach(function (r) {
        r.addEventListener('change', function () { $('ha-roles').hidden = this.value !== 'roles' || !this.checked; });
    });
})();
</script>
@endsection
