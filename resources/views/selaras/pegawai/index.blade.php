@extends('selaras.layout')
@use('App\Services\Selaras\Format')
@section('title', 'Pegawai — SELARAS')
@section('judul', 'Pegawai')
@section('ket', 'Angka kredit dan target setiap Statistisi dan Pranata Komputer.')
@php($kelola = \App\Services\Selaras\Akses::kelola(auth()->user()))
@section('aksi')
    @if($kelola)
        <button type="button" class="rk-btn rk-btn-ghost" data-buka="dlg-impor">Impor dari Excel</button>
        <a href="{{ route('selaras.pegawai.create') }}" class="rk-btn rk-btn-primary">Tambah pegawai</a>
    @endif
@endsection

@section('selaras')
@if($h = session('selaras_impor'))
    <div class="sl-note is-ok" role="status">@include('selaras._ikon', ['n' => 'ok'])
        <div><strong>Impor selesai (AK per {{ $h['ak_per'] }}).</strong>
            {{ count($h['baru']) }} pegawai baru, {{ count($h['berubah']) }} diperbarui, {{ $h['sama'] }} tidak berubah. {{ $h['lain'] }} baris dilewati karena bukan Statistisi/Pranata Komputer.
            @if($h['berubah'])<ul>@foreach($h['berubah'] as $x)<li>{{ $x }}</li>@endforeach</ul>@endif
        </div>
    </div>
    @foreach([['gagal', 'Baris yang tidak dapat dibaca'], ['catatan', 'Perlu dicek'], ['tanpa_akun', 'Belum terhubung ke akun RENTAK (pilih akunnya lewat Ubah)']] as [$kunci, $judul])
        @if($h[$kunci])
            <div class="sl-note is-warn">@include('selaras._ikon', ['n' => 'alert'])<div><strong>{{ $judul }}</strong><ul>@foreach($h[$kunci] as $x)<li>{{ $x }}</li>@endforeach</ul></div></div>
        @endif
    @endforeach
@endif
@if($errors->any())
    <div class="sl-note is-warn" role="alert">@include('selaras._ikon', ['n' => 'alert'])<div>@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div></div>
@endif

<section class="sl-card sl-flush">
    @if($pegawai->isEmpty())
        <div class="sl-empty"><h2>Belum ada data pegawai</h2>
            @if($kelola)<p style="margin:.6rem 0 1.2rem">Unggah Excel PAK Pegawai, atau tambahkan satu per satu.</p><button type="button" class="rk-btn rk-btn-primary" data-buka="dlg-impor">Impor dari Excel</button>@endif
        </div>
    @else
    <div class="sl-filters">
        <input type="search" class="rk-input" id="f-cari" placeholder="Cari nama atau NIP" aria-label="Cari nama atau NIP">
        <select class="rk-input" id="f-jabatan" aria-label="Jabatan"><option value="">Semua jabatan</option>@foreach($pegawai->pluck('jabatan')->unique()->sort() as $j)<option>{{ $j }}</option>@endforeach</select>
        <select class="rk-input" id="f-jenjang" aria-label="Jenjang"><option value="">Semua jenjang</option>@foreach(array_keys(config('selaras.jenjang')) as $j)@if($pegawai->contains('jenjang', $j))<option>{{ $j }}</option>@endif @endforeach</select>
    </div>
    <div class="sl-scroll">
        <table class="sl-table is-kartu">
            <thead><tr><th>Pegawai</th><th>Jabatan</th><th>Gol.</th><th class="num">AK</th><th>Menuju jenjang</th><th>Perkiraan jenjang</th><th>Perkiraan pangkat</th>@if($kelola)<th><span class="sr-only">Aksi</span></th>@endif</tr></thead>
            <tbody id="daftar">
            @foreach($pegawai as $p)
                @php($c = $p->capaian())
                <tr data-cari="{{ mb_strtolower($p->nama.' '.$p->nip) }}" data-jabatan="{{ $p->jabatan }}" data-jenjang="{{ $p->jenjang }}">
                    <td><a class="sl-person" href="{{ route('selaras.pegawai.show', $p) }}">{{ $p->nama }}</a><span class="muted">{{ $p->nip }}</span>
                        @if($kelola && ! $p->user_id)<br><span class="muted">Belum terhubung ke akun RENTAK</span>@endif</td>
                    <td data-label="Jabatan">{{ $p->jabatan }}<br><span class="muted">{{ $p->jenjang }}</span></td>
                    <td data-label="Golongan">{{ $p->golongan }}</td>
                    <td class="num" data-label="Angka kredit"><strong>{{ Format::ak($c->ak) }}</strong></td>
                    <td data-label="Menuju jenjang"><div class="sl-progress">@include('selaras._bar', ['persen' => $c->persenJenjang(), 'nama' => 'Progres jenjang '.$p->nama])<b>{{ $c->persenJenjang() }}%</b></div><span class="muted">dari {{ Format::ak($p->target_jenjang) }}</span></td>
                    <td data-label="Perkiraan jenjang">@if($k = $c->perkiraanJenjang()){{ Format::bulanTahun($k) }}@else @include('selaras._pill', ['status' => $c->statusJenjang(), 'jenjang' => true])@endif</td>
                    <td data-label="Perkiraan pangkat">@if(in_array($c->statusPangkat(), ['hampir', 'berproses', 'menunggu']) && $k = $c->perkiraanPangkat()){{ Format::bulanTahun($k) }}@else @include('selaras._pill', ['status' => $c->statusPangkat(), 'jenjang' => false])@endif</td>
                    @if($kelola)
                    <td><div class="sl-row-actions">
                        <button type="button" class="sl-mini" data-ak="{{ route('selaras.pegawai.ak', $p) }}" data-nama="{{ $p->nama }}" data-nilai="{{ $p->angka_kredit }}" data-per="{{ $p->ak_per->format('Y-m') }}">Ubah AK</button>
                        <a class="sl-mini" href="{{ route('selaras.pegawai.edit', $p) }}">Ubah</a>
                    </div></td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="sl-empty" id="f-kosong" hidden>Tidak ada pegawai yang cocok.</p>
    </div>
    @endif
</section>

@if($kelola)
    @include('selaras.pegawai._dialog-ak')
    <dialog class="sl-dialog" id="dlg-impor">
        <form method="POST" action="{{ route('selaras.pegawai.import') }}" enctype="multipart/form-data" class="sl-form">
            @csrf
            <h2>Impor dari Excel</h2>
            <p style="font-size:.88rem">Pakai format "PAK Pegawai BPS Kota Batam". Pegawai dicocokkan lewat NIP: yang belum ada ditambahkan, yang sudah ada diperbarui sesuai Excel. Tidak ada yang dihapus.</p>
            <div><label class="rk-label" for="berkas">Berkas Excel (.xlsx)</label><input class="rk-input" type="file" id="berkas" name="berkas" accept=".xlsx" required></div>
            <div class="sl-dialog-foot"><button type="button" class="rk-btn rk-btn-ghost" data-tutup>Batal</button><button class="rk-btn rk-btn-primary">Impor</button></div>
        </form>
    </dialog>
@endif
<script>
(function () {
    var cari = document.getElementById('f-cari'), jab = document.getElementById('f-jabatan'), jen = document.getElementById('f-jenjang');
    if (cari) {
        var saring = function () {
            var q = cari.value.trim().toLowerCase(), n = 0;
            document.querySelectorAll('#daftar tr').forEach(function (tr) {
                var ok = tr.dataset.cari.indexOf(q) > -1 && (!jab.value || tr.dataset.jabatan === jab.value) && (!jen.value || tr.dataset.jenjang === jen.value);
                tr.hidden = !ok; if (ok) n++;
            });
            document.getElementById('f-kosong').hidden = n > 0;
        };
        [cari, jab, jen].forEach(function (el) { el.addEventListener('input', saring); });
    }
    document.querySelectorAll('[data-buka]').forEach(function (b) { b.addEventListener('click', function () { document.getElementById(b.dataset.buka).showModal(); }); });
    document.querySelectorAll('dialog [data-tutup]').forEach(function (b) { b.addEventListener('click', function () { b.closest('dialog').close(); }); });
    if (location.hash === '#impor' && document.getElementById('dlg-impor')) document.getElementById('dlg-impor').showModal();
})();
</script>
@endsection
