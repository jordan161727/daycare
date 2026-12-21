<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Models\User;
use App\Services\RecordLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The child record as the December 2026 redesign draws it: one card per
 * section, each edited in place and saved on its own, a side index of the
 * sections, and "To finish" chips that open the field still missing.
 */
class ChildRecordCardsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Child $child;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->child = Child::create([
            'lan' => '10120', 'first_name' => 'Hazel', 'last_name' => 'Diebel', 'status' => 'Active',
            'classroom' => 'Toddler', 'birth_date' => now()->subMonths(26)->toDateString(),
            'enrolled_on' => now()->subMonth()->toDateString(),
        ]);
    }

    private function save(string $card, array $data, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)
            ->put(route('children.card', [$this->child, $card]), $data + [RecordLock::FIELD => RecordLock::version($this->child->fresh())]);
    }

    /* ---- the page ---- */

    public function test_the_record_has_an_index_and_one_card_per_section(): void
    {
        $response = $this->actingAs($this->admin)->get(route('children.show', $this->child))->assertOk();

        // Every Blade directive compiled: one unbalanced bracket in a long @php
        // leaves the rest of the page printing "@js(" to the browser.
        foreach (['@js(', '@php(', '@if(', '@endif', '@foreach('] as $raw) {
            $response->assertDontSee($raw, false);
        }

        $response->assertSee('data-record-anchors', false);
        foreach (['child', 'schedule', 'family', 'household', 'health', 'permissions', 'about', 'billing', 'documents', 'attendance', 'history', 'notes'] as $card) {
            $response->assertSee('id="card-'.$card.'"', false);
            $response->assertSee('data-nav="'.$card.'"', false);
        }
        // Each editable card saves through its own form, in place.
        foreach (['child', 'household', 'billing', 'permissions', 'about'] as $card) {
            $response->assertSee(route('children.card', [$this->child, $card]), false);
        }
        $response->assertSee('data-card-form="schedule"', false)->assertSee('data-card-form="health"', false);
        // Change photo is a picker, not the whole form.
        $response->assertSee(route('children.photo.update', $this->child), false)->assertSee('data-photo-input', false);
    }

    public function test_to_finish_chips_name_what_is_missing_and_open_it(): void
    {
        $this->child->update(['birth_date' => null, 'address' => null]);

        $response = $this->actingAs($this->admin)->get(route('children.show', $this->child))->assertOk();

        $response->assertSee('data-to-finish', false);
        $response->assertSee("openCard('child', 'birth_date')", false);
        $response->assertSee("openCard('household', 'address')", false);
        // Nobody on file: the chip goes to adding a person.
        $response->assertSee('goAddPerson()', false);
    }

    public function test_the_allergy_care_plan_is_only_asked_for_with_an_allergy(): void
    {
        $page = fn () => $this->actingAs($this->admin)->get(route('children.show', $this->child))->assertOk();

        // The checklist leaves the row out and says why (Dec 2026 profile draft).
        $page()->assertSee('No allergy on file, so no allergy care plan is asked for.')->assertDontSee('data-document="allergy_care_plan"', false)->assertDontSee("openDoc('allergy_care_plan')");

        $this->child->update(['alerts' => [['type' => 'allergy', 'text' => 'Peanuts', 'severity' => 'severe']]]);
        $page()->assertSee("openDoc('allergy_care_plan')");
    }

    public function test_someone_cleared_to_collect_without_a_licence_is_a_thing_to_finish(): void
    {
        $mum = Person::create(['name' => 'Kate Diebel', 'cell' => '+17165550134']);
        ChildPerson::create(['child_id' => $this->child->id, 'person_id' => $mum->id, 'relationship' => 'Mother', 'is_guardian' => true, 'can_pickup' => true, 'is_emergency' => true, 'priority' => 1]);

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('data-no-licence', false)
            ->assertSee("openPerson({$mum->id}, 'drivers_license')");

        $mum->update(['drivers_license' => 'D123456789']);
        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertDontSee('data-no-licence', false)
            ->assertDontSee("'drivers_license')");
    }

    public function test_a_restricted_person_shows_as_not_allowed_in_the_header(): void
    {
        $dad = Person::create(['name' => 'Rick Diebel', 'cell' => '+17165550199']);
        ChildPerson::create(['child_id' => $this->child->id, 'person_id' => $dad->id, 'relationship' => 'Father', 'can_pickup' => true, 'restriction' => 'Court order']);

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('Rick Diebel: no pick-up')
            ->assertSee('cr-row-stop', false);
    }

    public function test_siblings_are_found_from_a_shared_parent(): void
    {
        $sister = Child::create(['lan' => '10121', 'first_name' => 'Ruby', 'last_name' => 'Diebel', 'status' => 'Active', 'classroom' => 'PreK']);
        $mum = Person::create(['name' => 'Kate Diebel', 'cell' => '+17165550134']);
        ChildPerson::create(['child_id' => $this->child->id, 'person_id' => $mum->id, 'relationship' => 'Mother', 'is_guardian' => true]);
        ChildPerson::create(['child_id' => $sister->id, 'person_id' => $mum->id, 'relationship' => 'Mother', 'is_guardian' => true]);

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('data-siblings', false)
            ->assertSee(route('children.show', $sister), false)
            ->assertSee("also on Ruby's record", false);
    }

    /* ---- the card saves ---- */

    public function test_the_child_card_saves_its_own_fields(): void
    {
        $this->save('child', [
            'first_name' => 'Hazel-Mae', 'last_name' => 'Diebel', 'nickname' => 'Haze',
            'birth_date' => '05/25/2022', 'gender' => 'Girl', 'description' => 'Red glasses', 'important_notes' => 'Shy at drop-off',
        ])->assertRedirect(route('children.show', $this->child))->assertSessionHasNoErrors();

        $child = $this->child->fresh();
        $this->assertSame('Hazel-Mae', $child->first_name);
        $this->assertSame('Haze', $child->nickname);
        $this->assertSame('2022-05-25', $child->birthDate()->toDateString());
        $this->assertSame('Girl', $child->gender);
        $this->assertSame('Red glasses', $child->description);
    }

    public function test_the_child_card_refuses_a_bad_date_and_a_missing_name(): void
    {
        $this->save('child', ['first_name' => '', 'last_name' => 'Diebel', 'birth_date' => '13/45/2022'])
            ->assertSessionHasErrors(['first_name', 'birth_date']);

        $this->assertSame('Hazel', $this->child->fresh()->first_name);
    }

    public function test_a_card_writes_only_its_own_columns(): void
    {
        $this->save('household', ['address' => '12 Elm St', 'city' => 'Buffalo', 'state' => 'NY', 'zip' => '14201', 'first_name' => 'Hacked', 'status' => 'Inactive'])
            ->assertSessionHasNoErrors();

        $child = $this->child->fresh();
        $this->assertSame('12 Elm St', $child->address);
        $this->assertSame('NY', $child->state);
        $this->assertSame('Hazel', $child->first_name);
        $this->assertSame('Active', $child->status);
    }

    public function test_the_household_card_refuses_a_state_that_is_not_one(): void
    {
        $this->save('household', ['state' => 'ZZ'])->assertSessionHasErrors('state');
    }

    public function test_the_billing_card_uppercases_the_dss_numbers(): void
    {
        $this->save('billing', ['dss_case_no' => 's1177706d', 'dss_cin' => 'hb14137f', 'responsible_for_payment' => 'Mother'])
            ->assertSessionHasNoErrors();

        $child = $this->child->fresh();
        $this->assertSame('S1177706D', $child->dss_case_no);
        $this->assertSame('HB14137F', $child->dss_cin);
        $this->assertSame('Mother', $child->responsible_for_payment);
    }

    public function test_an_unknown_card_is_not_found(): void
    {
        $this->actingAs($this->admin)->put('/children/'.$this->child->lan.'/card/status', ['status' => 'Archived'])->assertNotFound();
    }

    public function test_a_save_from_a_stale_page_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->put(route('children.card', [$this->child, 'child']), ['first_name' => 'Old', 'last_name' => 'Page', RecordLock::FIELD => 'stale0000000000'])
            ->assertSessionHas('error');

        $this->assertSame('Hazel', $this->child->fresh()->first_name);
    }

    public function test_an_archived_record_cannot_be_edited_by_card(): void
    {
        $this->child->update(['status' => Child::ARCHIVED, 'archived_at' => now()]);

        $this->save('child', ['first_name' => 'Changed', 'last_name' => 'Diebel'])->assertSessionHasErrors('archived');
        $this->assertSame('Hazel', $this->child->fresh()->first_name);
    }

    public function test_a_teacher_from_another_room_cannot_save_a_card(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'PreK']);

        $response = $this->save('child', ['first_name' => 'Changed', 'last_name' => 'Diebel'], $teacher);
        $this->assertContains($response->getStatusCode(), [403, 404]);
        $this->assertSame('Hazel', $this->child->fresh()->first_name);
    }

    /* ---- permissions ---- */

    public function test_permissions_start_as_not_asked_and_count_as_to_finish(): void
    {
        $this->assertSame(7, $this->child->permissionsNotAsked());

        $this->actingAs($this->admin)->get(route('children.show', $this->child))->assertOk()
            ->assertSee('id="card-permissions"', false)
            ->assertSee('Walks to Cheektowaga Town Park')
            ->assertSee('Not asked yet')
            ->assertSee('Permissions (7 not asked)')
            ->assertSee('7 to finish');
    }

    public function test_the_permissions_card_saves_answers_dates_and_brands(): void
    {
        $this->save('permissions', ['permissions' => [
            'medical' => ['answer' => 'yes', 'signed_on' => '2026-08-31', 'detail' => ''],
            'sunscreen' => ['answer' => 'yes', 'signed_on' => '2026-08-31', 'detail' => ' Banana Boat Kids '],
            'repellent' => ['answer' => 'no', 'signed_on' => '2026-08-31', 'detail' => ''],
            'treats' => ['answer' => '', 'signed_on' => '', 'detail' => ''],
        ]])->assertSessionHasNoErrors()->assertSessionHas('success', 'Permissions saved.');

        $child = $this->child->fresh();
        $this->assertTrue($child->allows('medical'));
        $this->assertTrue($child->allows('sunscreen'));
        $this->assertFalse($child->allows('repellent'));
        $this->assertFalse($child->allows('treats'));
        $this->assertSame(4, $child->permissionsNotAsked());
        $this->assertSame('Banana Boat Kids', collect($child->permissionList())->firstWhere('key', 'sunscreen')['detail']);

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('✓ Allowed')->assertSee('✕ Not allowed')
            ->assertSee('Brand: Banana Boat Kids')->assertSee('Signed Aug 31, 2026');
    }

    public function test_pressing_the_answer_again_sets_it_back_to_not_asked(): void
    {
        $this->save('permissions', ['permissions' => ['photos' => ['answer' => 'yes', 'signed_on' => '2026-10-26']]]);
        $this->save('permissions', ['permissions' => ['photos' => ['answer' => '', 'signed_on' => '2026-10-26']]])->assertSessionHasNoErrors();

        $this->assertFalse($this->child->fresh()->allows('photos'));
        $this->assertSame(7, $this->child->fresh()->permissionsNotAsked());
    }

    public function test_the_permissions_card_refuses_what_is_not_on_the_packet(): void
    {
        $this->save('permissions', ['permissions' => ['skydiving' => ['answer' => 'yes']]])->assertSessionHasErrors('permissions');
        $this->save('permissions', ['permissions' => ['medical' => ['answer' => 'maybe']]])->assertSessionHasErrors('permissions.medical.answer');
        $this->save('permissions', ['permissions' => ['medical' => ['answer' => 'yes', 'signed_on' => now()->addWeek()->toDateString()]]])->assertSessionHasErrors('permissions.medical.signed_on');

        $this->assertNull($this->child->fresh()->permissions);
    }

    public function test_a_refused_permissions_save_reopens_the_card_on_what_was_typed(): void
    {
        $this->actingAs($this->admin)->from(route('children.show', $this->child))
            ->put(route('children.card', [$this->child, 'permissions']), ['_card' => 'permissions', 'permissions' => [
                'sunscreen' => ['answer' => 'yes', 'signed_on' => now()->addWeek()->toDateString(), 'detail' => 'Typed brand'],
            ], RecordLock::FIELD => RecordLock::version($this->child)]);

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee("card: 'permissions'", false)
            ->assertSee('value="Typed brand"', false)
            ->assertSee('cannot be signed on a day still to come');
    }

    /* ---- about the child ---- */

    public function test_about_the_child_saves_the_questionnaire_in_its_groups(): void
    {
        $this->save('about', ['about' => [
            'disposition' => 'Extra goofy, likes to laugh, loves to help.', 'fears' => 'The dark',
            'favourite_foods' => 'Rice and beans, burgers', 'toilet_tells' => 'Yes', 'toilet_words' => '"Potty"',
            'prior_care' => 'Yes', 'prior_how_long' => 'Since age 1', 'prior_left' => 'Family moved',
            'expectations' => 'Help him get ready for kindergarten.',
        ]])->assertSessionHasNoErrors()->assertSessionHas('success', 'About the child saved.');

        $child = $this->child->fresh();
        $this->assertSame('The dark', $child->about('fears'));
        $this->assertSame('Yes', $child->about('toilet_tells'));
        $this->assertSame('Since age 1', $child->about('prior_how_long'));
        $this->assertTrue($child->hasAbout());

        $this->actingAs($this->admin)->get(route('children.show', $this->child))->assertOk()
            ->assertSee('id="card-about"', false)
            ->assertSee('Before Little Angels')
            ->assertSee('Extra goofy, likes to laugh, loves to help.')
            ->assertSee('Help him get ready for kindergarten.')
            ->assertSee('Reason for leaving');
    }

    public function test_how_long_and_why_they_left_go_with_no_child_care_before(): void
    {
        $this->save('about', ['about' => ['prior_care' => 'No', 'prior_how_long' => 'Since age 1', 'prior_left' => 'Moved']])->assertSessionHasNoErrors();

        $child = $this->child->fresh();
        $this->assertNull($child->about('prior_how_long'));
        $this->assertNull($child->about('prior_left'));

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertDontSee('data-about="prior_left"', false);
    }

    public function test_about_the_child_refuses_questions_and_answers_it_does_not_ask(): void
    {
        $this->save('about', ['about' => ['shoe_size' => '9']])->assertSessionHasErrors('about');
        $this->save('about', ['about' => ['toilet_tells' => 'Sometimes']])->assertSessionHasErrors('about.toilet_tells');

        $this->assertNull($this->child->fresh()->about);
    }

    public function test_a_teacher_in_the_room_can_read_and_fill_in_about_the_child(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler']);

        $this->save('about', ['about' => ['comfort' => 'Hugs']], $teacher)->assertSessionHasNoErrors();
        $this->actingAs($teacher)->get(route('children.show', $this->child))->assertOk()->assertSee('Hugs');
    }

    /* ---- billing & subsidy ---- */

    public function test_the_billing_card_saves_who_pays_and_the_money(): void
    {
        $this->save('billing', [
            'pay_type' => 'dss_share', 'dss_case_no' => 'S4410287D', 'dss_cin' => 'KD31175Q',
            'parent_share' => '25', 'weekly_tuition' => '391', 'security_deposit' => '', 'credit_days' => '',
            'where_advertised' => 'Facebook', 'who_referred' => '',
        ])->assertSessionHasNoErrors();

        $child = $this->child->fresh();
        $this->assertSame('dss_share', $child->payType());
        $this->assertSame('25.00', $child->parent_share);
        $this->assertSame('Facebook', $child->where_advertised);

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('DSS + parent share')->assertSee('$25 / week')->assertSee('$391 / week')
            ->assertSee('DSS case #')->assertSee('S4410287D')->assertSee('How they found us');
    }

    public function test_private_pay_takes_the_dss_numbers_and_parent_share_off(): void
    {
        $this->child->update(['pay_type' => 'dss_share', 'dss_case_no' => 'S4410287D', 'dss_cin' => 'KD31175Q', 'parent_share' => 25]);

        $this->save('billing', ['pay_type' => 'private', 'dss_case_no' => 'S4410287D', 'dss_cin' => 'KD31175Q', 'parent_share' => '25'])
            ->assertSessionHasNoErrors();

        $child = $this->child->fresh();
        $this->assertSame('private', $child->payType());
        $this->assertNull($child->dss_case_no);
        $this->assertNull($child->dss_cin);
        $this->assertNull($child->parent_share);
        $this->assertFalse($child->isDss());
        // And the subsidy ending is in the history.
        $this->assertContains('subsidy', $child->statusChanges()->pluck('event')->all());
    }

    public function test_a_record_from_before_the_card_reads_who_pays_from_the_dss_numbers(): void
    {
        $this->assertSame('private', $this->child->payType());
        $this->child->update(['dss_case_no' => 'S4410287D']);
        $this->assertSame('dss', $this->child->fresh()->payType());
    }

    public function test_billing_refuses_a_pay_type_it_does_not_know_and_negative_money(): void
    {
        $this->save('billing', ['pay_type' => 'barter'])->assertSessionHasErrors('pay_type');
        $this->save('billing', ['pay_type' => 'private', 'weekly_tuition' => '-5'])->assertSessionHasErrors('weekly_tuition');
    }

    public function test_billing_and_the_account_are_the_offices(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler']);
        $this->child->update(['weekly_tuition' => 391]);

        $this->save('billing', ['pay_type' => 'private', 'weekly_tuition' => '1'], $teacher)->assertForbidden();
        $this->actingAs($teacher)->post(route('children.billing-account', $this->child), ['action' => 'new'])->assertForbidden();

        $this->actingAs($teacher)->get(route('children.show', $this->child))->assertOk()
            ->assertSee('Private pay')
            ->assertDontSee('$391')
            ->assertDontSee('data-billing-account', false)
            ->assertDontSee('data-card-form="billing"', false);
        $this->assertSame('391.00', $this->child->fresh()->weekly_tuition);
    }

    public function test_a_new_billing_account_takes_the_next_number(): void
    {
        $this->actingAs($this->admin)->post(route('children.billing-account', $this->child), ['action' => 'new', 'name' => 'Diebel family'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'On billing account 200001.');

        $sister = Child::create(['lan' => '10121', 'first_name' => 'Ruby', 'last_name' => 'Diebel', 'status' => 'Active', 'classroom' => 'PreK']);
        $this->actingAs($this->admin)->post(route('children.billing-account', $sister), ['action' => 'new']);

        $this->assertSame('200001', $this->child->fresh()->billingAccount->number);
        $this->assertSame('200002', $sister->fresh()->billingAccount->number);
        $this->assertSame('Diebel family', $sister->fresh()->billingAccount->label());
    }

    public function test_brothers_and_sisters_share_an_account_and_see_each_other_on_it(): void
    {
        $mum = Person::create(['name' => 'Ana Rivera', 'cell' => '+17165550134']);
        $sister = Child::create(['lan' => '10121', 'first_name' => 'Lucia', 'last_name' => 'Rivera', 'status' => 'Active', 'classroom' => 'School Age']);
        ChildPerson::create(['child_id' => $this->child->id, 'person_id' => $mum->id, 'relationship' => 'Mother', 'is_guardian' => true, 'pays_fees' => true]);
        ChildPerson::create(['child_id' => $sister->id, 'person_id' => $mum->id, 'relationship' => 'Mother', 'is_guardian' => true, 'pays_fees' => true]);

        $account = \App\Models\BillingAccount::open('Rivera family');
        $sister->update(['billing_account_id' => $account->id]);

        // The picker suggests the sister's account, offers the next number for
        // a new family, and joining by number works.
        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('Billing account for Hazel')
            ->assertSee('Brothers and sisters share one account.')
            ->assertSeeInOrder(['Suggested', $account->number, 'Rivera family', 'Ana Rivera already pays for Lucia Rivera', 'Use this account'])
            ->assertSee('Or find by number')
            ->assertSee('New family? The next number is <b>200002</b>.', false)
            ->assertSee('Create account 200002');
        $this->assertSame('200002', \App\Models\BillingAccount::nextNumber());
        $this->actingAs($this->admin)->post(route('children.billing-account', $this->child), ['action' => 'join', 'number' => $account->number])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee($account->number)->assertSee('Rivera family')
            ->assertSee('Pays: Ana Rivera')
            ->assertSee('Also on this account:', false)->assertSee('Lucia Rivera');

        // An unknown number is refused, and leaving takes the child off.
        $this->actingAs($this->admin)->post(route('children.billing-account', $this->child), ['action' => 'join', 'number' => '999999'])->assertSessionHasErrors('number');
        // …and the picker comes back open, saying so.
        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('accountForm: true', false)->assertSee('No billing account has the number 999999.');
        $this->actingAs($this->admin)->post(route('children.billing-account', $this->child), ['action' => 'leave'])->assertSessionHasNoErrors();
        $this->assertNull($this->child->fresh()->billing_account_id);
        $this->assertSame($account->id, $sister->fresh()->billing_account_id);
    }

    /* ---- the other saves the cards use ---- */

    public function test_change_photo_stores_and_replaces_the_picture(): void
    {
        $this->actingAs($this->admin)->post(route('children.photo.update', $this->child), ['photo' => UploadedFile::fake()->image('a.jpg')])
            ->assertSessionHasNoErrors();
        $first = $this->child->fresh()->photo_path;
        Storage::disk('local')->assertExists($first);

        $this->actingAs($this->admin)->post(route('children.photo.update', $this->child), ['photo' => UploadedFile::fake()->image('b.png')]);
        $second = $this->child->fresh()->photo_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);
    }

    public function test_change_photo_refuses_a_file_that_is_not_an_image(): void
    {
        $this->actingAs($this->admin)->post(route('children.photo.update', $this->child), ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('photo');
        $this->assertNull($this->child->fresh()->photo_path);
    }

    public function test_a_persons_drivers_licence_is_saved_from_their_row(): void
    {
        $mum = Person::create(['name' => 'Kate Diebel', 'cell' => '+17165550134']);
        ChildPerson::create(['child_id' => $this->child->id, 'person_id' => $mum->id, 'relationship' => 'Mother', 'can_pickup' => true]);

        $this->actingAs($this->admin)->post(route('children.people.flags', [$this->child, $mum]), [
            'name' => 'Kate Diebel', 'cell' => '(716) 555-0134', 'drivers_license' => ' d123 456 789 ',
            'relationship' => 'Mother', 'is_guardian' => '1', 'can_pickup' => '1', 'is_emergency' => '0', 'pays_fees' => '0', 'gets_texts' => '0',
        ])->assertSessionHasNoErrors();

        $this->assertSame('D123 456 789', $mum->fresh()->drivers_license);
    }

    public function test_the_health_save_keeps_the_custody_note_it_was_not_sent(): void
    {
        $this->child->update(['custody_note' => 'Shared custody']);

        $this->actingAs($this->admin)->put(route('children.health', $this->child), ['doctor' => 'Dr. Patel', 'immunizations_due' => '', 'medication' => ''])
            ->assertSessionHasNoErrors();

        $child = $this->child->fresh();
        $this->assertSame('Dr. Patel', $child->health('doctor'));
        $this->assertSame('Shared custody', $child->custody_note);
    }

    public function test_the_schedule_card_saves_the_agreed_hours(): void
    {
        $this->actingAs($this->admin)->put(route('children.overview', $this->child), [
            'schedule_days' => ['', '1', '2', '3'], 'drop_off_time' => '08:00', 'pick_up_time' => '16:00',
            'expected_hours_per_week' => '30', RecordLock::FIELD => RecordLock::version($this->child->fresh()),
        ])->assertSessionHasNoErrors();

        $this->assertEquals(30, (float) $this->child->fresh()->expected_hours_per_week);

        $this->actingAs($this->admin)->put(route('children.overview', $this->child), [
            'expected_hours_per_week' => '200', RecordLock::FIELD => RecordLock::version($this->child->fresh()),
        ])->assertSessionHasErrors('expected_hours_per_week');
    }

    /* ---- documents & office checklist ---- */

    public function test_the_checklist_saves_several_papers_at_once(): void
    {
        $this->actingAs($this->admin)->put(route('children.documents.save', $this->child), ['docs' => [
            'enrollment_packet' => ['signed_on' => now()->subDays(10)->toDateString(), 'file' => UploadedFile::fake()->create('packet.pdf', 200, 'application/pdf')],
            'medical_statement' => ['signed_on' => now()->subDays(5)->toDateString()],
            'handbook' => ['signed_on' => '', 'expires_on' => ''], // left alone
        ]])->assertRedirect(route('children.show', $this->child))->assertSessionHas('success', '2 documents saved.');

        $child = $this->child->fresh();
        $packet = $child->document('enrollment_packet');
        Storage::disk('local')->assertExists($packet->path);
        // The medical statement runs a year from signing.
        $expires = now()->subDays(5)->addYear();
        $this->assertSame($expires->toDateString(), $child->document('medical_statement')->expires_on->toDateString());
        $this->assertNull($child->document('handbook'));

        $this->actingAs($this->admin)->get(route('children.show', $this->child))->assertOk()
            ->assertSee('Documents &amp; office checklist', false)
            ->assertSee('Expires '.$expires->format('M j, Y'))
            ->assertSeeInOrder(['data-document="enrollment_packet"', '✓ On file', 'Signed '], false)
            ->assertSee('data-document-edit="handbook"', false);
    }

    public function test_unchanged_rows_are_skipped_and_new_dates_keep_the_paper(): void
    {
        $signed = now()->subMonth()->toDateString();
        $this->actingAs($this->admin)->put(route('children.documents.save', $this->child), ['docs' => [
            'photo_consent' => ['signed_on' => $signed, 'file' => UploadedFile::fake()->image('consent.jpg')],
        ]])->assertSessionHas('success', 'Photo consent is on file.');
        $path = $this->child->fresh()->document('photo_consent')->path;

        // The form sends back the dates already there: nothing new is written.
        $this->actingAs($this->admin)->put(route('children.documents.save', $this->child), ['docs' => [
            'photo_consent' => ['signed_on' => $signed, 'expires_on' => ''],
        ]])->assertSessionHas('success', 'Nothing changed in the checklist.');
        $this->assertSame(1, $this->child->documents()->where('kind', 'photo_consent')->count());

        // A new expiry on the same paper keeps the paper.
        $until = now()->addYear()->toDateString();
        $this->actingAs($this->admin)->put(route('children.documents.save', $this->child), ['docs' => [
            'photo_consent' => ['signed_on' => $signed, 'expires_on' => $until],
        ]])->assertSessionHas('success', 'Photo consent is on file.');
        $now = $this->child->fresh()->document('photo_consent');
        $this->assertSame($path, $now->path);
        $this->assertSame($until, $now->expires_on->toDateString());
    }

    public function test_the_checklist_refuses_bad_dates_and_files_and_reopens(): void
    {
        $this->actingAs($this->admin)->put(route('children.documents.save', $this->child), ['docs' => [
            'handbook' => ['signed_on' => now()->addDays(3)->toDateString()],
            'photo_consent' => ['signed_on' => now()->subDays(2)->toDateString(), 'expires_on' => now()->subDays(9)->toDateString()],
            'child_profile' => ['file' => UploadedFile::fake()->create('notes.exe', 10)],
        ]])->assertSessionHasErrors([
            'docs.handbook.signed_on' => 'Parent handbook given: the signed date cannot be in the future.',
            'docs.photo_consent.expires_on' => 'Photo consent: it cannot expire before it was signed.',
            'docs.child_profile.file' => 'Child profile (About the child): the file must be a PDF or a picture.',
        ])->assertSessionHasInput('_card', 'documents');
        $this->assertSame(0, $this->child->documents()->count());

        // A teacher from another room cannot change it, as with the single upload.
        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Infant', 'must_change_password' => false]);
        $this->actingAs($teacher)->put(route('children.documents.save', $this->child), ['docs' => ['handbook' => ['signed_on' => now()->subDay()->toDateString()]]])->assertForbidden();
    }
}
