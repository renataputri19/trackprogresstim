@extends('selaras.layout')
@section('title', 'SELARAS — RENTAK')
@section('judul', 'Angka kredit saya')
@section('ket', 'Sistem Pengelolaan Angka Kredit Terstruktur Statistisi dan Pranata Komputer')
@section('selaras')
<div class="sl-card sl-empty">
@if(\App\Services\Selaras\Akses::lihatSemua(auth()->user()))
    <h2>Anda tidak memiliki data angka kredit</h2>
    <p style="margin-top:.6rem">Angka kredit hanya dimiliki pejabat fungsional Statistisi dan Pranata Komputer. Bagian ini memang kosong bila jabatan Anda struktural.</p>
    @if(\App\Services\Selaras\Akses::kelola(auth()->user()))
        <p style="margin-top:.6rem">Bila data Anda seharusnya ada, buka <a href="{{ route('selaras.pegawai') }}">Pegawai</a>, pilih Ubah data, lalu hubungkan akun RENTAK Anda.</p>
    @endif
@else
    <h2>Akun Anda belum terhubung ke data angka kredit</h2>
    <p style="margin-top:.6rem">SELARAS saat ini memuat pejabat fungsional Statistisi dan Pranata Komputer. Bila Anda termasuk di dalamnya, hubungi Subbagian Umum agar akun RENTAK Anda dihubungkan.</p>
@endif
</div>
@endsection
