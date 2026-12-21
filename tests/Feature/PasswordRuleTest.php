<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Tests\TestCase;

/**
 * One password rule everywhere (QA, 16 Nov 2026): Password::defaults(), at
 * least twelve characters with letters and numbers.
 */
class PasswordRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_default_rule_is_twelve_with_letters_and_numbers(): void
    {
        $check = fn (string $p) => Validator::make(['p' => $p], ['p' => Password::defaults()])->passes();

        $this->assertFalse($check('abcdefgh123'));      // 11
        $this->assertFalse($check('abcdefghijkl'));     // no number
        $this->assertFalse($check('123456789012'));     // no letter
        $this->assertTrue($check('abcdefghi123'));
    }

    public function test_the_profile_refuses_an_eight_character_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('old-password')]);

        $this->actingAs($user)->put(route('profile.password.update'), [
            'current_password' => 'old-password', 'password' => 'short123', 'password_confirmation' => 'short123',
        ])->assertSessionHasErrors('password');

        $this->assertStringContainsString('At least 12 characters', $this->actingAs($user)->get(route('profile.edit'))->getContent());
    }

    public function test_the_director_cannot_set_a_short_password_from_the_staff_page(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director']);
        $teacher = User::factory()->create(['role' => 'teacher']);

        $this->actingAs($admin)->post(route('staff.password', $teacher), [
            'password' => 'eightch1', 'password_confirmation' => 'eightch1',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->post(route('staff.password', $teacher), [
            'password' => 'twelve-chars-1', 'password_confirmation' => 'twelve-chars-1',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('twelve-chars-1', $teacher->fresh()->password));

        $html = $this->actingAs($admin)->get(route('staff.show', $teacher))->getContent();
        $this->assertStringContainsString('name="password" minlength="12"', $html);
        $this->assertStringNotContainsString('minlength="8"', $html);
    }
    /**
     * The same rule and the same words on every form that sets a password
     * (App\Support\NewPassword, forgot-password round).
     */
    public function test_every_form_gives_the_same_message_for_the_same_mistake(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'password' => Hash::make('admin-password-1')]);
        $teacher = User::factory()->create(['role' => 'teacher', 'password' => Hash::make('teacher-pass-12')]);
        $noNumber = ['password' => 'abcdefghijklm', 'password_confirmation' => 'abcdefghijklm'];
        $mismatch = ['password' => 'twelve-chars-1', 'password_confirmation' => 'twelve-chars-2'];

        $forms = [
            'profile' => fn (array $p) => $this->actingAs($admin)->put(route('profile.password.update'), $p + ['current_password' => 'admin-password-1']),
            'staff record' => fn (array $p) => $this->actingAs($admin)->post(route('staff.password', $teacher), $p),
            'add teacher' => fn (array $p) => $this->actingAs($admin)->post(route('teachers.store'), $p + ['name' => 'New Person', 'email' => 'new.person@example.test', 'send_invite' => '0']),
        ];

        foreach ($forms as $form => $send) {
            $send($noNumber)->assertSessionHasErrors(['password' => 'Include at least one number.']);
            $send($mismatch)->assertSessionHasErrors(['password' => 'The two passwords don’t match. Type the same password in both boxes.']);
            $send(['password' => 'short1', 'password_confirmation' => 'short1'])->assertSessionHasErrors(['password' => 'Use at least 12 characters.']);
        }

        // Different from the one they have: the staff record and the profile.
        $this->actingAs($admin)->post(route('staff.password', $teacher), ['password' => 'teacher-pass-12', 'password_confirmation' => 'teacher-pass-12'])
            ->assertSessionHasErrors(['password' => 'Choose a password that’s different from your current one.']);
        $this->actingAs($admin)->put(route('profile.password.update'), ['current_password' => 'admin-password-1', 'password' => 'admin-password-1', 'password_confirmation' => 'admin-password-1'])
            ->assertSessionHasErrors(['password' => 'Choose a password that’s different from your current one.']);

        $this->assertFalse(User::where('email', 'new.person@example.test')->exists());
    }

    /** A new password ends other sessions, but not the one that changed it. */
    public function test_changing_your_own_password_keeps_you_signed_in_here(): void
    {
        $user = User::factory()->create(['role' => 'teacher', 'email' => 'tess@example.test', 'password' => Hash::make('old-password-12')]);

        $this->post(route('login.store'), ['email' => 'tess@example.test', 'password' => 'old-password-12']);
        $this->get(route('profile.edit'))->assertOk();

        $this->put(route('profile.password.update'), [
            'current_password' => 'old-password-12', 'password' => 'new-password-12', 'password_confirmation' => 'new-password-12',
        ])->assertSessionHasNoErrors();

        $this->get(route('profile.edit'))->assertOk();
        $this->assertAuthenticatedAs($user->fresh());
    }

    /** A director setting a teacher's password signs that teacher out elsewhere. */
    public function test_a_director_setting_a_password_signs_the_teacher_out_elsewhere(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'email' => 'tess@example.test', 'password' => Hash::make('old-password-12')]);
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director']);

        $this->post(route('login.store'), ['email' => 'tess@example.test', 'password' => 'old-password-12']);
        $this->get(route('profile.edit'))->assertOk();
        $teachersSession = session()->all();

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->post(route('staff.password', $teacher), ['password' => 'given-password-12', 'password_confirmation' => 'given-password-12'])->assertSessionHasNoErrors();

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withSession($teachersSession)->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
