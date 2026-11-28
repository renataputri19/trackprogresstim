<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A login session's refresh token (stored hashed). */
class HostedAppRefreshToken extends Model
{
    protected $fillable = ['hosted_app_id', 'user_uid', 'session_id', 'token_hash', 'revoked_at'];

    protected $casts = ['revoked_at' => 'datetime'];
}
