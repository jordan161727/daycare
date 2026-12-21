<?php

namespace App\Http\Controllers;

use App\Models\Chore;
use App\Models\ChoreCheck;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * The Chores page (Jordan, 11 Dec 2026): the day's jobs, ticked off.
 *
 * The director writes the list (add, take off). Anyone on a Chores login —
 * and any teacher or admin who opens the page — ticks a job done for today,
 * and the tick keeps who and when. Ticks are for today only; the director
 * can look back at an earlier day, read-only.
 */
class ChoreController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $day = today();

        // Looking back is the director's: a Chores login works today.
        if ($user->isAdmin() && $request->filled('date')) {
            $day = rescue(fn () => Carbon::parse($request->query('date'))->startOfDay(), today(), false);
        }

        $chores = Chore::where('active', true)->orderBy('position')->orderBy('name')->get();
        $checks = ChoreCheck::with('user')
            ->whereDate('done_on', $day->toDateString())
            ->get()
            ->keyBy('chore_id');

        // Done and total per area, for the "By area" card (redesign, 17 Dec 2026).
        $byArea = $chores->groupBy(fn (Chore $c) => filled($c->area) ? $c->area : 'Other')
            ->map(fn ($group) => ['done' => $group->filter(fn (Chore $c) => $checks->has($c->id))->count(), 'total' => $group->count()]);

        return view('chores.index', [
            'chores' => $chores,
            'checks' => $checks,
            'day' => $day,
            'isToday' => $day->isToday(),
            'canManage' => $user->isAdmin(),
            'done' => $chores->filter(fn (Chore $c) => $checks->has($c->id))->count(),
            'byArea' => $byArea,
            // The "Where" choices: the usual rooms, then any other area already used.
            'areas' => collect(Chore::AREAS)->merge(Chore::query()->where('active', true)->whereNotNull('area')->distinct()->pluck('area'))->unique()->values(),
            // The day pill: back a day for the director; forward up to today.
            'prevDay' => $user->isAdmin() ? $day->copy()->subDay() : null,
            'nextDay' => $user->isAdmin() && $day->lt(today()) ? $day->copy()->addDay() : null,
        ]);
    }

    /** Tick a chore done for today, or untick it. */
    public function toggle(Request $request, Chore $chore)
    {
        abort_unless($chore->active, 404);

        $today = today()->toDateString();
        $existing = ChoreCheck::where('chore_id', $chore->id)->whereDate('done_on', $today)->first();

        if ($existing) {
            $existing->delete();

            return back()->with('success', '“'.$chore->name.'” marked not done.');
        }

        ChoreCheck::create([
            'chore_id' => $chore->id,
            'done_on' => $today,
            'user_id' => $request->user()->id,
            'done_at' => now(),
        ]);

        return back()->with('success', '“'.$chore->name.'” done.');
    }

    /** The director adds a job to the list. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'area' => ['nullable', 'string', 'max:60'],
        ]);

        $data['position'] = (int) Chore::max('position') + 1;
        Chore::create($data);

        return redirect()->route('chores.index')->with('success', '“'.$data['name'].'” added to the chores list.');
    }

    /**
     * The director renames a job or moves it to another area (17 Dec 2026).
     * Days it was already ticked stay ticked: the tick belongs to the chore.
     */
    public function update(Request $request, Chore $chore)
    {
        abort_unless($chore->active, 404);
        $data = $request->validateWithBag('chore'.$chore->id, [
            'name' => ['required', 'string', 'max:120'],
            'area' => ['nullable', 'string', 'max:60'],
        ]);
        $data['name'] = trim($data['name']);
        $data['area'] = filled($data['area'] ?? null) ? trim($data['area']) : null;

        $was = $chore->name;
        $chore->update($data);

        return redirect()->route('chores.index')->with('success', $was === $chore->name
            ? '“'.$chore->name.'” updated.'
            : '“'.$was.'” is now “'.$chore->name.'”.');
    }

    /** Off the list. Hidden, not deleted, so the days it was done stay recorded. */
    public function destroy(Chore $chore)
    {
        $chore->update(['active' => false]);

        return redirect()->route('chores.index')->with('success', '“'.$chore->name.'” taken off the chores list.');
    }
}
