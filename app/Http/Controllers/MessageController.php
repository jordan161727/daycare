<?php

namespace App\Http\Controllers;

use App\Models\Child;
use App\Models\MessageThread;
use App\Services\ClassroomAssignment;
use App\Services\Messaging;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Messages — Phase 9 of docs/work.md, as Messages.dc.html draws it.
 *
 * The list down the left, the open conversation or the new message on the
 * right. A teacher sees their rooms' Room conversations and the
 * announcements; the office sees everything. Sending, replying, the
 * recipients table and ✨ Polish all answer as JSON so the page never
 * reloads mid-thought; a parent's reply arrives at inbound(), from the SMS
 * provider, with no session at all.
 */
class MessageController extends Controller
{
    public function __construct(private Messaging $messaging) {}

    public function index(Request $request)
    {
        $user = $request->user();

        // Opened from a child's record: a new message to that family, with
        // the family already chosen. Otherwise the thread asked for, or the
        // newest one.
        $child = $request->filled('child') ? Child::visibleTo($user)->find($request->integer('child')) : null;
        $via = $request->query('via') === Messaging::VIA_TEXT ? Messaging::VIA_TEXT : Messaging::VIA_APP;

        // From a child's "Message parents" with nobody on the app: back to the
        // child, where the page says why (27 Nov 2026). Text only when asked.
        if ($child && $via === Messaging::VIA_APP && $this->messaging->canMessage($child) && ! $this->messaging->reachableByApp($child)) {
            return redirect()->route('children.show', $child)->with('messageBlocked', $this->blockedReason($child));
        }

        $open =$request->filled('thread') ? MessageThread::visibleTo($user)->find($request->integer('thread')) : null;
        $open ??= $child ? null : MessageThread::visibleTo($user)->whereNotNull('last_message_at')->orderByDesc('last_message_at')->first();

        // Read before the list is built, so the list and the badge agree.
        if ($open) {
            $open->readBy($user);
        }

        $threads = $this->messaging->listFor($user);

        return view('messages.index', [
            'threads' => $threads,
            'current' => $open ? $this->messaging->payload($open, $user) : null,
            'startWith' => $child ? $this->family($child, $via) : null,
            'isAdmin' => $user->isAdmin(),
            'rooms' => $user->isAdmin() ? ClassroomAssignment::rooms() : $user->assignedClassrooms(),
            'lines' => ['classroom' => config('daycare.messages.classroom_line'), 'office' => config('daycare.messages.office_line')],
            'counts' => [
                'all' => count(array_filter($threads, fn ($t) => $t['unread'])),
                'room' => count(array_filter($threads, fn ($t) => $t['unread'] && $t['kind'] === 'room')),
                'office' => count(array_filter($threads, fn ($t) => $t['unread'] && $t['kind'] === 'office')),
                'ann' => count(array_filter($threads, fn ($t) => $t['unread'] && $t['kind'] === 'ann')),
            ],
        ]);
    }

    /** One conversation, as data, marked read. */
    public function show(Request $request, MessageThread $thread)
    {
        abort_unless(MessageThread::visibleTo($request->user())->whereKey($thread->id)->exists(), 404);
        $thread->readBy($request->user());

        return response()->json($this->messaging->payload($thread, $request->user()));
    }

    /** A reply in an open conversation. */
    public function reply(Request $request, MessageThread $thread)
    {
        abort_unless(MessageThread::visibleTo($request->user())->whereKey($thread->id)->exists(), 404);

        if ($thread->isAnnouncement() || ! $thread->child) {
            return response()->json(['message' => 'This conversation cannot be replied to.'], 422);
        }

        // The child has left (or is archived) since the conversation started:
        // the family is no longer texted, in an old thread or a new one.
        if (! $this->messaging->canMessage($thread->child)) {
            return response()->json(['message' => $thread->child->first_name.' is no longer enrolled, so the family is not texted.'], 422);
        }

        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:1600', 'required_without:media'],
            'media' => ['nullable', 'array', 'max:6'],
            'media.*.path' => ['required', 'string', 'starts_with:messages/media/'],
            'media.*.kind' => ['required', Rule::in(['photo', 'video'])],
            // Urgent on a reply too (Jordan, 23 Dec 2026): as on a new message.
            'urgent' => ['nullable', 'boolean'],
        ]);

        // Urgent: the app and a text to every parent with Texts ticked, as a
        // new urgent message does; it reaches the family if either does.
        if ($request->boolean('urgent')) {
            if (! $this->messaging->reachableByApp($thread->child) && ! $this->messaging->reachable($thread->child)) {
                return response()->json(['message' => Messaging::nobodyFor($thread->child), 'error' => 'no_reachable_recipients'], 422);
            }
            $this->messaging->sendToFamily($thread->child, $thread->kind, $data['body'] ?? null, $this->attachments($data['media'] ?? []), $request->user(), Messaging::VIA_APP, true);

            return response()->json($this->messaging->payload($thread->fresh(), $request->user()));
        }

        // Texts as before; a family nobody can text but whose App parent has
        // joined (an invite code, no cell — 27 Nov 2026) hears by the app.
        // Nobody either way: refused, not saved for no one (24 Nov 2026).
        $via = Messaging::VIA_TEXT;
        if (! $this->messaging->reachable($thread->child)) {
            if (! $this->messaging->reachableByApp($thread->child)) {
                return response()->json(['message' => Messaging::nobodyFor($thread->child), 'error' => 'no_reachable_recipients'], 422);
            }
            $via = Messaging::VIA_APP;
        }

        $this->messaging->sendToFamily($thread->child, $thread->kind, $data['body'] ?? null, $this->attachments($data["media"] ?? []), $request->user(), $via);

        return response()->json($this->messaging->payload($thread->fresh(), $request->user()));
    }

    /** A new message: to a family, a whole room, or everyone. */
    public function store(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'to' => ['required', Rule::in($user->isAdmin() ? ['family', 'room', 'everyone'] : ['family', 'room'])],
            'child_id' => ['required_if:to,family', 'nullable', 'integer'],
            'room' => ['required_if:to,room', 'nullable', Rule::in($user->isAdmin() ? ClassroomAssignment::rooms() : $user->assignedClassrooms())],
            'kind' => ['nullable', Rule::in($user->isAdmin() ? ['room', 'office'] : ['room'])],
            'body' => ['nullable', 'string', 'max:1600', 'required_without:media'],
            'media' => ['nullable', 'array', 'max:6'],
            'media.*.path' => ['required', 'string', 'starts_with:messages/media/'],
            'media.*.kind' => ['required', Rule::in(['photo', 'video'])],
            'exclude' => ['nullable', 'array'],
            'exclude.*' => ['integer'],
            // A family: the app unless "Send as text instead" (27 Nov 2026).
            'via' => ['nullable', Rule::in([Messaging::VIA_APP, Messaging::VIA_TEXT])],
            // A family: urgent goes to the app and by text too (9 Dec 2026).
            'urgent' => ['nullable', 'boolean'],
        ]);

        $media = $this->attachments($data["media"] ?? []);
        $body = $data['body'] ?? null;

        if ($data['to'] === 'family') {
            $child = Child::visibleTo($user)->find($data['child_id']);
            if (! $child) {
                return response()->json(['message' => 'That child is not one you can message.'], 422);
            }
            if (! $this->messaging->canMessage($child)) {
                return response()->json(['message' => $child->first_name.' is no longer enrolled, so the family is not texted.'], 422);
            }
            // Checked again here, whatever the page showed: nobody it would
            // reach, and it is refused rather than saved for no one. The app
            // never turns into a text by itself (27 Nov 2026).
            $via = $data['via'] ?? Messaging::VIA_APP;
            $urgent = (bool) ($data['urgent'] ?? false);
            $reached = match (true) {
                $via === Messaging::VIA_TEXT => $this->messaging->reachable($child),
                // Urgent reaches the family if either the app or a text does.
                $urgent => $this->messaging->reachableByApp($child) || $this->messaging->reachable($child),
                default => $this->messaging->reachableByApp($child),
            };
            if (! $reached) {
                return response()->json([
                    'message' => $via === Messaging::VIA_TEXT ? Messaging::nobodyFor($child) : Messaging::nobodyOnAppFor($child),
                    'error' => 'no_reachable_recipients',
                ], 422);
            }

            $message = $this->messaging->sendToFamily($child, $data['kind'] ?? MessageThread::ROOM, $body, $media, $user, $via, $urgent);

            return response()->json([
                'thread_id' => $message->thread_id,
                'summary' => $message->delivered.' delivered'.(count($message->skipped ?? []) ? ' · '.count($message->skipped).' skipped' : ''),
            ]);
        }

        if ($data['to'] === 'room') {
            // A room where no family left on the list has anybody ticked.
            $exclude = array_map('intval', $data['exclude'] ?? []);
            if ($this->messaging->childrenIn($data['room'])->reject(fn (Child $c) => in_array($c->id, $exclude, true))->doesntContain(fn (Child $c) => $this->messaging->reachable($c))) {
                return response()->json(['message' => 'Nobody in '.$data['room'].' gets texts. Tick Texts for the parents on the children’s records (Family & pick-up), then send again.'], 422);
            }

            $result = $this->messaging->sendToRoom($data['room'], $body, $media, $user, array_map('intval', $data['exclude'] ?? []));

            return response()->json(['thread_id' => $result['thread_id'], 'summary' => $result['families'].' families · '.$result['delivered'].' delivered · '.$result['skipped'].' skipped']);
        }

        if (Child::where('status', 'Active')->get()->filter(fn (Child $c) => $this->messaging->canMessage($c))->doesntContain(fn (Child $c) => $this->messaging->reachable($c))) {
            return response()->json(['message' => 'Nobody gets texts yet. Tick Texts for the parents on the children’s records (Family & pick-up), then send again.'], 422);
        }

        $result = $this->messaging->announce($body, $media, $user);

        return response()->json(['thread_id' => $result['thread_id'], 'summary' => $result['families'].' families · '.$result['delivered'].' delivered · '.$result['skipped'].' skipped']);
    }

    /** Who a message would reach, before it is sent. */
    public function recipients(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'to' => ['required', Rule::in(['family', 'room', 'everyone'])],
            'child_id' => ['nullable', 'integer'],
            'room' => ['nullable', 'string'],
        ]);

        if ($data['to'] === 'family') {
            $child = Child::visibleTo($user)->find($data['child_id'] ?? 0);

            return response()->json($child ? $this->family($child) : ['message' => 'Not found'], $child ? 200 : 404);
        }

        if ($data['to'] === 'room') {
            abort_unless($user->canAccessClassroom($data['room'] ?? null), 403);

            return response()->json(['rows' => $this->messaging->roomRows($data['room'])]);
        }

        abort_unless($user->isAdmin(), 403);

        return response()->json(['rows' => $this->messaging->everyoneRows()]);
    }

    /** The family picker: children by name, with who would get the text. */
    public function search(Request $request)
    {
        // Word by word, each against the child's first and last name and the
        // family's names, so "Ava Smith" finds Ava Smith — the whole phrase
        // against one column at a time never could (QA #24, 12 Nov 2026).
        $words = preg_split('/\s+/', trim((string) $request->query('q')), -1, PREG_SPLIT_NO_EMPTY);

        $children = Child::visibleTo($request->user())
            ->where('status', 'Active')
            ->where(function ($query) use ($words) {
                foreach (array_slice($words, 0, 5) as $word) {
                    $like = '%'.$word.'%';
                    $query->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                        ->orWhereHas('personLinks.person', fn ($p) => $p->where('name', 'like', $like)));
                }
            })
            ->orderBy('first_name')->orderBy('last_name')
            ->limit(12)
            ->get();

        return response()->json(['children' => $children->map(fn (Child $c) => $this->family($c))->values()]);
    }

    /** @return list<array{name: string, rel: string, state: string, texts: bool}> */
    private function people(Child $child, array $app, array $text): array
    {
        $onApp = collect($app['gets'])->pluck('name')->all();
        $setup = collect($app['skipped'])->where('why', 'hasn’t set up the app')->pluck('name')->all();
        $texted = collect($text['gets'])->pluck('name')->all();

        return $child->personLinks()->with('person')->get()
            ->filter(fn ($link) => $link->person)
            ->map(fn ($link) => [
                'name' => $link->person->name,
                'rel' => $link->relationship ?: 'Contact',
                'state' => match (true) {
                    filled($link->restriction) => 'never',
                    in_array($link->person->name, $onApp, true) => 'app',
                    in_array($link->person->name, $setup, true) => 'setup',
                    default => 'none',
                },
                'texts' => in_array($link->person->name, $texted, true),
            ])
            // App first, restricted last, the way the office reads them.
            ->sortBy(fn ($p) => ['app' => 0, 'setup' => 1, 'none' => 2, 'never' => 3][$p['state']])
            ->values()->all();
    }

    private function family(Child $child, string $via = Messaging::VIA_APP): array
    {
        $r = $this->messaging->recipientsFor($child);
        $a = $this->messaging->appRecipientsFor($child);

        return [
            'child_id' => $child->id,
            'child' => $child->displayName(),
            'room' => $child->classroom,
            'gets' => collect($r['gets'])->map(fn ($g) => $g['name'].' ('.$g['rel'].')')->implode(' and '),
            'skipped' => collect($r['skipped'])->map(fn ($s) => $s['name'].': '.$s['why'])->implode(' · '),
            'phones' => count($r['gets']),
            // Through the app (27 Nov 2026): the App parent, once joined.
            'via' => $via,
            'app' => collect($a['gets'])->map(fn ($g) => $g['name'].' ('.$g['rel'].')')->implode(' and '),
            'onApp' => count($a['gets']),
            'appSkipped' => collect($a['skipped'])->filter(fn ($s) => $s['why'] === 'hasn’t set up the app')->map(fn ($s) => $s['name'])->implode(' and '),
            // One chip per contact (9 Dec 2026): app = sees it in the app;
            // setup = the App parent, not joined yet; never = restricted,
            // never messaged; texts = gets the text when it's urgent.
            'people' => $this->people($child, $a, $r),
            'no_photo' => ! $child->photoConsentOnFile(),
        ];
    }

    /**
     * Before "Message parents" on a child opens anything (27 Nov 2026):
     * whether the family is on the app and, if not, why — nobody on the
     * record, or the App parent not set up yet — with what the director
     * can do about it from there. The invites are the Family app page's
     * own (texted invite, invite code); a teacher is told to ask the office.
     */
    public function check(Request $request)
    {
        $user = $request->user();
        $child = Child::visibleTo($user)->findOrFail($request->integer('child_id'));
        $first = $child->first_name;

        $answer = [
            'child' => ['id' => $child->id, 'first' => $first],
            'compose' => route('messages.index', ['child' => $child->id]),
            'canInvite' => $user->isAdmin(),
        ];

        if (! $this->messaging->canMessage($child)) {
            return response()->json($answer + ['status' => 'blocked', 'reason' => 'withdrawn', 'contacts' => [], 'actions' => [],
                'message' => $first.' is no longer enrolled, so the family is not messaged.']);
        }

        if ($this->messaging->reachableByApp($child)) {
            return response()->json($answer + ['status' => 'ok', 'reason' => null,
                'contacts' => collect($this->messaging->appRecipientsFor($child)['gets'])->map(fn ($g) => ['name' => $g['name'], 'rel' => $g['rel'], 'badge' => 'On the app', 'tone' => 'ok'])->all(),
                'actions' => []]);
        }

        return response()->json($answer + ['status' => 'blocked', 'reason' => $this->blockedReason($child)] + $this->notSetUp($child, $user->isAdmin()));
    }

    /** no_contacts: nobody on the record who could ever be messaged; app_not_setup otherwise. */
    private function blockedReason(Child $child): string
    {
        $anyone = $child->personLinks()->whereHas('person')->where(fn ($q) => $q->whereNull('restriction')->orWhere('restriction', ''))->exists();

        return $anyone ? 'app_not_setup' : 'no_contacts';
    }

    /**
     * Each grown-up on the record with where they are with the app, and the
     * next step for the App parent — the same steps as the Family app page.
     *
     * @return array{contacts: list<array>, actions: list<array>}
     */
    private function notSetUp(Child $child, bool $isAdmin): array
    {
        $links = $child->personLinks()->with('person')->get();
        $app = \App\Services\AppParent::of($links);
        $row = \App\Services\ParentAppRoster::rowFor(app(\App\Services\ParentAppRoster::class)->rows(), $child->id);
        $day = fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at)->timezone(config('app.timezone'))->format('M j') : null;
        $task = $row['task'] ?? null;
        $code = $row['code'] ?? null;

        $contacts = [];
        foreach ($links as $link) {
            $person = $link->person;
            if (! $person || filled($link->restriction)) {
                continue;
            }

            // The App parent — or, before anybody is (no cell yet), the grown-up
            // the Family app page would invite.
            $isApp = $app['link'] ? $app['link']->id === $link->id : ($row['person_id'] ?? null) === $person->id;
            [$badge, $tone] = match (true) {
                ! $isApp && $app['state'] === \App\Services\AppParent::PICK && $app['candidates']->contains('id', $link->id) => ['Could be the app parent', 'mut'],
                ! $isApp => ['Not the app parent', 'mut'],
                Messaging::onApp($person) => ['On the app', 'ok'],
                $task === 'code' => ['Invite code ready · expires '.$day($code['expires'] ?? null), 'acc'],
                $task === 'expired' => [($code['status'] ?? '') === 'locked' ? 'Invite code locked' : 'Invite expired', 'bad'],
                $person->appState() === \App\Models\Person::APP_EXPIRED => ['Invite expired', 'bad'],
                $person->appState() === \App\Models\Person::APP_INVITED => ['Invite sent'.(($row['invitedAt'] ?? null) ? ' '.$day($row['invitedAt']) : ''), 'acc'],
                default => ['Not invited', 'warn'],
            };

            $contacts[] = ['person_id' => $person->id, 'name' => $person->name, 'rel' => $link->relationship ?: 'Contact', 'appParent' => $isApp, 'badge' => $badge, 'tone' => $tone];
        }
        // The App parent first.
        usort($contacts, fn ($a, $b) => $b['appParent'] <=> $a['appParent']);

        $actions = [];
        $personId = $row['person_id'] ?? null;
        if ($isAdmin && $row && $personId) {
            // Set up by the director with an invite code — nothing here goes by text (27 Nov 2026).
            $makeCode = ['key' => 'code', 'method' => 'POST', 'url' => route('parent-app.invitations.store'), 'body' => ['child_id' => $child->id, 'person_id' => $personId]];

            $actions = match ($task) {
                'ready', 'nudge', 'nocell', 'short' => [$makeCode + ['label' => 'Generate invite code', 'primary' => true]],
                'code' => [['key' => 'show-code', 'method' => 'GET', 'url' => route('parent-app.invitations.show', $code['id']), 'label' => 'Show code', 'primary' => true]],
                'expired' => [['key' => 'regenerate', 'method' => 'POST', 'url' => route('parent-app.invitations.regenerate', $code['id']), 'label' => 'Regenerate code', 'primary' => true]],
                default => [],
            };
        }

        return [
            'contacts' => $contacts,
            'actions' => $actions,
            'choose' => $app['state'] === \App\Services\AppParent::PICK,
        ];
    }

    /** ✨ Polish: the same message with spelling, grammar and tone put right. */
    public function polish(Request $request)
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:1600']]);

        return response()->json(['text' => $this->messaging->polish($data['text'])]);
    }

    /** A photo or video for a message, kept until it is sent. */
    public function upload(Request $request)
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:102400', 'mimetypes:image/jpeg,image/png,image/gif,image/webp,image/heic,video/mp4,video/quicktime,video/webm'],
        ]);

        $file = $data['file'];
        $kind = str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'photo';
        $path = $file->store('messages/media', 'local');

        return response()->json([
            'path' => $path,
            'kind' => $kind,
            'name' => $file->getClientOriginalName(),
            'size' => round($file->getSize() / 1048576, 1).' MB',
            'url' => $this->messaging->mediaUrl($path),
        ]);
    }

    /** A photo or video, by its signed link — what a parent's phone opens. */
    public function media(Request $request)
    {
        abort_unless($request->hasValidSignature(), 403);
        $path = (string) $request->query('path');
        // A signature proves the link was made here, not that the path stays under messages/media:
        // ".." would climb out of it to any private file (QA, 24 Nov 2026).
        $climbs = str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0");
        abort_unless(! $climbs && str_starts_with($path, 'messages/media/') && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * A parent's text, from the SMS provider.
     *
     * Twilio posts From, To, Body and MediaUrlN. With the log driver nothing
     * ever arrives here, but the route exists so switching drivers is a
     * matter of pointing the provider at it.
     */
    public function inbound(Request $request)
    {
        // With Twilio on, a reply counts only with Twilio's signature, made
        // with the Auth Token. No token, no way to tell a parent from anyone
        // posting here, so nothing is taken (9 Dec 2026).
        $this->checkTwilio($request, 'A reply');

        $media = [];
        for ($i = 0; $i < (int) $request->input('NumMedia', 0); $i++) {
            if ($url = $request->input('MediaUrl'.$i)) {
                $media[] = $url;
            }
        }

        $this->messaging->inbound((string) $request->input('From'), (string) $request->input('To'), $request->input('Body'), $media);

        return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200, ['Content-Type' => 'text/xml']);
    }

    /**
     * Twilio's report on a text it took: queued, sent, delivered, or
     * undelivered/failed with an error code. Logged to twilio.log only.
     */
    public function status(Request $request)
    {
        $this->checkTwilio($request, 'A delivery report');

        $state = (string) $request->input('MessageStatus', '?');
        $code = $request->input('ErrorCode');
        \App\Services\Texter::note(in_array($state, ['failed', 'undelivered'], true) ? 'warning' : 'info',
            '[sms] Twilio status '.$request->input('MessageSid', '?').' → '.$request->input('To', '?').': '.$state.($code ? ' · error '.$code : ''));

        return response('', 204);
    }

    /** With Twilio on, only requests Twilio signed with the Auth Token. */
    private function checkTwilio(Request $request, string $what): void
    {
        // No token, no way to tell Twilio from anyone posting here, so
        // nothing is taken (9 Dec 2026).
        if (config('daycare.messages.driver') !== 'twilio') {
            return;
        }
        if (blank(config('services.twilio.token'))) {
            \App\Services\Texter::note('warning', '[sms] '.$what.' came in but TWILIO_AUTH_TOKEN is not set, so its signature cannot be checked; it was refused.');
            abort(403);
        }
        if (! $this->twilioSigned($request)) {
            \App\Services\Texter::note('warning', '[sms] '.$what.' to '.$request->fullUrl().' had a bad Twilio signature; refused. (Is the webhook URL in Twilio exactly this address, and TWILIO_AUTH_TOKEN the current token?)');
            abort(403);
        }
    }

    /** Twilio's request signature: HMAC-SHA1 of the URL and the sorted params. */
    private function twilioSigned(Request $request): bool
    {
        $params = $request->post();
        ksort($params);
        $pairs = '';
        foreach ($params as $key => $value) {
            $pairs .= $key.$value;
        }

        // Twilio signs the address it called. Behind a tunnel or proxy (ngrok,
        // a load balancer) the app sees http:// or another host, so the https
        // and forwarded forms are tried too. Each still needs the Auth Token,
        // so none of them lets an unsigned request in (9 Dec 2026).
        $path = $request->getRequestUri();
        $urls = array_unique(array_filter([
            $request->fullUrl(),
            preg_replace('#^http://#', 'https://', $request->fullUrl()),
            $request->header('X-Forwarded-Host') ? 'https://'.$request->header('X-Forwarded-Host').$path : null,
            $request->header('X-Original-Host') ? 'https://'.$request->header('X-Original-Host').$path : null,
        ]));

        $given = (string) $request->header('X-Twilio-Signature');
        foreach ($urls as $url) {
            if (hash_equals(base64_encode(hash_hmac('sha1', $url.$pairs, (string) config('services.twilio.token'), true)), $given)) {
                return true;
            }
        }

        return false;
    }

    /** Only what was uploaded through upload(), and only the fields the record keeps. */
    private function attachments(array $items): array
    {
        return array_values(array_map(fn ($m) => [
            'kind' => $m['kind'],
            'path' => $m['path'],
            'name' => $m['name'] ?? basename($m['path']),
            'size' => $m['size'] ?? null,
            'duration' => $m['duration'] ?? null,
        ], array_filter($items, fn ($m) => Storage::disk('local')->exists($m['path']))));
    }
}
