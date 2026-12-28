<?php

namespace App\Models;

use App\Services\Selaras\Format;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Penetapan Angka Kredit made in SELARAS for one assessment period.
 */
class SelarasPak extends Model
{
    protected $table = 'selaras_pak';

    protected $fillable = [
        'selaras_pegawai_id', 'tahun', 'bulan_awal', 'bulan_akhir', 'predikat',
        'persentase', 'koefisien', 'ak_lama', 'ak_konversi', 'ak_total', 'nomor',
        'nomor_konversi', 'tanggal', 'pejabat_nama', 'pejabat_nip', 'pejabat_jabatan',
        'data', 'ak_sebelum', 'ak_per_sebelum', 'created_by',
    ];

    protected $casts = [
        'tanggal' => 'date',
        'ak_per_sebelum' => 'date',
        'data' => 'array',
        'koefisien' => 'float',
        'ak_lama' => 'float',
        'ak_konversi' => 'float',
        'ak_total' => 'float',
        'ak_sebelum' => 'float',
        'tahun' => 'integer',
        'bulan_awal' => 'integer',
        'bulan_akhir' => 'integer',
    ];

    public function pegawai(): BelongsTo
    {
        return $this->belongsTo(SelarasPegawai::class, 'selaras_pegawai_id');
    }

    public function jumlahBulan(): int
    {
        return $this->bulan_akhir - $this->bulan_awal + 1;
    }

    /** "Januari – Desember 2026" */
    public function periode(): string
    {
        $awal = Format::namaBulan($this->bulan_awal);

        return ($this->bulan_awal === $this->bulan_akhir ? $awal : $awal.' – '.Format::namaBulan($this->bulan_akhir)).' '.$this->tahun;
    }
}
