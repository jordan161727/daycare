<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * QA, 16 Dec 2026: Add child and the child record warned about unsaved
 * changes with beforeunload only, which iOS Safari never shows — a half
 * filled form on an iPad was lost without a word. Now links and Back inside
 * the app ask in the app's own dialog, and Add child keeps a text-only draft
 * on the device, offered back when the page opens again and cleared once the
 * child is saved. The desktop beforeunload warning stays.
 */
class UnsavedChangesOnIosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00'));
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
    }

    public function test_typing_a_link_and_back_ask_first_and_the_draft_comes_back(): void
    {
        $node = $this->node();
        if (! $node || ! is_file(base_path('node_modules/jsdom/package.json')) || ! is_file(base_path('node_modules/alpinejs/dist/cdn.js'))) {
            $this->markTestSkipped('node, jsdom and Alpine are needed.');
        }

        $address = route('children.create');
        $html = $this->actingAs($this->admin)->get($address)->assertOk()->getContent();
        $file = tempnam(sys_get_temp_dir(), 'add').'.html';
        file_put_contents($file, $html);

        $process = new Process([$node, base_path('tests/js/leave-guard.cjs'), $file, base_path('node_modules/alpinejs/dist/cdn.js'), $address], base_path(), ['NODE_PATH' => base_path('node_modules')]);
        $process->setTimeout(90)->run();
        @unlink($file);

        $result = json_decode($process->getOutput(), true);
        $this->assertIsArray($result, 'No JSON: '.$process->getOutput().$process->getErrorOutput());
        $this->assertSame([], $result['errors'], json_encode($result));

        $this->assertSame('children.create.draft.'.$this->admin->id, $result['key'], 'one draft per signed-in person');
        $this->assertTrue($result['draftSaved'], 'the typed name is kept on the device');
        $this->assertFalse($result['draftHasToken'], 'no token, photo or send key in the draft');
        $this->assertTrue($result['historyPushed'], 'Back is armed once the form is dirty');
        $this->assertTrue($result['linkHeld'], json_encode($result));
        $this->assertStringContainsString('You have unsaved changes', $result['dialogText']);
        $this->assertStringContainsString('Leave anyway', $result['dialogText']);
        $this->assertTrue($result['stayed']);
        $this->assertTrue($result['backHeld'], 'Back asks first');
        $this->assertTrue($result['backStayed']);
        $this->assertTrue($result['leftOnLeave'], 'Leave anyway leaves');
        // B-23: Leave anyway lets go for good — no browser prompt after the app's, the draft kept.
        $this->assertFalse($result['beforeunloadAfterLeave'], 'beforeunload still held the page after Leave anyway');
        $this->assertFalse($result['dirtyAfterLeave']);
        $this->assertTrue($result['draftKeptOnLeave']);
        $this->assertTrue($result['noPushUnderDialog'], 'a change under the dialog pushed a history entry');

        $this->assertTrue($result['offered'], json_encode($result));
        $this->assertStringContainsString('Restore your unsaved draft', $result['offerText']);
        $this->assertSame('', $result['beforeRestore'], 'nothing is filled in until Restore is pressed');
        $this->assertSame('Ava', $result['restored']);
        $this->assertSame('Ava', $result['alpineSawIt'], 'the form itself knows the restored name');
        $this->assertTrue($result['offerGone']);
        $this->assertTrue($result['discarded']);

        // B-29: Cancel clears the draft, even with a save still waiting.
        $this->assertTrue($result['cancelHadDraft'], 'a draft to clear');
        $this->assertTrue($result['cancelFound']);
        $this->assertFalse($result['cancelDialog'], 'Cancel is a choice to leave, not held');
        $this->assertTrue($result['cancelLeft'], 'Cancel leaves');
        $this->assertFalse($result['cancelPrompt'], 'no browser prompt after Cancel');
        $this->assertNull($result['cancelDraftLeft'], 'Cancel left a draft behind');

        // B-22: iOS never sends beforeunload. A hidden page keeps the draft at
        // once; the menu's Sign out and a page's script moving on ask in the
        // app's dialog; a page back from the back-forward cache guards again.
        $this->assertTrue($result['flushedOnHide'], 'switching app inside 400 ms lost the typing');
        $this->assertTrue($result['signOutFound']);
        $this->assertTrue($result['signOutHeld'], 'Sign out left unsaved changes without asking');
        $this->assertTrue($result['scriptGoHeld'], 'leaveGuard.go moved on without asking');
        $this->assertTrue($result['guardsAfterBfcache'], 'a page back from the cache stopped guarding');
    }

    public function test_message_parents_on_the_record_goes_through_the_guard(): void
    {
        $child = Child::create(['lan' => '5002', 'first_name' => 'Ava', 'last_name' => 'Cruz', 'status' => 'Active', 'classroom' => 'Toddler', 'dob' => '2024-03-01']);
        $show = $this->actingAs($this->admin)->get(route('children.show', $child))->assertOk()->getContent();

        $this->assertStringContainsString('this.goOut(data.compose)', $show);
        $this->assertStringContainsString('goOut(url) { window.leaveGuard ? window.leaveGuard.go(url)', $show);
        $this->assertStringNotContainsString('window.location.href = data.compose', $show);
    }

    public function test_the_draft_is_cleared_once_the_child_is_saved(): void
    {
        $this->actingAs($this->admin)->post(route('children.store'), ['first_name' => 'Ava', 'last_name' => 'Cruz', 'status' => 'Pending'])
            ->assertSessionHas('child_draft_saved', true);

        $this->actingAs($this->admin)->get(route('children.index', ['status' => 'Pending']))->assertOk()
            ->assertSee('<script data-draft-cleared>try { localStorage.removeItem(\'children.create.draft.'.$this->admin->id.'\'); }', false);

        // Only on that one page after the save.
        $this->actingAs($this->admin)->get(route('children.index'))->assertDontSee('data-draft-cleared', false);
    }

    public function test_signing_out_wipes_every_draft_on_the_device(): void
    {
        $this->actingAs($this->admin)->post(route('logout'))->assertRedirect(route('login'))->assertSessionHas('signed_out', true);

        $this->get(route('login'))->assertOk()
            ->assertSee('<script data-drafts-wiped>', false)
            ->assertSee("k.indexOf('children.create.draft.') === 0", false);

        // An ordinary visit to the sign-in page leaves drafts alone.
        $this->get(route('login'))->assertDontSee('data-drafts-wiped', false);
    }

    public function test_a_form_sent_back_by_the_server_is_not_offered_an_old_draft(): void
    {
        $this->actingAs($this->admin)->from(route('children.create'))->post(route('children.store'), ['first_name' => '', 'last_name' => ''])->assertSessionHasErrors();
        $this->actingAs($this->admin)->get(route('children.create'))->assertSee('data-draft-sent-back="1"', false);
    }

    public function test_desktop_keeps_beforeunload_and_the_record_page_asks_too(): void
    {
        $add = $this->actingAs($this->admin)->get(route('children.create'))->getContent();
        $this->assertStringContainsString("window.addEventListener('beforeunload'", $add);
        $this->assertStringContainsString('window.leaveGuard = {', $add);

        // Editing a card on the record: the same dialog, on top of beforeunload.
        $child = Child::create(['lan' => '5001', 'first_name' => 'Ava', 'last_name' => 'Cruz', 'status' => 'Active', 'classroom' => 'Toddler', 'dob' => '2024-03-01']);
        $show = $this->actingAs($this->admin)->get(route('children.show', $child))->assertOk()->getContent();
        $this->assertStringContainsString('window.leaveGuard = {', $show);
        $this->assertStringContainsString('window.leaveGuard?.add(() => this.dirty, () => { this.dirty = false; });', $show);
        $this->assertStringContainsString("window.addEventListener('beforeunload'", $show);
        // No draft kept for an existing record.
        $this->assertStringNotContainsString('data-child-draft=', $show);
    }

    private function node(): ?string
    {
        foreach (['node', 'node.exe'] as $candidate) {
            $which = new Process(PHP_OS_FAMILY === 'Windows' ? ['where', $candidate] : ['which', $candidate]);
            $which->run();
            if ($which->getExitCode() === 0) {
                return trim(strtok($which->getOutput(), "\r\n")) ?: $candidate;
            }
        }

        return null;
    }
}
