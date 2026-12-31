<?php

namespace Tests\Feature;

use App\Models\SelarasPak;
use App\Models\SelarasPegawai;

/** Who may see and change what in SELARAS. */
class SelarasAksesTest extends SelarasTestCase
{
    public function test_guests_must_log_in(): void
    {
        $this->get('/selaras')->assertRedirect(route('login'));
    }

    public function test_manager_opens_every_page(): void
    {
        $p = $this->pegawai();
        foreach ([route('selaras.index'), route('selaras.pegawai'), route('selaras.pegawai.create'), route('selaras.pegawai.show', $p), route('selaras.pegawai.edit', $p), route('selaras.monitoring'), route('selaras.pak'), route('selaras.pak', ['pegawai' => $p->id]), route('selaras.panduan')] as $url) {
            $this->actingAs($this->ema)->get($url)->assertOk();
        }
        $this->actingAs($this->ema)->get(route('selaras.pegawai'))->assertSee('Impor dari Excel')->assertSee('Ubah AK');
    }

    public function test_pages_work_without_any_data(): void
    {
        foreach (['selaras.index', 'selaras.pegawai', 'selaras.monitoring', 'selaras.pak'] as $nama) {
            $this->actingAs($this->ema)->get(route($nama))->assertOk();
            $this->actingAs($this->kepala)->get(route($nama))->assertOk();
        }
    }

    public function test_kepala_sees_everything_but_changes_nothing(): void
    {
        $p = $this->pegawai();
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($p))->assertSessionHasNoErrors();
        $pak = SelarasPak::firstOrFail();

        $this->actingAs($this->kepala);
        $this->get(route('selaras.index'))->assertOk()->assertSee('Pegawai per jenjang')->assertDontSee('Buat PAK');
        $this->get(route('selaras.pegawai'))->assertOk()->assertSee($p->nama)->assertDontSee('Impor dari Excel')->assertDontSee('Ubah AK')->assertDontSee('Tambah pegawai');
        $this->get(route('selaras.pegawai.show', $p))->assertOk()->assertDontSee('Ubah data');
        $this->get(route('selaras.monitoring'))->assertOk();
        $this->get(route('selaras.pak'))->assertOk()->assertSee('Cetak')->assertDontSee('Simpan PAK')->assertDontSee('Hapus');
        $this->get(route('selaras.pak.cetak', $pak))->assertOk();

        $this->tidakBolehMengubah($p, $pak);
    }

    public function test_employee_sees_only_their_own_page(): void
    {
        $saya = $this->pegawai(['user_id' => $this->budi->id]);
        $lain = $this->pegawai(['nama' => 'Orang Lain, SST']);
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($saya));
        $pak = SelarasPak::firstOrFail();

        $this->actingAs($this->budi);
        $this->get(route('selaras.index'))->assertOk()->assertSee('40,625')->assertSee('Simulasi mandiri')->assertDontSee('Monitoring kenaikan')->assertDontSee('PAK yang dibuat');
        $this->get(route('selaras.pegawai.show', $saya))->assertOk();
        $this->get(route('selaras.pegawai.show', $lain))->assertForbidden();
        $this->get(route('selaras.pegawai'))->assertForbidden();
        $this->get(route('selaras.monitoring'))->assertForbidden();
        $this->get(route('selaras.pak'))->assertForbidden();
        $this->get(route('selaras.pak.cetak', $pak))->assertForbidden();
        $this->tidakBolehMengubah($saya, $pak);
    }

    public function test_manager_and_kepala_switch_between_their_own_page_and_everyone(): void
    {
        $this->pegawai(['nama' => 'Orang Lain, SST', 'angka_kredit' => 77.777]);
        foreach ([[$this->ema, 'Kelola semua pegawai'], [$this->kepala, 'Lihat semua pegawai']] as [$akun, $semua]) {
            // Without angka kredit of their own the personal side explains why it is empty.
            $this->actingAs($akun)->get(route('selaras.saya'))->assertOk()->assertSee('Anda tidak memiliki data angka kredit')->assertSee($semua);

            $p = $this->pegawai(['nama' => $akun->name, 'user_id' => $akun->id]);
            $this->get(route('selaras.saya'))->assertOk()
                ->assertSee('Tampilan pribadi')->assertSee('40,625')->assertSee($semua)
                ->assertDontSee('77,777')->assertDontSee('Ubah AK')->assertDontSee('Ubah data')->assertDontSee('Buat PAK')->assertDontSee('Monitoring kenaikan');
            $this->get(route('selaras.panduan', ['dari' => 'saya']))->assertOk()->assertSee('Tampilan pribadi');

            $this->get(route('selaras.index'))->assertOk()->assertDontSee('Tampilan pribadi')->assertSee('Monitoring kenaikan')->assertSee(route('selaras.saya'));
            $this->get(route('selaras.pegawai.show', $p))->assertOk()->assertSee('Ini data Anda sendiri');
        }
    }

    public function test_employees_have_no_switch(): void
    {
        $this->pegawai(['user_id' => $this->budi->id]);
        foreach (['selaras.index', 'selaras.saya', 'selaras.panduan'] as $nama) {
            $this->actingAs($this->budi)->get(route($nama))->assertOk()
                ->assertDontSee('semua pegawai')->assertDontSee('Tampilan pribadi')->assertDontSee('Monitoring kenaikan');
        }
    }

    public function test_renaming_an_account_does_not_open_someone_elses_data(): void
    {
        $this->pegawai(['nama' => 'Orang Lain, SST', 'angka_kredit' => 77.777]);
        $this->budi->forceFill(['name' => 'Orang Lain, SST'])->save();

        $this->actingAs($this->budi)->get(route('selaras.index'))->assertOk()
            ->assertSee('belum terhubung')->assertDontSee('77,777');
    }

    public function test_admin_and_it_staff_get_no_special_access(): void
    {
        $p = $this->pegawai();
        $this->actingAs($this->it)->get(route('selaras.index'))->assertOk()->assertSee('belum terhubung');
        $this->actingAs($this->it)->get(route('selaras.pegawai.show', $p))->assertForbidden();
        $this->actingAs($this->it)->get(route('selaras.pegawai'))->assertForbidden();
    }

    private function tidakBolehMengubah(SelarasPegawai $p, SelarasPak $pak): void
    {
        $this->get(route('selaras.pegawai.create'))->assertForbidden();
        $this->get(route('selaras.pegawai.edit', $p))->assertForbidden();
        $this->post(route('selaras.pegawai.store'), [])->assertForbidden();
        $this->post(route('selaras.pegawai.import'), [])->assertForbidden();
        $this->put(route('selaras.pegawai.update', $p), [])->assertForbidden();
        $this->patch(route('selaras.pegawai.ak', $p), ['angka_kredit' => 999, 'ak_per' => '2026-12'])->assertForbidden();
        $this->delete(route('selaras.pegawai.destroy', $p))->assertForbidden();
        $this->post(route('selaras.pak.store'), $this->isianPak($p))->assertForbidden();
        $this->get(route('selaras.pak.ak-lama', [$p, 'tahun' => 2026, 'bulan_awal' => 1]))->assertForbidden();
        $this->delete(route('selaras.pak.destroy', $pak))->assertForbidden();

        $this->assertSame(40.625, $p->fresh()->angka_kredit);
        $this->assertModelExists($pak);
    }
}
