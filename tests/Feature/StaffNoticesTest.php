<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\Person;
use App\Models\User;
use App\Services\Messaging;
use App\Services\ParentPortal;
use App\Services\StaffNotices;
use Database\Factories\ChildFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * The bell (Dec 2026): parents' messages and the calendar, alongside the
 * birthdays in ChildBirthdaysTest. The office hears everything; a teacher
 * only their own rooms. In the app only.
 *
 * Thursday 10 December 2026 (no birthdays) unless a test says otherwise.
 */
class StaffNoticesTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private User $admin;

    private User $otherAdmin;

    private User $toddlerTeacher;

    private User $preschoolTeacher;

    private Child $mia;

    private Person $kate;

    protected function setUp(): void
    {
        parent::setUp();
        // The real notifier: the bell is a database row. Texts, pushes and mail stay faked.
        $this->fakeOutbound(fakeNotifications: false);
        Carbon::setTestNow('2026-12-10 09:00:00');

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ray Kader', 'must_change_password' => false]);
        $this->otherAdmin = User::factory()->create(['role' => 'admin', 'name' => 'Dana Reyes', 'must_change_password' => false]);
        $this->toddlerTeacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler', 'must_change_password' => false]);
        $this->preschoolTeacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Preschool', 'must_change_password' => false]);

        $this->mia = ChildFactory::new()->inRoom('Toddler')->named('Mia', 'Testwell')->create(['dob' => '2024-06-01']);
        $this->kate = Person::create(['name' => 'Kate Testwell', 'cell' => '585-555-0134']);
        ChildPerson::create(['child_id' => $this->mia->id, 'person_id' => $this->kate->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true, 'is_app_parent' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fromApp(string $kind, string $body): Message
    {
        $portal = app(ParentPortal::class);

        return $portal->send($this->kate, $portal->openThread($this->mia, $kind), $body, []);
    }

    private function notices(User $user, string $kind): Collection
    {
        return $user->notifications()->get()->filter(fn ($n) => ($n->data['kind'] ?? null) === $kind)->values();
    }

    /* ---- parents' messages ---- */

    public function test_a_room_message_rings_the_office_and_that_rooms_teachers_only(): void
    {
        $this->fromApp(MessageThread::ROOM, 'Mia has a cough this morning, please keep an eye on her.');

        foreach ([$this->admin, $this->otherAdmin, $this->toddlerTeacher] as $user) {
            $this->assertCount(1, $this->notices($user, 'message'));
        }
        $this->assertCount(0, $this->notices($this->preschoolTeacher, 'message'));

        $data = $this->notices($this->toddlerTeacher, 'message')->first()->data;
        $this->assertSame('New message from Kate Testwell (Mia\'s mother)', $data['title']);
        $this->assertSame('Toddler · "Mia has a cough this morning, please keep an eye on her."', $data['detail']);
        $this->assertSame(route('messages.index', ['thread' => $data['thread_id']]), $data['url']);
    }

    public function test_an_office_message_is_for_the_office_alone(): void
    {
        $this->fromApp(MessageThread::OFFICE, 'Question about my tuition bill.');

        $this->assertCount(1, $this->notices($this->admin, 'message'));
        $this->assertSame('Office · "Question about my tuition bill."', $this->notices($this->admin, 'message')->first()->data['detail']);
        $this->assertCount(0, $this->notices($this->toddlerTeacher, 'message'));
    }

    public function test_more_messages_in_one_conversation_make_one_line_that_counts_them(): void
    {
        $this->fromApp(MessageThread::ROOM, 'One');
        $this->fromApp(MessageThread::ROOM, 'Two');
        $this->fromApp(MessageThread::ROOM, 'Three');

        $lines = $this->notices($this->toddlerTeacher, 'message');
        $this->assertCount(1, $lines);
        $this->assertSame('3 new messages from Kate Testwell (Mia\'s mother)', $lines->first()->data['title']);
        $this->assertSame('Toddler · "Three"', $lines->first()->data['detail']);
    }

    public function test_opening_the_conversation_reads_its_line_and_the_next_message_starts_a_new_one(): void
    {
        $message = $this->fromApp(MessageThread::ROOM, 'Running late today.');

        $this->actingAs($this->toddlerTeacher)->getJson(route('messages.show', $message->thread_id))->assertOk();

        $this->assertSame(0, $this->toddlerTeacher->unreadNotifications()->count());
        $this->assertSame(1, $this->admin->unreadNotifications()->count(), 'Only the person who opened it has read it.');

        $this->fromApp(MessageThread::ROOM, 'Here now.');
        $this->assertSame(1, $this->toddlerTeacher->unreadNotifications()->count());
        $this->assertSame('New message from Kate Testwell (Mia\'s mother)', $this->toddlerTeacher->unreadNotifications()->first()->data['title']);
    }

    public function test_a_text_from_a_parent_rings_the_bell_too(): void
    {
        config(['daycare.messages.office_line' => '+15855550100', 'daycare.messages.classroom_line' => '+15855550199']);

        app(Messaging::class)->inbound('+15855550134', '+15855550199', 'Picking up early at 3.');

        $this->assertCount(1, $this->notices($this->toddlerTeacher, 'message'));
        $this->assertStringContainsString('Picking up early at 3.', $this->notices($this->admin, 'message')->first()->data['detail']);
    }

    public function test_the_centres_own_messages_ring_nobody(): void
    {
        $thread = app(Messaging::class)->threadFor($this->mia, MessageThread::ROOM);
        $thread->messages()->create(['direction' => Message::OUT, 'body' => 'Mia had a great day!', 'user_id' => $this->toddlerTeacher->id, 'sent_at' => now()]);

        $this->assertSame(0, DatabaseNotification::count());
    }

    /* ---- the calendar ---- */

    public function test_a_new_event_rings_everyone_but_whoever_added_it(): void
    {
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-18', 'start_time' => '09:30'])->assertRedirect();

        $this->assertCount(0, $this->notices($this->admin, 'event'));
        foreach ([$this->otherAdmin, $this->toddlerTeacher, $this->preschoolTeacher] as $user) {
            $this->assertCount(1, $this->notices($user, 'event'));
        }
        $data = $this->notices($this->toddlerTeacher, 'event')->first()->data;
        $this->assertSame('New on the calendar: Picture day', $data['title']);
        $this->assertSame('📅', $data['icon']);
        $this->assertStringStartsWith('Fri', $data['detail']);
    }

    public function test_changing_moving_and_cancelling_an_event_ring_too(): void
    {
        $event = CalendarEvent::create(['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-18', 'start_time' => '09:30']);

        $this->actingAs($this->admin)->put(route('calendar.update', $event), ['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-18', 'start_time' => '10:30']);
        $this->actingAs($this->admin)->patch(route('calendar.move', $event), ['starts_on' => '2026-12-21']);
        $this->actingAs($this->admin)->delete(route('calendar.destroy', $event));

        $titles = $this->notices($this->toddlerTeacher, 'event')->sortBy('created_at')->pluck('data.title')->all();
        $this->assertContains('Changed: Picture day', $titles);
        $this->assertContains('Cancelled: Picture day', $titles);
        $this->assertNotEmpty(array_filter($titles, fn ($t) => str_starts_with($t, 'Picture day moved to Mon')));

        // Saving it unchanged rings nobody.
        $same = CalendarEvent::create(['kind' => 'event', 'title' => 'Book fair', 'starts_on' => '2026-12-22']);
        $before = DatabaseNotification::count();
        $this->actingAs($this->admin)->put(route('calendar.update', $same), ['kind' => 'event', 'title' => 'Book fair', 'starts_on' => '2026-12-22']);
        $this->assertSame($before, DatabaseNotification::count());
    }

    public function test_closing_the_centre_rings_everyone_but_whoever_closed_it(): void
    {
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'closed', 'starts_on' => '2026-12-24', 'title' => 'Christmas Eve'])->assertRedirect();

        $this->assertCount(0, $this->notices($this->admin, 'closed'));
        $data = $this->notices($this->preschoolTeacher, 'closed')->first()->data;
        $this->assertSame('Center closed: Christmas Eve', $data['title']);
        $this->assertSame('Thursday, Dec 24', $data['detail']);
        $this->assertSame('🚫', $data['icon']);
    }

    public function test_the_morning_reminds_everyone_of_todays_events_once(): void
    {
        CalendarEvent::create(['kind' => 'event', 'title' => 'Fire drill', 'starts_on' => '2026-12-10', 'start_time' => '10:00']);
        CalendarEvent::create(['kind' => 'early_close', 'title' => 'Early close', 'starts_on' => '2026-12-10', 'end_time' => '15:00']);
        CalendarEvent::create(['kind' => 'event', 'title' => 'Next week', 'starts_on' => '2026-12-17']);

        $this->artisan('notices:morning')->assertSuccessful();
        $this->artisan('notices:morning')->assertSuccessful();

        $titles = $this->notices($this->toddlerTeacher, 'event')->pluck('data.title')->sort()->values()->all();
        $this->assertCount(2, $titles);
        $this->assertStringStartsWith('Early close today', $titles[0]);
        $this->assertStringStartsWith('Today: Fire drill', $titles[1]);
        $this->assertCount(2, $this->notices($this->admin, 'event'), 'The morning reminder is for the office too.');
    }

    /* ---- the bell ---- */

    public function test_the_bell_feed_lists_the_newest_with_the_unread_count(): void
    {
        $this->fromApp(MessageThread::ROOM, 'Hello!');
        CalendarEvent::create(['kind' => 'event', 'title' => 'Fire drill', 'starts_on' => '2026-12-10']);
        app(StaffNotices::class)->eventsToday(Carbon::today());

        $feed = $this->actingAs($this->toddlerTeacher)->getJson(route('notifications.index'))->assertOk()
            ->assertJsonPath('unread', 2)->json('items');

        $this->assertEqualsCanonicalizing(['message', 'event'], array_column($feed, 'kind'));
        $message = collect($feed)->firstWhere('kind', 'message');
        $this->assertSame('💬', $message['icon']);
        $this->assertTrue($message['unread']);
        $this->assertSame(route('notifications.open', $message['id']), $message['href']);

        // The page starts with the same list, and the count on the bell.
        $this->actingAs($this->toddlerTeacher)->get(route('calendar.index'))->assertOk()
            ->assertSee('data-bell', false)
            ->assertSee('staffBell(', false)
            ->assertSeeInOrder(['data-bell-count', '>2</span>'], false);
    }

    public function test_the_bell_sits_right_after_the_dark_mode_switch(): void
    {
        foreach (['calendar.index', 'attendance.index'] as $page) {
            $html = $this->actingAs($this->admin)->get(route($page))->assertOk()->getContent();

            $dark = strpos($html, 'aria-label="Toggle dark mode"');
            $bell = strpos($html, 'data-bell');
            $this->assertNotFalse($dark);
            $this->assertNotFalse($bell, $page.' has the bell');
            $this->assertGreaterThan($dark, $bell);
            // Nothing else in the bar between them, not even the sheet's key.
            $between = substr($html, $dark, $bell - $dark);
            $this->assertSame(0, substr_count($between, '<button'), $page.': no other button between the dark-mode switch and the bell');
        }
    }

    public function test_a_kitchen_login_has_no_bell(): void
    {
        $kitchen = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler', 'login_type' => 'kitchen', 'must_change_password' => false]);
        $this->fromApp(MessageThread::ROOM, 'Hello!');

        $this->assertSame(0, $kitchen->notifications()->count());
        $this->assertContains($this->actingAs($kitchen)->getJson(route('notifications.index'))->status(), [403, 404]);
    }

    public function test_nothing_is_texted_emailed_or_pushed(): void
    {
        $this->fromApp(MessageThread::ROOM, 'Hello!');
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-18']);
        $this->artisan('notices:morning');

        $this->assertGreaterThan(0, DatabaseNotification::count());
        $this->assertSame([], $this->texts);
        $this->assertSame([], $this->pushes);
        $this->assertSame([], $this->emails);
        Mail::assertNothingSent();
    }
}
