<?php

namespace Tests\Feature\QA;

use App\Models\CalendarEvent;
use App\Models\Child;
use App\Models\ClosureDay;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\ParentAbsenceReport;
use App\Models\Person;
use App\Models\User;
use App\Services\ParentPortal;
use Database\Factories\ChildFactory;
use Database\Factories\ChildPersonFactory;
use Database\Factories\PersonFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * QA automation (Dec 2026) — Messages, the family app and the calendar.
 *
 *  C-20  "Message parents" on a child reaches that family's app grown-up only.
 *  M-01  A room message reaches every family in the room and nobody else; a
 *        family message only that family.
 *  M-04  A parent's app reply lands in the director's thread with the right
 *        "Seen by" line; an app absence marks the child Absent for the day on
 *        Director Attendance and the dashboard.
 *  M-02  The same send key twice is stored once and answered with the first
 *        answer (SendOnce, B-06); two different keys make two messages.
 *  CA-05 Closed days, early closes and events added on the Calendar show in
 *        the family app with the right dates and labels; removed ones go.
 *
 * A parent signs in to the app with a Sanctum token (ParentPortal::issueToken,
 * the same call the texted-code and password logins end in). Nothing leaves
 * the test: FakesOutbound records texts, pushes and emails.
 */
class MessagesQaTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private const TODAY = '2026-12-16'; // a Wednesday

    private User $admin;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY.' 09:30', config('app.timezone')));
        Storage::fake('local');
        $this->fakeOutbound();

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ray Director', 'must_change_password' => false]);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'name' => 'Mary Jo', 'classroom' => 'Toddler', 'must_change_password' => false]);
    }

    /* =================================================================
     * C-20 — "Message parents" on a child record
     * ================================================================= */

    public function test_C20_message_parents_on_the_child_record_targets_that_family_only(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $dan = $this->contact($ava, 'Dan Quill', 'Father'); // a second parent, not the App parent
        [$ben, $olivia] = $this->family('Toddler', 'Ben', 'Rowe', 'Olivia Rowe');
        $this->signIn($kate);
        $this->signIn($olivia);

        // The button on Ava's record opens Messages for Ava, and only Ava.
        $html = $this->asStaff($this->admin)->get(route('children.show', $ava))->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '/<a[^>]*href="'.preg_quote(route('messages.index', ['child' => $ava->id]), '/').'"[^>]*data-message-parents/s',
            $html,
        );
        $this->assertStringNotContainsString(route('messages.index', ['child' => $ben->id]), $html);

        // The check the button makes first: Ava's family is on the app; compose goes to Ava.
        $this->asStaff($this->admin)->getJson(route('messages.check', ['child_id' => $ava->id]))
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('compose', route('messages.index', ['child' => $ava->id]));

        // The composer is addressed to Ava's family — the App parent, not Olivia.
        $start = $this->asStaff($this->admin)->get(route('messages.index', ['child' => $ava->id]))->assertOk()->viewData('startWith');
        $this->assertSame($ava->id, $start['child_id']);
        $this->assertSame('app', $start['via']);
        $this->assertSame('Kate Quill (Mother)', $start['app']);
        $this->assertSame(1, $start['onApp']);
        $this->assertStringNotContainsString('Olivia', json_encode($start));
    }

    public function test_C20_sending_from_the_child_record_reaches_only_that_familys_app_parent(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $dan = $this->contact($ava, 'Dan Quill', 'Father');
        [$ben, $olivia] = $this->family('Toddler', 'Ben', 'Rowe', 'Olivia Rowe');
        $kateToken = $this->signIn($kate);
        $oliviaToken = $this->signIn($olivia);
        $this->clearOutbound();

        $threadId = $this->asStaff($this->admin)->postJson(route('messages.store'), [
            'to' => 'family', 'child_id' => $ava->id, 'body' => 'C20: Ava needs a spare hat tomorrow.',
        ])->assertOk()->assertJsonPath('summary', '1 delivered · 1 skipped')->json('thread_id');

        // Stored once, in Ava's Room conversation, addressed to Kate by name.
        $message = Message::sole();
        $thread = MessageThread::findOrFail($threadId);
        $this->assertSame([MessageThread::ROOM, $ava->id], [$thread->kind, $thread->child_id]);
        $this->assertSame([['name' => 'Kate Quill', 'rel' => 'Mother']], $message->sent_to);
        $this->assertSame('not the app parent', $message->skipped[0]['why']);

        // Out of the building: one push, to Kate only; no texts at all.
        $this->assertCount(1, $this->pushes);
        $this->assertSame([$kate->id], $this->pushes[0]['people']);
        $this->assertSame([], $this->texts);

        // What each family's app shows.
        $kateThreads = $this->asParent($kateToken)->getJson('/api/parent/threads')->assertOk()->json('threads');
        $this->assertCount(1, $kateThreads);
        $this->assertSame($ava->id, $kateThreads[0]['child']['id']);
        $this->assertSame('C20: Ava needs a spare hat tomorrow.', $kateThreads[0]['last_message']['preview']);
        $this->assertSame(1, $kateThreads[0]['unread']);
        $this->asParent($kateToken)->getJson("/api/parent/threads/{$threadId}")->assertOk()
            ->assertJsonPath('messages.0.body', 'C20: Ava needs a spare hat tomorrow.');

        $this->assertSame([], $this->asParent($oliviaToken)->getJson('/api/parent/threads')->assertOk()->json('threads'));
        $this->asParent($oliviaToken)->getJson("/api/parent/threads/{$threadId}")->assertNotFound();

        // Dan is on the record but not the App parent: he never gets a token, so no app view at all.
        $this->assertTrue(app(ParentPortal::class)->children($dan)->isEmpty());
    }

    /* =================================================================
     * M-01 — a room, and one family
     * ================================================================= */

    public function test_M01_a_room_message_reaches_every_family_in_the_room_and_no_one_else(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        [$ben, $olivia] = $this->family('Toddler', 'Ben', 'Rowe', 'Olivia Rowe');
        [$cara, $nina] = $this->family('Infant', 'Cara', 'Stone', 'Nina Stone');
        $tokens = [$kate->id => $this->signIn($kate), $olivia->id => $this->signIn($olivia), $nina->id => $this->signIn($nina)];
        $this->clearOutbound();

        $this->asStaff($this->admin)->postJson(route('messages.store'), [
            'to' => 'room', 'room' => 'Toddler', 'body' => 'M01: Toddlers are painting tomorrow, send a spare shirt.',
        ])->assertOk()->assertJsonPath('summary', '2 families · 2 delivered · 0 skipped');

        // One conversation per Toddler family; nothing for the Infant room.
        $this->assertEqualsCanonicalizing([$ava->id, $ben->id], MessageThread::where('kind', MessageThread::ROOM)->pluck('child_id')->all());
        $this->assertSame(2, Message::count());

        // Texts: Kate and Olivia, never Nina.
        $this->assertCount(1, $this->textsTo($kate->cell));
        $this->assertCount(1, $this->textsTo($olivia->cell));
        $this->assertSame([], $this->textsTo($nina->cell));

        // Pushes: Kate and Olivia, never Nina.
        $pushed = collect($this->pushes)->flatMap(fn ($p) => $p['people'])->unique()->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$kate->id, $olivia->id], $pushed);

        // The app: each Toddler parent sees their own child's conversation, the Infant parent nothing.
        foreach ([[$kate, $ava], [$olivia, $ben]] as [$parent, $child]) {
            $threads = $this->asParent($tokens[$parent->id])->getJson('/api/parent/threads')->assertOk()->json('threads');
            $this->assertCount(1, $threads, $parent->name.' sees one conversation');
            $this->assertSame($child->id, $threads[0]['child']['id']);
            $this->assertSame('M01: Toddlers are painting tomorrow, send a spare shirt.', $threads[0]['last_message']['preview']);
        }
        $this->assertSame([], $this->asParent($tokens[$nina->id])->getJson('/api/parent/threads')->assertOk()->json('threads'));

        // And one Toddler family cannot open the other's conversation.
        $bens = MessageThread::where('child_id', $ben->id)->value('id');
        $this->asParent($tokens[$kate->id])->getJson("/api/parent/threads/{$bens}")->assertNotFound();
    }

    public function test_M01_a_message_to_one_family_reaches_only_that_family(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        [$ben, $olivia] = $this->family('Toddler', 'Ben', 'Rowe', 'Olivia Rowe');
        [$cara, $nina] = $this->family('Infant', 'Cara', 'Stone', 'Nina Stone');
        $kateToken = $this->signIn($kate);
        $oliviaToken = $this->signIn($olivia);
        $ninaToken = $this->signIn($nina);
        $this->clearOutbound();

        $this->asStaff($this->teacher)->postJson(route('messages.store'), [
            'to' => 'family', 'child_id' => $ben->id, 'body' => 'M01: Ben ate all his lunch.',
        ])->assertOk()->assertJsonPath('summary', '1 delivered');

        $this->assertSame([$ben->id], MessageThread::pluck('child_id')->all());
        $this->assertSame([], $this->texts);
        $this->assertCount(1, $this->pushes);
        $this->assertSame([$olivia->id], $this->pushes[0]['people']);

        $threads = $this->asParent($oliviaToken)->getJson('/api/parent/threads')->assertOk()->json('threads');
        $this->assertCount(1, $threads);
        $this->assertSame('M01: Ben ate all his lunch.', $threads[0]['last_message']['preview']);
        $this->assertSame([], $this->asParent($kateToken)->getJson('/api/parent/threads')->assertOk()->json('threads'));
        $this->assertSame([], $this->asParent($ninaToken)->getJson('/api/parent/threads')->assertOk()->json('threads'));
    }

    /* =================================================================
     * M-04 — a parent replies, and reports an absence, from the app
     * ================================================================= */

    public function test_M04_a_parents_app_reply_shows_in_the_directors_thread_with_the_seen_by_label(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $token = $this->signIn($kate);

        $threadId = $this->asStaff($this->admin)->postJson(route('messages.store'), [
            'to' => 'family', 'child_id' => $ava->id, 'body' => 'Is Ava coming on Friday?',
        ])->assertOk()->json('thread_id');

        $this->asParent($token)->postJson("/api/parent/threads/{$threadId}/messages", ['body' => 'Yes, see you Friday!'])
            ->assertCreated()
            ->assertJsonPath('message.from.type', 'parent')
            ->assertJsonPath('message.from.is_me', true);

        // Waiting on the director and the Toddler teacher.
        $this->assertSame(1, MessageThread::unreadFor($this->admin));
        $this->assertSame(1, MessageThread::unreadFor($this->teacher));

        $json = $this->asStaff($this->admin)->getJson(route('messages.show', $threadId))->assertOk()->json();
        $this->assertSame('Seen by Toddler teachers and the director', $json['see']);
        $last = end($json['msgs']);
        $this->assertFalse($last['out']);
        $this->assertSame('Yes, see you Friday!', $last['text']);
        $this->assertStringStartsWith('Kate Quill · Today', $last['meta']);
        $this->assertStringEndsWith('· via the parent app', $last['meta']);
        $this->assertSame(0, MessageThread::unreadFor($this->admin), 'opening it marks it read');

        // The rendered Messages page carries the same label for the open thread.
        $this->asStaff($this->admin)->get(route('messages.index', ['thread' => $threadId]))->assertOk()
            ->assertSee('Seen by Toddler teachers and the director')
            ->assertSee('Yes, see you Friday!');
    }

    public function test_M04_an_app_absence_reaches_the_room_thread_and_the_family_app(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $token = $this->reportAbsenceToday($ava, $kate);

        $this->assertTrue(ParentAbsenceReport::where('child_id', $ava->id)->whereDate('absent_on', self::TODAY)->exists());
        $room = MessageThread::where('kind', MessageThread::ROOM)->where('child_id', $ava->id)->sole();
        $json = $this->asStaff($this->teacher)->getJson(route('messages.show', $room))->assertOk()->json();
        $this->assertStringContainsString('Absence: Ava will be away', end($json['msgs'])['text']);

        $this->asParent($token)->getJson("/api/parent/children/{$ava->id}/daily")->assertOk()->assertJsonPath('status.state', 'absent');
    }

    public function test_M04_an_app_absence_marks_the_child_absent_on_director_attendance(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $this->reportAbsenceToday($ava, $kate);

        $page = $this->asStaff($this->admin)->get(route('attendance.index'))->assertOk();
        $markMap = $page->viewData('markMap');

        // APP BUG (M-04): an absence reported in the family app is stored only as a
        // ParentAbsenceReport (app/Services/ParentDay.php:310, reportAbsence) and the
        // register reads Absent only from DssDayMark (app/Http/Controllers/AttendanceController.php:231,
        // the $markMap loop), so Director Attendance never shows the child Absent.
        // Suggested fix: in ParentDay::reportAbsence, also write a DssDayMark::ABSENT for each
        // date with no attendance rows (firstOrCreate, created_by null), or have the register
        // and RoomCounts read ParentAbsenceReport alongside DssDayMark. (Note the existing
        // ParentAppDayTest asserts "DSS marks are the director's, and untouched" — if that is
        // the intended rule, the register needs to read the reports instead.)
        $this->assertSame('absent', $markMap[$ava->id][self::TODAY] ?? null, 'Director Attendance shows Ava Absent today');
        $this->assertSame(1, $page->viewData('dayCounts')['absent']);
    }

    public function test_M04_an_app_absence_marks_the_child_absent_on_the_dashboard(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $this->reportAbsenceToday($ava, $kate);

        $snapshot = $this->asStaff($this->admin)->get(route('dashboard'))->assertOk()->viewData('snapshot');

        // APP BUG (M-04): the dashboard counts Absent only from DssDayMark
        // (app/Services/DashboardSnapshot.php:83, $marks) and never reads ParentAbsenceReport,
        // so a child the parent reported absent in the app sits on "still to come".
        // Suggested fix: as for Director Attendance — write a DssDayMark::ABSENT from
        // ParentDay::reportAbsence (app/Services/ParentDay.php:310), or read the reports here.
        $this->assertSame('absent', $snapshot['states'][$ava->id] ?? null, 'the dashboard shows Ava Absent');
        $this->assertSame(1, $snapshot['absent']);
    }

    /* =================================================================
     * M-02 — the send key (SendOnce middleware, B-06)
     * ================================================================= */

    public function test_M02_the_same_send_key_twice_is_stored_once_and_answered_with_the_first_answer(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $this->signIn($kate);
        $this->clearOutbound();

        $send = ['to' => 'family', 'child_id' => $ava->id, 'body' => 'M02: Picture day is Friday.'];

        $first = $this->asStaff($this->admin)->withHeader('X-Idempotency-Key', 'qa-m02-key-1')
            ->postJson(route('messages.store'), $send)->assertOk();
        $first->assertHeaderMissing('X-Send-Once');

        // Two seconds later, the same key again (a double tap, a retry).
        $this->travel(2)->seconds();
        $second = $this->asStaff($this->admin)->withHeader('X-Idempotency-Key', 'qa-m02-key-1')
            ->postJson(route('messages.store'), $send)->assertOk();

        $second->assertHeader('X-Send-Once', 'replayed');
        $this->assertSame($first->json(), $second->json(), 'the original response comes back');
        $this->assertSame(1, Message::count(), 'stored once');
        $this->assertCount(1, $this->pushes, 'pushed once');

        // The same key still holds after the 30-second "same words" window (it is kept 10 minutes).
        $this->travel(60)->seconds();
        $this->asStaff($this->admin)->withHeader('X-Idempotency-Key', 'qa-m02-key-1')
            ->postJson(route('messages.store'), $send)->assertOk()->assertHeader('X-Send-Once', 'replayed');
        $this->assertSame(1, Message::count());
    }

    public function test_M02_two_different_keys_make_two_messages(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $this->signIn($kate);
        $this->clearOutbound();

        $this->asStaff($this->admin)->withHeader('X-Idempotency-Key', 'qa-m02-a')
            ->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $ava->id, 'body' => 'M02: first note.'])->assertOk();
        $this->asStaff($this->admin)->withHeader('X-Idempotency-Key', 'qa-m02-b')
            ->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $ava->id, 'body' => 'M02: second note.'])
            ->assertOk()->assertHeaderMissing('X-Send-Once');

        $this->assertSame(['M02: first note.', 'M02: second note.'], Message::orderBy('id')->pluck('body')->all());
        $this->assertCount(2, $this->pushes);

        // The same words under a new key are a new message once the 30-second
        // "same send" window (B-06) has passed; inside it they are a repeat by design.
        $this->asStaff($this->admin)->withHeader('X-Idempotency-Key', 'qa-m02-c')
            ->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $ava->id, 'body' => 'M02: second note.'])
            ->assertOk()->assertHeader('X-Send-Once', 'replayed');
        $this->assertSame(2, Message::count());

        $this->travel(31)->seconds();
        $this->asStaff($this->admin)->withHeader('X-Idempotency-Key', 'qa-m02-d')
            ->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $ava->id, 'body' => 'M02: second note.'])
            ->assertOk()->assertHeaderMissing('X-Send-Once');
        $this->assertSame(3, Message::count());
    }

    public function test_M02_a_parents_app_reply_with_the_same_key_is_stored_once(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $token = $this->signIn($kate);
        $thread = app(ParentPortal::class)->openThread($ava, MessageThread::ROOM);

        $first = $this->asParent($token)->withHeader('X-Idempotency-Key', 'qa-m02-app')
            ->postJson("/api/parent/threads/{$thread->id}/messages", ['body' => 'Running late today'])->assertCreated();
        $second = $this->asParent($token)->withHeader('X-Idempotency-Key', 'qa-m02-app')
            ->postJson("/api/parent/threads/{$thread->id}/messages", ['body' => 'Running late today'])->assertCreated();

        $second->assertHeader('X-Send-Once', 'replayed');
        $this->assertSame($first->json('message.id'), $second->json('message.id'));
        $this->assertSame(1, Message::count());

        $this->asParent($token)->withHeader('X-Idempotency-Key', 'qa-m02-app-2')
            ->postJson("/api/parent/threads/{$thread->id}/messages", ['body' => 'Here in 10 minutes'])->assertCreated();
        $this->assertSame(2, Message::count());
    }

    /* =================================================================
     * CA-05 — the calendar in the family app
     * ================================================================= */

    public function test_CA05_calendar_entries_show_in_the_family_app_and_removed_ones_disappear(): void
    {
        [$ava, $kate] = $this->family('Toddler', 'Ava', 'Quill', 'Kate Quill');
        $token = $this->signIn($kate);

        // Added on the admin Calendar page (and one closed day from the Holidays page).
        $this->asStaff($this->admin)->post(route('calendar.store'), ['kind' => 'closed', 'title' => 'Snow day', 'starts_on' => '2027-01-13'])
            ->assertSessionHasNoErrors();
        $this->asStaff($this->admin)->post(route('calendar.store'), ['kind' => 'early_close', 'starts_on' => '2027-01-14', 'end_time' => '15:00'])
            ->assertSessionHasNoErrors();
        $this->asStaff($this->admin)->post(route('holidays.store'), ['closed_on' => '2027-01-18', 'reason' => 'Martin Luther King Jr. Day'])
            ->assertSessionHasNoErrors();
        $this->asStaff($this->admin)->post(route('calendar.store'), [
            'kind' => 'event', 'title' => 'Winter concert', 'starts_on' => '2027-01-20', 'start_time' => '10:00', 'end_time' => '11:00', 'detail' => 'In the gym.',
        ])->assertSessionHasNoErrors();
        $this->asStaff($this->admin)->post(route('calendar.store'), [
            'kind' => 'event', 'title' => 'Book fair', 'starts_on' => '2027-01-25', 'ends_on' => '2027-01-27',
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, ClosureDay::count());
        $this->assertSame(3, CalendarEvent::count());

        $events = $this->asParent($token)->getJson('/api/parent/events?month=2027-01')->assertOk()
            ->assertJsonPath('month', '2027-01')->json('events');

        $pick = fn (array $e) => array_intersect_key($e, array_flip(['date', 'end_date', 'kind', 'title', 'start_time', 'end_time', 'detail']));
        $this->assertSame([
            ['date' => '2027-01-13', 'end_date' => null, 'kind' => 'closed', 'title' => 'Snow day', 'detail' => null, 'start_time' => null, 'end_time' => null],
            ['date' => '2027-01-14', 'end_date' => null, 'kind' => 'early_close', 'title' => 'Early close', 'detail' => null, 'start_time' => null, 'end_time' => '15:00'],
            ['date' => '2027-01-18', 'end_date' => null, 'kind' => 'closed', 'title' => 'Martin Luther King Jr. Day', 'detail' => null, 'start_time' => null, 'end_time' => null],
            ['date' => '2027-01-20', 'end_date' => null, 'kind' => 'event', 'title' => 'Winter concert', 'detail' => 'In the gym.', 'start_time' => '10:00', 'end_time' => '11:00'],
            ['date' => '2027-01-25', 'end_date' => '2027-01-27', 'kind' => 'event', 'title' => 'Book fair', 'detail' => null, 'start_time' => null, 'end_time' => null],
        ], array_map($pick, $events));

        // Nothing leaks into another month.
        $this->assertSame([], $this->asParent($token)->getJson('/api/parent/events?month=2027-02')->assertOk()->json('events'));

        // Removed: the concert (Calendar page) and the snow day (reopened).
        $this->asStaff($this->admin)->delete(route('calendar.destroy', CalendarEvent::where('title', 'Winter concert')->sole()))
            ->assertSessionHasNoErrors();
        $this->asStaff($this->admin)->delete(route('holidays.destroy', ClosureDay::whereDate('closed_on', '2027-01-13')->sole()))
            ->assertSessionHasNoErrors();

        $after = $this->asParent($token)->getJson('/api/parent/events?month=2027-01')->assertOk()->json('events');
        $this->assertSame(['Early close', 'Martin Luther King Jr. Day', 'Book fair'], array_column($after, 'title'));
        $this->assertSame(['2027-01-14', '2027-01-18', '2027-01-25'], array_column($after, 'date'));

        // A changed entry shows changed: the early close moves to 14:00, the book fair to one day.
        $early = CalendarEvent::where('kind', 'early_close')->sole();
        $this->asStaff($this->admin)->put(route('calendar.update', $early), ['kind' => 'early_close', 'starts_on' => '2027-01-15', 'end_time' => '14:00'])
            ->assertSessionHasNoErrors();
        $after = $this->asParent($token)->getJson('/api/parent/events?month=2027-01')->assertOk()->json('events');
        $this->assertSame(['2027-01-15', 'early_close', '14:00'], [$after[0]['date'], $after[0]['kind'], $after[0]['end_time']]);
    }

    /* =================================================================
     * helpers
     * ================================================================= */

    /** A child in a room with one App parent (a guardian who gets texts). @return array{0: Child, 1: Person} */
    private function family(string $room, string $first, string $last, string $parentName): array
    {
        $child = ChildFactory::new()->inRoom($room)->named($first, $last)->create();
        $parent = PersonFactory::new()->create(['name' => $parentName]);
        ChildPersonFactory::new()->between($child, $parent)->appParent()->create(['relationship' => 'Mother']);

        return [$child, $parent];
    }

    /** Another grown-up on the record who gets texts but is not the App parent. */
    private function contact(Child $child, string $name, string $rel): Person
    {
        $person = PersonFactory::new()->create(['name' => $name]);
        ChildPersonFactory::new()->between($child, $person)->create(['relationship' => $rel]);

        return $person;
    }

    /** Signed in to the family app: the token the login endpoints hand back. */
    private function signIn(Person $person): string
    {
        return app(ParentPortal::class)->issueToken($person, 'QA phone');
    }

    private function reportAbsenceToday(Child $child, Person $parent): string
    {
        $token = $this->signIn($parent);

        $this->asParent($token)->postJson('/api/parent/absences', [
            'child_id' => $child->id, 'dates' => [self::TODAY], 'reason' => 'sick', 'symptoms' => ['fever'],
        ])->assertCreated()->assertJsonPath('absences.0.date', self::TODAY);

        return $token;
    }

    /**
     * A request as a parent. The guards are forgotten first: a staff actingAs
     * (or another parent's token) would otherwise still be the one signed in.
     */
    private function asParent(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withToken($token);
    }

    private function asStaff(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->actingAs($user);
    }

    private function clearOutbound(): void
    {
        $this->texts = [];
        $this->pushes = [];
        $this->emails = [];
    }
}
