@extends('hosted-apps.admin.layout')

@section('title', $table->name . ' · ' . $app->name . ' — RENTAK')

@php
    $haOps = ['select' => 'Lihat data', 'insert' => 'Tambah data', 'update' => 'Ubah data', 'delete' => 'Hapus data'];
    $haDefaults = collect($table->defaults ?? [])->map(fn ($v, $k) => $k . ' = ' . (is_string($v) && in_array($v, ['now()', 'today()', 'auth.uid()', 'auth.email()', 'uuid()'], true) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))->implode("\n");
    $haUnique = collect($table->unique_keys ?? [])->map(fn ($cols) => implode(', ', (array) $cols))->implode("\n");
    $haPretty = fn ($json) => json_encode(json_decode($json), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    $haPreview = function ($json) {
        $row = (array) json_decode($json, true);
        return collect($row)->take(5)->map(fn ($v, $k) => $k . ': ' . \Illuminate\Support\Str::limit(is_scalar($v) || $v === null ? var_export($v, true) : json_encode($v, JSON_UNESCAPED_UNICODE), 40))->implode('  ·  ');
    };
@endphp

@section('ha-content')
    <a href="{{ route('hosted-apps.admin.db.show', $app) }}" class="inline-flex items-center gap-2 text-sm font-medium text-[color:var(--text-muted)] transition-colors hover:text-brand-600 dark:hover:text-brand-300">
        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
        Database {{ $app->name }}
    </a>

    <div class="rk-animate mt-4">
        <span class="rk-eyebrow">Tabel</span>
        <h1 class="rk-display ha-mono mt-2 text-2xl font-bold text-[color:var(--text-strong)]">{{ $table->name }}</h1>
        <p class="mt-1 text-sm text-[color:var(--text-muted)]">{{ number_format($total, 0, ',', '.') }} baris · kunci <span class="ha-mono">{{ $table->primary_key }}</span></p>
    </div>

    @if($errors->any())
        <div class="ha-alert ha-alert-error mt-5">
            <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <ul class="list-disc pl-5 text-[0.84rem]">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif

    {{-- ================= Settings ================= --}}
    <form method="POST" action="{{ route('hosted-apps.admin.db.tables.update', [$app, $table->name]) }}" class="ha-card rk-animate mt-6">
        @csrf @method('PUT')
        <section class="ha-section">
            <div class="ha-section-head">
                <span class="ha-step">1</span>
                <div>
                    <h2 class="ha-section-title">Kunci, keunikan &amp; nilai bawaan</h2>
                    <p class="ha-section-sub">Sama seperti pengaturan kolom di Supabase. Kolom lain tidak perlu didaftarkan.</p>
                </div>
            </div>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <div>
                    <label class="rk-label" for="ha-pk">Kolom kunci</label>
                    <input id="ha-pk" name="primary_key" value="{{ old('primary_key', $table->primary_key) }}" class="rk-input ha-mono" required>
                    <p class="ha-hint">Gabungan ditulis "jenis, tahun".</p>
                </div>
                <div>
                    <label class="rk-label" for="ha-it">Jenis kunci</label>
                    <select id="ha-it" name="id_type" class="rk-input">
                        @foreach(['bigint' => 'Angka otomatis (1, 2, 3…)', 'uuid' => 'UUID otomatis', 'manual' => 'Diisi aplikasi'] as $v => $l)
                            <option value="{{ $v }}" @selected(old('id_type', $table->id_type) === $v)>{{ $l }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="rk-label" for="ha-ni">Angka berikutnya</label>
                    <input id="ha-ni" type="number" min="1" name="next_id" value="{{ old('next_id', $table->next_id) }}" class="rk-input">
                    <p class="ha-hint">Dipakai bila jenis kunci "angka otomatis".</p>
                </div>
                <div>
                    <label class="rk-label" for="ha-uq">Kolom harus unik</label>
                    <textarea id="ha-uq" name="unique_keys" rows="3" class="rk-input ha-mono" placeholder="nama&#10;jenis, tahun">{{ old('unique_keys', $haUnique) }}</textarea>
                    <p class="ha-hint">Satu aturan per baris.</p>
                </div>
                <div class="md:col-span-2">
                    <label class="rk-label" for="ha-df">Nilai bawaan saat data baru dibuat</label>
                    <textarea id="ha-df" name="defaults" rows="3" class="rk-input ha-mono" placeholder="dibuat_pada = now()&#10;dibuat_oleh = auth.uid()&#10;aktif = true">{{ old('defaults', $haDefaults) }}</textarea>
                    <p class="ha-hint"><span class="ha-mono">kolom = nilai</span> per baris. Nilai: <span class="ha-mono">now()</span>, <span class="ha-mono">today()</span>, <span class="ha-mono">auth.uid()</span> (id pengguna), <span class="ha-mono">uuid()</span>, atau JSON (<span class="ha-mono">true</span>, <span class="ha-mono">0</span>, <span class="ha-mono">"teks"</span>).</p>
                </div>
            </div>
        </section>

        <section class="ha-section">
            <div class="ha-section-head">
                <span class="ha-step">2</span>
                <div>
                    <h2 class="ha-section-title">Hak akses</h2>
                    <p class="ha-section-sub">Pengganti "RLS" Supabase. Ditolak = data tidak terlihat / tidak berubah, seperti di Supabase.</p>
                </div>
            </div>
            <div class="ha-access">
                @foreach($haOps as $op => $label)
                    @php $f = $table->ruleForm($op); $mode = old("access.$op.mode", $f['mode']); @endphp
                    <div class="ha-access-row" data-access>
                        <span class="ha-access-op">{{ $label }}</span>
                        <select name="access[{{ $op }}][mode]" class="rk-input" data-access-mode>
                            <option value="public" @selected($mode === 'public')>Publik (tanpa login)</option>
                            <option value="auth" @selected($mode === 'auth')>Semua yang login</option>
                            <option value="rules" @selected($mode === 'rules')>Role / pemilik tertentu</option>
                            <option value="none" @selected($mode === 'none')>Tidak boleh (hanya fungsi)</option>
                        </select>
                        <input name="access[{{ $op }}][roles]" value="{{ old("access.$op.roles", $f['roles']) }}" class="rk-input ha-mono" placeholder="role, mis. admin, pegawai_bmn" data-access-extra>
                        <input name="access[{{ $op }}][owner]" value="{{ old("access.$op.owner", $f['owner']) }}" class="rk-input ha-mono" placeholder="kolom pemilik, mis. dibuat_oleh atau pembuat=nama" data-access-extra>
                    </div>
                @endforeach
            </div>
            <p class="ha-hint">"Pemilik" = pengguna yang id-nya tersimpan di kolom itu (mis. pembuat data).</p>
        </section>

        <div class="ha-form-foot">
            <button type="submit" class="rk-btn rk-btn-primary">Simpan pengaturan tabel</button>
        </div>
    </form>

    {{-- ================= Rows ================= --}}
    <section class="ha-card ha-section rk-animate mt-5">
        <div class="ha-section-head">
            <span class="ha-step">3</span>
            <div class="min-w-0 flex-1">
                <h2 class="ha-section-title">Isi tabel</h2>
                <p class="ha-section-sub">Perbaikan langsung oleh IT Staff (aturan akses dan fungsi aplikasi tidak berlaku di sini). Simpan Data Prod dulu sebelum perubahan besar.</p>
            </div>
        </div>

        <form method="GET" class="ha-toolbar mb-4">
            <label class="ha-search">
                <span class="sr-only">Cari isi</span>
                <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <input type="search" name="q" value="{{ $search }}" class="rk-input" placeholder="Cari teks di isi baris…">
            </label>
            <button type="submit" class="rk-btn rk-btn-ghost">Cari</button>
        </form>

        <details class="ha-more mb-4" @if($errors->has('row_json')) open @endif>
            <summary>Tambah baris</summary>
            <form method="POST" action="{{ route('hosted-apps.admin.db.rows.store', [$app, $table->name]) }}" class="mt-3">
                @csrf
                <textarea name="row_json" rows="5" class="rk-input ha-mono" placeholder='{"nama": "…"}'>{{ old('row_json') }}</textarea>
                <button type="submit" class="ha-act mt-2">Tambah</button>
            </form>
        </details>

        @if($rows->isEmpty())
            <p class="ha-empty-line">{{ $search !== '' ? 'Tidak ada baris yang cocok.' : 'Tabel ini masih kosong.' }}</p>
        @else
            <div class="ha-rows">
                @foreach($rows as $r)
                    <details class="ha-row" @if($errors->has('row_json_' . $r->id)) open @endif>
                        <summary>
                            <span class="ha-mono ha-row-key">{{ \Illuminate\Support\Str::limit($r->row_key, 40) }}</span>
                            <span class="ha-row-preview ha-mono">{{ $haPreview($r->data) }}</span>
                        </summary>
                        <form method="POST" action="{{ route('hosted-apps.admin.db.rows.update', [$app, $table->name, $r->id]) }}">
                            @csrf @method('PUT')
                            <textarea name="row_json_{{ $r->id }}" rows="{{ min(18, substr_count($haPretty($r->data), "\n") + 2) }}" class="rk-input ha-mono">{{ old('row_json_' . $r->id, $haPretty($r->data)) }}</textarea>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button type="submit" class="ha-act">Simpan baris</button>
                            </div>
                        </form>
                        <form method="POST" action="{{ route('hosted-apps.admin.db.rows.destroy', [$app, $table->name, $r->id]) }}" class="mt-2" onsubmit="return confirm('Hapus baris ini?');">
                            @csrf @method('DELETE')
                            <button type="submit" class="ha-act is-danger">Hapus baris</button>
                        </form>
                    </details>
                @endforeach
            </div>
            <div class="mt-4">{{ $rows->onEachSide(1)->links() }}</div>
        @endif
    </section>

    <form method="POST" action="{{ route('hosted-apps.admin.db.tables.destroy', [$app, $table->name]) }}" class="mt-5"
          onsubmit="return confirm(@js('Hapus tabel ' . $table->name . ' beserta ' . $total . ' barisnya? Isinya disimpan dulu sebagai salinan otomatis.'));">
        @csrf @method('DELETE')
        <button type="submit" class="ha-act is-danger">Hapus tabel ini</button>
    </form>
@endsection

@section('ha-scripts')
<script>
    // Roles / owner inputs only for "Role / pemilik tertentu".
    document.querySelectorAll('[data-access]').forEach(function (row) {
        var mode = row.querySelector('[data-access-mode]');
        var sync = function () { row.querySelectorAll('[data-access-extra]').forEach(function (i) { i.hidden = mode.value !== 'rules'; }); };
        mode.addEventListener('change', sync); sync();
    });
</script>
@endsection
