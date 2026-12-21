@extends('layouts.app')
@section('title', $child->displayName())
@section('content')
<x-leave-guard />
{{-- The child record, as the December 2026 redesign draws it
     (AngelNest-child-profile-draft.html): a header with the alerts and the
     chips of what is still to finish, a sticky index of sections on the left,
     and one column of cards on the right.

     One way to edit. Every card has its own Edit button and edits in place,
     with Save and Cancel at the bottom of that card; the four-step form is for
     adding a new child. Opening a second card while one has unsaved changes
     points back to the first. A "To finish" chip opens the exact field that is
     missing, already in edit mode.

     Every card saves in place (ChildRecordController) and comes back here;
     nothing on this page writes over Teacher Attendance. --}}
@include('children.partials.mock-style')
<x-kids-background />

@php($isAdmin = auth()->user()->isAdmin())
@php($recordVersion = \App\Services\RecordLock::version($child))
@php($digits = fn (?string $number) => preg_replace('/[^0-9+]/', '', (string) $number))
@php($missing = $child->missingItems())
@php($pct = $child->completeness())
@php($alerts = $child->alertList())
@php($people = $child->personLinks->sortBy([fn ($a, $b) => ($a->priority ?? 99) <=> ($b->priority ?? 99), fn ($a, $b) => ($a->is_guardian ? 0 : 1) <=> ($b->is_guardian ? 0 : 1)])->values())
{{-- A restricted person is never counted as the guardian or the number to ring. --}}
@php($guardianCount = $people->filter(fn ($link) => $link->is_guardian && blank($link->restriction))->count())
@php($emergencyCount = $people->filter(fn ($link) => $link->is_emergency && blank($link->restriction))->count())
@php($tone = ['Active' => 'ok', 'Pending' => 'info', 'Inactive' => 'mut', 'Archived' => 'mut'][$child->status] ?? 'mut')
@php($roomSlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $child->classroom ?? '')))
@php($hours = $child->hoursPerWeek())
@php($medical = $child->document('medical_statement'))
@php($medicalOk = $medical !== null && $medical->status()[1] !== 'bad')
{{-- Moves only ("From → To"): a move dated ahead, or back to automatic with no change, is not a room the child was in (QA C6). --}}
@php($roomEvents = $statusChanges->filter(fn ($c) => ($c->event === 'room' && str_contains((string) $c->from_status, '→')) || in_array($c->event, ['started', 'reenrolled'], true) || ($c->event === 'status' && $c->from_status === null)))
@php($firstRoom = optional($roomEvents->where('event', 'room')->sortBy('created_at')->first(), fn ($c) => trim(\Illuminate\Support\Str::before($c->from_status, '→'))) ?? $child->classroom)
@php($plannedRoom = $child->classroom_override && $child->classroom_override_from && $child->classroom_override_from->isAfter(today()) ? $child->classroom_override.' from '.$child->classroom_override_from->format('M j, Y').' (planned)' : null)
{{-- Notes sort by when they were written, to the minute, so a door comment and an office note on the same day keep their order (QA F5);
     a door comment names its author's own role, so a director's is not labelled a teacher's (QA F3). --}}
@php($allNotes = collect()
    ->concat($teacherComments->map(fn ($c) => ['at' => $c->created_at ?? $c->date, 'text' => $c->body, 'who' => $c->author?->name ?? 'Staff', 'role' => ($c->author_role ?? $c->author?->role) === 'teacher' ? 'Teacher' : 'Office', 'checkin' => true, 'kind' => $c->type() === 'health' ? 'Health' : 'Teacher', 'src' => 1]))
    ->concat($officeNotes->map(fn ($n) => ['at' => $n->created_at, 'text' => $n->body, 'who' => $n->author?->name ?? 'Office', 'role' => 'Office', 'checkin' => false, 'kind' => $n->kind === 'health' ? 'Health' : 'Office', 'src' => 0]))
    ->sort(fn ($a, $b) => [$b['at']?->getTimestamp(), $a['src']] <=> [$a['at']?->getTimestamp(), $b['src']])->values())
@php($noteCounts = ['All' => $allNotes->count(), 'Teacher' => $allNotes->where('kind', 'Teacher')->count(), 'Office' => $allNotes->where('kind', 'Office')->count(), 'Health' => $allNotes->where('kind', 'Health')->count()])

{{-- ---- What the redesign adds to read ---- --}}
@php($birth = $child->birthDate())
@php($override = $child->hasClassroomOverrideOn())
{{-- Anyone cleared to collect needs a licence number to check at the door. --}}
@php($noLicence = $people->filter(fn ($link) => $link->can_pickup && blank($link->restriction) && $link->person && blank($link->person->drivers_license))->values())
{{-- The allergy care plan is only asked for when there is an allergy. --}}
@php($allergic = collect($alerts)->contains(fn ($a) => $a['type'] === 'allergy'))
@php($docMissing = collect(\App\Models\Child::DOCUMENT_KINDS)->filter(fn ($label, $kind) => $child->document($kind) === null && ! ($kind === 'allergy_care_plan' && ! $allergic) && ! ($kind === 'photo_consent' && isset($missing['photo']))))
{{-- When the age bands next move the child up, while the room is automatic. --}}
@php($nextMove = null)
@if(! $override && $birth && $child->classroom)
    @php($probe = today()->copy())
    @for($m = 1; $m <= 84; $m++)
        @php($probe = today()->copy()->addMonthsNoOverflow($m))
        @if(($room = \App\Services\ClassroomAssignment::automaticFor($birth, $probe)) !== $child->classroom)
            @php($day = $probe->copy()->subMonthNoOverflow())
            @while($day->lt($probe) && \App\Services\ClassroomAssignment::automaticFor($birth, $day) === $child->classroom)@php($day->addDay())@endwhile
            @php($nextMove = $room ? ['room' => $room, 'on' => $day] : null)
            @break
        @endif
    @endfor
@endif
{{-- Brothers and sisters: other children who share a parent or carer on file. --}}
@php($sharedIds = $people->filter(fn ($link) => blank($link->restriction))->pluck('person_id'))
@php($siblings = $sharedIds->isEmpty() ? collect() : \App\Models\Child::where('id', '!=', $child->id)->whereHas('personLinks', fn ($q) => $q->whereIn('person_id', $sharedIds))->orderBy('first_name')->get())
@php($homeAddress = collect([$child->address, $child->city, trim($child->state.' '.$child->zip)])->filter()->join(', '))

{{-- Each card: done, or what is still to finish. --}}
@php($todo = [
    'child' => (int) ($birth === null),
    'schedule' => (int) ! $child->hoursAgreed(),
    'family' => ($guardianCount === 0 ? 1 : 0) + ($emergencyCount === 0 ? 1 : 0) + $noLicence->count(),
    'household' => (int) blank($homeAddress),
    'health' => (int) $child->immunizationsDue() + (int) ! $medicalOk,
    'permissions' => $child->permissionsNotAsked(),
    'about' => (int) ! $child->hasAbout(),
    'billing' => $child->payType() !== 'private' ? (int) blank($child->dss_case_no) + (int) blank($child->dss_cin) : 0,
    'documents' => $docMissing->count() + (int) isset($missing['photo']),
])
@php($sub = fn (string $card) => $todo[$card] === 0 ? 'Complete' : $todo[$card].' to finish')
@php($nav = ['child' => 'Child', 'schedule' => 'Schedule', 'family' => 'Pick-up & contacts', 'household' => 'Household', 'health' => 'Health', 'permissions' => 'Permissions', 'about' => 'About the child', 'billing' => 'Billing & subsidy', 'documents' => 'Documents', 'attendance' => 'Attendance', 'history' => 'Enrollment history', 'notes' => 'Notes'])

{{-- The "To finish" chips: each opens the exact field that is missing. One
     per gap in Child::recordChecks — the same check the list's badge and the
     percentage above read (QA, Dec 2026). --}}
@php($goFor = function (string $key) use ($noLicence) {
    if (str_starts_with($key, 'doc:')) {
        return "openDoc('".substr($key, 4)."')";
    }

    return match ($key) {
        'imm' => "openCard('health', 'immunizations_due')",
        'hours' => "openCard('schedule', 'drop_off_time')",
        'guard', 'emerg' => 'goAddPerson()',
        'licence' => 'openPerson('.(int) $noLicence->first()?->person_id.", 'drivers_license')",
        'birth_date' => "openCard('child', 'birth_date')",
        'address' => "openCard('household', 'address')",
        'photo' => "openDoc('photo_consent')",
        'permissions' => "openCard('permissions')",
        default => '',
    };
})
@php($chips = collect($child->recordGaps())->map(fn ($label, $key) => ['label' => $label, 'go' => $goFor($key)])->values()->all())

{{-- After a refused save, the card comes back open on what was typed — field by
     field, whichever form sent it (an older Overview post carries the nickname
     and the DSS numbers too). --}}
@php($keep = fn (string $field, $value) => $errors->any() && session()->hasOldInput($field) ? old($field) : $value)
@php($cardOpen = old('_card') ?: ($errors->hasAny(['schedule_days', 'drop_off_time', 'pick_up_time', 'expected_hours_per_week', \App\Models\Child::CONFIRM_HOURS]) ? 'schedule'
    : ($errors->hasAny(['doctor', 'immunizations_due', 'medication']) ? 'health'
    : ($errors->hasAny(['dss_case_no', 'dss_cin', 'pay_type', 'parent_share', 'weekly_tuition', 'security_deposit', 'credit_days']) ? 'billing'
    : ($errors->has('permissions*') ? 'permissions'
    : ($errors->has('about*') ? 'about'
    : ($errors->hasAny(['nickname', 'first_name', 'last_name', 'birth_date']) || ($errors->any() && session()->hasOldInput('nickname')) ? 'child' : null)))))))

<div class="ch cr{{ $child->isArchived() ? " cr-ro" : "" }}" x-data="childRecord({ childId: @js($child->id), csrf: @js(csrf_token()), open: @js(session('open')), card: @js($cardOpen), guardianIds: @js($people->filter(fn ($link) => $link->is_guardian && blank($link->restriction))->pluck('person_id')->values()), blocked: @js(session('messageBlocked')), sheet: @js($isAdmin && $child->billing_account_id && (session('billing_sheet') || old('_sheet'))), labels: @js($nav) })"
     @keydown.escape.window="menu = false; statusMenu = false; msg.open = false; sheet = false">

    <a href="{{ $back }}" style="font-size: 13px; font-weight: 600;">← {{ str_starts_with($back, route('children.index')) ? 'Children' : 'Back' }}</a>

    @if(session('success'))<div class="cr-flash ok" role="status">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="cr-flash bad" role="alert">{{ session('error') }}</div>@endif
    {{-- Hours saved outside when the centre is open (Child::hoursOutsideOpening). --}}
    @if(session('hours_warning'))<div role="alert" data-hours-warning class="cr-flash warn">{{ session('hours_warning') }}</div>@endif
    {{-- A refused Schedule save says why inside its card, where Save was
         pressed, not up here off-screen (QA, 22 Dec 2026). The hours-outside-
         opening question already has its own line in the card. --}}
    @php($scheduleError = $cardOpen === 'schedule' ? collect($errors->getMessages())->except(\App\Models\Child::CONFIRM_HOURS)->flatten()->first() : null)
    @if($errors->any() && $cardOpen !== 'schedule')<div class="cr-flash bad" role="alert">{{ $errors->first() }}</div>@endif

    {{-- ===== Header ===== --}}
    <section class="ch-card" data-record-header>
        {{-- Change photo opens a picker, not the whole form. --}}
        <form method="POST" action="{{ route('children.photo.update', $child) }}" enctype="multipart/form-data" class="cr-avatar" x-ref="photoForm" data-photo-form>
            @csrf
            @php($photo = $child->photoUrl())
            @if($photo)
                <div x-data="{ open: false }" @keydown.escape.window="open = false" style="width: 100%; height: 100%;">
                    <button type="button" @click="open = true" style="display: block; width: 100%; height: 100%; padding: 0; border: 0; background: none;" title="Open the photo"><img src="{{ $photo }}" alt="{{ $child->displayName() }}"></button>
                    <div x-show="open" x-cloak x-transition.opacity @click="open = false" class="fixed inset-0 z-50 grid place-items-center bg-slate-950/85 p-6 backdrop-blur-sm">
                        <img @click.stop src="{{ $photo }}" alt="{{ $child->displayName() }}" class="max-h-[85vh] max-w-[92vw] rounded-2xl object-contain shadow-2xl" style="width: auto; height: auto;">
                        <button type="button" @click="open = false" class="absolute right-5 top-5 grid h-10 w-10 place-items-center rounded-full bg-white/10 text-lg text-white ring-1 ring-white/25" aria-label="Close">✕</button>
                    </div>
                </div>
            @else
                <x-child-avatar :child="$child" size="h-[84px] w-[84px]" shape="rounded-[22px]" />
            @endif
            <label class="cr-photo-btn">Change photo<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" capture="environment" class="sr-only" @change="$refs.photoForm.submit()" data-photo-input></label>
        </form>

        <div class="cr-who">
            <div class="cr-title">
                {{-- In the order Settings › Children › Name order asks for (QA #40, 12 Nov 2026). --}}
                <h1>{{ $child->displayName() }}@if(filled($child->nickname)) <span class="cr-nick">({{ $child->nickname }})</span>@endif</h1>

                {{-- The status, and — for the director — the way to change it (§7.5). --}}
                <span style="position: relative; display: inline-flex;">
                    @if($isAdmin)
                        <button type="button" class="pill {{ $tone }} cr-status" @click="statusMenu = ! statusMenu; menu = false" title="Change status" aria-haspopup="true" aria-expanded="false" :aria-expanded="statusMenu.toString()" data-status-pill>{{ \App\Models\Child::statusLabel($child->status) }} <svg class="cr-chev" :class="statusMenu && 'open'" width="10" height="6" viewBox="0 0 10 6" aria-hidden="true"><path d="M1 1l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                        {{-- A dropdown of the statuses, as the client asked (9 Dec 2026). Picking
                             one still goes through its step: Withdrawn opens the withdraw form
                             (last day and reason), Active on a Pending child opens Start
                             enrollment. A change the app cannot make shows greyed, with why. --}}
                        @php($statusNow = $child->isArchived() ? 'Archived' : ($child->isPending() ? 'Pending' : ($child->status === 'Active' ? 'Active' : 'Inactive')))
                        @php($statusOpts = [
                            'Active' => match ($statusNow) {
                                'Pending' => ['panel' => 'start', 'hint' => 'Pick the first day'],
                                'Inactive' => ['form' => route('children.reenroll', $child), 'confirm' => 'Re-enroll '.$child->first_name.'? Same LAN and family, back to Active.', 'hint' => 'Re-enroll'],
                                'Archived' => ['off' => 'Restore the record first'],
                                default => [],
                            },
                            'Pending' => match ($statusNow) {
                                'Pending' => [],
                                default => ['off' => $statusNow === 'Active' ? 'Already started — withdraw instead' : 'Re-enroll instead'],
                            },
                            'Inactive' => match ($statusNow) {
                                'Active' => $child->isLeaving() ? ['off' => 'Already leaving — last day '.$child->withdrawn_on->format('M j')] : ['panel' => 'withdraw', 'hint' => 'Last day and reason'],
                                'Pending' => ['panel' => 'cancel', 'hint' => 'Cancel the enrollment'],
                                'Archived' => ['form' => route('children.unarchive', $child), 'hint' => 'Restore the record'],
                                default => [],
                            },
                        ])
                        <div x-show="statusMenu" x-cloak @click.outside="statusMenu = false" class="menu cr-status-menu" role="menu" aria-label="Status" data-status-menu>
                            @foreach($statusOpts as $value => $opt)
                                @php($optTone = ['Active' => 'ok', 'Pending' => 'info', 'Inactive' => 'mut'][$value])
                                @php($isNow = $value === $statusNow)
                                @if($isNow || isset($opt['off']))
                                    <button type="button" class="cr-so cr-so-{{ $optTone }} {{ $isNow ? 'now' : 'off' }}" role="menuitemradio" aria-checked="{{ $isNow ? 'true' : 'false' }}" @if(! $isNow) aria-disabled="true" title="{{ $opt['off'] }}" @endif @click="statusMenu = false" data-status-option="{{ $value }}"><span class="cr-so-l">{{ \App\Models\Child::statusLabel($value) }}</span>@if($isNow)<svg width="12" height="10" viewBox="0 0 12 10" aria-hidden="true"><path d="M1 5l3.5 3.5L11 1" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>@else<span class="cr-so-h">{{ $opt['off'] }}</span>@endif</button>
                                @elseif(isset($opt['form']))
                                    <form method="POST" action="{{ $opt['form'] }}" @isset($opt['confirm']) onsubmit="return confirm(@js($opt['confirm']))" @endisset>@csrf<button type="submit" class="cr-so cr-so-{{ $optTone }}" role="menuitemradio" aria-checked="false" data-status-option="{{ $value }}"><span class="cr-so-l">{{ \App\Models\Child::statusLabel($value) }}</span><span class="cr-so-h">{{ $opt['hint'] }}</span></button></form>
                                @else
                                    <button type="button" class="cr-so cr-so-{{ $optTone }}" role="menuitemradio" aria-checked="false" @click="openPanel('{{ $opt['panel'] }}')" data-status-option="{{ $value }}"><span class="cr-so-l">{{ \App\Models\Child::statusLabel($value) }}</span><span class="cr-so-h">{{ $opt['hint'] }} →</span></button>
                                @endif
                            @endforeach
                            @if($statusNow === 'Archived')<span class="cr-so now cr-so-mut" style="cursor: default;"><span class="cr-so-l">Archived</span><svg width="12" height="10" viewBox="0 0 12 10" aria-hidden="true"><path d="M1 5l3.5 3.5L11 1" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>@endif
                        </div>
                    @else
                        <span class="pill {{ $tone }}" data-status-pill>{{ \App\Models\Child::statusLabel($child->status) }}</span>
                    @endif
                </span>
            </div>
            <div class="cr-meta">
                <span>LAN <b>{{ $child->lan }}</b></span>
                <span><b>{{ $child->classroom ?: 'No room yet' }}</b></span>
                <span>@if($child->ageInWords())<b>{{ $child->ageInWords() }}</b>@if($child->ageLabel()) ({{ $child->ageLabel() }})@endif @else No date of birth @endif</span>
                <span>{{ $child->enrolled_on ? ($child->isPending() ? 'Starts ' : 'Enrolled ').$child->enrolled_on->format('M j, Y') : ($child->isPending() ? 'No first day agreed yet' : 'Enrolled date not set') }}</span>
                <span>{{ $child->scheduleDaysLabel() ?? 'Days not set' }}{{ $child->scheduleLabel() ? ' · '.$child->scheduleLabel() : '' }}</span>
            </div>
        </div>

        <div class="cr-actions">
            <div style="position: relative;">
                <button type="button" class="btn" aria-label="More actions" aria-haspopup="true" aria-expanded="false" :aria-expanded="menu.toString()" @click="menu = ! menu; statusMenu = false">More ⋯</button>
                <div x-show="menu" x-cloak @click.outside="menu = false" class="menu">
                    @if($isAdmin)
                        <button type="button" class="mi" @click="menu = false; openRoom()">Move to another room</button>
                        {{-- Withdrawing already: the way back, not a second withdrawal (QA, 22 Dec 2026). --}}
                        @if($child->isLeaving())<button type="button" class="mi" @click="menu = false; $dispatch('cancel-withdrawal')" data-menu-cancel-withdrawal>Cancel withdrawal</button>
                        @elseif($child->status === 'Active')<button type="button" class="mi" style="color: #be123c;" @click="menu = false; panel = 'withdraw'">Withdraw…</button>@endif
                        @if($child->isWithdrawn())
                            <form method="POST" action="{{ route('children.reenroll', $child) }}">@csrf<button type="submit" class="mi">Re-enroll</button></form>
                            <button type="button" class="mi" @click="menu = false; panel = 'archive'">Archive…</button>
                        @endif
                        @if($child->isPending())<button type="button" class="mi" @click="menu = false; panel = 'start'">Start enrollment</button>@endif
                        @if($child->isArchived())<form method="POST" action="{{ route('children.unarchive', $child) }}">@csrf<button type="submit" class="mi">Restore</button></form>@endif
                    @endif
                    {{-- The cards cover the record; the long form stays reachable for the
                         rarer enrolment fields (where they heard of us, the LAN). --}}
                    <a class="mi" href="{{ route('children.edit', $child) }}" style="color: #5f6676;">Full enrollment form</a>
                </div>
            </div>
            <div class="cr-actions-row">
                {{-- Goes to the app (27 Nov 2026): with nobody on it, the button
                     asks first (messageParents) and says what to do instead of
                     opening an empty message. A dot says so before the click. --}}
                @php($messaging = app(\App\Services\Messaging::class))
                @if($messaging->canMessage($child))
                    @php($onApp = $messaging->reachableByApp($child))
                    @php($nobodyOnFile = ! $people->contains(fn ($link) => $link->person && blank($link->restriction)))
                    <a class="btn sm" href="{{ route('messages.index', ['child' => $child->id]) }}" @click.prevent="messageParents()" :aria-busy="msg.loading.toString()" data-message-parents
                       @unless($onApp) title="{{ $nobodyOnFile ? 'No parent on record' : 'Parent app not set up' }}" @endunless>
                        Message parents
                        @unless($onApp)<span class="msg-dot" data-message-warning aria-hidden="true"></span><span class="sr-only">({{ $nobodyOnFile ? 'no parent on record' : 'parent app not set up' }})</span>@endunless
                    </a>
                @endif
                <a class="btn sm" href="{{ route('check-in.index') }}?{{ $roomSlug }}">Sign in / out</a>
            </div>
            <span class="cr-pct" title="{{ $child->recordGaps() === [] ? 'Nothing missing' : 'Missing: '.strtolower(implode(', ', $child->recordGaps())) }}" data-record-complete>
                <span class="sw-bar" style="width: 64px;"><span style="display: block; height: 100%; width: {{ $pct }}%; background: {{ $pct >= 90 ? '#15803d' : ($pct >= 70 ? '#f59e0b' : '#be123c') }};"></span></span>Record {{ $pct }}% complete
            </span>
        </div>

        {{-- Alerts, and who must not collect, where nobody can miss them. --}}
        @php($barred = $people->filter(fn ($link) => filled($link->restriction)))
        @if($alerts !== [] || $barred->isNotEmpty())
            <div class="cr-alerts" data-record-alerts>
                {{-- As the profile draft has them (9 Dec 2026): one soft red line per
                     alert, "⚠ Allergy: Peanuts · Severe", beside who must not collect.
                     A plain note stays grey so it never reads like an allergy. --}}
                {{-- Red first (alerts, then who must not collect), plain notes after. --}}
                @foreach(collect($alerts)->where('type', '!=', 'note') as $alert)
                    <span class="cr-stop" title="{{ $alert['label'] }}: {{ $alert['text'] }}{{ filled($alert['severity']) ? ' ('.$alert['severity'].')' : '' }}" data-alert-chip="{{ $alert['type'] }}"@if(strtolower((string) $alert['severity']) === 'severe') data-alert-severe @endif><span aria-hidden="true">⚠</span> {{ $alert['label'] }}: {{ $alert['text'] }}@if(filled($alert['severity'])) · {{ ucfirst($alert['severity']) }}@endif</span>
                @endforeach
                @foreach($barred as $link)
                    <span class="cr-stop" title="{{ $link->restriction }}"><span aria-hidden="true">⛔</span> {{ $link->person?->name ?? 'Someone' }}: no pick-up</span>
                @endforeach
                @foreach(collect($alerts)->where('type', 'note') as $alert)
                    <span class="cr-stop note" title="{{ $alert['label'] }}: {{ $alert['text'] }}" data-alert-chip="note">{!! \App\Models\Child::alertIcon('note') !!} {{ $alert['label'] }}: {{ $alert['text'] }}</span>
                @endforeach
            </div>
        @endif

        @if($chips !== [])
            <div class="cr-finish" data-to-finish>
                <span class="cr-finish-l">To finish</span>
                @foreach($chips as $chip)
                    <button type="button" class="cr-chip" @click="{{ $chip['go'] }}" data-finish-chip>{{ $chip['label'] }}</button>
                @endforeach
            </div>
        @endif
    </section>

    {{-- ===== Warnings ===== --}}
    @if($guardianCount === 0)
        <div class="cr-warn bad" data-warning="guardian">
            <b>No legal guardian on file.</b><span>Nobody on {{ $child->first_name }}'s record is marked as a guardian.</span><button type="button" class="btn sm" style="margin-left: auto;" @click="goAddPerson()">Add a person</button>
        </div>
    @endif
    @if($emergencyCount === 0)
        <div class="cr-warn amber" data-warning="emergency">
            <b>No emergency contact.</b><span>This is worth chasing today.</span><button type="button" class="btn sm" style="margin-left: auto;" @click="goAddPerson()">Add a person</button>
        </div>
    @endif

    {{-- ===== Lifecycle panels (director) ===== --}}
    @if($isAdmin)
        @if($child->status === 'Active')
            <section class="sec" x-show="panel === 'withdraw'" x-cloak style="border-color: #f3a7b3; box-shadow: 0 0 0 3px #ffe4e6;" data-panel="withdraw">
                <div class="sech"><h2>Withdraw {{ $child->first_name }}</h2><span style="font-size: 12.5px;" class="faint">Nothing is deleted — the record, attendance and notes all stay</span></div>
                <form method="POST" action="{{ route('children.withdraw', $child) }}" style="display: flex; flex-direction: column; gap: 12px;">
                    @csrf
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px;">
                        <label class="fld"><span class="lbl">Last day attended</span><input class="inp" type="date" name="last_day" value="{{ old('last_day', today()->toDateString()) }}" required></label>
                        <label class="fld"><span class="lbl">Reason</span><select class="inp" name="reason">@foreach(\App\Models\Child::WITHDRAWAL_REASONS as $reason)<option @selected(old('reason') === $reason)>{{ $reason }}</option>@endforeach</select></label>
                        <div class="fld"><span class="lbl">Could {{ $child->first_name }} come back?</span><div style="display: flex; gap: 6px;" x-data="{ back: @js(old('could_return', 'Yes')) }">@foreach(\App\Models\Child::COULD_RETURN as $option)<button type="button" class="fchip" :class="back === @js($option) && 'on'" @click="back = @js($option)">{{ $option }}</button>@endforeach<input type="hidden" name="could_return" :value="back"></div></div>
                    </div>
                    <label class="fld"><span class="lbl">Note — shows on the DSS page and in the enrollment history</span><input class="inp" name="note" value="{{ old('note') }}" required maxlength="500" placeholder="e.g. Moving to Cheektowaga in November, mom gave 2 weeks' notice"></label>
                    <div class="panel" style="font-size: 13px; line-height: 1.5;">
                        <b>What happens</b>
                        <span>• After the last day: off the attendance sheets, check-in, schedule and ratio counts, and no group texts.</span>
                        <span>• Attendance up to the last day still counts for billing and the KinderConnect export.</span>
                        <span>• {{ $child->first_name }} moves to Children → <b>Withdrawn</b>. "Re-enroll" brings them back with the same LAN and family.</span>
                    </div>
                    <div style="display: flex; gap: 8px; justify-content: flex-end;"><button type="button" class="btn" @click="panel = null">Cancel</button><button type="submit" class="btn danger">Withdraw {{ $child->first_name }}</button></div>
                </form>
            </section>
        @endif

        @if($child->isPending())
            <section class="sec" x-show="panel === 'start'" x-cloak style="border-color: #b9e4cc; box-shadow: 0 0 0 3px #e3f5ec;" data-panel="start">
                <div class="sech"><h2>Start {{ $child->first_name }}'s enrollment</h2><span style="font-size: 12.5px;" class="faint">Pending → Active</span></div>
                <form method="POST" action="{{ route('children.start', $child) }}" style="display: flex; flex-direction: column; gap: 12px;">
                    @csrf
                    <div style="display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end;">
                        <label class="fld" style="min-width: 220px;"><span class="lbl">First day</span><input class="inp" type="date" name="first_day" value="{{ old('first_day', $child->enrolled_on?->toDateString() ?? today()->toDateString()) }}" required></label>
                        <span style="font-size: 13px; flex: 1 1 300px;" class="muted">From the first day {{ $child->first_name }} shows on attendance, check-in, the schedule and ratio counts. It also happens on its own on the agreed start date if you don't do it here.</span>
                    </div>
                    <div style="display: flex; gap: 8px; justify-content: flex-end;"><button type="button" class="btn" @click="panel = null">Cancel</button><button type="submit" class="btn pri">Start enrollment</button></div>
                </form>
            </section>
            <section class="sec" x-show="panel === 'cancel'" x-cloak style="border-color: #f3a7b3; box-shadow: 0 0 0 3px #ffe4e6;" data-panel="cancel">
                <div class="sech"><h2>Cancel {{ $child->first_name }}'s enrollment</h2><span style="font-size: 12.5px;" class="faint">Never started · moves to Withdrawn</span></div>
                <form method="POST" action="{{ route('children.cancel', $child) }}" style="display: flex; flex-direction: column; gap: 12px;">
                    @csrf
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px;">
                        <label class="fld"><span class="lbl">Reason</span><select class="inp" name="reason">@foreach(\App\Models\Child::CANCEL_REASONS as $reason)<option>{{ $reason }}</option>@endforeach</select></label>
                        <label class="fld"><span class="lbl">Note</span><input class="inp" name="note" placeholder="e.g. Mom took a job closer to home"></label>
                    </div>
                    <div style="display: flex; gap: 8px; justify-content: flex-end;"><button type="button" class="btn" @click="panel = null">Keep pending</button><button type="submit" class="btn danger">Cancel enrollment</button></div>
                </form>
            </section>
        @endif

        @if($child->isWithdrawn())
            <section class="sec" x-show="panel === 'archive'" x-cloak style="border-color: #cfd3de; box-shadow: 0 0 0 3px #f2f4f9;" data-panel="archive">
                <div class="sech"><h2>Archive {{ $child->first_name }}'s record</h2><span style="font-size: 12.5px;" class="faint">Withdrawn → Archived</span></div>
                <span style="font-size: 13.5px; line-height: 1.5;" class="muted">{{ $child->first_name }} leaves the Withdrawn list and "All", but nothing is deleted — find them under Children → Archived, and Restore any time. Good for children who won't be coming back.</span>
                <form method="POST" action="{{ route('children.archive', $child) }}" style="display: flex; gap: 8px; justify-content: flex-end;">@csrf<button type="button" class="btn" @click="panel = null">Cancel</button><button type="submit" class="btn pri">Archive</button></form>
            </section>
        @endif
    @endif

    {{-- ===== Status banners ===== --}}
    @if($child->isPending())
        <section class="sec cr-banner" style="background: #f1f6fd;" data-banner="pending">
            <span class="pill info">Pending</span>
            <span style="font-size: 14px; flex: 1 1 300px;">@if($child->enrolled_on)Starts <b>{{ $child->enrolled_on->format('D, M j') }}</b>@else No first day agreed yet @endif · not on attendance or ratio counts yet</span>
            @if($isAdmin)<button type="button" class="btn pri" @click="panel = 'start'">Start enrollment</button>@endif
        </section>
    @elseif($child->isWithdrawn())
        <section class="sec cr-banner" style="background: #f7f8fa;" data-banner="withdrawn">
            <span class="pill mut">Withdrawn</span>
            <span style="font-size: 14px; flex: 1 1 300px;">Last day <b>{{ $child->withdrawn_on?->format('M j, Y') ?? '—' }}</b>{{ $child->withdrawal_reason ? ' · '.$child->withdrawal_reason : '' }}{{ $child->withdrawal_note ? ' — '.$child->withdrawal_note : '' }}{{ $child->could_return ? ' · Could return: '.$child->could_return : '' }}</span>
            @if($isAdmin)
                <form method="POST" action="{{ route('children.reenroll', $child) }}">@csrf<button type="submit" class="btn">Re-enroll</button></form>
                <button type="button" class="btn" @click="panel = 'archive'">Archive…</button>
            @endif
        </section>
    @elseif($child->isArchived())
        <section class="sec cr-banner" style="background: #f7f8fa;" data-banner="archived">
            <span class="pill mut">Archived</span>
            <span style="font-size: 14px; flex: 1 1 300px;">Archived {{ $child->archived_at?->format('M j, Y') }} · last day <b>{{ $child->withdrawn_on?->format('M j, Y') ?? '—' }}</b> · read-only until restored</span>
            @if($isAdmin)<form method="POST" action="{{ route('children.unarchive', $child) }}">@csrf<button type="submit" class="btn">Restore</button></form>@endif
        </section>
    @elseif($child->isLeaving())
        {{-- Cancel withdrawal (QA, 22 Dec 2026): asks here, in the banner,
             before it calls the withdrawal off; the More menu's item opens
             the same question. --}}
        <section class="sec cr-banner" style="background: #fff7e6;" data-banner="leaving" x-data="{ asking: false }"
                 @cancel-withdrawal.window="asking = true; $nextTick(() => { $el.scrollIntoView({ behavior: 'smooth', block: 'center' }); $refs.keep?.focus(); })">
            <span class="pill warn">Leaving</span>
            <span style="font-size: 14px; flex: 1 1 300px;">Last day <b>{{ $child->withdrawn_on->format('D, M j') }}</b>{{ $child->withdrawal_reason ? ' · '.$child->withdrawal_reason : '' }} · still on check-in and the ratio counts until then</span>
            @if($isAdmin)
                <button type="button" class="btn" x-show="! asking" @click="asking = true; $nextTick(() => $refs.keep?.focus())" data-cancel-withdrawal>Cancel withdrawal</button>
                <form method="POST" action="{{ route('children.withdraw.cancel', $child) }}" x-show="asking" x-cloak class="cr-banner-ask" data-cancel-withdrawal-confirm>
                    @csrf
                    <span style="font-size: 13.5px;">Keep {{ $child->first_name }} enrolled? The last day is cleared.</span>
                    <button type="button" class="btn" @click="asking = false">No</button>
                    <button type="submit" class="btn pri" x-ref="keep">Yes, cancel withdrawal</button>
                </form>
            @endif
        </section>
    @endif

    <div class="cr-body">
        {{-- ===== Section index ===== --}}
        <nav class="cr-index" aria-label="Sections of {{ $child->first_name }}'s record" data-record-anchors>
            @foreach($nav as $key => $label)
                <a href="#card-{{ $key }}" :class="active === '{{ $key }}' && 'on'" @click.prevent="goTo('{{ $key }}')" data-nav="{{ $key }}">
                    <span>{{ $label }}</span>
                    @if(array_key_exists($key, $todo))<span class="cr-dot {{ $todo[$key] === 0 ? 'ok' : 'miss' }}" title="{{ $sub($key) }}"></span>@endif
                </a>
            @endforeach
        </nav>

        <div class="cr-cards">
            {{-- A second card opened over unsaved changes points back here. --}}
            <p class="cr-guard" x-show="guardMsg" x-cloak role="alert" x-text="guardMsg" data-unsaved-guard></p>

            {{-- ===== Child ===== --}}
            <section class="cr-card" id="card-child" :class="card === 'child' && 'editing'" data-card="child" data-section="child">
                <header class="cr-card-h">
                    <div><h2>Child</h2><p class="cr-sub">{{ $sub('child') }}</p></div>
                    <button type="button" class="btn sm" x-show="card !== 'child'" @click="openCard('child')">Edit</button>
                </header>
                <div class="cr-card-b" x-show="card !== 'child'">
                    <div class="cr-dl">
                        <div class="cr-f"><span class="k">First name</span><span class="v">{{ $child->first_name }}</span></div>
                        <div class="cr-f"><span class="k">Last name</span><span class="v">{{ $child->last_name }}</span></div>
                        <div class="cr-f"><span class="k">Goes by</span>@if(filled($child->nickname))<span class="v">{{ $child->nickname }}</span>@else<button type="button" class="cr-add" @click="openCard('child', 'nickname')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">Date of birth</span>@if($birth)<span class="v">{{ $birth->format('M j, Y') }}</span>@else<button type="button" class="cr-add" @click="openCard('child', 'birth_date')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">Girl or boy</span>@if(filled($child->gender))<span class="v">{{ $child->gender }}</span>@else<button type="button" class="cr-add" @click="openCard('child', 'gender')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">How to recognise them</span>@if(filled($child->description))<span class="v">{{ $child->description }}</span>@else<button type="button" class="cr-add" @click="openCard('child', 'description')">+ Add</button>@endif</div>
                        <div class="cr-f full"><span class="k">Important note</span>@if(filled($child->important_notes))<span class="v">{{ $child->important_notes }}</span>@else<button type="button" class="cr-add" @click="openCard('child', 'important_notes')">+ Add</button>@endif</div>
                    </div>
                </div>
                <form method="POST" action="{{ route('children.card', [$child, 'child']) }}" x-show="card === 'child'" x-cloak @input="dirty = true" @change="dirty = true" data-card-form="child">
                    @csrf @method('PUT')
                    <input type="hidden" name="_card" value="child">
                    <input type="hidden" name="{{ \App\Services\RecordLock::FIELD }}" value="{{ $recordVersion }}">
                    <div class="cr-card-b cr-dl">
                        <label class="cr-f"><span class="k">First name</span><input class="cr-inp" name="first_name" value="{{ $keep('first_name', $child->first_name) }}" required maxlength="255"></label>
                        <label class="cr-f"><span class="k">Last name</span><input class="cr-inp" name="last_name" value="{{ $keep('last_name', $child->last_name) }}" required maxlength="255"></label>
                        <label class="cr-f"><span class="k">Goes by</span><input class="cr-inp" name="nickname" value="{{ $keep('nickname', $child->nickname) }}" placeholder="Leave blank if none" maxlength="60"><span class="cr-help">What the room calls them. Leave blank if none.</span></label>
                        <label class="cr-f"><span class="k">Date of birth</span><input class="cr-inp" type="date" name="birth_date" value="{{ $keep('birth_date', $birth?->toDateString()) }}"><span class="cr-help">Decides the room while it is automatic by age.</span></label>
                        <div class="cr-f"><span class="k">Girl or boy</span>
                            <div class="cr-seg" x-data="{ g: @js($keep('gender', $child->gender)) }" @cr-reset.window="g = @js($child->gender)">
                                @foreach(\App\Models\Child::GENDERS as $g)<button type="button" :class="g === @js($g) && 'on'" @click="g = (g === @js($g) ? '' : @js($g)); dirty = true">{{ $g }}</button>@endforeach
                                <input type="hidden" name="gender" :value="g || ''">
                            </div>
                        </div>
                        <label class="cr-f"><span class="k">How to recognise them</span><input class="cr-inp" name="description" value="{{ $keep('description', $child->description) }}" maxlength="255" placeholder="e.g. Curly dark hair, red glasses"><span class="cr-help">Helps a new teacher or a sub match face to name.</span></label>
                        <label class="cr-f full"><span class="k">Important note</span><textarea class="cr-inp" name="important_notes" rows="3" maxlength="2000">{{ $keep('important_notes', $child->important_notes) }}</textarea><span class="cr-help">Anything every adult in the room should know. Allergies go under Health.</span></label>
                    </div>
                    <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                </form>
            </section>

            {{-- ===== Schedule & enrollment ===== --}}
            <section class="cr-card" id="card-schedule" :class="card === 'schedule' && 'editing'" data-card="schedule" data-section="overview">
                <header class="cr-card-h">
                    <div><h2>Schedule &amp; enrollment</h2><p class="cr-sub">{{ $sub('schedule') }}</p></div>
                    <button type="button" class="btn sm" x-show="card !== 'schedule'" @click="openCard('schedule')">Edit</button>
                </header>
                {{-- Hours outside when the room or center is open, said for as long as it is true (second QA brief, Nov 2026). --}}
                @php($hoursOutside = \App\Models\Child::hoursOutsideOpening($child->drop_off_time, $child->pick_up_time, $child->classroom))
                @php($days = $child->scheduleDays() ?? [])
                <div class="cr-card-b" x-show="card !== 'schedule'">
                    <div class="cr-dl">
                        <div class="cr-f">
                            <span class="k">Room</span>
                            <span class="v"><b style="font-weight: 600;">{{ $child->classroom ?: 'No room yet' }}</b> <span class="pill {{ $override ? 'warn' : 'info' }}" style="font-size: 11.5px;">{{ $override ? 'Set by hand' : 'Automatic by age' }}</span></span>
                            {{-- The age against the room, by the one check (ClassroomAssignment::fit). --}}
                            @php($roomFit = $child->roomFit())
                            @if($roomFit['state'] === 'mismatch')<span class="cr-note cr-note-warn" data-age-warning>⚠ {{ $roomFit['text'] }}</span>@endif
                            @if($override)
                                <span class="cr-note">In this room from {{ $child->classroom_override_from?->format('M j, Y') ?? 'the start' }} · by age {{ $child->first_name }} would be in {{ $child->automaticClassroom() ?? 'no room' }}</span>
                            @elseif($nextMove)
                                <span class="cr-note">Moves to {{ $nextMove['room'] }} on {{ $nextMove['on']->format('M j, Y') }}</span>
                            @endif
                            <span class="cr-note">History: @forelse($roomEvents->reverse() as $event){{ $loop->first ? '' : ' → ' }}{{ $event->event === 'room' ? \Illuminate\Support\Str::after($event->from_status, '→ ') : ($event->event === 'status' ? ($firstRoom ?: '—') : \Illuminate\Support\Str::after($event->from_status, '· ')) }} from {{ $event->created_at->format('M j, Y') }}@empty{{ $child->classroom ?: '—' }}@endforelse{{ $plannedRoom ? ' → '.$plannedRoom : '' }}</span>
                            @if($isAdmin)
                                <span style="display: flex; gap: 6px; margin-top: 6px;">
                                    @if(! $override)
                                        <button type="button" class="btn sm" @click="roomForm = ! roomForm">Move to another room</button>
                                    @else
                                        <form method="POST" action="{{ route('children.room', $child) }}">@csrf<input type="hidden" name="automatic" value="1"><button type="submit" class="btn sm">Back to automatic</button></form>
                                    @endif
                                </span>
                            @endif
                        </div>
                        <div class="cr-f"><span class="k">First day</span><span class="v">{{ $child->enrolled_on?->format('M j, Y') ?? 'Not set' }}</span>@if($child->status !== 'Active')<span class="cr-note">{{ \App\Models\Child::statusLabel($child->status) }}</span>@endif</div>
                        <div class="cr-f"><span class="k">Days</span>@if($days)<span class="v">{{ $child->scheduleDaysLabel() }}</span>@else<button type="button" class="cr-add" @click="openCard('schedule')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">Drop-off</span>@if(filled($child->drop_off_time))<span class="v">{{ \App\Models\Child::timeLabel($child->drop_off_time) }}</span>@else<button type="button" class="cr-add" @click="openCard('schedule', 'drop_off_time')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">Pick-up</span>@if(filled($child->pick_up_time))<span class="v">{{ \App\Models\Child::timeLabel($child->pick_up_time) }}</span>@else<button type="button" class="cr-add" @click="openCard('schedule', 'pick_up_time')">+ Add</button>@endif
                            @if($hoursOutside)<span class="cr-note cr-note-warn" data-hours-outside>⚠ {{ $hoursOutside }}</span>@endif</div>
                        <div class="cr-f"><span class="k">Hours a week</span><span class="v">{{ $hours !== null ? rtrim(rtrim(number_format($hours, 1), '0'), '.').' h a week' : '—' }}</span></div>
                        <div class="cr-f"><span class="k">Agreed hours a week</span>@if($child->expected_hours_per_week !== null)<span class="v">{{ rtrim(rtrim(number_format((float) $child->expected_hours_per_week, 1), '0'), '.') }} h</span>@else<button type="button" class="cr-add" @click="openCard('schedule', 'expected_hours_per_week')">+ Add</button>@endif
                            {{-- Agreed against scheduled, more than 5 h apart (QA round 7, B-10). A note only. --}}
                            @if($hoursGap = $child->hoursGap())<span class="cr-note cr-note-warn" data-hours-gap>⚠ {{ $hoursGap }}</span>@endif</div>
                    </div>

                    @if($isAdmin)
                        <form method="POST" action="{{ route('children.room', $child) }}" x-show="roomForm" x-cloak class="panel" style="margin-top: 14px;" data-room-form>
                            @csrf
                            <b style="font-size: 13.5px;">Move {{ $child->first_name }} to another room</b>
                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px;">
                                {{-- Nothing chosen until somebody chooses (QA #38, 12 Nov 2026). The current room is listed, marked and not pickable. --}}
                                <label class="fld"><span class="lbl">Room</span><select class="inp" name="room" required data-room-picker><option value="" selected disabled>Choose a room…</option>@foreach(\App\Services\ClassroomAssignment::rooms() as $option)<option value="{{ $option }}" @disabled($option === $child->classroom)>{{ $option }}{{ $option === $child->classroom ? ' (current)' : '' }}</option>@endforeach</select></label>
                                <label class="fld"><span class="lbl">Starting</span><input class="inp" type="date" name="from" value="{{ today()->toDateString() }}"></label>
                                <label class="fld"><span class="lbl">Why (optional)</span><input class="inp" name="why" placeholder="e.g. Ready early, space in Toddler"></label>
                            </div>
                            <span style="font-size: 12.5px;" class="muted">By age {{ $child->first_name }} would stay in {{ $child->automaticClassroom() ?? 'no room' }}. A room you pick by hand stays until you switch back to automatic.</span>
                            <div style="display: flex; gap: 8px; justify-content: flex-end;"><button type="button" class="btn" @click="roomForm = false">Cancel</button><button type="submit" class="btn pri">Move</button></div>
                        </form>
                    @endif
                </div>

                <form method="POST" action="{{ route('children.overview', $child) }}" x-show="card === 'schedule'" x-cloak @input="dirty = true" @change="dirty = true" data-overview-form data-card-form="schedule">
                    @csrf @method('PUT')
                    <input type="hidden" name="_card" value="schedule">
                    @if($scheduleError)<p class="cr-card-err" role="alert" tabindex="-1" data-card-error>{{ $scheduleError }}</p>@endif
                    <input type="hidden" name="{{ \App\Services\RecordLock::FIELD }}" value="{{ $recordVersion }}">{{-- RecordLock: refuse a save from a page drawn before someone else's --}}
                    {{-- After a refused save the form comes back with what was typed, not the record's old values. --}}
                    @php($formDays = $errors->any() && is_array(old('schedule_days')) ? array_map('intval', array_filter(old('schedule_days'), fn ($d) => $d !== '' && $d !== null)) : $days)
                    <div class="cr-card-b cr-dl">
                        <div class="cr-f full"><span class="k">Days they attend</span><div><input type="hidden" name="schedule_days[]" value="">@foreach(\App\Models\Child::WEEKDAYS as $n => $name)<label class="d lg {{ in_array($n, $formDays, true) ? 'y' : 'n' }}" x-data="{ on: @js(in_array($n, $formDays, true)) }" :class="on ? 'y' : 'n'" style="cursor: pointer;"><input type="checkbox" name="schedule_days[]" value="{{ $n }}" x-model="on" style="display: none;">{{ $name[0] }}</label>@endforeach</div></div>
                        <label class="cr-f"><span class="k">Drop-off</span><input class="cr-inp" type="time" name="drop_off_time" value="{{ $keep('drop_off_time', \App\Models\Child::timeInputValue($child->drop_off_time)) }}"></label>
                        <label class="cr-f"><span class="k">Pick-up</span><input class="cr-inp" type="time" name="pick_up_time" value="{{ $keep('pick_up_time', \App\Models\Child::timeInputValue($child->pick_up_time)) }}"></label>
                        {{-- New hours outside opening need the director's tick to save (QA round 7, B-07). --}}
                        @if($hoursOutside || $errors->has(\App\Models\Child::CONFIRM_HOURS))
                            <div class="cr-f full" data-hours-confirm-row>
                                @if($errors->has(\App\Models\Child::CONFIRM_HOURS))<span class="cr-note cr-note-warn" data-hours-confirm-needed>⚠ {{ $errors->first(\App\Models\Child::CONFIRM_HOURS) }}</span>@endif
                                <label style="display: flex; align-items: center; gap: 8px; font-size: 13px;"><input type="checkbox" name="{{ \App\Models\Child::CONFIRM_HOURS }}" value="1" @checked(old(\App\Models\Child::CONFIRM_HOURS)) data-hours-confirm> Hours outside opening — agreed with the director</label>
                            </div>
                        @endif
                        <label class="cr-f"><span class="k">Hours a week (worked out)</span><input class="cr-inp" value="{{ $hours !== null ? rtrim(rtrim(number_format($hours, 1), '0'), '.') : '—' }}" disabled><span class="cr-help">From the days and times — nothing to keep in step.</span></label>
                        <label class="cr-f"><span class="k">Agreed hours a week</span><input class="cr-inp" type="number" step="0.5" min="0" max="168" name="expected_hours_per_week" value="{{ $keep('expected_hours_per_week', $child->expected_hours_per_week) }}"><span class="cr-help">What the parent signed up for, if it differs. Leave blank if not agreed.</span></label>
                    </div>
                    <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                </form>
            </section>

            {{-- ===== Pick-up & emergency contacts ===== --}}
            {{-- People are listed once; what each may do is ticked on their row, and
                 a person is edited inside their own row. Linking an existing person
                 (shared between siblings), unlink, call order and the cleared-to-
                 collect line all stay. --}}
            <section class="cr-card fam" id="card-family" data-card="family" data-section="family">
                <header class="cr-card-h">
                    <div><h2>Pick-up &amp; emergency contacts</h2><p class="cr-sub">{{ $sub('family') }}</p></div>
                    <button type="button" class="btn sm pri" @click="addPerson = ! addPerson" :aria-expanded="addPerson" aria-controls="fam-add">+ Add person</button>
                </header>
                <div class="cr-card-b" style="display: flex; flex-direction: column; gap: 12px;">
                    <div id="fam-add" x-show="addPerson" x-cloak class="fam-add" data-add-person>
                        <div class="fam-add-top">
                            <div class="fam-add-intro">
                                <h3>Add a person to {{ $child->first_name }}</h3>
                                <p>Search first — if they're already on file for a brother or sister, link the same person so their details are entered once.</p>
                            </div>
                            <label class="fam-field fam-rel">
                                <span class="fam-label fam-caps">Relationship to {{ $child->first_name }}</span>
                                <select class="fam-input" x-model="relationship">@foreach($relationships as $rel)<option>{{ $rel }}</option>@endforeach</select>
                            </label>
                        </div>
                        <div class="fam-ways">
                            <div class="fam-way" data-add-link>
                                <h4><span aria-hidden="true">①</span> Link someone already on file</h4>
                                <label class="fam-field">
                                    <span class="fam-label">Search by name or cell number</span>
                                    <span class="fam-search">
                                        <svg aria-hidden="true" viewBox="0 0 20 20" width="18" height="18"><circle cx="8.5" cy="8.5" r="5.75" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M13 13l4.5 4.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                        <input type="search" class="fam-input" placeholder="Name or cell number" x-model="query" @input.debounce.300ms="searchPeople()" autocomplete="off" x-ref="personSearch">
                                    </span>
                                </label>
                                <p class="fam-hint">Matches from {{ $child->first_name }}'s siblings appear here as you type.</p>
                                <div class="fam-hits" x-show="hits.length" x-cloak>
                                    <template x-for="hit in hits" :key="hit.id">
                                        <div class="fam-hit">
                                            <span class="fam-hit-who"><b x-text="hit.name"></b> · <span x-text="hit.cell || '—'"></span> <span class="fam-muted" x-text="hit.already_linked ? '· already on this record' : (hit.families.length ? '· ' + hit.families.join(', ') : '')"></span></span>
                                            <button type="button" class="fam-btn fam-btn-sm fam-btn-pri" x-show="! hit.already_linked" @click="linkPerson(hit.id)" :disabled="busy">Link</button>
                                        </div>
                                    </template>
                                </div>
                                <p class="fam-hint" x-show="query.length > 1 && ! searching && hits.length === 0" x-cloak>No one on file matches.</p>
                            </div>
                            <span class="fam-or" aria-hidden="true">or</span>
                            <div class="fam-way" data-add-new>
                                <h4><span aria-hidden="true">②</span> Not on file? Create a new person</h4>
                                <div class="fam-grid">
                                    <label class="fam-field"><span class="fam-label">Full name</span><input class="fam-input" placeholder="First and last name" x-model="newName" autocomplete="off"></label>
                                    <label class="fam-field"><span class="fam-label">Mobile</span><input type="tel" class="fam-input" placeholder="(716) 555-0134" inputmode="tel" x-model="newPhone" autocomplete="off"></label>
                                </div>
                                <div class="fam-way-foot"><button type="button" class="fam-btn fam-btn-pri" @click="match = null; createPerson()" :disabled="busy">+ Create and add to {{ $child->first_name }}</button></div>
                                {{-- Already on file (QA, 15 Dec 2026): nothing is saved until one of these is pressed. --}}
                                <div class="fam-match" role="alert" x-show="match" x-cloak data-person-match style="margin-top: 10px; padding: 12px 14px; border-radius: 12px; border: 1px solid #f5c37a; background: #fff8eb; color: #6b3d00; font-size: 13.5px;">
                                    <p style="margin: 0; font-weight: 700;" x-text="match && match.message"></p>
                                    <p style="margin: 4px 0 0;" x-show="match && match.match.children.length" x-text="match && (match.match.name + ' · ' + (match.match.cell || 'no mobile') + ' · on ' + match.match.children.join(', ') + '’s record')"></p>
                                    <div style="margin-top: 10px; display: flex; flex-wrap: wrap; gap: 8px;">
                                        <button type="button" class="fam-btn fam-btn-sm fam-btn-pri" x-show="match && ! match.match.already_linked" @click="linkMatch()" :disabled="busy" data-link-match x-text="match && ('Link ' + match.match.name + ' instead')"></button>
                                        <button type="button" class="fam-btn fam-btn-sm" x-show="match && match.can_create_anyway" @click="createAnyway()" :disabled="busy" data-create-anyway>Create a new person anyway</button>
                                        <button type="button" class="fam-btn fam-btn-sm" @click="match = null" data-match-cancel x-text="match && match.reason === 'cell' ? 'Use a different number' : 'Cancel'"></button>
                                    </div>
                                    <p style="margin: 8px 0 0; font-size: 12.5px;" x-show="match && ! match.match.already_linked">Linking adds them with no Pick-up and no Emergency — tick those in the table if they apply.</p>
                                </div>
                            </div>
                        </div>
                        <p class="fam-error" role="alert" x-show="error" x-cloak x-text="error"></p>
                    </div>

                    {{-- One parent a child uses the AngelNest app (24 Nov 2026): the App parent. See App\Services\AppParent. --}}
                    @php($app = \App\Services\AppParent::of($people))
                    @if($app['state'] === \App\Services\AppParent::PICK)
                        <p role="status" data-app-parent-pick style="margin: 0; padding: 10px 14px; border-radius: 12px; background: #ffe4e6; color: #be123c; font-size: 13.5px; font-weight: 600;">
                            Pick the app parent: {{ $app['eligible'] }} people have Texts and a mobile, and only one can use the {{ config('daycare.parent_app.name') }} app for {{ $child->first_name }}.@if($isAdmin) Press “Make app parent” on that row.@else Ask the director to choose.@endif
                        </p>
                    @endif

                    <div class="cr-ptable">
                        <table class="tbl people" data-people-table>
                            <thead><tr><th title="Who to phone first in an emergency">Call #</th><th>Person</th><th>Mobile</th><th>Guardian</th><th>Pick-up</th><th>Emergency</th><th>Pays</th><th>Texts</th><th title="The one parent who uses the {{ config('daycare.parent_app.name') }} app for {{ $child->first_name }}" data-app-col>App</th><th></th></tr></thead>
                            <tbody>
                                @forelse($people as $link)
                                    @php($person = $link->person)
                                    @php($restricted = filled($link->restriction))
                                    @php($tick = fn ($on) => $restricted ? '<span class="tick x">✕</span>' : ($on ? '<span class="tick y">✓</span>' : '<span class="tick n">—</span>'))
                                    @php($also = $person ? $person->links()->with('child:id,first_name,last_name')->where('child_id', '!=', $child->id)->get()->map(fn ($l) => $l->child?->first_name)->filter()->values() : collect())
                                    <tr data-person-row="{{ $person?->id }}" class="{{ $restricted ? 'cr-row-stop' : '' }}">
                                        <td>
                                            <span class="cr-call">
                                                <b class="cr-ord {{ $link->is_emergency && $link->priority === 1 ? 'first' : '' }}">{{ $link->is_emergency ? $link->priority : '—' }}</b>
                                                @if($link->is_emergency && $person)
                                                    <span class="cr-mv">
                                                        <form method="POST" action="{{ route('children.people.order', [$child, $person]) }}">@csrf<input type="hidden" name="direction" value="up"><button type="submit" class="mv" title="Call earlier" aria-label="Call {{ $person->name }} earlier">↑</button></form>
                                                        <form method="POST" action="{{ route('children.people.order', [$child, $person]) }}">@csrf<input type="hidden" name="direction" value="down"><button type="submit" class="mv" title="Call later" aria-label="Call {{ $person->name }} later">↓</button></form>
                                                    </span>
                                                @endif
                                            </span>
                                        </td>
                                        <td class="cr-person">
                                            <b>{{ $person?->name ?? 'Name not on file' }}</b>@if($app['link']?->id === $link->id) <span class="pill info" style="font-size: 11px; padding: 1px 8px; margin-left: 4px;" data-app-parent-tag>App parent</span>@endif
                                            <span class="cr-rel">{{ $link->relationship ?: 'Relationship not set' }}@if($also->isNotEmpty()) · also on {{ $also->join(', ', ' and ') }}'s record @endif</span>
                                            @if($restricted)<span class="cr-rel cr-rel-bad">{{ $link->restriction }}</span>
                                            @elseif($link->can_pickup && $person && blank($person->drivers_license))<span class="cr-rel cr-rel-warn" data-no-licence>No licence # yet</span>@endif
                                        </td>
                                        <td>@if(filled($person?->cell))<a href="tel:{{ $digits($person->cell) }}">{{ \App\Models\Person::displayPhone($person->cell) }}</a>@else —@endif</td>
                                        <td>{!! $tick($link->is_guardian) !!}</td>
                                        <td>{!! $tick($link->can_pickup) !!}</td>
                                        <td>{!! $tick($link->is_emergency) !!}</td>
                                        <td>{!! $tick($link->pays_fees) !!}</td>
                                        <td>{!! $tick($link->gets_texts) !!}</td>
                                        <td data-app-cell="{{ $person?->id }}" data-app-col>
                                            @if($app['link']?->id === $link->id)
                                                <span class="pill info" style="font-size: 11.5px;" title="{{ $app['state'] === \App\Services\AppParent::ONLY ? 'The only one with Texts ticked, so the app parent' : 'Picked as the app parent' }}" data-app-parent>App parent</span>
                                                {{-- Not joined yet: the code to join with, again (10 Dec 2026). --}}
                                                @if($isAdmin && $person && ! \App\Services\Messaging::onApp($person))
                                                    <button type="button" class="btn sm" style="margin-left: 4px;" :disabled="invite.busy" @click="inviteCode(@js(route('children.people.invite-code', [$child, $person])))" data-invite-code>Invite code</button>
                                                @endif
                                            @elseif($restricted)
                                                <span class="tick x">✕</span>
                                            @elseif($isAdmin && $person)
                                                {{-- Picks them and pops up their invite code (10 Dec 2026). The form is the fallback without script. --}}
                                                <form method="POST" action="{{ route('children.people.app-parent', [$child, $person]) }}" style="display: inline;" @submit.prevent="makeAppParent(@js(route('children.people.invite-code', [$child, $person])), @js($person->name), @js($app['link']?->person?->name), @js(\App\Services\Messaging::onApp($app['link']?->person)))">@csrf
                                                    <button type="submit" class="btn sm" :disabled="invite.busy" title="{{ $link->gets_texts ? '' : 'Also ticks Texts — the sign-in code comes by text. ' }}Only one parent uses the app for {{ $child->first_name }}" data-make-app-parent>Make app parent</button>
                                                </form>
                                            @else
                                                <span class="tick n">—</span>
                                            @endif
                                        </td>
                                        <td style="text-align: right; white-space: nowrap;">
                                            <button type="button" class="btn sm" @click="openPerson({{ (int) $person?->id }})" :aria-expanded="(personEdit === {{ (int) $person?->id }}).toString()">Edit</button>
                                        </td>
                                    </tr>
                                    <tr x-show="personEdit === {{ (int) $person?->id }}" x-cloak>
                                        <td colspan="10" style="white-space: normal;" class="cr-pedit">
                                            <form method="POST" action="{{ route('children.people.flags', [$child, $person]) }}" class="cr-pform" data-person-flags="{{ $person?->id }}">
                                                @csrf
                                                <input type="hidden" name="_person" value="{{ $person?->id }}">
                                                @if((int) old('_person') === (int) $person?->id && $errors->hasAny(['name', 'cell', 'drivers_license']))
                                                    <p class="full" role="alert" style="margin: 0; color: #be123c; font-size: 13px; font-weight: 600;">{{ $errors->first('name') ?: ($errors->first('cell') ?: $errors->first('drivers_license')) }}</p>
                                                @endif
                                                {{-- The person's own name, mobile and licence (QA #29): every child they are on reads the change. --}}
                                                <label><span>Full name</span><input class="cr-inp" name="name" value="{{ old('name', $person?->name) }}" required maxlength="255" autocomplete="off"></label>
                                                <label><span>Mobile</span><input class="cr-inp" type="tel" inputmode="tel" name="cell" value="{{ old('cell', \App\Models\Person::displayPhone($person?->cell)) }}" placeholder="(716) 555-0134" maxlength="40" autocomplete="off"></label>
                                                <label><span>Driver's licence #</span><input class="cr-inp" name="drivers_license" value="{{ old('drivers_license', $person?->drivers_license) }}" maxlength="40" autocomplete="off" data-licence-input><span class="cr-help">Checked at the door when they collect.</span></label>
                                                {{-- A blank first choice: a relationship nobody set is not silently saved as the first in the list. --}}
                                                <label><span>Relationship</span><select class="cr-inp" name="relationship"><option value="">Choose…</option>@foreach(collect($relationships)->when(filled($link->relationship) && ! in_array($link->relationship, $relationships, true), fn ($list) => $list->push($link->relationship)) as $rel)<option @selected($link->relationship === $rel)>{{ $rel }}</option>@endforeach</select></label>
                                                @if(($person?->links_count ?? $person?->links()->count()) > 1)
                                                    <p class="full cr-help" style="margin: 0;">{{ $person->name }} is on {{ $person->links()->count() }} children's records; a new name, mobile or licence shows on all of them.</p>
                                                @endif
                                                <div class="full cr-togs">
                                                    @foreach(['is_guardian' => 'Guardian', 'can_pickup' => 'Pick-up', 'is_emergency' => 'Emergency', 'pays_fees' => 'Pays the fees', 'gets_texts' => 'Gets texts'] as $field => $label)
                                                        <label class="cr-tog"><input type="hidden" name="{{ $field }}" value="0"><input type="checkbox" name="{{ $field }}" value="1" @checked($link->{$field})> {{ $label }}</label>
                                                    @endforeach
                                                </div>
                                                <p class="full cr-help" style="margin: -4px 0 0;">Gets texts is ticked for a guardian with a mobile when they are added. Untick it for anyone who has not agreed to texts from the center; replying STOP to a text also stops them.</p>
                                                <label class="full"><span>Restriction (court order etc.)</span><input class="cr-inp" name="restriction" value="{{ $link->restriction }}" placeholder="Leave blank if none"></label>
                                                {{-- Unlink lives with the rest of what is done to this person, out of the table's way. --}}
                                                <div class="full" style="display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap;"><button type="button" class="btn sm" style="color: #be123c; margin-right: auto;" @click="unlinkPerson({{ (int) $person?->id }}, @js($person?->name))" title="Remove from {{ $child->first_name }}'s record (the person stays on file)" data-unlink>Unlink from {{ $child->first_name }}</button><button type="button" class="btn sm" @click="personEdit = null">Cancel</button><button type="submit" class="btn sm pri">Save</button></div>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="10" class="fam-empty"><b>Nobody is on {{ $child->first_name }}'s record yet</b><span>Add a parent or guardian, then tick what each person may do.</span></td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    {{-- Said in words, for the person at the door: who may collect, and who must not. A restriction beats the tick. --}}
                    @php($cleared = $people->filter(fn ($link) => $link->allowsPickup()))
                    <p class="cr-cleared" data-pickup-summary>
                        <span>Cleared to collect:
                            @if($cleared->isNotEmpty())<b>{{ $cleared->map(fn ($link) => $link->person?->name)->filter()->join(', ') }}</b>@else<b style="color: #9a5b06;">Nobody cleared yet</b> <span class="faint">— Nobody is cleared to collect this child.</span>@endif
                        </span>
                        @if($barred->isNotEmpty())
                            <span class="cr-bad">Not allowed: <b>{{ $barred->map(fn ($link) => $link->person?->name)->filter()->join(', ') }}</b> <span class="fam-barred" style="display: none;">Must not collect: {{ $barred->map(fn ($link) => $link->person?->name.' — '.$link->restriction)->join(' · ') }}</span></span>
                        @endif
                    </p>
                </div>
            </section>

            {{-- ===== Household & background ===== --}}
            <section class="cr-card" id="card-household" :class="card === 'household' && 'editing'" data-card="household" data-section="household">
                <header class="cr-card-h">
                    <div><h2>Household &amp; background</h2><p class="cr-sub">{{ $sub('household') }}</p></div>
                    <button type="button" class="btn sm" x-show="card !== 'household'" @click="openCard('household')">Edit</button>
                </header>
                <div class="cr-card-b" x-show="card !== 'household'">
                    <div class="cr-dl">
                        <div class="cr-f"><span class="k">Home address</span>@if($homeAddress)<span class="v">{{ $homeAddress }}</span>@else<button type="button" class="cr-add" @click="openCard('household', 'address')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">Home phone</span>@if(filled($child->telephone))<span class="v">{{ \App\Models\Person::displayPhone($child->telephone) ?? $child->telephone }}</span>@else<button type="button" class="cr-add" @click="openCard('household', 'telephone')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">Parents' status</span>@if(filled($child->parents_status))<span class="v">{{ $child->parents_status }}</span>@else<button type="button" class="cr-add" @click="openCard('household', 'parents_status')">+ Add</button>@endif</div>
                        <div class="cr-f full"><span class="k">Custody arrangements</span>@if(filled($child->custody_note))<span class="v">{{ $child->custody_note }}</span>@else<button type="button" class="cr-add" @click="openCard('household', 'custody_note')">+ Add</button>@endif</div>
                        <div class="cr-f full"><span class="k">Siblings</span>
                            @if($siblings->isNotEmpty())
                                <span class="v" data-siblings>@foreach($siblings as $sib)<a href="{{ route('children.show', $sib) }}">{{ $sib->displayName() }}</a>{{ $sib->ageInWords() ? ' · '.$sib->ageInWords() : '' }}{{ $sib->classroom ? ' · '.$sib->classroom : '' }}@if(! $loop->last)<br>@endif @endforeach</span>
                                <span class="cr-note">Found from the parents and carers they share</span>
                            @else
                                <span class="v faint">None on file — siblings show here when they share a parent or carer</span>
                            @endif
                        </div>
                    </div>
                </div>
                <form method="POST" action="{{ route('children.card', [$child, 'household']) }}" x-show="card === 'household'" x-cloak @input="dirty = true" @change="dirty = true" data-card-form="household">
                    @csrf @method('PUT')
                    <input type="hidden" name="_card" value="household">
                    <input type="hidden" name="{{ \App\Services\RecordLock::FIELD }}" value="{{ $recordVersion }}">
                    <div class="cr-card-b cr-dl">
                        <label class="cr-f full"><span class="k">Street address</span><input class="cr-inp" name="address" value="{{ $keep('address', $child->address) }}" maxlength="255" autocomplete="off"></label>
                        <label class="cr-f"><span class="k">City</span><input class="cr-inp" name="city" value="{{ $keep('city', $child->city) }}" maxlength="255"></label>
                        <label class="cr-f"><span class="k">State</span><select class="cr-inp" name="state"><option value="">—</option>@foreach(\App\Models\Child::STATES as $code => $name)<option value="{{ $code }}" @selected($keep('state', $child->state) === $code)>{{ $name }}</option>@endforeach</select></label>
                        <label class="cr-f"><span class="k">ZIP</span><input class="cr-inp" name="zip" value="{{ $keep('zip', $child->zip) }}" maxlength="20" inputmode="numeric"></label>
                        <label class="cr-f"><span class="k">Home phone</span><input class="cr-inp" type="tel" name="telephone" value="{{ $keep('telephone', $child->telephone) }}" maxlength="40"></label>
                        <label class="cr-f"><span class="k">Parents' status</span><input class="cr-inp" name="parents_status" list="cr-parents-status" value="{{ $keep('parents_status', $child->parents_status) }}" maxlength="255"><datalist id="cr-parents-status">@foreach(\App\Models\Child::PARENTS_STATUSES as $s)<option value="{{ $s }}">@endforeach</datalist></label>
                        <label class="cr-f full"><span class="k">Custody arrangements</span><input class="cr-inp" name="custody_note" value="{{ $keep('custody_note', $child->custody_note) }}" maxlength="160" placeholder="e.g. Shared — both parents may collect"><span class="cr-help">A court order that stops someone collecting goes on that person's row, under Pick-up &amp; contacts.</span></label>
                    </div>
                    <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                </form>
            </section>

            {{-- ===== Health ===== --}}
            <section class="cr-card" id="card-health" :class="card === 'health' && 'editing'" data-card="health" data-section="health">
                <header class="cr-card-h">
                    <div><h2>Health</h2><p class="cr-sub">{{ $sub('health') }} · every alert is its own entry</p></div>
                    <span style="display: flex; gap: 6px;"><button type="button" class="btn sm" @click="alertForm = ! alertForm">+ Add alert</button><button type="button" class="btn sm" x-show="card !== 'health'" @click="openCard('health')">Edit</button></span>
                </header>
                <div class="cr-card-b" style="display: flex; flex-direction: column; gap: 12px;">
                    <form method="POST" action="{{ route('children.alerts.store', $child) }}" x-show="alertForm" x-cloak class="panel" data-alert-form>
                        @csrf
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px;">
                            {{-- No kind until one is picked (QA #37, 12 Nov 2026). The server refuses a blank (ALERT_TYPES). --}}
                            <label class="fld"><span class="lbl">Type</span><select class="inp" name="type" required data-alert-type><option value="" selected disabled>Choose…</option>@foreach(\App\Models\Child::ALERT_TYPES as $key => $type)<option value="{{ $key }}">{{ $type['label'] }}</option>@endforeach</select></label>
                            <label class="fld"><span class="lbl">What</span><input class="inp" name="text" required placeholder="e.g. Milk protein (dairy)"></label>
                            <label class="fld"><span class="lbl">Severity</span><select class="inp" name="severity"><option value="">—</option><option value="mild">Mild</option><option value="moderate">Moderate</option><option value="severe">Severe</option></select></label>
                            <label class="fld"><span class="lbl">Care plan signed</span><input class="inp" type="date" name="plan_on"></label>
                            <label class="fld" style="grid-column: 1 / -1;"><span class="lbl">Reaction</span><input class="inp" name="reaction" placeholder="e.g. hives, vomiting"></label>
                            <label class="fld" style="grid-column: 1 / -1;"><span class="lbl">What to do</span><input class="inp" name="action" placeholder="e.g. oat milk only; call parent; antihistamine per plan"></label>
                        </div>
                        <div style="display: flex; gap: 8px; justify-content: flex-end;"><button type="button" class="btn" @click="alertForm = false">Cancel</button><button type="submit" class="btn pri">Add alert</button></div>
                    </form>

                    <div style="display: flex; flex-direction: column; gap: 8px;">
                        @forelse($alerts as $i => $alert)
                            <div x-data="{ editAlert: false }" style="display: flex; flex-direction: column; gap: 8px;">
                            <div style="display: flex; gap: 12px; padding: 12px 14px; border-radius: 12px; background: {{ $alert['type'] === 'court' || $alert['severity'] === 'severe' ? '#fff7f8' : '#f7f9fd' }}; border: 1px solid {{ $alert['type'] === 'court' || $alert['severity'] === 'severe' ? '#fbc4cc' : '#e7e9f0' }}; align-items: flex-start;" class="dark:!bg-slate-800/60" data-alert="{{ $i }}">
                                <x-child-alert :alert="array_merge($alert, ['text' => $alert['label']])" :label="false" style="flex: none;" />
                                <div style="flex: 1; display: flex; flex-direction: column; gap: 3px; font-size: 13.5px;">
                                    <b>{{ $alert['text'] }}</b>
                                    @if($alert['reaction'] || $alert['action'])<span class="muted">{{ $alert['reaction'] ? 'Reaction: '.$alert['reaction'].'. ' : '' }}{{ $alert['action'] ? 'Do: '.$alert['action'] : '' }}</span>@endif
                                    <span style="font-size: 12px;" class="faint">@if($alert['plan_on'])Care plan signed {{ \Illuminate\Support\Carbon::parse($alert['plan_on'])->format('M j, Y') }} · @endif shown on the roll, check-in and the <a href="{{ route('kitchen.index') }}">kitchen list</a></span>
                                </div>
                                {{-- Each alert is edited in place (QA E2); both post the alert's fingerprint (QA E4). --}}
                                <button type="button" class="btn sm" @click="editAlert = ! editAlert">Edit</button>
                                @if($isAdmin)<form method="POST" action="{{ route('children.alerts.destroy', [$child, $alert['index']]) }}" onsubmit="return confirm('Remove this alert?')">@csrf @method('DELETE')<input type="hidden" name="key" value="{{ $alert['key'] }}"><button type="submit" class="btn sm">Remove</button></form>@endif
                            </div>
                            <form method="POST" action="{{ route('children.alerts.update', [$child, $alert['index']]) }}" x-show="editAlert" x-cloak class="panel" data-alert-edit="{{ $i }}">
                                @csrf @method('PUT')
                                <input type="hidden" name="key" value="{{ $alert['key'] }}">
                                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px;">
                                    <label class="fld"><span class="lbl">Type</span><select class="inp" name="type" required>@foreach(\App\Models\Child::ALERT_TYPES as $key => $type)<option value="{{ $key }}" @selected($alert['type'] === $key)>{{ $type['label'] }}</option>@endforeach</select></label>
                                    <label class="fld"><span class="lbl">What</span><input class="inp" name="text" required value="{{ $alert['text'] }}"></label>
                                    <label class="fld"><span class="lbl">Severity</span><select class="inp" name="severity"><option value="">—</option>@foreach(['mild' => 'Mild', 'moderate' => 'Moderate', 'severe' => 'Severe'] as $value => $label)<option value="{{ $value }}" @selected($alert['severity'] === $value)>{{ $label }}</option>@endforeach</select></label>
                                    <label class="fld"><span class="lbl">Care plan signed</span><input class="inp" type="date" name="plan_on" value="{{ $alert['plan_on'] }}"></label>
                                    <label class="fld" style="grid-column: 1 / -1;"><span class="lbl">Reaction</span><input class="inp" name="reaction" value="{{ $alert['reaction'] }}"></label>
                                    <label class="fld" style="grid-column: 1 / -1;"><span class="lbl">What to do</span><input class="inp" name="action" value="{{ $alert['action'] }}"></label>
                                </div>
                                <div style="display: flex; gap: 8px; justify-content: flex-end;"><button type="button" class="btn" @click="editAlert = false">Cancel</button><button type="submit" class="btn pri">Save alert</button></div>
                            </form>
                            </div>
                        @empty
                            <span style="font-size: 13px;" class="faint">No alerts on file.</span>
                        @endforelse
                    </div>

                    <div class="cr-dl" x-show="card !== 'health'">
                        <div class="cr-f"><span class="k">Doctor</span>@if(filled($child->health('doctor')))<span class="v">{{ $child->health('doctor') }}</span>@else<button type="button" class="cr-add" @click="openCard('health', 'doctor')">+ Add</button>@endif</div>
                        <div class="cr-f"><span class="k">Immunizations</span>
                            <span class="v">@if($child->immunizationsDue())<span class="pill warn">{{ $child->health('immunizations_due') ? 'Due' : 'Not on file' }}</span>@else<span class="pill ok">Up to date</span>@endif</span>
                            @if($child->health('immunizations_due'))@php($immDue = \Illuminate\Support\Carbon::parse($child->health('immunizations_due')))@if($immDue->lt(today()))<span class="cr-note cr-note-bad">overdue since {{ $immDue->format('M j, Y') }}</span>@else<span class="cr-note">next due {{ $immDue->format('M j, Y') }}</span>@endif @endif
                        </div>
                        <div class="cr-f"><span class="k">Medical statement</span>
                            <span class="v">@if($medical)@php($medicalExpired = $medical->status()[1] === 'bad')<span class="pill {{ $medical->status()[1] }}">{{ $medicalExpired ? 'Expired' : 'On file' }}</span>@else<span class="pill miss">Missing</span>@endif</span>
                            @if($medical)<span class="cr-note">signed {{ $medical->signed_on?->format('M j, Y') }}{{ $medical->expires_on ? ($medical->status()[1] === 'bad' ? ' · expired ' : ' · renews ').$medical->expires_on->format('M j, Y') : '' }}</span>@endif
                        </div>
                        <div class="cr-f"><span class="k">Medication</span><span class="v">{{ $child->health('medication') ?: 'None given at the center' }}</span></div>
                    </div>
                </div>

                <form method="POST" action="{{ route('children.health', $child) }}" x-show="card === 'health'" x-cloak @input="dirty = true" @change="dirty = true" data-health-form data-card-form="health">
                    @csrf @method('PUT')
                    <input type="hidden" name="_card" value="health">
                    <div class="cr-card-b cr-dl" style="padding-top: 0;">
                        <label class="cr-f"><span class="k">Doctor</span><input class="cr-inp" name="doctor" value="{{ $keep('doctor', $child->health('doctor')) }}" placeholder="Dr. Name · Practice · phone"></label>
                        <label class="cr-f"><span class="k">Immunizations next due</span><input class="cr-inp" type="date" name="immunizations_due" value="{{ $keep('immunizations_due', $child->health('immunizations_due')) }}"><span class="cr-help">The date on the immunization record for the next shot.</span></label>
                        <label class="cr-f"><span class="k">Medication</span><input class="cr-inp" name="medication" value="{{ $keep('medication', $child->health('medication')) }}" placeholder="None given at the center"></label>
                    </div>
                    <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                </form>
            </section>

            {{-- ===== Permissions ===== --}}
            {{-- What the family signed on the packet: allowed, not allowed, or not
                 asked yet — with the date signed and, for anything on the skin, the brand. --}}
            @php($permRows = $child->permissionList())
            <section class="cr-card" id="card-permissions" :class="card === 'permissions' && 'editing'" data-card="permissions" data-section="permissions">
                <header class="cr-card-h">
                    <div><h2>Permissions</h2><p class="cr-sub">{{ $sub('permissions') }}</p></div>
                    <button type="button" class="btn sm" x-show="card !== 'permissions'" @click="openCard('permissions')">Edit</button>
                </header>
                <div class="cr-card-b" x-show="card !== 'permissions'" style="padding-top: 6px; padding-bottom: 6px;">
                    @foreach($permRows as $perm)
                        <div class="cr-perm" data-permission="{{ $perm['key'] }}">
                            <div><div class="cr-perm-t">{{ $perm['label'] }}</div>@if($perm['detail'])<div class="cr-perm-d">{{ in_array($perm['key'], \App\Models\Child::PERMISSIONS_WITH_BRAND, true) ? 'Brand: ' : '' }}{{ $perm['detail'] }}</div>@endif</div>
                            <div>@if($perm['answer'] === 'yes')<span class="pill ok">✓ Allowed</span>@elseif($perm['answer'] === 'no')<span class="pill bad">✕ Not allowed</span>@else<span class="pill warn">Not asked yet</span>@endif</div>
                            <div class="cr-perm-d">{{ $perm['signed_on'] ? 'Signed '.\Illuminate\Support\Carbon::parse($perm['signed_on'])->format('M j, Y') : '' }}</div>
                        </div>
                    @endforeach
                </div>
                <form method="POST" action="{{ route('children.card', [$child, 'permissions']) }}" x-show="card === 'permissions'" x-cloak @input="dirty = true" @change="dirty = true" data-card-form="permissions">
                    @csrf @method('PUT')
                    <input type="hidden" name="_card" value="permissions">
                    <input type="hidden" name="{{ \App\Services\RecordLock::FIELD }}" value="{{ $recordVersion }}">
                    <div class="cr-card-b" style="padding-top: 6px; padding-bottom: 6px;">
                        <p class="cr-help" style="margin: 4px 0 6px;">Press the chosen answer again to set it back to “Not asked yet”.</p>
                        @foreach($permRows as $perm)
                            @php($k = $perm['key'])
                            @php($answer = $keep("permissions.$k.answer", $perm['answer']))
                            <div class="cr-perm cr-perm-e">
                                <div class="cr-perm-t">{{ $perm['label'] }}</div>
                                <div class="cr-seg" x-data="{ a: @js($answer) }" @cr-reset.window="a = @js($perm['answer'])" role="group" aria-label="{{ $perm['label'] }}">
                                    <button type="button" :class="a === 'yes' && 'on'" :aria-pressed="(a === 'yes').toString()" @click="a = a === 'yes' ? '' : 'yes'; dirty = true">Allowed</button>
                                    <button type="button" :class="a === 'no' && 'on'" :aria-pressed="(a === 'no').toString()" @click="a = a === 'no' ? '' : 'no'; dirty = true">Not allowed</button>
                                    <input type="hidden" name="permissions[{{ $k }}][answer]" :value="a || ''" value="{{ $answer }}">
                                </div>
                                <div class="cr-date"><input class="cr-inp" type="date" name="permissions[{{ $k }}][signed_on]" value="{{ $keep("permissions.$k.signed_on", $perm['signed_on']) }}" max="{{ today()->toDateString() }}" aria-label="{{ $perm['label'] }}: signed on"></div>
                                <input class="cr-inp" name="permissions[{{ $k }}][detail]" value="{{ $keep("permissions.$k.detail", $perm['detail']) }}" maxlength="120" placeholder="{{ in_array($k, \App\Models\Child::PERMISSIONS_WITH_BRAND, true) ? 'Brand' : 'Note (optional)' }}" aria-label="{{ $perm['label'] }}: {{ in_array($k, \App\Models\Child::PERMISSIONS_WITH_BRAND, true) ? 'brand' : 'note' }}">
                            </div>
                        @endforeach
                    </div>
                    <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                </form>
            </section>

            {{-- ===== About the child ===== --}}
            {{-- The family questionnaire from the packet, for the teachers in the room. --}}
            @php($aboutSaved = is_array($child->about) ? $child->about : [])
            @php($aboutChoice = collect(\App\Models\Child::aboutQuestions())->filter(fn ($q) => isset($q['options']))->map(fn ($q, $key) => $keep("about.$key", $aboutSaved[$key] ?? null))->all())
            <section class="cr-card" id="card-about" :class="card === 'about' && 'editing'" data-card="about" data-section="about">
                <header class="cr-card-h">
                    <div><h2>About the child</h2><p class="cr-sub">From the family questionnaire. Teachers in the room can read this.</p></div>
                    <button type="button" class="btn sm" x-show="card !== 'about'" @click="openCard('about')">Edit</button>
                </header>
                <div class="cr-card-b" x-show="card !== 'about'">
                    @foreach(\App\Models\Child::ABOUT as $group => $questions)
                        <div class="cr-group" data-about-group="{{ $group }}">
                            <h3 class="cr-group-t">{{ $group }}</h3>
                            <div class="cr-dl">
                                @foreach($questions as $key => $q)
                                    @continue(isset($q['when']) && $child->about($q['when']) !== 'Yes')
                                    <div class="cr-f{{ ($q['full'] ?? false) ? ' full' : '' }}" data-about="{{ $key }}"><span class="k">{{ $q['label'] }}</span>@if($child->about($key) !== null)<span class="v">{{ $child->about($key) }}</span>@else<button type="button" class="cr-add" @click="openCard('about', 'about[{{ $key }}]')">+ Add</button>@endif</div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
                <form method="POST" action="{{ route('children.card', [$child, 'about']) }}" x-show="card === 'about'" x-cloak @input="dirty = true" @change="dirty = true" data-card-form="about">
                    @csrf @method('PUT')
                    <input type="hidden" name="_card" value="about">
                    <input type="hidden" name="{{ \App\Services\RecordLock::FIELD }}" value="{{ $recordVersion }}">
                    <div class="cr-card-b" x-data="{ ans: @js($aboutChoice) }" @cr-reset.window="ans = @js(collect($aboutChoice)->map(fn ($v, $k) => $aboutSaved[$k] ?? null)->all())">
                        @foreach(\App\Models\Child::ABOUT as $group => $questions)
                            <div class="cr-group">
                                <h3 class="cr-group-t">{{ $group }}</h3>
                                <div class="cr-dl">
                                    @foreach($questions as $key => $q)
                                        @if(isset($q['options']))
                                            <div class="cr-f{{ ($q['full'] ?? false) ? ' full' : '' }}"><span class="k">{{ $q['label'] }}</span>
                                                <div class="cr-seg" role="group" aria-label="{{ $q['label'] }}">
                                                    @foreach($q['options'] as $option)<button type="button" :class="ans[@js($key)] === @js($option) && 'on'" :aria-pressed="(ans[@js($key)] === @js($option)).toString()" @click="ans[@js($key)] = ans[@js($key)] === @js($option) ? null : @js($option); dirty = true">{{ $option }}</button>@endforeach
                                                    <input type="hidden" name="about[{{ $key }}]" :value="ans[@js($key)] || ''" value="{{ $aboutChoice[$key] }}">
                                                </div>
                                            </div>
                                        @else
                                            <label class="cr-f{{ ($q['full'] ?? false) ? ' full' : '' }}" @if(isset($q['when'])) x-show="ans[@js($q['when'])] === 'Yes'" @endif><span class="k">{{ $q['label'] }}</span>
                                                @if($q['long'] ?? false)
                                                    <textarea class="cr-inp" name="about[{{ $key }}]" rows="2" maxlength="2000">{{ $keep("about.$key", $aboutSaved[$key] ?? null) }}</textarea>
                                                @else
                                                    <input class="cr-inp" name="about[{{ $key }}]" value="{{ $keep("about.$key", $aboutSaved[$key] ?? null) }}" maxlength="500">
                                                @endif
                                                @if($key === 'dietary')<span class="cr-help">An allergy goes under Health as an alert, so the kitchen and the roll see it.</span>@endif
                                            </label>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                </form>
            </section>

            {{-- ===== Billing & subsidy ===== --}}
            {{-- Who pays and how much, and the family billing account brothers and
                 sisters share. The office's: a teacher reads who pays and the DSS
                 numbers, not the money or the account. "Open account" shows the
                 ledger: Monday charges and the payments the office records. --}}
            @php($payType = $child->payType())
            @php($account = $isAdmin ? $child->billingAccount : null)
            @php($payers = $people->filter(fn ($link) => $link->pays_fees && blank($link->restriction))->map(fn ($link) => $link->person?->name)->filter())
            <section class="cr-card" id="card-billing" :class="card === 'billing' && 'editing'" data-card="billing" data-section="billing" x-data="{ accountForm: @js((bool) old('_account')) }">
                <header class="cr-card-h">
                    <div><h2>Billing &amp; subsidy</h2><p class="cr-sub">{{ $sub('billing') }}</p></div>
                    @if($isAdmin)<button type="button" class="btn sm" x-show="card !== 'billing'" @click="openCard('billing')">Edit</button>@endif
                </header>
                <div class="cr-card-b" style="display: flex; flex-direction: column; gap: 16px;">
                    @if($isAdmin)
                        <div class="cr-acct" data-billing-account>
                            @if($account)
                                @php($onAccount = $account->children()->where('id', '!=', $child->id)->orderBy('first_name')->get())
                                <div class="cr-acct-no"><span>Billing account</span><b>{{ $account->number }}</b></div>
                                <div class="cr-acct-who">
                                    <b>{{ $account->label() }}</b>
                                    @php($accountPayers = $account->payers())
                                    <span>Pays: {{ $accountPayers->isNotEmpty() ? $accountPayers->join(', ') : 'nobody ticked “Pays” yet' }}</span>
                                    @if($onAccount->isNotEmpty())<span>Also on this account: @foreach($onAccount as $other)<a href="{{ route('children.show', $other) }}">{{ $other->displayName() }}</a>{{ $other->classroom ? ' · '.$other->classroom : '' }}{{ $loop->last ? '' : ', ' }}@endforeach</span>@endif
                                </div>
                                @php($accountBalance = $account->balance())
                                <div class="cr-acct-act">
                                    <span class="cr-bal {{ $accountBalance > 0 ? 'owed' : 'paid' }}" data-account-balance>{{ $accountBalance > 0 ? \App\Models\Child::money($accountBalance).' owed' : ($accountBalance < 0 ? \App\Models\Child::money(-$accountBalance).' credit' : 'Paid up') }}</span>
                                    <button type="button" class="btn sm pri" @click="sheet = true" data-open-account>Open account</button>
                                    <button type="button" class="cr-add" @click="accountForm = ! accountForm" :aria-expanded="accountForm.toString()">Change</button>
                                </div>
                            @else
                                <div class="cr-acct-no"><span>Billing account</span><b class="none">None yet</b></div>
                                <div class="cr-acct-who"><span>Brothers and sisters share one account, so the family is billed once.</span></div>
                                <div class="cr-acct-act"><button type="button" class="btn sm pri" @click="accountForm = ! accountForm">Set up account</button></div>
                            @endif
                        </div>

                        {{-- Join a brother's or sister's account, one by its number, or open a new one. --}}
                        @php($siblingAccounts = \App\Models\BillingAccount::whereIn('id', $siblings->pluck('billing_account_id')->filter())->where('id', '!=', $child->billing_account_id)->get())
                        {{-- The account picker (9 Dec 2026): a brother's or sister's account
                             first, then any account by its number, then a new one on the
                             next number. --}}
                        @php($nextNumber = \App\Models\BillingAccount::nextNumber())
                        <div class="msg-back" x-show="accountForm" x-cloak @click.self="accountForm = false" @keydown.escape.window="accountForm = false" data-account-form>
                            <div class="msg-box ch-card cr-pick" role="dialog" aria-modal="true" aria-labelledby="pick-title">
                                <header class="cr-pick-h">
                                    <div><h2 id="pick-title">Billing account for {{ $child->first_name }}</h2><p>Brothers and sisters share one account.</p></div>
                                    <button type="button" class="btn sm" @click="accountForm = false" data-account-form-close>Close</button>
                                </header>
                                <div class="cr-pick-b">
                                    @if($siblingAccounts->isNotEmpty())
                                        <section>
                                            <h3>Suggested</h3>
                                            @foreach($siblingAccounts as $sibAccount)
                                                <form method="POST" action="{{ route('children.billing-account', $child) }}" class="cr-pick-s" data-suggested-account="{{ $sibAccount->number }}">@csrf<input type="hidden" name="action" value="join"><input type="hidden" name="number" value="{{ $sibAccount->number }}">
                                                    <div><b>{{ $sibAccount->number }}</b> · {{ $sibAccount->label() }}<small>{{ $sibAccount->suggestionLine() }}</small></div>
                                                    <button type="submit" class="btn sm pri">Use this account</button>
                                                </form>
                                            @endforeach
                                        </section>
                                    @endif
                                    <section>
                                        <h3>{{ $siblingAccounts->isNotEmpty() ? 'Or find by number' : 'Find by number' }}</h3>
                                        <form method="POST" action="{{ route('children.billing-account', $child) }}" class="cr-pick-find" x-data="{ n: @js((string) old('number')) }">@csrf<input type="hidden" name="action" value="join">
                                            <input class="inp" name="number" x-model="n" inputmode="numeric" maxlength="12" placeholder="e.g. {{ $siblingAccounts->first()?->number ?? \App\Models\BillingAccount::FIRST_NUMBER }}" aria-label="Account number" autocomplete="off" data-account-number>
                                            <button type="submit" class="btn sm pri" x-show="n.trim() !== ''" x-cloak>Use <span x-text="n.trim()"></span></button>
                                        </form>
                                        @error('number')<p class="cr-pick-err" role="alert">{{ $message }}</p>@enderror
                                    </section>
                                </div>
                                <footer class="cr-pick-f">
                                    <form method="POST" action="{{ route('children.billing-account', $child) }}">@csrf<input type="hidden" name="action" value="new">
                                        <span>New family? The next number is <b>{{ $nextNumber }}</b>.</span>
                                        <button type="submit" class="btn sm" data-create-account>Create account {{ $nextNumber }}</button>
                                    </form>
                                    @if($account)<form method="POST" action="{{ route('children.billing-account', $child) }}" onsubmit="return confirm(@js('Take '.$child->first_name.' off account '.$account->number.'?'))">@csrf<input type="hidden" name="action" value="leave"><button type="submit" class="cr-pick-leave">Take {{ $child->first_name }} off {{ $account->number }}</button></form>@endif
                                </footer>
                            </div>
                        </div>
                    @endif

                    <div x-show="card !== 'billing'">
                        <div class="cr-dl">
                            <div class="cr-f"><span class="k">Who pays</span><span class="v">{{ \App\Models\Child::PAY_TYPES[$payType] }}</span>@if($payType === 'private' && $payers->isEmpty() && $isAdmin)<span class="cr-note">Tick “Pays” on a person under Pick-up &amp; contacts</span>@endif</div>
                            {{-- Private pay has no DSS numbers to show: a question nobody asked. --}}
                            @if($payType !== 'private')
                                <div class="cr-f"><span class="k">DSS case #</span>@if(filled($child->dss_case_no))<span class="v" style="font-family: ui-monospace, monospace;">{{ $child->dss_case_no }}</span>@elseif($isAdmin)<button type="button" class="cr-add" style="color: #be123c;" @click="openCard('billing', 'dss_case_no')">Missing — add</button>@else<span class="v faint">Missing</span>@endif</div>
                                <div class="cr-f"><span class="k">DSS CIN (child's own)</span>@if(filled($child->dss_cin))<span class="v" style="font-family: ui-monospace, monospace;">{{ $child->dss_cin }}</span>@elseif($isAdmin)<button type="button" class="cr-add" style="color: #be123c;" @click="openCard('billing', 'dss_cin')">Missing — add</button>@else<span class="v faint">Missing</span>@endif</div>
                            @endif
                            @if($isAdmin)
                                @if($payType === 'dss_share')
                                    <div class="cr-f"><span class="k">Parent share</span>@if($child->parent_share !== null)<span class="v">{{ \App\Models\Child::money($child->parent_share) }} / week</span>@else<button type="button" class="cr-add" @click="openCard('billing', 'parent_share')">+ Add</button>@endif</div>
                                @endif
                                <div class="cr-f"><span class="k">Weekly tuition (full rate)</span>@if($child->weekly_tuition !== null)<span class="v">{{ \App\Models\Child::money($child->weekly_tuition) }} / week</span>@else<button type="button" class="cr-add" @click="openCard('billing', 'weekly_tuition')">+ Add</button>@endif</div>
                                <div class="cr-f"><span class="k">Security deposit</span>@if($child->security_deposit !== null)<span class="v">{{ \App\Models\Child::money($child->security_deposit) }}</span>@else<button type="button" class="cr-add" @click="openCard('billing', 'security_deposit')">+ Add</button>@endif</div>
                                <div class="cr-f"><span class="k">Credit days</span>@if(filled($child->credit_days))<span class="v">{{ $child->credit_days }}</span>@else<button type="button" class="cr-add" @click="openCard('billing', 'credit_days')">+ Add</button>@endif</div>
                                @if(filled($child->responsible_for_payment))<div class="cr-f"><span class="k">Responsible for payment (enrollment form)</span><span class="v">{{ $child->responsible_for_payment }}</span></div>@endif
                            @endif
                        </div>
                        @if($isAdmin)
                            <div class="cr-group" style="margin-top: 16px; border-top: 1px solid #e2e5ef; padding-top: 14px;">
                                <h3 class="cr-group-t">How they found us</h3>
                                <div class="cr-dl">
                                    <div class="cr-f"><span class="k">Where they saw us</span>@if(filled($child->where_advertised))<span class="v">{{ $child->where_advertised }}</span>@else<button type="button" class="cr-add" @click="openCard('billing', 'where_advertised')">+ Add</button>@endif</div>
                                    <div class="cr-f"><span class="k">Referred by</span>@if(filled($child->who_referred))<span class="v">{{ $child->who_referred }}</span>@else<button type="button" class="cr-add" @click="openCard('billing', 'who_referred')">+ Add</button>@endif</div>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
                @if($isAdmin)
                    @php($formPay = $keep('pay_type', $payType))
                    <form method="POST" action="{{ route('children.card', [$child, 'billing']) }}" x-show="card === 'billing'" x-cloak @input="dirty = true" @change="dirty = true" data-card-form="billing">
                        @csrf @method('PUT')
                        <input type="hidden" name="_card" value="billing">
                        <input type="hidden" name="{{ \App\Services\RecordLock::FIELD }}" value="{{ $recordVersion }}">
                        <div class="cr-card-b" style="padding-top: 0;" x-data="{ pt: @js($formPay) }" @cr-reset.window="pt = @js($payType)">
                            <div class="cr-dl">
                                <div class="cr-f full"><span class="k">Who pays</span>
                                    <div class="cr-seg" role="group" aria-label="Who pays">
                                        @foreach(\App\Models\Child::PAY_TYPES as $value => $label)<button type="button" :class="pt === @js($value) && 'on'" :aria-pressed="(pt === @js($value)).toString()" @click="pt = @js($value); dirty = true">{{ $label }}</button>@endforeach
                                        <input type="hidden" name="pay_type" :value="pt" value="{{ $formPay }}">
                                    </div>
                                    <span class="cr-help" x-show="pt === 'private' && @js($child->isDss())">Saving as private pay takes the DSS numbers off and ends the subsidy in the history.</span>
                                </div>
                                <label class="cr-f" x-show="pt !== 'private'"><span class="k">Subsidy case #</span><input class="cr-inp" name="dss_case_no" value="{{ $keep('dss_case_no', $child->dss_case_no) }}" placeholder="e.g. S1177706D" maxlength="40"></label>
                                <label class="cr-f" x-show="pt !== 'private'"><span class="k">Child's own CIN</span><input class="cr-inp" name="dss_cin" value="{{ $keep('dss_cin', $child->dss_cin) }}" placeholder="e.g. HB14137F" maxlength="40"><span class="cr-help">The child's number on the authorization.</span></label>
                                <label class="cr-f" x-show="pt === 'dss_share'"><span class="k">Parent share (a week)</span><span class="cr-money"><span>$</span><input class="cr-inp" type="number" step="0.01" min="0" max="99999" name="parent_share" value="{{ $keep('parent_share', $child->parent_share) }}"></span><span class="cr-help">What the family pays each week on top of DSS.</span></label>
                                <label class="cr-f"><span class="k">Weekly tuition (full rate)</span><span class="cr-money"><span>$</span><input class="cr-inp" type="number" step="0.01" min="0" max="99999" name="weekly_tuition" value="{{ $keep('weekly_tuition', $child->weekly_tuition) }}"></span></label>
                                <label class="cr-f"><span class="k">Security deposit</span><span class="cr-money"><span>$</span><input class="cr-inp" type="number" step="0.01" min="0" max="99999" name="security_deposit" value="{{ $keep('security_deposit', $child->security_deposit) }}"></span></label>
                                <label class="cr-f"><span class="k">Credit days</span><input class="cr-inp" name="credit_days" value="{{ $keep('credit_days', $child->credit_days) }}" maxlength="60" placeholder="e.g. 5 a year"></label>
                            </div>
                            <div class="cr-group" style="margin-top: 16px; border-top: 1px solid #e2e5ef; padding-top: 14px;">
                                <h3 class="cr-group-t">How they found us</h3>
                                <div class="cr-dl">
                                    @php($seen = $keep('where_advertised', $child->where_advertised))
                                    <label class="cr-f"><span class="k">Where they saw us</span><select class="cr-inp" name="where_advertised"><option value="">—</option>@foreach(collect(\App\Models\Child::WHERE_SEEN)->when(filled($seen) && ! in_array($seen, \App\Models\Child::WHERE_SEEN, true), fn ($list) => $list->push($seen)) as $option)<option @selected($seen === $option)>{{ $option }}</option>@endforeach</select></label>
                                    <label class="cr-f"><span class="k">Referred by</span><input class="cr-inp" name="who_referred" value="{{ $keep('who_referred', $child->who_referred) }}" maxlength="255"></label>
                                </div>
                            </div>
                        </div>
                        <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                    </form>
                @endif
            </section>

            {{-- ===== Documents ===== --}}
            {{-- The papers and the office's own ticks (Dec 2026 profile draft): each
                 row says On file with the day it was signed, or Missing. Edit puts a
                 file, a signed date and an expiry on every row at once. --}}
            <section class="cr-card" id="card-documents" :class="card === 'documents' && 'editing'" data-card="documents" data-section="documents">
                <header class="cr-card-h">
                    <div><h2>Documents &amp; office checklist</h2><p class="cr-sub">{{ $sub('documents') }}</p></div>
                    <button type="button" class="btn sm" x-show="card !== 'documents'" @click="openCard('documents')">Edit</button>
                </header>
                @php($docRows = collect(\App\Models\Child::DOCUMENT_KINDS)->reject(fn ($label, $key) => $key === 'allergy_care_plan' && ! $allergic && ! $child->document($key)))
                <div class="cr-card-b" x-show="card !== 'documents'">
                    @foreach($docRows as $key => $label)
                        @php($doc = $child->document($key))
                        <div class="cr-doc" data-document="{{ $key }}">
                            <div class="cr-doc-t"><b>@if($doc && $doc->path)<a href="{{ route('children.documents.show', [$child, $doc]) }}" target="_blank">{{ $label }}</a>@else{{ $label }}@endif</b>@if($doc?->expires_on)<small>{{ $doc->expires_on->isPast() ? 'Expired' : 'Expires' }} {{ $doc->expires_on->format('M j, Y') }}</small>@endif</div>
                            @if($doc)
                                @php([$docState, $docTone] = $doc->status())
                                <span class="cr-doc-s {{ $docTone === 'ok' ? 'ok' : ($docTone === 'bad' ? 'bad' : 'warn') }}">{{ $docTone === 'ok' ? '✓ On file' : ($docTone === 'bad' ? 'Expired' : '✓ '.$docState) }}</span>
                                <span class="cr-doc-d">Signed {{ $doc->signed_on?->format('M j, Y') }}</span>
                            @else
                                <span class="cr-doc-s miss">Missing</span><span class="cr-doc-d"></span>
                            @endif
                        </div>
                    @endforeach
                    @if(! $allergic)<p class="cr-doc-note">No allergy on file, so no allergy care plan is asked for.</p>@endif
                </div>
                <form method="POST" action="{{ route('children.documents.save', $child) }}" enctype="multipart/form-data" x-show="card === 'documents'" x-cloak data-card-form="documents">
                    @csrf @method('PUT')
                    <div class="cr-card-b">
                        <div class="cr-doc-e cr-doc-eh" aria-hidden="true"><span></span><span>File</span><span>Signed on</span><span>Expires (optional)</span></div>
                        @foreach($docRows as $key => $label)
                            @php($doc = $child->document($key))
                            <div class="cr-doc-e" data-document-edit="{{ $key }}" x-data="{ file: '' }" @cr-reset.window="file = ''">
                                <b>{{ $label }}</b>
                                <label class="btn sm cr-doc-up"><input type="file" name="docs[{{ $key }}][file]" accept=".pdf,image/*" @change="file = $event.target.files[0]?.name || ''" hidden><span x-text="file ? file.slice(0, 18) : @js($doc?->path ? 'Replace file' : 'Upload file')">{{ $doc?->path ? 'Replace file' : 'Upload file' }}</span></label>
                                <input class="cr-inp" type="date" name="docs[{{ $key }}][signed_on]" value="{{ $keep('docs.'.$key.'.signed_on', $doc?->signed_on?->toDateString()) }}" max="{{ today()->toDateString() }}" aria-label="{{ $label }}: signed on">
                                <input class="cr-inp" type="date" name="docs[{{ $key }}][expires_on]" value="{{ $keep('docs.'.$key.'.expires_on', $doc?->expires_on?->toDateString()) }}" aria-label="{{ $label }}: expires" title="Expires (optional){{ $key === 'medical_statement' ? ' — a year from signing if left blank' : '' }}">
                            </div>
                        @endforeach
                        <p class="cr-doc-note">A file is optional: a date alone says the paper is in the cabinet.@if($errors->has('docs*')) <b style="color: #be123c;">{{ collect($errors->getMessages())->filter(fn ($m, $k) => str_starts_with($k, 'docs'))->flatten()->first() }}</b>@endif</p>
                    </div>
                    <footer class="cr-card-f"><button type="button" class="btn" @click="cancelCard()">Cancel</button><button type="submit" class="btn pri">Save</button></footer>
                </form>
            </section>

            {{-- ===== Attendance · month ===== --}}
            <section class="cr-card" id="card-attendance" data-card="attendance" data-section="attendance">
                {{-- As the profile draft has it (Dec 2026): the month's three numbers,
                     then a box per weekday with the arrival time, Absent or Today. --}}
                <header class="cr-card-h">
                    <div><h2>Attendance · {{ $month['label'] }}</h2><p class="cr-sub">From the register. Changes are made on the register.</p></div>
                </header>
                <div class="cr-card-b" style="display: flex; flex-direction: column; gap: 14px;">
                    <div class="cr-att-top">
                        <div class="cr-att-stats" data-attendance-stats>
                            <div><b>{{ $month['in'] }}</b><span>{{ $month['in'] === 1 ? 'day' : 'days' }} in</span></div>
                            <div><b>{{ $month['absent'] }}</b><span>absent</span></div>
                            @if($month['avgIn'])<div><b>{{ \Illuminate\Support\Carbon::parse($month['avgIn'])->format('g:i A') }}</b><span>average arrival</span></div>@endif
                        </div>
                        <a class="btn sm" href="{{ route('attendance.index', array_filter(['room' => $child->classroom, 'child' => $child->lan])) }}">Open register →</a>
                    </div>
                    <div class="cr-cal" data-attendance-month>
                        @foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'] as $head)<span class="cr-cal-h">{{ $head }}</span>@endforeach
                        @for($i = 0; $i < $month['lead']; $i++)<span></span>@endfor
                        @foreach($month['days'] as $day)
                            @php($dayIn = $day['times'] && in_array($day['state'], ['in', 'today'], true))
                            <span class="cr-cd {{ $dayIn ? 'in' : $day['state'] }}" title="{{ $day['date']->format('D M j') }} · {{ ['in' => 'Signed in', 'absent' => 'Absent', 'today' => 'Today', 'planned' => 'Planned', 'closed' => 'Center closed', 'none' => 'Not scheduled'][$day['state']] }}" data-day="{{ $day['date']->day }}"><i>{{ $day['date']->day }}</i><span>{{ $dayIn ? $day['times'] : ['absent' => 'Absent', 'today' => 'Today', 'closed' => 'Closed', 'in' => 'In', 'planned' => '', 'none' => ''][$day['state']] }}</span></span>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- ===== Enrollment history ===== --}}
            <section class="cr-card" id="card-history" data-card="history" data-section="history">
                {{-- As the profile draft has it (Dec 2026): the enrollment note on top,
                     then one line per change — when, what, and who. --}}
                <header class="cr-card-h">
                    <div><h2>Enrollment history</h2><p class="cr-sub">Every change to {{ $child->first_name }}'s place here</p></div>
                    <button type="button" class="btn sm" x-show="! noteEdit" @click="noteEdit = true; $nextTick(() => document.querySelector('[data-enrollment-note] input[name=enrollment_note]')?.focus())" data-edit-enrollment-note>Edit note</button>
                </header>
                <div class="cr-card-b" style="display: flex; flex-direction: column; gap: 10px;">
                    <div class="cr-enote" data-enrollment-note>
                        <span class="cr-enote-k">Enrollment note · shows on the DSS page</span>
                        <p x-show="! noteEdit" class="{{ $child->enrollment_note ? '' : 'faint' }}">{{ $child->enrollment_note ?: 'No note. Anything here (a renewal date, a subsidy ending) shows beside '.$child->first_name.' on the DSS page.' }}@if($child->enrollment_note_at)<small> · updated {{ $child->enrollment_note_at->format('M j') }}</small>@endif</p>
                        <form method="POST" action="{{ route('children.enrollment-note', $child) }}" x-show="noteEdit" x-cloak class="cr-enote-f">
                            @csrf @method('PUT')
                            <input class="inp" name="enrollment_note" value="{{ $child->enrollment_note }}" maxlength="300" placeholder="e.g. Subsidy authorization ends Mar 31, 2027. Renewal packet due Mar 1.">
                            <button type="submit" class="btn sm pri">Save</button>
                            <button type="button" class="btn sm" @click="noteEdit = false">Cancel</button>
                            @if($child->enrollment_note)<button type="submit" class="btn sm" style="color: #be123c;" name="enrollment_note" value="">Clear</button>@endif
                        </form>
                    </div>
                    <div class="cr-hist" data-history>
                        @forelse($statusChanges as $change)
                            <div class="cr-hist-r">
                                <span class="cr-hist-d">{{ $change->created_at->format('M j, Y') }}</span>
                                <span>{{ $change->summary() }}@if($change->note) · {{ $change->note }}@endif<span class="faint"> · {{ $change->changedBy?->name ?? 'Office' }}</span></span>
                            </div>
                        @empty
                            <span style="font-size: 13px;" class="faint">Nothing yet.</span>
                        @endforelse
                    </div>
                </div>
            </section>

            {{-- ===== Notes & comments ===== --}}
            <section class="cr-card" id="card-notes" data-card="notes" data-section="notes" x-data="{ filter: 'All', older: false }">
                {{-- As the profile draft has it (Dec 2026): filter chips, each note in
                     its own box under who wrote it and when, the new note at the foot. --}}
                <header class="cr-card-h"><div><h2>Notes &amp; comments</h2><p class="cr-sub">Teacher comments and office notes, newest first</p></div></header>
                <div class="cr-card-b" style="display: flex; flex-direction: column; gap: 10px;">
                    <div class="cr-nf" role="group" aria-label="Show notes">
                        @foreach($noteCounts as $kind => $count)
                            <button type="button" class="cr-nf-c" :class="filter === '{{ $kind }}' && 'on'" :aria-pressed="(filter === '{{ $kind }}').toString()" @click="filter = '{{ $kind }}'" data-note-filter="{{ $kind }}">{{ $kind }} {{ $count }}</button>
                        @endforeach
                    </div>
                    <div class="cr-notes" data-notes>
                        @forelse($allNotes as $i => $note)
                            <div class="cr-note" x-show="(filter === 'All' || filter === '{{ $note['kind'] }}') && ({{ $i }} < 8 || older)" data-note-kind="{{ $note['kind'] }}">
                                <span class="cr-note-m"@if($note['checkin']) title="Written at check-in"@endif>{{ $note['who'] }} · {{ $note['role'] }}{{ $note['kind'] === 'Health' ? ' · Health' : '' }} · {{ $note['at']->timezone(config('app.timezone'))->format('M j, g:i A') }}</span>
                                <p>{{ $note['text'] }}</p>
                            </div>
                        @empty
                            <span style="font-size: 13px; padding: 4px 0;" class="faint">No notes yet.</span>
                        @endforelse
                    </div>
                    @if($allNotes->count() > 8)
                        <button type="button" class="btn sm" style="align-self: flex-start;" @click="older = ! older" x-text="older ? 'Show fewer' : 'Show older ({{ $allNotes->count() - 8 }})'">Show older ({{ $allNotes->count() - 8 }})</button>
                    @endif
                    @if(filled($child->other_notes))
                        <div style="border-top: 1px solid #f0f1f5; padding-top: 10px;"><span class="lbl">From the enrollment form</span><p style="margin: 4px 0 0; white-space: pre-line; font-size: 13.5px;">{{ $child->other_notes }}</p></div>
                    @endif
                    <form method="POST" action="{{ route('children.notes.store', $child) }}" class="cr-note-f" data-note-form>
                        @csrf
                        <select class="inp" name="kind" aria-label="Kind of note"><option value="office">Office</option><option value="health">Health</option></select>
                        <input class="inp" name="body" required maxlength="1000" placeholder="Add a note for {{ $child->first_name }}…" aria-label="Note">
                        <button type="submit" class="btn pri">Add note</button>
                    </form>
                </div>
            </section>

            {{-- The record's last-change line. --}}
            <p class="cr-record" data-section="record">Created {{ $child->created_at?->format('M j, Y') }} · last change {{ $child->updated_at?->timezone(config('app.timezone'))->format('M j, g:i A') }}{{ $child->updatedBy ? ' by '.$child->updatedBy->name : '' }}</p>
        </div>
    </div>

    {{-- ===== The family billing account sheet (Dec 2026) =====
         The account as the office sees it: what is owed, what each week costs,
         who is on it, and the ledger. Payments are typed in by hand for now;
         the Clover line is an instruction until automatic matching comes. --}}
    @if($isAdmin && $account)
        @php($sheetChildren = $account->children()->orderByRaw("status = 'Active' desc")->orderBy('first_name')->get())
        @php($sheetBalance = $account->balance())
        @php($sheetWeekly = $account->weeklyTotal())
        @php($sheetLast = $account->lastPayment())
        @php($sheetEntries = $account->entries()->orderByDesc('posted_on')->orderByDesc('id')->limit(12)->get())
        @php($sheetPayers = $account->payerPeople())
        @php($sheetDss = $sheetChildren->contains(fn ($c) => $c->payType() !== 'private'))
        <div x-show="sheet" x-cloak class="msg-back" @click.self="sheet = false" data-account-sheet>
            <div class="msg-box ch-card cr-sheet" role="dialog" aria-modal="true" aria-labelledby="sheet-title">
                <header class="cr-sheet-h">
                    <div>
                        <span class="cr-sheet-k">Billing account</span>
                        <h2 id="sheet-title"><b data-sheet-number>{{ $account->number }}</b><span>{{ $account->label() }}</span></h2>
                    </div>
                    <div class="cr-sheet-act">
                        <button type="button" class="btn sm" @click="copyNumber(@js($account->number))" data-copy-number><span x-text="copied ? 'Copied' : 'Copy number'">Copy number</span></button>
                        <button type="button" class="btn sm" @click="sheet = false" data-sheet-close>Close</button>
                    </div>
                </header>
                <div class="cr-sheet-body">

                <p class="cr-sheet-hint">
                    {{-- A keypad: the keys the number is typed on. --}}
                    <svg class="cr-keypad" width="60" height="48" viewBox="0 0 60 48" aria-hidden="true">
                        @foreach([[0, 0, 1], [1, 0, 1], [2, 0, 0], [0, 1, 1], [1, 1, 0], [2, 1, 0], [0, 2, 0], [1, 2, 0], [2, 2, 0]] as [$kx, $ky, $on])
                            <rect x="{{ $kx * 21 }}" y="{{ $ky * 17 }}" width="18" height="14" rx="3" fill="{{ $on ? '#3f56d6' : '#b9c3f0' }}" />
                        @endforeach
                    </svg>
                    <span>On the Clover terminal, type <b>{{ $account->number }}</b> with the payment. AngelNest matches it to this family.</span>
                </p>

                <div class="cr-tiles">
                    <div class="cr-tile {{ $sheetBalance > 0 ? 'owed' : '' }}" data-sheet-balance><span>Balance</span><b>{{ $sheetBalance > 0 ? \App\Models\Child::money($sheetBalance) : ($sheetBalance < 0 ? \App\Models\Child::money(-$sheetBalance) : '$0') }}</b><small>{{ $sheetBalance > 0 ? 'owed' : ($sheetBalance < 0 ? 'credit' : 'paid up') }}</small></div>
                    <div class="cr-tile" data-sheet-weekly><span>Each week</span><b>{{ \App\Models\Child::money($sheetWeekly) }}</b><small>all children</small></div>
                    <div class="cr-tile" data-sheet-last><span>Last payment</span>@if($sheetLast)<b>{{ \App\Models\Child::money($sheetLast->amount) }}</b><small>{{ $sheetLast->posted_on->format('M j, Y') }}</small>@else<b class="none">None yet</b><small>&nbsp;</small>@endif</div>
                </div>

                <section class="cr-sheet-s">
                    <h3>Children on this account</h3>
                    <div class="cr-sheet-tw">
                        <table class="cr-sheet-t" data-sheet-children>
                            <thead><tr><th>Child</th><th>LAN</th><th>Room</th><th>How it’s paid</th><th class="r">Family pays / week</th></tr></thead>
                            <tbody>
                                @foreach($sheetChildren as $onIt)
                                    <tr class="{{ $onIt->status !== 'Active' ? 'off' : '' }}">
                                        <td>@if($onIt->is($child))<b>{{ $onIt->displayName() }}</b> <span class="faint">· this child</span>@else<a href="{{ route('children.show', $onIt) }}">{{ $onIt->displayName() }}</a>@endif @if($onIt->status !== 'Active')<span class="faint">· {{ $onIt->status === 'Inactive' ? 'Withdrawn' : $onIt->status }}</span>@endif</td>
                                        <td>{{ $onIt->lan }}</td>
                                        <td>{{ $onIt->classroom ?: '—' }}</td>
                                        <td>{{ \App\Models\Child::PAY_TYPES[$onIt->payType()] }}</td>
                                        <td class="r">{{ $onIt->status === 'Active' ? \App\Models\Child::money($onIt->familyWeekly()) : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr><td colspan="4">Total each week</td><td class="r">{{ \App\Models\Child::money($sheetWeekly) }}</td></tr></tfoot>
                        </table>
                    </div>
                    @if($sheetDss)<p class="cr-sheet-note">DSS pays its part per child, by case number. Only what the family owes is billed to this account.</p>@endif
                </section>

                <section class="cr-sheet-s">
                    <h3>Payers</h3>
                    @forelse($sheetPayers as $payer)
                        <p class="cr-sheet-p"><b>{{ $payer->name }}</b>{{ filled($payer->email) ? ' · statements to '.$payer->email : ' · no email on file' }}</p>
                    @empty
                        <p class="cr-sheet-p faint">Nobody yet.</p>
                    @endforelse
                    <p class="cr-sheet-note">Comes from the “Pays” tick on each child’s contacts.</p>
                </section>

                <section class="cr-sheet-s" x-data="{ pay: @js((bool) old('_sheet')) }">
                    <div class="cr-sheet-sh">
                        <h3>Recent activity</h3>
                        <button type="button" class="btn sm pri" x-show="! pay" @click="pay = true; $nextTick(() => document.querySelector('[data-payment-form] input[name=amount]')?.focus())" data-record-payment>Record payment</button>
                    </div>
                    <form method="POST" action="{{ route('children.payments.store', $child) }}" class="panel cr-pay" x-show="pay" x-cloak data-payment-form>
                        @csrf
                        <label class="fld"><span class="lbl">Amount</span><span class="cr-money"><input class="inp" name="amount" value="{{ old('amount') }}" inputmode="decimal" placeholder="{{ $sheetBalance > 0 ? number_format($sheetBalance, 2, '.', '') : '0.00' }}"></span>@error('amount')<span class="err">{{ $message }}</span>@enderror</label>
                        <label class="fld"><span class="lbl">Paid on</span><input class="inp" type="date" name="paid_on" value="{{ old('paid_on', now()->toDateString()) }}" max="{{ now()->toDateString() }}">@error('paid_on')<span class="err">{{ $message }}</span>@enderror</label>
                        <label class="fld"><span class="lbl">How</span><select class="inp" name="method">@foreach(\App\Models\BillingEntry::METHODS as $m)<option value="{{ $m }}" @selected(old('method', 'Clover card') === $m)>{{ $m }}</option>@endforeach</select>@error('method')<span class="err">{{ $message }}</span>@enderror</label>
                        <label class="fld cr-pay-note"><span class="lbl">Note</span><input class="inp" name="note" value="{{ old('note') }}" maxlength="160" placeholder="e.g. card ending 4417, check #1022">@error('note')<span class="err">{{ $message }}</span>@enderror</label>
                        <div class="cr-pay-b"><button type="button" class="btn sm" @click="pay = false">Cancel</button><button type="submit" class="btn sm pri">Save payment</button></div>
                    </form>
                    @if($sheetEntries->isEmpty())
                        <p class="cr-sheet-p faint" data-sheet-empty>Nothing yet. Charges post each Monday; payments show here once recorded.</p>
                    @else
                        <ul class="cr-ledger" data-sheet-activity>
                            @foreach($sheetEntries as $entry)
                                <li class="{{ $entry->isPayment() ? 'pay' : '' }}" data-entry="{{ $entry->kind }}">
                                    <span class="dt">{{ $entry->posted_on->format('M j, Y') }}</span>
                                    <span class="ds"@if(! $entry->isPayment() && $entry->note) title="{{ $entry->note }}"@endif>{{ $entry->description() }}</span>
                                    <span class="am">{{ $entry->isPayment() ? '−' : '' }}{{ \App\Models\Child::money($entry->amount) }}</span>
                                    @if($entry->isPayment())
                                        <form method="POST" action="{{ route('children.payments.destroy', [$child, $entry]) }}" onsubmit="return confirm('Remove this payment of {{ \App\Models\Child::money($entry->amount) }}?')">@csrf @method('DELETE')<button type="submit" class="cr-x" aria-label="Remove payment" title="Remove payment">✕</button></form>
                                    @else
                                        <span></span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
                </div>
            </div>
        </div>
    @endif

    {{-- ===== "Message parents" with nobody on the app (27 Nov 2026) ===== --}}
    <div x-show="msg.open" x-cloak class="msg-back" @click.self="msg.open = false" data-message-modal>
        <div class="msg-box ch-card" role="dialog" aria-modal="true" aria-labelledby="msg-title">
            <template x-if="msg.data">
                <div style="display: flex; flex-direction: column; gap: 14px;">
                    <div style="display: flex; justify-content: space-between; gap: 12px; align-items: flex-start;">
                        <h2 id="msg-title" style="margin: 0; font-size: 18px; font-weight: 700;" x-text="msgTitle()" data-message-title></h2>
                        <button type="button" class="btn sm" @click="msg.open = false" aria-label="Close" data-message-close>✕</button>
                    </div>
                    <p x-show="msg.data.reason === 'no_contacts'" style="margin: 0; font-size: 14px; line-height: 1.5;" data-message-body>
                        {{ $child->first_name }} doesn’t have a parent or guardian on file. Add one in Pick-up &amp; contacts and invite them to the {{ config('daycare.parent_app.name') }} app so you can message them.
                    </p>
                    <p x-show="msg.data.reason === 'withdrawn'" style="margin: 0; font-size: 14px;" x-text="msg.data.message"></p>
                    <div x-show="msg.data.reason === 'app_not_setup'" class="msg-stack">
                        <p style="margin: 0; font-size: 14px; line-height: 1.5;" data-message-body>
                            Messages go to the {{ config('daycare.parent_app.name') }} app, and nobody on {{ $child->first_name }}’s record has set it up yet.
                            <span x-show="msg.data.choose">Pick the app parent in Pick-up &amp; contacts first — only one parent uses the app for {{ $child->first_name }}.</span>
                        </p>
                        <ul style="list-style: none; margin: 0; padding: 0; border: 1px solid #e7e9f0; border-radius: 12px;" data-message-contacts>
                            <template x-for="c in msg.data.contacts" :key="c.person_id">
                                <li style="display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 9px 12px; border-bottom: 1px solid #f0f1f5; flex-wrap: wrap;">
                                    <span><b style="font-weight: 600;" x-text="c.name"></b> <span class="muted" style="font-size: 12.5px;" x-text="'· ' + c.rel"></span></span>
                                    <span class="pill" :class="{acc: 'info'}[c.tone] || c.tone" x-text="c.badge" data-message-badge></span>
                                </li>
                            </template>
                        </ul>
                        <div x-show="msg.code" class="msg-code" data-message-code>
                            <span class="muted" style="font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em;">Invite code</span>
                            <b style="font-family: ui-monospace, monospace; font-size: 22px; letter-spacing: .12em;" x-text="msg.code ? msg.code.code : ''"></b>
                            <span class="muted" style="font-size: 12.5px;">Expires <span x-text="msg.code ? msg.code.expires : ''"></span> · <a :href="msg.code ? msg.code.urls.print : '#'" target="_blank" rel="noopener">Print slip</a></span>
                        </div>
                        <div x-show="msg.data.canInvite && msg.data.actions.some(a => ! (msg.code && a.key === 'show-code'))" class="msg-actions">
                            <template x-for="a in msg.data.actions.filter(a => ! (msg.code && a.key === 'show-code'))" :key="a.key">
                                <button type="button" class="btn" :class="a.primary && 'pri'" :disabled="msg.busy" @click="msgAction(a)" x-text="a.label" :data-message-action="a.key"></button>
                            </template>
                        </div>
                        <p x-show="! msg.data.canInvite" style="margin: 0; font-size: 13px;" class="muted" data-message-ask>Ask the office to invite them to the app.</p>
                    </div>
                    <p x-show="msg.error" role="alert" style="margin: 0; font-size: 13px; color: #be123c;" x-text="msg.error"></p>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; padding-top: 10px; border-top: 1px solid #f0f1f5;">
                        <button type="button" class="btn pri" x-show="msg.data.reason === 'no_contacts'" @click="msgAddParent()" data-message-add>Add a parent</button>
                        <button type="button" class="btn" x-show="msg.data.reason === 'app_not_setup'" @click="msgFamily()" data-message-family>Go to Pick-up &amp; contacts</button>
                        <button type="button" class="btn" @click="msg.open = false">Cancel</button>
                    </div>
                </div>
            </template>
        </div>
    </div>
    {{-- ===== Only one app parent: asked before switching (Jordan, 11 Dec 2026) =====
         A click on another parent's "Make app parent" would take the app away
         from the one who has it. Asked first; the usual answer is to share. --}}
    <div x-show="swap.open" x-cloak class="msg-back" @click.self="swap.open = false" @keydown.escape.window="swap.open && (swap.open = false)" data-swap-modal>
        <div class="msg-box ch-card" role="dialog" aria-modal="true" aria-labelledby="swap-title">
            <div style="display: flex; flex-direction: column; gap: 14px;">
                <div style="display: flex; justify-content: space-between; gap: 12px; align-items: flex-start;">
                    <h2 id="swap-title" style="margin: 0; font-size: 18px; font-weight: 700;">Only 1 parent can use the app</h2>
                    <button type="button" class="btn sm" @click="swap.open = false" aria-label="Close" data-swap-close>✕</button>
                </div>
                <p style="margin: 0; font-size: 14px; line-height: 1.5;">
                    <b x-text="swap.current"></b> is the app parent for {{ $child->first_name }}<span x-show="swap.currentOnApp"> and already uses the {{ config('daycare.parent_app.name') }} app</span>.
                    Only one parent can be the app parent for each child.
                </p>
                <div x-show="swap.currentOnApp" class="msg-code" style="background: #f0fdf4; border-color: #86efac;" data-swap-share>
                    <b style="font-size: 14px;">To let <span x-text="swap.next"></span> in too — no new account</b>
                    <span style="font-size: 13.5px; line-height: 1.5;">Contact <span x-text="swap.current"></span> and ask them to share their {{ config('daycare.parent_app.name') }} username and password. <span x-text="swap.next"></span> signs in with it on their own phone; both phones keep working.</span>
                </div>
                <div class="msg-code" style="background: #fff7ed; border-color: #fdba74;" data-swap-warning>
                    <b style="font-size: 14px;">If you make <span x-text="swap.next"></span> the app parent instead</b>
                    <span style="font-size: 13.5px; line-height: 1.5;"><span x-text="swap.current"></span> <span x-text="swap.currentOnApp ? 'loses ' + @js($child->first_name) + ' in the app straight away' : 'can no longer join with their code'"></span>, and <span x-text="swap.next"></span> gets a new invite code to set up their own account.</span>
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; padding-top: 10px; border-top: 1px solid #f0f1f5;">
                    <button type="button" class="btn" @click="swap.open = false" x-text="'Keep ' + swap.current" data-swap-cancel></button>
                    <button type="button" class="btn" style="color: #be123c; border-color: #fecdd3;" @click="swapConfirm()" x-text="'Make ' + swap.next + ' the app parent'" data-swap-confirm></button>
                </div>
            </div>
        </div>
    </div>

    {{-- ===== The App parent's invite code, from Pick-up & contacts (10 Dec 2026) ===== --}}
    <div x-show="invite.open" x-cloak class="msg-back" @click.self="inviteClose()" @keydown.escape.window="invite.open && inviteClose()" data-invite-modal>
        <div class="msg-box ch-card" role="dialog" aria-modal="true" aria-labelledby="invite-title">
            <div style="display: flex; flex-direction: column; gap: 14px;">
                <div style="display: flex; justify-content: space-between; gap: 12px; align-items: flex-start;">
                    <div>
                        <h2 id="invite-title" style="margin: 0; font-size: 18px; font-weight: 700;">Invite code</h2>
                        <p class="muted" style="margin: 2px 0 0; font-size: 13px;" x-show="invite.code" x-text="invite.code ? invite.code.title + ' · ' + invite.code.sub : ''"></p>
                    </div>
                    <button type="button" class="btn sm" @click="inviteClose()" aria-label="Close" data-invite-close>✕</button>
                </div>
                <p x-show="invite.said" role="status" style="margin: 0; font-size: 13.5px; font-weight: 600; color: #166534;" x-text="invite.said" data-invite-said></p>
                <template x-if="invite.code">
                    <div class="msg-stack">
                        <div class="invite-slip">
                            <img :src="invite.code.qr" :alt="'QR code for ' + invite.code.title" width="132" height="132" x-show="invite.code.qr">
                            <div class="msg-code" style="flex: 1;">
                                <span class="muted" style="font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em;">Code to join the app</span>
                                <b style="font-family: ui-monospace, monospace; font-size: 26px; letter-spacing: .12em;" x-text="invite.code.code" data-invite-value></b>
                                <span class="muted" style="font-size: 12.5px;">Expires <span x-text="invite.code.expires"></span></span>
                            </div>
                        </div>
                        <p style="margin: 0; font-size: 13px; line-height: 1.5;" class="muted">The parent opens the {{ config('daycare.parent_app.name') }} app and types this code where it asks for an invite code — or scans the QR code with the phone’s camera.</p>
                        <div class="msg-actions">
                            <button type="button" class="btn pri" @click="inviteCopy()" data-invite-copy x-text="invite.copied ? 'Copied' : 'Copy message'"></button>
                            <a class="btn" :href="invite.code.urls.print" target="_blank" rel="noopener" data-invite-print>Print slip</a>
                            <button type="button" class="btn" :disabled="invite.busy" @click="inviteRegenerate()" data-invite-regenerate>New code</button>
                        </div>
                    </div>
                </template>
                <p x-show="invite.error" role="alert" style="margin: 0; font-size: 13px; color: #be123c;" x-text="invite.error" data-invite-error></p>
                <div style="display: flex; justify-content: flex-end; padding-top: 10px; border-top: 1px solid #f0f1f5;">
                    <button type="button" class="btn" @click="inviteClose()">Done</button>
                </div>
            </div>
        </div>
    </div>
    <div x-show="msg.toast" x-cloak x-transition.opacity class="msg-toast" role="status" aria-live="polite" x-text="msg.toast" data-message-toast></div>
</div>

<style>
    /* The record's own layout, prefixed cr- so no class here is also a Tailwind
       utility (a ported "grid" or "card" picks up the utility too). Layout in
       classes, not inline: x-show drops an inline display when it shows again. */
    .ch.cr { display: flex; flex-direction: column; gap: 16px; max-width: 1180px; }
    .ch.cr > a:first-child { align-self: flex-start; }
    .cr-flash { border-radius: 12px; padding: 10px 14px; font-size: 13.5px; font-weight: 500; }
    .cr-flash.ok { border: 1px solid #b9e4cc; background: #e3f5ec; color: #166534; }
    .cr-flash.warn { border: 1px solid #f3d38b; background: #fdf3dc; color: #8a5a00; }
    .cr-flash.bad { border: 1px solid #fbc4cc; background: #ffe4e6; color: #be123c; }

    /* header */
    [data-record-header] { padding: 18px 20px; display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 14px 18px; align-items: center; }
    .cr-avatar { width: 84px; height: 84px; border-radius: 22px; position: relative; overflow: hidden; flex: none; }
    .cr-avatar img { width: 84px; height: 84px; object-fit: cover; display: block; }
    .cr-photo-btn { position: absolute; left: 0; right: 0; bottom: 0; background: rgb(10 12 25 / .62); color: #fff; font-size: 11.5px; font-weight: 600; padding: 4px 0; text-align: center; cursor: pointer; opacity: 0; transition: opacity .15s; }
    .cr-avatar:hover .cr-photo-btn, .cr-avatar:focus-within .cr-photo-btn { opacity: 1; }
    @media (hover: none) { .cr-photo-btn { opacity: 1; } }
    .cr-title { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .cr-title h1 { margin: 0; font-size: 24px; font-weight: 700; line-height: 1.2; }
    .cr-nick { font-weight: 600; color: #7d8399; font-size: 18px; }
    /* The status pill, coloured as the profile draft has it: green Active,
       amber Pending, grey Withdrawn/Archived. A menu of steps, not a switch. */
    .ch [data-status-pill].ok { background: #e3f4ea; color: #167a43; }
    .ch [data-status-pill].info { background: #fdf1dc; color: #9a5b06; }
    .ch [data-status-pill].mut { background: #f7f8fc; color: #4b5268; border: 1px solid #e2e5ef; }
    .cr-status { border: 1px solid transparent; cursor: pointer; font: inherit; font-size: 12.5px; font-weight: 600; padding: 3px 10px; gap: 7px; }
    .cr-status:hover, .cr-status[aria-expanded="true"] { border-color: currentColor; }
    .cr-status:focus-visible { outline: 2px solid #3f56d6; outline-offset: 2px; }
    .cr-chev { transition: transform .15s; } .cr-chev.open { transform: rotate(180deg); }
    /* The status dropdown: one row per status, the current one ticked. */
    .ch .cr-status-menu { left: 0; right: auto; min-width: 230px; padding: 4px; display: flex; flex-direction: column; gap: 2px; }
    .cr-status-menu form { margin: 0; }
    .cr-so { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: 100%; padding: 8px 10px; border: 0; border-radius: 8px; background: none; font: inherit; font-size: 13px; font-weight: 600; text-align: left; cursor: pointer; }
    .cr-so-ok { color: #167a43; } .cr-so-info { color: #9a5b06; } .cr-so-mut { color: #4b5268; }
    .cr-so:hover:not(.off), .cr-so:focus-visible { background: #f2f4fa; outline: none; }
    .cr-so.now.cr-so-ok { background: #e3f4ea; } .cr-so.now.cr-so-info { background: #fdf1dc; } .cr-so.now.cr-so-mut { background: #eef0f5; }
    .cr-so.off { color: #b3b8c6; cursor: not-allowed; }
    .cr-so-h { font-size: 11.5px; font-weight: 500; color: #8a90a0; white-space: nowrap; }
    .cr-so.off .cr-so-h { color: #b3b8c6; }
    .dark .cr-so:hover:not(.off) { background: rgb(255 255 255 / .06); } .dark .cr-so.now.cr-so-ok { background: #18352a; } .dark .cr-so.now.cr-so-info { background: #3a2c14; } .dark .cr-so.now.cr-so-mut { background: #1e2230; }
    .dark [data-status-pill].ok { background: #18352a; color: #5fd08e; } .dark [data-status-pill].info { background: #3a2c14; color: #f0b75a; } .dark [data-status-pill].mut { background: #1e2230; color: #b5bacb; border-color: #2a2f40; }
    .cr-meta { display: flex; flex-wrap: wrap; gap: 4px 14px; margin-top: 4px; font-size: 13.5px; color: #4b5268; }
    .cr-meta b { font-weight: 600; color: #171b2b; }
    .cr-actions { display: flex; flex-direction: column; gap: 8px; align-items: flex-end; align-self: start; }
    .cr-actions-row { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
    .cr-pct { display: inline-flex; align-items: center; gap: 8px; font-size: 12px; color: #7d8399; }
    .cr-alerts { grid-column: 1 / -1; display: flex; gap: 8px; flex-wrap: wrap; }
    .cr-stop { display: inline-flex; align-items: center; gap: 6px; border-radius: 9px; padding: 6px 11px; font-size: 13px; font-weight: 600; background: #fbe7e3; color: #b3301f; max-width: 100%; }
    .cr-stop.note { background: #f1f3f8; color: #4b5268; font-weight: 500; }
    .cr-stop.note svg { width: 14px; height: 14px; flex: none; }
    .dark .cr-stop { background: #3d1f1a; color: #f08a78; } .dark .cr-stop.note { background: rgb(255 255 255 / .07); color: #cbd5e1; }
    .cr-finish { grid-column: 1 / -1; display: flex; gap: 6px; flex-wrap: wrap; align-items: center; border-top: 1px solid #e7e9f0; padding-top: 12px; }
    .cr-finish-l { font-size: 12px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #7d8399; margin-right: 4px; }
    .cr-chip { border: 1px solid #e6c48a; background: #fdf1dc; color: #9a5b06; border-radius: 999px; padding: 3px 11px; font-size: 12.5px; font-weight: 500; cursor: pointer; }
    .cr-chip:hover { filter: brightness(.97); }
    .cr-warn { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px; font-size: 14px; flex-wrap: wrap; }
    .cr-warn.bad { background: #fff1f2; border: 1px solid #fbc4cc; color: #9f1239; }
    .cr-warn.amber { background: #fff7e6; border: 1px solid #f6d79a; color: #7a4a0c; }
    /* .ch .sec (column) outranked a bare .cr-banner, so the line's 300px
       flex-basis became a 300px-tall empty box (QA, 22 Dec 2026). */
    .ch .sec.cr-banner, .cr-banner { flex-direction: row; align-items: center; gap: 14px; flex-wrap: wrap; }
    .cr-card-err { margin: 12px 20px 0; padding: 10px 14px; border-radius: 10px; background: #fff1f2; border: 1px solid #fbc4cc; color: #9f1239; font-size: 13.5px; font-weight: 600; }
    .cr-card-err:focus { outline: 2px solid #f43f5e; outline-offset: 2px; }
    .cr-banner-ask { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

    /* body: sticky index on the left, one column of cards */
    .cr-body { display: grid; grid-template-columns: 200px minmax(0, 1fr); gap: 20px; align-items: start; }
    .cr-index { position: sticky; top: 60px; display: flex; flex-direction: column; gap: 2px; background: #fff; border: 1px solid #e2e5ef; border-radius: 12px; padding: 8px; }
    .cr-index a { display: flex; justify-content: space-between; align-items: center; gap: 8px; color: #4b5268; padding: 7px 10px; border-radius: 8px; font-size: 13.5px; font-weight: 500; text-decoration: none; }
    .cr-index a:hover { background: #f7f8fc; color: #171b2b; }
    .cr-index a.on { background: #e8ecfd; color: #3f56d6; font-weight: 600; }
    .cr-dot { width: 8px; height: 8px; border-radius: 50%; flex: none; }
    .cr-dot.ok { background: #167a43; } .cr-dot.miss { background: #9a5b06; }
    .cr-cards { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
    .cr-guard { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 65; margin: 0; max-width: calc(100vw - 32px); padding: 10px 16px; border-radius: 10px; background: #2b3fae; color: #fff; font-size: 13.5px; font-weight: 600; box-shadow: 0 8px 24px rgb(0 0 0 / .2); }
    .cr-card { background: #fff; border: 1px solid #e2e5ef; border-radius: 12px; scroll-margin-top: 68px; transition: box-shadow .2s, border-color .2s; min-width: 0; }
    .cr-card.editing { border-color: #3f56d6; box-shadow: 0 0 0 3px #e8ecfd; }
    .cr-card.nudge { animation: cr-nudge .4s; }
    @keyframes cr-nudge { 25% { transform: translateX(-5px); } 75% { transform: translateX(5px); } }
    @media (prefers-reduced-motion: reduce) { .cr-card.nudge { animation: none; } }
    .cr-card-h { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 14px 18px; border-bottom: 1px solid #e2e5ef; flex-wrap: wrap; }
    .cr-card-h h2 { margin: 0; font-size: 16.5px; font-weight: 700; }
    .cr-sub { margin: 1px 0 0; font-size: 12.5px; color: #7d8399; }
    .cr-card-b { padding: 16px 18px; }
    .cr-dl { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 14px 22px; }
    .cr-f { min-width: 0; display: flex; flex-direction: column; align-items: flex-start; }
    .cr-f.full { grid-column: 1 / -1; }
    .cr-f .k { font-size: 12px; font-weight: 600; color: #7d8399; letter-spacing: .02em; margin-bottom: 3px; display: block; }
    .cr-f .v { font-size: 14px; overflow-wrap: anywhere; white-space: pre-line; }
    label.cr-f { align-items: stretch; }
    .cr-note { font-size: 12.5px; color: #7d8399; margin-top: 2px; }
    .cr-note-warn { color: #8a5a00; font-weight: 500; } .cr-note-bad { color: #be123c; font-weight: 600; }
    .cr-add { border: 0; background: none; color: #3f56d6; padding: 0; font-weight: 500; font-size: 13.5px; cursor: pointer; }
    .cr-add:hover { text-decoration: underline; }
    .cr-inp { width: 100%; border: 1px solid #cfd4e3; background: #fff; border-radius: 8px; padding: 8px 10px; min-height: 38px; font-size: 14px; }
    .cr-inp:focus { border-color: #3f56d6; outline: none; box-shadow: 0 0 0 3px #e8ecfd; }
    textarea.cr-inp { resize: vertical; line-height: 1.45; }
    .cr-help { display: block; font-size: 12px; color: #7d8399; margin-top: 4px; font-weight: 400; }
    .cr-seg { display: inline-flex; flex-wrap: wrap; gap: 4px; }
    .cr-seg button { border: 1px solid #cfd4e3; background: #fff; border-radius: 8px; padding: 6px 12px; font-size: 13px; font-weight: 500; min-height: 34px; cursor: pointer; }
    .cr-seg button.on { background: #3f56d6; border-color: #3f56d6; color: #fff; }
    .cr-card-f { position: sticky; bottom: 0; display: flex; gap: 8px; justify-content: flex-end; align-items: center; padding: 12px 18px; border-top: 1px solid #e2e5ef; background: #fff; border-radius: 0 0 12px 12px; flex-wrap: wrap; }

    /* people */
    .cr-ptable { overflow-x: auto; border: 1px solid #e2e5ef; border-radius: 10px; }
    .cr-ptable .tbl { min-width: 760px; }
    .ch .cr-ptable .tbl th { background: #f7f8fc; font-size: 11px; padding: 10px 8px; white-space: nowrap; }
    .ch .cr-ptable .tbl td:nth-child(3) { white-space: nowrap; }
    .ch .cr-ptable .tbl th:nth-child(n+4):nth-child(-n+8), .ch .cr-ptable .tbl td:nth-child(n+4):nth-child(-n+8) { padding-left: 4px; padding-right: 4px; }
    .cr-ptable .tbl td { padding: 10px 8px; }
    .cr-ptable .tbl th:nth-child(n+4):nth-child(-n+9), .cr-ptable .tbl td:nth-child(n+4):nth-child(-n+9) { text-align: center; }
    .cr-ptable .tbl tbody tr:last-child td { border-bottom: 0; }
    .cr-row-stop > td { background: #fdf0ee; }
    .cr-call { display: inline-flex; align-items: center; gap: 4px; }
    .cr-ord { width: 26px; height: 26px; border-radius: 7px; border: 1px solid #cfd4e3; background: #fff; display: inline-grid; place-items: center; font-size: 12.5px; color: #4b5268; }
    .cr-ord.first { background: #3f56d6; border-color: #3f56d6; color: #fff; }
    .cr-mv { display: inline-flex; flex-direction: column; }
    .cr-mv form { display: block; line-height: 0; }
    .cr-mv .mv { font-size: 9px; line-height: 1; padding: 1px 3px; }
    .cr-person { min-width: 180px; white-space: normal !important; }
    .cr-person b { font-weight: 600; }
    .cr-rel { display: block; font-size: 12px; color: #7d8399; line-height: 1.45; }
    .cr-rel-bad { color: #be123c; } .cr-rel-warn { color: #9a5b06; }
    .cr-pedit { background: #f7f9fd; }
    .cr-pform { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px 12px; }
    .cr-pform .full { grid-column: 1 / -1; }
    .cr-pform label > span:first-child { display: block; font-size: 12px; font-weight: 600; color: #7d8399; margin-bottom: 3px; }
    .cr-togs { display: flex; flex-wrap: wrap; gap: 6px; }
    .cr-tog { display: inline-flex; align-items: center; gap: 6px; border: 1px solid #cfd4e3; border-radius: 8px; padding: 6px 10px; font-size: 13px; font-weight: 500; background: #fff; cursor: pointer; }
    .cr-tog input[type=checkbox] { width: 16px; height: 16px; accent-color: #3f56d6; }
    .cr-cleared { margin: 0; display: flex; gap: 6px 18px; flex-wrap: wrap; font-size: 13px; color: #4b5268; }
    .cr-cleared b { color: #171b2b; font-weight: 600; }
    .cr-cleared .cr-bad, .cr-cleared .cr-bad b { color: #b3301f; }
    .cr-group + .cr-group { border-top: 1px solid #e2e5ef; margin-top: 16px; padding-top: 14px; }
    .cr-group-t { margin: 0 0 12px; font-size: 12px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #7d8399; }
    .dark .cr-group + .cr-group { border-color: rgb(255 255 255 / .1); }
    .cr-acct { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 8px 22px; align-items: center; padding: 14px 18px; border: 1px solid #dfe3ee; border-radius: 12px; background: #f7f8fc; }
    .cr-acct-no span { display: block; font-size: 11.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #7d8399; }
    .cr-acct-no b { display: block; font-size: 30px; font-weight: 800; color: #3f56d6; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .cr-acct-no b.none { font-size: 18px; color: #7d8399; font-weight: 600; }
    .cr-acct-who { display: flex; flex-direction: column; gap: 2px; font-size: 13.5px; color: #4b5268; min-width: 0; }
    .cr-acct-who b { color: #171b2b; font-weight: 700; }
    .cr-acct-act { display: flex; gap: 8px; align-items: center; }
    .cr-acct-form { display: flex; flex-direction: column; gap: 10px; }
    .cr-acct-row { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; font-size: 13.5px; }
    .cr-acct-row > span { flex: 1 1 260px; align-self: center; }
    .cr-money { display: flex; align-items: center; gap: 6px; } .cr-money > span { color: #7d8399; font-weight: 600; }
    @media (max-width: 700px) { .cr-acct { grid-template-columns: minmax(0, 1fr); } }
    .cr-bal { padding: 4px 10px; border-radius: 999px; font-size: 12.5px; font-weight: 700; white-space: nowrap; }
    .cr-bal.owed { background: #fff1e6; color: #b45309; } .cr-bal.paid { background: #e7f6ec; color: #15803d; }
    /* The account sheet. */
    .ch .msg-box.cr-sheet { width: min(640px, 100%); padding: 0; display: flex; flex-direction: column; }
    .cr-sheet-h { display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; padding: 18px 18px 16px; border-bottom: 1px solid #e7e9f0; }
    .cr-sheet-body { padding: 16px 18px 20px; display: flex; flex-direction: column; gap: 16px; }
    .cr-sheet-k { display: block; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #7d8399; }
    .cr-sheet-h h2 { margin: 2px 0 0; display: flex; flex-direction: column; gap: 4px; }
    .cr-sheet-h h2 b { font-size: 34px; font-weight: 800; color: #171b2b; font-variant-numeric: tabular-nums; line-height: 1.05; letter-spacing: .01em; }
    .cr-sheet-h h2 span { font-size: 13.5px; font-weight: 600; color: #171b2b; }
    .cr-sheet-h > div:first-child { flex: 1 1 260px; min-width: 0; }
    .cr-sheet-act { display: flex; gap: 8px; flex-shrink: 0; }
    .cr-sheet-act [data-copy-number] { min-width: 108px; justify-content: center; text-align: center; }
    .cr-sheet-hint { margin: 0; display: flex; align-items: center; gap: 12px; padding: 8px 12px; border-radius: 10px; background: #e8ebfb; color: #3f56d6; font-size: 12.5px; font-weight: 600; line-height: 1.5; }
    .cr-sheet-hint b { font-size: 14px; font-weight: 800; letter-spacing: .02em; }
    .cr-keypad { flex: none; }
    .cr-tiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
    .cr-tile { display: flex; flex-direction: column; gap: 2px; padding: 10px 12px; border: 1px solid #e3e6ef; border-radius: 10px; }
    .cr-tile span { font-size: 11.5px; font-weight: 500; color: #7d8399; }
    .cr-tile b { font-size: 18px; font-weight: 700; color: #171b2b; font-variant-numeric: tabular-nums; }
    .cr-tile b.none { font-size: 15px; color: #7d8399; font-weight: 600; padding: 2px 0; }
    .cr-tile small { font-size: 11.5px; color: #7d8399; }
    .cr-sheet-s { display: flex; flex-direction: column; gap: 6px; }
    .cr-sheet-s h3 { margin: 0; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #7d8399; }
    .cr-sheet-sh { display: flex; justify-content: space-between; align-items: center; gap: 10px; }
    .cr-sheet-tw { overflow-x: auto; }
    .cr-sheet-t { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    .cr-sheet-t th { text-align: left; font-size: 10.5px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #7d8399; padding: 6px 7px; border-bottom: 1px solid #e3e6ef; white-space: nowrap; }
    .cr-sheet-t td { padding: 8px 7px; border-bottom: 1px solid #e7e9f0; }
    .cr-sheet-t tbody td:first-child { font-weight: 600; } .cr-sheet-t tbody td:first-child .faint { font-weight: 400; font-size: 11.5px; }
    .cr-sheet-t .r { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .cr-sheet-t td:nth-child(2), .cr-sheet-t td:nth-child(3) { white-space: nowrap; }
    .cr-sheet-t tfoot td { font-weight: 700; border-bottom: 0; }
    .cr-sheet-t tr.off td { color: #9aa0b4; }
    .cr-sheet-note { margin: 0; font-size: 11.5px; color: #7d8399; }
    .cr-sheet-p { margin: 0; font-size: 12.5px; }
    .cr-ledger { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; }
    .cr-ledger li { display: grid; grid-template-columns: 140px minmax(0, 1fr) auto 22px; gap: 10px; align-items: center; padding: 7px 7px; border-bottom: 1px solid #e7e9f0; font-size: 12.5px; }
    .cr-ledger li:nth-child(even) { background: #f7f8fc; }
    .cr-ledger .dt { color: #7d8399; font-variant-numeric: tabular-nums; }
    .cr-ledger .am { font-weight: 500; font-variant-numeric: tabular-nums; text-align: right; }
    .cr-ledger li.pay .am { color: #15803d; }
    .cr-x { border: 0; background: none; color: #9aa0b4; cursor: pointer; font-size: 13px; padding: 4px; border-radius: 6px; }
    .cr-x:hover { color: #be123c; background: #fde8ec; }
    .ch .cr-pay { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; align-items: start; }
    .ch .cr-pay .cr-pay-note { grid-column: 1 / -1; }
    /* The account picker. */
    .ch .msg-box.cr-pick { width: min(440px, 100%); padding: 0; display: flex; flex-direction: column; }
    .cr-pick-h { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 18px 18px 14px; border-bottom: 1px solid #e7e9f0; }
    .cr-pick-h h2 { margin: 0; font-size: 16px; font-weight: 700; color: #171b2b; }
    .cr-pick-h p { margin: 2px 0 0; font-size: 12.5px; color: #7d8399; }
    .cr-pick-b { padding: 14px 18px; display: flex; flex-direction: column; gap: 14px; }
    .cr-pick-b section { display: flex; flex-direction: column; gap: 6px; }
    .cr-pick-b h3 { margin: 0; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #7d8399; }
    .cr-pick-s { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 8px 10px; border: 1px solid #e3e6ef; border-radius: 10px; font-size: 13px; }
    .cr-pick-s small { display: block; margin-top: 2px; font-size: 11.5px; color: #7d8399; }
    .cr-pick-find { display: flex; gap: 8px; }
    .cr-pick-find .inp { flex: 1; min-width: 0; }
    .cr-pick-err { margin: 0; color: #be123c; font-size: 12.5px; font-weight: 600; }
    .cr-pick-f { display: flex; flex-direction: column; gap: 8px; margin: 0 18px; padding: 12px 0 16px; border-top: 1px solid #e7e9f0; font-size: 12.5px; color: #4b5268; }
    .cr-pick-f form:first-child { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    .cr-pick-leave { border: 0; background: none; padding: 0; color: #be123c; font: inherit; font-size: 12.5px; font-weight: 600; cursor: pointer; }
    .dark .cr-pick-h h2, .dark .cr-sheet-h h2 b, .dark .cr-sheet-h h2 span { color: #e2e8f0; } .dark .cr-pick-s { border-color: rgb(255 255 255 / .1); } .dark .cr-ledger li:nth-child(even) { background: rgb(255 255 255 / .04); }
    .ch .cr-pay .inp, .ch .cr-pay .flatpickr-wrapper { width: 100%; min-width: 0; box-sizing: border-box; }
    .cr-pay .err { display: block; margin-top: 4px; color: #be123c; font-size: 12.5px; font-weight: 600; }
    .cr-pay-b { grid-column: 1 / -1; display: flex; justify-content: flex-end; gap: 8px; }
    @media (max-width: 700px) { .cr-tiles { grid-template-columns: minmax(0, 1fr); } .ch .cr-pay { grid-template-columns: minmax(0, 1fr); } }
    .dark .cr-sheet-h h2 span, .dark .cr-tile b { color: #e2e8f0; } .dark .cr-tile { border-color: rgb(255 255 255 / .1); } .dark .cr-sheet-hint { background: rgb(63 86 214 / .2); color: #c7d0ff; }
    .dark .cr-acct { background: rgb(30 41 59 / .6); border-color: rgb(255 255 255 / .1); } .dark .cr-acct-who { color: #94a3b8; } .dark .cr-acct-who b { color: #e2e8f0; }
    .cr-perm { display: grid; grid-template-columns: minmax(0, 1.4fr) auto minmax(0, 1fr); gap: 8px 14px; align-items: center; padding: 10px 0; border-bottom: 1px solid #f0f1f5; }
    .cr-perm:last-child { border-bottom: 0; }
    .cr-perm-t { font-weight: 600; font-size: 14px; }
    .cr-perm-d { font-size: 12.5px; color: #7d8399; }
    .cr-perm-e { grid-template-columns: minmax(0, 1.2fr) auto 150px minmax(0, 1fr); }
    .cr-perm .cr-inp { min-height: 34px; padding: 6px 9px; font-size: 13.5px; }
    .cr-perm .flatpickr-wrapper, .cr-perm .cr-date { width: 100%; }
    @media (max-width: 700px) {
        .cr-perm, .cr-perm-e { grid-template-columns: minmax(0, 1fr) auto; }
        .cr-perm > :nth-child(3), .cr-perm-e > :nth-child(4) { grid-column: 1 / -1; }
    }
    /* The month: three numbers, then a box per weekday. */
    .cr-att-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
    .cr-att-stats { display: flex; gap: 22px; flex-wrap: wrap; }
    .cr-att-stats div { display: flex; flex-direction: column; }
    .cr-att-stats b { font-size: 20px; font-weight: 800; color: #171b2b; line-height: 1.2; font-variant-numeric: tabular-nums; }
    .cr-att-stats span { font-size: 12px; color: #7d8399; }
    .cr-cal { display: grid; grid-template-columns: repeat(5, minmax(0, 84px)); gap: 4px; }
    .cr-cal-h { font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #7d8399; text-align: center; padding-bottom: 2px; }
    .cr-cd { display: flex; flex-direction: column; gap: 1px; min-height: 40px; padding: 4px 6px; border: 1px solid #dfe3ee; border-radius: 6px; background: #fff; font-size: 11.5px; }
    .cr-cd i { font-style: normal; font-size: 11px; font-weight: 600; color: #7d8399; }
    .cr-cd span { font-weight: 600; color: #4b5268; }
    .cr-cd.in { background: #e3f4ea; border-color: #e3f4ea; } .cr-cd.in span { color: #167a43; } .cr-cd.in i { color: #3f7a57; }
    .cr-cd.absent { background: #fbe7e3; border-color: #fbe7e3; } .cr-cd.absent span { color: #b3301f; } .cr-cd.absent i { color: #a45a4e; }
    .cr-cd.today span { color: #171b2b; font-weight: 500; }
    .cr-cd.closed { background: #f3f4f8; border-style: dashed; }
    @media (max-width: 520px) { .cr-cal { grid-template-columns: repeat(5, minmax(0, 1fr)); } }
    .dark .cr-cd { background: transparent; border-color: rgb(255 255 255 / .12); } .dark .cr-cd.in { background: #18352a; border-color: #18352a; } .dark .cr-cd.in span { color: #5fd08e; } .dark .cr-cd.absent { background: #3d1f1a; border-color: #3d1f1a; } .dark .cr-cd.absent span { color: #f08a78; } .dark .cr-att-stats b { color: #e2e8f0; }

    /* Notes & comments. */
    .cr-nf { display: flex; gap: 6px; flex-wrap: wrap; }
    .cr-nf-c { padding: 3px 11px; border: 1px solid #d5d9e5; border-radius: 999px; background: #fff; font: inherit; font-size: 12.5px; font-weight: 600; color: #171b2b; cursor: pointer; }
    .cr-nf-c.on { background: #171b2b; border-color: #171b2b; color: #fff; }
    .cr-notes { display: flex; flex-direction: column; gap: 8px; }
    .cr-note { display: flex; flex-direction: column; gap: 4px; padding: 9px 12px; border: 1px solid #e3e6ef; border-radius: 8px; background: #f7f8fc; }
    .cr-note-m { font-size: 11.5px; color: #7d8399; }
    .cr-note p { margin: 0; font-size: 13.5px; color: #171b2b; white-space: pre-line; }
    .cr-note-f { display: flex; gap: 8px; align-items: center; }
    .cr-note-f select { flex: 0 0 100px; } .cr-note-f .inp[name=body] { flex: 1 1 auto; min-width: 0; }
    @media (max-width: 560px) { .cr-note-f { flex-wrap: wrap; } .cr-note-f .inp[name=body] { flex-basis: 100%; order: 3; } }
    .dark .cr-nf-c { background: transparent; color: #e2e8f0; border-color: rgb(255 255 255 / .15); } .dark .cr-nf-c.on { background: #e2e8f0; color: #171b2b; } .dark .cr-note { background: rgb(255 255 255 / .04); border-color: rgb(255 255 255 / .1); } .dark .cr-note p { color: #e2e8f0; }

    /* Enrollment history. */
    .cr-enote { display: flex; flex-direction: column; gap: 3px; padding-bottom: 6px; }
    .cr-enote-k { font-size: 12px; font-weight: 600; color: #7d8399; }
    .cr-enote p { margin: 0; font-size: 13.5px; color: #171b2b; } .cr-enote p.faint { color: #7d8399; } .cr-enote small { font-size: 12px; color: #7d8399; }
    .cr-enote-f { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; } .cr-enote-f .inp { flex: 1 1 260px; }
    .cr-hist { display: flex; flex-direction: column; }
    .cr-hist-r { display: grid; grid-template-columns: 100px minmax(0, 1fr); gap: 12px; padding: 8px 0; border-bottom: 1px solid #eceef4; font-size: 13px; color: #171b2b; }
    .cr-hist-r:last-child { border-bottom: 0; }
    .cr-hist-d { font-size: 12.5px; color: #7d8399; }
    .dark .cr-enote p, .dark .cr-hist-r { color: #e2e8f0; } .dark .cr-hist-r { border-color: rgb(255 255 255 / .08); }

    /* The checklist: the paper, its state, the day it was signed. */
    .cr-doc { display: grid; grid-template-columns: minmax(0, 1fr) 110px 150px; gap: 10px; align-items: center; font-size: 13.5px; padding: 9px 0; border-bottom: 1px solid #eceef4; }
    .cr-doc:last-of-type { border-bottom: 0; }
    .cr-doc-t { display: flex; flex-direction: column; gap: 1px; min-width: 0; }
    .cr-doc-t b { font-weight: 600; color: #171b2b; } .cr-doc-t b a { color: inherit; text-decoration: underline; text-decoration-color: #c9cfe0; text-underline-offset: 3px; }
    .cr-doc-t small { font-size: 12px; color: #7d8399; }
    .cr-doc-s { justify-self: start; padding: 2px 8px; border-radius: 6px; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .cr-doc-s.ok { background: #e3f4ea; color: #167a43; } .cr-doc-s.warn { background: #fdf1dc; color: #9a5b06; } .cr-doc-s.bad { background: #fbe7e3; color: #b3301f; } .cr-doc-s.miss { background: #fdf1dc; color: #9a5b06; }
    .cr-doc-d { font-size: 12.5px; color: #7d8399; white-space: nowrap; }
    .cr-doc-note { margin: 10px 0 0; font-size: 12.5px; color: #7d8399; }
    .cr-doc-e { display: grid; grid-template-columns: minmax(0, 1fr) 130px 150px 150px; gap: 10px; align-items: center; padding: 7px 0; border-bottom: 1px solid #eceef4; font-size: 13.5px; }
    .cr-doc-e b { font-weight: 600; }
    .cr-doc-eh { padding: 0 0 4px; font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #7d8399; }
    .cr-doc-up { justify-content: center; cursor: pointer; overflow: hidden; white-space: nowrap; }
    .cr-doc-e .flatpickr-wrapper, .cr-doc-e .cr-inp { width: 100%; min-width: 0; }
    @media (max-width: 700px) { .cr-doc { grid-template-columns: minmax(0, 1fr) auto; } .cr-doc-d { grid-column: 1 / -1; } .cr-doc-e { grid-template-columns: 1fr 1fr; } .cr-doc-e b { grid-column: 1 / -1; } .cr-doc-eh { display: none; } }
    .dark .cr-doc-t b { color: #e2e8f0; } .dark .cr-doc, .dark .cr-doc-e { border-color: rgb(255 255 255 / .08); }
    .cr-record { margin: 0; font-size: 12.5px; color: #7d8399; text-align: center; }
    /* Archived: read-only until restored, as its banner says — the server refuses these saves too. */
    .cr.cr-ro .cr-card-h .btn, .cr.cr-ro .cr-add, .cr.cr-ro .cr-finish, .cr.cr-ro [data-person-row] td:last-child .btn, .cr.cr-ro .cr-mv, .cr.cr-ro .cr-photo-btn, .cr.cr-ro [data-alert] .btn, .cr.cr-ro [data-document] .btn, .cr.cr-ro [data-note-form] { display: none !important; }

    /* narrow screens: the index becomes a strip of links above the cards */
    @media (max-width: 900px) {
        [data-record-header] { grid-template-columns: auto minmax(0, 1fr); }
        .cr-actions { grid-column: 1 / -1; flex-direction: row; flex-wrap: wrap; align-items: center; justify-content: flex-start; }
        .cr-body { grid-template-columns: minmax(0, 1fr); }
        .cr-index { position: sticky; top: 52px; z-index: 6; flex-direction: row; overflow-x: auto; padding: 6px; }
        .cr-card { scroll-margin-top: 116px; }
        .cr-index a { white-space: nowrap; flex: none; }
    }

    /* dark */
    .dark .cr-index, .dark .cr-card, .dark .cr-card-f { background: rgb(15 23 42); border-color: rgb(255 255 255 / .1); }
    .dark .cr-card-h { border-color: rgb(255 255 255 / .1); }
    .dark .cr-index a { color: #cbd5e1; } .dark .cr-index a:hover { background: rgb(255 255 255 / .05); }
    .dark .cr-index a.on { background: rgb(99 102 241 / .2); color: #c7d2fe; }
    .dark .cr-meta, .dark .cr-cleared { color: #94a3b8; } .dark .cr-meta b, .dark .cr-cleared b { color: #e2e8f0; }
    .dark .cr-inp, .dark .cr-seg button, .dark .cr-tog, .dark .cr-ord { background: rgb(30 41 59); border-color: rgb(255 255 255 / .15); color: #e2e8f0; }
    .dark .cr-ptable { border-color: rgb(255 255 255 / .1); } .dark .cr-ptable .tbl th { background: rgb(30 41 59); }
    .dark .cr-pedit { background: rgb(30 41 59 / .6); } .dark .cr-row-stop > td { background: rgb(190 18 60 / .12); }
    .dark .cr-chip { background: rgb(245 158 11 / .15); border-color: rgb(245 158 11 / .4); color: #fcd34d; }

    .ch .msg-dot { width: 8px; height: 8px; border-radius: 50%; background: #f59e0b; box-shadow: 0 0 0 2px #fff; display: inline-block; margin-left: 2px; }
    .ch .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    .ch .msg-back { position: fixed; inset: 0; z-index: 60; background: rgb(15 23 42 / .45); display: grid; place-items: center; padding: 16px; }
    .ch .msg-box { width: min(520px, 100%); max-height: calc(100vh - 32px); overflow: auto; padding: 20px 22px; }
    .ch .msg-stack { display: flex; flex-direction: column; gap: 12px; }
    .ch .msg-stack ul { margin-top: 2px !important; }
    .ch .msg-actions { display: flex; gap: 8px; flex-wrap: wrap; padding-top: 2px; }
    .ch .invite-slip { display: flex; gap: 14px; align-items: center; flex-wrap: wrap; }
    .ch .invite-slip img { border: 1px solid #e7e9f0; border-radius: 10px; }
    .ch .msg-code { display: flex; flex-direction: column; gap: 4px; padding: 12px 14px; border-radius: 12px; background: #f5f7ff; border: 1px dashed #b9c3f0; }
    .ch .msg-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 70; background: #1c2130; color: #fff; padding: 10px 16px; border-radius: 10px; font-size: 13.5px; font-weight: 600; box-shadow: 0 8px 24px rgb(0 0 0 / .2); }
    .ch .app-flash { background: #fff3c4 !important; transition: background .3s; }
</style>

<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('childRecord', ({ childId, csrf, open, card = null, guardianIds = [], blocked = null, sheet = false, labels = {} }) => ({
        // The family billing account sheet, and its "Copied" moment.
        sheet, copied: false,
        copyNumber(number) {
            const done = () => { this.copied = true; setTimeout(() => { this.copied = false; }, 1600); };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(number).then(done, done); return; }
            const t = document.createElement('textarea');
            t.value = number; document.body.appendChild(t); t.select();
            try { document.execCommand('copy'); } catch (e) {}
            t.remove(); done();
        },
        msg: { open: false, loading: false, busy: false, data: null, code: null, error: '', toast: '' },
        // The App parent's invite code (10 Dec 2026). changed = reload on close, so the App column shows the pick.
        invite: { open: false, busy: false, code: null, said: '', error: '', copied: false, changed: false },
        // "Only 1 parent can use the app": asked before taking it from the current app parent (11 Dec 2026).
        swap: { open: false, url: '', next: '', current: '', currentOnApp: false },

        // Which card is open for editing, whether it has unsaved changes, and
        // the section the index lights up as the page scrolls.
        card, dirty: false, guardMsg: '', active: 'child',

        init() {
            // Sent back from Messages with nobody on the app: say why here.
            if (blocked) this.messageParents();
            // A refused save comes back with its card open on what was typed.
            if (this.card) this.$nextTick(() => {
                this.goTo(this.card, false);
                // Its message, in the card, in view and focused (QA, 22 Dec 2026).
                const err = this.$el.querySelector('[data-card-error]');
                if (err) { err.scrollIntoView({ behavior: 'smooth', block: 'center' }); err.focus({ preventScroll: true }); }
            });
            this.watchSections();
            // Leaving with a card half-edited asks first.
            window.addEventListener('beforeunload', (e) => { if (this.dirty && ! window.leaveGuard?.isLeaving?.()) { e.preventDefault(); e.returnValue = ''; } });
            // iPhone and iPad never show that: links and Back ask in the app's own dialog (QA, 16 Dec 2026).
            window.leaveGuard?.add(() => this.dirty, () => { this.dirty = false; });
            this.$el.querySelectorAll('form[data-card-form]').forEach(f => f.addEventListener('submit', () => { this.dirty = false; }));
        },

        /* ---- the section index ---- */
        watchSections() {
            const cards = [...this.$el.querySelectorAll('[data-card]')];
            if (! ('IntersectionObserver' in window) || ! cards.length) return;
            const seen = new Map();
            const io = new IntersectionObserver(entries => {
                entries.forEach(e => seen.set(e.target.dataset.card, e.isIntersecting ? e.boundingClientRect.top : null));
                const visible = cards.map(c => c.dataset.card).filter(k => seen.get(k) !== null && seen.get(k) !== undefined);
                if (visible.length) this.active = visible[0];
            }, { rootMargin: '-10% 0px -60% 0px' });
            cards.forEach(c => io.observe(c));
        },
        goTo(key, smooth = true) {
            const el = document.getElementById('card-' + key);
            if (! el) return;
            this.active = key;
            el.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
        },

        /* ---- one card at a time, and an unsaved one is pointed back to ---- */
        blockedBy(next) {
            if (! this.card || this.card === next || ! this.dirty) return false;
            this.guardMsg = 'Save or cancel your changes to ' + (labels[this.card] || this.card) + ' first.';
            clearTimeout(this._guard);
            this._guard = setTimeout(() => { this.guardMsg = ''; }, 4000);
            const el = document.getElementById('card-' + this.card);
            if (el) {
                el.scrollIntoView({ behavior: 'smooth', block: 'start' });
                el.classList.remove('nudge'); void el.offsetWidth; el.classList.add('nudge');
            }
            return true;
        },
        openCard(key, focus = null) {
            if (this.blockedBy(key)) return;
            if (this.card !== key) this.dirty = false;
            this.card = key; this.guardMsg = '';
            this.$nextTick(() => {
                this.goTo(key);
                // document, not this.$el: in a method called from a click, Alpine's
                // $el is the button that was pressed, not the page.
                const form = document.querySelector('form[data-card-form="' + key + '"]');
                let field = form && (focus ? form.querySelector('[name="' + focus + '"]') : form.querySelector('input:not([type=hidden]):not([disabled]), select, textarea'));
                // A date is typed in flatpickr's own box; a choice (girl or boy) is its buttons.
                if (field && field._flatpickr && field._flatpickr.altInput) field = field._flatpickr.altInput;
                else if (field && field.type === 'hidden') field = field.closest('.cr-f')?.querySelector('button, input:not([type=hidden])');
                if (field) setTimeout(() => field.focus({ preventScroll: true }), 250);
            });
        },
        cancelCard() {
            const form = document.querySelector('form[data-card-form="' + this.card + '"]');
            if (form) {
                form.reset();
                // reset() writes no events: the date boxes, the day toggles and
                // the girl/boy buttons are told to show the saved values again.
                form.querySelectorAll('input').forEach(i => {
                    if (i._flatpickr) i._flatpickr.setDate(i.defaultValue || null, false);
                    if (i.type === 'checkbox') i.dispatchEvent(new Event('change'));
                });
                window.dispatchEvent(new CustomEvent('cr-reset'));
            }
            this.card = null; this.$nextTick(() => { this.dirty = false; }); this.guardMsg = '';
        },

        /* ---- the "To finish" chips' other targets ---- */
        goAddPerson() {
            if (this.blockedBy('family')) return;
            this.addPerson = true;
            this.$nextTick(() => { this.goTo('family'); setTimeout(() => this.$refs.personSearch?.focus({ preventScroll: true }), 250); });
        },
        openPerson(id, focus = null) {
            if (this.blockedBy('family')) return;
            this.personEdit = this.personEdit === id && ! focus ? null : id;
            this.$nextTick(() => {
                if (! focus) return;
                this.goTo('family');
                const field = document.querySelector('[data-person-flags="' + id + '"] [name="' + focus + '"]');
                if (field) setTimeout(() => field.focus({ preventScroll: true }), 250);
            });
        },
        // A "To finish" chip for a paper: the checklist opens in Edit on its row.
        openDoc(kind) {
            this.openCard('documents', 'docs[' + kind + '][signed_on]');
        },
        openRoom() {
            if (this.blockedBy('schedule')) return;
            if (this.card === 'schedule') this.cancelCard();
            this.roomForm = true;
            this.$nextTick(() => this.goTo('schedule'));
        },

        /* ---- "Message parents" (27 Nov 2026) ---- */
        // Moving on from a script asks first while a card holds unsaved
        // changes, as a link does (leave-guard.js; QA B-22).
        goOut(url) { window.leaveGuard ? window.leaveGuard.go(url) : (window.location.href = url); },
        async msgCheck() {
            const response = await fetch(`/messages/check?child_id=${childId}`, { headers: this.headers() });
            if (! response.ok) throw new Error('Could not check who gets messages.');
            return response.json();
        },
        async messageParents() {
            if (this.msg.loading) return;
            this.msg.loading = true;
            try {
                const data = await this.msgCheck();
                if (data.status === 'ok') { this.goOut(data.compose); return; }
                this.msg.data = data; this.msg.code = null; this.msg.error = ''; this.msg.open = true;
                setTimeout(() => document.querySelector('[data-message-close]')?.focus(), 50);
            } catch (e) {
                // The server checks again before it opens anything.
                this.goOut(`/messages?child=${childId}`);
            } finally { this.msg.loading = false; }
        },
        msgTitle() {
            const r = this.msg.data && this.msg.data.reason;
            return r === 'no_contacts' ? 'No parents to message yet' : r === 'withdrawn' ? 'Not enrolled' : 'Parent app not set up';
        },
        async msgAction(a) {
            this.msg.busy = true; this.msg.error = '';
            try {
                const response = await fetch(a.url, { method: a.method, headers: this.headers(), body: a.method === 'GET' ? undefined : JSON.stringify(a.body || {}) });
                const data = await response.json().catch(() => ({}));
                if (! response.ok) throw new Error(data.message || 'That didn’t work — try again.');
                if (data.invite) this.msg.code = data.invite;
                if (a.key !== 'show-code') this.msgToast(data.message || 'Done');
                const fresh = await this.msgCheck();
                if (fresh.status === 'ok') { this.msg.open = false; return; }
                this.msg.data = fresh;
            } catch (e) { this.msg.error = e.message; } finally { this.msg.busy = false; }
        },
        msgToast(text) {
            this.msg.toast = text;
            clearTimeout(this._toast);
            this._toast = setTimeout(() => { this.msg.toast = ''; }, 3000);
        },
        async inviteCode(url) {
            if (this.invite.busy) return;
            Object.assign(this.invite, { busy: true, code: null, said: '', error: '', copied: false });
            try {
                // One key per person's code until it is made (B-06, see SendOnce).
                this.inviteKeys ??= {};
                this.inviteKeys[url] ??= window.sendKey();
                const response = await fetch(url, { method: 'POST', headers: this.headers(), body: JSON.stringify({ _idem: this.inviteKeys[url] }) });
                const data = await response.json().catch(() => ({}));
                if (! response.ok) throw new Error(data.message || 'That didn’t work — try again.');
                delete this.inviteKeys[url];
                this.invite.code = data.invite || null;
                this.invite.said = data.message || '';
                // A pick happened (or a code was made): the page draws it on close.
                this.invite.changed = true;
            } catch (e) { this.invite.error = e.message; } finally {
                this.invite.busy = false;
                this.invite.open = true;
                setTimeout(() => document.querySelector('[data-invite-close]')?.focus(), 50);
            }
        },
        // Nobody is the app parent yet: straight to the code. Somebody is: ask first.
        makeAppParent(url, next, current, currentOnApp) {
            if (! current) return this.inviteCode(url);
            Object.assign(this.swap, { open: true, url, next, current, currentOnApp: !! currentOnApp });
            setTimeout(() => document.querySelector('[data-swap-cancel]')?.focus(), 50);
        },
        swapConfirm() {
            this.swap.open = false;
            this.inviteCode(this.swap.url);
        },
        async inviteRegenerate() {
            if (! this.invite.code || this.invite.busy) return;
            this.invite.busy = true; this.invite.error = '';
            try {
                const response = await fetch(this.invite.code.urls.regenerate, { method: 'POST', headers: this.headers(), body: '{}' });
                const data = await response.json().catch(() => ({}));
                if (! response.ok) throw new Error(data.message || 'That didn’t work — try again.');
                this.invite.code = data.invite; this.invite.said = 'New code made — the old one no longer works.'; this.invite.copied = false;
                this.invite.changed = true;
            } catch (e) { this.invite.error = e.message; } finally { this.invite.busy = false; }
        },
        async inviteCopy() {
            try { await navigator.clipboard.writeText(this.invite.code.message); this.invite.copied = true; }
            catch (e) { this.invite.error = 'Couldn’t copy — select the code and copy it by hand.'; }
        },
        inviteClose() {
            this.invite.open = false;
            if (! this.invite.changed) return;
            window.location.hash = 'family';
            window.location.reload();
        },
        msgAddParent() { this.msg.open = false; this.goAddPerson(); },
        msgFamily() {
            this.msg.open = false;
            this.$nextTick(() => {
                this.goTo('family');
                const cells = document.querySelectorAll('[data-app-col]');
                cells.forEach(c => c.classList.add('app-flash'));
                setTimeout(() => cells.forEach(c => c.classList.remove('app-flash')), 2000);
            });
        },

        menu: false, statusMenu: false,
        panel: open || null,
        // From the status dropdown: open a step's panel and bring it into view.
        openPanel(name) {
            this.panel = name; this.statusMenu = false;
            this.$nextTick(() => document.querySelector('[data-panel="' + name + '"]')?.scrollIntoView({ behavior: 'smooth', block: 'center' }));
        },
        roomForm: false, alertForm: false, noteEdit: false,
        addPerson: false, personEdit: @js(old('_person') ? (int) old('_person') : null),
        query: '', hits: [], searching: false, relationship: 'Mother', newName: '', newPhone: '', busy: false, error: '',
        // Somebody already on file who matches the new person typed (QA, 15 Dec 2026).
        match: null,

        headers() {
            return { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' };
        },

        async searchPeople() {
            const q = this.query.trim();
            if (q.length < 2) { this.hits = []; return; }
            this.searching = true;
            try {
                const response = await fetch(`/people/search?q=${encodeURIComponent(q)}&child_id=${childId}`, { headers: this.headers() });
                this.hits = (await response.json()).people || [];
            } catch (e) { this.hits = []; } finally { this.searching = false; }
        },

        // Link somebody already on file: pick-up and emergency by default, as a new person is.
        async linkPerson(id) {
            // Linked with no Pick-up and no Emergency (QA, 15 Dec 2026): who
            // may collect a child is ticked by hand in the table, never assumed.
            await this.send(`/people/${id}/link`, { child_id: childId, relationship: this.relationship });
        },

        async createPerson() {
            if (! this.newName.trim()) { this.error = 'A name is needed.'; return; }
            if (! this.newPhone.trim()) { this.error = 'A mobile number is needed.'; return; }
            // The server's rule, said before the round trip (QA #28): ten digits, a real US area code.
            { const d = this.newPhone.replace(/\D+/g, '').replace(/^1(?=\d{10}$)/, ''); if (! /^[2-9]\d{2}[2-9]\d{6}$/.test(d)) { this.error = 'Enter a 10-digit US mobile number, like (716) 555-0134.'; return; } }
            await this.send('/people', { child_id: childId, name: this.newName.trim(), cell: this.newPhone.trim(), relationship: this.relationship, can_pickup: true, is_emergency: true });
        },
        // The match: nothing was saved. Linking them is this press, and nothing more.
        async linkMatch() { if (this.match) await this.linkPerson(this.match.match.id); },
        async createAnyway() {
            await this.send('/people', { child_id: childId, name: this.newName.trim(), cell: this.newPhone.trim(), relationship: this.relationship, can_pickup: true, is_emergency: true, create_anyway: true });
        },

        async unlinkPerson(id, name) {
            // The last legal guardian: say so before the ordinary question.
            if (guardianIds.length === 1 && guardianIds[0] === id
                && ! confirm(name + ' is the last legal guardian on this record. Removing them leaves nobody legally responsible on file. Continue?')) return;
            if (! confirm('Remove ' + name + ' from this record? They stay on file for any other child.')) return;
            await this.send(`/people/${id}/unlink`, { child_id: childId });
        },

        async send(url, body) {
            this.busy = true; this.error = '';
            try {
                const response = await fetch(url, { method: 'POST', headers: this.headers(), body: JSON.stringify(body) });
                if (response.status === 409) { const data = await response.json().catch(() => ({})); if (data.status === 'match') { this.match = data; this.busy = false; return; } }
                if (! response.ok) { const data = await response.json().catch(() => ({})); throw new Error(data.message || ('HTTP ' + response.status)); }
                this.match = null;
                window.location.reload();
            } catch (e) { this.error = e.message; this.busy = false; }
        },
    }));
});
</script>
@endsection
