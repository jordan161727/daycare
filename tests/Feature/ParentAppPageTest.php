<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use App\Services\AppParent;
use App\Services\ParentAppRoster;
use App\Services\ParentPortal;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Parent app page (24 Nov 2026): one row a CHILD — QA saw Aariz three
 * times, once for each adult on his record — with its App parent, where
 * they are with AngelNest, and the one thing to fix when nobody can be.
 */
class ParentAppPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<string, Child> */
    private array $c = [];

    /** @var array<string, Person> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-24 10:00', config('app.timezone')));
        $this->app->instance(Texter::class, new class extends Texter
        {
            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool { return true; }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool { return true; }
        });

        $this->admin = User::create(['name' => 'Dana Reyes', 'email' => 'dana@example.com', 'password' => 'password', 'role' => 'admin']);

        // Aariz, as QA saw him: three adults, only one with a usable number.
        $this->c['aariz'] = $this->child('Aariz', 'Alam');
        $this->p['nazma'] = $this->link('aariz', 'Nazma Begum', '555-0123', 'Mother');
        $this->p['mohammed'] = $this->link('aariz', 'Mohammed Alam', '', 'Father');
        $this->p['test'] = $this->link('aariz', 'Test Parent', '(555) 555-0159', 'Test');

        // Two who could: a pick.
        $this->c['adyan'] = $this->child('Adyan', 'Chowdhury');
        $this->p['tamanna'] = $this->link('adyan', 'Tamanna Khan', '(555) 555-7035', 'Mother');
        $this->p['amir'] = $this->link('adyan', 'Amir Chowdhury', '(555) 555-9884', 'Father');

        // Nobody with Texts: a guardian to make the App parent.
        $this->c['nora'] = $this->child('Nora', 'Bell');
        $this->p['leah'] = $this->link('nora', 'Leah Bell', '(555) 555-0191', 'Mother', ['gets_texts' => false]);

        // Restricted only, nobody on file, and withdrawn after an invite.
        $this->c['lily'] = $this->child('Lily', 'Chen');
        $this->link('lily', 'Mark Hollis', '(555) 555-0174', 'Father', ['restriction' => 'Court order']);
        $this->c['empty'] = $this->child('Eli', 'Nobody');
        $this->c['noah'] = $this->child('Noah', 'Brooks', ['withdrawn_on' => '2026-10-31']);
        $this->p['jasmine'] = $this->link('noah', 'Jasmine Brooks', '(555) 555-0119', 'Mother');
        $this->p['jasmine']->forceFill(['app_status' => Person::APP_INVITED])->save();
        DB::table('children')->where('id', $this->c['noah']->id)->update(['status' => 'Inactive']);

        // The three app states, one sibling pair sharing their mother.
        $this->c['theo'] = $this->child('Theo', 'Martin');
        $this->p['paul'] = $this->link('theo', 'Paul Martin', '(555) 555-0178', 'Father');
        $this->c['mia'] = $this->child('Mia', 'Lopez');
        $this->p['olivia'] = $this->link('mia', 'Olivia Lopez', '(555) 555-0150', 'Mother');
        $this->p['olivia']->forceFill(['app_status' => Person::APP_INVITED])->save();
        $this->c['ayaan'] = $this->child('Ayaan', 'Rahman');
        $this->c['zara'] = $this->child('Zara', 'Rahman');
        $this->p['nazmaR'] = $this->link('ayaan', 'Nazma Rahman', '(555) 555-0160', 'Mother');
        ChildPerson::create(['child_id' => $this->c['zara']->id, 'person_id' => $this->p['nazmaR']->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);
        $this->p['nazmaR']->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()->subDays(3)])->save();
    }

    public function test_one_row_a_child_with_its_app_parent_and_the_fix(): void
    {
        $rows = app(ParentAppRoster::class)->rows()->keyBy(fn ($r) => $r['child']['name']);

        // Aariz once, and the only one who could is his App parent.
        $this->assertCount(1, app(ParentAppRoster::class)->rows()->filter(fn ($r) => $r['child']['name'] === 'Aariz Alam'));
        $this->assertSame(['never', 'Test Parent'], [$rows['Aariz Alam']['state'], $rows['Aariz Alam']['name']]);

        $this->assertSame('Pick the app parent — 2 could use it', $rows['Adyan Chowdhury']['problem']['text']);
        $this->assertSame(['Tamanna Khan', 'Amir Chowdhury'], array_column($rows['Adyan Chowdhury']['candidates'], 'name'));
        $this->assertSame(['make', ['Leah Bell']], [$rows['Nora Bell']['problem']['fix'], array_column($rows['Nora Bell']['candidates'], 'name')]);
        $this->assertSame('review', $rows['Lily Chen']['problem']['fix']);
        $this->assertSame('add', $rows['Eli Nobody']['problem']['fix']);
        $this->assertSame('Child is withdrawn', $rows['Noah Brooks']['problem']['text']);
        $this->assertSame('never', $rows['Theo Martin']['state']);
        $this->assertSame('invited', $rows['Mia Lopez']['state']);
        $this->assertSame(['using', 'using'], [$rows['Ayaan Rahman']['state'], $rows['Zara Rahman']['state']]);

        $this->assertSame(
            ['using' => 2, 'invited' => 1, 'never' => 2, 'cant' => 5, 'fixable' => 3, 'blocked' => 2, 'all' => 10],
            ParentAppRoster::counts(app(ParentAppRoster::class)->rows()),
        );
    }

    public function test_the_family_app_page_shows_progress_tasks_and_each_row_state(): void
    {
        $html = $this->actingAs($this->admin)->get(route('parent-app.index'))
            ->assertOk()
            ->assertSee('<h1>Family app</h1>', false)
            ->assertSee('Print parent flyer')
            ->assertSee('Invite all ready families')
            ->assertSee('Include codes on flyer')
            ->assertSee('Invite codes don’t — share them by message, in person, or on a printed slip.', false)
            // 10 children, 9 without the Test Parent's; the cards add up the rest.
            ->assertSeeInOrder(['data-stat="children"', '>9</b>', 'Test Parent not counted', 'data-stat="on"', '>2</b>', 'data-stat="text"', '>1</b>',
                'data-stat="code"', '>0</b>', 'All codes current', 'data-stat="fix"', '>3</b>'], false)
            ->assertSee('2 more are restricted or withdrawn')
            ->assertSeeInOrder(['All families', 'Needs a choice', 'No cell number', 'Number too short', 'Code shared, not joined', 'Code expired', 'Invited by text, not joined', 'No parent on record'])
            ->assertSee('Select families to generate or print codes in bulk')
            ->assertSeeInOrder(['Generate codes for selected', 'Print codes for selected'])
            ->assertSeeInOrder(['>Child</th>', '>App grown-up</th>', '>Cell</th>', '>Status</th>', '>Next step</th>'], false)
            // Needs a choice: pick first, a pill for each who could.
            ->assertSee('Needs a choice')
            ->assertSee('Pick app grown-up')
            ->assertSee('Pick first, then generate a code')
            ->assertSee('Tamanna Khan · Mother')
            ->assertSee('Amir Chowdhury · Father')
            ->assertSee('Leah Bell · Mother')
            ->assertSee('Add a parent or guardian to invite')
            ->assertSee('>Add a parent</a>', false)
            ->assertSee('Restricted')
            ->assertSee('Ready to invite')
            ->assertSee('Send invite')
            ->assertSee('Use a code instead')
            ->assertSee('Invited by text')
            ->assertSee('Resend invite')
            ->assertSee('Joined Nov 21')
            ->assertSee('View family')
            ->assertSee('Withdrawn')
            // The sidebar: renamed, with the amber badge.
            ->assertSee('style="background: #b45309;" data-needs-fix title="Need a fix before we can invite">3</span>', false)
            ->getContent();

        // Grouped by room, in the order the rooms are walked.
        $this->assertStringContainsString('data-group="Toddler"', $html);
    }

    public function test_cell_problems_say_what_to_ask_for(): void
    {
        $this->p['nazma']->update(['cell' => null]);
        $this->p['test']->update(['cell' => null]);
        $this->c['kai'] = $this->child('Kai', 'Short');
        $this->link('kai', 'Rosa Short', '555-0199', 'Mother');

        $this->actingAs($this->admin)->get(route('parent-app.index'))
            // No text possible: make a code instead, or put the number right.
            ->assertSeeInOrder(['No cell number', 'No cell number', 'Generate invite code', 'Add cell number', 'Text invite needs a valid cell number'])
            ->assertSeeInOrder(['555-0199', 'Too short — needs the area code', 'Number too short', 'Generate invite code', 'Fix cell number']);
    }

    public function test_one_child_kept_as_several_records_is_one_row_and_one_pick_covers_them_all(): void
    {
        // As in the real data (25 Nov 2026): Jace Miller twice in Infant,
        // the same six grown-ups on each record.
        $jessica = Person::create(['name' => 'Jessica Miller', 'cell' => '(555) 555-0101']);
        $william = Person::create(['name' => 'William Miller', 'cell' => '(555) 555-0102']);
        foreach ([1, 2] as $i) {
            $this->c['jace'.$i] = $this->child('Jace', 'Miller', ['classroom' => 'Infant', 'classroom_override' => 'Infant', 'dob' => '2026-01-07']);
            foreach ([[$jessica, 'Mother'], [$william, 'Father']] as [$p, $rel]) {
                ChildPerson::create(['child_id' => $this->c['jace'.$i]->id, 'person_id' => $p->id, 'relationship' => $rel, 'is_guardian' => true, 'gets_texts' => true]);
            }
        }
        // A different Jace Miller (another birthday) stays his own row.
        $this->c['jaceB'] = $this->child('Jace', 'Miller', ['classroom' => 'Infant', 'classroom_override' => 'Infant', 'dob' => '2025-09-01']);

        $rows = app(ParentAppRoster::class)->rows()->filter(fn ($r) => $r['child']['name'] === 'Jace Miller');
        $this->assertCount(2, $rows, 'the two records are one row; the other Jace is another');
        $this->assertSame([$this->c['jace1']->id, $this->c['jace2']->id], $rows->first(fn ($r) => count($r['child']['records']) === 2)['child']['records']);

        $html = $this->actingAs($this->admin)->get(route('parent-app.index'))
            ->assertSee('has 2 records in Infant, shown once here. Merge the records so Jessica or William sees Jace once in the app.', false)
            ->assertSee('>2 records linked</span>', false)
            ->getContent();
        $this->assertSame(2, substr_count($html, '>Jace Miller</a>'));

        // One pick makes Jessica the app grown-up on both records; one invite.
        $this->actingAs($this->admin)->postJson(route('children.people.app-parent', [$this->c['jace1'], $jessica]), ['back' => 1])
            ->assertOk()->assertJsonPath('row.task', 'ready');
        $this->assertSame(2, ChildPerson::where('person_id', $jessica->id)->where('is_app_parent', true)->count());
        $this->actingAs($this->admin)->postJson(route('parent-app.invite', $this->c['jace2']))
            ->assertOk()->assertJsonPath('lan', $this->c['jace1']->lan);
        $this->assertSame(1, ParentInvite::where('person_id', $jessica->id)->count());
    }

    public function test_the_flyer_prints_and_names_no_family(): void
    {
        $this->actingAs($this->admin)->get(route('parent-app.flyer'))
            ->assertOk()
            ->assertSee('Follow your child’s day on AngelNest', false)
            ->assertSee('Sign in with your cell number')
            ->assertDontSee('Nazma');
    }

    public function test_the_flyer_has_a_code_to_scan_for_iphone_and_one_for_android(): void
    {
        // No store links yet: no codes, a note for staff that does not print.
        config(['daycare.parent_app.app_store_url' => null, 'daycare.parent_app.play_store_url' => null]);
        $this->actingAs($this->admin)->get(route('parent-app.flyer'))
            ->assertSee('data-store-missing="iPhone"', false)
            ->assertSee('data-store-missing="Android"', false)
            ->assertSee('PARENT_APP_STORE_URL')
            ->assertDontSee('data:image/svg+xml', false);

        config([
            'daycare.parent_app.app_store_url' => 'https://apps.apple.com/us/app/angelnest/id0000000000',
            'daycare.parent_app.play_store_url' => 'https://play.google.com/store/apps/details?id=fun.littleangelsdc.angelnest',
        ]);
        $html = $this->actingAs($this->admin)->get(route('parent-app.flyer'))
            ->assertSee('alt="QR code: get AngelNest on App Store"', false)
            ->assertSee('alt="QR code: get AngelNest on Google Play"', false)
            ->assertDontSee('data-store-missing', false)
            ->getContent();

        // Two different codes, one for each store.
        preg_match_all('~src="(data:image/svg\+xml;base64,[^"]+)"~', $html, $m);
        $this->assertCount(2, array_unique($m[1]));
        $this->assertStringContainsString('<svg', base64_decode(substr($m[1][0], strlen('data:image/svg+xml;base64,'))));
    }

    public function test_the_buttons_answer_with_the_row_drawn_again(): void
    {
        // Pick: the row turns into Ready to invite.
        $pick = $this->actingAs($this->admin)
            ->postJson(route('children.people.app-parent', [$this->c['adyan'], $this->p['amir']]), ['back' => 1])
            ->assertOk()
            ->assertJsonPath('message', 'Amir Chowdhury will get the app for Adyan.')
            ->assertJsonPath('row.task', 'ready')
            ->assertJsonPath('waiting', 3)
            ->assertJsonPath('needsFix', 2);
        $this->assertStringContainsString('Ready to invite', $pick->json('html'));
        $this->assertStringContainsString('Send invite', $pick->json('html'));

        // Send invite: Invited, just now, a greyed Sent.
        $sent = $this->actingAs($this->admin)->postJson(route('parent-app.invite', $this->c['adyan']))
            ->assertOk()->assertJsonPath('row.task', 'nudge');
        $this->assertStringContainsString('Just now', $sent->json('html'));
        $this->assertMatchesRegularExpression('~disabled data-action="sent">Sent</button>~', $sent->json('html'));

        // Resend: Reminded.
        $this->travel(31)->seconds(); // a deliberate repeat, not a double click (see SendOnce)
        $again = $this->actingAs($this->admin)->postJson(route('parent-app.invite', $this->c['adyan']))->assertOk();
        $this->assertStringContainsString('>Reminded</button>', $again->json('html'));

        // A refusal comes back as a message, not a redirect.
        $this->actingAs($this->admin)->postJson(route('parent-app.invite', $this->c['ayaan']))
            ->assertStatus(422)->assertJsonPath('message', 'Nazma Rahman already uses the app.');
        $this->actingAs($this->admin)->postJson(route('children.people.app-parent', [$this->c['lily'], Person::where('name', 'Mark Hollis')->value('id')]), ['back' => 1])
            ->assertStatus(422);
    }

    public function test_picking_from_the_page_comes_back_and_the_row_moves_on(): void
    {
        $this->actingAs($this->admin)
            ->from(route('parent-app.index', ['show' => 'cant']))
            ->post(route('children.people.app-parent', [$this->c['adyan'], $this->p['amir']]), ['back' => 1])
            ->assertRedirect(route('parent-app.index', ['show' => 'cant']))
            ->assertSessionHas('success', 'Amir Chowdhury is now the app parent for Adyan.');

        $row = app(ParentAppRoster::class)->rows()->first(fn ($r) => $r['child']['name'] === 'Adyan Chowdhury');
        $this->assertSame(['never', 'Amir Chowdhury'], [$row['state'], $row['name']]);

        // Nobody with Texts: making Leah the App parent ticks it.
        $this->actingAs($this->admin)->from(route('parent-app.index'))
            ->post(route('children.people.app-parent', [$this->c['nora'], $this->p['leah']]), ['back' => 1]);
        $this->assertTrue(ChildPerson::where('person_id', $this->p['leah']->id)->value('gets_texts'));
    }

    public function test_every_child_contact_and_fix_link_opens(): void
    {
        $html = $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()->getContent();

        preg_match_all('~<a href="([^"]+)"[^>]*data-(?:child-link|person-link|action="(?:cell|add)")~', $html, $m);
        $this->assertGreaterThanOrEqual(15, count($m[1]));
        foreach (array_unique($m[1]) as $url) {
            $this->actingAs($this->admin)->get(html_entity_decode($url))->assertOk();
        }
        $this->assertStringContainsString('href="'.route('children.show', $this->c['aariz']).'" class="fa-name" data-child-link', $html);
    }

    public function test_invite_resend_and_invite_everyone_once(): void
    {
        $this->actingAs($this->admin)->post(route('parent-app.invite', $this->c['theo']))
            ->assertSessionHas('success', 'Invite sent to Paul Martin for Theo.');
        $this->travel(31)->seconds(); // a deliberate repeat, not a double click (see SendOnce)
        $this->actingAs($this->admin)->post(route('parent-app.invite', $this->c['theo']))
            ->assertSessionHas('success', 'Invite resent to Paul Martin for Theo.');
        $this->actingAs($this->admin)->post(route('parent-app.invite', $this->c['adyan']))
            ->assertSessionHas('error', 'Nobody can use the app for Adyan yet — fix that first.');
        $this->actingAs($this->admin)->post(route('parent-app.invite', $this->c['ayaan']))
            ->assertSessionHas('error', 'Nazma Rahman already uses the app.');

        $this->actingAs($this->admin)->post(route('parent-app.invite-all'))->assertSessionHas('success', 'Invites sent to 1 parent.');
        $this->assertSame(1, ParentInvite::where('person_id', $this->p['test']->id)->count());
    }

    public function test_resend_stops_at_three_a_day(): void
    {
        // The first invite for Mia, then three resends.
        $this->actingAs($this->admin)->post(route('parent-app.invite', $this->c['mia']))->assertSessionHas('success', 'Invite sent to Olivia Lopez for Mia.');
        foreach (range(1, 3) as $i) {
            $this->travel(31)->seconds(); // a deliberate repeat, not a double click (see SendOnce)
            $this->actingAs($this->admin)->post(route('parent-app.invite', $this->c['mia']))->assertSessionHas('success', 'Invite resent to Olivia Lopez for Mia.');
        }
        $this->travel(31)->seconds(); // a deliberate repeat, not a double click (see SendOnce)
        $this->actingAs($this->admin)->post(route('parent-app.invite', $this->c['mia']))->assertSessionHas('error', 'Limit reached — try again tomorrow.');
        $this->actingAs($this->admin)->get(route('parent-app.index', ['show' => 'invited']))->assertSee('Limit reached — try again tomorrow');
    }

    public function test_a_parent_who_signed_in_before_the_status_was_kept_reads_using_the_app(): void
    {
        // A token from Nov 20, and app_status never set.
        $this->p['paul']->createToken('iPhone', ['parent']);
        $row = app(ParentAppRoster::class)->rows()->first(fn ($r) => $r['child']['name'] === 'Theo Martin');
        $this->assertSame('using', $row['state']);
        $this->assertNotNull($row['signedInAt']);
    }

    public function test_the_only_possible_app_parent_is_written_down_when_they_sign_in(): void
    {
        $this->assertSame(AppParent::ONLY, AppParent::of(AppParent::linksOf($this->c['aariz']->id))['state']);

        app(ParentPortal::class)->issueToken($this->p['test'], 'iPhone');
        $this->assertTrue(ChildPerson::where('person_id', $this->p['test']->id)->value('is_app_parent'));

        // Nazma's number put right later does not lock the test parent out.
        $this->p['nazma']->update(['cell' => '(555) 555-0123']);
        $this->assertSame(AppParent::PICKED, AppParent::of(AppParent::linksOf($this->c['aariz']->id))['state']);
        $this->assertSame($this->p['test']->id, app(ParentPortal::class)->personForPhone('5555550159')?->id);
    }

    public function test_teachers_cannot_open_or_use_it(): void
    {
        $teacher = User::create(['name' => 'Tia Teacher', 'email' => 'tia@example.com', 'password' => 'password', 'role' => 'teacher', 'classroom' => 'Toddler']);

        $this->actingAs($teacher)->get(route('parent-app.index'))->assertForbidden();
        $this->actingAs($teacher)->post(route('parent-app.invite', $this->c['theo']))->assertForbidden();
        $this->actingAs($teacher)->post(route('parent-app.invite-all'))->assertForbidden();
        $this->actingAs($teacher)->post(route('children.people.app-parent', [$this->c['adyan'], $this->p['amir']]), ['back' => 1])->assertForbidden();
        $this->assertSame(0, ParentInvite::count());
        $this->actingAs($teacher)->get(route('parent-app.flyer'))->assertForbidden();
        $this->actingAs($teacher)->get(route('dashboard'))->assertDontSee('Family app');
    }

    private function child(string $first, string $last, array $extra = []): Child
    {
        static $lan = 7300;

        return Child::create($extra + ['lan' => (string) ++$lan, 'first_name' => $first, 'last_name' => $last, 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
    }

    private function link(string $child, string $name, string $cell, string $rel, array $flags = []): Person
    {
        $person = Person::create(['name' => $name, 'cell' => $cell ?: null]);
        ChildPerson::create(['child_id' => $this->c[$child]->id, 'person_id' => $person->id, 'relationship' => $rel] + $flags + ['is_guardian' => true, 'gets_texts' => true]);

        return $person;
    }
}
