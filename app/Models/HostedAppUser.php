<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A login account of a hosted app (its own users, separate from RENTAK's).
 * `uid` is the id the app sees; it is kept from Supabase on import so rows
 * that point at a user (profiles.id, dibuat_oleh) stay linked.
 */
class HostedAppUser extends Model
{
    protected $fillable = ['uid', 'email', 'password', 'role', 'user_metadata', 'last_sign_in_at'];

    protected $hidden = ['password'];

    protected $casts = [
        'user_metadata' => 'array',
        'last_sign_in_at' => 'datetime',
    ];
}
