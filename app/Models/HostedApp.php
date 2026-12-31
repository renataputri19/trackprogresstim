<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

/**
 * An HTML app uploaded by IT staff and served at /{category}/{year}/{slug}/.
 *
 * The app runs entirely in the visitor's browser. Where its data lives is
 * chosen per app (databaseChoice()): DB_OUTSIDE, whatever backend its HTML
 * calls itself (SIMPATI was written for Supabase), or DB_RENTAK, its own
 * database inside RENTAK at dbUrl(), kept apart from RENTAK's own tables.
 * Either way RENTAK stores the files (see HostedAppFile) and decides who may
 * open them.
 */
class HostedApp extends Model
{
    /** The app keeps using the database its HTML calls (Supabase, another backend, or none). */
    public const DB_OUTSIDE = 'outside';

    /** The app's data lives in RENTAK (see AppDatabase). */
    public const DB_RENTAK = 'rentak';

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_AUTH = 'auth';
    public const VISIBILITY_ROLES = 'roles';

    public const VISIBILITIES = [
        self::VISIBILITY_PUBLIC => 'Publik',
        self::VISIBILITY_AUTH => 'Semua Pegawai',
        self::VISIBILITY_ROLES => 'Role Tertentu',
    ];

    /** Roles an app can be limited to; each key maps to the users.is_{key} flag. */
    public const ROLES = [
        'admin' => 'Administrator',
        'it_staff' => 'IT Staff',
    ];

    /** Every app's HTML page is stored under this path, whatever the upload was called. */
    public const ENTRY_FILE = 'index.html';

    /** One URL segment: lowercase letters and digits joined by single hyphens. */
    public const SEGMENT_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /** Category suggested for a new app. */
    public const DEFAULT_CATEGORY = 'app';

    /**
     * An outside database's address (scheme + host): a Supabase project or a
     * Cloudflare Worker proxy in front of one. Group 1 is the host. The
     * lookahead keeps "supabase.com" (Supabase's own site) out.
     */
    private const OUTSIDE_DB = '#https?://([a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:supabase\.co|supabase\.in|workers\.dev))(?![a-z0-9-])#i';

    protected $fillable = [
        'name',
        'category',
        'year',
        'slug',
        'description',
        'dashboard_subtitle',
        'visibility',
        'allowed_roles',
        'is_active',
        'show_on_dashboard',
        'db_enabled',
        'db_settings',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'year' => 'integer',
        'allowed_roles' => 'array',
        'is_active' => 'boolean',
        'show_on_dashboard' => 'boolean',
        'db_enabled' => 'boolean',
        'db_settings' => 'array',
    ];

    public function files(): HasMany
    {
        return $this->hasMany(HostedAppFile::class);
    }

    public function dbTables(): HasMany
    {
        return $this->hasMany(HostedAppTable::class);
    }

    public function dbRows(): HasMany
    {
        return $this->hasMany(HostedAppRow::class);
    }

    public function dbUsers(): HasMany
    {
        return $this->hasMany(HostedAppUser::class);
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(HostedAppSnapshot::class);
    }

    public function dbSetting(string $key, $default = null)
    {
        return ($this->db_settings ?? [])[$key] ?? $default;
    }

    /** The app database's address, which the app's Supabase client is pointed at. */
    public function dbUrl(): string
    {
        return $this->url() . '_db';
    }

    /**
     * The line that connects an app built for Supabase (like SIMPATI) to its
     * RENTAK database. It resolves relative to the page, so the same HTML also
     * works unchanged in a test copy, which then uses the copy's own data.
     * Only needed without the switch (usesRentakSwitch()).
     */
    public static function connectionLine(): string
    {
        return "const SB_DIRECT=new URL('_db',location.href).href, SB_PROXY=SB_DIRECT, SB_KEY='rentak';";
    }

    /**
     * The "Pakai Database RENTAK" switch: while on, every outside database
     * address in the app's files is replaced by dbUrl() as the files are
     * served (pointAtRentak). The stored files never change, so turning it off
     * sends the app straight back to Supabase.
     */
    public function usesRentakSwitch(): bool
    {
        return (bool) $this->dbSetting('use_rentak', false);
    }

    /** Turn the switch on or off. Changes no data and no file, only where the served app sends its calls. */
    public function setRentakSwitch(bool $on, User $by): void
    {
        $this->update(['db_settings' => array_merge($this->db_settings ?? [], [
            'use_rentak' => $on,
            'use_rentak_at' => now()->toIso8601String(),
            'use_rentak_by' => $by->id,
        ])]);
    }

    /**
     * Where the app's data lives, as chosen in Kelola Aplikasi: DB_RENTAK
     * while the switch is on (or the HTML itself calls its RENTAK database),
     * otherwise DB_OUTSIDE.
     */
    public function databaseChoice(): string
    {
        return $this->usesRentakSwitch() || ($this->db_enabled && $this->usesRentakDatabase())
            ? self::DB_RENTAK
            : self::DB_OUTSIDE;
    }

    /** The app's code as served while the switch is on: outside database addresses → dbUrl(). */
    public function pointAtRentak(string $code): string
    {
        $target = $this->dbUrl();

        return preg_replace_callback(self::OUTSIDE_DB, fn () => $target, $code);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * The app's address, always ending in "/" so the HTML's relative links
     * ("logo-bps.png") resolve inside the app instead of one level up.
     */
    public function path(): string
    {
        return '/' . $this->category . '/' . $this->year . '/' . $this->slug . '/';
    }

    /** Full URL with the trailing "/" (url() alone would strip it). */
    public function url(): string
    {
        return url($this->path()) . '/';
    }

    /**
     * Outside database hosts the app's code points at (Supabase projects,
     * Cloudflare Worker proxies in front of them), e.g. ["xyz.supabase.co"],
     * as stored: the switch does not change this list.
     */
    public function outsideDatabaseHosts(): array
    {
        $hosts = [];
        $codeFiles = $this->files()->select(HostedAppFile::META_COLUMNS)->get()
            ->filter(fn (HostedAppFile $file) => HostedAppFile::mayHoldDatabaseAddress($file->path));
        foreach ($codeFiles as $file) {
            preg_match_all(self::OUTSIDE_DB, base64_decode((string) HostedAppFile::whereKey($file->id)->value('content')), $matches);
            array_push($hosts, ...array_map('strtolower', $matches[1]));
        }

        return array_values(array_unique($hosts));
    }

    /** Whether the app's HTML itself uses RENTAK's database line (see connectionLine()). */
    public function usesRentakDatabase(): bool
    {
        $html = $this->files()->where('path', self::ENTRY_FILE)->value('content');

        return $html !== null && str_contains(base64_decode($html), "new URL('_db'");
    }

    public function isRestricted(): bool
    {
        return $this->visibility !== self::VISIBILITY_PUBLIC;
    }

    /** Role keys this app is limited to, ignoring any value not in ROLES. */
    public function roleKeys(): array
    {
        return array_values(array_intersect(array_keys(self::ROLES), (array) ($this->allowed_roles ?? [])));
    }

    /** Human label for the access rule, e.g. "Role: Administrator, IT Staff". */
    public function accessLabel(): string
    {
        if ($this->visibility === self::VISIBILITY_ROLES) {
            $names = array_map(fn ($key) => self::ROLES[$key], $this->roleKeys());

            return 'Role: ' . ($names ? implode(', ', $names) : '—');
        }

        return self::VISIBILITIES[$this->visibility] ?? $this->visibility;
    }

    /**
     * Whether this user (null = guest) may open the app.
     *
     * IT staff manage these apps, so they can open every one, including inactive
     * ones, to check them. Anything unrecognised is refused.
     */
    public function allows(?User $user): bool
    {
        if ($user?->is_it_staff) {
            return true;
        }
        if (! $this->is_active) {
            return false;
        }

        return match ($this->visibility) {
            self::VISIBILITY_PUBLIC => true,
            self::VISIBILITY_AUTH => $user !== null,
            self::VISIBILITY_ROLES => $user !== null && collect($this->roleKeys())
                ->contains(fn ($key) => (bool) $user->getAttribute('is_' . $key)),
            default => false,
        };
    }

    // ---- RENTAK dashboard tiles -------------------------------------------------------

    /** Tile colours, picked per app from its address so each app keeps its colour. */
    private const DASHBOARD_ACCENTS = ['#2a62c9', '#7c3aed', '#db2777', '#ea580c', '#0891b2', '#65a30d', '#4f46e5', '#b45309'];

    /**
     * The apps on this user's RENTAK dashboard (/welcome): active, not hidden
     * by IT, and open to this user (allows()), by name. A new app shows up by
     * itself; IT staff see role-restricted ones too, but not inactive ones.
     */
    public static function forDashboard(User $user): Collection
    {
        return static::query()
            ->where('is_active', true)
            ->where('show_on_dashboard', true)
            ->orderBy('name')
            ->get(['id', 'name', 'category', 'year', 'slug', 'dashboard_subtitle', 'visibility', 'allowed_roles', 'is_active', 'created_at'])
            ->filter(fn (self $app) => $app->allows($user))
            ->values();
    }

    /** The line under the app's name on its tile, e.g. "Aplikasi Web · Khusus IT Staff". */
    public function dashboardSubtitle(): string
    {
        $text = trim((string) $this->dashboard_subtitle) ?: 'Aplikasi Web';
        if ($this->visibility === self::VISIBILITY_ROLES && $this->roleKeys()) {
            $text .= ' · Khusus ' . implode(', ', array_map(fn ($key) => self::ROLES[$key], $this->roleKeys()));
        }

        return $text;
    }

    public function dashboardAccent(): string
    {
        return self::DASHBOARD_ACCENTS[crc32($this->path()) % count(self::DASHBOARD_ACCENTS)];
    }

    /** How long an uploaded app's tile carries the "Baru" chip. */
    public const DASHBOARD_NEW_DAYS = 90;

    /** Uploaded in the last DASHBOARD_NEW_DAYS days: the tile gets a "Baru" chip. */
    public function isNewOnDashboard(): bool
    {
        return $this->created_at !== null && $this->created_at->gt(now()->subDays(self::DASHBOARD_NEW_DAYS));
    }

    /**
     * Store (or replace) one file of this app.
     *
     * Looks up the existing row by id first, so replacing a file never loads
     * the old contents.
     */
    public function putFile(string $path, string $contents, string $mime): HostedAppFile
    {
        $attributes = [
            'mime' => $mime,
            'size' => strlen($contents),
            'hash' => sha1($contents),
            'content' => base64_encode($contents),
        ];

        $id = $this->files()->where('path', $path)->value('id');
        if ($id) {
            HostedAppFile::whereKey($id)->update($attributes + ['updated_at' => now()]);

            return HostedAppFile::select(HostedAppFile::META_COLUMNS)->findOrFail($id);
        }

        return $this->files()->create(['path' => $path] + $attributes);
    }

    /**
     * First URL segments a category may not use, because RENTAK already answers
     * there: every existing route's first segment plus every folder or file in
     * public/. Read from the router, so routes added later are covered too.
     */
    public static function reservedCategories(): array
    {
        $fromRoutes = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => strtolower(explode('/', trim($route->uri(), '/'))[0]));

        $fromPublic = collect(glob(public_path('*')) ?: [])
            ->map(fn ($path) => strtolower(pathinfo($path, PATHINFO_FILENAME)));

        return $fromRoutes
            ->merge($fromPublic)
            ->merge(['api', 'storage', 'livewire', 'filament', 'vendor', 'build'])
            ->filter(fn ($segment) => $segment !== '' && ! str_starts_with($segment, '{'))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
