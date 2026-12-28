<?php

namespace App\Services\Selaras;

use App\Models\SelarasPegawai;
use Illuminate\Support\Carbon;

/**
 * How far an employee is from the next pangkat and the next jenjang, following
 * Peraturan BKN 3/2023. Estimates assume every coming SKP is rated "Baik".
 */
class Capaian
{
    // Status of either track, most urgent first.
    public const SIAP = 'siap';
    public const MENUNGGU = 'menunggu';       // AK reached, 2 years in pangkat not yet
    public const JENJANG_DULU = 'jenjang';    // pangkat only after the next jenjang (Pasal 19)
    public const HAMPIR = 'hampir';
    public const BERPROSES = 'berproses';
    public const PUNCAK = 'puncak';           // nothing higher in this category
    public const KOSONG = 'kosong';           // target not filled in

    public readonly float $ak;

    public readonly ?string $jenjangBerikut;

    public readonly ?string $golonganBerikut;

    /** At the last golongan of this jenjang: pangkat needs the next jenjang first. */
    public readonly bool $perluNaikJenjang;

    public function __construct(private SelarasPegawai $p)
    {
        $this->ak = (float) $p->angka_kredit;
        $aturan = config('selaras.jenjang.'.$p->jenjang, []);
        $this->jenjangBerikut = $aturan['berikut'] ?? null;

        $semua = array_keys(config('selaras.pangkat'));
        $i = array_search($p->golongan, $semua, true);
        $diPuncak = $p->golongan === array_key_last($aturan['golongan'] ?? []);

        $this->perluNaikJenjang = $diPuncak && $this->jenjangBerikut !== null;
        $this->golonganBerikut = $i === false || ($diPuncak && $this->jenjangBerikut === null)
            ? null
            : ($semua[$i + 1] ?? null);
    }

    /* ---------------------------- Kenaikan jenjang --------------------------- */

    public function statusJenjang(): string
    {
        if ($this->jenjangBerikut === null) {
            return self::PUNCAK;
        }

        return $this->statusAk($this->p->target_jenjang);
    }

    public function persenJenjang(): int
    {
        return $this->persen($this->p->target_jenjang);
    }

    public function kurangJenjang(): float
    {
        return $this->kurang($this->p->target_jenjang);
    }

    /** Month in which the AK target is reached; null when reached or no target. */
    public function perkiraanJenjang(): ?Carbon
    {
        return $this->perkiraanAk($this->p->target_jenjang);
    }

    /* ---------------------------- Kenaikan pangkat --------------------------- */

    public function statusPangkat(): string
    {
        if ($this->golonganBerikut === null) {
            return self::PUNCAK;
        }
        if ($this->perluNaikJenjang) {
            return self::JENJANG_DULU;
        }
        $status = $this->statusAk($this->p->target_pangkat);

        return $status === self::SIAP && ! $this->masaPangkatCukup() ? self::MENUNGGU : $status;
    }

    public function persenPangkat(): int
    {
        return $this->persen($this->p->target_pangkat);
    }

    public function kurangPangkat(): float
    {
        return $this->kurang($this->p->target_pangkat);
    }

    public function perkiraanAkPangkat(): ?Carbon
    {
        return $this->perkiraanAk($this->p->target_pangkat);
    }

    /** Earliest month for the next pangkat: AK reached AND two years served. */
    public function perkiraanPangkat(): ?Carbon
    {
        $ak = $this->perkiraanAkPangkat();
        $masa = $this->masaPangkatCukup() ? null : $this->masaPangkatPada();

        return $ak && $masa ? $ak->max($masa) : ($ak ?? $masa);
    }

    /** Date on which the minimum time in the current pangkat is served. */
    public function masaPangkatPada(): Carbon
    {
        return Carbon::instance($this->p->tmt_golongan)->copy()
            ->addYearsNoOverflow((int) config('selaras.minimal_tahun_pangkat', 2));
    }

    public function masaPangkatCukup(): bool
    {
        return $this->masaPangkatPada()->toDateString() <= self::hariIni()->toDateString();
    }

    /* -------------------------------- Umum ---------------------------------- */

    /** Something can be processed now: UKOM for the next jenjang, or the pangkat. */
    public function siap(): bool
    {
        return $this->statusJenjang() === self::SIAP || $this->statusPangkat() === self::SIAP;
    }

    /** Close to a target, or only waiting for the two years. */
    public function hampir(): bool
    {
        return ! $this->siap() && (
            $this->statusJenjang() === self::HAMPIR
            || in_array($this->statusPangkat(), [self::HAMPIR, self::MENUNGGU], true)
        );
    }

    /** The highest progress of both tracks, used for sorting. */
    public function persenTertinggi(): int
    {
        return max($this->persenJenjang(), $this->perluNaikJenjang ? 0 : $this->persenPangkat());
    }

    public static function hariIni(): Carbon
    {
        return now('Asia/Jakarta')->startOfDay();
    }

    /** @return array{0: string, 1: string} label and tone of a status */
    public static function label(string $status, bool $jenjang = false): array
    {
        return match ($status) {
            self::SIAP => [$jenjang ? 'Siap uji kompetensi' : 'Siap usul', 'ok'],
            self::MENUNGGU => ['Menunggu 2 tahun', 'warn'],
            self::JENJANG_DULU => ['Naik jenjang dulu', 'info'],
            self::HAMPIR => ['Hampir tercapai', 'warn'],
            self::PUNCAK => [$jenjang ? 'Jenjang puncak' : 'Pangkat puncak', 'muted'],
            self::KOSONG => ['Target belum diisi', 'muted'],
            default => ['Berproses', 'muted'],
        };
    }

    private function statusAk(?float $target): string
    {
        if (! $target) {
            return self::KOSONG;
        }
        if ($this->ak >= $target) {
            return self::SIAP;
        }

        return $this->persen($target) >= (int) config('selaras.ambang_hampir', 80) ? self::HAMPIR : self::BERPROSES;
    }

    /** Rounded down, so 99.9 never reads as 100%. */
    private function persen(?float $target): int
    {
        return $target ? (int) min(100, floor($this->ak / $target * 100)) : 0;
    }

    private function kurang(?float $target): float
    {
        return $target ? max(0.0, round($target - $this->ak, 3)) : 0.0;
    }

    private function perkiraanAk(?float $target): ?Carbon
    {
        $koefisien = (float) $this->p->koefisien;
        if (! $target || $this->ak >= $target || $koefisien <= 0) {
            return null;
        }

        return Carbon::instance($this->p->ak_per)->copy()->startOfMonth()
            ->addMonthsNoOverflow(self::bulanMenuju($target - $this->ak, $koefisien));
    }

    /**
     * Whole months needed for $kurang AK. A part of a month counts as a month:
     * the target is only reached when that month is complete. The small margin
     * absorbs AK being stored with three decimals.
     */
    public static function bulanMenuju(float $kurang, float $koefisien): int
    {
        return max(0, (int) ceil($kurang / ($koefisien / 12) - 0.005));
    }
}
