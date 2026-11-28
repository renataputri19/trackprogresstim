{{-- Shell for the "Kelola Aplikasi Web" pages (IT staff): sidebar + content.
     Pages extend this and fill @section('ha-content'). Expects $sidebar. --}}
@extends('new-homepage.layouts.app')

@section('styles')
    <link rel="stylesheet" href="{{ asset('css/new-homepage/hosted-apps.css') }}?v={{ $rkv }}">
@endsection

@section('content')
@php
    $haOnIndex = request()->routeIs('hosted-apps.admin.index');
    $haCategory = $haOnIndex ? (string) request('category', '') : '';
    $haYear = $haOnIndex ? (string) request('year', '') : '';
    $haStatus = $haOnIndex ? (string) request('status', '') : '';
    $haAll = $haOnIndex && $haCategory === '' && $haYear === '' && $haStatus === '' && trim((string) request('q', '')) === '';
@endphp

<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    <div class="ha-shell">
        {{-- ================= Sidebar ================= --}}
        <aside class="ha-sidebar rk-animate" aria-label="Navigasi Aplikasi Web">
            <div class="ha-side-head">
                <span class="ha-side-icon">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M10 4v4"/><path d="M2 8h20"/><path d="M6 4v4"/></svg>
                </span>
                <div class="min-w-0">
                    <p class="ha-side-title">Aplikasi Web</p>
                    <p class="ha-side-sub">Hosting HTML · Khusus IT Staff</p>
                </div>
            </div>

            <a href="{{ route('hosted-apps.admin.create') }}" class="rk-btn rk-btn-primary w-full">
                <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                Upload Aplikasi
            </a>

            <nav class="ha-nav-group">
                <p class="ha-nav-label">Kelola</p>
                <div class="ha-nav-list">
                    <a href="{{ route('hosted-apps.admin.index') }}" class="ha-nav-link {{ $haAll ? 'is-active' : '' }}">
                        <span class="ha-nav-text">
                            <svg class="h-4 w-4 flex-shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
                            <span>Semua Aplikasi</span>
                        </span>
                        <span class="ha-count">{{ $sidebar['total'] }}</span>
                    </a>
                    <a href="{{ route('hosted-apps.admin.index', ['status' => 'active']) }}" class="ha-nav-link {{ $haStatus === 'active' ? 'is-active' : '' }}">
                        <span class="ha-nav-text">
                            <svg class="h-4 w-4 flex-shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m9 11 3 3L22 4"/></svg>
                            <span>Aktif</span>
                        </span>
                        <span class="ha-count">{{ $sidebar['active'] }}</span>
                    </a>
                    <a href="{{ route('hosted-apps.admin.index', ['status' => 'inactive']) }}" class="ha-nav-link {{ $haStatus === 'inactive' ? 'is-active' : '' }}">
                        <span class="ha-nav-text">
                            <svg class="h-4 w-4 flex-shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                            <span>Nonaktif</span>
                        </span>
                        <span class="ha-count">{{ $sidebar['inactive'] }}</span>
                    </a>
                </div>
            </nav>

            <nav class="ha-nav-group">
                <p class="ha-nav-label">Kategori</p>
                <div class="ha-nav-list">
                    @forelse($sidebar['categories'] as $cat => $total)
                        <a href="{{ route('hosted-apps.admin.index', ['category' => $cat]) }}" class="ha-nav-link {{ $haCategory === (string) $cat ? 'is-active' : '' }}">
                            <span class="ha-nav-text"><span class="ha-mono">/{{ $cat }}</span></span>
                            <span class="ha-count">{{ $total }}</span>
                        </a>
                    @empty
                        <p class="ha-nav-empty">Belum ada kategori.</p>
                    @endforelse
                </div>
            </nav>

            <nav class="ha-nav-group">
                <p class="ha-nav-label">Tahun</p>
                <div class="ha-nav-list">
                    @forelse($sidebar['years'] as $yr => $total)
                        <a href="{{ route('hosted-apps.admin.index', ['year' => $yr]) }}" class="ha-nav-link {{ $haYear === (string) $yr ? 'is-active' : '' }}">
                            <span class="ha-nav-text">
                                <svg class="h-4 w-4 flex-shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/></svg>
                                <span>{{ $yr }}</span>
                            </span>
                            <span class="ha-count">{{ $total }}</span>
                        </a>
                    @empty
                        <p class="ha-nav-empty">Belum ada data.</p>
                    @endforelse
                </div>
            </nav>

            <div class="ha-side-help">
                <strong>Format alamat</strong><br>
                <span class="ha-mono">/kategori/tahun/nama/</span><br>
                Nama yang sama boleh dipakai lagi di tahun lain. Aplikasi yang punya database sendiri (mis. Supabase) tetap memakai database itu, tidak menyentuh database RENTAK.
            </div>
        </aside>

        {{-- ================= Content ================= --}}
        <div class="min-w-0">
            @if(session('success'))
                <div class="ha-alert ha-alert-success rk-animate mb-5">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m9 11 3 3L22 4"/></svg>
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">{{ session('success') }}</p>
                        @if(session('saved_url'))
                            <p class="mt-1 text-[0.8rem]">Aplikasi bisa dibuka di
                                <a href="{{ session('saved_url') }}" target="_blank" rel="noopener" class="ha-mono font-semibold underline break-all">{{ session('saved_url') }}</a>
                            </p>
                        @endif
                    </div>
                </div>
            @endif

            @if(session('error'))
                <div class="ha-alert ha-alert-error rk-animate mb-5">
                    <svg class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <p class="font-semibold">{{ session('error') }}</p>
                </div>
            @endif

            @yield('ha-content')
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    // Copy-to-clipboard for any [data-copy] button.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-copy]');
        if (!btn) return;
        e.preventDefault();
        var text = btn.getAttribute('data-copy');
        var done = function () {
            var label = btn.querySelector('[data-copy-label]');
            var old = label ? label.textContent : '';
            btn.classList.add('is-done');
            if (label) label.textContent = 'Tersalin';
            setTimeout(function () { btn.classList.remove('is-done'); if (label) label.textContent = old; }, 1600);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done);
        } else {
            var t = document.createElement('textarea');
            t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
            document.body.appendChild(t); t.select();
            try { document.execCommand('copy'); done(); } catch (err) {}
            document.body.removeChild(t);
        }
    });
</script>
@yield('ha-scripts')
@endsection
