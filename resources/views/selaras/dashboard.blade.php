@extends('selaras.layout')
@use('App\Services\Selaras\Format')
@use('App\Services\Selaras\Capaian')
@section('title', 'SELARAS — RENTAK')
@section('judul', 'Angka kredit pejabat fungsional')
@section('ket', 'Capaian Statistisi dan Pranata Komputer BPS Kota Batam menuju kenaikan pangkat dan jenjang.')
@section('aksi')
    @if(\App\Services\Selaras\Akses::kelola(auth()->user()))
        <a href="{{ route('selaras.pak') }}" class="rk-btn rk-btn-primary">Buat PAK</a>
    @endif
@endsection

@section('selaras')
@if($pegawai->isEmpty())
    <div class="sl-card sl-empty">
        <h2>Belum ada data pegawai</h2>
        @if(\App\Services\Selaras\Akses::kelola(auth()->user()))
            <p style="margin:.6rem 0 1.2rem">Unggah Excel PAK Pegawai untuk mengisi data semua Statistisi dan Pranata Komputer sekaligus.</p>
            <a href="{{ route('selaras.pegawai') }}#impor" class="rk-btn rk-btn-primary">Impor dari Excel</a>
        @else
            <p style="margin-top:.6rem">Data akan tampil setelah Subbagian Umum mengisinya.</p>
        @endif
    </div>
@else
    @php
        $total = $pegawai->count();
        $siapJenjang = $pegawai->filter(fn ($p) => $p->capaian()->statusJenjang() === Capaian::SIAP)->count();
        $siapPangkat = $pegawai->filter(fn ($p) => $p->capaian()->statusPangkat() === Capaian::SIAP)->count();
        $perJabatan = $pegawai->countBy('jabatan');
        $maks = max(1, ...array_map('count', array_values($perTahun)));
    @endphp
    <div class="sl-grid sl-4">
        <div class="sl-card sl-stat">
            <p class="k">Statistisi dan Pranata Komputer</p>
            <p class="v">{{ $total }} <small>pegawai</small></p>
            <p class="d">{{ $perJabatan->map(fn ($n, $j) => "$n $j")->implode(', ') }}</p>
        </div>
        <div class="sl-card sl-stat">
            <p class="k">AK jenjang terpenuhi</p>
            <p class="v">{{ $siapJenjang }} <small>pegawai</small></p>
            <p class="d">Dapat diusulkan uji kompetensi</p>
        </div>
        <div class="sl-card sl-stat">
            <p class="k">Siap usul kenaikan pangkat</p>
            <p class="v">{{ $siapPangkat }} <small>pegawai</small></p>
            <p class="d">AK dan masa 2 tahun terpenuhi</p>
        </div>
        <div class="sl-card sl-stat">
            <p class="k">PAK {{ $tahunPak }} dibuat</p>
            <p class="v">{{ $pakJadi }}<small> dari {{ $total }}</small></p>
            <div style="margin-top:.7rem">@include('selaras._bar', ['persen' => (int) floor(min(1, $pakJadi / $total) * 100), 'nama' => "PAK $tahunPak dibuat"])</div>
        </div>
    </div>

    <div class="sl-grid sl-half" style="margin-top:1.25rem">
        <section class="sl-card">
            <div class="sl-card-head"><div><h2>Pegawai per jenjang</h2><p class="sl-sub">Jumlah pejabat fungsional</p></div></div>
            <div class="sl-hbars">
                @foreach($perJenjang as $nama => $n)
                    <div><span>{{ $nama }}</span><span class="t"><i style="width:{{ $n / max($perJenjang) * 100 }}%"></i></span><b>{{ $n }}</b></div>
                @endforeach
            </div>
        </section>
        <section class="sl-card">
            <div class="sl-card-head"><div><h2>Kapan AK kenaikan jenjang terpenuhi</h2><p class="sl-sub">Jumlah pegawai per tahun, bila SKP tetap Baik</p></div></div>
            <div class="sl-cols">
                @foreach($perTahun as $label => $nama)
                    <div class="sl-col {{ $label === 'Sudah' ? 'is-ok' : '' }}" tabindex="0" aria-label="{{ $label }}: {{ count($nama) }} pegawai">
                        @if($nama)
                            <span class="tip"><strong>{{ $label === 'Sudah' ? 'Sudah terpenuhi' : $label }}</strong>@foreach($nama as $x){{ explode(',', $x)[0] }}@if(!$loop->last)<br>@endif @endforeach</span>
                            <b>{{ count($nama) }}</b><i style="height:{{ count($nama) / $maks * 130 }}px"></i>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="sl-xlabels" aria-hidden="true">@foreach($perTahun as $label => $nama)<span>{{ $label }}</span>@endforeach</div>
        </section>
    </div>

    <section class="sl-card sl-flush" style="margin-top:1.25rem">
        <div class="sl-card-head">
            <div><h2>Perlu diproses lebih dulu</h2><p class="sl-sub">Sudah memenuhi atau mendekati angka kredit</p></div>
            <a href="{{ route('selaras.monitoring') }}" style="font-size:.85rem">Lihat monitoring</a>
        </div>
        @if($prioritas->isEmpty())
            <p class="sl-empty">Belum ada pegawai yang mencapai {{ config('selaras.ambang_hampir') }}% target.</p>
        @else
        <div class="sl-scroll">
            <table class="sl-table is-kartu">
                <thead><tr><th>Pegawai</th><th class="num">AK</th><th>Menuju jenjang</th><th>Status jenjang</th><th>Status pangkat</th></tr></thead>
                <tbody>
                @foreach($prioritas as $p)
                    @php($c = $p->capaian())
                    <tr>
                        <td><a class="sl-person" href="{{ route('selaras.pegawai.show', $p) }}">{{ $p->nama }}</a><span class="muted">{{ $p->namaJabatan() }}, {{ $p->golongan }}</span></td>
                        <td class="num" data-label="Angka kredit">{{ Format::ak($c->ak) }}</td>
                        <td data-label="Menuju jenjang"><div class="sl-progress">@include('selaras._bar', ['persen' => $c->persenJenjang(), 'nama' => 'Progres jenjang '.$p->nama])<b>{{ $c->persenJenjang() }}%</b></div></td>
                        <td data-label="Status jenjang">@include('selaras._pill', ['status' => $c->statusJenjang(), 'jenjang' => true])</td>
                        <td data-label="Status pangkat">@include('selaras._pill', ['status' => $c->statusPangkat(), 'jenjang' => false])</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </section>
@endif
@endsection
