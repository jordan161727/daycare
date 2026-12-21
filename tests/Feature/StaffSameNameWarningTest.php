<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * QA round 7, B-08: two "Beth Jones" on the team. Add staff now asks before
 * opening a second account with a name already on the team; ticking "a
 * different person" saves it.
 */
class StaffSameNameWarningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->owner = User::factory()->create(['role' => 'admin', 'job_role' => null]);
        User::factory()->create(['role' => 'teacher', 'name' => 'Beth Jones', 'classroom' => 'PreK', 'job_role' => 'Assistant', 'email' => 'beth.prek@example.test']);
    }

    private function add(array $extra = [])
    {
        return $this->actingAs($this->owner)->from(route('teachers.create'))->post(route('teachers.store'), $extra + [
            'name' => '  beth   JONES ',
            'email' => 'beth.infant@example.test',
            'send_invite' => '1',
        ]);
    }

    public function test_a_name_already_on_the_team_is_asked_about_first(): void
    {
        $this->add()->assertRedirect(route('teachers.create'))->assertSessionHasErrors('same_name');
        $this->assertSame(1, User::where('name', 'Beth Jones')->count(), 'nothing saved yet');
        Mail::assertNothingSent();

        $html = $this->actingAs($this->owner)->get(route('teachers.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-same-name-warning', $html);
        $this->assertStringContainsString('There&#039;s already a Beth Jones on the team', $html);
        $this->assertStringContainsString('PreK · Assistant', $html);
        $this->assertStringContainsString('name="confirm_same_name"', $html);
        $this->assertStringContainsString('beth.infant@example.test', $html, 'what was typed is kept');
    }

    public function test_ticking_a_different_person_saves_the_second_account(): void
    {
        $this->add(['confirm_same_name' => '1'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue(User::where('email', 'beth.infant@example.test')->exists());
    }

    public function test_a_new_name_is_not_asked_about(): void
    {
        $this->add(['name' => 'Beth Jonas'])->assertSessionHasNoErrors();

        $this->assertTrue(User::where('email', 'beth.infant@example.test')->exists());
        $this->assertStringNotContainsString('data-same-name-warning', $this->actingAs($this->owner)->get(route('teachers.create'))->getContent());
    }

    public function test_the_add_staff_form_knows_the_team_names_to_warn_while_typing(): void
    {
        $html = $this->actingAs($this->owner)->get(route('teachers.create'))->assertOk()->getContent();

        $this->assertStringContainsString('data-same-name-live', $html);
        $this->assertStringContainsString('@input="check()"', $html);
        // Keyed the way the check reads what is typed: trimmed, single spaces, lower case.
        $this->assertTrue((bool) preg_match("/team: JSON\\.parse\\('(.*?)'\\)/", $html, $m), 'the team names are on the page');
        $team = json_decode(json_decode('"'.str_replace('"', '\"', $m[1]).'"'), true);
        $this->assertStringContainsString('PreK · Assistant · beth.prek@example.test', $team['beth jones'] ?? '');
    }

    public function test_dss_repeat_day_needs_a_range_of_days(): void
    {
        $html = $this->actingAs($this->owner)->get(route('dss.index'))->assertOk()->getContent();

        $this->assertStringContainsString(':disabled="! spansDays() || busy" @click="repeatDay()" data-repeat-day', $html);
        $this->assertStringContainsString('Select a range of days first', $html);
        $this->assertStringContainsString('spansDays() { const b = this.sel && this.box(); return !! b && b.c1 > b.c0; }', $html);
    }
}
