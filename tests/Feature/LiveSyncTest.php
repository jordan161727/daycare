<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use App\Services\LiveSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Every open screen keeps up with the others (client, 11 Dec 2026): any save
 * moves one number on, every page asks for it, and a page whose number has
 * moved fetches its data again or redraws (resources/js/live-sync.js).
 */
class LiveSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Child $child;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget(LiveSync::KEY);
        $this->travelTo(Carbon::parse('2026-09-23 08:00:00'));
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->child = Child::create([
            'lan' => '30001', 'first_name' => 'Live', 'last_name' => 'Sync', 'status' => 'Active',
            'classroom' => 'Toddler', 'classroom_override' => 'Toddler',
            'dob' => Carbon::parse('2026-09-23')->subYears(2)->toDateString(),
        ]);
    }

    private function checkIn()
    {
        return $this->actingAs($this->admin)->postJson(route('check-in.store'), [
            'child_id' => $this->child->id, 'session' => 'FULL', 'health_code' => 0,
        ]);
    }

    public function test_a_save_moves_the_number_on_and_says_so(): void
    {
        $this->assertSame(0, LiveSync::version());

        $response = $this->checkIn()->assertOk();

        $this->assertSame(1, LiveSync::version());
        $response->assertHeader('X-Live-Sync', '1');

        $this->actingAs($this->admin)->getJson(route('live-sync.version'))->assertOk()->assertExactJson(['v' => 1]);
    }

    public function test_reading_changes_nothing(): void
    {
        $this->actingAs($this->admin)->get(route('check-in.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->admin)->getJson(route('live-sync.version'))->assertOk();

        $this->assertSame(0, LiveSync::version());
    }

    public function test_a_refused_save_changes_nothing(): void
    {
        $this->actingAs($this->admin)->postJson(route('check-in.store'), ['child_id' => $this->child->id, 'session' => 'FULL'])
            ->assertStatus(422)->assertHeaderMissing('X-Live-Sync');

        $this->assertSame(0, LiveSync::version());
    }

    public function test_your_own_profile_does_not_redraw_everybody(): void
    {
        $this->actingAs($this->admin)->post(route('profile.name-format'), ['name_format' => 'first_last']);

        $this->assertSame(0, LiveSync::version());
    }

    public function test_every_login_can_ask_and_nobody_signed_out_can(): void
    {
        $cook = User::factory()->create(['role' => 'teacher']);
        $cook->forceFill(['login_type' => 'kitchen'])->save();

        $this->actingAs($cook)->getJson(route('live-sync.version'))->assertOk();

        auth()->logout();
        $this->getJson(route('live-sync.version'))->assertUnauthorized();
    }

    public function test_every_staff_page_carries_the_number_and_the_script(): void
    {
        $this->checkIn();

        foreach ([route('dashboard'), route('attendance.index'), route('check-in.index'), route('children.index'), route('kitchen.index')] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk()
                ->assertSee('<meta name="live-sync-version" content="1"', false)
                ->assertSee('window.liveSyncRefresh', false);
        }
    }

    public function test_messages_stays_out_of_it(): void
    {
        $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()
            ->assertSee('<meta name="live-sync" content="off">', false);
    }
}
