<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved copy of a hosted app's whole database ("Simpan Data Prod"):
 * tables, rows and users, gzip-compressed in `payload`. Select META_COLUMNS
 * when the payload isn't needed.
 */
class HostedAppSnapshot extends Model
{
    public const META_COLUMNS = ['id', 'hosted_app_id', 'label', 'reason', 'stats', 'size', 'created_by', 'created_at', 'updated_at'];

    public const REASONS = [
        'manual' => 'Disimpan manual',
        'before_update' => 'Otomatis sebelum update aplikasi',
        'before_import' => 'Otomatis sebelum impor data',
        'before_restore' => 'Otomatis sebelum pemulihan',
        'before_clone' => 'Otomatis sebelum salin data',
        'before_table_delete' => 'Otomatis sebelum hapus tabel',
    ];

    protected $fillable = ['label', 'reason', 'stats', 'size', 'payload', 'created_by'];

    protected $hidden = ['payload'];

    protected $casts = ['stats' => 'array', 'size' => 'integer'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isAutomatic(): bool
    {
        return $this->reason !== 'manual';
    }

    public function rowCount(): int
    {
        return (int) array_sum((array) (($this->stats ?? [])['tables'] ?? []));
    }
}
