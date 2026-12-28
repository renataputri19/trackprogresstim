@extends('selaras.layout')
@use('App\Services\Selaras\Format')
@use('App\Services\Selaras\Capaian')
@section('title', 'Monitoring kenaikan — SELARAS')
@section('judul', 'Monitoring kenaikan')
@section('ket', 'Siapa yang sudah bisa diproses, siapa yang sebentar lagi, dan berapa kekurangannya.')

@section('selaras')
@foreach([
    ['Bisa diproses sekarang', 'Angka kredit untuk jenjang atau pangkat berikutnya sudah terpenuhi.', $siap],
    ['Hampir tercapai', 'Sudah '.config('selaras.ambang_hampir').'% atau lebih dari target, atau tinggal menunggu masa 2 tahun.', $hampir],
    ['Masih berproses', 'Diurutkan dari yang paling dekat.', $proses],
] as [$judul, $ket, $daftar])
    <section class="{{ $loop->first ? '' : 'sl-section' }}">
        <div class="sl-section" style="margin-top:0"><h2>{{ $judul }} <span class="sl-muted">({{ $daftar->count() }})</span></h2><p class="sl-sub">{{ $ket }}</p></div>
        @if($daftar->isEmpty())
            <div class="sl-card sl-empty">Tidak ada pegawai di kelompok ini.</div>
        @else
        <div class="sl-grid sl-half">
            @foreach($daftar as $p)
                @php($c = $p->capaian())
                <article class="sl-card sl-watch">
                    <div class="sl-track-top">
                        <div><a class="sl-person" href="{{ route('selaras.pegawai.show', $p) }}">{{ $p->nama }}</a><span class="sl-muted">{{ $p->namaJabatan() }}, {{ $p->golongan }}</span></div>
                        <strong style="white-space:nowrap;color:var(--text-strong)">{{ Format::ak($c->ak) }} AK</strong>
                    </div>
                    @if($c->statusJenjang() !== Capaian::PUNCAK)
                    <div class="sl-track">
                        <div class="sl-track-top"><span style="font-size:.85rem">Jenjang {{ $c->jenjangBerikut }}</span>@include('selaras._pill', ['status' => $c->statusJenjang(), 'jenjang' => true])</div>
                        <div class="sl-progress">@include('selaras._bar', ['persen' => $c->persenJenjang(), 'nama' => 'Progres jenjang '.$p->nama])<b>{{ $c->persenJenjang() }}%</b></div>
                        <span class="sl-muted">
                            @if($kapan = $c->perkiraanJenjang()) Kurang {{ Format::ak($c->kurangJenjang()) }} dari {{ Format::ak($p->target_jenjang) }} AK, perkiraan {{ Format::bulanTahun($kapan) }}
                            @elseif($c->statusJenjang() === Capaian::SIAP) Target {{ Format::ak($p->target_jenjang) }} AK terpenuhi @endif
                        </span>
                    </div>
                    @endif
                    @if($c->statusPangkat() === Capaian::JENJANG_DULU)
                        <span class="sl-muted">Pangkat {{ $c->golonganBerikut }} diusulkan setelah naik ke {{ $c->jenjangBerikut }}, dengan angka kredit yang sama.</span>
                    @elseif($c->statusPangkat() !== Capaian::PUNCAK)
                    <div class="sl-track">
                        <div class="sl-track-top"><span style="font-size:.85rem">Pangkat {{ $c->golonganBerikut }}</span>@include('selaras._pill', ['status' => $c->statusPangkat(), 'jenjang' => false])</div>
                        <div class="sl-progress">@include('selaras._bar', ['persen' => $c->persenPangkat(), 'nama' => 'Progres pangkat '.$p->nama])<b>{{ $c->persenPangkat() }}%</b></div>
                        <span class="sl-muted">
                            @if($c->statusPangkat() === Capaian::MENUNGGU) AK terpenuhi, genap 2 tahun di {{ $p->golongan }} pada {{ Format::tanggal($c->masaPangkatPada()) }}
                            @elseif($c->statusPangkat() === Capaian::SIAP) Target {{ Format::ak($p->target_pangkat) }} AK terpenuhi
                            @elseif($kapan = $c->perkiraanPangkat()) Kurang {{ Format::ak($c->kurangPangkat()) }} dari {{ Format::ak($p->target_pangkat) }} AK, perkiraan {{ Format::bulanTahun($kapan) }} @endif
                        </span>
                    </div>
                    @endif
                </article>
            @endforeach
        </div>
        @endif
    </section>
@endforeach
@endsection
