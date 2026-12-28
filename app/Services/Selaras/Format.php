<?php

namespace App\Services\Selaras;

use DateTimeInterface;

/** Indonesian numbers and dates, independent of the server's locale data. */
class Format
{
    private const BULAN = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    /** @return array<int, string> 1..12 => month name */
    public static function bulan(): array
    {
        return self::BULAN;
    }

    public static function namaBulan(int $bulan): string
    {
        return self::BULAN[$bulan] ?? '';
    }

    /** 26.042 -> "26,042", 37.5 -> "37,5", 200.0 -> "200" */
    public static function ak(?float $nilai): string
    {
        if ($nilai === null) {
            return '–';
        }
        $teks = number_format($nilai, 3, ',', '.');

        return rtrim(rtrim($teks, '0'), ',');
    }

    /** Fixed three decimals, as on a PAK. */
    public static function ak3(?float $nilai): string
    {
        return $nilai === null ? '' : number_format($nilai, 3, ',', '.');
    }

    public static function tanggal(?DateTimeInterface $t): string
    {
        return $t ? $t->format('j').' '.self::namaBulan((int) $t->format('n')).' '.$t->format('Y') : '–';
    }

    public static function bulanTahun(?DateTimeInterface $t): string
    {
        return $t ? self::namaBulan((int) $t->format('n')).' '.$t->format('Y') : '–';
    }
}
