<?php

namespace App\Services\Selaras;

use App\Models\SelarasPegawai;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reads the "PAK Pegawai BPS Kota Batam" workbook. Columns are found by their
 * heading, rows are matched on NIP, and only Statistisi / Pranata Komputer are
 * taken; the estimate columns are ignored because SELARAS computes them itself.
 */
class ImporPegawai
{
    private const KOLOM = [
        'nip_bps' => '/^nip bps$/',
        'nip' => '/^nip$/',
        'nama' => '/^nama( lengkap| pegawai)?$/',
        'jabatan' => '/^jabatan$/',
        'tmt_jabatan' => '/^tmt jabatan/',
        'golongan' => '/^golongan/',
        'tmt_golongan' => '/^tmt gol/',
        'pendidikan' => '/^pendidikan/',
        'angka_kredit' => '/^angka kredit kumulatif/',
        'koefisien' => '/^koefisien/',
        'target_jenjang' => '/^target ak kenaikan jenjang/',
        'target_pangkat' => '/^target ak kenaikan pangkat/',
    ];

    private const WAJIB = ['nip', 'nama', 'jabatan', 'golongan', 'tmt_golongan', 'angka_kredit'];

    public function __construct(private PencocokAkun $pencocok)
    {
    }

    /**
     * @return array{baru: array<int,string>, berubah: array<int,string>, sama: int, lain: int, gagal: array<int,string>, catatan: array<int,string>, tanpa_akun: array<int,string>, ak_per: string}
     */
    public function jalankan(string $berkas, User $oleh): array
    {
        try {
            // Values only: styles, themes and drawings are not needed and can only fail.
            $sheet = (new Xlsx())->setReadDataOnly(true)->load($berkas)->getSheet(0);
        } catch (\Throwable $e) {
            report($e);
            // Only the manager sees this; without the cause nobody can tell a
            // damaged file from a server problem.
            $sebab = str_replace($berkas, 'berkas', $e->getMessage());
            throw ValidationException::withMessages(['berkas' => 'Berkas tidak dapat dibaca. Pastikan berupa Excel (.xlsx). Penyebab: '.mb_strimwidth($sebab, 0, 200, '…')]);
        }

        [$kolom, $akPer] = $this->judul($sheet);
        $hasil = ['baru' => [], 'berubah' => [], 'sama' => 0, 'lain' => 0, 'gagal' => [], 'catatan' => [], 'tanpa_akun' => [], 'ak_per' => Format::bulanTahun($akPer)];

        return DB::transaction(function () use ($sheet, $kolom, $akPer, $hasil, $oleh) {
            $sudah = [];
            for ($r = 2, $n = $sheet->getHighestDataRow(); $r <= $n; $r++) {
                $isi = array_map(fn (string $huruf) => $this->nilai($sheet->getCell($huruf.$r)), $kolom);
                $nama = $this->rapikan($isi['nama'] ?? '');
                if ($nama === '') {
                    continue;
                }
                $nip = preg_replace('/\s+/', '', (string) $isi['nip']);

                $jab = $this->jabatan((string) $isi['jabatan']);
                if ($jab === null) {
                    $hasil['lain']++;
                    if (SelarasPegawai::where('nip', $nip)->exists()) {
                        $hasil['catatan'][] = "$nama: di Excel sudah bukan Statistisi/Pranata Komputer (".$this->rapikan($isi['jabatan']).'), tetapi masih ada di SELARAS. Hapus bila memang sudah pindah jabatan.';
                    }
                    continue;
                }

                try {
                    $data = $this->baris($isi, $jab, $nama, $nip, $akPer);
                    if (isset($sudah[$nip])) {
                        throw new \InvalidArgumentException('NIP sama dengan baris '.$sudah[$nip]);
                    }
                } catch (\InvalidArgumentException $e) {
                    $hasil['gagal'][] = "Baris $r ($nama): ".$e->getMessage();
                    continue;
                }
                $sudah[$nip] = $r;

                $this->simpan($data, $oleh, $hasil);
            }

            if (! $sudah && ! $hasil['gagal']) {
                throw ValidationException::withMessages(['berkas' => 'Tidak ada baris Statistisi atau Pranata Komputer di sheet pertama.']);
            }

            return $hasil;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function simpan(array $data, User $oleh, array &$hasil): void
    {
        $p = SelarasPegawai::firstOrNew(['nip' => $data['nip']]);
        $lama = $p->exists ? $p->angka_kredit : null;
        if ($p->exists && $p->ak_per->gt($data['ak_per'])) {
            // SELARAS already knows a later month (e.g. from a PAK): keep it.
            $hasil['catatan'][] = $data['nama'].': angka kredit di SELARAS sudah sampai '.Format::bulanTahun($p->ak_per).', lebih baru dari Excel, jadi tidak diganti.';
            unset($data['angka_kredit'], $data['ak_per']);
        }
        $p->fill($data);
        $p->user_id ??= $this->pencocok->cari($data['nama']);

        if (! $p->exists) {
            $hasil['baru'][] = $data['nama'];
        } elseif ($p->isDirty()) {
            $hasil['berubah'][] = $data['nama'].(abs($lama - $p->angka_kredit) >= 0.0005
                ? ' (AK '.Format::ak($lama).' → '.Format::ak($p->angka_kredit).')'
                : '');
        } else {
            $hasil['sama']++;
        }

        if ($p->isDirty()) {
            $p->updated_by = $oleh->id;
            $p->save();
        }
        if ($p->user_id === null) {
            $hasil['tanpa_akun'][] = $data['nama'];
        }
        if ($catatan = AturanTarget::catatan($p)) {
            $hasil['catatan'][] = $data['nama'].': '.$catatan;
        }
    }

    /** @return array{0: array<string, string>, 1: Carbon} field => column letter, AK month */
    private function judul(Worksheet $sheet): array
    {
        $kolom = [];
        $akPer = null;
        foreach ($sheet->getRowIterator(1, 1)->current()->getCellIterator() as $sel) {
            $teks = mb_strtolower($this->rapikan($this->nilai($sel)));
            foreach (self::KOLOM as $nama => $pola) {
                if (! isset($kolom[$nama]) && preg_match($pola, $teks)) {
                    $kolom[$nama] = $sel->getColumn();
                    if ($nama === 'angka_kredit' && preg_match('/('.implode('|', array_map('mb_strtolower', Format::bulan())).')\s+(20\d\d)/', $teks, $m)) {
                        $bulan = array_search($m[1], array_map('mb_strtolower', Format::bulan()), true);
                        $akPer = Carbon::create((int) $m[2], $bulan, 1);
                    }
                }
            }
        }

        if ($kurang = array_diff(self::WAJIB, array_keys($kolom))) {
            throw ValidationException::withMessages(['berkas' => 'Kolom berikut tidak ditemukan di baris pertama: '.implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k), $kurang)).'.']);
        }
        if (! $akPer) {
            throw ValidationException::withMessages(['berkas' => 'Judul kolom "Angka Kredit Kumulatif" harus memuat bulan dan tahunnya, misalnya "(Desember 2026)".']);
        }

        return [$kolom, $akPer];
    }

    /**
     * @param  array<string, mixed>  $isi
     * @param  array{0: string, 1: string}  $jab
     * @return array<string, mixed>
     */
    private function baris(array $isi, array $jab, string $nama, string $nip, Carbon $akPer): array
    {
        if (! preg_match('/^\d{18}$/', $nip)) {
            throw new \InvalidArgumentException('NIP harus 18 angka (simpan kolom NIP sebagai teks).');
        }
        $golongan = str_replace(' ', '', (string) $isi['golongan']);
        if (! config('selaras.pangkat.'.$golongan)) {
            throw new \InvalidArgumentException('golongan "'.$golongan.'" tidak dikenal.');
        }
        $ak = $this->angka($isi['angka_kredit']);
        if ($ak === null || $ak < 0) {
            throw new \InvalidArgumentException('angka kredit kosong atau bukan angka.');
        }
        $tmtGolongan = $this->tanggal($isi['tmt_golongan']);
        if (! $tmtGolongan) {
            throw new \InvalidArgumentException('TMT golongan kosong atau bukan tanggal.');
        }

        $bawaan = AturanTarget::untuk($jab[1], $golongan);

        return [
            'nama' => $nama,
            'nip' => $nip,
            'nip_bps' => $this->rapikan($isi['nip_bps'] ?? '') ?: null,
            'jabatan' => $jab[0],
            'jenjang' => $jab[1],
            'tmt_jabatan' => $this->tanggal($isi['tmt_jabatan'] ?? null),
            'golongan' => $golongan,
            'tmt_golongan' => $tmtGolongan,
            'pendidikan' => $this->rapikan($isi['pendidikan'] ?? '') ?: null,
            'angka_kredit' => round($ak, 3),
            'ak_per' => $akPer,
            'koefisien' => $this->angka($isi['koefisien'] ?? null) ?: $bawaan['koefisien'],
            'target_jenjang' => $this->target($isi['target_jenjang'] ?? null) ?? $bawaan['target_jenjang'],
            'target_pangkat' => $this->target($isi['target_pangkat'] ?? null) ?? $bawaan['target_pangkat'],
        ];
    }

    /** @return array{0: string, 1: string}|null [jabatan, jenjang] */
    private function jabatan(string $teks): ?array
    {
        foreach (config('selaras.jabatan') as $jabatan) {
            foreach (array_keys(config('selaras.jenjang')) as $jenjang) {
                if (strcasecmp($this->rapikan($teks), "$jabatan $jenjang") === 0) {
                    return [$jabatan, $jenjang];
                }
            }
        }

        return null;
    }

    private function nilai(Cell $sel): mixed
    {
        $v = $sel->isFormula() ? $sel->getOldCalculatedValue() : $sel->getValue();

        return is_object($v) ? (string) $v : $v;
    }

    private function rapikan(mixed $v): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $v));
    }

    /** "192,5" and 192.5 alike */
    private function angka(mixed $v): ?float
    {
        if (is_string($v)) {
            $v = str_replace(',', '.', $this->rapikan($v));
        }

        return is_numeric($v) ? (float) $v : null;
    }

    /** 100, or the number inside "Harus JF Muda (100)". */
    private function target(mixed $v): ?float
    {
        if (is_string($v) && preg_match('/\((\d+(?:[.,]\d+)?)\)/', $v, $m)) {
            $v = $m[1];
        }

        return $this->angka($v) ?: null;
    }

    private function tanggal(mixed $v): ?Carbon
    {
        if (is_numeric($v)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $v))->startOfDay();
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $this->rapikan($v), $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return Carbon::create((int) $m[3], (int) $m[2], (int) $m[1])->startOfDay();
        }

        return null;
    }
}
