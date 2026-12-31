<?php

namespace Tests\Feature;

use App\Models\SelarasPegawai;
use App\Services\Selaras\Capaian;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Progress rules, employee CRUD and the Excel import. */
class SelarasPegawaiTest extends SelarasTestCase
{
    public function test_progress_and_estimates(): void
    {
        $c = $this->pegawai()->capaian();
        $this->assertSame(Capaian::HAMPIR, $c->statusPangkat());       // 40.625 / 50 = 81%
        $this->assertSame('2027-09', $c->perkiraanPangkat()->format('Y-m'));
        $this->assertSame(Capaian::BERPROSES, $c->statusJenjang());
        $this->assertSame('2031-09', $c->perkiraanJenjang()->format('Y-m'));
        $this->assertSame(59.375, $c->kurangJenjang());
    }

    public function test_a_part_of_a_month_counts_as_a_month(): void
    {
        $this->assertSame(30, Capaian::bulanMenuju(100 - 69.379, 12.5));   // 29.4 months
        $this->assertSame(9, Capaian::bulanMenuju(9.375, 12.5));           // exactly 9
        // 27.083333 stored as 27.083 is still exactly 70 months, not 71.
        $this->assertSame(70, Capaian::bulanMenuju(100 - 27.083, 12.5));
        $this->assertSame(71, Capaian::bulanMenuju(100 - 26.042, 12.5));
    }

    public function test_last_golongan_of_a_jenjang_needs_the_jenjang_first(): void
    {
        $c = $this->pegawai(['golongan' => 'III/b', 'angka_kredit' => 107.592, 'target_pangkat' => 100])->capaian();
        $this->assertSame(Capaian::SIAP, $c->statusJenjang());
        $this->assertSame(Capaian::JENJANG_DULU, $c->statusPangkat());
        $this->assertTrue($c->siap());
    }

    public function test_pangkat_waits_for_two_years(): void
    {
        $isi = ['jabatan' => 'Statistisi', 'jenjang' => 'Terampil', 'golongan' => 'II/c', 'koefisien' => 5, 'angka_kredit' => 22.5, 'target_pangkat' => 20, 'target_jenjang' => 40];
        $baru = $this->pegawai($isi + ['tmt_golongan' => '2025-11-01'])->capaian();
        $this->assertSame(Capaian::MENUNGGU, $baru->statusPangkat());
        $this->assertSame('2027-11-01', $baru->perkiraanPangkat()->toDateString());
        $this->assertFalse($baru->siap());

        $lama = $this->pegawai($isi + ['tmt_golongan' => '2024-12-24'])->capaian();
        $this->assertSame(Capaian::SIAP, $lama->statusPangkat());
        $this->assertNull($lama->perkiraanPangkat());
    }

    public function test_top_of_the_ladder(): void
    {
        $c = $this->pegawai(['jenjang' => 'Penyelia', 'golongan' => 'III/d', 'koefisien' => 25, 'target_pangkat' => null, 'target_jenjang' => null])->capaian();
        $this->assertSame(Capaian::PUNCAK, $c->statusPangkat());
        $this->assertSame(Capaian::PUNCAK, $c->statusJenjang());
    }

    public function test_manager_creates_edits_and_deletes(): void
    {
        $isi = [
            'nama' => 'Budi Santoso, S.Tr.Stat.', 'nip' => '19950102 202001 1 001', 'user_id' => '', 'jabatan' => 'Statistisi',
            'jenjang' => 'Ahli Muda', 'golongan' => 'III/c', 'tmt_golongan' => '2024-02-01', 'tmt_jabatan' => '2023-10-09',
            'angka_kredit' => '81.25', 'ak_per' => '2026-12', 'koefisien' => '25', 'target_pangkat' => '100', 'target_jenjang' => '200',
        ];
        $this->actingAs($this->ema)->post(route('selaras.pegawai.store'), $isi)->assertSessionHasNoErrors();
        $p = SelarasPegawai::firstOrFail();
        $this->assertSame('199501022020011001', $p->nip);
        $this->assertSame($this->budi->id, $p->user_id, 'the account is found by name');
        $this->assertSame('1995-01-02', $p->tanggalLahir()->toDateString());
        $this->assertSame('Laki-laki', $p->jenisKelamin());

        $this->put(route('selaras.pegawai.update', $p), ['nama' => 'Budi S., SST', 'user_id' => ''] + $isi)->assertSessionHasNoErrors();
        $this->assertSame('Budi S., SST', $p->fresh()->nama);
        $this->assertNull($p->fresh()->user_id, 'the manager can unlink an account');

        $this->patch(route('selaras.pegawai.ak', $p), ['angka_kredit' => '83.333', 'ak_per' => '2027-01'])->assertSessionHasNoErrors();
        $this->assertSame(83.333, $p->fresh()->angka_kredit);
        $this->assertSame('2027-01-01', $p->fresh()->ak_per->toDateString());
        $this->assertSame($this->ema->id, $p->fresh()->updated_by);

        $this->post(route('selaras.pegawai.store'), $isi)->assertSessionHasErrors('nip');
        $this->post(route('selaras.pegawai.store'), ['nip' => '123'] + $isi)->assertSessionHasErrors('nip');

        $this->delete(route('selaras.pegawai.destroy', $p))->assertRedirect(route('selaras.pegawai'));
        $this->assertDatabaseCount('selaras_pegawai', 0);
    }

    public function test_import_reads_the_workbook(): void
    {
        $this->impor([
            ['340000001', '199501022020011001', 'Budi Santoso, S.Tr.Stat.', 'Pranata Komputer Ahli Pertama   ', '01-10-2024', 'III/a', '01-10-2023', 'Penata Muda', 'D-IV', 40.625, 12.5, 100, 50],
            ['340000002', '199001012014012002', 'Citra Lestari, SST', 'Statistisi Ahli Pertama ', '14-06-2021', 'III/b', '01-10-2023', 'Penata Muda Tingkat I', 'D-IV', '107,592', 12.5, 100, 'Harus JF Muda (100)'],
            ['340000003', '198001012006041003', 'Dodi', 'Statistisi Terampil', '01-11-2011', 'II/c ', '01-04-2014', 'Pengatur', 'SMA', 25.906, 5, 60, 20],
            ['340000004', '198001012005011001', 'Kepala Kantor, M.Si.', 'Kepala', '06-07-2026', 'IV/b', '01-04-2023', 'Pembina', 'S-2', null, null, null, null],
            ['340000005', '123', 'Salah Nip', 'Statistisi Ahli Muda', '01-01-2024', 'III/c', '01-01-2024', 'Penata', 'S-1', 10, 25, 200, 100],
        ])->assertSessionHasNoErrors()->assertRedirect(route('selaras.pegawai'));

        $h = session('selaras_impor');
        $this->assertCount(3, $h['baru']);
        $this->assertSame(1, $h['lain']);
        $this->assertCount(1, $h['gagal']);
        $this->assertStringContainsString('Baris 6', $h['gagal'][0]);
        $this->assertSame('Desember 2026', $h['ak_per']);
        $this->assertCount(2, $h['tanpa_akun']);
        // II/c with 20 does not fit a jenjang target of 60.
        $this->assertCount(1, $h['catatan']);
        $this->assertStringContainsString('Dodi', $h['catatan'][0]);

        $budi = SelarasPegawai::where('nip', '199501022020011001')->firstOrFail();
        $this->assertSame($this->budi->id, $budi->user_id);
        $this->assertSame('2024-10-01', $budi->tmt_jabatan->toDateString());
        $citra = SelarasPegawai::where('nip', '199001012014012002')->firstOrFail();
        $this->assertSame(107.592, $citra->angka_kredit);
        $this->assertSame(100.0, $citra->target_pangkat);
        $this->assertSame('Statistisi Ahli Pertama', $citra->namaJabatan());

        $this->get(route('selaras.pegawai'))->assertOk()->assertSee('Impor selesai')->assertSee('Perlu dicek');
    }

    public function test_importing_again_only_updates_what_changed(): void
    {
        $baris = ['340000001', '199501022020011001', 'Budi Santoso, S.Tr.Stat.', 'Pranata Komputer Ahli Pertama', '01-10-2024', 'III/a', '01-10-2023', 'Penata Muda', 'D-IV', 40.625, 12.5, 100, 50];
        $this->impor([$baris]);
        SelarasPegawai::first()->update(['karpeg' => 'P 123']);

        $this->impor([$baris]);
        $this->assertSame(1, session('selaras_impor')['sama']);

        $baris[9] = 46.875;
        $this->impor([$baris]);
        $this->assertSame(['Budi Santoso, S.Tr.Stat. (AK 40,625 → 46,875)'], session('selaras_impor')['berubah']);
        $this->assertSame('P 123', SelarasPegawai::first()->karpeg);

        // SELARAS already has a later month: an older file must not roll it back.
        SelarasPegawai::first()->update(['angka_kredit' => 50, 'ak_per' => '2027-03-01']);
        $this->impor([$baris]);
        $this->assertSame(50.0, SelarasPegawai::first()->angka_kredit);
        $this->assertStringContainsString('lebih baru dari Excel', session('selaras_impor')['catatan'][0]);
        $this->assertDatabaseCount('selaras_pegawai', 1);
    }

    public function test_import_refuses_other_files(): void
    {
        $this->impor([], ['Kolom A', 'Kolom B'])->assertSessionHasErrors('berkas');
        // A zip that only looks like Excel: the message names the cause.
        $rusak = tempnam(sys_get_temp_dir(), 'selaras');
        $zip = new \ZipArchive();
        $zip->open($rusak, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('xl/workbook.xml', '<rusak');
        $zip->close();
        try {
            app(\App\Services\Selaras\ImporPegawai::class)->jalankan($rusak, $this->ema);
            $this->fail('A damaged file was accepted.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Penyebab: ', $e->getMessage());
            $this->assertStringNotContainsString($rusak, $e->getMessage());
        } finally {
            @unlink($rusak);
        }
        $this->actingAs($this->ema)->post(route('selaras.pegawai.import'), ['berkas' => UploadedFile::fake()->create('data.pdf', 10, 'application/pdf')])->assertSessionHasErrors('berkas');
        $this->assertDatabaseCount('selaras_pegawai', 0);
    }

    private function impor(array $baris, ?array $judul = null)
    {
        $judul ??= ['NIP BPS', 'NIP', 'Nama', 'Jabatan', 'TMT Jabatan', 'Golongan', 'TMT Gol.', 'Pangkat', 'Pendidikan Terakhir', "Angka Kredit Kumulatif Saat Ini\n(Desember 2026 & SKP Baik) ", 'Koefisien Angka Kredit Tahunan (SKP Baik)', 'Target AK Kenaikan Jenjang', 'Target AK Kenaikan Pangkat'];
        $buku = new Spreadsheet();
        foreach ([$judul, ...$baris] as $r => $isi) {
            foreach ($isi as $k => $v) {
                $buku->getActiveSheet()->setCellValueExplicit([$k + 1, $r + 1], $v, is_string($v) ? DataType::TYPE_STRING : ($v === null ? DataType::TYPE_NULL : DataType::TYPE_NUMERIC));
            }
        }
        $berkas = tempnam(sys_get_temp_dir(), 'selaras').'.xlsx';
        (new Xlsx($buku))->save($berkas);

        try {
            return $this->actingAs($this->ema)->post(route('selaras.pegawai.import'), [
                'berkas' => new UploadedFile($berkas, 'PAK Pegawai.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ]);
        } finally {
            @unlink($berkas);
            @unlink(substr($berkas, 0, -5));
        }
    }
}
