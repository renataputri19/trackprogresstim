@extends('new-homepage.layouts.app')

@section('styles')
    <link rel="stylesheet" href="{{ asset('css/new-homepage/selaras.css') }}?v={{ @filemtime(public_path('css/new-homepage/selaras.css')) }}">
@endsection

@section('content')
@php
    $slSemua = \App\Services\Selaras\Akses::lihatSemua(auth()->user());
    $slKelola = \App\Services\Selaras\Akses::kelola(auth()->user());
@endphp
<div class="sl">
    <div class="sl-head">
        <div>
            <span class="rk-eyebrow">SELARAS</span>
            <h1>@yield('judul')</h1>
            <p>@yield('ket')</p>
        </div>
        <div class="sl-actions">@yield('aksi')</div>
    </div>

    <nav class="sl-tabs" aria-label="Menu SELARAS">
        <a href="{{ route('selaras.index') }}" class="sl-tab {{ request()->routeIs('selaras.index') ? 'is-active' : '' }}">{{ $slSemua ? 'Beranda' : 'Angka kredit saya' }}</a>
        @if($slSemua)
            <a href="{{ route('selaras.pegawai') }}" class="sl-tab {{ request()->routeIs('selaras.pegawai*') ? 'is-active' : '' }}">Pegawai</a>
            <a href="{{ route('selaras.monitoring') }}" class="sl-tab {{ request()->routeIs('selaras.monitoring') ? 'is-active' : '' }}">Monitoring kenaikan</a>
            <a href="{{ route('selaras.pak') }}" class="sl-tab {{ request()->routeIs('selaras.pak*') ? 'is-active' : '' }}">{{ $slKelola ? 'Buat PAK' : 'PAK' }}</a>
        @endif
        <a href="{{ route('selaras.panduan') }}" class="sl-tab {{ request()->routeIs('selaras.panduan') ? 'is-active' : '' }}">Regulasi & panduan</a>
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
