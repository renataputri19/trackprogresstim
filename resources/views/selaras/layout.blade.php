@extends('new-homepage.layouts.app')

@section('styles')
    <link rel="stylesheet" href="{{ asset('css/new-homepage/selaras.css') }}?v={{ @filemtime(public_path('css/new-homepage/selaras.css')) }}">
@endsection

@section('content')
@php
    $slSemua = \App\Services\Selaras\Akses::lihatSemua(auth()->user());
    $slKelola = \App\Services\Selaras\Akses::kelola(auth()->user());
    // Manager and Kepala have two sides: their own data, and everyone's.
    $slPribadi = ! $slSemua || request()->routeIs('selaras.saya')
        || (request()->routeIs('selaras.panduan') && request()->query('dari') === 'saya');
@endphp
<div class="sl">
    @if($slSemua)
        <div class="sl-mode {{ $slPribadi ? '' : 'is-semua' }}">
            <nav class="sl-mode-switch" aria-label="Pilih tampilan SELARAS">
                <a href="{{ route('selaras.saya') }}" @if($slPribadi) aria-current="true" @endif>@include('new-homepage.partials.icon', ['name' => 'user', 'class' => 'h-4 w-4']) Angka kredit saya</a>
                <a href="{{ route('selaras.index') }}" @if(! $slPribadi) aria-current="true" @endif>@include('new-homepage.partials.icon', ['name' => 'users', 'class' => 'h-4 w-4']) {{ $slKelola ? 'Kelola semua pegawai' : 'Lihat semua pegawai' }}</a>
            </nav>
            <p>
                @if($slPribadi) <strong>Tampilan pribadi.</strong> Hanya data Anda sendiri, tanpa tombol ubah.
                @elseif($slKelola) <strong>Tampilan pengelola.</strong> Data semua pegawai. Perubahan di sini mengubah data resmi.
                @else <strong>Tampilan pimpinan.</strong> Data semua pegawai, hanya untuk dilihat.
                @endif
            </p>
        </div>
    @endif
    <div class="sl-head">
        <div>
            <span class="rk-eyebrow">SELARAS</span>
            <h1>@yield('judul')</h1>
            <p>@yield('ket')</p>
        </div>
        <div class="sl-actions">@yield('aksi')</div>
    </div>

    <nav class="sl-tabs" aria-label="Menu SELARAS">
        <a href="{{ route($slPribadi && $slSemua ? 'selaras.saya' : 'selaras.index') }}" class="sl-tab {{ request()->routeIs('selaras.index', 'selaras.saya') ? 'is-active' : '' }}">{{ $slPribadi ? 'Angka kredit saya' : 'Beranda' }}</a>
        @if(! $slPribadi)
            <a href="{{ route('selaras.pegawai') }}" class="sl-tab {{ request()->routeIs('selaras.pegawai*') ? 'is-active' : '' }}">Pegawai</a>
            <a href="{{ route('selaras.monitoring') }}" class="sl-tab {{ request()->routeIs('selaras.monitoring') ? 'is-active' : '' }}">Monitoring kenaikan</a>
            <a href="{{ route('selaras.pak') }}" class="sl-tab {{ request()->routeIs('selaras.pak*') ? 'is-active' : '' }}">{{ $slKelola ? 'Buat PAK' : 'PAK' }}</a>
        @endif
        <a href="{{ route('selaras.panduan', $slPribadi && $slSemua ? ['dari' => 'saya'] : []) }}" class="sl-tab {{ request()->routeIs('selaras.panduan') ? 'is-active' : '' }}">Regulasi & panduan</a>
    </nav>

    @if(session('selaras_ok'))
        <div class="sl-note is-ok" role="status">
            @include('selaras._ikon', ['n' => 'ok'])
            <div>{{ session('selaras_ok') }}
                @if(session('selaras_cetak'))
                    <a href="{{ route('selaras.pak.cetak', session('selaras_cetak')) }}" target="_blank" rel="noopener">Cetak PAK</a>
                @endif
            </div>
        </div>
    @endif

    @yield('selaras')
</div>
@endsection
