<?php

namespace Tests\Feature\QA;

use App\Models\Child;
use App\Models\User;
use Database\Factories\ChildFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * QA automation, Dec 2026: the upload scenarios the manual pass could not run.
 *
 *   C-05  child photo: types, sizes, messages, who may upload
 *   P-02  profile photo (regression): types, sizes, messages
 *   C-06  Add child -> "Import PDF / image": pre-filled for review, saved only on confirm
 *   BR-08 photo inputs open the camera on a phone (capture attribute)
 */
class UploadsQaTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private const CHILD_TOO_BIG = 'The photo may not be larger than 4 MB.';

    private const CHILD_NOT_IMAGE = 'The photo must be an image file.';

    private const PROFILE_TOO_BIG = 'The photo may not be larger than 2 MB.';

    // No custom message for this one in ProfileController::update: Laravel's own.
    private const PROFILE_NOT_IMAGE = 'The photo field must be an image.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeOutbound();
        Storage::fake('local');
        Storage::fake('public');
        // The document import calls Gemini over HTTP. Nothing gets out: any
        // request a test did not fake explicitly throws.
        Http::preventStrayRequests();
    }

    /* ---------------------------------------------------------------- C-05 */

    public function test_C05_child_photo_accepts_jpg_png_webp_under_4mb_as_admin(): void
    {
        $admin = $this->admin();
        $child = ChildFactory::new()->inRoom('Toddler')->create();

        foreach (['ada.jpg', 'ada.png', 'ada.webp'] as $name) {
            $before = $child->fresh()->photo_path;

            // The record page's "Change photo".
            $this->actingAs($admin)
                ->from(route('children.show', $child))
                ->post(route('children.photo.update', $child), ['photo' => $this->image($name, 3900)])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('children.show', $child))
                ->assertSessionHas('success', 'Photo updated.');

            $path = $child->fresh()->photo_path;
            $this->assertNotNull($path, "$name was not kept");
            $this->assertNotSame($before, $path, "$name did not replace the previous photo");
            Storage::disk('local')->assertExists($path);
        }

        // And the edit form's photo field, which has the same rule.
        $this->actingAs($admin)
            ->put(route('children.update', $child), $this->childForm($child, ['photo' => $this->image('form.webp', 3900)]))
            ->assertSessionDoesntHaveErrors('photo');
        Storage::disk('local')->assertExists($child->fresh()->photo_path);
    }

    public function test_C05_child_photo_rejects_5mb_image_and_pdf_with_messages_as_admin(): void
    {
        $admin = $this->admin();
        $child = ChildFactory::new()->inRoom('Toddler')->create();

        $this->assertChildPhotoRefused($admin, $child, $this->image('huge.jpg', 5120), self::CHILD_TOO_BIG);
        $this->assertChildPhotoRefused($admin, $child, UploadedFile::fake()->create('form.pdf', 200, 'application/pdf'), self::CHILD_NOT_IMAGE);

        // The edit form says the same.
        $this->actingAs($admin)
            ->put(route('children.update', $child), $this->childForm($child, ['photo' => $this->image('huge.png', 5120)]))
            ->assertSessionHasErrors(['photo' => self::CHILD_TOO_BIG]);
        $this->actingAs($admin)
            ->put(route('children.update', $child), $this->childForm($child, ['photo' => UploadedFile::fake()->create('form.pdf', 200, 'application/pdf')]))
            ->assertSessionHasErrors(['photo' => self::CHILD_NOT_IMAGE]);

        $this->assertNull($child->fresh()->photo_path);
        $this->assertSame([], Storage::disk('local')->allFiles('children'));
    }

    public function test_C05_teacher_can_change_photo_of_a_child_in_their_room(): void
    {
        $teacher = $this->teacher('Toddler');
        $child = ChildFactory::new()->inRoom('Toddler')->create();

        foreach (['kid.jpg', 'kid.png', 'kid.webp'] as $name) {
            $this->actingAs($teacher)
                ->from(route('children.show', $child))
                ->post(route('children.photo.update', $child), ['photo' => $this->image($name, 3900)])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('children.show', $child));

            Storage::disk('local')->assertExists($child->fresh()->photo_path);
        }

        $kept = $child->fresh()->photo_path;
        $this->assertChildPhotoRefused($teacher, $child, $this->image('huge.webp', 5120), self::CHILD_TOO_BIG, $kept);
        $this->assertChildPhotoRefused($teacher, $child, UploadedFile::fake()->create('form.pdf', 200, 'application/pdf'), self::CHILD_NOT_IMAGE, $kept);
    }

    public function test_C05_teacher_gets_403_for_a_child_in_another_room(): void
    {
        $teacher = $this->teacher('Toddler');
        $child = ChildFactory::new()->inRoom('Infant')->create();

        $this->actingAs($teacher)
            ->post(route('children.photo.update', $child), ['photo' => $this->image('kid.jpg', 100)])
            ->assertForbidden();

        $this->assertNull($child->fresh()->photo_path);
        $this->assertSame([], Storage::disk('local')->allFiles('children'));
    }

    /* ---------------------------------------------------------------- P-02 */

    public function test_P02_profile_photo_accepts_jpg_png_webp_under_2mb(): void
    {
        $user = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler']);

        foreach (['me.jpg', 'me.png', 'me.webp'] as $name) {
            $before = $user->fresh()->avatar_path;

            $this->actingAs($user)
                ->put(route('profile.update'), $this->profileForm($user, ['photo' => $this->image($name, 1900)]))
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('profile.edit'));

            $path = $user->fresh()->avatar_path;
            $this->assertNotNull($path, "$name was not kept");
            $this->assertNotSame($before, $path);
            Storage::disk('public')->assertExists($path);
            if ($before) {
                Storage::disk('public')->assertMissing($before);
            }
        }
    }

    public function test_P02_profile_photo_rejects_larger_files_and_non_images_with_messages(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        foreach ([
            [$this->image('big.jpg', 2100), self::PROFILE_TOO_BIG],
            [$this->image('big.png', 5120), self::PROFILE_TOO_BIG],
            [UploadedFile::fake()->create('roster.pdf', 40, 'application/pdf'), self::PROFILE_NOT_IMAGE],
            [UploadedFile::fake()->create('notes.txt', 2, 'text/plain'), self::PROFILE_NOT_IMAGE],
        ] as [$file, $message]) {
            $this->actingAs($user)
                ->from(route('profile.edit'))
                ->put(route('profile.update'), $this->profileForm($user, ['photo' => $file]))
                ->assertRedirect(route('profile.edit'))
                ->assertSessionHasErrors(['photo' => $message]);

            // And it is shown on the page under the photo.
            $this->actingAs($user)
                ->from(route('profile.edit'))
                ->followingRedirects()
                ->put(route('profile.update'), $this->profileForm($user, ['photo' => $file]))
                ->assertOk()
                ->assertSee($message);
        }

        $this->assertNull($user->fresh()->avatar_path);
        $this->assertSame([], Storage::disk('public')->allFiles('avatars'));
    }

    /* ---------------------------------------------------------------- C-06 */

    public function test_C06_add_child_offers_import_pdf_or_image(): void
    {
        $this->actingAs($this->admin())
            ->get(route('children.create'))
            ->assertOk()
            ->assertSee('Import PDF / image')
            ->assertSee(route('children.document-import.create'), false);

        $this->actingAs($this->admin())
            ->get(route('children.document-import.create'))
            ->assertOk();
    }

    public function test_C06_import_pdf_prefills_for_review_and_saves_only_on_confirm(): void
    {
        $this->assertImportThenConfirm('sample-enrollment-form.pdf', 'application/pdf', 'Testy', 'Sample');
    }

    public function test_C06_import_jpg_prefills_for_review_and_saves_only_on_confirm(): void
    {
        $this->assertImportThenConfirm('sample-enrollment-form.jpg', 'image/jpeg', 'Jpeg', 'Sample');
    }

    public function test_C06_a_us_written_birth_date_is_prefilled_month_first(): void
    {
        // The reader is asked for YYYY-MM-DD but sometimes returns the date as
        // written on the form. The centre writes dates mm/dd/yyyy (the app's
        // own rule: DateFieldsReadMonthFirstTest, the "Type the date of birth
        // as mm/dd/yyyy" message), so 03/15/2024 is March 15.
        $token = $this->importFixture('sample-enrollment-form.pdf', 'application/pdf', ['first_name' => 'Testy', 'last_name' => 'Sample', 'birth_date' => '03/15/2024']);

        $html = $this->actingAs($this->admin())->get(route('children.document-import.review', $token))->assertOk()->getContent();

        // APP BUG (C-06): app/Http/Controllers/ChildDocumentController.php:181
        // tries 'd/m/Y' before 'm/d/Y', and Carbon::createFromFormat does not
        // throw on an impossible month — it rolls month 15 into the next year —
        // so 03/15/2024 is pre-filled as 2025-03-03 (a wrong birthday a busy
        // reviewer can easily miss). Fix: try 'm/d/Y' (and 'm-d-Y') before the
        // day-first formats, and reject overflowed parses, e.g. check
        // Carbon::getLastErrors() / compare $date->format($format) with the
        // input before accepting it. (tests/Feature/ChildDocumentImportTest.php
        // expects 12/10/2021 -> 2021-10-12, day-first; that expectation would
        // need the same decision.)
        $this->assertStringContainsString('value="2024-03-15"', $html, 'A form date of 03/15/2024 was not pre-filled as March 15, 2024.');
    }

    /* --------------------------------------------------------------- BR-08 */

    public function test_BR08_child_photo_inputs_open_the_camera(): void
    {
        $admin = $this->admin();
        $child = ChildFactory::new()->inRoom('Toddler')->create();

        foreach ([
            'child record (Change photo)' => route('children.show', $child),
            'Add child form' => route('children.create'),
        ] as $page => $url) {
            $inputs = $this->photoInputs($this->actingAs($admin)->get($url)->assertOk()->getContent());

            $this->assertNotEmpty($inputs, "No photo input on the $page page.");
            foreach ($inputs as $input) {
                // APP BUG (BR-08): no photo input carries a camera attribute.
                // resources/views/children/show.blade.php:151 and
                // resources/views/children/form.blade.php:421 and :544 have
                // <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" ...>
                // with no capture. Fix: add capture="environment" to each.
                $this->assertMatchesRegularExpression('/\scapture(\s*=|[\s>])/i', $input, "The photo input on the $page page has no capture attribute: $input");
            }
        }
    }

    public function test_BR08_profile_photo_input_opens_the_camera(): void
    {
        $user = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler']);

        $inputs = $this->photoInputs($this->actingAs($user)->get(route('profile.edit'))->assertOk()->getContent());

        $this->assertNotEmpty($inputs, 'No photo input on the profile page.');
        foreach ($inputs as $input) {
            // APP BUG (BR-08): resources/views/profile/edit.blade.php:73
            // <input id="photo-input" type="file" name="photo" ...> has no
            // capture attribute. Fix: add capture="user" (front camera, a
            // selfie) or capture="environment", whichever was agreed.
            $this->assertMatchesRegularExpression('/\scapture(\s*=|[\s>])/i', $input, "The profile photo input has no capture attribute: $input");
        }
    }

    /* ------------------------------------------------------------- helpers */

    /**
     * Uploads a fixture through "Import PDF / image" with the reader (Gemini)
     * faked to return $extracted, and returns the review token.
     */
    private function importFixture(string $fixture, string $mime, array $extracted): string
    {
        config(['services.gemini.key' => 'qa-fake-key', 'services.gemini.model' => 'gemini-qa']);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($extracted)]]]]],
        ])]);

        $path = base_path('tests/fixtures/'.$fixture);
        $this->assertFileExists($path);
        $this->assertLessThan(50 * 1024, filesize($path));

        $upload = $this->actingAs($this->admin())->post(route('children.document-import.store'), [
            'document' => new UploadedFile($path, $fixture, $mime, null, true),
        ]);
        $upload->assertSessionHasNoErrors()->assertRedirect();
        $location = $upload->headers->get('Location');
        $this->assertStringContainsString('/review', $location);

        return basename(dirname($location));
    }

    private function assertImportThenConfirm(string $fixture, string $mime, string $first, string $last): void
    {
        $admin = $this->admin();
        $token = $this->importFixture($fixture, $mime, [
            'first_name' => $first,
            'last_name' => $last,
            'birth_date' => '2024-03-15',
            'mother_name' => 'Mona Sample',
            'mother_cell' => '(716) 555-0142',
            'emergency_contact' => 'Ella Example',
            'enrolled_on' => '2026-12-01',
        ]);

        // Read once, by the (faked) reader, with the file as it was given.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com')
            && data_get($request->data(), 'contents.0.parts.1.inline_data.mime_type') === $mime);

        // Nothing saved yet.
        $this->assertSame(0, Child::count(), 'A child was saved before the import was reviewed.');

        // Pre-filled for review, with the document beside it.
        $this->actingAs($admin)
            ->get(route('children.document-import.review', $token))
            ->assertOk()
            ->assertSee('value="'.$first.'"', false)
            ->assertSee('value="'.$last.'"', false)
            ->assertSee('value="Mona Sample"', false)
            ->assertSee('value="2024-03-15"', false)
            ->assertSee('name="import_token" value="'.$token.'"', false)
            ->assertSee(route('children.document-import.file', $token), false)
            ->assertSee(route('children.store'), false);

        $this->actingAs($admin)->get(route('children.document-import.file', $token))->assertOk();

        // Still nothing saved after looking at it.
        $this->assertSame(0, Child::count(), 'A child was saved by opening the review page.');

        // Confirm: the reviewed form is posted.
        $this->actingAs($admin)->post(route('children.store'), [
            'first_name' => $first,
            'last_name' => $last,
            'classroom' => 'Toddler',
            'status' => 'Active',
            'birth_date' => '2024-03-15',
            'mother_name' => 'Mona Sample',
            'emergency_contact' => 'Ella Example',
            'import_token' => $token,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(1, Child::count());
        $this->assertDatabaseHas('children', ['first_name' => $first, 'last_name' => $last]);
        // The uploaded form is dropped once the child is saved.
        $this->assertSame([], Storage::disk('local')->files('child-imports'));
        $this->actingAs($admin)->get(route('children.document-import.review', $token))->assertNotFound();
    }

    private function assertChildPhotoRefused(User $user, Child $child, UploadedFile $file, string $message, ?string $kept = null): void
    {
        $this->actingAs($user)
            ->from(route('children.show', $child))
            ->post(route('children.photo.update', $child), ['photo' => $file])
            ->assertRedirect(route('children.show', $child))
            ->assertSessionHasErrors(['photo' => $message]);

        // What the page then shows.
        $this->actingAs($user)
            ->from(route('children.show', $child))
            ->followingRedirects()
            ->post(route('children.photo.update', $child), ['photo' => $file])
            ->assertOk()
            ->assertSee($message);

        $this->assertSame($kept, $child->fresh()->photo_path);
    }

    /** A real image of the given type, reported as $kilobytes in size. */
    private function image(string $name, int $kilobytes): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 40)->size($kilobytes);
    }

    /** @return list<string> every <input ... name="photo" ...> tag */
    private function photoInputs(string $html): array
    {
        preg_match_all('/<input\b[^>]*\bname="photo"[^>]*>/i', $html, $matches);

        return $matches[0];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function teacher(string $room): User
    {
        return User::factory()->create(['role' => 'teacher', 'classroom' => $room, 'classrooms' => [$room]]);
    }

    private function profileForm(User $user, array $overrides = []): array
    {
        return $overrides + ['name' => $user->name, 'email' => $user->email];
    }

    private function childForm(Child $child, array $overrides = []): array
    {
        return $overrides + [
            'lan' => $child->lan,
            'first_name' => $child->first_name,
            'last_name' => $child->last_name,
            'status' => $child->status,
            'classroom_override' => $child->classroom_override,
        ];
    }
}
