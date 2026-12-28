<?php

namespace Tests\Feature;

use App\Models\SelarasPegawai;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** In-memory SQLite with only the tables SELARAS needs, and invented people. */
abstract class SelarasTestCase extends TestCase
{
    protected User $ema;

    protected User $kepala;

    protected User $budi;

    protected User $it;

    protected function setUp(): void
    {
        parent::setUp();

        // SELARAS is on hold: its routes, dashboard tile and help entries are commented out
        // (see routes/web.php). Delete this line when it opens again.
        $this->markTestSkipped('SELARAS ditahan: rutenya dikomentari di routes/web.php.');

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
            'selaras.managers' => ['pengelola@example.test'],
            'selaras.viewers' => ['kepala@example.test'],
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_it_staff')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_24_000001_create_selaras_tables.php'))->up();

        Carbon::setTestNow('2026-12-24 09:00:00');

        $this->ema = $this->akun('Pengelola Umum, SST', 'pengelola@example.test');
        $this->kepala = $this->akun('Kepala Kantor, M.Si.', 'kepala@example.test');
        $this->budi = $this->akun('Budi Santoso', 'budi@example.test');
        $this->it = $this->akun('Admin IT', 'it@example.test', ['is_admin' => true, 'is_it_staff' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function akun(string $nama, string $email, array $lain = []): User
    {
        return User::forceCreate(['name' => $nama, 'email' => $email, 'password' => 'x'] + $lain);
    }

    protected function pegawai(array $ganti = []): SelarasPegawai
    {
        static $n = 0;

        return SelarasPegawai::create($ganti + [
            'nama' => 'Budi Santoso, S.Tr.Stat.',
            'nip' => '19950102202001'.'1'.str_pad((string) (++$n % 1000), 3, '0', STR_PAD_LEFT),
            'jabatan' => 'Pranata Komputer',
            'jenjang' => 'Ahli Pertama',
            'tmt_jabatan' => '2024-10-01',
            'golongan' => 'III/a',
            'tmt_golongan' => '2023-10-01',
            'angka_kredit' => 40.625,
            'ak_per' => '2026-12-01',
            'koefisien' => 12.5,
            'target_pangkat' => 50,
            'target_jenjang' => 100,
        ]);
    }

    /** Form input for a PAK; override what the test is about. */
    protected function isianPak(SelarasPegawai $p, array $ganti = []): array
    {
        return $ganti + [
            'selaras_pegawai_id' => $p->id,
            'tahun' => 2026,
            'bulan_awal' => 1,
            'bulan_akhir' => 12,
            'predikat' => 'Baik',
            'ak_lama' => 28.125,
            'tanggal' => '2026-12-31',
            'pejabat_nama' => 'Kepala Kantor, M.Si.',
            'pejabat_nip' => '198001012005011001',
            'pejabat_jabatan' => 'Kepala BPS Kota Batam',
        ];
    }
}
