<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildDocument;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA, Dec 2026: Ava Cruz read "Complete" on the Children list while her
 * record said "90% complete" with four things to finish and seven
 * permissions "Not asked yet" — and she was missing from the "photo consent
 * unsigned" filter. One check (Child::recordChecks) now feeds the badge, the
 * percentage and the chips; Photos "Not asked yet" is unsigned.
 */
class OneCompletenessCheckTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_ava_is_not_complete_anywhere(): void
    {
        $ava = $this->avaAsQaFoundHer();

        $list = $this->actingAs($this->admin)->get(route('children.index'))->assertOk()->getContent();
        preg_match('/data-child-row="1003"(.*?)<\/tr>/s', $list, $cell);
        $this->assertStringNotContainsString('>Complete<', $cell[1] ?? '', 'the list badge');

        $record = $this->actingAs($this->admin)->get(route('children.show', $ava))->assertOk()->getContent();
        $pct = (int) (preg_match('/Record (\d+)% complete/', $record, $m) ? $m[1] : -1);
        $this->assertLessThan(100, $pct, 'the record percentage');
        $this->assertSame($ava->fresh()->load(['personLinks.person', 'documents'])->completeness(), $pct);

        // Every chip on the record is a gap in the one check, and the other way round.
        $gaps = array_values($ava->fresh()->load(['personLinks.person', 'documents'])->recordGaps());
        // Her photo consent form is signed; Photos Not asked yet does not undo it (QA retest, 15 Dec 2026).
        $this->assertNotContains('Photo consent unsigned', $gaps);
        foreach (["Driver's licence for pick-up", 'Home address', 'Policy and enrollment agreement', 'Parent handbook given', 'Permissions (7 not asked)'] as $label) {
            $this->assertContains($label, $gaps);
            $this->assertStringContainsString('data-finish-chip>'.e($label).'</button>', $record);
        }
        $this->assertSame(count($gaps), substr_count($record, 'data-finish-chip>'));

        // And the list's badge names the first of them.
        $this->assertStringContainsString(e($gaps[0]), $cell[1] ?? '');
    }

    /**
     * QA retest, 15 Dec 2026: a signed photo consent form is consent while
     * the Permissions question is still Not asked yet — 113 families who had
     * signed were counted unsigned. Only an explicit No takes it back.
     */
    public function test_a_signed_form_counts_unless_the_family_said_no(): void
    {
        $ava = $this->avaAsQaFoundHer();
        $photoFilter = fn () => $this->actingAs($this->admin)->get(route('children.index', ['gap' => 'photo']))->getContent();

        // Form on file, Photos Not asked yet: signed.
        $this->assertTrue($ava->fresh()->load('documents')->photoConsentOnFile());
        $this->assertStringNotContainsString('data-child-row="1003"', $photoFilter());

        // Answered No: not consent, and on the filter.
        $ava->forceFill(['permissions' => ['photos' => ['answer' => 'no']]])->save();
        $this->assertFalse($ava->fresh()->load('documents')->photoConsentOnFile());
        $this->assertStringContainsString('data-child-row="1003"', $photoFilter());

        // Answered Yes: consent.
        $ava->forceFill(['permissions' => ['photos' => ['answer' => 'yes']]])->save();
        $this->assertTrue($ava->fresh()->load('documents')->photoConsentOnFile());

        // No form at all: unsigned, whatever the answer.
        $ava->documents()->where('kind', 'photo_consent')->delete();
        $this->assertFalse($ava->fresh()->load('documents')->photoConsentOnFile());
        $this->assertStringContainsString('data-child-row="1003"', $photoFilter());
    }

    public function test_complete_means_one_hundred_percent(): void
    {
        $ava = $this->avaAsQaFoundHer();

        // Finish everything the record asked for.
        $ava->forceFill(['address' => '12 Elm St', 'permissions' => collect(Child::PERMISSIONS)->map(fn () => ['answer' => 'yes'])->all()])->save();
        foreach (['policy_agreement', 'handbook'] as $kind) {
            ChildDocument::create(['child_id' => $ava->id, 'kind' => $kind, 'name' => $kind]);
        }
        Person::query()->update(['drivers_license' => 'D1234567']);

        $fresh = $ava->fresh()->load(['personLinks.person', 'documents']);
        $this->assertSame([], $fresh->recordGaps());
        $this->assertSame(100, $fresh->completeness());

        $this->actingAs($this->admin)->get(route('children.show', $ava))->assertSee('Record 100% complete');
        $list = $this->actingAs($this->admin)->get(route('children.index'))->getContent();
        $this->assertMatchesRegularExpression('/data-child-row="1003".*?>Complete</s', $list);
    }

    /** Ava as QA found her: the five list checks met, the rest of the record not. */
    private function avaAsQaFoundHer(): Child
    {
        $ava = Child::create([
            'lan' => '1003', 'status' => 'Active', 'first_name' => 'Ava', 'last_name' => 'Cruz',
            'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'birth_date' => '2024-05-01',
            'enrolled_on' => '2025-09-02', 'schedule_days' => [1, 3, 5], 'drop_off_time' => '07:30', 'pick_up_time' => '17:00',
            'health' => ['immunizations_due' => now()->addYear()->toDateString()],
        ]);

        $mother = Person::create(['name' => 'Maria Cruz', 'cell' => '7165550100']);
        ChildPerson::create(['child_id' => $ava->id, 'person_id' => $mother->id, 'relationship' => 'Mother', 'is_guardian' => true, 'is_emergency' => true, 'can_pickup' => true, 'priority' => 1]);

        foreach (['enrollment_packet', 'medical_statement', 'immunization_record', 'child_profile', 'sunscreen_consent', 'photo_consent'] as $kind) {
            ChildDocument::create(['child_id' => $ava->id, 'kind' => $kind, 'name' => $kind]);
        }

        return $ava;
    }
}
