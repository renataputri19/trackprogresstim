<?php

namespace Tests\Feature;

use App\Models\SboParticipant;
use App\Models\SboResponse;
use App\Models\User;
use App\Services\SboSurvey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Survei Budaya Organisasi, on its own in-memory SQLite database. */
class SboSurveyTest extends TestCase
{
    private const IVANA = 'Ivana Yoselin Purba Siboro, S.Tr.Stat.';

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
        (require database_path('migrations/2026_10_27_000001_create_omega_period_rosters_table.php'))->up();
        (require database_path('migrations/2026_12_31_000002_create_sbo_tables.php'))->up();
    }

    private function survey(): SboSurvey
    {
        return app(SboSurvey::class);
    }

    private function account(string $name, ?string $email = null): User
    {
        return User::where('name', $name)->first() ?? User::forceCreate([
            'name' => $name,
            'email' => $email ?? md5($name) . '@example.test',
            'password' => 'x',
        ]);
    }

    private function ivana(): User
    {
        return $this->account(self::IVANA, 'yoselin.purba@bps.go.id');
    }

    /** @return array<string, int> */
    private function answers(int $score): array
    {
        return array_fill_keys($this->survey()->codes(), $score);
    }

    private function fill(string $name, int $score = 5)
    {
        return $this->actingAs($this->account($name))->post(route('sbo.submit'), ['answers' => $this->answers($score)]);
    }

    public function test_questionnaire_and_roster_are_complete(): void
    {
        $this->assertSame([25, 12, 13], array_map(fn ($b) => count($b['items']), array_values($this->survey()->blocks())));

        $roster = $this->survey()->roster();
        $this->assertContains('Devi Indriastuti, SST, M.Si.', $roster);
        $this->assertContains('Nurmawiya, S.Tr.Stat.', $roster, 'staff without a team take part too');
        $this->assertNotContains('Eko Aprianto, SST, M.T.I.', $roster);
        $this->assertContains('Abdul Fatah', $roster, 'not in OMEGA, added in config');
        $this->assertCount(42, $roster);
    }

    public function test_identity_comes_from_the_account_and_results_are_not_shown_after_submitting(): void
    {
        $user = $this->account('Hardoni');
        $this->actingAs($user)->get(route('sbo.index'))->assertOk()->assertSee('Hardoni')->assertSee('sbo-form', false);

        // A forged name is ignored.
        $this->post(route('sbo.submit'), ['name' => 'Moch Yailani', 'answers' => $this->answers(4)])->assertRedirect(route('sbo.index'));
        $this->assertSame(['Hardoni'], SboParticipant::pluck('name')->all());

        $this->get(route('sbo.index'))->assertOk()->assertSee('sudah terkirim')
            ->assertDontSee('sbo-form', false)->assertDontSee('Rata-rata')->assertDontSee(route('sbo.results'));
    }

    public function test_unsent_answers_are_kept_per_account_in_the_browser_only(): void
    {
        $user = $this->account('Hardoni');
        $key = 'sbo-draft-2026-' . $user->id;
        $this->actingAs($user)->get(route('sbo.index'))->assertSee($key)->assertSee('localStorage.setItem(DRAFT', false);

        // Once sent, the copy in the browser is removed.
        $this->fill('Hardoni');
        $this->get(route('sbo.index'))->assertSee("localStorage.removeItem(\"$key\")", false)->assertDontSee('localStorage.setItem(DRAFT', false);
    }

    public function test_blocks_open_freely_and_sending_waits_for_every_answer(): void
    {
        $page = $this->actingAs($this->account('Hardoni'))->get(route('sbo.index'))->assertDontSee('Kosongkan isian');
        foreach (range(0, 3) as $i) {
            $page->assertSee('<button type="button" data-step-label="' . $i . '">', false);
        }
        $this->assertMatchesRegularExpression('/<button type="submit"[^>]*id="sbo-submit"[^>]* disabled>/', $page->getContent());
    }

    public function test_answers_cannot_be_linked_to_a_person(): void
    {
        $this->fill('Hardoni');

        $this->assertEqualsCanonicalizing(['id', 'edition', 'answers', 'released'], Schema::getColumnListing('sbo_responses'));
        $this->assertEqualsCanonicalizing(['id', 'edition', 'name', 'user_id'], Schema::getColumnListing('sbo_participants'));
        // Version 4 = random; version 7 / ordered ids would reveal the order.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4/', SboResponse::first()->id);
    }

    public function test_incomplete_or_invalid_answers_store_nothing(): void
    {
        $user = $this->account('Hardoni');
        foreach (['', '0', '7', '5.5', '5x', ['5']] as $bad) {
            $this->actingAs($user)->from(route('sbo.index'))
                ->post(route('sbo.submit'), ['answers' => ['3.12' => $bad] + $this->answers(5)])
                ->assertRedirect(route('sbo.index'))->assertSessionHasErrors('answers');
        }
        $this->assertSame(0, SboParticipant::count() + SboResponse::count());
    }

    public function test_participant_outside_the_omega_roster_can_submit(): void
    {
        $this->actingAs($this->account('Abdul Fatah'))->get(route('sbo.index'))->assertOk()->assertSee('sbo-form', false);
        $this->fill('Abdul Fatah');
        $this->assertSame(['Abdul Fatah'], SboParticipant::pluck('name')->all());
    }

    public function test_only_one_submission_per_employee(): void
    {
        $this->fill('Hardoni', 5);
        $this->fill('Hardoni', 1)->assertRedirect(route('sbo.index'));

        $this->assertSame(1, SboParticipant::count());
        $this->assertSame(1, SboResponse::count());
        $this->assertSame(5, SboResponse::first()->answers['2.10']);
    }

    public function test_unknown_accounts_and_closed_surveys_cannot_submit(): void
    {
        $this->fill('Bukan Pegawai');
        $this->get(route('sbo.index'))->assertOk()->assertSee('belum terdaftar');

        config(['sbo.closes_at' => '2027-01-31']);
        Carbon::setTestNow('2027-02-01 00:00:01');
        $this->fill('Hardoni');
        $this->get(route('sbo.index'))->assertOk()->assertSee('sudah ditutup');
        $this->assertSame(0, SboParticipant::count());

        Carbon::setTestNow('2027-01-31 23:00:00');
        $this->fill('Hardoni');
        $this->assertSame(1, SboParticipant::count());
    }

    public function test_dashboard_is_only_for_the_configured_accounts(): void
    {
        $this->get(route('sbo.results'))->assertRedirect();

        $admin = $this->account('Hardoni');
        $admin->forceFill(['is_admin' => true, 'is_it_staff' => true])->save();
        $this->actingAs($admin)->get(route('sbo.results'))->assertForbidden();
        $this->actingAs($this->ivana())->get(route('sbo.index'))->assertSee(route('sbo.results'));
        $this->actingAs($this->ivana())->get(route('sbo.results'))->assertOk();
    }

    public function test_dashboard_lists_who_is_pending_and_grows_only_in_batches(): void
    {
        $names = $this->survey()->roster();
        foreach (array_slice($names, 0, 4) as $name) {
            $this->fill($name, 6);
        }
        $page = $this->actingAs($this->ivana())->get(route('sbo.results'))->assertOk()->assertSee('Hasil belum ditampilkan');
        $this->assertSame(array_slice($names, 4), $page->viewData('pending'));
        $this->assertSame(0, $page->viewData('stats')['responses']);

        $this->fill($names[4], 1);
        $stats = $this->survey()->statistics();
        $this->assertSame(5, $stats['responses']);
        $this->assertEqualsWithDelta(5.0, $stats['overall']['mean'], 0.0001);
        $this->assertEqualsWithDelta(80, $stats['blocks']['III']['positive'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $stats['items'][0]['spread'], 0.0001);
        $this->actingAs($this->ivana())->get(route('sbo.results'))->assertOk()->assertSee('5,00');

        // One more answer must not change any number on the dashboard.
        $this->fill($names[5], 1);
        $after = $this->survey()->statistics();
        $this->assertSame(1, $after['waiting']);
        $this->assertSame($stats['items'], $after['items']);
    }

    public function test_last_group_is_never_small_and_everything_counts_in_the_end(): void
    {
        $this->ivana();
        $names = $this->survey()->roster();
        $previous = 0;
        foreach ($names as $name) {
            $this->fill($name);
            $now = $this->survey()->statistics()['responses'];
            $this->assertTrue($now === $previous || $now - $previous >= 5, "grew by " . ($now - $previous));
            $previous = $now;
        }
        $this->assertSame(count($names), $previous);
        $this->actingAs($this->ivana())->get(route('sbo.results'))->assertOk()->assertSee('Semua pegawai sudah mengisi');
    }

    public function test_closing_counts_the_waiting_answers(): void
    {
        foreach (array_slice($this->survey()->roster(), 0, 7) as $name) {
            $this->fill($name);
        }
        $this->assertSame(5, $this->survey()->statistics()['responses']);

        config(['sbo.closes_at' => '2020-01-01']);
        $this->assertSame(7, $this->survey()->statistics()['responses']);
    }
}
