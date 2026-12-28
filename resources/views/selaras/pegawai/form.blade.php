@extends('selaras.layout')
@section('title', ($p->exists ? 'Ubah data' : 'Tambah pegawai').' — SELARAS')
@section('judul', $p->exists ? 'Ubah data pegawai' : 'Tambah pegawai')
@section('ket', $p->exists ? $p->nama : 'Untuk Statistisi atau Pranata Komputer yang belum ada di SELARAS.')

@section('selaras')
@php
    $v = fn ($k, $d = null) => old($k, $p->$k ?? $d);
    $tgl = fn ($k, $f = 'Y-m-d') => old($k, $p->$k?->format($f));
@endphp
@if($errors->any())
    <div class="sl-note is-warn" role="alert">@include('selaras._ikon', ['n' => 'alert'])<div>Ada isian yang perlu diperbaiki.</div></div>
@endif
<form method="POST" action="{{ $p->exists ? route('selaras.pegawai.update', $p) : route('selaras.pegawai.store') }}" class="sl-stack" id="form-pegawai">
    @csrf @if($p->exists) @method('PUT') @endif

    <section class="sl-card sl-form">
        <h2>Identitas</h2>
        <div class="sl-grid sl-2">
            <div><label class="rk-label" for="nama">Nama dan gelar</label><input class="rk-input" id="nama" name="nama" value="{{ $v('nama') }}" required maxlength="255">@error('nama')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="nip">NIP</label><input class="rk-input" id="nip" name="nip" value="{{ $v('nip') }}" required inputmode="numeric" maxlength="22"><p class="sl-hint">18 angka. Tanggal lahir dan jenis kelamin di PAK dibaca dari NIP.</p>@error('nip')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="nip_bps">NIP BPS</label><input class="rk-input" id="nip_bps" name="nip_bps" value="{{ $v('nip_bps') }}" maxlength="20">@error('nip_bps')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="user_id">Akun RENTAK</label>
                <select class="rk-input" id="user_id" name="user_id"><option value="">{{ $p->exists ? 'Tidak dihubungkan' : 'Cari otomatis dari nama' }}</option>@foreach($akun as $a)<option value="{{ $a->id }}" @selected($v('user_id') == $a->id)>{{ $a->name }} ({{ $a->email }})</option>@endforeach</select>
                <p class="sl-hint">Pemilik akun ini dapat melihat angka kreditnya sendiri.</p>@error('user_id')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="tempat_lahir">Tempat lahir</label><input class="rk-input" id="tempat_lahir" name="tempat_lahir" value="{{ $v('tempat_lahir') }}" maxlength="100"><p class="sl-hint">Opsional, tampil di PAK.</p></div>
            <div><label class="rk-label" for="karpeg">Nomor seri Karpeg</label><input class="rk-input" id="karpeg" name="karpeg" value="{{ $v('karpeg') }}" maxlength="50"><p class="sl-hint">Opsional, tampil di PAK.</p></div>
            <div><label class="rk-label" for="pendidikan">Pendidikan terakhir</label><input class="rk-input" id="pendidikan" name="pendidikan" value="{{ $v('pendidikan') }}" maxlength="255"></div>
        </div>
    </section>

    <section class="sl-card sl-form">
        <h2>Jabatan dan pangkat</h2>
        <div class="sl-grid sl-2">
            <div><label class="rk-label" for="jabatan">Jabatan</label><select class="rk-input" id="jabatan" name="jabatan" required>@foreach(config('selaras.jabatan') as $j)<option @selected($v('jabatan') === $j)>{{ $j }}</option>@endforeach</select>@error('jabatan')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="jenjang">Jenjang</label><select class="rk-input" id="jenjang" name="jenjang" required><option value="">Pilih jenjang</option>@foreach(array_keys(config('selaras.jenjang')) as $j)<option @selected($v('jenjang') === $j)>{{ $j }}</option>@endforeach</select>@error('jenjang')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="tmt_jabatan">TMT jabatan</label><input class="rk-input" type="date" id="tmt_jabatan" name="tmt_jabatan" value="{{ $tgl('tmt_jabatan') }}">@error('tmt_jabatan')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="golongan">Golongan</label><select class="rk-input" id="golongan" name="golongan" required><option value="">Pilih golongan</option>@foreach(config('selaras.pangkat') as $g => $n)<option value="{{ $g }}" @selected($v('golongan') === $g)>{{ $g }} ({{ $n }})</option>@endforeach</select>@error('golongan')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="tmt_golongan">TMT golongan</label><input class="rk-input" type="date" id="tmt_golongan" name="tmt_golongan" value="{{ $tgl('tmt_golongan') }}" required>@error('tmt_golongan')<p class="sl-err">{{ $message }}</p>@enderror</div>
        </div>
    </section>

    <section class="sl-card sl-form">
        <div><h2>Angka kredit</h2><p class="sl-sub">AK per tahun dan target terisi sendiri menurut aturan saat jenjang atau golongan dipilih, dan tetap bisa diubah.</p></div>
        <div class="sl-grid sl-2">
            <div><label class="rk-label" for="angka_kredit">Angka kredit kumulatif</label><input class="rk-input" type="number" step="0.001" min="0" id="angka_kredit" name="angka_kredit" value="{{ $v('angka_kredit') }}" required>@error('angka_kredit')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="ak_per">Sampai bulan</label><input class="rk-input" type="month" id="ak_per" name="ak_per" value="{{ $tgl('ak_per', 'Y-m') }}" required>@error('ak_per')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="koefisien">AK per tahun (SKP Baik)</label><input class="rk-input" type="number" step="0.001" min="0" id="koefisien" name="koefisien" value="{{ $v('koefisien') }}" required>@error('koefisien')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div></div>
            <div><label class="rk-label" for="target_pangkat">Target kenaikan pangkat</label><input class="rk-input" type="number" step="0.001" min="0" id="target_pangkat" name="target_pangkat" value="{{ $v('target_pangkat') }}">@error('target_pangkat')<p class="sl-err">{{ $message }}</p>@enderror</div>
            <div><label class="rk-label" for="target_jenjang">Target kenaikan jenjang</label><input class="rk-input" type="number" step="0.001" min="0" id="target_jenjang" name="target_jenjang" value="{{ $v('target_jenjang') }}">@error('target_jenjang')<p class="sl-err">{{ $message }}</p>@enderror</div>
        </div>
    </section>

    <div class="sl-actions">
        <button class="rk-btn rk-btn-primary">Simpan</button>
        <a href="{{ $p->exists ? route('selaras.pegawai.show', $p) : route('selaras.pegawai') }}" class="rk-btn rk-btn-ghost">Batal</a>
    </div>
</form>
@if($p->exists)
<form method="POST" action="{{ route('selaras.pegawai.destroy', $p) }}" style="margin-top:2rem" onsubmit="return confirm(@js('Hapus '.$p->nama.' beserta semua PAK-nya dari SELARAS? Tindakan ini tidak dapat dibatalkan.'))">
    @csrf @method('DELETE')
    <button class="rk-btn rk-btn-ghost sl-danger">Hapus pegawai ini</button>
</form>
@endif
<script>
(function () {
    var aturan = @json(config('selaras.jenjang')), el = function (id) { return document.getElementById(id); };
    function isi() {
        var a = aturan[el('jenjang').value];
        if (!a) return;
        el('koefisien').value = a.koefisien;
        el('target_jenjang').value = a.target || '';
        if (el('golongan').value) el('target_pangkat').value = a.golongan[el('golongan').value] || '';
    }
    el('jenjang').addEventListener('change', isi); el('golongan').addEventListener('change', isi);
})();
</script>
@endsection
