<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Models\User;
use App\Notifications\ChildBirthday;
use App\Services\Birthdays;
use Database\Factories\ChildFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * Children's birthdays on the staff Calendar, under the bell, with a little
 * celebration (Dec 2026). Staff only, in the app only.
 *
 * Thursday 17 December 2026 throughout, unless a test says otherwise.
 */
class ChildBirthdaysTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private User $admin;

    private User $toddlerTeacher;

    private Child $ava;

    private Child $leo;

    protected function setUp(): void
    {
        parent::setUp();
        // The real notifier: the bell is a database row. Texts, pushes and mail stay faked.
        $this->fakeOutbound(fakeNotifications: false);
        Carbon::setTestNow('2026-12-17 09:00:00');

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ray Kader', 'must_change_password' => false]);
        $this->toddlerTeacher = User::factory()->create(['role' => 'teacher', 'name' => 'Tia Toddler', 'classroom' => 'Toddler', 'must_change_password' => false]);

        // Ava turns 3 today in Toddler; Leo turns 4 on Saturday in Preschool.
        $this->ava = $this->child('Ava', 'Rivera', 'Toddler', '2023-12-17');
        $this->leo = $this->child('Leo', 'Park', 'Preschool', '2022-12-19');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function child(string $first, string $last, string $room, string $dob, string $status = 'Active'): Child
    {
        return ChildFactory::new()->inRoom($room)->named($first, $last)->create(['dob' => $dob, 'status' => $status]);
    }

    /* ---- working out the birthdays ---- */

    public function test_birthdays_come_from_the_date_of_birth_with_the_age_they_turn(): void
    {
        $this->child('Wes', 'Gone', 'Toddler', '2023-12-18', 'Inactive');
        $this->child('Nora', 'Newborn', 'Infant', '2026-12-17'); // born today: no birthday yet

        $found = app(Birthdays::class)->between(Carbon::parse('2026-12-14'), Carbon::parse('2026-12-20'));

        $this->assertSame(['Ava Rivera', 'Leo Park'], $found->pluck('name')->all());
        $this->assertSame([3, 4], $found->pluck('turns')->all());
        $this->assertSame(['2026-12-17', '2026-12-19'], $found->map(fn ($b) => $b['date']->toDateString())->all());
    }

    public function test_a_leap_day_birthday_is_kept_on_the_28th_in_other_years(): void
    {
        $this->child('Lea', 'Leap', 'Toddler', '2024-02-29');

        $found = app(Birthdays::class)->between(Carbon::parse('2027-02-01'), Carbon::parse('2027-03-05'));

        $this->assertSame('2027-02-28', $found->firstWhere('name', 'Lea Leap')['date']->toDateString());
    }

    public function test_a_range_across_new_year_finds_both_years(): void
    {
        $this->child('Jan', 'First', 'Toddler', '2024-01-02');

        $found = app(Birthdays::class)->between(Carbon::parse('2026-12-28'), Carbon::parse('2027-01-03'));

        $this->assertSame(['2027-01-02'], $found->map(fn ($b) => $b['date']->toDateString())->all());
        $this->assertSame(3, $found->first()['turns']);
    }

    /* ---- the Calendar ---- */

    public function test_the_office_sees_every_birthday_on_the_calendar_with_todays_banner(): void
    {
        $html = $this->actingAs($this->admin)->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-day="2026-12-17".*?class="cal-chip birthday is-today"[^>]*id="birthday-'.$this->ava->id.'"[^>]*>.*?Ava <small>· 3<\/small>/s', $html);
        $this->assertMatchesRegularExpression('/data-day="2026-12-19".*?class="cal-chip birthday "[^>]*data-birthday="'.$this->leo->id.'"/s', $html);
        $this->assertStringContainsString('<i class="birthday"></i>Birthday', $html);

        // The banner names today's child, with the confetti.
        $this->assertMatchesRegularExpression('/data-birthday-banner.*?Happy birthday today!.*?<strong>Ava Rivera<\/strong> turns 3/s', $html);
        $this->assertStringContainsString('class="cal-confetti"', $html);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $html);

        // Coming up lists both, in date order.
        $this->assertMatchesRegularExpression('/data-upcoming.*?cal-up-d birthday.*?Ava Rivera turns 3.*?Today.*?Leo Park turns 4/s', $html);
    }

    public function test_a_teacher_sees_only_the_birthdays_in_their_rooms(): void
    {
        $html = $this->actingAs($this->toddlerTeacher)->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-birthday="'.$this->ava->id.'"', $html);
        $this->assertStringNotContainsString('data-birthday="'.$this->leo->id.'"', $html);
        $this->assertStringNotContainsString('Leo Park', $html);
    }

    public function test_no_banner_on_a_day_without_a_birthday(): void
    {
        Carbon::setTestNow('2026-12-16 09:00:00');

        $this->actingAs($this->admin)->get(route('calendar.index'))->assertOk()
            ->assertDontSee('data-birthday-banner', false)
            ->assertSee('data-birthday="'.$this->ava->id.'"', false);
    }

    public function test_birthdays_never_reach_the_parent_app_calendar(): void
    {
        $person = Person::create(['name' => 'Kate Rivera', 'cell' => '585-555-0134']);
        ChildPerson::create(['child_id' => $this->ava->id, 'person_id' => $person->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true, 'is_app_parent' => true]);

        $this->postJson('/api/parent/login/start', ['phone' => '5855550134'])->assertOk();
        preg_match('/code is (\d{6})/', (string) end($this->texts)['body'], $m);
        $token = $this->postJson('/api/parent/login/verify', ['phone' => '5855550134', 'code' => $m[1] ?? ''])->assertOk()->json('token');

        $json = json_encode($this->withToken($token)->getJson('/api/parent/events?month=2026-12')->assertOk()->json());

        $this->assertStringNotContainsStringIgnoringCase('birthday', $json);
        $this->assertStringNotContainsString('Leo', $json);
        $this->assertStringNotContainsString('Ava', $json);
    }

    /* ---- the morning notices ---- */

    public function test_the_morning_notice_goes_to_the_office_and_the_childs_room_only(): void
    {
        $preschool = User::factory()->create(['role' => 'teacher', 'classroom' => 'Preschool', 'must_change_password' => false]);
        $gone = User::factory()->create(['role' => 'admin', 'employment' => 'INACTIVE', 'must_change_password' => false]);
        $kitchen = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler', 'login_type' => 'kitchen', 'must_change_password' => false]);

        $this->artisan('birthdays:notify')->assertSuccessful();

        $this->assertSame(1, $this->admin->notifications()->count());
        $this->assertSame(1, $this->toddlerTeacher->notifications()->count());
        $this->assertSame(0, $preschool->notifications()->count(), 'Leo is on Saturday: a Thursday notice is for today only.');
        $this->assertSame(0, $gone->notifications()->count());
        $this->assertSame(0, $kitchen->notifications()->count());

        $data = $this->toddlerTeacher->notifications()->first()->data;
        $this->assertSame('🎂 Ava Rivera turns 3 today', $data['title']);
        $this->assertSame('Toddler · Thursday, December 17', $data['detail']);
        $this->assertSame(ChildBirthday::class, $this->toddlerTeacher->notifications()->first()->type);

        // Running again writes nothing twice.
        $this->artisan('birthdays:notify')->assertSuccessful();
        $this->assertSame(2, DatabaseNotification::count());

        // In the app only: nothing texted, pushed or emailed.
        $this->assertSame([], $this->texts);
        $this->assertSame([], $this->pushes);
        $this->assertSame([], $this->emails);
        Mail::assertNothingSent();
        $this->assertSame(['database'], (new ChildBirthday($this->ava, Carbon::today(), 3, Carbon::today()))->via($this->admin));
    }

    public function test_friday_covers_the_weekend_and_the_weekend_sends_nothing(): void
    {
        $preschool = User::factory()->create(['role' => 'teacher', 'classroom' => 'Preschool', 'must_change_password' => false]);

        $this->artisan('birthdays:notify', ['--date' => '2026-12-19'])->assertSuccessful();
        $this->assertSame(0, DatabaseNotification::count(), 'Saturday: nothing.');

        $this->artisan('birthdays:notify', ['--date' => '2026-12-18'])->assertSuccessful();
        $this->assertSame('🎂 Leo Park turns 4 tomorrow', $preschool->notifications()->first()->data['title']);
        $this->assertSame(1, $this->admin->notifications()->count());
        $this->assertSame(0, $this->toddlerTeacher->notifications()->count());
    }

    /* ---- the bell ---- */

    public function test_the_bell_rings_on_the_first_page_of_the_day_without_the_scheduler(): void
    {
        Cache::flush();

        $this->actingAs($this->toddlerTeacher)->get(route('calendar.index'))->assertOk()
            ->assertSee('data-bell', false)
            ->assertSeeInOrder(['data-bell-count', '>1</span>'], false)
            ->assertSee('Ava Rivera turns 3 today');

        $this->assertSame(1, $this->toddlerTeacher->unreadNotifications()->count());
    }

    public function test_opening_a_notice_marks_it_read_and_lands_on_the_birthday(): void
    {
        app(Birthdays::class)->notify(Carbon::today());
        $notice = $this->admin->notifications()->first();

        $this->actingAs($this->admin)->get(route('notifications.open', $notice->id))
            ->assertRedirect(route('calendar.index', ['month' => '2026-12']).'#birthday-'.$this->ava->id);
        $this->assertNotNull($notice->fresh()->read_at);

        // Someone else's notice is not theirs to open.
        $theirs = $this->toddlerTeacher->notifications()->first();
        $this->actingAs($this->admin)->get(route('notifications.open', $theirs->id))->assertNotFound();
    }

    public function test_mark_all_read(): void
    {
        app(Birthdays::class)->notify(Carbon::today());

        $this->actingAs($this->toddlerTeacher)->postJson(route('notifications.read-all'))->assertOk();

        $this->assertSame(0, $this->toddlerTeacher->unreadNotifications()->count());
        $this->assertSame(1, $this->admin->unreadNotifications()->count());
    }
}
