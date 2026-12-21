<?php

namespace Tests\Feature;

use App\Models\Chore;
use App\Models\FridgeLog;
use App\Models\FridgeLogChange;
use App\Models\KitchenStockItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * Fridge readings can be corrected or removed — with a reason, by the
 * director or whoever logged it that day — and nothing is lost (QA, 17 Dec
 * 2026). Remove buttons ask in the page, not with confirm(). Test accounts
 * only, made here; password "password".
 */
class KitchenFridgeHistoryTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();
        config(['daycare.timesheet.clock.enabled' => false]);
    }

    private function staff(string $email, array $attrs = []): User
    {
        return User::factory()->create($attrs + ['email' => $email, 'must_change_password' => false, 'role' => 'teacher', 'classroom' => null])->fresh();
    }

    private function signIn(User $user): void
    {
        $this->post(route('logout'));
        $this->from(route('login'))->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    }

    private function reading(User $by, array $attrs = []): FridgeLog
    {
        return FridgeLog::create($attrs + ['fridge' => 'Fridge', 'temperature' => 45, 'logged_at' => now(), 'user_id' => $by->id]);
    }

    public function test_whoever_logged_it_corrects_it_that_day_with_a_reason_and_the_old_value_is_kept(): void
    {
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen']);
        $reading = $this->reading($cook);
        $this->signIn($cook);

        $page = $this->get('/kitchen')->assertOk()->getContent();
        $this->assertStringContainsString('data-fridge-correct', $page);
        $this->assertStringContainsString('data-fridge-remove', $page);

        // No reason: refused, nothing changes.
        $this->patch(route('kitchen.fridge.update', $reading), ['fridge' => 'Fridge', 'temperature' => 38, 'reading_id' => $reading->id])->assertSessionHasErrors('reason');
        $this->assertSame(45.0, $reading->fresh()->temperature);

        $this->patch(route('kitchen.fridge.update', $reading), ['fridge' => 'Fridge', 'temperature' => 38, 'reason' => 'Read the wrong dial'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(38.0, $reading->fresh()->temperature);

        $change = FridgeLogChange::sole();
        $this->assertSame(['corrected', $cook->id, 45.0, 38.0, 'Read the wrong dial'], [$change->action, $change->user_id, $change->old_temperature, $change->new_temperature, $change->reason]);

        $this->get('/kitchen')->assertOk()
            ->assertSee('data-fridge-corrected', false)
            ->assertSee('Changes to today')
            ->assertSee('45.0°F → Fridge 38.0°F', false)
            ->assertSee('Read the wrong dial');
    }

    public function test_a_removed_reading_is_hidden_but_kept_with_who_when_and_why(): void
    {
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen']);
        $reading = $this->reading($cook, ['note' => 'QA door open']);
        $this->signIn($cook);

        $this->delete(route('kitchen.fridge.destroy', $reading))->assertSessionHasErrors('reason');
        $this->assertNull($reading->fresh()->removed_at);

        $this->delete(route('kitchen.fridge.destroy', $reading), ['reason' => 'Logged twice'])->assertSessionHasNoErrors();

        $fresh = $reading->fresh();
        $this->assertNotNull($fresh, 'never deleted: a food-safety record');
        $this->assertNotNull($fresh->removed_at);
        $this->assertSame($cook->id, $fresh->removed_by);
        $this->assertSame(['removed', 45.0, 'QA door open', 'Logged twice'], [FridgeLogChange::sole()->action, FridgeLogChange::sole()->old_temperature, FridgeLogChange::sole()->old_note, FridgeLogChange::sole()->reason]);

        $html = $this->get('/kitchen')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-fridge-reading="'.$reading->id.'"', $html);
        $this->assertStringContainsString('data-fridge-change="removed"', $html);
        $this->assertStringContainsString('Logged twice', $html);

        // Gone from the log: it cannot be removed or corrected again.
        $this->delete(route('kitchen.fridge.destroy', $reading), ['reason' => 'again'])->assertForbidden();
        $this->assertSame(1, FridgeLogChange::count());
    }

    public function test_only_the_director_or_the_person_who_logged_it_that_day(): void
    {
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen']);
        $other = $this->staff('qa.cook2@example.test', ['login_type' => 'kitchen']);
        $teacher = $this->staff('qa.teach@example.test', ['classroom' => 'Toddler']);
        $director = $this->staff('qa.dir@example.test', ['role' => 'admin', 'login_type' => 'director']);
        $reading = $this->reading($cook);
        $fix = ['fridge' => 'Fridge', 'temperature' => 39, 'reason' => 'QA'];

        // Another kitchen worker: no buttons, and refused on the server.
        $this->signIn($other);
        $this->assertStringNotContainsString('data-fridge-correct', $this->get('/kitchen')->getContent());
        $this->patch(route('kitchen.fridge.update', $reading), $fix)->assertForbidden();
        $this->delete(route('kitchen.fridge.destroy', $reading), ['reason' => 'QA'])->assertForbidden();

        // A teacher reads the page but changes nothing.
        $this->signIn($teacher);
        $this->patch(route('kitchen.fridge.update', $reading), $fix)->assertForbidden();

        // The one who logged it, the next day: too late.
        $this->travel(1)->days();
        $this->signIn($cook);
        $this->patch(route('kitchen.fridge.update', $reading), $fix)->assertForbidden();
        $this->assertSame(45.0, $reading->fresh()->temperature);
        $this->assertSame(0, FridgeLogChange::count());

        // The director, any day.
        $this->signIn($director);
        $this->patch(route('kitchen.fridge.update', $reading), $fix)->assertSessionHasNoErrors();
        $this->assertSame(39.0, $reading->fresh()->temperature);
        $this->assertSame($director->id, FridgeLogChange::sole()->user_id);
    }

    public function test_a_correction_still_too_warm_warns(): void
    {
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen']);
        $reading = $this->reading($cook, ['fridge' => 'Freezer', 'temperature' => 10]);
        $this->signIn($cook);

        $this->patch(route('kitchen.fridge.update', $reading), ['fridge' => 'Freezer', 'temperature' => 4, 'reason' => 'Typo'])
            ->assertSessionHas('warning');
    }

    public function test_remove_buttons_ask_in_the_page_not_with_a_browser_pop_up(): void
    {
        $director = $this->staff('qa.dir@example.test', ['role' => 'admin', 'login_type' => 'director']);
        $chore = Chore::create(['name' => 'QA wipe tables', 'active' => true]);
        $item = KitchenStockItem::create(['name' => 'QA milk']);
        $this->reading($director);
        $this->signIn($director);

        foreach (['/chores' => 'data-chore-remove', '/kitchen' => 'data-stock-remove'] as $url => $marker) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('return confirm(', $html, $url.' must not use confirm()');
            $this->assertStringContainsString('data-inline-confirm', $html);
            $this->assertStringContainsString($marker, $html);
            $this->assertStringContainsString('data-confirm-yes', $html);
            $this->assertStringContainsString('data-confirm-cancel', $html);
        }
        $this->assertStringContainsString('data-fridge-remove', $this->get('/kitchen')->getContent());

        // The Yes still removes.
        $this->delete(route('chores.destroy', $chore))->assertRedirect();
        $this->delete(route('kitchen.stock.destroy', $item))->assertRedirect();
        $this->assertSame(0, KitchenStockItem::count());
    }
}
