{{-- Tabs between one app's admin pages. Expects $app and $haTab ('app' | 'database'). --}}
<nav class="ha-tabs" aria-label="Bagian aplikasi">
    <a href="{{ route('hosted-apps.admin.edit', $app) }}" class="ha-tab {{ $haTab === 'app' ? 'is-active' : '' }}">
        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
        Aplikasi
    </a>
    <a href="{{ route('hosted-apps.admin.db.show', $app) }}" class="ha-tab {{ $haTab === 'database' ? 'is-active' : '' }}">
        <svg class="h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/></svg>
        Database
        @if($app->db_enabled)<span class="ha-tab-dot" title="Database RENTAK aktif"></span>@endif
    </a>
</nav>
