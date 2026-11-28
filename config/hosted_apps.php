<?php

return [
    /*
    | Server-side logic for hosted apps that moved off Supabase: each pack
    | re-implements an app's SQL functions and triggers in PHP. Chosen per
    | app on its Database page (Kelola Aplikasi → app → Database).
    */
    'function_packs' => [
        'simpati' => App\Services\HostedDb\Packs\SimpatiPack::class,
    ],

    /*
    | Automatic copies of an app's data (before an update, import, restore…)
    | kept per app. Copies saved by hand are never removed automatically.
    */
    'keep_automatic_snapshots' => 20,

    /*
    | A copy larger than this (compressed) is refused, to stay well inside
    | MariaDB's 16 MB max_allowed_packet. Use "Unduh data" for bigger apps.
    */
    'max_snapshot_bytes' => 12 * 1024 * 1024,
];
