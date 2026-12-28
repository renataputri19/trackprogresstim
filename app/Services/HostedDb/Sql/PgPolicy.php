<?php

namespace App\Services\HostedDb\Sql;

/**
 * Supabase row-level-security policies → RENTAK access rules.
 *
 * Postgres lets a row through when ANY permissive policy for the command
 * passes, so each operation's rule is the union of what its policies allow.
 * Recognised conditions (as written by hand or as pg_dump prints them):
 *
 *   true                                         → auth (or public for TO anon/public)
 *   col = auth.uid()   /  (select auth.uid())    → owner:col
 *   role_fn() = 'x'  /  in (…)  /  = any(array[…])  → role:x,…   (role_fn reads the caller's role;
 *                                                     also coalesce(role_fn(), '') = 'x')
 *   exists (select 1 from profiles p where p.id = auth.uid() and p.role = 'x')  → role:x
 *   col = (select nama from profiles where id = auth.uid())  → owner:col=nama
 *   a or b                                       → both
 *
 * Anything else is reported and grants nothing (stricter, never looser).
 */
final class PgPolicy
{
    private const OPS = ['select', 'insert', 'update', 'delete'];

    /**
     * @param array<string, array> $policies  one table's policies (PgScript::$policies[table])
     * @param string[] $roleFunctions  functions that return the caller's role, e.g. ['peran']
     * @param ?array{0: string, 1: string} $roleSource  [table, column], e.g. ['profiles', 'role']
     * @return array{access: array<string, string[]>, notes: string[], unknown: array<string, string[]>}
     *         unknown: per operation, the notes about conditions that could not be read
     */
    public static function access(array $policies, ?bool $rls, array $roleFunctions, ?array $roleSource): array
    {
        $notes = [];
        $unknown = [];
        if ($rls !== true) {
            return [
                'access' => array_fill_keys(self::OPS, ['auth']),
                'notes' => $policies ? [] : ['RLS tidak aktif di file (di Supabase tabel ini terbuka untuk publik); di sini diatur "Login".'],
                'unknown' => [],
            ];
        }

        $access = [];
        foreach (self::OPS as $op) {
            $principals = [];
            foreach ($policies as $name => $policy) {
                if (! in_array($policy['cmd'], ['all', $op], true)) {
                    continue;
                }
                if ($policy['restrictive']) {
                    $notes[] = 'Kebijakan "' . $name . '" bersifat RESTRICTIVE dan tidak dipakai.';
                    continue;
                }
                $roles = $policy['roles'] ?: ['public'];
                if ($roles === ['service_role']) {
                    continue; // server keys only, never the app
                }
                $base = array_intersect($roles, ['public', 'anon']) ? 'public' : 'auth';
                $expr = match ($op) {
                    'insert' => $policy['check'] ?? $policy['using'],
                    'update' => $policy['using'] ?? $policy['check'],
                    default => $policy['using'],
                };
                if ($expr === null) {
                    continue; // e.g. an INSERT policy without WITH CHECK covers nothing for select
                }
                $result = self::translate(PgExpr::parse($expr), $roleFunctions, $roleSource);
                foreach ($result['principals'] as $p) {
                    $principals[] = $p === '__true' ? $base : $p;
                }
                if (! $result['complete']) {
                    $unknown[$op][] = 'Kebijakan "' . $name . '" (' . strtoupper($op) . ') berisi syarat yang tidak dikenali: ' . PgScript::preview($expr, 16) . '. Bagian itu tidak memberi akses; cek di halaman tabel.';
                }
            }
            $access[$op] = self::collapse($principals);
        }

        return ['access' => $access, 'notes' => array_values(array_unique($notes)), 'unknown' => $unknown];
    }

    /** public beats auth beats the rest; roles merged into one entry. */
    private static function collapse(array $principals): array
    {
        if (in_array('public', $principals, true)) {
            return ['public'];
        }
        if (in_array('auth', $principals, true)) {
            return ['auth'];
        }
        $roles = [];
        $others = [];
        foreach ($principals as $p) {
            if (str_starts_with($p, 'role:')) {
                array_push($roles, ...explode(',', substr($p, 5)));
            } else {
                $others[] = $p;
            }
        }
        $out = $roles ? ['role:' . implode(',', array_values(array_unique($roles)))] : [];

        return array_values(array_unique(array_merge($out, $others)));
    }

    /** @return array{principals: string[], complete: bool} */
    private static function translate(array $node, array $roleFunctions, ?array $roleSource): array
    {
        $none = ['principals' => [], 'complete' => false];
        $ok = fn (string ...$p) => ['principals' => $p, 'complete' => true];

        switch ($node[0]) {
            case 'bool':
                return $node[1] ? $ok('__true') : $ok();
            case 'or':
                $all = ['principals' => [], 'complete' => true];
                foreach ($node[1] as $child) {
                    $r = self::translate($child, $roleFunctions, $roleSource);
                    $all['principals'] = array_merge($all['principals'], $r['principals']);
                    $all['complete'] = $all['complete'] && $r['complete'];
                }

                return $all;
            case 'and':
                // "logged in AND x" is just x; anything else can't be expressed.
                $rest = array_values(array_filter($node[1], fn ($c) => ! self::isLoggedInCheck($c)));
                if (! $rest) {
                    return $ok('auth');
                }

                return count($rest) === 1 ? self::translate($rest[0], $roleFunctions, $roleSource) : $none;
            case 'isnull':
                return $node[2] && self::isUid($node[1]) ? $ok('auth') : $none;
            case 'cmp':
                [, $op, $l, $r] = $node;
                if ($op !== '=') {
                    return $none;
                }
                foreach ([[$l, $r], [$r, $l]] as [$a, $b]) {
                    if (self::isUid($a) && $b[0] === 'col') {
                        return $ok('owner:' . $b[1]);
                    }
                    if (self::isRole($a, $roleFunctions, $roleSource) && $b[0] === 'lit' && is_string($b[1])) {
                        return $ok('role:' . $b[1]);
                    }
                    if ($b[0] === 'col' && ($field = self::profileField($a, $roleSource)) !== null) {
                        return $ok('owner:' . $b[1] . '=' . $field);
                    }
                    if ($a[0] === 'fn' && $a[1] === 'auth.role' && $b[0] === 'lit') {
                        return $ok($b[1] === 'anon' ? 'public' : 'auth');
                    }
                }

                return $none;
            case 'in':
                $values = array_map(fn ($v) => $v[0] === 'lit' && is_string($v[1]) ? $v[1] : null, $node[2]);
                if (self::isRole($node[1], $roleFunctions, $roleSource) && ! in_array(null, $values, true)) {
                    return $ok('role:' . implode(',', $values));
                }

                return $none;
            case 'exists':
                $roles = self::rolesFromExists($node[1], $roleSource);

                return $roles ? $ok('role:' . implode(',', $roles)) : $none;
        }

        return $none;
    }

    private static function isUid(array $node): bool
    {
        if ($node[0] === 'fn') {
            return $node[1] === 'auth.uid' && ! $node[2];
        }
        if ($node[0] === 'subq' && $node[1]['from'] === null && count($node[1]['cols']) === 1) {
            return self::isUid($node[1]['cols'][0]);
        }

        return false;
    }

    private static function isLoggedInCheck(array $node): bool
    {
        return ($node[0] === 'isnull' && $node[2] && self::isUid($node[1]))
            || ($node[0] === 'cmp' && $node[1] === '=' && $node[2][0] === 'fn' && $node[2][1] === 'auth.role' && ($node[3][1] ?? null) === 'authenticated');
    }

    /**
     * role_fn(), or (select role from profiles where id = auth.uid()), or
     * coalesce(either, '…'): a caller without a role then compares as '…',
     * which no role rule matches, so it changes nothing.
     */
    private static function isRole(array $node, array $roleFunctions, ?array $roleSource): bool
    {
        if ($node[0] === 'fn' && $node[1] === 'coalesce' && count($node[2]) === 2 && $node[2][1][0] === 'lit') {
            return self::isRole($node[2][0], $roleFunctions, $roleSource);
        }
        if ($node[0] === 'fn' && ! $node[2]) {
            return in_array(preg_replace('/^public\./', '', $node[1]), $roleFunctions, true);
        }

        return $roleSource !== null && self::profileField($node, $roleSource) === $roleSource[1];
    }

    /** (select F from profiles where id = auth.uid()) → F */
    private static function profileField(array $node, ?array $roleSource): ?string
    {
        if ($roleSource === null || $node[0] !== 'subq') {
            return null;
        }
        $select = $node[1];
        if ($select['from'] !== $roleSource[0] || count($select['cols']) !== 1 || $select['cols'][0][0] !== 'col' || $select['where'] === null) {
            return null;
        }

        return self::isIdMatch($select['where'], $select['alias']) ? $select['cols'][0][1] : null;
    }

    /** exists (select 1 from profiles p where p.id = auth.uid() and p.role in (…)) → roles */
    private static function rolesFromExists(array $select, ?array $roleSource): ?array
    {
        if ($roleSource === null || $select['from'] !== $roleSource[0] || ($select['where'][0] ?? null) !== 'and') {
            return null;
        }
        $idMatched = false;
        $roles = null;
        foreach ($select['where'][1] as $part) {
            if (self::isIdMatch($part, $select['alias'])) {
                $idMatched = true;
            } elseif ($part[0] === 'cmp' && $part[1] === '=' && $part[2][0] === 'col' && $part[2][1] === $roleSource[1] && $part[3][0] === 'lit') {
                $roles = [(string) $part[3][1]];
            } elseif ($part[0] === 'in' && $part[1][0] === 'col' && $part[1][1] === $roleSource[1]) {
                $roles = array_map(fn ($v) => (string) ($v[1] ?? ''), $part[2]);
            } else {
                return null;
            }
        }

        return $idMatched ? $roles : null;
    }

    private static function isIdMatch(array $node, ?string $alias): bool
    {
        if ($node[0] !== 'cmp' || $node[1] !== '=') {
            return false;
        }
        foreach ([[$node[2], $node[3]], [$node[3], $node[2]]] as [$a, $b]) {
            if ($a[0] === 'col' && $a[1] === 'id' && ($a[2] === null || $a[2] === $alias) && self::isUid($b)) {
                return true;
            }
        }

        return false;
    }
}
