<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** One anonymous answer sheet. Deliberately has no link to who submitted it. */
class SboResponse extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['edition', 'answers', 'released'];

    protected $casts = [
        'answers' => 'array',
        'released' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Fully random (v4). Laravel's HasUuids is time-ordered, which would
        // reveal the order in which people submitted.
        static::creating(fn (self $response) => $response->id = (string) Str::uuid());
    }
}
