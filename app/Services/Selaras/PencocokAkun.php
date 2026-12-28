<?php

namespace App\Services\Selaras;

use App\Models\SelarasPegawai;
use App\Models\User;
use App\Services\OmegaRoster;

/**
 * Finds the RENTAK account of an employee by name, ignoring gelar.
 *
 * This only runs when the manager imports or adds someone, and the result is
 * stored as user_id. It is deliberately not done at page view: people can edit
 * their own display name, which must never open somebody else's data.
 */
class PencocokAkun
{
    /** @var array<string, array<int, int>>|null normalised name => user ids */
    private ?array $akun = null;

    public function __construct(private OmegaRoster $roster)
    {
    }

    /** The one matching account that is not linked to someone else yet. */
    public function cari(string $nama): ?int
    {
        if ($this->akun === null) {
            $this->akun = [];
            foreach (User::query()->get(['id', 'name']) as $user) {
                $this->akun[$this->roster->normalize($user->name)][] = $user->id;
            }
        }

        $kunci = $this->roster->normalize($nama);
        $cocok = $kunci === '' ? [] : ($this->akun[$kunci] ?? []);
        if (count($cocok) !== 1 || SelarasPegawai::where('user_id', $cocok[0])->exists()) {
            return null;
        }

        return $cocok[0];
    }
}
