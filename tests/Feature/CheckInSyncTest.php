<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The sync (client, 11 Dec 2026): a browser left open on Teacher Attendance
 * said 9 in Toddler while the iPad that had checked in two more said 11.
 * The page counts from the rows it was drawn with, so it now asks for them
 * again (?sync=1) and swaps them in. These hold the answer to that ask.
 */
class CheckInSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-23 08:00:00'));

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler', 'classrooms' => ['Toddler']]);
    }

    private function toddler(string $lan, string $first): Child
    {
        return Child::create([
            'lan' => $lan, 'first_name' => $first, 'last_name' => 'Kid', 'status' => 'Active',
            'classroom' => 'Toddler', 'classroom_override' => 'Toddler',
            'dob' => Carbon::parse('2026-09-23')->subYears(2)->toDateString(),
        ]);
    }

    private function inNow(array $rows): int
    {
        return collect($rows)->filter(fn ($row) => ($row['byDay']['2026-09-23']['in'] ?? null) && ! ($row['byDay']['2026-09-23']['out'] ?? null))->count();
    }

    public function test_a_check_in_on_another_device_reaches_an_open_page(): void
    {
        $kids = collect(range(1, 3))->map(fn ($i) => $this->toddler("2000{$i}", "Kid{$i}"));

        // The browser opened the page with nobody in yet.
        $first = $this->actingAs($this->teacher)->getJson(route('check-in.index', ['sync' => 1]))->assertOk();
        $this->assertSame(0, $this->inNow($first->json('rows')));

        // The iPad checks two in.
        foreach ($kids->take(2) as $kid) {
            $this->actingAs($this->admin)->postJson(route('check-in.store'), ['child_id' => $kid->id, 'session' => 'FULL', 'health_code' => 0])->assertOk();
        }

        // The browser's next sync sees both.
        $again = $this->actingAs($this->teacher)->getJson(route('check-in.index', ['sync' => 1]))->assertOk();
        $this->assertSame(2, $this->inNow($again->json('rows')));
        $this->assertNotNull($again->json('at'));
    }

    public function test_the_sync_keeps_the_pages_own_visibility(): void
    {
        $this->toddler('20011', 'Mine');
        Child::create(['lan' => '20012', 'first_name' => 'Other', 'last_name' => 'Room', 'status' => 'Active', 'classroom' => 'PreK', 'classroom_override' => 'PreK',
            'dob' => Carbon::parse('2026-09-23')->subYears(4)->toDateString()]);

        // The sync carries exactly the children the page itself was drawn with.
        $page = $this->actingAs($this->teacher)->get(route('check-in.index'))->viewData('rows');
        $rows = $this->actingAs($this->teacher)->getJson(route('check-in.index', ['sync' => 1]))->json('rows');
        $this->assertEqualsCanonicalizing($page->pluck('id')->all(), collect($rows)->pluck('id')->all());

        // And whoever may not open the page may not sync it.
        $cook = User::factory()->create(['role' => 'teacher']);
        $cook->forceFill(['login_type' => 'kitchen'])->save();
        $this->actingAs($cook)->getJson(route('check-in.index', ['sync' => 1]))->assertForbidden();
    }

    public function test_without_sync_the_page_is_still_the_page(): void
    {
        $this->actingAs($this->teacher)->get(route('check-in.index'))
            ->assertOk()
            ->assertSee('data-sync-status', false)
            ->assertSee('syncEvery', false);
    }

    public function test_signed_out_sync_is_refused(): void
    {
        $this->getJson(route('check-in.index', ['sync' => 1]))->assertUnauthorized();
    }

    public function test_the_dashboard_refreshes_itself(): void
    {
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-dashboard-sync', false);
    }
}
