<?php

namespace App\Services\Selaras;

use App\Models\SelarasPak;
use App\Models\SelarasPegawai;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a SKP rating into angka kredit and stores the resulting PAK.
 */
class HitungPak
{
    public static function konversi(float $koefisien, int $persentase, int $bulan): float
    {
        return round($bulan / 12 * $persentase / 100 * $koefisien, 3);
    }

    /**
     * AK owned before $bulanAwal/$tahun.
     *
     * The stored angka kredit is cumulative up to ak_per, so when the period
     * being assessed is already part of it (December 2026 AK already contains
     * the 2026 SKP) that part has to come off first; otherwise the PAK would
     * count the same months twice. Months with a saved PAK are taken off at
     * their real value, the others at the "Baik" rate the data assumes.
     */
    public function akLama(SelarasPegawai $p, int $tahun, int $bulanAwal): float
    {
        $awal = Carbon::create($tahun, $bulanAwal, 1);
        // Months before the current jabatan never counted towards this AK.
        if ($p->tmt_jabatan && $p->tmt_jabatan->copy()->startOfMonth()->gt($awal)) {
            $awal = Carbon::instance($p->tmt_jabatan)->copy()->startOfMonth();
        }
        $bulan = $this->indeks($p->ak_per->year, $p->ak_per->month) - $this->indeks($awal->year, $awal->month) + 1;
        if ($bulan <= 0) {
            return round((float) $p->angka_kredit, 3);
        }

        $ak = (float) $p->angka_kredit;
        foreach ($p->pak as $pak) {
            $mulai = $this->indeks($pak->tahun, $pak->bulan_awal);
            $sampai = $this->indeks($pak->tahun, $pak->bulan_akhir);
            if ($mulai >= $this->indeks($awal->year, $awal->month)
                && $sampai <= $this->indeks($p->ak_per->year, $p->ak_per->month)) {
                $ak -= $pak->ak_konversi;
                $bulan -= $pak->jumlahBulan();
            }
        }

        return max(0.0, round($ak - max(0, $bulan) * $p->koefisien / 12, 3));
    }

    /**
     * Save (or replace) the PAK of one period and, when the period reaches the
     * month the employee's AK is known up to, make the PAK total their new AK.
     *
     * @param  array<string, mixed>  $in  validated input
     */
    public function simpan(SelarasPegawai $pegawai, array $in, User $oleh): SelarasPak
    {
        return DB::transaction(function () use ($pegawai, $in, $oleh) {
            /** @var SelarasPegawai $p */
            $p = SelarasPegawai::query()->lockForUpdate()->findOrFail($pegawai->id);
            [$tahun, $awal, $akhir] = [(int) $in['tahun'], (int) $in['bulan_awal'], (int) $in['bulan_akhir']];

            $this->pastikanPeriode($p, $tahun, $awal, $akhir);

            $persen = (int) config('selaras.predikat')[$in['predikat']];
            $lama = round((float) $in['ak_lama'], 3);
            $konversi = self::konversi((float) $p->koefisien, $persen, $akhir - $awal + 1);
            $total = round($lama + $konversi, 3);

            $pak = $p->pak()->firstOrNew(['tahun' => $tahun, 'bulan_awal' => $awal, 'bulan_akhir' => $akhir]);
            $pak->fill([
                'predikat' => $in['predikat'],
                'persentase' => $persen,
                'koefisien' => $p->koefisien,
                'ak_lama' => $lama,
                'ak_konversi' => $konversi,
                'ak_total' => $total,
                'nomor' => $in['nomor'] ?? null,
                'nomor_konversi' => $in['nomor_konversi'] ?? null,
                'tanggal' => $in['tanggal'],
                'pejabat_nama' => $in['pejabat_nama'],
                'pejabat_nip' => $in['pejabat_nip'] ?? null,
                'pejabat_jabatan' => $in['pejabat_jabatan'] ?? null,
                'data' => $this->salinan($p),
                'created_by' => $oleh->id,
            ]);

            $ujung = Carbon::create($tahun, $akhir, 1);
            if ($ujung->gte($p->ak_per->copy()->startOfMonth())) {
                if ($pak->ak_sebelum === null) {
                    $pak->ak_sebelum = $p->angka_kredit;
                    $pak->ak_per_sebelum = $p->ak_per;
                }
                $p->update(['angka_kredit' => $total, 'ak_per' => $ujung, 'updated_by' => $oleh->id]);
            }
            $pak->save();

            return $pak;
        });
    }

    /**
     * Delete a PAK. The employee's AK goes back to what it was, unless it has
     * been changed since.
     *
     * @return bool whether the AK was put back
     */
    public function hapus(SelarasPak $pak, User $oleh): bool
    {
        return DB::transaction(function () use ($pak, $oleh) {
            $p = SelarasPegawai::query()->lockForUpdate()->findOrFail($pak->selaras_pegawai_id);
            $kembali = $pak->ak_sebelum !== null
                && abs($p->angka_kredit - $pak->ak_total) < 0.0005
                && $this->indeks($p->ak_per->year, $p->ak_per->month) === $this->indeks($pak->tahun, $pak->bulan_akhir);
            if ($kembali) {
                $p->update([
                    'angka_kredit' => $pak->ak_sebelum,
                    'ak_per' => $pak->ak_per_sebelum,
                    'updated_by' => $oleh->id,
                ]);
            }
            $pak->delete();

            return $kembali;
        });
    }

    private function pastikanPeriode(SelarasPegawai $p, int $tahun, int $awal, int $akhir): void
    {
        if ($p->tmt_jabatan && $this->indeks($tahun, $awal) < $this->indeks($p->tmt_jabatan->year, $p->tmt_jabatan->month)) {
            throw ValidationException::withMessages([
                'bulan_awal' => 'Periode dimulai sebelum TMT jabatan ('.Format::tanggal($p->tmt_jabatan).').',
            ]);
        }

        foreach ($p->pak as $lain) {
            $sama = $lain->tahun === $tahun && $lain->bulan_awal === $awal && $lain->bulan_akhir === $akhir;
            if (! $sama && $lain->tahun === $tahun && $lain->bulan_awal <= $akhir && $lain->bulan_akhir >= $awal) {
                throw ValidationException::withMessages([
                    'bulan_awal' => 'Periode ini tumpang tindih dengan PAK '.$lain->periode().' yang sudah tersimpan. Hapus PAK itu dulu agar bulan yang sama tidak dihitung dua kali.',
                ]);
            }
        }

        if ($this->indeks($tahun, $awal) > $this->indeks($p->ak_per->year, $p->ak_per->month) + 1) {
            throw ValidationException::withMessages([
                'bulan_awal' => 'Angka kredit pegawai ini baru sampai '.Format::bulanTahun($p->ak_per).', jadi periode harus dimulai paling lambat bulan berikutnya.',
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function salinan(SelarasPegawai $p): array
    {
        return [
            'nama' => $p->nama,
            'nip' => $p->nip,
            'karpeg' => $p->karpeg,
            'tempat_lahir' => $p->tempat_lahir,
            'tanggal_lahir' => $p->tanggalLahir()?->toDateString(),
            'jenis_kelamin' => $p->jenisKelamin(),
            'jabatan' => $p->jabatan,
            'jenjang' => $p->jenjang,
            'tmt_jabatan' => $p->tmt_jabatan?->toDateString(),
            'golongan' => $p->golongan,
            'tmt_golongan' => $p->tmt_golongan->toDateString(),
            'target_pangkat' => $p->target_pangkat,
            'target_jenjang' => $p->target_jenjang,
        ];
    }

    private function indeks(int $tahun, int $bulan): int
    {
        return $tahun * 12 + $bulan;
    }
}
