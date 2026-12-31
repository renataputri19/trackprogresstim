<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SboSurvey;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/** Survei Budaya Organisasi BPS 2026 (SBO). */
class SboController extends Controller
{
    public function __construct(private SboSurvey $survey)
    {
    }

    /** Like OMEGA, access follows a list of emails, not the admin flag. */
    private function canViewResults(User $user): bool
    {
        $allowed = array_map('strtolower', (array) config('sbo.results_access', []));

        return in_array(strtolower((string) $user->email), $allowed, true);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $employee = $this->survey->employeeFor($user);

        return view('sbo.index', [
            'employee' => $employee,
            'teams' => $employee ? $this->survey->teamsFor($employee) : [],
            'hasFilled' => $employee && $this->survey->hasFilled($employee),
            'isClosed' => $this->survey->isClosed(),
            // Unsent answers are kept in the browser under this key, never on the server.
            'draftKey' => 'sbo-draft-' . $this->survey->edition() . '-' . $user->id,
            'blocks' => $this->survey->blocks(),
            'totalQuestions' => count($this->survey->codes()),
            'canViewResults' => $this->canViewResults($user),
        ]);
    }

    public function submit(Request $request)
    {
        $user = $request->user();
        $employee = $this->survey->employeeFor($user);

        // The page itself explains both situations.
        if (! $employee || $this->survey->isClosed()) {
            return redirect()->route('sbo.index');
        }

        $submitted = (array) $request->input('answers', []);
        $answers = [];
        $missing = [];
        foreach ($this->survey->codes() as $code) {
            $score = $submitted[$code] ?? null;
            if (is_scalar($score) && preg_match('/^[1-6]$/D', (string) $score)) {
                $answers[$code] = (int) $score;
            } else {
                $missing[] = $code;
            }
        }

        if ($missing) {
            return back()
                ->withErrors(['answers' => count($missing) . ' pernyataan belum dijawab: ' . implode(', ', $missing) . '.'])
                ->withInput();
        }

        try {
            $this->survey->submit($employee, $user, $answers);
        } catch (QueryException $e) {
            // Unique index hit (double submit): the first submission stands.
            if (! $this->survey->hasFilled($employee)) {
                throw $e;
            }
        }

        return redirect()->route('sbo.index');
    }

    /** Dashboard: who has not filled it in, and the anonymous results. */
    public function results(Request $request)
    {
        abort_unless($this->canViewResults($request->user()), 403);

        $roster = $this->survey->roster();
        $pending = $this->survey->pending();
        $stats = $this->survey->statistics();
        $items = collect($stats['items']);

        return view('sbo.results', [
            'total' => count($roster),
            'filled' => count($roster) - count($pending),
            'pending' => $pending,
            'isClosed' => $this->survey->isClosed(),
            'minBatch' => (int) config('sbo.min_batch', 5),
            'scale' => config('sbo.scale'),
            'stats' => $stats,
            'highest' => $items->sortByDesc('mean')->take(5)->values(),
            'lowest' => $items->sortBy('mean')->take(5)->values(),
            'mostVaried' => $items->sortByDesc('spread')->take(5)->values(),
            // Every distribution bar shares one centre line: room on the left
            // for the largest "tidak setuju" share, 100% on the right.
            'leftSpan' => max(8, ceil($items->max(fn ($i) => $i['percent'][1] + $i['percent'][2] + $i['percent'][3]))),
        ]);
    }
}
