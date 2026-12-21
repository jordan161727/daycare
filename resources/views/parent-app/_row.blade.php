{{-- One child on the Family app page (25 Nov 2026, with invite codes). Drawn
     by the page and again after a button (ParentAppPageController::rowAnswer),
     so a pick, an invite or a code moves the row on in place.
     $just: 'sent' | 'reminded' | null. --}}
@php
    $lan = $row['child']['lan'];
    $why = $row['problem']['why'] ?? null;
    $fix = $row['problem']['fix'] ?? null;
    $day = fn ($at) => $at?->copy()->timezone(config('app.timezone'))->format('M j');
    $palette = [['#e6eeff', '#1d4ed8'], ['#e3f4ea', '#146c3e'], ['#fff1d6', '#7a4a00'], ['#fde7e5', '#a3241a'], ['#eef0fb', '#4a52b0'], ['#ede9fe', '#5b21b6']];
    [$avBg, $avInk] = $palette[crc32($row['child']['name']) % count($palette)];
    $just ??= null;
    $family = route('children.show', ['child' => $lan]).'#family';
    $person = $row['person_id'] ? route('people.show', $row['person_id']) : $family;
    $task = $row['task'];
    $code = $row['code'] ?? null;
    $records = count($row['child']['records'] ?? [1]);
    $age = $row['child']['dob'] ? \Illuminate\Support\Carbon::parse($row['child']['dob']) : null;
    $ageText = $age ? ($age->diffInMonths(now()) < 24 ? (int) $age->diffInMonths(now()).' mo' : (int) $age->diffInYears(now()).' yrs') : null;
    $room = $row['child']['room'] === 'PreK' ? 'Pre-K' : ($row['child']['room'] ?: 'No room');
    // Only while the number stands in the way — not once they've joined.
    $digits = \App\Models\Person::digits((string) $row['cell']);
    $cellIssue = $row['contact'] && ! $row['cellOk'] && $task !== 'on'
        ? ($digits === '' ? 'No cell number' : (strlen($digits) === 7 ? 'Too short — needs the area code' : 'Not a US cell number'))
        : null;
    // "Last signed in" only when it's more than the day they joined.
    $lastIn = $row['signedInAt'] && (! $row['joinedAt'] || ! $row['signedInAt']->equalTo($row['joinedAt'])) ? 'Last signed in '.$day($row['signedInAt']) : '';
    $selectable = in_array($task, \App\Http\Controllers\ParentAppPageController::SELECTABLE, true);

    // [chip tone, chip label, hint]
    [$tone, $label, $hint] = match (true) {
        $just === 'sent' => ['acc', 'Invited by text · '.$day(now()), 'Just now'],
        $just === 'reminded' => ['acc', 'Invited by text · '.$day(now()), 'Reminded just now'],
        $task === 'on' => ['ok', 'Joined '.($day($row['joinedAt'] ?? $row['signedInAt']) ?? ''), $lastIn],
        $task === 'code' => ['acc', 'Code ready · expires '.$day($code['expires']), $row['cellOk'] ? '' : 'No text needed — share the code'],
        $task === 'expired' => ['bad', ($code['status'] ?? '') === 'locked' ? 'Code locked · regenerate' : 'Code expired · regenerate', ($code['status'] ?? '') === 'locked' ? 'Too many wrong tries' : ''],
        $task === 'nudge' => ['acc', 'Invited by text'.($row['invitedAt'] ? ' · '.$day($row['invitedAt']) : ''), $row['resendsLeft'] === 0 ? '3 reminders sent today' : ''],
        $task === 'ready' => ['mut', 'Ready to invite', $row['cellEnd'] ? 'Texts go to cell ending '.$row['cellEnd'] : ''],
        $task === 'choose' => ['warn', 'Needs a choice', 'Pick first, then generate a code'],
        $task === 'nocell' => ['warn', 'No cell number', 'Text invite needs a valid cell number'],
        $task === 'short' && $why === 'short' => ['warn', 'Number too short', 'Text invite needs a valid cell number'],
        $task === 'short' => ['warn', 'Number won’t take texts', 'Text invite needs a valid cell number'],
        $task === 'add' => ['bad', 'No parent on record', 'Add a parent or guardian to invite'],
        $fix === 'review' => ['bad', 'Restricted', 'Only restricted contacts — the director decides'],
        default => ['mut', 'Withdrawn', 'No longer enrolled'],
    };
@endphp
<tr data-row="{{ $lan }}" data-state="{{ $row['state'] }}" data-task="{{ $task }}" x-show="show(@js((string) $lan))" :class="picked.includes(@js((string) $lan)) && 'fa-sel'">
    <td class="fa-check">
        @if($selectable)
            <input type="checkbox" aria-label="Select {{ $row['child']['name'] }}" value="{{ $lan }}" data-select :checked="picked.includes(@js((string) $lan))" @change="toggle(@js((string) $lan))">
        @endif
    </td>
    <td>
        <div class="fa-who">
            <span class="fa-av" style="background: {{ $avBg }}; color: {{ $avInk }};" aria-hidden="true">{{ $row['child']['initials'] }}</span>
            <div>
                <a href="{{ route('children.show', ['child' => $lan]) }}" class="fa-name" data-child-link>{{ $row['child']['name'] }}</a>
                <div class="fa-small fa-muted">
                    {{ $room }} · @if($records > 1)<span data-dupe title="The same child is kept as {{ $records }} records — shown once here">{{ $records }} records linked</span>@else{{ $ageText ?? 'Age not on file' }}@endif
                </div>
            </div>
        </div>
    </td>
    <td class="fa-wrap">
        @if($row['contact'])
            <a href="{{ $person }}" class="fa-person" data-person-link>{{ $row['name'] }}</a>
            @if(\App\Http\Controllers\ParentAppPageController::isTest($row['name']))<span class="fa-tag">Test account</span>@endif
            <div class="fa-small fa-muted">{{ $row['relationship'] }}</div>
        @elseif($row['candidates'])
            <span class="fa-muted">Not chosen yet</span>
            <div class="fa-small fa-muted">{{ count($row['candidates']) }} grown-ups on file</div>
        @elseif($fix === 'review')
            <span class="fa-muted">Restricted contacts only</span>
        @else
            <span class="fa-muted">No parent on record</span>
        @endif
    </td>
    <td class="fa-cell">
        @if($row['contact'] && $row['cell'] && $row['cellOk'])
            <span class="fa-mono">{{ $row['cell'] }}</span>
        @elseif($row['contact'] && $row['cell'])
            <span class="fa-mono">{{ $row['cell'] }}</span>
            <div class="fa-small fa-issue">{{ $cellIssue }}</div>
        @elseif($row['contact'])
            <span class="fa-muted">—</span>
            <div class="fa-small fa-issue">{{ $cellIssue }}</div>
        @else
            <span class="fa-muted">—</span>
        @endif
    </td>
    <td class="fa-wrap">
        <span class="fa-chip fa-{{ $tone }}" data-status><span class="fa-dot" aria-hidden="true"></span>{{ $label }}</span>
    </td>
    <td class="fa-next">
        <div class="fa-step">
            @if($just === 'sent')
                <button type="button" class="fa-btn fa-btn-sm" disabled data-action="sent">Sent</button>
            @elseif($just === 'reminded')
                <button type="button" class="fa-btn fa-btn-sm" disabled data-action="reminded">Reminded</button>
            @elseif($task === 'choose')
                <div x-data="{ open: false }">
                    <button type="button" class="fa-btn fa-btn-sm" data-action="choose" @click="open = ! open" :aria-expanded="open">Pick app grown-up</button>
                    <div class="fa-picks" x-show="open" x-cloak :data-live-sync-busy="open ? '' : null" role="group" aria-label="Who should get the app for {{ $row['child']['first'] }}" style="display: none;">
                        @foreach($row['candidates'] as $c)
                            <form method="POST" action="{{ route('children.people.app-parent', ['child' => $lan, 'person' => $c['person_id']]) }}" @submit.prevent="act($el, @js((string) $lan))">@csrf
                                <input type="hidden" name="back" value="1">
                                <button type="submit" class="fa-pick" data-action="make" data-person="{{ $c['person_id'] }}" :disabled="busy[@js((string) $lan)]">{{ $c['name'] }} · {{ $c['rel'] }}</button>
                            </form>
                        @endforeach
                    </div>
                </div>
            @elseif($task === 'code')
                <button type="button" class="fa-btn fa-btn-sm fa-btn-pri" data-action="show-code" @click="showCode({{ (int) $code['id'] }}, @js((string) $lan))">Show code</button>
            @elseif($task === 'expired')
                <button type="button" class="fa-btn fa-btn-sm fa-btn-pri" data-action="regenerate" :disabled="busy[@js((string) $lan)]" @click="regen({{ (int) $code['id'] }}, @js((string) $lan))">Regenerate code</button>
            @elseif(in_array($task, ['nocell', 'short'], true))
                <button type="button" class="fa-btn fa-btn-sm fa-btn-pri" data-action="generate" :disabled="busy[@js((string) $lan)]" @click="code({{ (int) $row['child']['id'] }}, {{ (int) $row['person_id'] }}, @js((string) $lan))">Generate invite code</button>
                <a href="{{ $person }}" class="fa-link fa-small" data-action="cell">{{ $why === 'none' ? 'Add cell number' : 'Fix cell number' }}</a>
            @elseif($task === 'add')
                <a href="{{ $family }}" class="fa-btn fa-btn-sm" data-action="add">Add a parent</a>
            @elseif($task === 'ready')
                <form method="POST" action="{{ route('parent-app.invite', ['child' => $lan]) }}" @submit.prevent="act($el, @js((string) $lan))">@csrf<input type="hidden" name="_idem" value="{{ \Illuminate\Support\Str::uuid() }}" data-send-key>
                    <button type="submit" class="fa-btn fa-btn-sm fa-btn-pri" data-action="invite" :disabled="busy[@js((string) $lan)]">Send invite</button>
                </form>
                <button type="button" class="fa-link fa-small" data-action="use-code" :disabled="busy[@js((string) $lan)]" @click="code({{ (int) $row['child']['id'] }}, {{ (int) $row['person_id'] }}, @js((string) $lan))">Use a code instead</button>
            @elseif($task === 'nudge')
                @if($row['resendsLeft'] > 0)
                    <form method="POST" action="{{ route('parent-app.invite', ['child' => $lan]) }}" @submit.prevent="act($el, @js((string) $lan))">@csrf<input type="hidden" name="_idem" value="{{ \Illuminate\Support\Str::uuid() }}" data-send-key>
                        <button type="submit" class="fa-btn fa-btn-sm" data-action="resend" :disabled="busy[@js((string) $lan)]">Resend invite</button>
                    </form>
                @else
                    <button type="button" class="fa-btn fa-btn-sm" disabled data-action="limit" title="Limit reached — try again tomorrow">Try tomorrow</button>
                @endif
                <button type="button" class="fa-link fa-small" data-action="use-code" :disabled="busy[@js((string) $lan)]" @click="code({{ (int) $row['child']['id'] }}, {{ (int) $row['person_id'] }}, @js((string) $lan))">Use a code instead</button>
            @elseif($task === 'on')
                <a href="{{ $family }}" class="fa-btn fa-btn-sm" data-action="view">View family</a>
            @elseif($fix === 'review')
                <a href="{{ $family }}" class="fa-btn fa-btn-sm" data-action="review">Open family</a>
            @else
                <span class="fa-muted">—</span>
            @endif
        </div>
        @if($hint !== '')<div class="fa-small fa-muted fa-hint" data-hint>{{ $hint }}</div>@endif
    </td>
</tr>
