<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA retest 15 Dec 2026, item 1: a refused Add child came back empty with no
 * message — POST /children → 302 → GET /children/create.
 *
 * The cause, seen in a real browser: the duplicate-name check, asked in the
 * background as the form was being sent, landed between the refused POST and
 * the redirect, and used up the one request Laravel keeps a refused save's
 * errors and typed answers for. Every test here sends that background
 * request in the same gap, as the browser did.
 */
class AddChildKeepsInputTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** Answers from every tab, hidden fields included. */
    private array $answers = [
        'first_name' => 'QA', 'last_name' => 'Retest', 'nickname' => 'Q', 'gender' => 'Girl',
        'enrolled_on' => '2026-12-01', 'classroom_override' => 'Toddler', 'classroom_override_from' => '2026-12-01',
        'expected_hours_per_week' => '28.5', 'drop_off_time' => '07:30', 'pick_up_time' => '17:00',
        'address' => '12 Elm St', 'city' => 'Buffalo', 'zip' => '14201',
        'mother_email' => 'mom@example.com', 'emergency_telephone' => '(716) 555-0152',
        'other_notes' => 'Naps at noon', 'important_notes' => 'Peanut allergy',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 10:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
    }

    /** Send the form, let the background check land in the gap, then follow the redirect. */
    private function sendAndFollow(array $form): string
    {
        $this->actingAs($this->admin)->get(route('children.create'))->assertOk();
        $this->actingAs($this->admin)->from(route('children.create'))->post(route('children.store'), $form)
            ->assertRedirect(route('children.create'));

        // The duplicate check and live sync, as the browser sent them.
        $this->actingAs($this->admin)->getJson(route('children.duplicate-check', ['first_name' => 'QA', 'last_name' => 'Retest']))->assertOk();
        $this->actingAs($this->admin)->getJson(route('live-sync.version'))->assertOk();

        return $this->actingAs($this->admin)->get(route('children.create'))->assertOk()->getContent();
    }

    private function assertEverythingKept(string $html): void
    {
        foreach (['first_name' => 'QA', 'last_name' => 'Retest', 'nickname' => 'Q', 'city' => 'Buffalo', 'zip' => '14201', 'mother_email' => 'mom@example.com', 'emergency_telephone' => '(716) 555-0152', 'expected_hours_per_week' => '28.5'] as $field => $value) {
            $this->assertMatchesRegularExpression('~name="'.preg_quote($field, '~').'"[^>]*value="'.preg_quote(e($value), '~').'"|value="'.preg_quote(e($value), '~').'"[^>]*name="'.preg_quote($field, '~').'"~', $html, "{$field} kept");
        }
        $this->assertStringContainsString('>Naps at noon</textarea>', $html);
        $this->assertStringContainsString('>Peanut allergy</textarea>', $html);
        // The hidden fields and the wizard's own state.
        $this->assertMatchesRegularExpression('~name="enrolled_on"[^>]*value="2026-12-01"|value="2026-12-01"[^>]*name="enrolled_on"~', $html);
        $this->assertMatchesRegularExpression('~<option value="Toddler"\s+selected~', $html);
        $this->assertStringContainsString("days: JSON.parse('[1,3,5]')", $html);
        $this->assertMatchesRegularExpression('~value="07:30"~', $html);
        $this->assertStringContainsString('Kicks when held', $html, 'alert row kept');
    }

    private function form(array $extra): array
    {
        return $extra + $this->answers + ['schedule_days' => [1, 3, 5], 'alerts' => [['type' => 'note', 'text' => 'Kicks when held']]];
    }

    public function test_a_future_date_of_birth_is_refused_with_its_message_and_every_answer_kept(): void
    {
        $html = $this->sendAndFollow($this->form(['status' => 'Active', 'birth_date' => '2030-01-01']));

        $this->assertStringContainsString('The date of birth can’t be in the future.', $html);
        $this->assertMatchesRegularExpression('~name="birth_date"[^>]*value="2030-01-01"|value="2030-01-01"[^>]*name="birth_date"~', $html);
        $this->assertStringContainsString("status: 'Active'", $html);
        $this->assertEverythingKept($html);
        $this->assertSame(0, Child::count());
    }

    public function test_active_with_names_only_says_not_ready_and_keeps_every_answer(): void
    {
        $html = $this->sendAndFollow($this->form(['status' => 'Active']));

        $this->assertStringContainsString('Not ready to be Active', $html);
        $this->assertStringContainsString('data-activation-refused', $html);
        $this->assertEverythingKept($html);
        $this->assertSame(0, Child::count());
    }

    public function test_the_form_opens_on_the_tab_of_the_first_missing_field(): void
    {
        // A date of birth, but no guardian: Parents, not Enrollment (where Status is).
        $html = $this->sendAndFollow($this->form(['status' => 'Active', 'birth_date' => '2024-03-01']));
        $this->assertStringContainsString('index: 3,', $html);

        // No date of birth: Basics.
        $html = $this->sendAndFollow($this->form(['status' => 'Active']));
        $this->assertStringContainsString('index: 0,', $html);
    }

    public function test_pending_with_names_only_is_saved(): void
    {
        $this->actingAs($this->admin)->post(route('children.store'), ['first_name' => 'QA', 'last_name' => 'Retest', 'status' => 'Pending'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Pending', Child::sole()->status);
    }

    public function test_a_background_question_never_uses_up_a_page_s_flash_but_a_page_still_does(): void
    {
        // A page shown once shows its message once: the request after it has nothing left.
        $this->actingAs($this->admin)->post(route('children.store'), ['first_name' => 'Ana', 'last_name' => 'Ok', 'status' => 'Pending'])->assertSessionHas('success');
        $this->actingAs($this->admin)->get(route('children.index'))->assertOk();
        $this->actingAs($this->admin)->getJson(route('live-sync.version'))->assertOk();
        $this->assertFalse(session()->has('success'));
    }
}
