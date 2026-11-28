@extends('hosted-apps.admin.layout')

@section('title', 'Database ' . $app->name . ' — RENTAK')

@php
    $haSize = function ($bytes) {
        $bytes = (int) $bytes;
        if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
        if ($bytes >= 1024) return number_format($bytes / 1024, 0, ',', '.') . ' KB';
        return $bytes . ' B';
    };
    $haRows = array_sum($stats['tables']);
    $haLast = $snapshots->first();
    $haPack = $db->pack;
    $haCopyIcon = '<svg class="h-3.5 w-3.5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';
@endphp

@section('ha-content')
    <a href="{{ route('hosted-apps.admin.index') }}" class="inline-flex items-center gap-2 text-sm font-medium text-[color:var(--text-muted)] transition-colors hover:text-brand-600 dark:hover:text-brand-300">
        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
        Kembali ke daftar
    </a>

    <div class="rk-animate mt-4 flex flex-wrap items-end justify-between gap-4">
        <div class="min-w-0">
            <span class="rk-eyebrow">Database Aplikasi</span>
            <h1 class="rk-display mt-2 text-2xl font-bold text-[color:var(--text-strong)]">{{ $app->name }}</h1>
        </div>
        <div class="ha-url max-w-md flex-1">
            <a href="{{ $app->url() }}" target="_blank" rel="noopener" class="ha-mono">{{ $app->url() }}</a>
        </div>
    </div>

    @include('hosted-apps.admin._tabs', ['haTab' => 'database'])

    @if($errors->any())
        <div class="ha-alert ha-alert-error mt-5">
            <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <ul class="list-disc pl-5 text-[0.84rem]">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif

    @unless($app->db_enabled)
        {{-- ================= Not enabled yet ================= --}}
        <section class="ha-card ha-section rk-animate mt-6">
            <div class="ha-section-head">
                <span class="ha-step">
                    <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/></svg>
                </span>
                <div>
                    <h2 class="ha-section-title">Simpan data aplikasi di server RENTAK</h2>
                    <p class="ha-section-sub">Untuk aplikasi yang sekarang memakai Supabase (seperti SIMPATI) atau butuh database sendiri.</p>
                </div>
            </div>
            <ul class="ha-points">
                <li><b>Tanpa Supabase.</b> Tabel, data, dan akun login aplikasi disimpan di database RENTAK (server sendiri).</li>
                <li><b>Update aplikasi aman.</b> Mengganti file HTML tidak menyentuh data; salinan data otomatis disimpan sebelum setiap update.</li>
                <li><b>Terpisah dari data RENTAK.</b> Data aplikasi tidak bisa membaca atau mengubah tabel RENTAK, dan sebaliknya.</li>
            </ul>
            @if($app->usesRentakSwitch())
                {{-- Database turned off while the app was switched to it: say so, and offer the way back. --}}
                <div class="ha-alert ha-alert-error mt-4">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <div class="text-[0.84rem]">
                        <p>Aplikasi masih diarahkan ke Database RENTAK yang sedang mati, jadi tidak bisa memuat data. Aktifkan lagi di bawah, atau kembalikan ke Supabase.</p>
                        <form method="POST" action="{{ route('hosted-apps.admin.db.connect', $app) }}" class="mt-2" onsubmit="return confirm('Kembalikan aplikasi ke Supabase?');">
                            @csrf
                            <input type="hidden" name="use_rentak" value="0">
                            <button type="submit" class="ha-act">Kembalikan ke Supabase</button>
                        </form>
                    </div>
                </div>
            @elseif($outsideHosts)
                <div class="ha-alert ha-alert-warn mt-4">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                    <div class="text-[0.84rem]">
                        <p>HTML aplikasi ini sekarang terhubung ke: @foreach($outsideHosts as $h)<code>{{ $h }}</code> @endforeach</p>
                        <p class="mt-1">Mengaktifkan database <b>belum memindahkan</b> aplikasi: aplikasi tetap memakai Supabase sampai tombol <b>Pakai Database RENTAK</b> dinyalakan (setelah data diimpor). File HTML tidak perlu diubah.</p>
                    </div>
                </div>
            @endif
            <form method="POST" action="{{ route('hosted-apps.admin.db.settings', $app) }}" class="mt-5 grid grid-cols-1 items-end gap-4 md:grid-cols-[1fr_auto]">
                @csrf
                <div>
                    <label for="ha-pack" class="rk-label">Fungsi khusus aplikasi</label>
                    <select id="ha-pack" name="function_pack" class="rk-input">
                        <option value="">Tanpa fungsi khusus (hanya tabel)</option>
                        @foreach($packs as $key => $label)
                            <option value="{{ $key }}" @selected(old('function_pack', str_contains(strtolower($app->name . $app->slug), $key) ? $key : '') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="ha-hint">Fungsi khusus = logika server aplikasi (mis. penomoran surat SIMPATI). Tabelnya langsung dibuat.</p>
                </div>
                <button type="submit" class="rk-btn rk-btn-primary">Aktifkan Database RENTAK</button>
            </form>
        </section>
    @else
        {{-- ================= Overview ================= --}}
        <div class="ha-stats rk-animate mt-6">
            <div class="ha-stat"><span class="ha-stat-n">{{ count($stats['tables']) }}</span><span class="ha-stat-l">Tabel</span></div>
            <div class="ha-stat"><span class="ha-stat-n">{{ number_format($haRows, 0, ',', '.') }}</span><span class="ha-stat-l">Baris data</span></div>
            <div class="ha-stat"><span class="ha-stat-n">{{ $stats['users'] }}</span><span class="ha-stat-l">Akun login</span></div>
            <div class="ha-stat"><span class="ha-stat-n">{{ $snapshots->count() }}</span><span class="ha-stat-l">Salinan data{{ $haLast ? ' · terakhir ' . $haLast->created_at->diffForHumans() : '' }}</span></div>
        </div>

        {{-- ================= Result of an SQL import ================= --}}
        @if($haReport = $app->dbSetting('last_import'))
            <details class="ha-card ha-section ha-report rk-animate mt-5" id="hasil-impor" @if(session('sql_report_fresh')) open @endif>
                <summary class="ha-section-head">
                    <span class="ha-step">
                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><polyline points="9 15 11 17 15 13"/></svg>
                    </span>
                    <div class="min-w-0 flex-1">
                        <h2 class="ha-section-title">Hasil impor file SQL{{ session('sql_report_fresh') ? '' : ' terakhir' }}</h2>
                        <p class="ha-section-sub">
                            <span class="ha-mono">{{ $haReport['file'] ?? 'file SQL' }}</span>
                            · {{ $haReport['mode'] === 'replace' ? 'Ganti seluruh data' : 'Tambah & perbarui' }}
                            @isset($haReport['at']) · {{ \Illuminate\Support\Carbon::parse($haReport['at'])->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB @endisset
                            @if(! empty($haReport['by'])) · oleh {{ $haReport['by'] }} @endif
                            · {{ number_format($haReport['statements'], 0, ',', '.') }} perintah dibaca
                        </p>
                    </div>
                    <span class="ha-report-toggle" aria-hidden="true"></span>
                </summary>

                <div class="overflow-x-auto rounded-xl" style="border:1px solid var(--border)">
                    <table class="ha-files">
                        <thead><tr><th>Tabel</th><th>Status</th><th class="text-right">Ditambah</th><th class="text-right">Diperbarui</th><th class="text-right">Dilewati</th><th>Aturan akses</th></tr></thead>
                        <tbody>
                            @foreach($haReport['tables'] as $haName => $haT)
                                <tr>
                                    <td class="ha-mono font-semibold">{{ $haName }}</td>
                                    <td class="text-xs">{{ ['baru' => 'Tabel baru', 'diperbarui' => 'Diatur ulang dari file', 'tetap' => 'Pengaturan tetap'][$haT['status']] ?? $haT['status'] }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($haT['added'], 0, ',', '.') }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($haT['updated'], 0, ',', '.') }}</td>
                                    <td class="text-right tabular-nums">{{ number_format($haT['skipped'], 0, ',', '.') }}</td>
                                    <td class="text-xs">{{ $haT['rules'] ? 'Dari RLS di file' : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <div class="ha-subcard text-[0.82rem]">
                        <p class="font-semibold text-[color:var(--text-strong)]">Fungsi &amp; trigger SQL</p>
                        @php $haF = $haReport['functions']; @endphp
                        @if($haF['handled'])
                            <p class="mt-1">Ditangani {{ $haF['pack'] ?? 'aturan akses' }}: <span class="ha-mono">{{ implode(', ', $haF['handled']) }}</span></p>
                        @endif
                        @if($haF['missing'])
                            <p class="mt-1 text-[color:var(--danger,#b91c1c)]">Belum ada padanannya di RENTAK (aplikasi akan gagal bila memanggilnya): <span class="ha-mono">{{ implode(', ', $haF['missing']) }}</span></p>
                            @if($haF['suggest'])<p class="mt-1">Pilih fungsi khusus <b>{{ $haF['suggest'] }}</b> di bagian 6.</p>@endif
                        @elseif(! $haF['handled'])
                            <p class="mt-1 text-[color:var(--text-muted)]">File tidak berisi fungsi.</p>
                        @endif
                        @if($haReport['users'])
                            <p class="mt-2 font-semibold text-[color:var(--text-strong)]">Akun login</p>
                            <p>{{ $haReport['users']['added'] }} ditambah · {{ $haReport['users']['updated'] }} diperbarui · {{ $haReport['users']['skipped'] }} dilewati</p>
                        @endif
                        @if($haReport['skipped'])
                            <p class="mt-2 font-semibold text-[color:var(--text-strong)]">Perintah yang tidak mengubah apa pun di sini</p>
                            <p class="text-[color:var(--text-muted)]">@foreach($haReport['skipped'] as $haKind => $haN){{ $haKind }} ×{{ $haN }}{{ $loop->last ? '' : ' · ' }}@endforeach</p>
                        @endif
                    </div>
                    <div class="ha-subcard text-[0.82rem]">
                        <p class="font-semibold text-[color:var(--text-strong)]">Perlu diperhatikan</p>
                        @if($haReport['notes'])
                            <ul class="mt-1 list-disc space-y-1 pl-5">@foreach($haReport['notes'] as $haNote)<li>{{ $haNote }}</li>@endforeach</ul>
                        @else
                            <p class="mt-1 text-[color:var(--text-muted)]">Tidak ada.</p>
                        @endif
                    </div>
                </div>
            </details>
        @endif

        {{-- ================= Connect the app ================= --}}
        @php
            $haSwitchOn = $app->usesRentakSwitch();
            $haOnRentak = $connected || ($haSwitchOn && $outsideHosts);
            $haSwitchAt = $app->dbSetting('use_rentak_at') ? \Illuminate\Support\Carbon::parse($app->dbSetting('use_rentak_at'))->timezone('Asia/Jakarta')->format('d M Y, H:i') . ' WIB' : null;
            $haSwitchConfirm = $haSwitchOn
                ? 'Kembalikan aplikasi ke Supabase? Data yang diisi selama memakai RENTAK tidak ada di Supabase (tetap tersimpan di sini).'
                : 'Pindahkan aplikasi ke Database RENTAK? Mulai sekarang aplikasi membaca dan menyimpan data di RENTAK, bukan di Supabase. File HTML tidak diubah.'
                    . ($stats['users'] === 0 ? "\n\nPERHATIAN: belum ada akun login di database ini, jadi belum ada yang bisa masuk. Impor data dari Supabase dulu (bagian 5)." : '');
        @endphp
        <section class="ha-card ha-section rk-animate mt-5">
            <div class="ha-section-head">
                <span class="ha-step">1</span>
                <div class="min-w-0 flex-1">
                    <h2 class="ha-section-title">Sambungkan aplikasi</h2>
                    <p class="ha-section-sub">Pindahkan aplikasi dari Supabase ke database ini dengan satu tombol. File HTML tidak perlu diubah.</p>
                </div>
                @if($haOnRentak)
                    <span class="ha-pill ha-pill-on">Tersambung ke RENTAK</span>
                @elseif($outsideHosts)
                    <span class="ha-pill ha-pill-roles">Masih ke Supabase</span>
                @endif
            </div>

            @if($outsideHosts || $haSwitchOn)
                <form method="POST" action="{{ route('hosted-apps.admin.db.connect', $app) }}" class="ha-subcard"
                      data-ha-switch data-turning-on="{{ $haSwitchOn ? '0' : '1' }}" data-confirm="{{ $haSwitchConfirm }}">
                    @csrf
                    <input type="hidden" name="use_rentak" value="{{ $haSwitchOn ? 0 : 1 }}">
                    <button type="submit" class="ha-switch" role="switch" aria-checked="{{ $haSwitchOn ? 'true' : 'false' }}">
                        <span class="ha-switch-track {{ $haSwitchOn ? 'is-on' : '' }}"></span>
                        <span>
                            <span class="block text-sm font-semibold text-[color:var(--text-strong)]">Pakai Database RENTAK</span>
                            <span class="block text-xs text-[color:var(--text-muted)]">
                                @if($outsideHosts)
                                    Saat aplikasi dibuka, alamat @foreach($outsideHosts as $h)<code class="ha-mono">{{ $h }}</code>{{ $loop->last ? '' : ' dan ' }}@endforeach diarahkan ke database ini.
                                @else
                                    HTML saat ini tidak memuat alamat Supabase, jadi tidak ada yang perlu dialihkan.
                                @endif
                            </span>
                        </span>
                    </button>
                </form>

                @if($haSwitchOn)
                    <p class="ha-hint mt-3">
                        Menyala{{ $haSwitchAt ? ' sejak ' . $haSwitchAt : '' }}{{ $switchedBy ? ' · oleh ' . trim(preg_replace('/,.*$/', '', $switchedBy)) : '' }}.
                        Data yang diisi lewat aplikasi masuk ke database ini. HTML versi baru boleh diupload apa adanya (masih berisi alamat Supabase): pengalihannya tetap berlaku.
                    </p>
                @else
                    <div class="ha-alert ha-alert-warn mt-4">
                        <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                        <div class="text-[0.84rem]">
                            <p class="font-semibold">Data yang diisi lewat aplikasi masih masuk ke Supabase.</p>
                            <ol class="mt-1 list-decimal pl-5">
                                <li>Impor data dari Supabase (bagian 5).</li>
                                <li>Cek tabel dan akun login (bagian 3 dan 4){{ $stats['users'] === 0 ? ': belum ada akun, jadi belum ada yang bisa masuk' : '' }}.</li>
                                <li>Nyalakan <b>Pakai Database RENTAK</b>.</li>
                            </ol>
                        </div>
                    </div>
                @endif
            @elseif($connected)
                <p class="text-[0.84rem] text-[color:var(--text)]">HTML aplikasi ini sudah memakai baris koneksi RENTAK, jadi sudah tersambung tanpa tombol.</p>
            @else
                <p class="text-[0.84rem] text-[color:var(--text)]">HTML aplikasi ini tidak memakai Supabase. Aplikasi baru bisa langsung memakai alamat database ini (supabase-js: <span class="ha-mono">createClient(alamat, 'rentak')</span>).</p>
            @endif

            {{-- Firewall check: the app's usual kinds of calls, through this very domain (and its Cloudflare/SafeLine). --}}
            <div class="ha-fw mt-4" data-ha-fw data-base="{{ $app->dbUrl() }}/cek-firewall">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <button type="button" class="ha-act" data-ha-fw-run>
                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        Cek firewall
                    </button>
                    <span class="ha-fw-status" data-ha-fw-status>Pastikan firewall (Cloudflare / SafeLine) tidak memblokir panggilan database aplikasi. Juga dicek otomatis sebelum tombol di atas dinyalakan.</span>
                </div>
                <ul class="ha-fw-list" data-ha-fw-list hidden></ul>
            </div>

            <details class="ha-more mt-4">
                <summary>Cara manual: ubah HTML sendiri</summary>
                <p class="mt-2 text-[0.84rem] text-[color:var(--text)]">Tanpa tombol, ganti baris yang berisi <span class="ha-mono">const SB_DIRECT=…</span> (SIMPATI: di bawah komentar <i>"ISI DUA BARIS INI"</i>) dengan:</p>
                <div class="ha-code mt-2">
                    <code class="ha-mono">{{ \App\Models\HostedApp::connectionLine() }}</code>
                    <button type="button" class="ha-copy" data-copy="{{ \App\Models\HostedApp::connectionLine() }}">{!! $haCopyIcon !!}<span data-copy-label>Salin</span></button>
                </div>
                <p class="ha-hint">Lalu upload ulang HTML-nya di tab <a href="{{ route('hosted-apps.admin.edit', $app) }}" class="underline">Aplikasi</a>.</p>
            </details>
            <p class="ha-hint mt-3">Alamat database ini: <span class="ha-mono">{{ $app->dbUrl() }}</span></p>
        </section>

        {{-- ================= Production data copies ================= --}}
        <section class="ha-card ha-section rk-animate mt-5">
            <div class="ha-section-head">
                <span class="ha-step">2</span>
                <div>
                    <h2 class="ha-section-title">Data Produksi · Simpan Data Prod</h2>
                    <p class="ha-section-sub">Data tersimpan terpisah dari file aplikasi. Upload versi baru HTML <b>tidak mengubah data</b>; sebelum setiap update, RENTAK juga menyimpan salinannya otomatis.</p>
                </div>
            </div>

            <div class="flex flex-wrap items-end gap-3">
                <form method="POST" action="{{ route('hosted-apps.admin.db.snapshots.store', $app) }}" class="flex flex-1 flex-wrap items-end gap-3">
                    @csrf
                    <div class="min-w-[220px] flex-1">
                        <label for="ha-snap-label" class="rk-label">Catatan salinan <span class="font-normal text-[color:var(--text-faint)]">(opsional)</span></label>
                        <input id="ha-snap-label" name="label" maxlength="150" class="rk-input" placeholder="mis. Sebelum update v2 Desember">
                    </div>
                    <button type="submit" class="rk-btn rk-btn-primary">
                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                        Simpan Data Prod
                    </button>
                </form>
                <a href="{{ route('hosted-apps.admin.db.export', $app) }}" class="rk-btn rk-btn-ghost">
                    <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Unduh data (JSON)
                </a>
            </div>

            @if($snapshots->isEmpty())
                <p class="ha-empty-line mt-4">Belum ada salinan. Klik <b>Simpan Data Prod</b> untuk menyimpan data saat ini.</p>
            @else
                <div class="ha-list-table mt-4">
                    @foreach($snapshots as $snap)
                        <div class="ha-snap">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-[color:var(--text-strong)]">
                                    {{ $snap->created_at->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB
                                    <span class="ha-pill {{ $snap->isAutomatic() ? 'ha-pill-off' : 'ha-pill-on' }} ml-1">{{ $snap->isAutomatic() ? 'Otomatis' : 'Manual' }}</span>
                                </p>
                                <p class="text-xs text-[color:var(--text-muted)]">
                                    {{ $snap->label ?: (\App\Models\HostedAppSnapshot::REASONS[$snap->reason] ?? $snap->reason) }}
                                    · {{ number_format($snap->rowCount(), 0, ',', '.') }} baris · {{ $snap->stats['users'] ?? 0 }} akun · {{ $haSize($snap->size) }}
                                    @if($snap->creator) · oleh {{ trim(preg_replace('/,.*$/', '', $snap->creator->name)) }} @endif
                                </p>
                            </div>
                            <div class="ha-app-actions">
                                <a href="{{ route('hosted-apps.admin.db.snapshots.download', [$app, $snap->id]) }}" class="ha-act">Unduh</a>
                                <form method="POST" action="{{ route('hosted-apps.admin.db.snapshots.restore', [$app, $snap->id]) }}"
                                      onsubmit="return confirm(@js('Kembalikan SEMUA data aplikasi ke salinan ' . $snap->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') . '? Data saat ini disimpan dulu sebagai salinan otomatis.'));">
                                    @csrf
                                    <button type="submit" class="ha-act">Pulihkan</button>
                                </form>
                                <form method="POST" action="{{ route('hosted-apps.admin.db.snapshots.destroy', [$app, $snap->id]) }}" onsubmit="return confirm('Hapus salinan ini?');">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="ha-act is-danger" aria-label="Hapus salinan">
                                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p class="ha-hint">Salinan otomatis disimpan maksimal {{ config('hosted_apps.keep_automatic_snapshots') }} terakhir; salinan manual tidak pernah dihapus otomatis.</p>
            @endif
        </section>

        {{-- ================= Tables ================= --}}
        <section class="ha-card ha-section rk-animate mt-5">
            <div class="ha-section-head">
                <span class="ha-step">3</span>
                <div>
                    <h2 class="ha-section-title">Tabel</h2>
                    <p class="ha-section-sub">Kolom baru tidak perlu didaftarkan: aplikasi bisa langsung menyimpannya. Klik tabel untuk mengatur kunci, nilai bawaan, hak akses, atau memperbaiki isinya.</p>
                </div>
            </div>

            @if($tables->isEmpty())
                <p class="ha-empty-line">Belum ada tabel. Impor data dari Supabase (bagian 5) atau tambah tabel di bawah.</p>
            @else
                <div class="overflow-x-auto rounded-xl" style="border:1px solid var(--border)">
                    <table class="ha-files">
                        <thead><tr><th>Tabel</th><th class="text-right">Baris</th><th>Kunci</th><th>Lihat</th><th>Ubah data</th></tr></thead>
                        <tbody>
                            @foreach($tables as $t)
                                <tr>
                                    <td class="ha-mono"><a href="{{ route('hosted-apps.admin.db.tables.show', [$app, $t->name]) }}" class="font-semibold">{{ $t->name }}</a></td>
                                    <td class="text-right tabular-nums">{{ number_format($stats['tables'][$t->name] ?? 0, 0, ',', '.') }}</td>
                                    <td class="ha-mono text-[color:var(--text-muted)]">{{ $t->primary_key }}<span class="text-[color:var(--text-faint)]"> · {{ $t->id_type }}</span></td>
                                    <td class="text-xs">{{ \App\Models\HostedAppTable::describeRule($t->rule('select')) }}</td>
                                    <td class="text-xs">{{ \App\Models\HostedAppTable::describeRule($t->rule('update')) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <details class="ha-more mt-4">
                <summary>Tambah tabel</summary>
                <form method="POST" action="{{ route('hosted-apps.admin.db.tables.store', $app) }}" class="mt-3 grid grid-cols-1 items-end gap-3 md:grid-cols-[1fr_1fr_1fr_auto]">
                    @csrf
                    <div><label class="rk-label" for="ha-tn">Nama tabel</label><input id="ha-tn" name="name" value="{{ old('name') }}" class="rk-input ha-mono" placeholder="daftar_tamu" required></div>
                    <div><label class="rk-label" for="ha-tk">Kolom kunci</label><input id="ha-tk" name="primary_key" value="{{ old('primary_key', 'id') }}" class="rk-input ha-mono" required></div>
                    <div><label class="rk-label" for="ha-tt">Jenis kunci</label>
                        <select id="ha-tt" name="id_type" class="rk-input">
                            <option value="bigint">Angka otomatis (1, 2, 3…)</option>
                            <option value="uuid">UUID otomatis</option>
                            <option value="manual">Diisi aplikasi</option>
                        </select></div>
                    <button type="submit" class="rk-btn rk-btn-ghost">Tambah</button>
                </form>
            </details>
        </section>

        {{-- ================= Accounts ================= --}}
        <section class="ha-card ha-section rk-animate mt-5">
            <div class="ha-section-head">
                <span class="ha-step">4</span>
                <div>
                    <h2 class="ha-section-title">Akun Login Aplikasi</h2>
                    <p class="ha-section-sub">Akun milik aplikasi ini sendiri (bukan akun RENTAK).@if($app->dbSetting('role_source')) Peran dibaca dari <span class="ha-mono">{{ $app->dbSetting('role_source') }}</span>.@endif</p>
                </div>
            </div>

            @if($users->isEmpty())
                <p class="ha-empty-line">Belum ada akun. Impor dari Supabase agar semua pengguna tetap memakai kata sandi lamanya, atau tambah akun di bawah.</p>
            @else
                <div class="ha-list-table">
                    @foreach($users as $u)
                        @php $p = $profiles[$u->uid] ?? null; @endphp
                        <div class="ha-snap">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-[color:var(--text-strong)]">{{ $p['nama'] ?? $u->email }}</p>
                                <p class="truncate text-xs text-[color:var(--text-muted)]">
                                    {{ $u->email }} · {{ $p['role'] ?? $u->role ?? 'tanpa peran' }}
                                    · {{ $u->last_sign_in_at ? 'login ' . $u->last_sign_in_at->diffForHumans() : 'belum pernah login' }}
                                </p>
                            </div>
                            <div class="ha-app-actions">
                                <details class="ha-inline">
                                    <summary class="ha-act">Ganti sandi</summary>
                                    <form method="POST" action="{{ route('hosted-apps.admin.db.users.password', [$app, $u->id]) }}" class="ha-inline-form">
                                        @csrf @method('PUT')
                                        <input type="text" name="password_{{ $u->id }}" minlength="6" required class="rk-input" placeholder="Sandi baru (min. 6)" autocomplete="off">
                                        <button type="submit" class="ha-act">Simpan</button>
                                    </form>
                                </details>
                                <form method="POST" action="{{ route('hosted-apps.admin.db.users.destroy', [$app, $u->id]) }}" onsubmit="return confirm(@js('Hapus akun ' . $u->email . '? Data yang pernah dibuatnya tetap ada.'));">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="ha-act is-danger" aria-label="Hapus akun {{ $u->email }}">
                                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            <details class="ha-more mt-4">
                <summary>Tambah akun</summary>
                <form method="POST" action="{{ route('hosted-apps.admin.db.users.store', $app) }}" class="mt-3 grid grid-cols-1 items-end gap-3 md:grid-cols-[1.3fr_1.3fr_1fr_1fr_auto]">
                    @csrf
                    <div><label class="rk-label" for="ha-ue">Email</label><input id="ha-ue" type="email" name="email" value="{{ old('email') }}" required class="rk-input"></div>
                    <div><label class="rk-label" for="ha-un">Nama</label><input id="ha-un" name="nama" value="{{ old('nama') }}" class="rk-input"></div>
                    <div><label class="rk-label" for="ha-up">Kata sandi</label><input id="ha-up" type="text" name="password" minlength="6" required class="rk-input" autocomplete="off"></div>
                    <div><label class="rk-label" for="ha-ur">Peran</label><input id="ha-ur" name="role" value="{{ old('role') }}" class="rk-input ha-mono" placeholder="mis. pegawai" list="ha-roles"></div>
                    <button type="submit" class="rk-btn rk-btn-ghost">Tambah</button>
                    @if($haPack && $haPack->key() === 'simpati')
                        <datalist id="ha-roles">@foreach(\App\Services\HostedDb\Packs\SimpatiPack::ROLES as $r)<option value="{{ $r }}">@endforeach</datalist>
                    @endif
                </form>
            </details>
        </section>

        {{-- ================= Import / copy ================= --}}
        <section class="ha-card ha-section rk-animate mt-5">
            <div class="ha-section-head">
                <span class="ha-step">5</span>
                <div>
                    <h2 class="ha-section-title">Impor &amp; Salin Data</h2>
                    <p class="ha-section-sub">Sebelum impor atau salin, data yang ada <b>selalu disimpan dulu</b> sebagai salinan otomatis (bagian 2), jadi bisa dipulihkan.</p>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <form method="POST" action="{{ route('hosted-apps.admin.db.import', $app) }}" enctype="multipart/form-data" class="ha-subcard" data-ha-import>
                    @csrf
                    <h3 class="text-sm font-bold text-[color:var(--text-strong)]">Impor dari file</h3>
                    <p class="mt-1 text-xs text-[color:var(--text-muted)]">
                        File <b>SQL dari Supabase</b> (skrip instalasi atau dump <span class="ha-mono">pg_dump</span>, .sql / .sql.gz),
                        file "Unduh data" dari RENTAK, atau hasil SQL ekspor di bawah (JSON / CSV).
                    </p>
                    <input type="file" name="import_file" accept=".sql,.gz,.json,.csv,application/sql,application/json,text/csv" required class="rk-input mt-3" data-ha-import-file>
                    @error('import_file')<p class="ha-error">{{ $message }}</p>@enderror

                    <fieldset class="ha-import-mode mt-3" data-ha-import-mode hidden>
                        <legend class="rk-label">Cara impor file SQL</legend>
                        <label class="ha-check">
                            <input type="radio" name="sql_mode" value="merge" checked>
                            <span><b>Tambah &amp; perbarui</b> <span class="text-[color:var(--text-muted)]">· seperti menjalankan file di SQL Editor Supabase: tabel, kunci, dan aturan akses ikut file; data yang sudah ada tetap.</span></span>
                        </label>
                        <label class="ha-check mt-1.5">
                            <input type="radio" name="sql_mode" value="replace">
                            <span><b>Ganti seluruh data</b> <span class="text-[color:var(--text-muted)]">· database aplikasi menjadi persis isi file.</span></span>
                        </label>
                    </fieldset>
                    <button type="submit" class="rk-btn rk-btn-ghost mt-3">Impor</button>

                    <details class="ha-more mt-4">
                        <summary>Cara pindah dari Supabase</summary>
                        <ol class="ha-steps">
                            <li><b>Struktur &amp; aturan:</b> impor file SQL instalasi dari pembuat aplikasi (mis. <span class="ha-mono">00_instalasi_lengkap….sql</span>) dengan <b>Tambah &amp; perbarui</b>. Tabel, kunci, nilai bawaan, aturan akses (RLS), dan data awal ikut file.</li>
                            <li><b>Data &amp; akun produksi:</b> di proyek Supabase buka <b>SQL Editor</b> → <b>New query</b>, tempel SQL di bawah, lalu <b>Run</b>. Hasilnya satu sel <span class="ha-mono">rentak_export</span>.</li>
                            <li>Unduh hasilnya (<b>Export → CSV</b> atau <b>Copy as JSON</b> lalu simpan sebagai file), lalu impor di sini. Aturan dari langkah 1 tetap dipakai.</li>
                        </ol>
                        <p class="text-xs text-[color:var(--text-muted)]">Akun ikut terbawa beserta kata sandinya (tersandi), jadi pengguna tetap login dengan sandi lama. Dump <span class="ha-mono">pg_dump</span> lengkap (struktur + data + <span class="ha-mono">auth.users</span>) juga bisa diimpor langsung sebagai file SQL.</p>
                        <div class="ha-code ha-code-block mt-2">
                            <pre class="ha-mono">{{ \App\Services\HostedDb\DataTransfer::SUPABASE_EXPORT_SQL }}</pre>
                            <button type="button" class="ha-copy" data-copy="{{ \App\Services\HostedDb\DataTransfer::SUPABASE_EXPORT_SQL }}">{!! $haCopyIcon !!}<span data-copy-label>Salin SQL</span></button>
                        </div>
                    </details>
                </form>

                <form method="POST" action="{{ route('hosted-apps.admin.db.copy', $app) }}" class="ha-subcard"
                      onsubmit="return confirm('Ganti SELURUH data aplikasi ini dengan salinan data aplikasi yang dipilih? Aplikasi sumber tidak berubah.');">
                    @csrf
                    <h3 class="text-sm font-bold text-[color:var(--text-strong)]">Salin data dari aplikasi lain</h3>
                    <p class="mt-1 text-xs text-[color:var(--text-muted)]">Untuk menguji versi baru dengan data asli: upload versi baru sebagai aplikasi terpisah (mis. <span class="ha-mono">simpati-uji</span>), lalu salin data produksi ke sini. Data produksi tidak tersentuh.</p>
                    <select name="source_app" class="rk-input mt-3" required>
                        <option value="">Pilih aplikasi sumber…</option>
                        @foreach($sources as $s)
                            <option value="{{ $s->id }}">{{ $s->name }} · {{ $s->path() }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="rk-btn rk-btn-ghost mt-3" @disabled($sources->isEmpty())>Salin ke aplikasi ini</button>
                    @if($sources->isEmpty())<p class="ha-hint">Belum ada aplikasi lain yang memakai Database RENTAK.</p>@endif
                </form>
            </div>
        </section>

        {{-- ================= Settings ================= --}}
        <section class="ha-card ha-section rk-animate mt-5">
            <div class="ha-section-head">
                <span class="ha-step">6</span>
                <div><h2 class="ha-section-title">Pengaturan</h2></div>
            </div>
            <form method="POST" action="{{ route('hosted-apps.admin.db.settings', $app) }}" class="grid grid-cols-1 items-end gap-4 md:grid-cols-[1fr_1fr_auto]">
                @csrf
                <div>
                    <label for="ha-pack2" class="rk-label">Fungsi khusus aplikasi</label>
                    <select id="ha-pack2" name="function_pack" class="rk-input">
                        <option value="">Tanpa fungsi khusus (hanya tabel)</option>
                        @foreach($packs as $key => $label)
                            <option value="{{ $key }}" @selected($app->dbSetting('function_pack') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="ha-rs" class="rk-label">Sumber peran pengguna</label>
                    <input id="ha-rs" name="role_source" value="{{ old('role_source', $app->dbSetting('role_source')) }}" class="rk-input ha-mono" placeholder="profiles.role">
                    <p class="ha-hint">Tabel.kolom berisi peran tiap akun (baris dengan id = id akun). Kosong = peran di akun.</p>
                </div>
                <button type="submit" class="rk-btn rk-btn-ghost">Simpan</button>
            </form>

            @if($haPack && $haPack->notes())
                <div class="ha-alert ha-alert-warn mt-5">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
                    <div class="text-[0.82rem]">
                        <p class="font-semibold">Perlu dicek sebelum dipakai produksi ({{ $haPack->label() }})</p>
                        <ul class="mt-1 list-disc pl-5">@foreach($haPack->notes() as $note)<li>{{ $note }}</li>@endforeach</ul>
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('hosted-apps.admin.db.disable', $app) }}" class="mt-5" onsubmit="return confirm('Matikan database aplikasi ini? Aplikasi tidak bisa membaca/menyimpan data sampai diaktifkan lagi. Datanya tetap tersimpan.');">
                @csrf
                <button type="submit" class="ha-act is-danger">Matikan database (data tetap tersimpan)</button>
            </form>
        </section>
    @endunless
@endsection

@section('ha-scripts')
@include('hosted-apps.admin._firewall-check')
<script>
    // "Cek firewall" box (the probes: _firewall-check.blade.php).
    (function () {
        var box = document.querySelector('[data-ha-fw]');
        if (!box) return;
        var base = box.getAttribute('data-base');
        var statusEl = box.querySelector('[data-ha-fw-status]');
        var list = box.querySelector('[data-ha-fw-list]');
        var runBtn = box.querySelector('[data-ha-fw-run]');

        function run() {
            runBtn.disabled = true;
            statusEl.className = 'ha-fw-status';
            statusEl.textContent = 'Mengecek firewall…';
            list.hidden = true;
            return window.haFirewallCheck(base).then(function (results) {
                var bad = results.filter(function (r) { return !r.ok; });
                list.innerHTML = '';
                results.forEach(function (r) {
                    var li = document.createElement('li');
                    li.className = r.ok ? 'is-ok' : 'is-bad';
                    li.textContent = r.label + (r.ok ? '' : ' — ' + (r.status ? 'diblokir (HTTP ' + r.status + ')' : 'koneksi diputus sebelum sampai ke RENTAK'));
                    list.appendChild(li);
                });
                list.hidden = false;
                statusEl.className = 'ha-fw-status ' + (bad.length ? 'is-bad' : 'is-ok');
                statusEl.textContent = bad.length
                    ? 'Firewall memblokir ' + bad.length + ' dari ' + results.length + ' jenis panggilan. Tambahkan pengecualian untuk alamat yang berisi /_db/ di Cloudflare / SafeLine (docs/DEPLOYMENT.md §4f), lalu cek lagi.'
                    : 'Lolos: firewall di domain ini tidak menghalangi panggilan database aplikasi.';
                runBtn.disabled = false;

                return results;
            });
        }

        runBtn.addEventListener('click', run);

        // Turning the switch on runs the check first and warns if anything was blocked.
        var form = document.querySelector('[data-ha-switch]');
        if (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var message = form.getAttribute('data-confirm');
                if (form.getAttribute('data-turning-on') !== '1') {
                    if (confirm(message)) form.submit();
                    return;
                }
                run().then(function (results) {
                    if (confirm(window.haFirewallWarning(results) + message)) form.submit();
                });
            });
        }
    })();

    // Import form: the SQL options show for .sql / .gz files, and the confirmation says what happens.
    (function () {
        var form = document.querySelector('[data-ha-import]');
        if (!form) return;
        var file = form.querySelector('[data-ha-import-file]');
        var modes = form.querySelector('[data-ha-import-mode]');
        var isSql = function () { return /\.(sql|gz)$/i.test(file.value || ''); };
        file.addEventListener('change', function () { modes.hidden = !isSql(); });
        form.addEventListener('submit', function (e) {
            var mode = (form.querySelector('input[name=sql_mode]:checked') || {}).value;
            var message = isSql() && mode === 'merge'
                ? 'Terapkan file SQL ke database aplikasi ini? Tabel, kunci, dan aturan akses mengikuti file, barisnya ditambahkan; data lain tetap. Data sekarang disimpan dulu sebagai salinan otomatis.'
                : 'Ganti SELURUH data aplikasi ini dengan isi file? Data sekarang disimpan dulu sebagai salinan otomatis.';
            if (!confirm(message)) e.preventDefault();
        });
    })();
</script>
@endsection
