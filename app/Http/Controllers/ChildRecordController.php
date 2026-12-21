<?php

namespace App\Http\Controllers;

use App\Models\Child;
use App\Models\ChildDocument;
use App\Models\ChildNote;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Services\ClassroomAssignment;
use App\Services\PeopleDirectory;
use App\Services\WeekSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * The cards on the child record that save in place — Phase 2.3.
 *
 * Each one writes a few columns and comes back to the record, so a
 * correction told at the door is one press rather than a trip through the
 * whole enrolment form. Who may: whoever may read the record (the director,
 * and the teacher whose room the child is in), except the room, which moves
 * a child between rooms and so between teachers — the director's alone.
 */
class ChildRecordController extends Controller
{
    /** Overview: days, drop-off and pick-up, the DSS numbers, the nickname. */
    public function overview(Request $request, Child $child, WeekSchedule $weeks)
    {
        $this->authoriseWrite($request, $child);

        if (is_array($request->input('schedule_days'))) {
            $request->merge(['schedule_days' => array_values(array_filter($request->input('schedule_days'), fn ($d) => $d !== '' && $d !== null))]);
        }

        // A time read back as H:i:s is the same time (the full form does the same).
        foreach (['drop_off_time', 'pick_up_time'] as $field) {
            if (is_string($request->input($field)) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $request->input($field))) {
                $request->merge([$field => substr($request->input($field), 0, 5)]);
            }
        }

        $data = $request->validate([
            'schedule_days' => ['nullable', 'array'],
            'schedule_days.*' => [Rule::in(array_keys(Child::WEEKDAYS))],
            // The centre's opening hours, as the full edit form enforces them (QA C2).
            ...Child::scheduleTimeRules(),
            // The shapes the state issues them in (QA C9).
            // Only a number being typed: one already on file in another shape still saves.
            'dss_case_no' => ['nullable', 'string', 'max:40', ...(trim((string) $request->input('dss_case_no')) === (string) $child->dss_case_no ? [] : ['regex:'.Child::DSS_CASE_NO_PATTERN])],
            'dss_cin' => ['nullable', 'string', 'max:40', ...(trim((string) $request->input('dss_cin')) === (string) $child->dss_cin ? [] : ['regex:'.Child::DSS_CIN_PATTERN])],
            'nickname' => ['nullable', 'string', 'max:60'],
            // What the parent contracted for, from the Schedule card (Dec 2026
            // redesign). Optional in the request: an older form without it
            // leaves the number on file alone.
            'expected_hours_per_week' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:168'],
        ], Child::scheduleTimeMessages() + Child::dssMessages());

        // A save from a copy of the page drawn before somebody else's save is
        // refused rather than written over theirs (QA J2).
        if (\App\Services\RecordLock::isStale($request, $child)) {
            return redirect()->route('children.show', $child)->with('error', \App\Services\RecordLock::message($child));
        }

        if ($hours = Child::hoursNeedConfirming($data['drop_off_time'] ?? null, $data['pick_up_time'] ?? null, $child->classroom, $child, $request->boolean(Child::CONFIRM_HOURS))) {
            throw \Illuminate\Validation\ValidationException::withMessages([Child::CONFIRM_HOURS => [$hours]]);
        }

        foreach (['dss_case_no', 'dss_cin'] as $field) {
            if (array_key_exists($field, $data) && filled($data[$field])) {
                $data[$field] = strtoupper(trim($data[$field]));
            }
        }

        $before = $child->scheduleDays();

        // "N/A", "None", "-" and the like are stored as no nickname by the
        // model's nickname mutator (Child::cleanNickname, QA #20).
        $child->fill($data + ['schedule_days' => $data['schedule_days'] ?? []])->save();
        \App\Services\RecordLock::seen($child);

        // The Schedule & enrollment card is the only form that posts here (QA, 22 Dec 2026).
        $message = 'Schedule saved.';

        if ($child->scheduleDays() !== $before) {
            $moved = $weeks->resyncRegisteredDays($child);
            if ($moved > 0) {
                $message .= ' '.$moved.' day'.($moved === 1 ? '' : 's').' on the attendance sheet updated to match.';
            }
        }

        // Inside the hard bounds but outside when the centre or room is open:
        // saved, and said — the same words the full form uses.
        return redirect()->route('children.show', $child)->with('success', $message)
            ->with('hours_warning', Child::hoursOutsideOpening($child->drop_off_time, $child->pick_up_time, $child->classroom));
    }

    /**
     * Move to another room, or back to automatic.
     *
     * A room picked by hand stays until "Back to automatic"; the age rule
     * keeps working underneath and the record says what it would have chosen.
     */
    public function room(Request $request, Child $child)
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $this->authoriseWrite($request, $child);

        if ($request->boolean('automatic')) {
            $child->classroom_override = null;
            $child->classroom_override_from = null;
            $child->roomChangeNote = 'Back to automatic by age';
            $child->save();

            if (! $child->wasChanged('classroom')) {
                $child->recordEvent('room', 'Room back to automatic · '.$child->classroom);
            }

            return redirect()->route('children.show', $child)->with('success', $child->first_name.'\'s room follows their age again: '.$child->classroom.'.');
        }

        $data = $request->validate([
            'room' => ['required', Rule::in(ClassroomAssignment::rooms())],
            'from' => ['nullable', 'date'],
            'why' => ['nullable', 'string', 'max:160'],
        ], [
            // The picker opens on "Choose a room…" (QA #38, 12 Nov 2026).
            'room.required' => 'Choose the room to move '.$child->first_name.' to.',
        ]);

        $from = filled($data['from'] ?? null) ? Carbon::parse($data['from']) : Carbon::today();

        $child->classroom_override = $data['room'];
        $child->classroom_override_from = $from->toDateString();
        $child->roomChangeNote = trim('From '.$from->format('M j, Y').(filled($data['why'] ?? null) ? ' · '.$data['why'] : ''));
        $child->roomChangeAt = $from->copy();
        $child->save();

        // A move dated ahead changes nothing today; the history still says it is coming.
        if (! $child->wasChanged('classroom')) {
            $child->recordEvent('room', 'Room set by hand · '.$data['room'].' from '.$from->format('M j, Y'), $data['why'] ?? null);
        }

        return redirect()->route('children.show', $child)->with('success', $child->first_name.' moves to '.$data['room'].' from '.$from->format('M j').'.');
    }

    /** The one enrollment note, saved or cleared. */
    public function enrollmentNote(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate(['enrollment_note' => ['nullable', 'string', 'max:300']]);

        $note = trim((string) ($data['enrollment_note'] ?? ''));

        $child->enrollment_note = $note === '' ? null : $note;
        $child->enrollment_note_at = $note === '' ? null : now();
        $child->save();

        if ($note !== '') {
            $child->recordEvent('note', 'Enrollment note updated', $note);
        }

        return redirect()->route('children.show', $child)->with('success', $note === '' ? 'Enrollment note cleared.' : 'Enrollment note saved.');
    }

    /** Health: doctor, immunizations, medication, custody. The alerts are below. */
    public function health(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate([
            'doctor' => ['nullable', 'string', 'max:160'],
            'immunizations_due' => ['nullable', 'date'],
            'medication' => ['nullable', 'string', 'max:160'],
            'custody_note' => ['nullable', 'string', 'max:160'],
        ]);

        $child->health = array_filter([
            'doctor' => $data['doctor'] ?? null,
            'immunizations_due' => filled($data['immunizations_due'] ?? null) ? Carbon::parse($data['immunizations_due'])->toDateString() : null,
            'medication' => $data['medication'] ?? null,
        ], fn ($v) => filled($v));
        // Custody is on the Household card now (Dec 2026 redesign): a Health
        // save that does not send it leaves the arrangement on file alone.
        if ($request->has('custody_note')) {
            $child->custody_note = $data['custody_note'] ?? null;
        }
        $child->save();

        return redirect()->route('children.show', $child)->with('success', 'Health details saved.');
    }

    /** One alert added, as its own entry with what to do about it. */
    public function storeAlert(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(Child::ALERT_TYPES))],
            'text' => ['required', 'string', 'max:120'],
            'severity' => ['nullable', Rule::in(['mild', 'moderate', 'severe'])],
            'reaction' => ['nullable', 'string', 'max:200'],
            'action' => ['nullable', 'string', 'max:200'],
            'plan_on' => ['nullable', 'date'],
        ], [
            // The Type box opens on "Choose…" rather than Court order (QA #37, 12 Nov 2026).
            'type.required' => 'Choose what kind of alert this is.',
        ]);

        $alerts = $child->alerts ?? [];
        $alerts[] = array_filter($data, fn ($v) => filled($v));
        $child->alerts = array_values($alerts);
        $child->save();
        \App\Services\RecordLock::seen($child);

        return redirect()->route('children.show', $child)->with('success', 'Alert added. It shows on the roll, check-in and the kitchen list.');
    }

    /** One alert removed: the one that was clicked, found by what it says. */
    public function destroyAlert(Request $request, Child $child, int $index)
    {
        $this->authoriseWrite($request, $child);

        // Taking an allergy or a court order off the record is the office's
        // (spec §4: a teacher reads basic info). A teacher may still add one.
        abort_unless($request->user()?->isAdmin(), 403, 'Only the office can remove an alert.');

        $alerts = array_values($child->alerts ?? []);
        $found = $this->alertIndex($request, $child, $alerts, $index);

        if ($found === null) {
            return redirect()->route('children.show', $child)->with('error', 'That alert was changed or removed by someone else after you opened this page, so nothing was removed. The alerts below are as they are now.');
        }

        unset($alerts[$found]);
        $child->alerts = array_values($alerts);
        $child->save();
        \App\Services\RecordLock::seen($child);

        return redirect()->route('children.show', $child)->with('success', 'Alert removed.');
    }

    /** One alert corrected in place, from its row on the Health card (QA E2). */
    public function updateAlert(Request $request, Child $child, int $index)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(Child::ALERT_TYPES))],
            'text' => ['required', 'string', 'max:120'],
            'severity' => ['nullable', Rule::in(['mild', 'moderate', 'severe'])],
            'reaction' => ['nullable', 'string', 'max:200'],
            'action' => ['nullable', 'string', 'max:200'],
            'plan_on' => ['nullable', 'date'],
        ], [
            'type.required' => 'Choose what kind of alert this is.',
        ]);

        $alerts = array_values($child->alerts ?? []);
        $found = $this->alertIndex($request, $child, $alerts, $index);

        if ($found === null) {
            return redirect()->route('children.show', $child)->with('error', 'That alert was changed or removed by someone else after you opened this page, so your edit was not saved. The alerts below are as they are now.');
        }

        $alerts[$found] = array_filter($data, fn ($v) => filled($v));
        $child->alerts = array_values($alerts);
        $child->save();
        \App\Services\RecordLock::seen($child);

        return redirect()->route('children.show', $child)->with('success', 'Alert updated.');
    }

    /**
     * Which stored alert a Remove or Edit means.
     *
     * The page posts the alert's fingerprint (Child::alertKey) beside its
     * place in the list, so a row that moved because somebody else removed
     * the one above it is still found, and one that was changed or removed
     * meanwhile is not — rather than the action landing on whatever alert
     * now sits at that place (QA E4). A post with no fingerprint is trusted
     * only when the record has not been changed by someone else since this
     * user last saw it (RecordLock).
     *
     * @param  array<int, mixed>  $alerts
     */
    private function alertIndex(Request $request, Child $child, array $alerts, int $index): ?int
    {
        $key = $request->input('key');

        if (is_string($key) && $key !== '') {
            if (isset($alerts[$index]) && Child::alertKey($alerts[$index]) === $key) {
                return $index;
            }

            foreach ($alerts as $i => $alert) {
                if (Child::alertKey($alert) === $key) {
                    return $i;
                }
            }

            return null;
        }

        if (! array_key_exists($index, $alerts)) {
            abort(404);
        }

        return \App\Services\RecordLock::alertsStale($child) ? null : $index;
    }

    /** An office or health note on the child. */
    public function storeNote(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:1000'],
            'kind' => ['nullable', Rule::in(array_keys(ChildNote::KINDS))],
        ]);

        $child->notes()->create([
            'user_id' => $request->user()->id,
            'kind' => $data['kind'] ?? 'office',
            'body' => trim($data['body']),
        ]);

        return redirect()->route('children.show', $child)->with('success', 'Note added.');
    }

    /** A document uploaded, or recorded as in the cabinet. */
    public function storeDocument(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(Child::DOCUMENT_KINDS))],
            // A paper with no file is fine — it is in the cabinet — but then
            // the date it was signed is what says so. Neither is an empty
            // form, and saving that used to mark the paper on file (and
            // clear the photo-consent gap) with nothing behind it.
            'file' => ['nullable', 'required_without:signed_on', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
            'signed_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:'.($request->filled('signed_on') ? 'signed_on' : 'today')],
        ], [
            'file.required_without' => 'Choose the file, or enter the date it was signed if the paper is in the cabinet.',
            'expires_on.after_or_equal' => $request->filled('signed_on')
                ? 'The expiry date cannot be before the date it was signed.'
                : 'The expiry date cannot be before today.',
        ]);

        $path = $request->hasFile('file') ? $request->file('file')->store('children/documents', 'local') : null;

        $expires = $data['expires_on'] ?? null;

        // The medical statement renews yearly from the day it was signed.
        if ($expires === null && $data['kind'] === 'medical_statement') {
            $expires = Carbon::parse($data['signed_on'] ?? today())->addYear()->toDateString();
        }

        $child->documents()->create([
            'kind' => $data['kind'],
            'name' => Child::DOCUMENT_KINDS[$data['kind']],
            'path' => $path,
            'signed_on' => $data['signed_on'] ?? today()->toDateString(),
            'expires_on' => $expires,
            'uploaded_by' => $request->user()->id,
        ]);

        return redirect()->route('children.show', $child)->with('success', Child::DOCUMENT_KINDS[$data['kind']].' is on file.');
    }

    /**
     * The Documents & office checklist's Edit (Dec 2026): every row at once —
     * a file, the date it was signed, and when it expires. A row whose file or
     * dates changed goes on file as a new copy (the old one stays, as history);
     * an untouched or empty row is left alone. A date cannot be emptied here:
     * a paper on file stays on file.
     */
    public function saveDocuments(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);

        $kinds = array_keys(Child::DOCUMENT_KINDS);
        $rules = ['docs' => ['nullable', 'array:'.implode(',', $kinds)]];
        $messages = [];
        foreach ($kinds as $kind) {
            $label = Child::DOCUMENT_KINDS[$kind];
            $rules["docs.$kind.signed_on"] = ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'];
            $rules["docs.$kind.expires_on"] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:docs.'.$kind.'.signed_on'];
            $rules["docs.$kind.file"] = ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'];
            $messages["docs.$kind.signed_on.before_or_equal"] = $label.': the signed date cannot be in the future.';
            $messages["docs.$kind.expires_on.after_or_equal"] = $label.': it cannot expire before it was signed.';
            $messages["docs.$kind.file.max"] = $label.': the file may not be larger than 10 MB.';
            $messages["docs.$kind.file.mimes"] = $label.': the file must be a PDF or a picture.';
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), $rules, $messages);
        if ($validator->fails()) {
            return redirect()->route('children.show', $child)->withErrors($validator)->withInput($request->except('docs.*.file') + ['_card' => 'documents']);
        }

        $saved = [];
        foreach ($kinds as $kind) {
            $row = $request->input("docs.$kind", []);
            $file = $request->file("docs.$kind.file");
            $signed = $row['signed_on'] ?? null;
            $expires = $row['expires_on'] ?? null;
            $current = $child->document($kind);

            // Nothing to put on file: no paper, no date.
            if (! $file && blank($signed)) {
                continue;
            }
            $signed = $signed ?: ($current?->signed_on?->toDateString() ?? today()->toDateString());

            // The medical statement renews yearly from the day it was signed.
            if (blank($expires) && $kind === 'medical_statement') {
                $expires = Carbon::parse($signed)->addYear()->toDateString();
            }

            $unchanged = $current && ! $file
                && $current->signed_on?->toDateString() === $signed
                && $current->expires_on?->toDateString() === (filled($expires) ? $expires : null);
            if ($unchanged) {
                continue;
            }

            $child->documents()->create([
                'kind' => $kind,
                'name' => Child::DOCUMENT_KINDS[$kind],
                // New dates on the same paper keep the paper.
                'path' => $file ? $file->store('children/documents', 'local') : $current?->path,
                'signed_on' => $signed,
                'expires_on' => filled($expires) ? $expires : null,
                'uploaded_by' => $request->user()->id,
            ]);
            $saved[] = Child::DOCUMENT_KINDS[$kind];
        }

        return redirect()->route('children.show', $child)->with('success', $saved === []
            ? 'Nothing changed in the checklist.'
            : (count($saved) === 1 ? $saved[0].' is on file.' : count($saved).' documents saved.'));
    }

    /** The file itself, to whoever may read the record. */
    public function document(Request $request, Child $child, ChildDocument $document)
    {
        $this->authorise($request, $child);

        abort_unless($document->child_id === $child->id, 404);
        abort_if(blank($document->path) || ! Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->response($document->path, null, ['Cache-Control' => 'private, no-store']);
    }

    /** What one person is for this child: the ticks, the relationship. */
    public function personFlags(Request $request, Child $child, Person $person, PeopleDirectory $directory)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate([
            'relationship' => ['nullable', 'string', 'max:60'],
            'is_guardian' => ['nullable', 'boolean'],
            'can_pickup' => ['nullable', 'boolean'],
            'is_emergency' => ['nullable', 'boolean'],
            'pays_fees' => ['nullable', 'boolean'],
            'gets_texts' => ['nullable', 'boolean'],
            'restriction' => ['nullable', 'string', 'max:255'],
            // The person's own name and mobile, from the same row (QA #29).
            // Optional in the request, so an older form without them still saves.
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'cell' => ['sometimes', 'nullable', 'string', 'max:40', function (string $attribute, mixed $value, \Closure $fail) {
                if (filled($value) && Person::e164((string) $value) === null) {
                    $fail('Enter a 10-digit US mobile number, like (716) 555-0134.');
                }
            }],
            // Checked at the door against the person collecting (Dec 2026
            // redesign). The person's, like the name: every child reads it.
            'drivers_license' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        $link = ChildPerson::where('child_id', $child->id)->where('person_id', $person->id)->firstOrFail();

        $own = array_intersect_key($data, array_flip(['name', 'cell', 'drivers_license']));
        if (array_key_exists('drivers_license', $own)) {
            $own['drivers_license'] = filled($own['drivers_license']) ? strtoupper(trim($own['drivers_license'])) : null;
        }
        if ($own !== []) {
            if (array_key_exists('cell', $own)) {
                $own['cell'] = filled($own['cell']) ? Person::e164($own['cell']) : null;
            }
            $person->fill($own)->save();
        }
        unset($data['name'], $data['cell'], $data['drivers_license']);

        // A restriction on file (a court order, a no-contact note) is the
        // office's to lift or reword. A teacher may add one where there is
        // none; one already there stays as it is.
        if (! $request->user()?->isAdmin() && filled($link->restriction)) {
            $data['restriction'] = $link->restriction;
        }

        $directory->link($child, $person, ['priority' => $link->priority] + $data);

        return redirect()->route('children.show', $child)->with('success', $person->name.' updated.');
    }

    /** Call order: ring this person earlier or later. */
    public function personOrder(Request $request, Child $child, Person $person, PeopleDirectory $directory)
    {
        $this->authoriseWrite($request, $child);

        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        $links = ChildPerson::where('child_id', $child->id)->where('is_emergency', true)
            ->orderByRaw('priority is null, priority')->orderBy('id')->get()->values();

        $index = $links->search(fn (ChildPerson $link) => $link->person_id === $person->id);
        abort_if($index === false, 404);

        $other = $data['direction'] === 'up' ? $index - 1 : $index + 1;

        if (isset($links[$other])) {
            $a = $links[$index]->priority ?? $index + 1;
            $b = $links[$other]->priority ?? $other + 1;
            $links[$index]->forceFill(['priority' => $b])->save();
            $links[$other]->forceFill(['priority' => $a])->save();
            $directory->renumber($child);
        }

        return redirect()->route('children.show', $child)->with('success', 'Call order updated.');
    }

    /** The same door as the record itself. */
    private function authorise(Request $request, Child $child): void
    {
        $user = $request->user();

        abort_unless($user && Child::whereKey($child->getKey())->visibleTo($user)->exists(), 403);
    }

    /**
     * The door for a save: the record's own, and not while it is archived.
     *
     * The archived record's banner says it is read-only until restored, and
     * these cards are the only way to write to it from the record — so they
     * have to mean it. Back to the record with the reason rather than a bare
     * 403, since the reader is looking at the banner that explains it.
     */
    /**
     * One card of the record, saved in place (Dec 2026 redesign).
     *
     * The record edits card by card rather than through the four-step form,
     * which is now only for adding a child. Each card names the columns it
     * may write, so a card can never reach past its own fields; the rules
     * are the full form's, so a value the form would refuse is refused here
     * too. Schedule, Health, the people and the notes keep their own saves.
     */
    public const CARDS = ['child', 'household', 'billing', 'permissions', 'about'];

    public function card(Request $request, Child $child, string $card)
    {
        abort_unless(in_array($card, self::CARDS, true), 404);
        $this->authoriseWrite($request, $child);
        // Money and who pays are the office's (as Withdraw and the room are).
        abort_if($card === 'billing' && ! $request->user()?->isAdmin(), 403, 'Only the office can change billing.');

        // A date typed as the form shows it (mm/dd/yyyy) or as a date field posts it.
        if ($card === 'child' && $request->filled('birth_date')) {
            $raw = trim((string) $request->input('birth_date'));
            foreach (['Y-m-d', 'm/d/Y', 'n/j/Y'] as $format) {
                $parsed = \DateTime::createFromFormat('!'.$format, $raw);
                if ($parsed && $parsed->format($format) === $raw) {
                    $request->merge(['birth_date' => $parsed->format('Y-m-d')]);
                    break;
                }
            }
        }

        $rules = match ($card) {
            'child' => [
                'first_name' => ['required', 'string', 'max:255'],
                'last_name' => ['required', 'string', 'max:255'],
                'nickname' => ['nullable', 'string', 'max:60'],
                // Not in the future, except for a Pending child not born yet (as on the full form).
                'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.($child->status === 'Pending' ? now(config('app.timezone'))->addYear() : now(config('app.timezone')))->toDateString()],
                'gender' => ['nullable', Rule::in(Child::GENDERS)],
                'description' => ['nullable', 'string', 'max:255'],
                'important_notes' => ['nullable', 'string', 'max:2000'],
            ],
            'household' => [
                'address' => ['nullable', 'string', 'max:255'],
                'city' => ['nullable', 'string', 'max:255'],
                'state' => ['nullable', Rule::in(array_keys(Child::STATES))],
                'zip' => ['nullable', 'string', 'max:20'],
                'telephone' => ['nullable', 'string', 'max:40'],
                'parents_status' => ['nullable', 'string', 'max:255'],
                'custody_note' => ['nullable', 'string', 'max:160'],
            ],
            'billing' => [
                // The shapes the state issues them in, checked only on a number
                // being typed — as the Overview card and the full form do (QA C9).
                'dss_case_no' => ['nullable', 'string', 'max:40', ...(trim((string) $request->input('dss_case_no')) === (string) $child->dss_case_no ? [] : ['regex:'.Child::DSS_CASE_NO_PATTERN])],
                'dss_cin' => ['nullable', 'string', 'max:40', ...(trim((string) $request->input('dss_cin')) === (string) $child->dss_cin ? [] : ['regex:'.Child::DSS_CIN_PATTERN])],
                'responsible_for_payment' => ['nullable', 'string', 'max:255'],
                'pay_type' => ['sometimes', 'required', Rule::in(array_keys(Child::PAY_TYPES))],
                'parent_share' => ['nullable', 'numeric', 'min:0', 'max:99999'],
                'weekly_tuition' => ['nullable', 'numeric', 'min:0', 'max:99999'],
                'security_deposit' => ['nullable', 'numeric', 'min:0', 'max:99999'],
                'credit_days' => ['nullable', 'string', 'max:60'],
                'where_advertised' => ['nullable', 'string', 'max:255'],
                'who_referred' => ['nullable', 'string', 'max:255'],
            ],
            // One answer per packet permission; nothing outside the packet's list.
            'permissions' => [
                'permissions' => ['present', 'array:'.implode(',', array_keys(Child::PERMISSIONS))],
                'permissions.*' => ['array:answer,signed_on,detail'],
                'permissions.*.answer' => ['nullable', Rule::in(['yes', 'no'])],
                'permissions.*.signed_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'permissions.*.detail' => ['nullable', 'string', 'max:120'],
            ],
            // The family questionnaire: only its own questions, the button ones
            // only with their own answers.
            'about' => [
                'about' => ['present', 'array:'.implode(',', array_keys(Child::aboutQuestions()))],
                ...collect(Child::aboutQuestions())->mapWithKeys(fn (array $q, string $key) => ['about.'.$key => isset($q['options'])
                    ? ['nullable', Rule::in($q['options'])]
                    : ['nullable', 'string', 'max:'.(($q['long'] ?? false) ? 2000 : 500)]])->all(),
            ],
        };

        $data = $request->validate($rules, [
            'birth_date.date_format' => 'That is not a real date. Type the date of birth as mm/dd/yyyy, for example 02/14/2024.',
            'birth_date.before_or_equal' => $child->status === 'Pending'
                ? 'That date of birth is more than a year from now. Check the year.'
                : 'The date of birth can’t be in the future. Check the year.',
            'permissions.*.signed_on.date_format' => 'That is not a real date. Type the date signed as mm/dd/yyyy.',
            'permissions.*.signed_on.before_or_equal' => 'A permission cannot be signed on a day still to come.',
        ] + Child::dssMessages());

        // Refused rather than written over a save made since this page was drawn (QA J2).
        if (\App\Services\RecordLock::isStale($request, $child)) {
            return redirect()->route('children.show', $child)->with('error', \App\Services\RecordLock::message($child));
        }

        // Renamed to a name another child already has: refused, as on the Add
        // form — two children never share a name (Jordan, 16 Dec 2026).
        if ($card === 'child' && array_key_exists('first_name', $data) && array_key_exists('last_name', $data)
            && ($same = Child::findDuplicate($data['first_name'], $data['last_name'], null, $child->getKey()))) {
            return redirect()->route('children.show', $child)
                ->withErrors(['last_name' => $same->duplicateSummary(null).' Two children can’t share a name — add a middle name or initial to tell them apart.'])
                ->withInput($request->all() + ['_card' => 'child']);
        }

        foreach (['dss_case_no', 'dss_cin'] as $field) {
            if (filled($data[$field] ?? null)) {
                $data[$field] = strtoupper(trim($data[$field]));
            }
        }

        // Private pay has no DSS numbers and no parent share; plain DSS has no
        // parent share. Taking the numbers off ends the subsidy in the history.
        if (($data['pay_type'] ?? null) === 'private') {
            $data['dss_case_no'] = $data['dss_cin'] = $data['parent_share'] = null;
        } elseif (($data['pay_type'] ?? null) === 'dss') {
            $data['parent_share'] = null;
        }

        // Saved in the packet's order. A date or brand with no answer is kept
        // with it; "not asked yet" is simply no answer.
        if ($card === 'permissions') {
            $data['permissions'] = collect(Child::PERMISSIONS)->mapWithKeys(fn ($label, $key) => [$key => [
                'answer' => $data['permissions'][$key]['answer'] ?? null,
                'signed_on' => $data['permissions'][$key]['signed_on'] ?? null,
                'detail' => filled($data['permissions'][$key]['detail'] ?? null) ? trim($data['permissions'][$key]['detail']) : null,
            ]])->all();
        }

        // Saved in the questionnaire's order. "How long" and "Reason for
        // leaving" are kept only while child care before is Yes.
        if ($card === 'about') {
            $given = is_array($data['about'] ?? null) ? $data['about'] : [];
            $data['about'] = collect(Child::aboutQuestions())->mapWithKeys(function (array $q, string $key) use ($given) {
                $value = filled($given[$key] ?? null) ? trim((string) $given[$key]) : null;
                if (isset($q['when']) && ($given[$q['when']] ?? null) !== 'Yes') {
                    $value = null;
                }

                return [$key => $value];
            })->all();
        }

        // Only the card's own columns, and only those the form sent.
        $child->fill(array_intersect_key($data, $rules))->save();
        \App\Services\RecordLock::seen($child);

        $saved = ['child' => 'Child details saved.', 'household' => 'Household details saved.', 'billing' => 'Billing and subsidy saved.', 'permissions' => 'Permissions saved.', 'about' => 'About the child saved.'][$card];

        return redirect()->route('children.show', $child)->with('success', $saved);
    }

    /**
     * The family billing account: join one (a brother's or sister's, or by its
     * number), open a new one, or leave. The office's alone.
     */
    public function billingAccount(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);
        abort_unless($request->user()?->isAdmin(), 403, 'Only the office can change billing.');

        $data = $request->validate([
            'action' => ['required', Rule::in(['join', 'new', 'leave'])],
            'number' => ['required_if:action,join', 'nullable', 'string', 'max:12'],
            'name' => ['nullable', 'string', 'max:255'],
        ], [
            'number.required_if' => 'Type the account number, or pick a brother or sister\'s account.',
        ]);

        if ($data['action'] === 'leave') {
            $child->update(['billing_account_id' => null]);

            return redirect()->route('children.show', $child)->with('success', 'Taken off the billing account.');
        }

        if ($data['action'] === 'new') {
            $account = \App\Models\BillingAccount::open($data['name'] ?? null);
        } else {
            $account = \App\Models\BillingAccount::where('number', trim((string) $data['number']))->first();
            if (! $account) {
                return redirect()->route('children.show', $child)
                    ->withErrors(['number' => 'No billing account has the number '.trim((string) $data['number']).'.'])
                    ->withInput(['_card' => 'billing', '_account' => 1]);
            }
        }

        $child->update(['billing_account_id' => $account->id]);

        return redirect()->route('children.show', $child)->with('success', 'On billing account '.$account->number.'.');
    }

    /**
     * Record a payment on the child's family billing account: Clover, cash or
     * check, typed in by the office. Clover matching by account number is for
     * later; for now the office enters what came in.
     */
    public function storePayment(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);
        abort_unless($request->user()?->isAdmin(), 403, 'Only the office can record payments.');
        $account = $child->billingAccount;
        abort_unless($account, 404, 'This child is not on a billing account.');

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'method' => ['required', Rule::in(\App\Models\BillingEntry::METHODS)],
            'note' => ['nullable', 'string', 'max:160'],
        ], [
            'amount.required' => 'Type how much was paid.',
            'amount.gt' => 'The payment must be more than $0.',
            'paid_on.before_or_equal' => 'A payment cannot be dated in the future.',
            'method.required' => 'Pick how it was paid.',
        ]);

        if ($validator->fails()) {
            return redirect()->route('children.show', $child)
                ->withErrors($validator)
                ->withInput($request->only('amount', 'paid_on', 'method', 'note') + ['_sheet' => 1]);
        }

        $data = $validator->validated();
        $account->entries()->create([
            'kind' => \App\Models\BillingEntry::PAYMENT,
            'amount' => round((float) $data['amount'], 2),
            'posted_on' => $data['paid_on'],
            'method' => $data['method'],
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('children.show', $child)
            ->with('success', 'Payment of '.Child::money($data['amount']).' recorded on account '.$account->number.'.')
            ->with('billing_sheet', true);
    }

    /** Take back a payment typed in by mistake. Weekly charges stay. */
    public function destroyPayment(Request $request, Child $child, \App\Models\BillingEntry $entry)
    {
        $this->authoriseWrite($request, $child);
        abort_unless($request->user()?->isAdmin(), 403, 'Only the office can remove payments.');
        abort_unless($child->billing_account_id && $entry->billing_account_id === $child->billing_account_id && $entry->isPayment(), 404);

        $entry->delete();

        return redirect()->route('children.show', $child)
            ->with('success', 'Payment of '.Child::money($entry->amount).' removed.')
            ->with('billing_sheet', true);
    }

    /** "Change photo": the picture alone, without opening the whole form. */
    public function photo(Request $request, Child $child)
    {
        $this->authoriseWrite($request, $child);

        $request->validate([
            'photo' => ['required_without:remove_photo', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], [
            'photo.max' => 'The photo may not be larger than 4 MB.',
            'photo.image' => 'The photo must be an image file.',
            'photo.required_without' => 'Choose a photo to upload.',
        ]);

        if (filled($child->photo_path)) {
            Storage::disk('local')->delete($child->photo_path);
        }

        $child->update(['photo_path' => $request->hasFile('photo') ? $request->file('photo')->store('children', 'local') : null]);

        return redirect()->route('children.show', $child)->with('success', $request->hasFile('photo') ? 'Photo updated.' : 'Photo removed.');
    }

    private function authoriseWrite(Request $request, Child $child): void
    {
        $this->authorise($request, $child);

        if ($child->isArchived()) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                $request->expectsJson()
                    ? response()->json(['message' => 'This record is archived and read-only until restored.'], 423)
                    : redirect()->route('children.show', $child)->withErrors(['archived' => 'This record is archived and read-only until restored.'])
            );
        }
    }
}
