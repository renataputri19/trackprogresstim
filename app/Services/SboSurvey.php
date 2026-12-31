<?php

namespace App\Services;

use App\Models\SboParticipant;
use App\Models\SboResponse;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Survei Budaya Organisasi: who takes part, storing an anonymous answer sheet,
 * and the statistics for the dashboard.
 */
class SboSurvey
{
    public function __construct(private OmegaRoster $omega)
    {
    }

    public function edition(): string
    {
        return (string) config('sbo.edition');
    }

    /** @return array<string, array{title: string, hint: string, items: array<string, string>}> */
    public function blocks(): array
    {
        return config('sbo.blocks', []);
    }

    /** @return array<int, string> every question code, e.g. "2.1" */
    public function codes(): array
    {
        $codes = [];
        foreach ($this->blocks() as $block) {
            foreach (array_keys($block['items']) as $code) {
                $codes[] = (string) $code;
            }
        }

        return $codes;
    }

    public function isClosed(): bool
    {
        $closesAt = config('sbo.closes_at');

        return $closesAt && Carbon::now()->gt(Carbon::parse($closesAt)->endOfDay());
    }

    /* ---- Participants ---------------------------------------------------- */

    /** @return array<int, string> everyone expected to fill in the survey, sorted by name */
    public function roster(): array
    {
        $names = array_unique(array_merge(
            array_keys($this->omega->editableMembers()),
            $this->omega->leaderNames(),
            config('sbo.additional', []),
        ));
        $names = array_diff($names, config('sbo.excluded', []));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /** The employee this account belongs to, or null when it is not on the roster. */
    public function employeeFor(User $user): ?string
    {
        $target = $this->omega->normalize((string) $user->name);
        $matches = array_values(array_filter(
            $this->roster(),
            fn ($name) => $target !== '' && $this->omega->normalize($name) === $target,
        ));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** @return array<int, string> the employee's teams, for Blok I */
    public function teamsFor(string $name): array
    {
        // Leaders "belong" to every team in OMEGA only so they can vote there.
        return $this->omega->isLeader($name) ? [] : $this->omega->teamsFor($name);
    }

    public function hasFilled(string $name): bool
    {
        return SboParticipant::where('edition', $this->edition())->where('name', $name)->exists();
    }

    /** @return array<int, string> employees who have not filled in the survey yet */
    public function pending(): array
    {
        $done = SboParticipant::where('edition', $this->edition())->pluck('name')->all();

        return array_values(array_diff($this->roster(), $done));
    }

    /* ---- Submitting ------------------------------------------------------ */

    /**
     * Store one answer sheet. Throws a QueryException (unique index) when this
     * employee has already submitted; nothing is stored in that case.
     *
     * @param  array<string, int>  $answers  code => score
     */
    public function submit(string $name, User $user, array $answers): void
    {
        DB::transaction(function () use ($name, $user, $answers) {
            SboParticipant::create([
                'edition' => $this->edition(),
                'name' => $name,
                'user_id' => $user->id,
            ]);
            SboResponse::create([
                'edition' => $this->edition(),
                'answers' => $answers,
                'released' => false,
            ]);
            $this->releaseBatch();
        });
    }

    /**
     * Let the dashboard count the waiting sheets, but only a whole batch at a
     * time. When fewer than a batch of employees remain, wait for them too so
     * the last group is not a small one.
     */
    private function releaseBatch(): void
    {
        $min = (int) config('sbo.min_batch', 5);
        $waiting = SboResponse::where('edition', $this->edition())->where('released', false);
        $left = count($this->pending());

        if ($left === 0 || ($left >= $min && (clone $waiting)->count() >= $min)) {
            $waiting->update(['released' => true]);
        }
    }

    /* ---- Dashboard ------------------------------------------------------- */

    /** @return Collection<int, SboResponse> the sheets the dashboard may count now */
    private function countedResponses(): Collection
    {
        $responses = SboResponse::where('edition', $this->edition())
            ->when(! $this->isClosed(), fn ($q) => $q->where('released', true))
            ->get();

        // A closed survey with only a few sheets still shows nothing.
        return $responses->count() >= (int) config('sbo.min_batch', 5) ? $responses : collect();
    }

    /**
     * @return array{responses: int, waiting: int, overall: array, blocks: array<string, array>, items: array<int, array>}
     */
    public function statistics(): array
    {
        $sheets = $this->countedResponses()->pluck('answers');
        $items = [];
        $blocks = [];
        $all = $this->emptyCounts();

        foreach ($this->blocks() as $key => $block) {
            $blockCounts = $this->emptyCounts();
            foreach ($block['items'] as $code => $text) {
                $counts = $this->emptyCounts();
                foreach ($sheets as $answers) {
                    if (isset($answers[$code])) {
                        $counts[(int) $answers[$code]]++;
                    }
                }
                foreach ($counts as $score => $n) {
                    $blockCounts[$score] += $n;
                    $all[$score] += $n;
                }
                $items[] = ['code' => (string) $code, 'block' => $key, 'text' => $text] + $this->summarise($counts);
            }
            $blocks[$key] = ['title' => $block['title'], 'items' => count($block['items'])] + $this->summarise($blockCounts);
        }

        return [
            'responses' => $sheets->count(),
            'waiting' => SboResponse::where('edition', $this->edition())->count() - $sheets->count(),
            'overall' => $this->summarise($all),
            'blocks' => $blocks,
            'items' => $items,
        ];
    }

    /** @return array<int, int> */
    private function emptyCounts(): array
    {
        return array_fill_keys(array_keys(config('sbo.scale')), 0);
    }

    /**
     * @param  array<int, int>  $counts  score => number of answers
     * @return array{counts: array<int, int>, n: int, mean: float, spread: float, positive: float, percent: array<int, float>}
     */
    private function summarise(array $counts): array
    {
        $n = array_sum($counts);
        $mean = 0.0;
        $variance = 0.0;
        if ($n > 0) {
            foreach ($counts as $score => $count) {
                $mean += $score * $count / $n;
            }
            foreach ($counts as $score => $count) {
                $variance += $count * ($score - $mean) ** 2 / $n;
            }
        }

        return [
            'counts' => $counts,
            'n' => $n,
            'mean' => $mean,
            'spread' => sqrt($variance),
            // "Setuju" + "Sangat Setuju"
            'positive' => $n ? ($counts[5] + $counts[6]) / $n * 100 : 0.0,
            'percent' => array_map(fn ($count) => $n ? $count / $n * 100 : 0.0, $counts),
        ];
    }
}
