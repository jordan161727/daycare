<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The week grid, as a spreadsheet.
 *
 * A row per person per day rather than the grid's shape, which puts a person
 * on a row and a day in a column. The screen is laid out that way because it
 * is scanned — a director's eye runs along a row looking for a coloured dot —
 * and a spreadsheet is not scanned, it is sorted, filtered and totalled. In
 * the grid's shape a month is sixty-odd columns and the only thing you can do
 * with it is read it; like this, hours by person is a pivot table and "every
 * late arrival in September" is one filter.
 *
 * Days nobody worked are left out. A row of dashes per person per weekend is
 * noise in a file whose whole purpose is to be filtered.
 *
 * The pay rate is on it, so this is payroll-sensitive and the page it comes
 * from is director-only.
 */
class StaffTimesheetExport implements FromCollection, WithHeadings, WithStyles, WithTitle, ShouldAutoSize
{
    /**
     * What a dot on the grid means, said in words.
     *
     * The file is read away from the screen, often by somebody who never saw
     * it, so a colour is no use — and "OK" is worth stating rather than
     * leaving blank, because a blank reads as unchecked.
     */
    private const STATUS = [
        'on_time' => 'On time',
        'late' => 'Late',
        'missing_out' => 'No clock-out',
        // Added 27 Oct 2026: a corrected day and a day with no clock-in
        // left the column blank, which read as unchecked.
        'missing_in' => 'Missing clock-in',
        'edited' => 'Edited',
    ];

    /** @param  Collection<int, array<string, mixed>>  $rows  The grid's own rows. */
    public function __construct(private Collection $rows, private string $label) {}

    public function title(): string
    {
        return 'Timesheet';
    }

    /*
     * QA round 6, B-32: a day was first clock-in and last clock-out, so three
     * short punches from 5:25 to 6:41 PM read as a 76-minute shift. Each day
     * now lists its punches and its Hours — the sessions added up, by the same
     * clock as the timecards and Reports > Staff attendance (TimeClock::day,
     * breaks and the lunch rule included). Time in / Time out stay, for
     * sorting. A day still open is "No clock-out" (or "On shift" today) at
     * 0 hours until it is put right, and the total is the Hours column added
     * up, so the file reconciles with itself.
     */
    public function headings(): array
    {
        return [
            'Staff ID', 'Name', 'Role', 'Rate', 'Date', 'Day',
            'Time in', 'Time out', 'Punches', 'Hours', 'Status', 'Edited', 'Week total (h)',
        ];
    }

    public function collection(): Collection
    {
        $out = collect();
        $canSeePay = (bool) auth()->user()?->can('view-pay');

        foreach ($this->rows as $row) {
            $lines = [];
            $total = 0;

            foreach ($row['days'] as $date => $day) {
                if ($day['empty']) {
                    continue;
                }

                $open = (bool) $day['open'];
                $minutes = $open ? 0 : (int) $day['worked'];
                $total += $minutes;

                $lines[] = [
                    $row['staff_id'],
                    $row['name'],
                    $row['role'],
                    // Said, not blank: a blank Rate read as a fault in the file.
                    $canSeePay ? ($row['rate'] !== null && $row['rate'] !== '' ? $row['rate'] : 'Not set') : 'Hidden',
                    $date,
                    \Illuminate\Support\Carbon::parse($date)->format('D'),
                    $day['in'],
                    // The grid shows an amber dash here. In a file the words
                    // are in the status column, so this stays honestly empty.
                    $open ? '' : $day['out'],
                    self::punches($day['sessions'] ?? []),
                    number_format($minutes / 60, 2, '.', ''),
                    $open ? ($day['today'] ? 'On shift' : 'No clock-out') : (self::STATUS[$day['status']] ?? ''),
                    ! empty($day['edited']) ? 'Edited' : '',
                ];
            }

            foreach ($lines as $line) {
                $line[] = number_format($total / 60, 2, '.', '');
                $out->push($line);
            }
        }

        return $out;
    }

    /** "5:25–5:27 PM, 6:29–6:30 PM, 9:58 AM–12:04 PM, 6:41 PM–no out" */
    public static function punches(array $sessions): string
    {
        $time = fn (int $m) => [((intdiv($m, 60) % 12) ?: 12).':'.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT), $m >= 720 && $m < 1440 ? 'PM' : 'AM'];

        return implode(', ', array_map(function (array $s) use ($time) {
            [$a, $am] = $time((int) $s[0]);
            if ($s[1] === null) {
                return $a.' '.$am.'–no out';
            }
            [$b, $bm] = $time((int) $s[1]);

            return $am === $bm ? $a.'–'.$b.' '.$bm : $a.' '.$am.'–'.$b.' '.$bm;
        }, $sessions));
    }
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:M1');

        return [1 => ['font' => ['bold' => true]]];
    }

    /** The range the file covers, for its name. */
    public function label(): string
    {
        return $this->label;
    }
}
