<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Records THAT an employee filled in the survey, never what they answered. */
class SboParticipant extends Model
{
    public $timestamps = false;

    protected $fillable = ['edition', 'name', 'user_id'];
}
