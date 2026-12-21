<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA B-07: five Jace Miller records, all 7:00 AM – 8:00 PM. The import now
 * holds back a second child of the same name — one already on file or one
 * earlier in the same sheet, which updates that one — and names every row whose hours fall outside
 * when the centre is open.
 */
class ChildImportHoursAndDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_name_rows_are_held_back_and_hours_outside_opening_are_named(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 09:00:00'));
        $admin = User::factory()->create(['role' => 'admin']);
        Child::create(['lan' => '10102', 'first_name' => 'Jace', 'last_name' => 'Miller', 'status' => 'Active']);

        $csv = implode("\n", [
            'LAN,First Name,Last Name,DOB,Status,Drop off,Pick up',
            ',JACE,miller,2020-01-07,Pending,07:00,20:00',
            ',Noor,Late,2023-04-01,Pending,07:00,19:30',
            ',Noor,Late,2023-04-01,Pending,08:00,17:00',
            ',Ada,Fine,2023-05-01,Pending,08:00,17:00',
        ]);

        $response = $this->actingAs($admin)->post(route('children.import'), [
            'file' => UploadedFile::fake()->createWithContent('children.csv', $csv),
        ]);

        $this->assertSame(1, Child::whereRaw('LOWER(first_name) = ?', ['jace'])->count(), 'Jace already on file: not added again');
        $this->assertSame(1, Child::where('last_name', 'Late')->count(), 'the same child twice in one sheet: added once');

        // A repeat inside the sheet is read as the same child, updating the first row's record.
        $this->assertSame('17:00', substr((string) Child::where('last_name', 'Late')->value('pick_up_time'), 0, 5));
        $response->assertSessionHas('import_duplicates', fn (array $rows) => count($rows) === 1
            && str_starts_with($rows[0], 'Row 2: JACE miller was not added. A child with this name already exists: LAN 10102'));
        $response->assertSessionHas('import_notes', fn (array $notes) => collect($notes)->contains(
            fn ($n) => str_starts_with($n, 'Row 3: Noor Late — no LAN on the sheet — given 10103; hours 7:00 AM – 7:30 PM fall outside when the center is open (7:00 AM – 6:00 PM)')
        ) && ! collect($notes)->contains(fn ($n) => str_contains($n, 'Ada Fine') && str_contains($n, 'hours')));
    }
}
