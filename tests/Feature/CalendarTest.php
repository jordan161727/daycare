<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\ClosureDay;
use App\Models\MessageThread;
use App\Models\Person;
use App\Models\User;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Calendar page (9 Dec 2026): closed days and holidays, early closes and
 * events on one month, added and changed by the office, read by teachers.
 * It sends nothing to families: announcements go from Messages.
 */
class CalendarTest extends TestCase
{
    use RefreshDatabase;

    private array $texts = [];

    private User $admin;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-18 10:00'); // a Wednesday

        $texts = &$this->texts;
        $this->app->instance(Texter::class, new class($texts) extends Texter
        {
            public function __construct(private array &$sent) {}

            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool
            {
                $this->sent[] = compact('to', 'body');

                return true;
            }
        });

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ray Kader']);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler', 'must_change_password' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function family(string $room, string $first, string $cell): Child
    {
        $child = Child::create(['lan' => (string) random_int(30000, 39999), 'first_name' => $first, 'last_name' => 'Kid', 'status' => 'Active', 'classroom' => $room]);
        $person = Person::create(['name' => $first.' Parent', 'cell' => $cell]);
        ChildPerson::create(['child_id' => $child->id, 'person_id' => $person->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);

        return $child;
    }

    public function test_the_month_shows_closures_events_and_early_closes(): void
    {
        ClosureDay::create(['closed_on' => '2026-11-26', 'reason' => 'Thanksgiving']);
        CalendarEvent::create(['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-11-20', 'start_time' => '09:30']);
        CalendarEvent::create(['kind' => 'early_close', 'title' => 'Early close', 'starts_on' => '2026-11-25', 'end_time' => '15:00']);
        CalendarEvent::create(['kind' => 'event', 'title' => 'Winter break camp', 'starts_on' => '2026-11-30', 'ends_on' => '2026-12-02', 'rooms' => ['School Age']]);

        $html = $this->actingAs($this->admin)->get(route('calendar.index'))->assertOk()
            ->assertSee('November 2026')
            ->assertSee('data-add-event', false)
            ->assertSee('Thanksgiving')
            ->getContent();

        $this->assertMatchesRegularExpression('/data-day="2026-11-20".*?class="cal-chip event"[^>]*data-event="\d+"[^>]*>\s*<b>9:30<\/b> Picture day/s', $html);
        $this->assertMatchesRegularExpression('/data-day="2026-11-25".*?class="cal-chip early_close".*?<b>3:00<\/b> Early close/s', $html);
        $this->assertMatchesRegularExpression('/data-day="2026-11-26"[^>]*>.*?class="cal-chip closed"[^>]*>Thanksgiving/s', $html);
        // A multi-day event shows on each of its days, with its room.
        $this->assertSame(3, preg_match_all('/Winter break camp<small> · School Age<\/small>/', $html));
        // Coming up lists them in order.
        $this->assertMatchesRegularExpression('/data-upcoming.*Picture day.*Early close.*Thanksgiving.*Winter break camp/s', $html);

        // Every room's entries show: there is no room filter (9 Dec 2026).
        $this->assertStringNotContainsString('data-room-filter', $html);
        // Nor a room picker in the dialog: every entry is for everyone.
        $this->assertStringNotContainsString('name="rooms[]"', $html);
        // Another month.
        $this->actingAs($this->admin)->get(route('calendar.index', ['month' => '2026-12']))->assertOk()
            ->assertSee('December 2026')->assertSee('Winter break camp');
    }

    public function test_the_office_adds_changes_and_deletes_an_event(): void
    {
        $this->actingAs($this->admin)->post(route('calendar.store'), [
            'kind' => 'event', 'title' => ' Picture day ', 'starts_on' => '2026-12-04', 'start_time' => '09:00', 'end_time' => '11:30',
            'rooms' => ['Toddler', 'PreK'], 'detail' => 'Best smiles!',
        ])->assertRedirect(route('calendar.index', ['month' => '2026-12']))->assertSessionHas('success', 'Picture day is on the calendar.');

        $event = CalendarEvent::sole();
        $this->assertSame(['Picture day', '2026-12-04', null, '09:00', '11:30', 'Best smiles!', $this->admin->id], [$event->title, $event->starts_on->toDateString(), $event->ends_on, $event->start_time, $event->end_time, $event->detail, $event->created_by]);
        $this->assertNull($event->rooms, 'every entry is for the whole centre');
        $this->assertSame([], $this->texts, 'nothing is sent to families');

        $this->actingAs($this->admin)->put(route('calendar.update', $event), [
            'kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-04', 'ends_on' => '2026-12-04', 'rooms' => [],
        ])->assertSessionHas('success', 'Picture day is updated.');
        $event->refresh();
        $this->assertNull($event->rooms);
        $this->assertNull($event->ends_on, 'the same last day is a one-day event');
        $this->assertNull($event->start_time);

        $this->actingAs($this->admin)->delete(route('calendar.destroy', $event))->assertRedirect(route('calendar.index', ['month' => '2026-12']));
        $this->assertModelMissing($event);
    }

    public function test_an_early_close_needs_its_time_and_dates_must_make_sense(): void
    {
        $this->actingAs($this->admin)->from(route('calendar.index'))->post(route('calendar.store'), ['kind' => 'early_close', 'starts_on' => '2026-11-25', '_dialog' => 'add'])
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHasErrors(['end_time' => 'Say what time the center closes.']);
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'event', 'starts_on' => '2026-11-25'])
            ->assertSessionHasErrors(['title' => 'Give the event a name, e.g. Picture day.']);
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'event', 'title' => 'Trip', 'starts_on' => '2026-11-25', 'ends_on' => '2026-11-20'])
            ->assertSessionHasErrors(['ends_on' => 'The last day cannot be before the first.']);
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'event', 'title' => 'Trip', 'starts_on' => '2026-11-25', 'start_time' => '14:00', 'end_time' => '10:00'])
            ->assertSessionHasErrors(['end_time' => 'The event must end after it starts.']);
        $this->assertSame(0, CalendarEvent::count());

        // A refused save opens the dialog again with what was typed.
        $this->actingAs($this->admin)->from(route('calendar.index'))->post(route('calendar.store'), ['kind' => 'early_close', 'title' => 'Staff meeting', 'starts_on' => '2026-11-25', '_dialog' => 'add']);
        $this->actingAs($this->admin)->get(route('calendar.index'))->assertSee('Say what time the center closes.')->assertSee('Staff meeting');

        // An early close with no title is called Early close.
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'early_close', 'starts_on' => '2026-11-25', 'end_time' => '15:00', 'start_time' => '08:00'])->assertSessionHasNoErrors();
        $early = CalendarEvent::sole();
        $this->assertSame(['Early close', '15:00', null], [$early->title, $early->end_time, $early->start_time]);
    }

    public function test_closing_a_day_from_the_calendar_closes_the_center_and_comes_back(): void
    {
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'closed', 'title' => 'Snow day', 'starts_on' => '2026-12-02'])
            ->assertRedirect(route('calendar.index', ['month' => '2026-12']))
            ->assertSessionHas('success');

        $day = ClosureDay::sole();
        $this->assertSame(['2026-12-02', 'Snow day'], [$day->closed_on->toDateString(), $day->reason]);
        $this->assertSame(0, CalendarEvent::count());

        // Opening it again from the calendar comes back to the calendar too.
        $this->actingAs($this->admin)->delete(route('holidays.destroy', $day), ['return' => 'calendar', 'month' => '2026-12'])
            ->assertRedirect(route('calendar.index', ['month' => '2026-12']));
        $this->assertModelMissing($day);

        // The Holidays page itself still goes back to itself.
        $this->actingAs($this->admin)->post(route('holidays.store'), ['closed_on' => '2026-12-03'])->assertRedirect(route('holidays.index'));
    }

    public function test_the_calendar_never_texts_families_announcements_go_from_messages(): void
    {
        $this->family('Toddler', 'Mia', '585-555-0134');
        $this->family('PreK', 'Leo', '585-555-0136');

        // The "Also send as an announcement" box is gone (9 Dec 2026), and an
        // old page still posting announce=1 sends nothing.
        $this->actingAs($this->admin)->get(route('calendar.index'))->assertOk()
            ->assertDontSee('name="announce"', false)->assertDontSee('Also send as an announcement');

        $this->actingAs($this->admin)->post(route('calendar.store'), [
            'kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-04', 'start_time' => '09:00', 'announce' => '1',
        ])->assertSessionHas('success', 'Picture day is on the calendar.');

        // Rooms sent by an old page are ignored: every entry is for everyone.
        $this->actingAs($this->admin)->post(route('calendar.store'), [
            'kind' => 'event', 'title' => 'Pumpkin patch', 'starts_on' => '2026-12-07', 'rooms' => ['Toddler'], 'announce' => '1',
        ])->assertSessionHas('success', 'Pumpkin patch is on the calendar.');
        $this->assertNull(CalendarEvent::where('title', 'Pumpkin patch')->value('rooms'));

        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'closed', 'title' => 'Snow day', 'starts_on' => '2026-12-09', 'announce' => '1'])
            ->assertSessionHas('success', fn ($m) => ! str_contains($m, 'Sent to'));

        $this->assertSame([], $this->texts);
        $this->assertSame(0, MessageThread::count());
    }

    public function test_teachers_read_the_calendar_but_only_the_office_changes_it(): void
    {
        $event = CalendarEvent::create(['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-11-20']);

        $this->actingAs($this->teacher)->get(route('calendar.index'))->assertOk()
            ->assertSee('Picture day')->assertDontSee('data-add-event', false)->assertDontSee('data-event-form', false);
        $this->actingAs($this->teacher)->post(route('calendar.store'), ['kind' => 'event', 'title' => 'X', 'starts_on' => '2026-11-20'])->assertForbidden();
        $this->actingAs($this->teacher)->put(route('calendar.update', $event), ['kind' => 'event', 'title' => 'X', 'starts_on' => '2026-11-20'])->assertForbidden();
        $this->actingAs($this->teacher)->delete(route('calendar.destroy', $event))->assertForbidden();
        $this->assertModelExists($event);

        auth()->logout();
        $this->get(route('calendar.index'))->assertRedirect(route('login'));
    }

    public function test_an_entry_dragged_to_another_day_moves_there(): void
    {
        $trip = CalendarEvent::create(['kind' => 'event', 'title' => 'Field trip', 'starts_on' => '2026-12-15', 'ends_on' => '2026-12-16', 'start_time' => '09:00']);
        $pajama = CalendarEvent::create(['kind' => 'event', 'title' => 'Pajama day', 'starts_on' => '2026-12-11']);

        // The office's page offers dragging; a teacher's does not.
        $this->actingAs($this->admin)->get(route('calendar.index', ['month' => '2026-12']))->assertOk()
            ->assertSee('@dragstart="dragStart', false)->assertSee('Wrong day? Drag an entry to move it.')->assertSee('data-move-event', false);
        $this->actingAs($this->teacher)->get(route('calendar.index', ['month' => '2026-12']))->assertOk()
            ->assertDontSee('@dragstart="dragStart', false)->assertDontSee('data-move-event', false);

        // A two-day trip keeps its two days; times and the rest stay.
        $this->actingAs($this->admin)->patch(route('calendar.move', $trip), ['starts_on' => '2026-12-21'])
            ->assertRedirect(route('calendar.index', ['month' => '2026-12']))
            ->assertSessionHas('success', 'Field trip moved to Mon, Dec 21 – Tue, Dec 22.');
        $trip->refresh();
        $this->assertSame(['2026-12-21', '2026-12-22', '09:00'], [$trip->starts_on->toDateString(), $trip->ends_on->toDateString(), $trip->start_time]);

        // Into another month: the page follows it there.
        $this->actingAs($this->admin)->patch(route('calendar.move', $pajama), ['starts_on' => '2027-01-08'])
            ->assertRedirect(route('calendar.index', ['month' => '2027-01']))
            ->assertSessionHas('success', 'Pajama day moved to Friday, Jan 8.');
        $this->assertNull($pajama->fresh()->ends_on);

        $this->actingAs($this->admin)->patch(route('calendar.move', $pajama), ['starts_on' => 'next week'])->assertSessionHasErrors('starts_on');
        $this->actingAs($this->teacher)->patch(route('calendar.move', $pajama), ['starts_on' => '2027-01-11'])->assertForbidden();
        $this->assertSame('2027-01-08', $pajama->fresh()->starts_on->toDateString());
    }

    public function test_a_closed_day_dragged_to_another_day_moves_and_comes_back_to_the_calendar(): void
    {
        $this->actingAs($this->admin)->post(route('calendar.store'), ['kind' => 'closed', 'title' => 'Snow day', 'starts_on' => '2026-12-02']);
        $day = ClosureDay::sole();

        // What the page's move form sends.
        $this->actingAs($this->admin)->put(route('holidays.update', $day), ['closed_on' => '2026-12-03', 'reason' => 'Snow day', 'return' => 'calendar', 'month' => '2026-12'])
            ->assertRedirect(route('calendar.index', ['month' => '2026-12']))
            ->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Moved to Thursday, 3 December 2026.'));
        $this->assertSame(['2026-12-03'], ClosureDay::pluck('closed_on')->map(fn ($d) => $d->toDateString())->all());
        $this->assertSame('Snow day', ClosureDay::sole()->reason, 'the reason goes with it');

        // A weekend is refused, and the page shows why.
        $this->actingAs($this->admin)->from(route('calendar.index', ['month' => '2026-12']))
            ->put(route('holidays.update', ClosureDay::sole()), ['closed_on' => '2026-12-05', 'reason' => 'Snow day', 'return' => 'calendar', 'month' => '2026-12'])
            ->assertRedirect(route('calendar.index', ['month' => '2026-12']))
            ->assertSessionHasErrors('closed_on');
        $this->actingAs($this->admin)->get(route('calendar.index', ['month' => '2026-12']))
            ->assertSee('data-flash-error', false)->assertSee('The center is not open on weekends');
    }

    public function test_the_sidebar_links_the_calendar(): void
    {
        $this->actingAs($this->admin)->get(route('calendar.index'))->assertOk()
            ->assertSee('href="'.route('calendar.index').'"', false);
    }

    public function test_the_sample_calendar_comes_and_goes_without_touching_anything_else(): void
    {
        // Already there: a closure by hand on Christmas, and an event of the office's own.
        $mine = ClosureDay::create(['closed_on' => '2026-12-25', 'reason' => 'Christmas (ours)']);
        $party = CalendarEvent::create(['kind' => 'event', 'title' => 'Our own party', 'starts_on' => '2026-12-10']);

        $this->artisan('demo:calendar', ['--force' => true])->assertSuccessful();

        $this->assertSame(7, \App\Models\HolidayRule::where('key', 'like', 'demo-calendar:%')->count(), 'Christmas is skipped: its day is closed already');
        $this->assertSame('Christmas (ours)', ClosureDay::whereDate('closed_on', '2026-12-25')->value('reason'));
        $this->assertNull($mine->fresh()->holiday_rule_id);
        $this->assertSame("New Year's Day", ClosureDay::whereDate('closed_on', '2027-01-01')->value('reason'));
        $this->assertSame('Martin Luther King Jr. Day', ClosureDay::whereDate('closed_on', '2027-01-18')->value('reason'));
        $this->assertSame('Independence Day', ClosureDay::whereDate('closed_on', '2027-07-05')->value('reason'), 'a Sunday holiday is observed on the Monday');
        $this->assertSame('Staff training day', ClosureDay::whereDate('closed_on', '2027-01-29')->value('reason'));
        $this->assertSame(12, CalendarEvent::count());

        $this->actingAs($this->admin)->get(route('calendar.index', ['month' => '2026-12']))->assertOk()
            ->assertSee('Pajama day')->assertSee('Christmas Eve')->assertSee('Winter break camp')->assertDontSee('<small> · ', false);

        // Twice adds nothing; --undo takes away only what it wrote.
        $this->artisan('demo:calendar', ['--force' => true])->expectsOutputToContain('0 yearly holidays')->assertSuccessful();
        $this->artisan('demo:calendar', ['--undo' => true])->assertSuccessful();

        $this->assertSame(0, \App\Models\HolidayRule::count());
        $this->assertSame(['Christmas (ours)'], ClosureDay::pluck('reason')->all());
        $this->assertSame(['Our own party'], CalendarEvent::pluck('title')->all());
        $this->assertModelExists($party);
    }
}
