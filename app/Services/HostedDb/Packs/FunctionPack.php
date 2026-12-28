<?php

namespace App\Services\HostedDb\Packs;

use App\Models\HostedAppTable;
use App\Services\HostedDb\ApiError;
use App\Services\HostedDb\AppDatabase;
use App\Services\HostedDb\Caller;

/**
 * An app's server-side logic, written in PHP: what Supabase keeps as SQL
 * functions (called with .rpc()) and triggers. A pack also suggests table
 * settings (keys, defaults, access) for the app's tables.
 *
 * Packs are listed in config/hosted_apps.php and chosen per app on its
 * Database page. Apps that only read and write tables need no pack.
 */
abstract class FunctionPack
{
    abstract public function key(): string;

    abstract public function label(): string;

    /** @return array<string, string> RPC name => method name on this pack */
    public function functions(): array
    {
        return [];
    }

    /**
     * Suggested settings per table, used when a table is created by enabling
     * the pack or by an import: primary_key, id_type, unique_keys, defaults,
     * access. Tables IT staff already configured are left alone.
     *
     * @return array<string, array>
     */
    public function tables(): array
    {
        return [];
    }

    /** Where users' app roles come from, e.g. "profiles.role". */
    public function roleSource(): ?string
    {
        return null;
    }

    /** Things IT staff should know or double-check, shown on the Database page. */
    public function notes(): array
    {
        return [];
    }

    /**
     * Names of the app's SQL functions (RPCs, trigger functions, helpers)
     * this pack re-implements, so an SQL import can report what is covered.
     *
     * @return string[]
     */
    public function emulates(): array
    {
        return array_keys($this->functions());
    }

    // Trigger hooks. They run inside the write's transaction, with the table locked.

    public function beforeInsert(AppDatabase $db, HostedAppTable $table, array &$row, Caller $caller): void
    {
    }

    /** After a row is stored (it has its key), e.g. for an audit log. */
    public function afterInsert(AppDatabase $db, HostedAppTable $table, array $row, Caller $caller): void
    {
    }

    public function afterUpdate(AppDatabase $db, HostedAppTable $table, array $old, array $new, Caller $caller): void
    {
    }

    /** Return false to leave the row untouched (as a row-level policy would). */
    public function beforeUpdate(AppDatabase $db, HostedAppTable $table, array $old, array &$new, Caller $caller): bool
    {
        return true;
    }

    /** Return false to keep the row (as a row-level policy would). */
    public function beforeDelete(AppDatabase $db, HostedAppTable $table, array $row, Caller $caller): bool
    {
        return true;
    }

    public function afterDelete(AppDatabase $db, HostedAppTable $table, array $row, Caller $caller): void
    {
    }

    /**
     * Whether the caller may read this row, on top of the table's select rule:
     * for a policy the rules can't express (e.g. one that looks at another table).
     */
    public function canRead(AppDatabase $db, HostedAppTable $table, array $row, Caller $caller): bool
    {
        return true;
    }

    /**
     * After an SQL file was imported into the app: the data changes of the
     * app's own scripts that the import does not run (UPDATE …).
     *
     * @return string[] notes for the import report
     */
    public function afterSqlImport(AppDatabase $db): array
    {
        return [];
    }

    // ------------------------------------------------------------------------

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->functions());
    }

    public function call(string $name, array $args, Caller $caller, AppDatabase $db): mixed
    {
        $method = $this->functions()[$name];

        return $this->{$method}($args, $caller, $db);
    }

    /** @return array<string, string> pack key => label, for the settings form */
    public static function available(): array
    {
        $out = [];
        foreach ((array) config('hosted_apps.function_packs', []) as $key => $class) {
            $out[$key] = (new $class())->label();
        }

        return $out;
    }

    public static function resolve(?string $key): ?self
    {
        $class = $key ? (config('hosted_apps.function_packs', [])[$key] ?? null) : null;

        return $class ? new $class() : null;
    }

    /**
     * The pack written for an app with these SQL functions (from its SQL
     * file), when it covers at least half of them; null for none.
     *
     * @param string[] $functions
     */
    public static function detect(array $functions): ?string
    {
        if (! $functions) {
            return null;
        }
        $best = null;
        $bestCount = 0;
        foreach ((array) config('hosted_apps.function_packs', []) as $key => $class) {
            $count = count(array_intersect($functions, (new $class())->emulates()));
            if ($count * 2 >= count($functions) && $count > $bestCount) {
                [$best, $bestCount] = [$key, $count];
            }
        }

        return $best;
    }

    protected function requireRole(Caller $caller, string ...$roles): void
    {
        if (! $caller->isAuthenticated()) {
            throw new ApiError(401, '42501', 'Silakan login terlebih dahulu.');
        }
        if ($roles && ! in_array($caller->role(), $roles, true)) {
            throw new ApiError(403, '42501', 'Hanya ' . implode(' / ', $roles) . ' yang dapat melakukan ini.');
        }
    }
}
