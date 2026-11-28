<?php

namespace App\Services\HostedDb;

use App\Models\HostedAppUser;

/**
 * Who is calling an app's database: a logged-in app user, a guest, or the
 * system itself (functions, triggers, imports), and what their app role is.
 *
 * Access rules are lists of principals; a caller is let through when any
 * one matches:
 *   public          anyone, without logging in
 *   auth            any logged-in app user
 *   role:a,b        a logged-in user whose app role is a or b
 *   owner:column    a logged-in user whose id is in that column of the row
 *   owner:col=field a logged-in user whose profile's field equals the row's
 *                   column (e.g. owner:pembuat=nama: rows whose "pembuat" is
 *                   the user's "nama"); the profile is the role source's table
 * An empty list lets nobody through (only the app's server functions).
 */
final class Caller
{
    private ?string $role = null;

    private bool $roleResolved = false;

    public function __construct(
        public readonly ?HostedAppUser $user,
        private readonly ?AppDatabase $db = null,
        public readonly bool $system = false,
    ) {
    }

    public static function system(): self
    {
        return new self(null, null, true);
    }

    public function uid(): ?string
    {
        return $this->user?->uid;
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }

    /**
     * The user's app role. With a role source like "profiles.role" it is read
     * from the app's own data (so the app's own role changes apply at once);
     * otherwise from the account.
     */
    public function role(): ?string
    {
        if ($this->roleResolved) {
            return $this->role;
        }
        $this->roleResolved = true;
        if (! $this->user) {
            return null;
        }

        $source = $this->db?->app->dbSetting('role_source');
        if ($source && str_contains($source, '.') && $this->db) {
            [$table, $column] = explode('.', $source, 2);
            $profile = $this->db->find($table, $this->user->uid);

            return $this->role = isset($profile[$column]) ? (string) $profile[$column] : null;
        }

        return $this->role = $this->user->role;
    }

    /** Whether this caller passes the rule (for a given row, when the rule names an owner column). */
    public function passes(array $rule, ?array $row = null): bool
    {
        if ($this->system) {
            return true;
        }
        foreach ($rule as $principal) {
            $principal = trim((string) $principal);
            if ($principal === 'public') {
                return true;
            }
            if (! $this->user) {
                continue;
            }
            if ($principal === 'auth') {
                return true;
            }
            if (str_starts_with($principal, 'role:')) {
                $roles = array_map('trim', explode(',', substr($principal, 5)));
                if (in_array($this->role(), $roles, true)) {
                    return true;
                }
            }
            if (str_starts_with($principal, 'owner:') && $row !== null) {
                [$column, $field] = array_pad(array_map('trim', explode('=', substr($principal, 6), 2)), 2, null);
                $mine = $field === null ? $this->user->uid : ($this->profile()[$field] ?? null);
                if ($mine !== null && isset($row[$column]) && (string) $row[$column] === (string) $mine) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether the rule could pass for some row (so a select needn't be skipped outright). */
    public function mightPass(array $rule): bool
    {
        if ($this->passes($rule)) {
            return true;
        }

        return $this->user !== null && collect($rule)->contains(fn ($p) => str_starts_with(trim((string) $p), 'owner:'));
    }

    /** A copy that skips access rules but keeps the user (for server functions and triggers). */
    public function elevated(): self
    {
        $copy = new self($this->user, $this->db, true);
        $copy->role = $this->role;
        $copy->roleResolved = $this->roleResolved;

        return $copy;
    }

    /**
     * The user's row in the app's profile table (the role source's table,
     * e.g. profiles with id = the user's id), or null. Read fresh each time,
     * since functions change it (a renamed user owns rows under the new name).
     */
    public function profile(): ?array
    {
        if (! $this->user || ! $this->db) {
            return null;
        }
        $source = (string) $this->db->app->dbSetting('role_source');

        return str_contains($source, '.') ? $this->db->find(explode('.', $source)[0], $this->user->uid) : null;
    }

    /**
     * Readable name for audit columns ("dihapus_oleh", "oleh"): the "nama" in
     * the app's profile table (the role source's table) if any, else the email.
     */
    public function displayName(): string
    {
        if (! $this->user) {
            return $this->system ? 'Sistem' : 'Tamu';
        }
        $profile = $this->profile();

        return (string) ($profile['nama'] ?? $profile['name'] ?? $this->user->email);
    }
}
