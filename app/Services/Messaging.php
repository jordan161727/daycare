<?php

namespace App\Services;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\ParentDevice;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Texts to families — Phase 9 of docs/work.md, as Messages.dc.html draws it.
 *
 * Three kinds of conversation. Room is about the child's day and is read by
 * the child's teachers and the office; it goes out from the Classroom line.
 * Office is tuition, DSS, enrolment — anything private — read by the office
 * only, from the Office line. An announcement goes to every family at once,
 * one-way, from the Office line; a reply to it lands as an Office
 * conversation.
 *
 * Who gets a text is never decided here. It is the "Texts" tick on each
 * person on the child's record, less anyone who replied STOP, anyone under
 * a court restriction, and anyone with no mobile number — and every one of
 * those is shown as skipped, with the reason, before the send.
 */
class Messaging
{
    public function __construct(private Texter $texter, private ParentPortal $portal, private ParentOnboarding $onboarding) {}

    /**
     * Whether a message to this child's family would reach anybody: someone
     * linked with Texts ticked, no restriction, no STOP and a mobile number.
     * Nobody, and a message is refused rather than saved for no one
     * (24 Nov 2026).
     */
    public function reachable(Child $child): bool
    {
        return $this->recipientsFor($child)['gets'] !== [];
    }

    /** The refusal when nobody in a child's family gets texts. */
    public static function nobodyFor(Child $child): string
    {
        return 'Nobody in '.$child->first_name.'’s family gets texts. Tick Texts for a parent on '
            .$child->first_name.'’s record (Family & pick-up), then send again.';
    }

    /* ---------------------------------------------------------------
     * Who it reaches through the app (27 Nov 2026)
     *
     * "Message parents" on a child goes to the app unless the office
     * chooses "Send as text instead": the child's App parent (AppParent),
     * once they have joined — a parent who joined with an invite code
     * and has no cell counts. Nobody on the app, and nothing is sent; it
     * never falls back to a text by itself.
     * --------------------------------------------------------------- */

    public const VIA_APP = 'app';

    public const VIA_TEXT = 'text';

    /** On the app: joined, whatever their invites say (Person::appState). */
    public static function onApp(?Person $person): bool
    {
        return $person !== null && ($person->app_status === Person::APP_ACTIVE || $person->app_activated_at !== null);
    }

    /**
     * One child's contacts, sorted into who sees the message in the app
     * and who doesn't, with why.
     *
     * @return array{gets: list<array{person_id: int, name: string, rel: string}>, skipped: list<array{name: string, rel: string, why: string}>}
     */
    public function appRecipientsFor(Child $child): array
    {
        $links = $child->personLinks()->with('person')->get();
        $app = AppParent::of($links)['link'];
        $gets = [];
        $skipped = [];

        foreach ($links as $link) {
            $person = $link->person;

            if (! $person) {
                continue;
            }

            $rel = $link->relationship ?: 'Contact';
            $why = match (true) {
                filled($link->restriction) => 'restricted — '.Str::limit($link->restriction, 40),
                $app?->id !== $link->id => 'not the app parent',
                ! self::onApp($person) => 'hasn’t set up the app',
                default => null,
            };

            if ($why) {
                $skipped[] = ['name' => $person->name, 'rel' => $rel, 'why' => $why];
            } else {
                $gets[] = ['person_id' => $person->id, 'name' => $person->name, 'rel' => $rel];
            }
        }

        return ['gets' => $gets, 'skipped' => $skipped];
    }

    public function reachableByApp(Child $child): bool
    {
        return $this->appRecipientsFor($child)['gets'] !== [];
    }

    /** The refusal when nobody in a child's family is on the app. */
    public static function nobodyOnAppFor(Child $child): string
    {
        return 'Nobody in '.$child->first_name.'’s family uses the '.config('daycare.parent_app.name').' app yet. '
            .'Ask the director for an invite code for '.$child->first_name.'’s app parent.';
    }

    /* ---------------------------------------------------------------
     * Who gets a text
     * --------------------------------------------------------------- */

    /**
     * One child's contacts, sorted into who gets the text and who is skipped.
     *
     * @return array{gets: list<array{person_id: int, name: string, rel: string, phone: string}>, skipped: list<array{name: string, rel: string, why: string}>}
     */
    public function recipientsFor(Child $child): array
    {
        $gets = [];
        $skipped = [];

        foreach ($child->personLinks()->with('person')->get() as $link) {
            $person = $link->person;

            if (! $person) {
                continue;
            }

            $rel = $link->relationship ?: 'Contact';
            $why = match (true) {
                ! $link->gets_texts => 'Texts not ticked',
                filled($link->restriction) => 'restricted — '.Str::limit($link->restriction, 40),
                $person->texts_stopped_at !== null => 'replied STOP',
                blank($person->cell) => 'no mobile number',
                default => null,
            };

            if ($why) {
                $skipped[] = ['name' => $person->name, 'rel' => $rel, 'why' => $why];
            } else {
                $gets[] = ['person_id' => $person->id, 'name' => $person->name, 'rel' => $rel, 'phone' => $person->cell];
            }
        }

        return ['gets' => $gets, 'skipped' => $skipped];
    }

    /** The children a text to a room would go about: active, in that room. */
    public function childrenIn(string $room): Collection
    {
        return Child::where('status', 'Active')->where('classroom', $room)->orderBy('first_name')->orderBy('last_name')->get()
            ->filter(fn (Child $child) => $this->canMessage($child))->values();
    }

    /**
     * Whether the centre still texts this child's family: Active, and not
     * past their last day. The nightly sync flips a leaver to Withdrawn, but
     * until it has run the last day is what says they have gone (QA probe
     * D20b) — and a withdrawn or archived child's family is not texted at
     * all, by a room, an announcement, a new message or a reply (D21).
     */
    public function canMessage(Child $child): bool
    {
        if ($child->status !== 'Active') {
            return false;
        }

        return ! ($child->withdrawn_on && today()->toDateString() > $child->withdrawn_on->toDateString());
    }

    /**
     * The recipients table for a room: one row per child, who gets it, who
     * is skipped, and whether a photo may be sent with them in it.
     */
    public function roomRows(string $room): array
    {
        return $this->childrenIn($room)->map(function (Child $child) {
            $r = $this->recipientsFor($child);

            return [
                'child_id' => $child->id,
                'child' => $child->displayName(),
                'gets' => $r['gets'] === [] ? 'Nobody — no one can get texts' : collect($r['gets'])->map(fn ($g) => $g['name'].' ('.$g['rel'].')')->implode(', '),
                'skip' => collect($r['skipped'])->map(fn ($s) => $s['name'].': '.$s['why'])->implode(' · '),
                'phones' => count($r['gets']),
                'skipped' => count($r['skipped']),
                // Why, by kind ("Texts not ticked", "no mobile number"…), so a
                // room's count can say what it is made of (QA #45).
                'why' => collect($r['skipped'])->map(fn ($s) => Str::before($s['why'], ' —'))->all(),
                'no_photo' => ! $child->photoConsentOnFile(),
            ];
        })->values()->all();
    }

    /** One row per room, for an announcement: families, phones, skipped. */
    public function everyoneRows(): array
    {
        $rows = [];

        foreach (ClassroomAssignment::rooms() as $room) {
            $children = $this->roomRows($room);
            $families = count(array_filter($children, fn ($c) => $c['phones'] > 0));

            $rows[] = [
                'room' => $room,
                'children' => count($children),
                'families' => $families,
                'phones' => array_sum(array_column($children, 'phones')),
                'skipped' => array_sum(array_column($children, 'skipped')),
                'reasons' => collect($children)->flatMap(fn ($c) => $c['why'])->countBy()->sortDesc()
                    ->map(fn ($n, $why) => $n.' '.$why)->implode(' · '),
            ];
        }

        return $rows;
    }

    /* ---------------------------------------------------------------
     * Threads
     * --------------------------------------------------------------- */

    /** The one conversation of this kind about this child. */
    public function threadFor(Child $child, string $kind, ?User $by = null): MessageThread
    {
        return MessageThread::firstOrCreate(
            ['kind' => $kind, 'child_id' => $child->id],
            ['classroom' => $child->classroom, 'created_by' => $by?->id],
        );
    }

    /** The list down the left, newest first, with what this person has not read. */
    public function listFor(User $user): array
    {
        $threads = MessageThread::visibleTo($user)
            ->with(['child', 'latest' => fn ($q) => $q->limit(1), 'readers' => fn ($q) => $q->where('users.id', $user->id)])
            ->whereNotNull('last_message_at')
            ->orderByDesc('last_message_at')
            ->get();

        return $threads->map(fn (MessageThread $t) => $this->row($t, $user))->values()->all();
    }

    private function row(MessageThread $t, User $user): array
    {
        $last = $t->latest->first();
        $seen = (int) ($t->readers->first()?->pivot?->last_message_id ?? 0);
        $unread = $last && $last->direction === Message::IN && $last->id > $seen;
        $head = $this->heading($t);

        return [
            'id' => $t->id,
            'kind' => $t->kind,
            'kindLabel' => $t->kind === MessageThread::ROOM ? 'Room · '.$t->classroom : MessageThread::KINDS[$t->kind],
            'name' => $head['name'],
            'ini' => $head['ini'],
            'sub' => $head['sub'],
            'when' => $this->when($t->last_message_at),
            'unread' => $unread,
            'last' => $last ? ($last->body ?: (($last->media ?? []) !== [] ? '📷 Picture message' : '')) : '',
            'search' => strtolower($head['name'].' '.$head['sub']),
        ];
    }

    /** "Daniel Ortiz" / "Ava Cruz · Toddler · Daniel Ortiz, Rosa Cruz". */
    private function heading(MessageThread $t): array
    {
        if ($t->isAnnouncement()) {
            return ['name' => $t->title ?: 'Announcement', 'ini' => 'ALL', 'sub' => 'All families'];
        }

        $child = $t->child;

        if (! $child) {
            return ['name' => $t->title ?: 'Family', 'ini' => '?', 'sub' => MessageThread::KINDS[$t->kind]];
        }

        $r = $this->recipientsFor($child);
        $names = collect($r['gets'])->pluck('name');

        if ($names->isEmpty()) {
            $names = $child->personLinks()->with('person')->get()->map(fn ($l) => $l->person?->name)->filter();
        }

        $first = $names->first() ?: $child->displayName();
        $ini = collect(explode(' ', $first))->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode('');

        return [
            'name' => $first,
            'ini' => strtoupper($ini),
            'sub' => $child->displayName().' · '.($child->classroom ?: 'No room').($names->count() > 1 ? ' · '.$names->implode(', ') : ''),
        ];
    }

    private function when($at): string
    {
        if (! $at) {
            return '';
        }
        if ($at->isToday()) {
            return $at->format('g:i A');
        }
        if ($at->isYesterday()) {
            return 'Yesterday';
        }

        return $at->format('M j');
    }

    /** Everything the open conversation shows. */
    public function payload(MessageThread $t, User $user): array
    {
        $t->loadMissing('child');
        $head = $this->heading($t);
        $kind = $t->kind;
        $room = $t->classroom ?: $t->child?->classroom;

        $msgs = $t->messages()->with(['sender', 'person'])->get()->map(function (Message $m) use ($room, $kind) {
            $who = $m->isOut()
                ? ($m->sender?->name ?? 'Office').' · '.($kind === MessageThread::ROOM ? $room : MessageThread::KINDS[$kind])
                : ($m->person?->name ?? 'Parent');
            $meta = $who.' · '.$this->stamp($m->sent_at ?? $m->created_at);

            // Which parents a family's message went to, by name (24 Nov 2026).
            $to = $m->isOut() && $kind !== MessageThread::ANNOUNCEMENT && ($m->sent_to ?? []) !== []
                ? 'To '.collect($m->sent_to)->map(fn ($r) => $r['name'].' ('.$r['rel'].')')->implode(', ')
                : null;

            if ($to !== null) {
                $meta .= ' · '.$to;
            }

            if ($m->isOut() && $kind === MessageThread::ANNOUNCEMENT) {
                $meta .= ' · '.$m->delivered.' delivered'.(count($m->skipped ?? []) ? ' · '.count($m->skipped).' skipped' : '');
            } elseif ($m->isOut() && ($m->media ?? []) !== []) {
                $meta .= ' · picture message';
            } elseif (! $m->isOut() && $m->channel === Message::APP) {
                $meta .= ' · via the parent app';
            }

            return [
                'id' => $m->id,
                'out' => $m->isOut(),
                'urgent' => (bool) $m->urgent,
                'text' => $m->body ?? '',
                'meta' => $meta,
                'to' => $to,
                'media' => collect($m->media ?? [])->map(fn ($x) => [
                    'kind' => $x['kind'] ?? 'photo',
                    'label' => ($x['kind'] ?? 'photo') === 'video' ? 'Video' : 'Photo',
                    'dur' => $x['duration'] ?? '',
                    'url' => isset($x['path']) ? $this->mediaUrl($x['path']) : ($x['url'] ?? null),
                ])->values()->all(),
            ];
        })->values()->all();

        $first = Str::before($head['name'], ' ');
        $line = $kind === MessageThread::ROOM ? config('daycare.messages.classroom_line') : config('daycare.messages.office_line');

        return [
            'id' => $t->id,
            'kind' => $kind,
            'kindLabel' => $kind === MessageThread::ROOM ? 'Room · '.$room : MessageThread::KINDS[$kind],
            'name' => $head['name'],
            'first' => $first,
            'sub' => $head['sub'],
            'see' => match ($kind) {
                MessageThread::ROOM => 'Seen by '.$room.' teachers and the director',
                MessageThread::OFFICE => 'Office only — teachers can’t see this conversation',
                default => 'Sent to everyone · one-way · replies go to Office',
            },
            'msgs' => $msgs,
            'canReply' => $kind !== MessageThread::ANNOUNCEMENT,
            'noReplyTxt' => 'Announcements are one-way. Any replies show up as Office conversations.',
            'line' => $kind === MessageThread::OFFICE
                ? 'Sent from the Office line '.$line.' · signed with your name'
                : 'Sent from the Classroom line '.$line.' · signed “'.Str::before($user->name, ' ').' · '.$room.'”',
        ];
    }

    private function stamp($at): string
    {
        if (! $at) {
            return '';
        }
        if ($at->isToday()) {
            return 'Today '.$at->format('g:i A');
        }
        if ($at->isYesterday()) {
            return 'Yesterday '.$at->format('g:i A');
        }

        return $at->format('M j, g:i A');
    }

    /* ---------------------------------------------------------------
     * Sending
     * --------------------------------------------------------------- */

    /**
     * One family, about one child — by text (the parents with Texts
     * ticked), or through the app alone (the App parent, once joined).
     */
    public function sendToFamily(Child $child, string $kind, ?string $body, array $media, User $by, string $via = self::VIA_TEXT, bool $urgent = false): Message
    {
        $thread = $this->threadFor($child, $kind, $by);
        $r = $this->recipientsFor($child);

        if ($via === self::VIA_APP) {
            $a = $this->appRecipientsFor($child);

            if (! $urgent) {
                return $this->deliver($thread, $body, $media, $by, $a['gets'], $a['skipped'], null, false);
            }

            // Urgent (9 Dec 2026): the app as usual, and a text to every
            // parent with Texts ticked, the App parent included, so it can't
            // sit unseen in an app nobody has open.
            $reached = collect($a['gets'])->pluck('name')->merge(collect($r['gets'])->pluck('name'))->all();
            $skipped = collect($r['skipped'])->reject(fn ($s) => in_array($s['name'], $reached, true))->values()->all();

            $message = $this->deliver($thread, $body, $media, $by, $a['gets'], $skipped, null, false, $r['gets'], true);
            $this->onboarding->inviteNewRecipients($child, $r['gets'], $by);

            return $message;
        }

        $message = $this->deliver($thread, $body, $media, $by, $r['gets'], $r['skipped'], null, true, [], $urgent);

        // A parent hearing from the centre for the first time gets an invite
        // to the app as a text of its own, after the message.
        $this->onboarding->inviteNewRecipients($child, $r['gets'], $by);

        return $message;
    }

    /**
     * Every family in a room, as one text each in their own conversation.
     *
     * @param  list<int>  $exclude  Children the director unticked.
     * @return array{families: int, delivered: int, skipped: int, thread_id: ?int}
     */
    public function sendToRoom(string $room, ?string $body, array $media, User $by, array $exclude = []): array
    {
        $key = (string) Str::uuid();
        $families = 0;
        $delivered = 0;
        $skipped = 0;
        $threadId = null;

        foreach ($this->childrenIn($room) as $child) {
            if (in_array($child->id, $exclude, true)) {
                continue;
            }

            $r = $this->recipientsFor($child);

            if ($r['gets'] === []) {
                continue;
            }

            $families++;
            $message = $this->deliver($this->threadFor($child, MessageThread::ROOM, $by), $body, $media, $by, $r['gets'], $r['skipped'], $key);
            $this->onboarding->inviteNewRecipients($child, $r['gets'], $by);
            $delivered += $message->delivered;
            $skipped += count($message->skipped ?? []);
            $threadId ??= $message->thread_id;
        }

        return ['families' => $families, 'delivered' => $delivered, 'skipped' => $skipped, 'thread_id' => $threadId];
    }

    /**
     * Everyone, once. A parent with children in two rooms gets one text.
     *
     * @return array{families: int, delivered: int, skipped: int, thread_id: int}
     */
    public function announce(?string $body, array $media, User $by): array
    {
        $gets = [];
        $skipped = [];
        $families = 0;
        // The child each parent is invited for, if this is their first
        // message: the first of their children the list came to.
        $childOf = [];

        foreach (Child::where('status', 'Active')->get()->filter(fn (Child $child) => $this->canMessage($child)) as $child) {
            $r = $this->recipientsFor($child);
            if ($r['gets'] !== []) {
                $families++;
            }
            foreach ($r['gets'] as $g) {
                $gets[$g['person_id']] = $g;
                $childOf[$g['person_id']] ??= $child;
            }
            foreach ($r['skipped'] as $s) {
                $skipped[$s['name'].'|'.$s['why']] = $s;
            }
        }

        $thread = MessageThread::create([
            'kind' => MessageThread::ANNOUNCEMENT,
            'title' => Str::limit(trim((string) $body) ?: 'Announcement', 48),
            'created_by' => $by->id,
        ]);

        $message = $this->deliver($thread, $body, $media, $by, array_values($gets), array_values($skipped), null);

        foreach (collect($gets)->groupBy(fn ($g) => $childOf[$g['person_id']]->id) as $group) {
            $this->onboarding->inviteNewRecipients($childOf[$group->first()['person_id']], $group->values()->all(), $by);
        }

        return ['families' => $families, 'delivered' => $message->delivered, 'skipped' => count($message->skipped ?? []), 'thread_id' => $thread->id];
    }

    /**
     * Write the message and carry it to every phone on the list.
     *
     * Signed the way the mock-up signs it — a room text with the teacher's
     * first name and the room, an office text with the sender's name — so
     * a parent knows who is talking without a number telling them.
     */
    private function deliver(MessageThread $thread, ?string $body, array $media, User $by, array $gets, array $skipped, ?string $key, bool $byText = true, array $alsoText = [], bool $urgent = false): Message
    {
        $kind = $thread->kind;
        $line = $kind === MessageThread::ROOM ? config('daycare.messages.classroom_line') : config('daycare.messages.office_line');
        $room = $thread->classroom ?: $thread->child?->classroom;

        // Everybody it reaches, once each: the app list and, when urgent,
        // the parents texted as well.
        $named = collect($gets)->merge($alsoText)->unique('person_id')->values()->all();

        $message = $thread->messages()->create([
            'direction' => Message::OUT,
            'body' => filled($body) ? trim($body) : null,
            'user_id' => $by->id,
            'media' => $media ?: null,
            'broadcast_key' => $key,
            'skipped' => $skipped ?: null,
            // Who it went to, by name — never the numbers.
            'sent_to' => array_map(fn ($g) => ['name' => $g['name'], 'rel' => $g['rel']], $named) ?: null,
            'sent_at' => now(),
            'urgent' => $urgent,
        ]);

        $text = trim((string) $body);
        if ($urgent && $text !== '') {
            $text = 'URGENT: '.$text;
        }
        $signature = $kind === MessageThread::ROOM
            ? '— '.Str::before($by->name, ' ').' · '.$room
            : '— '.$by->name.' · '.config('daycare.company.name');

        $photos = [];
        $links = [];
        foreach ($media as $item) {
            if (($item['kind'] ?? 'photo') === 'video') {
                $links[] = 'Video: '.$this->mediaUrl($item['path'], true);
            } else {
                $photos[] = $this->mediaUrl($item['path'], true);
            }
        }

        $full = implode("\n", array_filter([$text, ...$links, $signature]));

        // With the parent app replacing texts (off unless switched on), a
        // parent with the app on a phone hears by push alone and is counted
        // as reached; everybody else is texted as before.
        $appOnly = [];
        if (! $byText) {
            // Through the app: everybody on the list hears by the app, and an
            // urgent one is texted to the parents with Texts ticked as well.
            $appOnly = array_column($gets, 'person_id');
            $gets = $alsoText;
        } elseif (config('daycare.parent_app.replaces_sms')) {
            $appOnly = ParentDevice::whereIn('person_id', array_column($gets, 'person_id'))->pluck('person_id')->unique()->all();
            $gets = array_values(array_filter($gets, fn ($g) => ! in_array($g['person_id'], $appOnly, true)));
        }

        // Counted once per person: the App parent texted as well is one reached.
        $reached = array_flip($appOnly);
        foreach ($gets as $g) {
            if ($this->texter->send(Texter::e164($line) ?? $line, Texter::e164($g['phone']), $full, $photos)) {
                $reached[$g['person_id']] = true;
            }
        }
        $delivered = count($reached);

        $message->update(['delivered' => $delivered]);
        $thread->forceFill(['last_message_at' => now()])->save();
        $thread->readBy($by);

        // And the parent app, for everybody on it, whether or not they were texted.
        $this->portal->pushFor($message);

        return $message;
    }

    /** A link to a photo or video a parent can open, for a while. */
    public function mediaUrl(string $path, bool $absolute = true): string
    {
        return URL::temporarySignedRoute('messages.media', now()->addDays((int) config('daycare.messages.video_link_days', 30)), ['path' => $path], true);
    }

    /* ---------------------------------------------------------------
     * A parent's reply
     * --------------------------------------------------------------- */

    /**
     * A text that arrived on one of the lines.
     *
     * The number says who; the line says which kind of conversation. STOP is
     * honoured on the spot. Everything else lands in the family's newest
     * conversation of that kind, or opens one.
     */
    public function inbound(string $from, string $to, ?string $body, array $mediaUrls = []): ?Message
    {
        $digits = substr(Person::digits($from), -10);

        if (strlen($digits) < 7) {
            return null;
        }

        $person = Person::whereNotNull('cell')->get()->first(fn (Person $p) => substr(Person::digits($p->cell), -10) === $digits);

        if (! $person) {
            Texter::note('info', '[sms] reply from an unknown number '.$from.' ignored.');

            return null;
        }

        $word = strtoupper(trim((string) $body));

        if (in_array($word, ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT'], true)) {
            $person->forceFill(['texts_stopped_at' => now()])->save();
            Texter::note('info', '[sms] '.$from.' ('.$person->name.') replied '.$word.': no more texts to them.');

            return null;
        }

        if (in_array($word, ['START', 'YES', 'UNSTOP'], true)) {
            $person->forceFill(['texts_stopped_at' => null])->save();
            Texter::note('info', '[sms] '.$from.' ('.$person->name.') replied '.$word.': texts back on.');

            return null;
        }

        $line = fn ($n) => substr(Person::digits((string) $n), -10);
        $office = $line($to) === $line(config('daycare.messages.office_line'));
        $kind = $office ? MessageThread::OFFICE : MessageThread::ROOM;

        $children = ChildPerson::where('person_id', $person->id)->with('child')->get()
            ->map(fn ($l) => $l->child)->filter(fn ($c) => $c && $c->status === 'Active')->values();

        // One number for both lines (9 Dec 2026): the line can't say which
        // conversation, so the reply goes to the family's newest Room or
        // Office one, and with neither to Office, where teachers can't see a
        // reply that may be private.
        $shared = $line(config('daycare.messages.office_line')) === $line(config('daycare.messages.classroom_line'));
        if ($shared) {
            $thread = MessageThread::whereIn('kind', [MessageThread::ROOM, MessageThread::OFFICE])->whereIn('child_id', $children->pluck('id'))->orderByDesc('last_message_at')->first();
            $kind = $thread?->kind ?? MessageThread::OFFICE;
        } else {
            $thread = MessageThread::where('kind', $kind)->whereIn('child_id', $children->pluck('id'))->orderByDesc('last_message_at')->first();
        }

        if (! $thread) {
            $child = $children->first();
            $thread = $child
                ? $this->threadFor($child, $kind)
                : MessageThread::create(['kind' => MessageThread::OFFICE, 'title' => $person->name]);
        }

        $message = $thread->messages()->create([
            'direction' => Message::IN,
            'body' => filled($body) ? trim($body) : null,
            'person_id' => $person->id,
            'media' => $mediaUrls ? array_map(fn ($u) => ['kind' => 'photo', 'url' => $u], $mediaUrls) : null,
            'sent_at' => now(),
        ]);

        $thread->forceFill(['last_message_at' => now()])->save();
        Texter::note('info', '[sms] reply from '.$from.' ('.$person->name.') to '.$to.' → '.MessageThread::KINDS[$thread->kind].' conversation #'.$thread->id
            .($thread->child ? ' ('.$thread->child->displayName().')' : '').($mediaUrls ? ' · '.count($mediaUrls).' photo(s)' : '').($shared ? ' · shared line, newest conversation' : ''));

        return $message;
    }

    /* ---------------------------------------------------------------
     * ✨ Polish
     * --------------------------------------------------------------- */

    /**
     * The same message, with the spelling, grammar and tone put right and
     * the meaning left alone. Asks the model when there is a key, and does
     * the small fixes itself when there is not — so the button always does
     * something.
     */
    public function polish(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            return '';
        }

        if (filled(config('services.gemini.key'))) {
            try {
                $response = Http::timeout(30)
                    ->withHeaders(['x-goog-api-key' => config('services.gemini.key')])
                    ->post('https://generativelanguage.googleapis.com/v1beta/models/'.config('services.gemini.model').':generateContent', [
                        'contents' => [['parts' => [['text' => "Rewrite this text message from a daycare to a parent. Fix spelling and grammar and make the tone warm and friendly. Keep every fact and the meaning exactly the same, add nothing, keep it about the same length, and return only the rewritten message as plain text.\n\n".$text]]]],
                    ])->throw();

                $out = trim((string) data_get($response->json(), 'candidates.0.content.parts.0.text'));

                if ($out !== '') {
                    return $out;
                }
            } catch (\Throwable $e) {
                Log::warning('[messages] polish fell back to the local fixes: '.$e->getMessage());
            }
        }

        return $this->tidy($text);
    }

    /** The small fixes, done here: common misspellings, "i", "u", a capital and a full stop. */
    private function tidy(string $text): string
    {
        $fix = [
            'tomorow' => 'tomorrow', 'tommorow' => 'tomorrow', 'becuase' => 'because', 'recieve' => 'receive', 'wich' => 'which',
            'alot' => 'a lot', 'untill' => 'until', 'definately' => 'definitely', 'thier' => 'their', 'freind' => 'friend',
            'sory' => 'sorry', 'plz' => 'please', 'pls' => 'please', 'thx' => 'thanks', 'u' => 'you', 'ur' => 'your', 'i' => 'I',
            'dont' => "don't", 'cant' => "can't", 'wont' => "won't", 'didnt' => "didn't", 'im' => "I'm", 'ive' => "I've",
        ];

        $out = preg_replace_callback('/[A-Za-z\']+/u', function ($m) use ($fix) {
            $word = $m[0];
            $lower = strtolower($word);

            if (! isset($fix[$lower])) {
                return $word;
            }

            $fixed = $fix[$lower];

            return ctype_upper($word[0]) && $lower !== 'i' ? ucfirst($fixed) : $fixed;
        }, $text);

        $out = preg_replace('/\s+/', ' ', $out);
        $out = preg_replace_callback('/(^|[.!?]\s+)([a-z])/', fn ($m) => $m[1].strtoupper($m[2]), $out);

        if (! preg_match('/[.!?…]$/u', $out)) {
            $out .= '.';
        }

        return trim($out);
    }
}
