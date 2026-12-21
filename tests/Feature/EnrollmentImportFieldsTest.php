<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use App\Services\EnrollmentFormFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * B-35: the enrollment-form import reads the days attending, the child's sex,
 * the state and the drop-off and pick-up times — and a field the form does not
 * say is left empty and marked, never filled with a default. Gemini is faked;
 * every name on the "form" is fictional.
 */
class EnrollmentImportFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** The QA form, as the reader writes it down. */
    private const QA_FORM = [
        'first_name' => 'Qaimport',
        'last_name' => 'Testkid',
        'birth_date' => '04/12/2024',
        'gender' => 'Female',
        'address' => '12 Test Lane, Buffalo, NY 14201',
        'city' => 'Buffalo',
        'zip' => '14201',
        'state' => '',
        'schedule_days' => 'Mon, Wed, Fri',
        'drop_off_time' => '8:00 AM',
        'pick_up_time' => '4:30 PM',
        'mother_name' => 'Qa Parentone',
        'mother_cell' => '(716) 555-0901',
        'mother_email' => 'qa.parentone@example.test',
        'emergency_contact' => 'Qa Emergency',
        'emergency_relationship' => 'Aunt',
        'emergency_telephone' => '(716) 555-0902',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        Storage::fake('local');
        config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'gemini-test']);
    }

    private function review(array $fields): string
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($fields)]]]]],
        ])]);

        $response = $this->actingAs($this->admin)->post(route('children.document-import.store'), [
            'document' => UploadedFile::fake()->create('qa-enrollment.pdf', 40, 'application/pdf'),
        ]);
        $response->assertRedirect();

        return $this->actingAs($this->admin)->get($response->headers->get('Location'))->assertOk()->getContent();
    }

    public function test_the_reader_is_asked_for_days_sex_state_and_times(): void
    {
        $this->review(self::QA_FORM);

        Http::assertSent(function ($request) {
            $prompt = data_get($request->data(), 'contents.0.parts.0.text');

            return collect(EnrollmentFormFields::CHECKED)->every(fn ($key) => str_contains($prompt, $key))
                && str_contains($prompt, 'never guess');
        });
    }

    public function test_the_qa_form_fills_days_sex_state_and_times(): void
    {
        $html = $this->review(self::QA_FORM);

        // Mon, Wed, Fri ticked.
        $this->assertStringContainsString("x-data=\"{ days: JSON.parse('[1,3,5]') }\"", $html);
        // Female => Girl.
        $this->assertMatchesRegularExpression('/<option value="Girl"\s+selected/', $html);
        // NY, from the address.
        $this->assertMatchesRegularExpression('/<option value="NY"\s+selected/', $html);
        // 8:00 AM and 4:30 PM, 24-hour.
        $this->assertMatchesRegularExpression('/name="drop_off_time" value="08:00"/', $html);
        $this->assertMatchesRegularExpression('/name="pick_up_time" value="16:30"/', $html);
        // Marked as read off the form, and nothing flagged.
        $this->assertStringContainsString('cs-from-doc-group', $html);
        $this->assertStringNotContainsString('data-not-on-form=', $html);
        // Nothing saved until "Save child".
        $this->assertSame(0, Child::count());
    }

    public function test_days_and_times_the_form_does_not_give_stay_empty_and_flagged(): void
    {
        $form = self::QA_FORM;
        unset($form['schedule_days'], $form['drop_off_time'], $form['pick_up_time']);
        $html = $this->review($form + ['gender' => 'Female']);

        $this->assertStringContainsString('x-data="{ days: [] }"', $html);
        $this->assertMatchesRegularExpression('/name="drop_off_time" value=""/', $html);
        $this->assertMatchesRegularExpression('/name="pick_up_time" value=""/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="(drop_off|pick_up)_time" value="(07:30|18:00)"/', $html, 'no default time on an import');
        foreach (['schedule_days', 'drop_off_time', 'pick_up_time'] as $field) {
            $this->assertStringContainsString('data-not-on-form="'.$field.'"', $html);
        }
        $this->assertStringContainsString('Not on the form — check this', $html);
        $this->assertStringContainsString('cs-check-field', $html);
        $this->assertStringNotContainsString('data-not-on-form="gender"', $html);
        $this->assertSame(0, Child::count());
    }

    public function test_something_written_that_cannot_be_read_is_quoted_back(): void
    {
        $html = $this->review(['schedule_days' => '3 days a week', 'gender' => 'X'] + self::QA_FORM);

        $this->assertStringContainsString('The form says “3 days a week” — check this', $html);
        $this->assertStringContainsString('data-not-on-form="gender"', $html);
    }

    public function test_the_log_names_the_fields_without_personal_data(): void
    {
        Log::spy();
        $form = self::QA_FORM;
        unset($form['pick_up_time']);
        $this->review($form);

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) {
            if ($message !== 'Child document import read.') {
                return false;
            }
            $flat = json_encode($context);

            return in_array('schedule_days', $context['returned'], true)
                && in_array('pick_up_time', $context['not_on_form'], true)
                && ! str_contains($flat, 'Qaimport') && ! str_contains($flat, '555-09') && ! str_contains($flat, 'Test Lane');
        })->once();
    }

    public function test_the_ways_a_form_writes_days(): void
    {
        $cases = [
            'Mon, Wed, Fri' => [1, 3, 5], 'M/W/F' => [1, 3, 5], 'MWF' => [1, 3, 5],
            'Monday–Friday' => [1, 2, 3, 4, 5], 'Mon-Fri' => [1, 2, 3, 4, 5], 'M-F' => [1, 2, 3, 4, 5],
            'Monday through Friday' => [1, 2, 3, 4, 5], '5 days' => [1, 2, 3, 4, 5], 'Full time' => [1, 2, 3, 4, 5],
            'Tu/Th' => [2, 4], 'TTh' => [2, 4], 'Tuesday and Thursday' => [2, 4], 'Mon - Wed' => [1, 2, 3],
            '3 days' => null, '' => null, 'Weekends' => null,
        ];
        foreach ($cases as $written => $days) {
            $this->assertSame($days, EnrollmentFormFields::days($written), $written);
        }
        $this->assertSame([1, 3, 5], EnrollmentFormFields::days(['Monday', 'Wednesday', 'Friday']));
    }

    public function test_the_ways_a_form_writes_times_sex_and_state(): void
    {
        foreach (['8:00 AM' => '08:00', '8am' => '08:00', '8 a.m.' => '08:00', '08:00' => '08:00', '4:30 PM' => '16:30', '4:30pm' => '16:30', '16:30' => '16:30', '12:00 pm' => '12:00', 'noon' => '12:00', 'soon' => null, '' => null, '13:00 pm' => null] as $written => $time) {
            $this->assertSame($time, EnrollmentFormFields::time($written), $written);
        }
        $this->assertSame('16:30', EnrollmentFormFields::time('4:30', pickUp: true), 'a pick-up at "4:30" is the afternoon');
        $this->assertSame('04:30', EnrollmentFormFields::time('4:30'));

        foreach (['F' => 'Girl', 'Female' => 'Girl', 'girl' => 'Girl', 'M' => 'Boy', 'Male' => 'Boy', 'Boy' => 'Boy', 'X' => null, '' => null] as $written => $gender) {
            $this->assertSame($gender, EnrollmentFormFields::gender($written), $written);
        }

        $this->assertSame('NY', EnrollmentFormFields::state('', '12 Test Lane, Buffalo, NY 14201'));
        $this->assertSame('NY', EnrollmentFormFields::state('New York'));
        $this->assertSame('NJ', EnrollmentFormFields::state('nj'));
        $this->assertSame('NY', EnrollmentFormFields::state('', '12 Test Lane', 'Buffalo, NY'));
        $this->assertSame('NY', EnrollmentFormFields::state('', '12 Test Lane, Buffalo, New York 14201'));
        $this->assertNull(EnrollmentFormFields::state('', '12 Test Lane, Buffalo'));
    }
}
