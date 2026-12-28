<?php

namespace App\Services\Selaras;

use App\Models\SelarasPegawai;

/** Default coefficient and targets of a jenjang, and a check against them. */
class AturanTarget
{
    /** @return array{koefisien: float, target_jenjang: ?float, target_pangkat: ?float} */
    public static function untuk(string $jenjang, string $golongan): array
    {
        $aturan = config('selaras.jenjang.'.$jenjang);

        return [
            'koefisien' => (float) $aturan['koefisien'],
            'target_jenjang' => $aturan['target'] === null ? null : (float) $aturan['target'],
            'target_pangkat' => isset($aturan['golongan'][$golongan]) ? (float) $aturan['golongan'][$golongan] : null,
        ];
    }

    /**
     * Targets are cumulative within a jenjang, so the pangkat target must fit
     * the jenjang target. Terampil has two valid sets: 20/40/60 when appointed
     * from II/b, or 20 (II/c) and 40 (II/d) when appointed from II/c.
     */
    public static function catatan(SelarasPegawai $p): ?string
    {
        $aturan = self::untuk($p->jenjang, $p->golongan);
        $pangkat = $aturan['target_pangkat'];
        $jenjang = $aturan['target_jenjang'];

        if ($p->jenjang === 'Terampil' && $p->target_jenjang == 40) {
            $jenjang = 40.0;
            $pangkat = ['II/c' => 20.0, 'II/d' => 40.0][$p->golongan] ?? $pangkat;
        }
        // Ahli Pertama appointed straight at III/b needs 50 instead of 100.
        if ($p->jenjang === 'Ahli Pertama' && $p->golongan === 'III/b' && $p->target_jenjang == 50) {
            $jenjang = $pangkat = 50.0;
        }

        $beda = [];
        if ($pangkat !== null && $p->target_pangkat != $pangkat) {
            $beda[] = 'target pangkat '.Format::ak($p->target_pangkat).', menurut aturan '.Format::ak($pangkat);
        }
        if ($jenjang !== null && $p->target_jenjang != $jenjang) {
            $beda[] = 'target jenjang '.Format::ak($p->target_jenjang).', menurut aturan '.Format::ak($jenjang);
        }

        return $beda ? ucfirst(implode('; ', $beda)).' (Peraturan BKN 3/2023 Pasal 21, dengan target jenjang '.Format::ak($p->target_jenjang).').' : null;
    }
}
