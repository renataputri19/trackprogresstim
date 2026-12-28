<?php

namespace App\Models;

use App\Services\Selaras\Capaian;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A Statistisi / Pranata Komputer whose angka kredit SELARAS follows.
 */
class SelarasPegawai extends Model
{
    protected $table = 'selaras_pegawai';

    protected $fillable = [
        'user_id', 'nama', 'nip', 'nip_bps', 'jabatan', 'jenjang', 'tmt_jabatan',
        'golongan', 'tmt_golongan', 'pendidikan', 'karpeg', 'tempat_lahir',
        'angka_kredit', 'ak_per', 'koefisien', 'target_pangkat', 'target_jenjang',
        'updated_by',
    ];

    protected $casts = [
        'tmt_jabatan' => 'date',
        'tmt_golongan' => 'date',
        'ak_per' => 'date',
        'angka_kredit' => 'float',
        'koefisien' => 'float',
        'target_pangkat' => 'float',
        'target_jenjang' => 'float',
    ];

    private ?Capaian $capaian = null;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function pak(): HasMany
    {
        return $this->hasMany(SelarasPak::class)->orderByDesc('tahun')->orderByDesc('bulan_awal');
    }

    /** Progress towards the next pangkat and jenjang. */
    public function capaian(): Capaian
    {
        return $this->capaian ??= new Capaian($this);
    }

    public function namaJabatan(): string
    {
        return $this->jabatan.' '.$this->jenjang;
    }

    public function namaPangkat(): string
    {
        return config('selaras.pangkat.'.$this->golongan, '');
    }

    public function inisial(): string
    {
        $kata = preg_split('/\s+/', trim(explode(',', $this->nama)[0])) ?: ['?'];
        $akhir = count($kata) > 1 ? mb_substr(end($kata), 0, 1) : '';

        return mb_strtoupper(mb_substr($kata[0], 0, 1).$akhir);
    }

    /** A NIP starts with the date of birth (YYYYMMDD)... */
    public function tanggalLahir(): ?Carbon
    {
        [$y, $m, $d] = [(int) substr($this->nip, 0, 4), (int) substr($this->nip, 4, 2), (int) substr($this->nip, 6, 2)];

        return checkdate($m ?: 13, $d, $y ?: 1) ? Carbon::create($y, $m, $d) : null;
    }

    /** ...and its 15th digit is the sex (1 = male, 2 = female). */
    public function jenisKelamin(): ?string
    {
        return ['1' => 'Laki-laki', '2' => 'Perempuan'][substr($this->nip, 14, 1)] ?? null;
    }
}
