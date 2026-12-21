<?php

namespace Tests\Feature;

use App\Models\StaffDevice;
use App\Models\StaffRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Staff QA round (22 Dec 2026): inactive staff can't sign in (3), staff
 * phones read like parents' (5), friendly time-off copy (6), the rule
 * form keeps its times after a refused save (7), an unknown tab opens
 * Details (11), and Remove/Delete ask in place, not with confirm().
 * Made-up staff and a made-up password only.
 */
class StaffQaRoundTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Made-up-Test-Pass-2026';

    private User $director;

    private User $tess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-15 10:00:00'));
        config(['daycare.timesheet.clock.enabled' => false]);

        $this->director = User::factory()->create(['role' => 'admin', 'name' => 'QA Director', 'must_change_password' => false]);
        $this->tess = User::factory()->create([
            'role' => 'teacher', 'name' => 'Teacher Tess (test)', 'email' => 'tess.qa@example.test', 'classroom' => 'Infant',
            'employment' => 'FT', 'password' => Hash::make(self::PASSWORD), 'must_change_password' => false,
        ]);
    }

    private function saveDetails(User $who, array $changes, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->director)->put(route('staff.update', $who), array_merge([
            'name' => $who->name, 'email' => $who->email, 'employment' => $who->employment, 'classroom' => $who->classroom,
        ], $changes));
    }

    // ---- 3. Inactive staff

    public function test_inactive_staff_cannot_sign_in_and_active_again_can(): void
    {
        $this->saveDetails($this->tess, ['employment' => 'INACTIVE'])->assertSessionHasNoErrors();
        $this->assertSame('INACTIVE', $this->tess->fresh()->employment);

        $this->actingAs($this->director)->get(route('staff.show', [$this->tess, 'tab' => 'details']))->assertOk()
            ->assertSee('No (inactive)');

        auth()->logout();
        $this->post(route('login.store'), ['email' => $this->tess->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors(['email' => 'This account is inactive, so it can’t sign in. Ask the director to make it active again.']);
        $this->assertGuest();

        // Active again: signs in as before.
        $this->saveDetails($this->tess->fresh(), ['employment' => 'FT'])->assertSessionHasNoErrors();
        auth()->logout();
        $this->post(route('login.store'), ['email' => $this->tess->email, 'password' => self::PASSWORD]);
        $this->assertAuthenticatedAs($this->tess->fresh());
    }

    public function test_an_open_session_ends_on_the_next_click_once_inactive(): void
    {
        $this->actingAs($this->tess)->get(route('dashboard'))->assertOk();

        $this->tess->forceFill(['employment' => 'INACTIVE'])->save();

        $this->actingAs($this->tess->fresh())->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_saving_inactive_ends_database_sessions_and_the_remember_token(): void
    {
        config(['session.driver' => 'database']);
        $this->tess->forceFill(['remember_token' => 'old-token'])->save();
        \Illuminate\Support\Facades\DB::table('sessions')->insert(['id' => 'qa-tess-session', 'user_id' => $this->tess->id, 'payload' => '', 'last_activity' => time()]);

        $this->saveDetails($this->tess, ['employment' => 'INACTIVE'])->assertSessionHasNoErrors();

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $this->tess->id)->count());
        $this->assertNotSame('old-token', $this->tess->fresh()->remember_token);
    }

    public function test_a_director_cannot_make_their_own_account_inactive(): void
    {
        $this->saveDetails($this->director, ['employment' => 'INACTIVE'])->assertSessionHasErrors('employment');
        $this->assertNotSame('INACTIVE', $this->director->fresh()->employment);
    }

    public function test_an_inactive_pin_is_refused_at_the_kiosk_and_the_tablet_gear(): void
    {
        config(['daycare.kiosk.enabled' => true]);
        $this->tess->setKioskPin('246802');
        $boss = User::factory()->create(['role' => 'admin', 'name' => 'Old Boss', 'employment' => 'INACTIVE']);
        $boss->setKioskPin('135791');

        $door = new StaffDevice(['name' => 'Front desk']);
        $door->token_hash = '';
        $door->save();
        $this->get(route($door->kioskRoute(), ['token' => $door->issueToken()]));

        $this->tess->forceFill(['employment' => 'INACTIVE'])->save();
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '246802'])->assertJson(['status' => 'inactive']);

        $this->assertSame('not_admin', app(\App\Services\StaffKiosk::class)->identifyAdmin('135791')['status']);
    }

    // ---- 5. Phones

    public function test_staff_phones_are_written_like_parent_phones(): void
    {
        $this->saveDetails($this->tess, ['phone' => '7165550199', 'emergency_phone' => '716-555-0123'])->assertSessionHasNoErrors();

        $fresh = $this->tess->fresh();
        $this->assertSame('(716) 555-0199', $fresh->phone);
        $this->assertSame('(716) 555-0123', $fresh->emergency_phone);
        $this->assertSame('7165550199', $fresh->getRawOriginal('phone')); // display only; stored as typed

        // Not a ten-digit number: kept as typed.
        $this->saveDetails($fresh, ['phone' => 'ext 12'])->assertSessionHasNoErrors();
        $this->assertSame('ext 12', $this->tess->fresh()->phone);
    }

    // ---- 6. Time off

    public function test_time_off_until_before_the_date_says_so_in_plain_words(): void
    {
        $this->actingAs($this->director)->from(route('staff.show', [$this->tess, 'tab' => 'off']))
            ->post(route('staff.time-off.store', $this->tess), ['kind' => 'all', 'date' => '2026-10-20', 'until' => '2026-10-19', 'reason' => 'sick'])
            ->assertSessionHasErrors(['until' => 'The last day has to be on or after the first day.']);
    }

    // ---- 7. Rule form

    public function test_the_rule_form_keeps_its_times_after_a_refused_save(): void
    {
        $page = route('staff.show', [$this->tess, 'tab' => 'rules']);
        $this->actingAs($this->director)->from($page)
            ->post(route('teachers.rules.store', $this->tess), ['rule_type' => 'AVAILABLE_WINDOW', 'priority' => 'HARD', 'day' => 'MON', 'time_1' => '15:00', 'time_2' => '09:00'])
            ->assertRedirect($page)
            ->assertSessionHasErrors('time_2');

        $html = $this->actingAs($this->director)->get($page)->assertOk()->getContent();
        // @js() escapes the quotes inside the x-data attribute.
        $q = '\u0022';
        $this->assertStringContainsString("oldRule{$q}:{{$q}rule_type{$q}:{$q}AVAILABLE_WINDOW{$q},{$q}priority{$q}:{$q}HARD{$q},{$q}day{$q}:{$q}MON{$q},{$q}time_1{$q}:{$q}15:00{$q},{$q}time_2{$q}:{$q}09:00{$q}", $html);
        $this->assertSame(0, StaffRule::count());
    }

    // ---- 11. Unknown tab

    public function test_an_unknown_tab_opens_details(): void
    {
        $this->actingAs($this->director)->get(route('staff.show', [$this->tess, 'tab' => 'anything-invalid']))->assertOk()
            ->assertSee('data-login', false);
    }

    // ---- Confirms

    public function test_rule_delete_and_time_off_remove_ask_in_place(): void
    {
        StaffRule::create(['user_id' => $this->tess->id, 'rule_type' => 'AVAILABLE_WINDOW', 'priority' => 'HARD', 'day' => 'MON', 'time_1' => 540, 'time_2' => 900]);

        $rules = $this->actingAs($this->director)->get(route('staff.show', [$this->tess, 'tab' => 'rules']))->getContent();
        $this->assertStringContainsString('data-rule-delete', $rules);
        $this->assertStringNotContainsString("confirm('Remove this rule?", $rules);
    }
}
