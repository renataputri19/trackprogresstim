@extends('hosted-apps.admin.layout')

@section('title', 'Kelola Aplikasi Web — RENTAK')

@php
    $haFiltered = $filters['category'] !== '' || $filters['year'] !== '' || $filters['status'] !== '' || $filters['q'] !== '';
    $haHeading = 'Semua Aplikasi';
    if ($filters['category'] !== '') $haHeading = 'Kategori /' . $filters['category'];
    elseif ($filters['year'] !== '') $haHeading = 'Tahun ' . $filters['year'];
    elseif ($filters['status'] === 'active') $haHeading = 'Aplikasi Aktif';
    elseif ($filters['status'] === 'inactive') $haHeading = 'Aplikasi Nonaktif';
    $haSize = function ($bytes) {
        $bytes = (int) $bytes;
        if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
        if ($bytes >= 1024) return number_format($bytes / 1024, 0, ',', '.') . ' KB';
        return $bytes . ' B';
    };
@endphp

@section('ha-content')
    <div class="rk-animate flex flex-wrap items-end justify-between gap-4">
        <div>
            <span class="rk-eyebrow">Aplikasi Web</span>
            <h1 class="rk-display mt-2 text-2xl font-bold text-[color:var(--text-strong)]">{{ $haHeading }}</h1>
            <p class="mt-1 text-sm text-[color:var(--text-muted)]">
                Upload file HTML, dapatkan alamatnya, lalu atur siapa yang boleh membuka.
            </p>
        </div>
    </div>

    <form method="GET" action="{{ route('hosted-apps.admin.index') }}" class="ha-toolbar rk-animate mt-6" style="animation-delay:.04s">
        @foreach(['category', 'year', 'status'] as $keep)
            @if($filters[$keep] !== '')<input type="hidden" name="{{ $keep }}" value="{{ $filters[$keep] }}">@endif
        @endforeach
        <label class="ha-search">
            <span class="sr-only">Cari aplikasi</span>
            <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
            <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Cari nama atau route…" class="rk-input">
        </label>
        <button type="submit" class="rk-btn rk-btn-ghost">Cari</button>
        @if($haFiltered)
            <a href="{{ route('hosted-apps.admin.index') }}" class="rk-btn rk-btn-ghost">Hapus filter</a>
        @endif
    </form>

    <div class="ha-list mt-5">
        @forelse($apps as $app)
            <article class="ha-card ha-app rk-animate {{ $app->is_active ? '' : 'is-off' }}" style="animation-delay:{{ min($loop->index * 0.03, 0.3) }}s">
                <span class="ha-app-icon" aria-hidden="true">
                    <svg class="h-6 w-6" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
                </span>

                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="ha-app-title truncate">{{ $app->name }}</h2>
                        <span class="ha-pill ha-pill-{{ $app->visibility }}">{{ $app->accessLabel() }}</span>
                        @unless($app->is_active)
                            <span class="ha-pill ha-pill-off">Nonaktif</span>
                        @endunless
                        @if($app->db_enabled || $app->usesRentakSwitch())
                            @if($app->databaseChoice() === \App\Models\HostedApp::DB_RENTAK)
                                <span class="ha-pill ha-pill-auth" title="Data aplikasi disimpan di server RENTAK">Database RENTAK</span>
                            @else
                                <span class="ha-pill ha-pill-off" title="Database RENTAK sudah disiapkan; aplikasi masih memakai database di HTML-nya (mis. Supabase)">Database RENTAK disiapkan · belum dipakai</span>
                            @endif
                        @endif
                    </div>

                    <div class="ha-url mt-2 max-w-xl">
                        <a href="{{ $app->url() }}" target="_blank" rel="noopener" class="ha-mono" title="{{ $app->url() }}">{{ $app->url() }}</a>
                        <button type="button" class="ha-copy" data-copy="{{ $app->url() }}" title="Salin alamat">
                            <svg class="h-3.5 w-3.5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                            <span data-copy-label>Salin</span>
                        </button>
                    </div>

                    <div class="ha-app-meta mt-2">
                        <span class="ha-tag ha-mono">/{{ $app->category }}</span>
                        <span class="ha-tag">{{ $app->year }}</span>
                        <span>{{ $app->files_count }} file · {{ $haSize($app->files_sum_size) }}</span>
                        <span>Diubah {{ $app->updated_at?->diffForHumans() }}@if($app->updater) oleh {{ trim(preg_replace('/,.*$/', '', $app->updater->name)) }}@endif</span>
                    </div>
                </div>

                <div class="ha-app-actions">
                    <a href="{{ $app->url() }}" target="_blank" rel="noopener" class="ha-act" title="Buka aplikasi">
                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>
                        Buka
                    </a>
                    <a href="{{ route('hosted-apps.admin.edit', $app) }}" class="ha-act">
                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                        Edit
                    </a>
                    <a href="{{ route('hosted-apps.admin.db.show', $app) }}" class="ha-act" title="Database aplikasi & Simpan Data Prod">
                        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/></svg>
                        Database
                    </a>
                    <form method="POST" action="{{ route('hosted-apps.admin.toggle', $app) }}">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="ha-act" title="{{ $app->is_active ? 'Nonaktifkan: hanya IT Staff yang bisa membuka' : 'Aktifkan kembali' }}">
                            {{ $app->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                        </button>
                    </form>
                    <form method="POST" action="{{ route('hosted-apps.admin.destroy', $app) }}"
                          onsubmit="return confirm(@js('Hapus aplikasi "' . $app->name . '" beserta semua filenya' . ($app->db_enabled ? ', DATABASE-nya, dan semua salinan datanya' : '') . '? Alamat ' . $app->path() . ' tidak bisa dibuka lagi.' . ($app->db_enabled ? ' Unduh data dulu bila masih diperlukan.' : '')));">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="ha-act is-danger" title="Hapus aplikasi" aria-label="Hapus {{ $app->name }}">
                            <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        </button>
                    </form>
                </div>
            </article>
        @empty
            <div class="ha-card ha-empty rk-animate">
                <span class="ha-empty-icon">
                    <svg class="h-7 w-7" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
                </span>
                @if($haFiltered)
                    <h2 class="rk-display text-lg font-bold text-[color:var(--text-strong)]">Tidak ada aplikasi yang cocok</h2>
                    <p class="mx-auto mt-1 max-w-sm text-sm text-[color:var(--text-muted)]">Coba hapus filter atau kata kunci pencarian.</p>
                @else
                    <h2 class="rk-display text-lg font-bold text-[color:var(--text-strong)]">Belum ada aplikasi</h2>
                    <p class="mx-auto mt-1 max-w-sm text-sm text-[color:var(--text-muted)]">Upload file HTML pertama. RENTAK akan memberinya alamat seperti <span class="ha-mono">/app/{{ now()->year }}/nama-aplikasi/</span>.</p>
                    <a href="{{ route('hosted-apps.admin.create') }}" class="rk-btn rk-btn-primary mt-5">Upload Aplikasi</a>
                @endif
            </div>
        @endforelse
    </div>
@endsection
