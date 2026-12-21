<?php

namespace Tests\Feature\QA;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use App\Services\AppParent;
use App\Services\ParentAppRoster;
use App\Services\ParentOnboarding;
use App\Services\ParentPortal;
use Database\Factories\ChildFactory;
use Database\Factories\ChildPersonFactory;
use Database\Factories\PersonFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * QA automation, Dec 2026 — the Family app group (FA-01 … FA-05):
 * picking the app grown-up, invite codes and the flyer, "Need a fix",
 * "Invite all ready families", and merging duplicate child records.
 *
 * Nothing leaves the test: texts, pushes and emails are caught by
 * FakesOutbound.
 */
class FamilyAppQaTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();
        $this->travelTo(Carbon::parse('2026-12-16 10:00', config('app.timezone')));
        config(['app.url' => 'https://angelnest.example.test', 'daycare.parent_app.public_url' => null]);

        $this->admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Dana Director']);
    }

    /* ------------------------------------------------------------------
     * FA-01 — picking the app grown-up
     * ------------------------------------------------------------------ */

    public function test_FA01_picking_the_app_grown_up_moves_needs_a_choice_on_and_only_one_is_kept(): void
    {
        $child = ChildFactory::new()->inRoom('Toddler')->named('Adyan', 'Qachoice')->create();
        $mom = $this->parentOf($child, 'Tamanna Qachoice', '(716) 555-0101', 'Mother');
        $dad = $this->parentOf($child, 'Amir Qachoice', '(716) 555-0102', 'Father');

        // Two could use the app: the family needs a choice.
        $this->assertSame('choose', $this->rowOf($child)['task']);
        $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()
            ->assertSee('data-task="choose"', false);

        // Pick Mom from the Family app page's row.
        $this->actingAs($this->admin)
            ->postJson(route('children.people.app-parent', [$child, $mom]), ['back' => 1])
            ->assertOk()
            ->assertJsonPath('row.task', 'ready')
            ->assertJsonPath('message', 'Tamanna Qachoice will get the app for Adyan.');

        $this->assertTrue(AppParent::is($child->id, $mom->id), 'the pick is saved');
        $this->assertSame('ready', $this->rowOf($child)['task'], '"Needs a choice" moved on to ready to invite');
        $this->assertSame(1, $this->appParentCount($child));
        $this->assertDatabaseHas('activity_log', ['event' => 'app_parent', 'subject_id' => $child->id]);

        // Choosing a second grown-up replaces the first; never two at once.
        $this->actingAs($this->admin)
            ->postJson(route('children.people.app-parent', [$child, $dad]), ['back' => 1])
            ->assertOk()->assertJsonPath('row.task', 'ready');

        $this->assertSame(1, $this->appParentCount($child), 'only one app grown-up per child');
        $this->assertTrue(AppParent::is($child->id, $dad->id));
        $this->assertFalse((bool) ChildPerson::where('child_id', $child->id)->where('person_id', $mom->id)->value('is_app_parent'));
        $this->assertSame([$child->id], app(ParentPortal::class)->children($dad)->pluck('id')->all());
        $this->assertTrue(app(ParentPortal::class)->children($mom)->isEmpty(), 'the replaced grown-up no longer has the child in the app');
    }

    public function test_FA01_a_merge_never_leaves_two_app_grown_ups_on_one_child(): void
    {
        // The same child twice: Mom picked on one record, Dad on the other.
        $keep = ChildFactory::new()->named('Jace', 'Rivera')->create(['lan' => '20102']);
        $dupe = ChildFactory::new()->named('Jace', 'Rivera')->create(['lan' => '20103']);
        $mom = PersonFactory::new()->create(['name' => 'Maya Rivera']);
        $dad = PersonFactory::new()->create(['name' => 'Luis Rivera']);
        ChildPersonFactory::new()->between($keep, $mom)->appParent()->create();
        ChildPersonFactory::new()->between($dupe, $dad)->appParent()->create(['relationship' => 'Father']);

        $this->artisan('children:merge', ['keep' => '20102', 'others' => ['20103'], '--apply' => true])->assertSuccessful();

        $this->assertSame(2, ChildPerson::where('child_id', $keep->id)->count(), 'Dad moved over as a contact');
        // APP BUG (FA-01): children:merge moves the folded record's child_people rows as they are,
        // is_app_parent included, so the kept child ends up with two app grown-ups marked
        // (app/Console/Commands/MergeChildren.php:91-108, the move at :106 only rewrites child_id; it never
        // looks at is_app_parent). AppParent::of() then silently uses whichever comes first. Suggested fix: when a
        // moved child_people row has is_app_parent and the kept record already has one, move it with
        // is_app_parent=false (log that change too so --undo restores it) and list it under "FOR STAFF".
        $this->assertSame(1, $this->appParentCount($keep), 'only one app grown-up per child after a merge');
    }

    /* ------------------------------------------------------------------
     * FA-02 — invite codes, the slip and the flyer
     * ------------------------------------------------------------------ */

    public function test_FA02_a_code_lets_a_parent_join_and_a_regenerated_code_stops_the_old_one(): void
    {
        $child = ChildFactory::new()->inRoom('Toddler')->named('Kai', 'Qacode')->create();
        $rosa = $this->parentOf($child, 'Rosa Qacode', null, 'Mother');

        $res = $this->actingAs($this->admin)
            ->postJson(route('parent-app.invitations.store'), ['child_id' => $child->id, 'person_id' => $rosa->id])
            ->assertOk()->assertJsonPath('invite.status', 'active')->assertJsonPath('row.task', 'code');
        $old = $res->json('invite.code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $old);

        $invite = ParentInvite::sole();
        $this->assertSame('code', $invite->kind);
        $this->assertSame([], $this->texts, 'a code is handed over, not texted');

        // The slip and the flyer (with codes) both render with the code.
        $this->actingAs($this->admin)->get(route('parent-app.invitations.print', $invite))->assertOk()
            ->assertSee($old)->assertSee('Kai');
        $this->actingAs($this->admin)->get(route('parent-app.flyer', ['codes' => 'all']))->assertOk()
            ->assertSee('data-flyer-codes', false)->assertSee($old);

        // Regenerate: a new code, the old one stops.
        $new = $this->actingAs($this->admin)->postJson(route('parent-app.invitations.regenerate', $invite))
            ->assertOk()->json('invite.code');
        $this->assertNotSame($old, $new);
        $this->assertSame(1, ParentInvite::codes()->active()->count());

        $slip = ParentInvite::codes()->active()->sole();
        $this->actingAs($this->admin)->get(route('parent-app.invitations.print', $slip))->assertOk()
            ->assertSee($new)->assertDontSee($old);

        auth()->logout();
        $this->post(route('join.check'), ['code' => $old])->assertSessionHas('join_error', 'cancelled');

        // The new code joins: username and password.
        $this->post(route('join.check'), ['code' => $new])->assertRedirect(route('join.account'));
        $this->post(route('join.complete'), ['username' => 'rosa.qa', 'password' => 'Sunflower7', 'password_confirmation' => 'Sunflower7'])
            ->assertRedirect(route('join.done'));

        $this->assertSame(Person::APP_ACTIVE, $rosa->fresh()->app_status);
        $this->assertSame($rosa->id, app(ParentPortal::class)->passwordLogin('rosa.qa', 'Sunflower7')?->id);
        $this->assertSame(['Kai'], app(ParentPortal::class)->children($rosa->fresh())->pluck('first_name')->all());
        $this->assertSame('on', $this->rowOf($child)['task']);
        $this->assertSame([], $this->texts, 'nothing was texted');
    }

    public function test_FA02_flyer_without_store_links_shows_the_notice_and_no_broken_qr(): void
    {
        foreach ([null, ''] as $blank) {
            config(['daycare.parent_app.app_store_url' => $blank, 'daycare.parent_app.play_store_url' => $blank]);

            $html = $this->actingAs($this->admin)->get(route('parent-app.flyer'))->assertOk()
                ->assertSee('data-store-missing="iPhone"', false)
                ->assertSee('data-store-missing="Android"', false)
                ->assertSee('PARENT_APP_STORE_URL')
                ->assertSee('PARENT_APP_PLAY_URL')
                ->assertDontSee('data-store="iPhone"', false)
                ->assertDontSee('data-store="Android"', false)
                ->getContent();

            $this->assertNoBrokenImages($html, 'flyer with store links '.var_export($blank, true));
            $this->assertStringNotContainsString('alt="QR code', $html, 'no QR image for a store link not set');

            // The Family app page says which are missing.
            $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()
                ->assertSee('data-store-links-missing', false);
        }

        // With the links set, the codes are real SVG images.
        config(['daycare.parent_app.app_store_url' => 'https://apps.apple.com/app/angelnest/id1', 'daycare.parent_app.play_store_url' => 'https://play.google.com/store/apps/details?id=x']);
        $html = $this->actingAs($this->admin)->get(route('parent-app.flyer'))->assertOk()
            ->assertDontSee('data-store-missing', false)->getContent();
        $this->assertSame(2, preg_match_all('/<img[^>]+src="data:image\/svg\+xml[^"]+"[^>]*alt="QR code/', $html));
        $this->assertNoBrokenImages($html, 'flyer with store links set');
    }

    /* ------------------------------------------------------------------
     * FA-03 — no cell / short cell: "Need a fix", never texted (regression)
     * ------------------------------------------------------------------ */

    public function test_FA03_no_cell_and_short_cell_families_need_a_fix_and_get_no_text(): void
    {
        $noCell = ChildFactory::new()->inRoom('Toddler')->named('Nora', 'Qanocell')->create();
        $noCellMom = PersonFactory::new()->noCell()->create(['name' => 'Nina Qanocell']);
        ChildPersonFactory::new()->between($noCell, $noCellMom)->create();

        $short = ChildFactory::new()->inRoom('Toddler')->named('Sam', 'Qashort')->create();
        $shortDad = PersonFactory::new()->shortCell()->create(['name' => 'Sid Qashort']);
        ChildPersonFactory::new()->between($short, $shortDad)->create(['relationship' => 'Father']);

        // Picked as the app grown-up, but the number is short: still a fix.
        $pickedShort = ChildFactory::new()->inRoom('Infant')->named('Pia', 'Qapicked')->create();
        $pickedMom = PersonFactory::new()->create(['name' => 'Pat Qapicked', 'cell' => '555-0198']);
        ChildPersonFactory::new()->between($pickedShort, $pickedMom)->appParent()->create();

        $this->assertSame('nocell', $this->rowOf($noCell)['task']);
        $this->assertSame('short', $this->rowOf($short)['task']);
        $this->assertSame('short', $this->rowOf($pickedShort)['task']);

        $html = $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()->getContent();
        $this->assertSame(3, $this->needAFix($html), '"Need a fix" counts all three');
        $this->assertStringContainsString('data-row="'.$noCell->lan.'" data-state="cant" data-task="nocell"', $html);
        $this->assertStringContainsString('data-row="'.$short->lan.'" data-state="cant" data-task="short"', $html);
        $this->assertStringContainsString('data-row="'.$pickedShort->lan.'" data-state="cant" data-task="short"', $html);
        $this->assertSame(3, app(ParentAppRoster::class)->needsFix(), 'the sidebar badge agrees');

        // Nothing can text them: Invite all, the row's Invite, and the onboarding service itself.
        $this->actingAs($this->admin)->post(route('parent-app.invite-all'))
            ->assertRedirect()->assertSessionHas('success', 'Nobody is waiting for an invite.');
        foreach ([$noCell, $short, $pickedShort] as $child) {
            $this->actingAs($this->admin)->postJson(route('parent-app.invite', $child))->assertStatus(422);
        }
        try {
            app(ParentOnboarding::class)->sendInvite($short, $shortDad, $this->admin, resend: false);
            $this->fail('a short number must be refused');
        } catch (\DomainException) {
            // refused
        }

        $this->assertSame([], $this->texts, 'no text to a missing or short number');
        $this->assertSame([], $this->textsTo('555-0199'));
        $this->assertSame([], $this->textsTo('555-0198'));
        $this->assertSame(0, ParentInvite::count());
        $this->assertSame(Person::APP_NOT_INVITED, $shortDad->fresh()->app_status ?? Person::APP_NOT_INVITED);
    }

    /* ------------------------------------------------------------------
     * FA-04 — "Invite all ready families"
     * ------------------------------------------------------------------ */

    public function test_FA04_invite_all_texts_each_ready_family_once_and_never_twice(): void
    {
        $onboarding = app(ParentOnboarding::class);

        // Ready: app grown-up picked (a second parent with a good cell is not texted).
        $ava = ChildFactory::new()->named('Ava', 'Qaready')->create();
        $avaMom = $this->parentOf($ava, 'Alma Qaready', '(716) 555-0111', 'Mother', appParent: true);
        $avaDad = $this->parentOf($ava, 'Abe Qaready', '(716) 555-0112', 'Father');

        // Ready: the only grown-up who could be, with two children here (one text).
        $ben = ChildFactory::new()->named('Ben', 'Qaonly')->create();
        $bea = ChildFactory::new()->named('Bea', 'Qaonly')->inRoom('Infant')->create();
        $bo = $this->parentOf($ben, 'Bo Qaonly', '(716) 555-0121', 'Mother');
        ChildPersonFactory::new()->between($bea, $bo)->create();

        // Already joined.
        $cal = ChildFactory::new()->named('Cal', 'Qajoined')->create();
        $cara = $this->parentOf($cal, 'Cara Qajoined', '(716) 555-0131', 'Mother', appParent: true);
        $cara->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()->subDays(3)])->save();

        // Already invited by text.
        $dan = ChildFactory::new()->named('Dan', 'Qainvited')->create();
        $dee = $this->parentOf($dan, 'Dee Qainvited', '(716) 555-0141', 'Mother', appParent: true);
        $onboarding->sendInvite($dan, $dee, $this->admin, resend: false);

        // Needs a choice: two good cells, nobody picked.
        $eve = ChildFactory::new()->named('Eve', 'Qachoose')->create();
        $eMom = $this->parentOf($eve, 'Ema Qachoose', '(716) 555-0151', 'Mother');
        $eDad = $this->parentOf($eve, 'Eli Qachoose', '(716) 555-0152', 'Father');

        // No cell, and a short cell.
        $fay = ChildFactory::new()->named('Fay', 'Qanocell')->create();
        $fMom = $this->parentOf($fay, 'Flo Qanocell', null, 'Mother');
        $gus = ChildFactory::new()->named('Gus', 'Qashort')->create();
        $gDad = $this->parentOf($gus, 'Gil Qashort', '555-0199', 'Father');

        $this->texts = []; // forget Dee's earlier invite
        $invitesBefore = ParentInvite::count();

        $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()
            ->assertSee('data-invite-all', false);

        $this->actingAs($this->admin)->post(route('parent-app.invite-all'))
            ->assertRedirect()->assertSessionHas('success', 'Invites sent to 2 parents.');

        $this->assertCount(2, $this->texts, 'exactly one text to each ready family');
        $this->assertCount(1, $this->textsTo($avaMom->cell));
        $this->assertCount(1, $this->textsTo($bo->cell), 'one text for a grown-up with two children');
        foreach ([$avaDad, $cara, $dee, $eMom, $eDad, $gDad] as $nobody) {
            $this->assertSame([], $this->textsTo($nobody->cell), $nobody->name.' gets no invite');
        }
        $this->assertNull($fMom->fresh()->cell);
        $this->assertTrue(collect($this->texts)->every(fn ($t) => $t['secret'] && str_contains($t['body'], '/invite/')), 'each is the invite link text');
        $this->assertSame($invitesBefore + 2, ParentInvite::count());
        $this->assertSame(Person::APP_INVITED, $avaMom->fresh()->app_status);
        $this->assertSame(Person::APP_INVITED, $bo->fresh()->app_status);
        $this->assertSame('nudge', $this->rowOf($ava)['task']);

        // A double click is answered once.
        $this->actingAs($this->admin)->post(route('parent-app.invite-all'))->assertRedirect();
        $this->assertCount(2, $this->texts);

        // A deliberate second run later: nobody is waiting any more.
        $this->travel(5)->minutes();
        $this->actingAs($this->admin)->post(route('parent-app.invite-all'))
            ->assertRedirect()->assertSessionHas('success', 'Nobody is waiting for an invite.');
        $this->assertCount(2, $this->texts, 'running it twice does not resend');
        $this->assertSame($invitesBefore + 2, ParentInvite::count());
    }

    /* ------------------------------------------------------------------
     * FA-05 — merging duplicate child records
     * ------------------------------------------------------------------ */

    public function test_FA05_merging_a_duplicate_child_moves_everything_and_the_parent_sees_one_child(): void
    {
        $keep = ChildFactory::new()->inRoom('Toddler')->named('Jace', 'Rivera')->create(['lan' => '10102', 'dob' => '2024-06-01']);
        // The same boy typed again: "Jace  Rivera" (a double space), another LAN.
        $dupe = ChildFactory::new()->inRoom('Toddler')->named('Jace ', 'Rivera')->create(['lan' => '10103', 'dob' => '2024-06-01']);

        // Mom on both records, the app grown-up of both; Grandma only on the duplicate.
        $mom = PersonFactory::new()->create(['name' => 'Maya Rivera', 'cell' => '(716) 555-0161']);
        ChildPersonFactory::new()->between($keep, $mom)->appParent()->create();
        ChildPersonFactory::new()->between($dupe, $mom)->appParent()->create();
        $grandma = PersonFactory::new()->create(['name' => 'Rosa Rivera', 'cell' => '(716) 555-0162']);
        $grandmaLink = ChildPersonFactory::new()->between($dupe, $grandma)->create(['relationship' => 'Grandmother', 'is_guardian' => false, 'gets_texts' => false]);

        // Attendance on each.
        $keptDay = Attendance::create(['child_id' => $keep->id, 'attendance_date' => '2026-12-14', 'session' => 'FULL', 'signed_in_at' => '2026-12-14 08:00:00', 'signed_out_at' => '2026-12-14 16:00:00']);
        $dupeDays = collect(['2026-12-15', '2026-12-16'])->map(fn ($d) => Attendance::create(['child_id' => $dupe->id, 'attendance_date' => $d, 'session' => 'FULL', 'signed_in_at' => $d.' 08:00:00', 'signed_out_at' => $d.' 16:00:00']));

        // Documents on each.
        $keptDoc = DB::table('child_documents')->insertGetId(['child_id' => $keep->id, 'kind' => 'enrollment', 'name' => 'Enrollment form', 'created_at' => now(), 'updated_at' => now()]);
        $dupeDoc = DB::table('child_documents')->insertGetId(['child_id' => $dupe->id, 'kind' => 'medical', 'name' => 'Medical form', 'created_at' => now(), 'updated_at' => now()]);

        // Messages on each.
        $keptThread = DB::table('message_threads')->insertGetId(['kind' => 'room', 'child_id' => $keep->id, 'classroom' => 'Toddler', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $dupeThread = DB::table('message_threads')->insertGetId(['kind' => 'office', 'child_id' => $dupe->id, 'classroom' => 'Toddler', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('messages')->insert(['thread_id' => $keptThread, 'direction' => 'out', 'body' => 'Jace had a good nap', 'user_id' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $dupeMessage = DB::table('messages')->insertGetId(['thread_id' => $dupeThread, 'direction' => 'out', 'body' => 'Please bring spare socks', 'user_id' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);

        // Before: the app grown-up sees Jace twice.
        $this->assertCount(2, app(ParentPortal::class)->children($mom));

        // Plan first: nothing written.
        $this->artisan('children:merge', ['keep' => '10102', 'others' => ['10103']])
            ->expectsOutputToContain('PLAN ONLY — nothing was changed.')
            ->assertSuccessful();
        $this->assertSame($dupe->id, $dupeDays[0]->fresh()->child_id);
        $this->assertSame(0, DB::table('data_cleanup_log')->count());

        // Apply.
        $this->artisan('children:merge', ['keep' => '10102', 'others' => ['10103'], '--apply' => true])
            ->expectsOutputToContain('change(s) written. Batch: merge-10102-')
            ->assertSuccessful();

        // One child left on the roll; the duplicate archived, not deleted.
        $this->assertSame(Child::ARCHIVED, $dupe->fresh()->status);
        $this->assertSame(1, Child::where('first_name', 'like', 'Jace%')->where('status', '!=', Child::ARCHIVED)->count());

        // Attendance moved over.
        $this->assertSame(3, Attendance::where('child_id', $keep->id)->count());
        $this->assertSame(0, Attendance::where('child_id', $dupe->id)->count());
        $this->assertSame($keep->id, $keptDay->fresh()->child_id);

        // Contacts moved over: Grandma now on the kept record, Mom once.
        $this->assertSame($keep->id, $grandmaLink->fresh()->child_id);
        $this->assertSame(1, ChildPerson::where('child_id', $keep->id)->where('person_id', $mom->id)->count());
        $this->assertTrue(AppParent::is($keep->id, $mom->id));

        // Documents moved over.
        $this->assertSame($keep->id, (int) DB::table('child_documents')->where('id', $dupeDoc)->value('child_id'));
        $this->assertSame(2, DB::table('child_documents')->where('child_id', $keep->id)->count());
        $this->assertSame($keep->id, (int) DB::table('child_documents')->where('id', $keptDoc)->value('child_id'));

        // Messages moved over (the thread, and the message with it).
        $this->assertSame($keep->id, (int) DB::table('message_threads')->where('id', $dupeThread)->value('child_id'));
        $this->assertSame(2, DB::table('messages')->join('message_threads', 'messages.thread_id', '=', 'message_threads.id')->where('message_threads.child_id', $keep->id)->count());
        $this->assertSame($dupeThread, (int) DB::table('messages')->where('id', $dupeMessage)->value('thread_id'));

        // The parent sees Jace once in the family app — the service and the API.
        $this->assertSame([$keep->id], app(ParentPortal::class)->children($mom->fresh())->pluck('id')->all());
        $token = $mom->createToken('QA', ['parent'])->plainTextToken;
        $children = $this->withToken($token)->getJson(route('api.parent.me'))->assertOk()->json('children');
        $this->assertCount(1, $children);
        $this->assertSame('Jace Rivera', $children[0]['name']);

        // And the Family app page shows one row, with no duplicate notice.
        $this->assertCount(1, app(ParentAppRoster::class)->rows()->filter(fn ($r) => str_starts_with($r['child']['name'], 'Jace')));
        $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()->assertDontSee('data-dupe-notice', false);

        // Written to the log, field by field, so it can be undone.
        $batch = (string) DB::table('data_cleanup_log')->latest('id')->value('batch');
        $this->assertStringStartsWith('merge-10102-', $batch);
        $this->assertTrue(DB::table('data_cleanup_log')->where('batch', $batch)->where('table_name', 'children')->where('record_id', $dupe->id)->where('field', 'status')->exists());
        $this->assertTrue(DB::table('data_cleanup_log')->where('batch', $batch)->where('table_name', 'attendances')->exists());

        // APP BUG (FA-05): the merge is logged only in data_cleanup_log (the --undo table,
        // app/Console/Commands/Concerns/PlansLoggedChanges.php:88; no screen reads that table), never in
        // the activity log the office reads (activity_log via App\Services\AuditTrail), so a child record
        // changes with no trace in the app. Suggested fix: in MergeChildren::handle() after
        // writeChanges() succeeds (app/Console/Commands/MergeChildren.php:153),
        // call AuditTrail::record('child_merged', 'Merged LAN 10103 into LAN 10102 (batch …)', $keep, …,
        // ['kept' => $keep->id, 'folded' => [...], 'batch' => $batch]) — and one for --undo.
        $this->assertTrue(
            DB::table('activity_log')->where('subject_id', $keep->id)->where('event', 'like', '%merge%')->exists(),
            'the merge is written to the audit (activity) log'
        );
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    private function parentOf(Child $child, string $name, ?string $cell, string $rel, bool $appParent = false): Person
    {
        $person = PersonFactory::new()->create(['name' => $name, 'cell' => $cell]);
        $factory = ChildPersonFactory::new()->between($child, $person);
        ($appParent ? $factory->appParent() : $factory)->create(['relationship' => $rel]);

        return $person;
    }

    private function rowOf(Child $child): array
    {
        $row = ParentAppRoster::rowFor(app(ParentAppRoster::class)->rows(), $child->id);
        $this->assertNotNull($row, 'a row for '.$child->first_name);

        return $row;
    }

    private function appParentCount(Child $child): int
    {
        return ChildPerson::where('child_id', $child->id)->where('is_app_parent', true)->count();
    }

    /** The number on the "Need a fix" card. */
    private function needAFix(string $html): int
    {
        $this->assertSame(1, preg_match('/data-stat="fix">\s*<p class="fa-caps">Need a fix<\/p>\s*<b[^>]*>(\d+)<\/b>/', $html, $m), 'the Need a fix card');

        return (int) $m[1];
    }

    /** No <img> with an empty src, or a QR made for an empty link. */
    private function assertNoBrokenImages(string $html, string $where): void
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $imgs);
        foreach ($imgs[0] as $img) {
            $this->assertMatchesRegularExpression('/\bsrc="[^"\s]+"/', $img, "{$where}: an <img> with no src: {$img}");
            $this->assertDoesNotMatchRegularExpression('/src="(data:image\/svg\+xml;base64,)?"/', $img, "{$where}: an empty image: {$img}");
        }
    }
}
