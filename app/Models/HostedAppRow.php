<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row of a hosted app's table, stored as a JSON object in `data`. */
class HostedAppRow extends Model
{
    protected $fillable = ['hosted_app_id', 'table_name', 'row_key', 'data'];
}
