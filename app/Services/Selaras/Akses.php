<?php

namespace App\Services\Selaras;

use App\Models\User;

/** Who may manage or view all SELARAS data; see config/selaras.php. */
class Akses
{
    public static function kelola(?User $user): bool
    {
        return self::terdaftar($user, 'managers');
    }

    public static function lihatSemua(?User $user): bool
    {
        return self::kelola($user) || self::terdaftar($user, 'viewers');
    }

    private static function terdaftar(?User $user, string $daftar): bool
    {
        return $user !== null && in_array(
            strtolower((string) $user->email),
            array_map('strtolower', (array) config("selaras.$daftar", [])),
            true
        );
    }
}
