<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One table of a hosted app's database: its key, defaults, unique columns and
 * who may read or change it. The rows live in hosted_app_rows.
 */
class HostedAppTable extends Model
{
    public const OPERATIONS = ['select', 'insert', 'update', 'delete'];

    public const ID_TYPES = ['bigint', 'uuid', 'manual'];

    protected $fillable = ['name', 'primary_key', 'id_type', 'next_id', 'unique_keys', 'defaults', 'access'];

    protected $casts = [
        'next_id' => 'integer',
        'unique_keys' => 'array',
        'defaults' => 'array',
        'access' => 'array',
    ];

    public function app(): BelongsTo
    {
        return $this->belongsTo(HostedApp::class, 'hosted_app_id');
    }

    /** @return string[] the primary-key column(s) */
    public function keyColumns(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->primary_key))));
    }

    /** Access rule for one operation; tables default to "logged-in users only". */
    public function rule(string $operation): array
    {
        return array_values((array) (($this->access ?? [])[$operation] ?? ['auth']));
    }

    /** A rule in words: "Publik", "Login", "Role: admin · Pemilik (dibuat_oleh)", "Hanya fungsi". */
    public static function describeRule(array $rule): string
    {
        if (! $rule) {
            return 'Hanya fungsi';
        }
        $parts = array_map(function ($p) {
            $p = (string) $p;

            return match (true) {
                $p === 'public' => 'Publik',
                $p === 'auth' => 'Login',
                str_starts_with($p, 'role:') => 'Role: ' . str_replace(',', ', ', substr($p, 5)),
                str_starts_with($p, 'owner:') && str_contains($p, '=') => 'Pemilik (' . str_replace('=', ' = ', substr($p, 6)) . ' di profil)',
                str_starts_with($p, 'owner:') => 'Pemilik (' . substr($p, 6) . ')',
                default => $p,
            };
        }, $rule);

        return implode(' · ', $parts);
    }

    /** The rule as the table form shows it: mode + roles + owner column. */
    public function ruleForm(string $operation): array
    {
        $rule = $this->rule($operation);
        if ($rule === []) {
            return ['mode' => 'none', 'roles' => '', 'owner' => ''];
        }
        if ($rule === ['public'] || $rule === ['auth']) {
            return ['mode' => $rule[0], 'roles' => '', 'owner' => ''];
        }
        $roles = '';
        $owner = '';
        foreach ($rule as $p) {
            if (str_starts_with($p, 'role:')) {
                $roles = str_replace(',', ', ', substr($p, 5));
            } elseif (str_starts_with($p, 'owner:')) {
                $owner = substr($p, 6);
            }
        }

        return ['mode' => 'rules', 'roles' => $roles, 'owner' => $owner];
    }
}
