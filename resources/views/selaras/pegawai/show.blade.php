@extends('selaras.layout')
@use('App\Services\Selaras\Format')
@use('App\Services\Selaras\Capaian')
@section('title', ($pribadi ? 'Angka kredit saya' : $p->nama).' — SELARAS')
@section('judul', $pribadi ? 'Angka kredit saya' : 'Detail pegawai')
@section('ket', 'Data per '.Format::bulanTahun($p->ak_per).'. Perkiraan dihitung dengan anggapan SKP berikutnya Baik.')
@php
    // The personal page never shows edit buttons, not even to the manager.
    $kelola = ! $pribadi && \App\Services\Selaras\Akses::kelola(auth()->user());
@endphp
@section('aksi')
    @if($kelola)
        <button type="button" class="rk-btn rk-btn-ghost" data-ak="{{ route('selaras.pegawai.ak', $p) }}" data-nama="{{ $p->nama }}" data-nilai="{{ $p->angka_kredit }}" data-per="{{ $p->ak_per->format('Y-m') }}">Ubah AK</button>
        <a href="{{ route('selaras.pegawai.edit', $p) }}" class="rk-btn rk-btn-ghost">Ubah data</a>
        <a href="{{ route('selaras.pak', ['pegawai' => $p->id]) }}" class="rk-btn rk-btn-primary">Buat PAK</a>
    @endif
@endsection

@section('selaras')
@php
    $c = $p->capaian();
    $sJ = $c->statusJenjang();
    $sP = $c->statusPangkat();
@endphp
@if(! $pribadi && $p->user_id === auth()->id())
    <div class="sl-note">@include('selaras._ikon', ['n' => 'info'])<div>Ini data Anda sendiri, dibuka dari daftar semua pegawai. <a href="{{ route('selaras.saya') }}">Buka angka kredit saya</a></div></div>
@endif
@if($catatan)
    <div class="sl-note is-warn">@include('selaras._ikon', ['n' => 'alert'])<div><strong>Perlu dicek.</strong> {{ $catatan }}</div></div>
@endif
@if($errors->any())
    <div class="sl-note is-warn" role="alert">@include('selaras._ikon', ['n' => 'alert'])<div>@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div></div>
@endif

<div class="sl-stack">
    <section class="sl-card sl-id">
        <span class="rk-avatar" aria-hidden="true">{{ $p->inisial() }}</span>
        <div class="grow">
            <h2 style="font-size:1.45rem;font-weight:800">{{ $p->nama }}</h2>
            <div class="meta"><span>{{ $p->namaJabatan() }}</span><span>{{ $p->namaPangkat() }} ({{ $p->golongan }})</span><span>NIP {{ $p->nip }}</span></div>
        </div>
    </section>

    <div class="sl-grid sl-4">
        <div class="sl-card sl-stat"><p class="k">Angka kredit saat ini</p><p class="v">{{ Format::ak($c->ak) }}</p><p class="d">Kumulatif s.d. {{ Format::bulanTahun($p->ak_per) }}</p></div>
        <div class="sl-card sl-stat"><p class="k">Target kenaikan pangkat</p><p class="v">{{ $sP === Capaian::PUNCAK ? '–' : Format::ak($p->target_pangkat) }}</p>
            <p class="d">@if($sP === Capaian::PUNCAK) Pangkat puncak @elseif(! $p->target_pangkat) Belum diisi @elseif($c->kurangPangkat() > 0) Kurang {{ Format::ak($c->kurangPangkat()) }} AK @else Angka kredit terpenuhi @endif</p></div>
        <div class="sl-card sl-stat"><p class="k">Target kenaikan jenjang</p><p class="v">{{ $sJ === Capaian::PUNCAK ? '–' : Format::ak($p->target_jenjang) }}</p>
            <p class="d">@if($sJ === Capaian::PUNCAK) Jenjang puncak @elseif(! $p->target_jenjang) Belum diisi @elseif($c->kurangJenjang() > 0) Kurang {{ Format::ak($c->kurangJenjang()) }} AK @else Angka kredit terpenuhi @endif</p></div>
        <div class="sl-card sl-stat"><p class="k">Tambahan per tahun</p><p class="v">{{ Format::ak($p->koefisien) }}</p><p class="d">Bila SKP berpredikat Baik</p></div>
    </div>

    <div class="sl-grid sl-main-side">
        <div class="sl-grid sl-half" style="align-items:stretch">
            <section class="sl-card sl-track" style="align-content:start">
                <div class="sl-track-top"><div><h3>Kenaikan pangkat</h3><p class="sl-sub">{{ $c->golonganBerikut ? config('selaras.pangkat.'.$c->golonganBerikut).' ('.$c->golonganBerikut.')' : 'Sudah di pangkat puncak' }}</p></div>@include('selaras._pill', ['status' => $sP, 'jenjang' => false])</div>
                @if($sP !== Capaian::PUNCAK)
                    <div class="sl-progress">@include('selaras._bar', ['persen' => $c->persenPangkat(), 'nama' => 'Progres kenaikan pangkat'])<b>{{ $c->persenPangkat() }}%</b></div>
                    <dl class="sl-dl">
                        <div><dt>Angka kredit</dt><dd>{{ Format::ak($c->ak) }} dari {{ Format::ak($p->target_pangkat) }}</dd></div>
                        <div><dt>Genap 2 tahun di {{ $p->golongan }}</dt><dd>{{ $c->masaPangkatCukup() ? 'Terpenuhi' : Format::tanggal($c->masaPangkatPada()) }}</dd></div>
                        @if($sP === Capaian::JENJANG_DULU)
                            <div><dt>Didahului</dt><dd>Naik jenjang ke {{ $c->jenjangBerikut }}</dd></div>
                        @elseif($p->target_pangkat)
                            <div><dt>Perkiraan paling cepat</dt><dd>{{ ($k = $c->perkiraanPangkat()) ? Format::bulanTahun($k) : 'Sekarang' }}</dd></div>
                        @endif
                    </dl>
                @endif
            </section>
            <section class="sl-card sl-track" style="align-content:start">
                <div class="sl-track-top"><div><h3>Kenaikan jenjang</h3><p class="sl-sub">{{ $c->jenjangBerikut ? $p->jabatan.' '.$c->jenjangBerikut : 'Sudah di jenjang puncak' }}</p></div>@include('selaras._pill', ['status' => $sJ, 'jenjang' => true])</div>
                @if($sJ !== Capaian::PUNCAK)
                    <div class="sl-progress">@include('selaras._bar', ['persen' => $c->persenJenjang(), 'nama' => 'Progres kenaikan jenjang'])<b>{{ $c->persenJenjang() }}%</b></div>
                    <dl class="sl-dl">
                        <div><dt>Angka kredit</dt><dd>{{ Format::ak($c->ak) }} dari {{ Format::ak($p->target_jenjang) }}</dd></div>
                        @if($p->target_jenjang)<div><dt>Perkiraan AK terpenuhi</dt><dd>{{ ($k = $c->perkiraanJenjang()) ? Format::bulanTahun($k) : 'Sudah' }}</dd></div>@endif
                        <div><dt>Syarat lain</dt><dd>Uji kompetensi, formasi</dd></div>
                    </dl>
                @endif
            </section>
        </div>

        @if($sJ !== Capaian::PUNCAK || $sP !== Capaian::PUNCAK)
        <section class="sl-card" id="simulasi" data-ak="{{ $c->ak }}" data-koef="{{ $p->koefisien }}" data-tahun="{{ $p->ak_per->year }}" data-bulan="{{ $p->ak_per->month }}" data-jenjang="{{ $sJ === Capaian::PUNCAK ? '' : $p->target_jenjang }}" data-pangkat="{{ $sP === Capaian::PUNCAK ? '' : $p->target_pangkat }}">
            <h2>Simulasi mandiri</h2>
            <p class="sl-sub">Bagaimana bila predikat SKP berikutnya berbeda?</p>
            <label class="rk-label" for="sim-predikat" style="margin-top:1rem">Predikat SKP setiap tahun</label>
            <select class="rk-input" id="sim-predikat">@foreach(config('selaras.predikat') as $nama => $persen)<option value="{{ $persen }}" @selected($nama === 'Baik')>{{ $nama }} ({{ $persen }}%)</option>@endforeach</select>
            <dl class="sl-dl" style="margin-top:.8rem">
                <div><dt>Tambahan per tahun</dt><dd id="sim-tambah"></dd></div>
                <div><dt>Akhir <span id="sim-th"></span></dt><dd id="sim-akhir"></dd></div>
                <div><dt>AK pangkat terpenuhi</dt><dd id="sim-pangkat"></dd></div>
                <div><dt>AK jenjang terpenuhi</dt><dd id="sim-jenjang"></dd></div>
            </dl>
            <p class="sl-muted" style="margin-top:.6rem">Hanya perkiraan, tidak mengubah data.</p>
        </section>
        @endif
    </div>

    @if(! $pribadi)
    <section class="sl-card sl-flush">
        <div class="sl-card-head"><div><h2>PAK yang dibuat di SELARAS</h2></div></div>
        @include('selaras.pak._tabel', ['pak' => $p->pak, 'denganNama' => false, 'kelola' => $kelola])
    </section>
    @endif
</div>

@if($kelola) @include('selaras.pegawai._dialog-ak') @endif
<script>
(function () {
    document.querySelectorAll('dialog [data-tutup]').forEach(function (b) { b.addEventListener('click', function () { b.closest('dialog').close(); }); });
    var s = document.getElementById('simulasi');
    if (!s) return;
    var bulan = @json(array_values(\App\Services\Selaras\Format::bulan()));
    var ak = +s.dataset.ak, koef = +s.dataset.koef, th = +s.dataset.tahun, bl = +s.dataset.bulan, sel = document.getElementById('sim-predikat');
    function angka(n) { return n.toLocaleString('id-ID', { maximumFractionDigits: 3 }); }
    function isi(id, t) { document.getElementById(id).textContent = t; }
    function kapan(target, perTahun) {
        if (!target) return '–';
        if (ak >= +target) return 'Sudah';
        // Same rule as Capaian::bulanMenuju on the server.
        var n = Math.max(0, Math.ceil((+target - ak) / (perTahun / 12) - 0.005)), i = th * 12 + bl - 1 + n;
        return bulan[i % 12] + ' ' + Math.floor(i / 12);
    }
    function hitung() {
        var per = koef * sel.value / 100, sisa = 12 - bl, thn = sisa ? th : th + 1;
        isi('sim-tambah', '+' + angka(per)); isi('sim-th', thn);
        isi('sim-akhir', angka(ak + per * (sisa || 12) / 12));
        isi('sim-pangkat', kapan(s.dataset.pangkat, per)); isi('sim-jenjang', kapan(s.dataset.jenjang, per));
    }
    sel.addEventListener('input', hitung); hitung();
})();
</script>
@endsection
