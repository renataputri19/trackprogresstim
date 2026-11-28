{{-- Shown (HTTP 403) when a logged-in user opens a hosted app their role may not see. --}}
@extends('new-homepage.layouts.app')

@section('title', 'Akses Terbatas — RENTAK')

@section('content')
<div class="mx-auto flex max-w-xl flex-col items-center px-4 py-20 text-center sm:px-6">
    <span class="rk-animate flex h-16 w-16 items-center justify-center rounded-2xl bg-amber-500/10 text-amber-600 ring-1 ring-amber-500/25 dark:text-amber-300">
        <svg class="h-8 w-8" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
    </span>
    <span class="rk-eyebrow rk-animate mt-6" style="animation-delay:.04s">Akses Terbatas</span>
    <h1 class="rk-display rk-animate mt-3 text-2xl font-bold text-[color:var(--text-strong)] sm:text-3xl" style="animation-delay:.08s">{{ $app->name }}</h1>
    <p class="rk-animate mt-3 text-sm leading-relaxed text-[color:var(--text-muted)]" style="animation-delay:.12s">
        Aplikasi ini hanya dapat dibuka oleh
        <b class="text-[color:var(--text-strong)]">{{ implode(', ', array_map(fn ($k) => \App\Models\HostedApp::ROLES[$k], $app->roleKeys())) ?: 'role tertentu' }}</b>.
        Jika Anda memerlukan akses, hubungi IT Staff BPS Kota Batam.
    </p>
    <div class="rk-animate mt-7 flex flex-wrap justify-center gap-3" style="animation-delay:.16s">
        <a href="{{ route('welcome') }}" class="rk-btn rk-btn-primary">Kembali ke Dashboard</a>
        <a href="{{ route('haloip.index') }}" class="rk-btn rk-btn-ghost">Hubungi IT (Halo IP)</a>
    </div>
</div>
@endsection
