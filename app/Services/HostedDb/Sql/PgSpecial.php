<?php

namespace App\Services\HostedDb\Sql;

/** Values that aren't plain literals. */
enum PgSpecial: string
{
    case Default = 'default';
    case Unknown = 'unknown';
    case Now = 'now()';
    case Uuid = 'uuid()';
    case Today = 'today()';
}
