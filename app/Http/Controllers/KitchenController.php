<?php

namespace App\Http\Controllers;

use App\Models\FridgeLog;
use App\Models\FridgeLogChange;
use App\Models\KitchenMeal;
use App\Models\KitchenStockItem;
use App\Services\StaffRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Kitchen page (Dec 2026): where the Kitchen workspace lands.
 *
 *  - Today's meals and snacks: what is on the menu, ticked when it goes out.
 *  - The allergy list: today's children with an allergy or a medical alert,
 *    read-only, from their records (KitchenListController::allergies).
 *  - The fridge log: a reading in °F, flagged when too warm.
 *  - The stock list: what is in, how much, and what is running low.
 *
 * Kitchen and Director change it; a teacher may read it.
 */
class KitchenController extends Controller
{
    public function index(Request $request)
    {
        $today = today();
        $meals = KitchenMeal::whereDate('served_on', $today)->with('server')->get()->keyBy('slot');

        return view('kitchen.workspace', [
            'day' => $today,
            'meals' => $meals,
            'allergies' => KitchenListController::allergies($request->user()),
            'readings' => FridgeLog::shown()->where('logged_at', '>=', $today->copy()->startOfDay())->with(['user', 'changes.user'])->latest('logged_at')->get(),
            // Today's corrections and removals, newest first: the history under the log.
            'fridgeChanges' => FridgeLogChange::where('created_at', '>=', $today->copy()->startOfDay())->with(['user', 'reading.user'])->latest('id')->get(),
            'role' => StaffRoles::current($request->user()),
            'fridges' => FridgeLog::query()->distinct()->orderBy('fridge')->pluck('fridge')->whenEmpty(fn ($c) => $c->push('Fridge', 'Freezer')),
            'stock' => KitchenStockItem::query()->orderByDesc('running_low')->orderBy('name')->get(),
            'canEdit' => self::canEdit(),
        ]);
    }

    public function updateMeal(Request $request, string $slot)
    {
        abort_unless(self::canEdit(), 403);
        $data = $request->validate(['menu' => ['nullable', 'string', 'max:200']], [], ['menu' => 'menu']);

        KitchenMeal::updateOrCreate(['served_on' => today()->toDateString(), 'slot' => $slot], ['menu' => filled($data['menu'] ?? null) ? trim($data['menu']) : null]);

        return back()->with('success', KitchenMeal::SLOTS[$slot].' menu saved.');
    }

    public function toggleServed(Request $request, string $slot)
    {
        abort_unless(self::canEdit(), 403);
        $meal = KitchenMeal::firstOrNew(['served_on' => today()->toDateString(), 'slot' => $slot]);
        $served = $meal->served_at === null;
        $meal->fill(['served_at' => $served ? now() : null, 'served_by' => $served ? $request->user()->id : null])->save();

        return back()->with('success', KitchenMeal::SLOTS[$slot].($served ? ' served.' : ' marked not served.'));
    }

    public function logFridge(Request $request)
    {
        abort_unless(self::canEdit(), 403);
        $data = $request->validate([
            'fridge' => ['required', 'string', 'max:60'],
            'temperature' => ['required', 'numeric', 'between:-40,80'],
            'note' => ['nullable', 'string', 'max:200'],
        ], ['temperature.between' => 'Type the reading in °F, between -40 and 80.']);

        $log = FridgeLog::create([
            'fridge' => trim($data['fridge']),
            'temperature' => round((float) $data['temperature'], 1),
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
            'logged_at' => now(),
            'user_id' => $request->user()->id,
        ]);

        return back()->with($log->isOutOfRange() ? 'warning' : 'success', $log->isOutOfRange()
            ? $log->fridge.' is at '.$log->temperature.'°F — too warm. Move the food and tell the director.'
            : $log->fridge.' logged at '.$log->temperature.'°F.');
    }

    /** Correct a reading: a new value, and why. The old one stays in the history. */
    public function correctFridge(Request $request, FridgeLog $reading)
    {
        abort_unless($reading->changeableBy($request->user(), StaffRoles::current($request->user())), 403, 'Only the director, or whoever logged it today, can correct this reading.');
        $data = $request->validate([
            'fridge' => ['required', 'string', 'max:60'],
            'temperature' => ['required', 'numeric', 'between:-40,80'],
            'note' => ['nullable', 'string', 'max:200'],
            'reason' => ['required', 'string', 'max:200'],
        ], [
            'temperature.between' => 'Type the reading in °F, between -40 and 80.',
            'reason.required' => 'Say why the reading is being corrected.',
        ]);

        DB::transaction(function () use ($reading, $data, $request) {
            $old = ['old_fridge' => $reading->fridge, 'old_temperature' => $reading->temperature, 'old_note' => $reading->note];
            $reading->fill([
                'fridge' => trim($data['fridge']),
                'temperature' => round((float) $data['temperature'], 1),
                'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
            ])->save();
            FridgeLogChange::create($old + [
                'fridge_log_id' => $reading->id, 'user_id' => $request->user()->id, 'action' => 'corrected',
                'new_fridge' => $reading->fridge, 'new_temperature' => $reading->temperature, 'new_note' => $reading->note,
                'reason' => trim($data['reason']),
            ]);
        });

        return back()->with($reading->isOutOfRange() ? 'warning' : 'success', $reading->isOutOfRange()
            ? 'Corrected: '.$reading->fridge.' at '.$reading->temperature.'°F — still too warm. Move the food and tell the director.'
            : 'Corrected: '.$reading->fridge.' at '.$reading->temperature.'°F.');
    }

    /** Remove a reading: hidden from the log, kept with who, when and why. */
    public function removeFridge(Request $request, FridgeLog $reading)
    {
        abort_unless($reading->changeableBy($request->user(), StaffRoles::current($request->user())), 403, 'Only the director, or whoever logged it today, can remove this reading.');
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'Say why the reading is being removed.']);

        DB::transaction(function () use ($reading, $data, $request) {
            FridgeLogChange::create([
                'fridge_log_id' => $reading->id, 'user_id' => $request->user()->id, 'action' => 'removed',
                'old_fridge' => $reading->fridge, 'old_temperature' => $reading->temperature, 'old_note' => $reading->note,
                'reason' => trim($data['reason']),
            ]);
            $reading->forceFill(['removed_at' => now(), 'removed_by' => $request->user()->id])->save();
        });

        return back()->with('success', $reading->fridge.' reading of '.$reading->temperature.'°F removed. It stays in the history below.');
    }

    public function storeStock(Request $request)
    {
        abort_unless(self::canEdit(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'quantity' => ['nullable', 'string', 'max:40'],
        ]);

        KitchenStockItem::create(['name' => trim($data['name']), 'quantity' => $data['quantity'] ?? null, 'updated_by' => $request->user()->id]);

        return back()->with('success', trim($data['name']).' added to the stock list.');
    }

    public function updateStock(Request $request, KitchenStockItem $item)
    {
        abort_unless(self::canEdit(), 403);
        $data = $request->validate([
            'quantity' => ['nullable', 'string', 'max:40'],
            'running_low' => ['nullable', 'boolean'],
        ]);

        $item->fill([
            'quantity' => array_key_exists('quantity', $data) ? $data['quantity'] : $item->quantity,
            'running_low' => $request->has('running_low') ? $request->boolean('running_low') : $item->running_low,
            'updated_by' => $request->user()->id,
        ])->save();

        return back()->with('success', $item->name.' updated.');
    }

    public function destroyStock(KitchenStockItem $item)
    {
        abort_unless(self::canEdit(), 403);
        $item->delete();

        return back()->with('success', $item->name.' taken off the stock list.');
    }

    /** Kitchen and Director change the page; a teacher reads it. */
    private static function canEdit(): bool
    {
        return in_array(StaffRoles::current(request()->user()), ['kitchen', 'director'], true);
    }
}
