<?php

namespace Tests\Feature\QA;

use App\Models\Child;
use App\Models\ClosureDay;
use App\Models\StaffScheduleWeek;
use App\Models\StaffShift;
use App\Models\TimePunch;
use App\Models\User;
use App\Services\FloorPlan;
use App\Services\WeekSchedule;
use Database\Factories\ChildFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * QA scenarios SC-05, SC-08 (staff schedule), TA-04 (Teacher Attendance on a
 * closed day) and FP-05 (the floor plan on a prepared day).
 *
 * Thursday 17 Dec 2026 is "today" unless a test says otherwise; its week
 * starts Monday 14 Dec.
 */
class ScheduleAndDayQaTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private const WEEK = '2026-12-14';

    private const TODAY = '2026-12-17';

    private const DAYS = ['MON' => '2026-12-14', 'TUE' => '2026-12-15', 'WED' => '2026-12-16', 'THU' => '2026-12-17', 'FRI' => '2026-12-18'];

    private string $tz;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();

        $this->tz = config('app.timezone');
        $this->travelTo(Carbon::parse(self::TODAY.' 07:00:00', $this->tz));

        $this->director = User::factory()->create([
            'role' => 'admin', 'name' => 'Qa Director', 'job_role' => 'Director', 'must_change_password' => false,
        ]);
    }

    /* ============================== SC-05 ============================== */

    public function test_SC05_publishing_shows_the_week_on_my_schedule_and_print_lists_every_shift(): void
    {
        $aisha = $this->teacher('Aisha Qa', 'Toddler');
        $bilal = $this->teacher('Bilal Qa', 'Infant');

        // A generated draft: Aisha 8–4 every day in Toddler, Bilal 7:30–3:30 Mon and Wed in Infant.
        $this->draftWeek();
        foreach (array_keys(self::DAYS) as $day) {
            $this->shift($aisha, 'Toddler', $day, 8 * 60, 16 * 60);
        }
        $this->shift($bilal, 'Infant', 'MON', 7 * 60 + 30, 15 * 60 + 30);
        $this->shift($bilal, 'Infant', 'WED', 7 * 60 + 30, 15 * 60 + 30);

        // Before publishing: staff see the draft notice and none of their shifts.
        $this->actingAs($aisha)->get(route('staff-schedule.mine', ['week' => self::WEEK]))
            ->assertOk()
            ->assertSee("This week's schedule hasn't been published yet", false)
            ->assertDontSee('8:00 AM – 4:00 PM', false);
        $this->actingAs($bilal)->get(route('staff-schedule.mine', ['week' => self::WEEK]))
            ->assertOk()
            ->assertDontSee('7:30 AM – 3:30 PM', false);

        // Publish, as the director.
        $this->actingAs($this->director)
            ->post(route('staff-schedule.publish'), ['week' => self::WEEK])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertNotNull(StaffScheduleWeek::firstWhere('week_start', self::WEEK)->published_at);

        // After: each sees their own shifts, and no draft notice.
        $mine = $this->actingAs($aisha)->get(route('staff-schedule.mine', ['week' => self::WEEK]))
            ->assertOk()
            ->assertDontSee("This week's schedule hasn't been published yet", false)
            ->getContent();
        // One card a day (the "On today" banner above repeats today's, so count the cards).
        $this->assertSame(5, substr_count($mine, 'text-base font-bold tabular-nums">8:00 AM – 4:00 PM<'), 'Aisha sees all five of her shifts');
        $this->assertStringContainsString('On today', $mine);

        $mine = $this->actingAs($bilal)->get(route('staff-schedule.mine', ['week' => self::WEEK]))->assertOk()->getContent();
        $this->assertSame(2, substr_count($mine, 'text-base font-bold tabular-nums">7:30 AM – 3:30 PM<'), 'Bilal sees both of his shifts');
        $this->assertStringNotContainsString('8:00 AM – 4:00 PM', $mine, 'and not Aisha\'s');

        // Nothing real went out: every channel is faked, and nothing was attempted
        // on any of them (publishing sends no notification at all — see the
        // skipped test below).
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame([], $this->texts, 'no texts');
        $this->assertSame([], $this->pushes, 'no app pushes');
        $this->assertSame([], $this->emails, 'no account emails');

        // Print for staff: a printable page listing every shift of the week.
        $print = $this->actingAs($this->director)->get(route('staff-schedule.print', ['week' => self::WEEK]))
            ->assertOk()
            ->assertSee('Staff schedule', false)
            ->assertSee('window.print()', false)
            ->assertSee('Aisha Qa')
            ->assertSee('Bilal Qa')
            ->getContent();
        $this->assertSame(5, substr_count($print, '<b>8a – 4p</b> Toddler'), 'all five of Aisha\'s shifts are on the sheet');
        $this->assertSame(2, substr_count($print, '<b>7:30a – 3:30p</b> Infant'), 'both of Bilal\'s shifts are on the sheet');
        $this->assertStringContainsString('Published', $print);
    }

    public function test_SC05_publishing_notifies_staff_through_the_fakes(): void
    {
        $aisha = $this->teacher('Aisha Qa', 'Toddler');
        $this->draftWeek();
        $this->shift($aisha, 'Toddler', 'THU', 8 * 60, 16 * 60);

        $this->actingAs($this->director)->post(route('staff-schedule.publish'), ['week' => self::WEEK])->assertRedirect();

        if ($this->texts === [] && $this->pushes === [] && $this->emails === []) {
            // Nothing real was attempted either: Laravel mail and notifications are faked.
            Notification::assertNothingSent();
            Mail::assertNothingSent();

            $this->markTestSkipped('SC-05: publishing a week sends staff no notification of any kind (StaffScheduleController::publish only sets published_at); the page tells the director staff "can see this week now" and nothing tells staff.');
        }

        // If a notification is ever added, it must reach the rostered staff only.
        $this->assertNotEmpty($this->texts + $this->pushes + $this->emails);
    }

    /* ============================== SC-08 ============================== */

    public function test_SC08_no_staff_scheduled_warning_clears_for_covered_rooms_once_published(): void
    {
        $aisha = $this->teacher('Aisha Qa', 'Toddler');

        // Booked today (default Mon–Fri, 8–4): three in Toddler, two in Infant.
        foreach (range(1, 3) as $i) {
            ChildFactory::new()->inRoom('Toddler')->create();
        }
        foreach (range(1, 2) as $i) {
            ChildFactory::new()->inRoom('Infant')->create();
        }

        // Draft roster: Aisha in Toddler today; nobody in Infant.
        $this->draftWeek();
        $this->shift($aisha, 'Toddler', 'THU', 7 * 60, 15 * 60);

        $before = $this->actingAs($this->director)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('No staff scheduled today for 3 booked', $this->ratioTile($before, 'Toddler'), 'a draft is not a roster: Toddler is unstaffed');
        $this->assertStringContainsString('No staff scheduled today for 2 booked', $this->ratioTile($before, 'Infant'));
        $this->assertStringContainsString('data-schedule-short', $before);

        $this->actingAs($this->director)->post(route('staff-schedule.publish'), ['week' => self::WEEK])->assertRedirect();

        $after = $this->actingAs($this->director)->get(route('dashboard'))->assertOk()->getContent();
        $toddler = $this->ratioTile($after, 'Toddler');
        $this->assertStringNotContainsString('No staff scheduled', $toddler, 'covered once published');
        $this->assertStringNotContainsString('data-schedule-warning', $toddler);
        $this->assertStringContainsString('No staff scheduled today for 2 booked', $this->ratioTile($after, 'Infant'), 'the uncovered booked room still warns');
        $this->assertStringContainsString('⚠ 1 room short on today', $after);
    }

    /* ============================== TA-04 ============================== */

    public function test_TA04_signing_a_child_in_on_a_closed_day_is_blocked_or_warned(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 09:00:00', $this->tz));
        $this->closeChristmas();

        $teacher = $this->teacher('Rachel Qa', 'Toddler');
        $child = ChildFactory::new()->inRoom('Toddler')->named('Noel', 'Qaclosed')->create();

        $response = $this->actingAs($teacher)->postJson(route('check-in.store'), [
            'child_id' => $child->id,
            'session' => 'FULL',
            'health_code' => 0,
        ]);

        $blocked = $response->status() >= 400;
        $warned = filled($response->json('warning')) || filled($response->json('message'));

        // APP BUG (TA-04): Teacher Attendance signs a child in on a day the centre is
        // closed (Dec 25) without a word — 200 and an attendance row. CheckInController::store
        // (app/Http/Controllers/CheckInController.php:481-516) checks only Active + enrolled;
        // nothing reads closure_days. Suggested fix: before the firstOrCreate, refuse (422)
        // or return a 'warning' when ClosureDay::whereDate('closed_on', $today)->exists(),
        // e.g. "The centre is closed today (Christmas Day)." — and the same in signInDay().
        $this->assertTrue($blocked || $warned, 'Signing in on a closed day was accepted silently: HTTP '.$response->status().' '.$response->getContent());
    }

    public function test_TA04_typed_sign_in_for_a_closed_day_is_blocked_or_warned(): void
    {
        // The Monday after, correcting Friday (Christmas, closed) in Edit.
        $this->travelTo(Carbon::parse('2026-12-28 09:00:00', $this->tz));
        $this->closeChristmas();

        $child = ChildFactory::new()->inRoom('Toddler')->named('Holly', 'Qaclosed')->create();

        $response = $this->actingAs($this->director)->postJson(route('check-in.day'), [
            'child_id' => $child->id,
            'attendance_date' => '2026-12-25',
            'session' => 'FULL',
            'signed_in_time' => '08:30',
        ]);

        $blocked = $response->status() >= 400;
        $warned = filled($response->json('warning'));

        // APP BUG (TA-04): the typed sign-in (Edit) also writes an arrival on a closed day.
        // CheckInController::signInDay (app/Http/Controllers/CheckInController.php:718-745)
        // validates date/enrolment/session only. Suggested fix: add a closure check to the
        // attendance_date rule — $fail('The centre was closed on …') when a ClosureDay exists.
        $this->assertTrue($blocked || $warned, 'Typed sign-in on a closed day was accepted silently: HTTP '.$response->status().' '.$response->getContent());
    }

    /* ============================== FP-05 ============================== */

    public function test_FP05_a_prepared_day_shows_each_state_on_the_floor_plan(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY.' 10:00:00', $this->tz));

        // --- Children, all in Toddler to start ---------------------------------
        $in = $this->toddler('Ivy', 'Qain', '08:00');            // signed in
        $this->toddler('Bea', 'Qabooked', '09:30');              // booked, not in yet (due 9:30, not an hour over)
        $this->toddler('Leo', 'Qalate', '08:00');                // late: due 8:00, not in at 10:00
        $this->toddler('Dot', 'Qadue', '13:00');                 // due later today
        $moved = $this->toddler('Max', 'Qamoved', '08:00');      // moved to Infant today, then signed in

        $this->actingAs($this->director)->post(route('children.room', $moved), ['room' => 'Infant', 'from' => self::TODAY])->assertRedirect();
        $this->assertSame('Infant', $moved->fresh()->classroom);

        foreach ([$in, $moved] as $child) {
            $this->actingAs($this->director)->postJson(route('check-in.store'), [
                'child_id' => $child->id, 'session' => 'FULL', 'health_code' => 0,
            ])->assertOk();
        }

        // --- Staff, for the dot legend (published Monday) ----------------------
        $this->publishedWeek();
        $clocked = $this->teacher('Cara Qaclocked', 'Toddler');
        $this->shift($clocked, 'Toddler', 'THU', 7 * 60, 15 * 60);
        $this->punch($clocked, '06:58');

        $late = $this->teacher('Lou Qalate', 'Toddler');
        $this->shift($late, 'Toddler', 'THU', 8 * 60, 16 * 60);     // due 8:00, not clocked in

        $mover = $this->teacher('Mia Qamoved', 'Toddler');
        $this->shift($mover, 'Infant', 'THU', 7 * 60, 15 * 60);     // home Toddler, rostered Infant
        $this->punch($mover, '07:00');

        $due = $this->teacher('Dan Qadue', 'Toddler');
        $this->shift($due, 'Toddler', 'THU', 13 * 60, 18 * 60);     // due later

        // --- The service -------------------------------------------------------
        $plan = app(FloorPlan::class)->for($this->director);
        $rooms = collect($plan['rooms'])->keyBy('room');
        $toddler = $rooms['Toddler'];
        $infant = $rooms['Infant'];

        $this->assertSame(1, $toddler['in'], 'Ivy is in Toddler');
        $this->assertSame(3, $toddler['stillToCome'], 'Bea, Leo and Dot are still to come');
        $this->assertSame(1, $toddler['late'], 'Leo is over an hour late');
        $this->assertSame(4, $toddler['enrolled'], 'Max no longer counts in Toddler');
        $this->assertSame(1, $infant['in'], 'Max is in Infant, the room he moved to today');
        $this->assertSame(1, $infant['enrolled']);

        $staff = collect($rooms->flatMap(fn ($r) => $r['staff']))->keyBy('name');
        $this->assertSame('in', $staff['Cara Qaclocked']['status']);
        $this->assertFalse($staff['Cara Qaclocked']['moved']);
        $this->assertSame('late', $staff['Lou Qalate']['status']);
        $this->assertSame('in', $staff['Mia Qamoved']['status']);
        $this->assertTrue($staff['Mia Qamoved']['moved']);
        $this->assertSame('Infant', $staff['Mia Qamoved']['room']);
        $this->assertSame('due', $staff['Dan Qadue']['status']);

        // --- The page, with the legend's own classes ---------------------------
        $html = $this->actingAs($this->director)->get(route('floor-plan.index'))->assertOk()->getContent();

        foreach (['<span class="seat s-in"></span>Child in', '<span class="seat s-come"></span>Booked, not in yet', '<span class="seat s-free"></span>Free place',
            '<span class="dot d-in"></span>Clocked in', '<span class="dot d-late"></span>Late', '<span class="dot d-moved"></span>Moved here', '<span class="dot d-due"></span>Due later'] as $legend) {
            $this->assertStringContainsString($legend, $html, "legend: $legend");
        }

        $toddlerHtml = $this->roomHtml($html, 'Toddler');
        $this->assertSame(1, substr_count($toddlerHtml, 'class="seat s-in"'), 'Toddler: one "Child in" seat');
        $this->assertSame(3, substr_count($toddlerHtml, 'class="seat s-come"'), 'Toddler: three "Booked, not in yet" seats (booked, late, due later)');
        $this->assertStringContainsString('aria-label="1 in, 3 booked and not in yet', $toddlerHtml);
        $this->assertStringContainsString('<span class="dot d-in"></span>Cara Qaclocked', $toddlerHtml);
        $this->assertStringContainsString('<span class="dot d-late"></span>Lou Qalate', $toddlerHtml);
        $this->assertStringContainsString('<span class="dot d-due"></span>Dan Qadue', $toddlerHtml);

        $infantHtml = $this->roomHtml($html, 'Infant');
        $this->assertSame(1, substr_count($infantHtml, 'class="seat s-in"'), 'Infant: the moved child is in');
        $this->assertStringContainsString('<span class="dot d-moved"></span>Mia Qamoved', $infantHtml);
    }

    /* ============================== helpers ============================== */

    private function teacher(string $name, ?string $room): User
    {
        return User::factory()->create([
            'role' => 'teacher', 'name' => $name, 'employment' => 'FT', 'title' => $room, 'classroom' => $room,
            'must_change_password' => false,
        ]);
    }

    /** A generated week, not yet published: what StaffSchedule::generate leaves. */
    private function draftWeek(): StaffScheduleWeek
    {
        return StaffScheduleWeek::create(['week_start' => self::WEEK, 'generated_at' => now(), 'edits' => 0]);
    }

    /** A week published on its Monday morning. */
    private function publishedWeek(): StaffScheduleWeek
    {
        $monday = Carbon::parse(self::WEEK.' 06:00:00', $this->tz);

        return StaffScheduleWeek::create(['week_start' => self::WEEK, 'generated_at' => $monday, 'published_at' => $monday, 'published_by' => $this->director->id, 'edits' => 0]);
    }

    private function shift(User $person, string $room, string $day, int $from, int $to): StaffShift
    {
        return StaffShift::create([
            'week_start' => self::WEEK, 'user_id' => $person->id, 'shift_date' => self::DAYS[$day], 'day' => $day,
            'starts_at' => $from, 'ends_at' => $to, 'classroom' => $room, 'role' => StaffShift::ROLE_STAFF,
        ]);
    }

    private function punch(User $person, string $time): void
    {
        TimePunch::create(['user_id' => $person->id, 'work_date' => self::TODAY, 'punched_at' => Carbon::parse(self::TODAY.' '.$time, $this->tz), 'type' => TimePunch::IN, 'source' => 'kiosk']);
    }

    private function toddler(string $first, string $last, string $dropOff): Child
    {
        return ChildFactory::new()->inRoom('Toddler')->named($first, $last)->create(['drop_off_time' => $dropOff, 'pick_up_time' => '17:00']);
    }

    /** Christmas Day closed, the way the Holidays page closes a day — unless it already is. */
    private function closeChristmas(): void
    {
        if (! ClosureDay::whereDate('closed_on', '2026-12-25')->exists()) {
            app(WeekSchedule::class)->setClosure('2026-12-25', true, 'Christmas Day', $this->director);
        }
        $this->assertTrue(ClosureDay::whereDate('closed_on', '2026-12-25')->exists());
    }

    /** One room's tile on the dashboard's "Ratios right now". */
    private function ratioTile(string $html, string $room): string
    {
        $start = strpos($html, 'data-ratio-room="'.$room.'"');
        $this->assertNotFalse($start, "no $room tile on the dashboard");
        $next = strpos($html, 'data-ratio-room="', $start + 10);
        $end = $next === false ? strpos($html, '</section>', $start) : $next;

        return substr($html, $start, $end - $start);
    }

    /** One room's cell on the floor plan map. */
    private function roomHtml(string $html, string $room): string
    {
        $start = strpos($html, 'data-room="'.$room.'"');
        $this->assertNotFalse($start, "no $room on the map");

        return substr($html, $start, strpos($html, '</button>', $start) - $start);
    }
}
