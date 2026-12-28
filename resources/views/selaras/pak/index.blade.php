@extends('selaras.layout')
@use('App\Services\Selaras\Format')
@section('title', 'PAK — SELARAS')
@section('judul', $kelola ? 'Buat Penetapan Angka Kredit' : 'Penetapan Angka Kredit')
@section('ket', $kelola ? 'Predikat SKP dihitung menjadi angka kredit, lalu dicetak sesuai format Peraturan BKN Nomor 3 Tahun 2023.' : 'PAK yang sudah dibuat Subbagian Umum.')

@section('selaras')
<div class="sl-stack">
@if($kelola)
    @if($errors->any())
        <div class="sl-note is-warn" role="alert" style="margin:0">@include('selaras._ikon', ['n' => 'alert'])<div>@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div></div>
    @endif
    @if($pegawai->isEmpty())
        <div class="sl-card sl-empty"><h2>Belum ada data pegawai</h2><p style="margin:.6rem 0 1.2rem">Isi data pegawai dulu sebelum membuat PAK.</p><a class="rk-btn rk-btn-primary" href="{{ route('selaras.pegawai') }}#impor">Impor dari Excel</a></div>
    @else
    <form method="POST" action="{{ route('selaras.pak.store') }}" class="sl-grid sl-main-side" id="form-pak">
        @csrf
        <section class="sl-card sl-form">
            <div><label class="rk-label" for="pg">Pegawai</label>
                <select class="rk-input" id="pg" name="selaras_pegawai_id" required><option value="">Pilih pegawai</option>
                    @foreach($pegawai as $p)<option value="{{ $p->id }}" @selected($pilih?->id === $p->id) data-koef="{{ $p->koefisien }}" data-url="{{ route('selaras.pak.ak-lama', $p) }}" data-pak="{{ json_encode($p->pak->map->only(['tahun', 'bulan_awal', 'bulan_akhir', 'predikat', 'nomor', 'nomor_konversi', 'ak_lama'])) }}">{{ $p->nama }}, {{ $p->namaJabatan() }}{{ $p->pak->contains('tahun', $tahun) ? ' (PAK '.$tahun.' sudah ada)' : '' }}</option>@endforeach
                </select></div>
            <div class="sl-grid sl-3">
                <div><label class="rk-label" for="tahun">Tahun</label><input class="rk-input" type="number" id="tahun" name="tahun" min="2023" max="2100" value="{{ old('tahun', $tahun) }}" required></div>
                <div><label class="rk-label" for="b1">Dari bulan</label><select class="rk-input" id="b1" name="bulan_awal">@foreach(Format::bulan() as $i => $b)<option value="{{ $i }}" @selected(old('bulan_awal', 1) == $i)>{{ $b }}</option>@endforeach</select></div>
                <div><label class="rk-label" for="b2">Sampai bulan</label><select class="rk-input" id="b2" name="bulan_akhir">@foreach(Format::bulan() as $i => $b)<option value="{{ $i }}" @selected(old('bulan_akhir', 12) == $i)>{{ $b }}</option>@endforeach</select></div>
            </div>
            <div class="sl-grid sl-2">
                <div><label class="rk-label" for="predikat">Predikat kinerja SKP</label><select class="rk-input" id="predikat" name="predikat">@foreach(config('selaras.predikat') as $n => $persen)<option value="{{ $n }}" data-persen="{{ $persen }}" @selected(old('predikat', 'Baik') === $n)>{{ $n }} ({{ $persen }}%)</option>@endforeach</select></div>
                <div><label class="rk-label" for="lama">AK lama (sebelum periode ini)</label><input class="rk-input" type="number" step="0.001" min="0" id="lama" name="ak_lama" value="{{ old('ak_lama') }}" required><p class="sl-hint" id="lama-ket"></p></div>
            </div>
            <div class="sl-grid sl-2">
                <div><label class="rk-label" for="nomor">Nomor PAK</label><input class="rk-input" id="nomor" name="nomor" value="{{ old('nomor') }}" maxlength="100"><p class="sl-hint">Boleh dikosongkan dan diisi nanti.</p></div>
                <div><label class="rk-label" for="nomor_konversi">Nomor konversi predikat</label><input class="rk-input" id="nomor_konversi" name="nomor_konversi" value="{{ old('nomor_konversi') }}" maxlength="100"></div>
                <div><label class="rk-label" for="tanggal">Tanggal penetapan</label><input class="rk-input" type="date" id="tanggal" name="tanggal" value="{{ old('tanggal', now('Asia/Jakarta')->toDateString()) }}" required></div>
                <div><label class="rk-label" for="pj">Jabatan penanda tangan</label><input class="rk-input" id="pj" name="pejabat_jabatan" value="{{ old('pejabat_jabatan', $pejabat['jabatan']) }}" maxlength="255"></div>
                <div><label class="rk-label" for="pn">Nama penanda tangan</label><input class="rk-input" id="pn" name="pejabat_nama" value="{{ old('pejabat_nama', $pejabat['nama']) }}" required maxlength="255"></div>
                <div><label class="rk-label" for="pp">NIP penanda tangan</label><input class="rk-input" id="pp" name="pejabat_nip" value="{{ old('pejabat_nip', $pejabat['nip']) }}" inputmode="numeric" maxlength="18"></div>
            </div>
        </section>
        <section class="sl-card sl-form">
            <h2>Hasil hitung</h2>
            <div class="sl-calc" aria-live="polite">
                <div><span>AK lama</span><b id="h-lama">–</b></div>
                <div><span id="h-rumus">AK konversi</span><b id="h-baru">–</b></div>
                <div class="sum"><span>Jumlah kumulatif</span><b id="h-total">–</b></div>
            </div>
            <p class="sl-hint">Bila periode ini mencapai bulan terakhir data pegawai, jumlah ini juga menjadi angka kredit terbarunya.</p>
            <button class="rk-btn rk-btn-primary">Simpan PAK</button>
        </section>
    </form>
    @endif
@endif
    <section class="sl-card sl-flush">
        <div class="sl-card-head"><div><h2>PAK tersimpan</h2></div></div>
        @include('selaras.pak._tabel', ['pak' => $pak, 'denganNama' => true, 'kelola' => $kelola])
    </section>
</div>
@if($kelola && $pegawai->isNotEmpty())
<script>
(function () {
    var el = function (id) { return document.getElementById(id); }, urut = 0;
    function angka(n) { return n.toLocaleString('id-ID', { minimumFractionDigits: 3, maximumFractionDigits: 3 }); }
    function pilihan() { return el('pg').selectedOptions[0]; }
    function hitung() {
        var o = pilihan(), koef = +o.dataset.koef, n = el('b2').value - el('b1').value + 1, persen = +el('predikat').selectedOptions[0].dataset.persen;
        if (!o.value || n < 1 || el('lama').value === '') { ['h-lama', 'h-baru', 'h-total'].forEach(function (i) { el(i).textContent = '–'; }); return; }
        // Same rounding as HitungPak::konversi on the server, which has the final say.
        var baru = Math.round((n / 12 * persen / 100 * koef + 1e-9) * 1000) / 1000, lama = +el('lama').value;
        el('h-rumus').textContent = 'AK konversi (' + n + '/12 × ' + persen + '% × ' + koef.toLocaleString('id-ID') + ')';
        el('h-lama').textContent = angka(lama); el('h-baru').textContent = angka(baru); el('h-total').textContent = angka(lama + baru);
    }
    function tersimpan() {
        var o = pilihan();
        return o.value ? JSON.parse(o.dataset.pak).find(function (x) { return x.tahun == el('tahun').value && x.bulan_awal == el('b1').value && x.bulan_akhir == el('b2').value; }) : null;
    }
    function ambil() {
        var o = pilihan(), ini = ++urut, ada = tersimpan();
        el('lama-ket').textContent = '';
        if (!o.value) { el('lama').value = ''; return hitung(); }
        if (ada) {
            el('lama').value = ada.ak_lama; el('predikat').value = ada.predikat; el('nomor').value = ada.nomor || ''; el('nomor_konversi').value = ada.nomor_konversi || '';
            el('lama-ket').textContent = 'PAK periode ini sudah ada. Menyimpan akan menggantinya.';
            return hitung();
        }
        fetch(o.dataset.url + '?tahun=' + el('tahun').value + '&bulan_awal=' + el('b1').value, { headers: { Accept: 'application/json' } })
            .then(function (r) { if (!r.ok) throw 0; return r.json(); })
            .then(function (d) {
                if (ini !== urut) return;
                el('lama').value = d.ak_lama;
                el('lama-ket').textContent = d.ak_lama === d.ak ? 'Angka kredit per ' + d.ak_per + '.' : 'Dari ' + d.ak.toLocaleString('id-ID') + ' per ' + d.ak_per + ', dikurangi bagian periode ini yang sudah termasuk di dalamnya.';
                hitung();
            })
            .catch(function () { if (ini === urut) { el('lama').value = ''; el('lama-ket').textContent = 'AK lama tidak dapat dihitung otomatis. Isi manual.'; hitung(); } });
    }
    ['pg', 'tahun', 'b1', 'b2'].forEach(function (i) { el(i).addEventListener('change', ambil); });
    ['predikat', 'lama'].forEach(function (i) { el(i).addEventListener('input', hitung); });
    if (el('lama').value === '') ambil(); else hitung();
})();
</script>
@endif
@endsection
