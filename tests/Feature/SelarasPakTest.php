<?php

namespace Tests\Feature;

use App\Models\SelarasPak;
use App\Services\Selaras\HitungPak;

/** Calculating, saving, printing and deleting PAK. */
class SelarasPakTest extends SelarasTestCase
{
    public function test_conversion_follows_the_regulation(): void
    {
        $this->assertSame(12.5, HitungPak::konversi(12.5, 100, 12));
        $this->assertSame(10.417, HitungPak::konversi(12.5, 100, 10));
        $this->assertSame(2.344, HitungPak::konversi(12.5, 75, 3));
        $this->assertSame(56.25, HitungPak::konversi(37.5, 150, 12));
    }

    public function test_the_assessed_year_is_not_counted_twice(): void
    {
        $p = $this->pegawai();
        $this->actingAs($this->ema)->getJson(route('selaras.pak.ak-lama', [$p, 'tahun' => 2026, 'bulan_awal' => 1]))
            ->assertOk()->assertJson(['ak_lama' => 28.125, 'ak' => 40.625]);

        $this->post(route('selaras.pak.store'), $this->isianPak($p))->assertSessionHasNoErrors();
        $pak = SelarasPak::firstOrFail();
        $this->assertSame(12.5, $pak->ak_konversi);
        $this->assertSame(40.625, $pak->ak_total);
        $this->assertSame(40.625, $p->fresh()->angka_kredit);

        // The next year simply continues from there.
        $this->getJson(route('selaras.pak.ak-lama', [$p, 'tahun' => 2027, 'bulan_awal' => 1]))->assertJson(['ak_lama' => 40.625]);
    }

    public function test_only_months_in_the_current_jabatan_come_off(): void
    {
        $p = $this->pegawai(['tmt_jabatan' => '2026-07-01', 'angka_kredit' => 6.25]);
        $this->assertSame(0.0, (new HitungPak())->akLama($p, 2026, 1));
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($p, ['ak_lama' => 0]))->assertSessionHasErrors('bulan_awal');
        $this->post(route('selaras.pak.store'), $this->isianPak($p, ['ak_lama' => 0, 'bulan_awal' => 7]))->assertSessionHasNoErrors();
        $this->assertSame(6.25, $p->fresh()->angka_kredit);
    }

    public function test_a_better_rating_updates_the_employee_and_replacing_or_deleting_undoes_it(): void
    {
        $p = $this->pegawai();
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($p, ['predikat' => 'Sangat Baik']));
        $this->assertSame(46.875, $p->fresh()->angka_kredit);

        // Same period again: replaced, and the old AK is still found correctly.
        $this->assertSame(28.125, (new HitungPak())->akLama($p->fresh(), 2026, 1));
        $this->post(route('selaras.pak.store'), $this->isianPak($p, ['predikat' => 'Butuh Perbaikan']))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('selaras_pak', 1);
        $this->assertSame(37.5, $p->fresh()->angka_kredit);

        $this->delete(route('selaras.pak.destroy', SelarasPak::first()));
        $this->assertSame(40.625, $p->fresh()->angka_kredit);
        $this->assertDatabaseCount('selaras_pak', 0);
    }

    public function test_deleting_keeps_an_ak_that_was_edited_afterwards(): void
    {
        $p = $this->pegawai();
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($p, ['predikat' => 'Sangat Baik']));
        $p->fresh()->update(['angka_kredit' => 60]);
        $this->delete(route('selaras.pak.destroy', SelarasPak::first()));
        $this->assertSame(60.0, $p->fresh()->angka_kredit);
    }

    public function test_periods_may_not_overlap_or_leave_a_gap(): void
    {
        $p = $this->pegawai();
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($p, ['bulan_akhir' => 6]))->assertSessionHasNoErrors();
        $this->assertSame(40.625, $p->fresh()->angka_kredit, 'a period before ak_per leaves the AK alone');
        $this->post(route('selaras.pak.store'), $this->isianPak($p))->assertSessionHasErrors('bulan_awal');
        $this->post(route('selaras.pak.store'), $this->isianPak($p, ['bulan_awal' => 8, 'bulan_akhir' => 7]))->assertSessionHasErrors('bulan_akhir');

        $this->assertSame(34.375, (new HitungPak())->akLama($p->fresh(), 2026, 7));
        $this->post(route('selaras.pak.store'), $this->isianPak($p, ['tahun' => 2027, 'bulan_awal' => 3, 'ak_lama' => 40.625]))->assertSessionHasErrors('bulan_awal');
    }

    public function test_printed_pak_uses_the_official_form_and_keeps_its_own_data(): void
    {
        $p = $this->pegawai(['tempat_lahir' => 'Batam']);
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($p, ['nomor' => 'B-001/TES/2026']));
        $p->fresh()->update(['jenjang' => 'Ahli Muda', 'golongan' => 'III/c']);

        $this->get(route('selaras.pak.cetak', SelarasPak::first()))->assertOk()
            ->assertSee('B-001/TES/2026')
            ->assertSee('AK Penyesuaian/Penyetaraan')
            ->assertSee('Batam, 2 Januari 1995')
            ->assertSee('Pranata Komputer Ahli Pertama')
            ->assertSee('28,125')->assertSee('40,625')
            ->assertSee('TIDAK DAPAT DIPERTIMBANGKAN UNTUK KENAIKAN PANGKAT')
            ->assertSee('PENATA MUDA TINGKAT I, III/b')
            ->assertSee('NIP. 198001012005011001')
            ->assertDontSee('Secara Elektronik');
    }

    public function test_printed_conclusion_when_the_jenjang_target_is_reached(): void
    {
        $p = $this->pegawai(['golongan' => 'III/b', 'angka_kredit' => 111.71, 'target_pangkat' => 100, 'tmt_jabatan' => '2021-06-30']);
        $this->actingAs($this->ema)->post(route('selaras.pak.store'), $this->isianPak($p, ['ak_lama' => 99.21]));

        $html = preg_replace('/\s+/', ' ', $this->get(route('selaras.pak.cetak', SelarasPak::first()))->assertOk()->getContent());
        $this->assertStringContainsString('>DAPAT DIPERTIMBANGKAN UNTUK KENAIKAN JENJANG JABATAN SETINGKAT LEBIH TINGGI MENJADI PRANATA KOMPUTER JENJANG AHLI MUDA PANGKAT/GOLONGAN RUANG PENATA, III/c<', $html);
    }
}
