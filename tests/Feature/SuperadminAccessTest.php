<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Selaras\Akses;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The RENTAK superadmin (Renata) has the access of Ema in SELARAS and of Ivana
 * in OMEGA and SBO. Uses the real access lists in config/, on in-memory SQLite.
 */
class SuperadminAccessTest extends \Tests\TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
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
        foreach (['2026_07_20_000001_create_omega_votes_table', '2026_10_27_000001_create_omega_period_rosters_table', '2026_12_24_000001_create_selaras_tables', '2026_12_31_000002_create_sbo_tables'] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
    }

    private function account(string $email): User
    {
        return User::forceCreate(['name' => $email, 'email' => $email, 'password' => 'x', 'is_admin' => true, 'is_it_staff' => true]);
    }

    public function test_renata_can_open_everything_ema_and_ivana_can(): void
    {
        $renata = $this->account('putri.henessa@bps.go.id');

        foreach (['omega.results', 'omega.results.detail', 'omega.teams', 'sbo.results', 'selaras.monitoring', 'selaras.pegawai', 'selaras.pegawai.create', 'selaras.pak'] as $route) {
            $this->actingAs($renata)->get(route($route))->assertOk();
        }
        $this->assertTrue(Akses::kelola($renata));
    }

    public function test_other_admins_still_cannot(): void
    {
        $admin = $this->account('admin@example.test');

        foreach (['omega.results', 'omega.results.detail', 'omega.teams', 'sbo.results', 'selaras.pegawai.create'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertForbidden();
        }
        $this->assertFalse(Akses::kelola($admin));
    }
}
