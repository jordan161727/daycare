<?php

namespace App\Imports;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Services\PersonMatcher;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * The whole registration, out of a spreadsheet.
 *
 * A centre's records start life in Excel and stay there for years, so an
 * import that took a name and a room and left ninety other columns on the
 * floor meant re-typing every guardian, every pickup authorisation and every
 * phone number by hand. This takes the lot.
 *
 * Three rules hold it together:
 *
 *   The LAN is the key. It is the number on the cabinet, the parent letter and
 *   every sheet the centre keeps, so a row with a LAN that is already here
 *   updates that child rather than making a second one.
 *
 *   A blank cell means "not in this spreadsheet", never "clear what is on
 *   record". A file exported from one system rarely carries every column of
 *   another, and an import that emptied a mother's phone number because the
 *   sheet had no such column would be worse than no import at all.
 *
 *   A column nobody recognises is ignored rather than refused. Real
 *   spreadsheets carry working notes, totals and a column somebody added in
 *   2019, and none of that should stop the ninety that are good.
 */
class ChildrenImport implements ToCollection, WithHeadingRow
{
    public int $created = 0;

    public int $updated = 0;

    public int $skipped = 0;

    /** Rows held back as a child already on file — listed for the importer to confirm. */
    public array $duplicates = [];

    /** Set when the importer has confirmed: rows matching a child on file are added anyway. */
    public bool $confirmDuplicates = false;

    /** @var array<int, string> */
    public array $errors = [];

    /**
     * Rows the sheet called Active that are not ready to be — no guardian,
     * no emergency contact or no date of birth, the Add form's rule — so the
     * child was added as Pending, or kept at the status they had, and named.
     *
     * @var array<int, string>
     */
    public array $notActive = [];

    /**
     * Rows imported with something left blank or issued — days it could not
     * read, no LAN on the sheet — so nothing is changed without a word.
     *
     * @var array<int, string>
     */
    public array $notes = [];

    /**
     * Every column this understands, and what else a sheet might call it.
     *
     * The key is the column on the record; the values are headings that mean
     * it. Headings arrive from the package already lowercased with spaces as
     * underscores, so "Mother Cell" and "mother cell" both land as mother_cell
     * and only the genuinely different names need listing.
     */
    private const ALIASES = [
        'lan' => ['lan', 'learner_account_number', 'student_id', 'id_number', 'child_id'],
        // One column on the centre's sheet, two on the record — see splitName.
        'child_name' => ['child_name', 'full_name', 'name', 'student_name'],
        'first_name' => ['first_name', 'firstname', 'given_name'],
        'last_name' => ['last_name', 'lastname', 'surname', 'family_name'],
        'nickname' => ['nickname', 'preferred_name', 'goes_by'],
        // "Birth Date" on the centre's sheet is the child's date of birth,
        // which is what every room assignment and age reads.
        'dob' => ['dob', 'date_of_birth', 'birthdate', 'birth_day', 'birth_date'],
        'gender' => ['gender', 'sex'],
        'description' => ['description', 'appearance', 'looks'],
        // The centre's sheet sometimes splits how the child looks across the
        // columns after Gender. They are folded into the description — see
        // normalise — so the portrait picker reads one line.
        'skin' => ['skin', 'skin_color', 'skin_colour', 'skin_tone', 'complexion', 'race', 'ethnicity', 'color', 'colour'],
        'hair_colour' => ['hair_color', 'hair_colour', 'hair'],
        'hair_length' => ['hair_length', 'hair_style', 'hairstyle', 'length'],
        'classroom' => ['classroom', 'room', 'class'],
        'status' => ['status', 'enrolment_status', 'enrollment_status'],
        'enrolled_on' => ['enrolled_on', 'enrolment_date', 'enrollment_date', 'start_date', 'date_enrolled'],
        'withdrawn_on' => ['withdrawn_on', 'withdrawal_date', 'end_date', 'date_withdrawn'],
        // The centre keeps these three in one cell — see splitAddress.
        'address' => ['address', 'street_address', 'home_address', 'address_city_zip'],
        'city' => ['city', 'town'],
        'state' => ['state', 'st', 'province'],
        'zip' => ['zip', 'zip_code', 'postcode', 'postal_code'],
        'telephone' => ['telephone', 'phone', 'home_phone', 'contact_number'],
        'email_address' => ['email_address', 'email', 'parent_email'],
        'dss_case_no' => ['dss_case_no', 'dss_case', 'case_no', 'case_number'],
        'dss_cin' => ['dss_cin', 'cin'],
        'drop_off_time' => ['drop_off_time', 'drop_off', 'dropoff', 'time_in', 'time_from'],
        'pick_up_time' => ['pick_up_time', 'pick_up', 'pickup', 'time_out', 'time_to'],
        'expected_hours_per_week' => ['expected_hours_per_week', 'hours_per_week', 'weekly_hours'],
        'schedule_days' => ['schedule_days', 'days', 'days_attending', 'attending_days', 'days_enrolled'],
        'parents_status' => ['parents_status', 'marital_status'],
        'responsible_for_payment' => ['responsible_for_payment', 'payer', 'responsible_party'],
        'emergency_contact' => ['emergency_contact', 'emergency_name'],
        'secondary_emergency_contact' => ['secondary_emergency_contact', 'emergency_contact_2'],
        'emergency_telephone' => ['emergency_telephone', 'emergency_phone'],
        'emergency_relationship' => ['emergency_relationship'],
        // A heading of "Emergency License #" loses its hash on the way in.
        'emergency_license_number' => ['emergency_license_number', 'emergency_license'],
        'other_notes' => ['other_notes', 'notes', 'comments'],
        'important_notes' => ['important_notes'],
        // Read to one side and turned into an alert entry, because `alerts`
        // is a list of {type, text} rather than a line of prose.
        'allergy_text' => ['alerts', 'allergies', 'medical_alerts', 'known_allergies'],
        // How the family found the centre. "advetised" is the spelling on
        // the centre's own sheet, and correcting their file is not this
        // importer's business.
        'where_advertised' => ['where_advertised', 'where_advetised', 'how_did_you_hear'],
        'who_referred' => ['who_referred', 'referred_by', 'referral'],
    ];

    /** Columns that follow one pattern, listed rather than written out sixty times. */
    private const PARENT_FIELDS = [
        'name', 'address', 'home_phone', 'employer', 'work_phone',
        'fax', 'cell', 'email', 'title', 'ssn',
    ];

    private const PICKUP_FIELDS = [
        'name', 'address', 'telephone', 'alternate', 'relationship', 'license_number',
    ];

    /** Read as dates, whatever the spreadsheet stored them as. */
    private const DATES = ['dob', 'birth_date', 'enrolled_on', 'withdrawn_on'];

    /** Read as times — "8:00", "08:00 AM", or Excel's own fraction of a day. */
    private const TIMES = ['drop_off_time', 'pick_up_time'];

    /**
     * The headings the template offers, in the order a registration asks them.
     *
     * The canonical name of each column — the aliases exist so a centre's own
     * spreadsheet still imports, but a blank template should teach one way of
     * writing them rather than five.
     *
     * @return array<int, string>
     */
    public static function templateHeadings(): array
    {
        $headings = [
            // The child
            'lan', 'first_name', 'last_name', 'nickname', 'dob', 'gender', 'description',
            'classroom', 'status', 'enrolled_on', 'withdrawn_on',
            // Where they live
            'address', 'city', 'state', 'zip', 'telephone', 'email_address',
            // The day they are here
            'drop_off_time', 'pick_up_time', 'schedule_days', 'expected_hours_per_week',
            // Funding
            'dss_case_no', 'dss_cin',
        ];

        foreach (['mother', 'father'] as $parent) {
            foreach (self::PARENT_FIELDS as $part) {
                $headings[] = $parent.'_'.$part;
            }
        }

        $headings = array_merge($headings, [
            'parents_status', 'responsible_for_payment',
            'emergency_contact', 'emergency_telephone', 'emergency_relationship',
            'emergency_license_number', 'secondary_emergency_contact',
        ]);

        foreach ([1, 2, 3] as $slot) {
            foreach (self::PICKUP_FIELDS as $part) {
                $headings[] = 'pickup_'.$slot.'_'.$part;
            }
        }

        return array_merge($headings, ['alerts', 'important_notes', 'other_notes']);
    }
    public function collection(Collection $rows)
    {
        $map = $this->columnMap();

        /*
         * Headings that mean nothing here.
         *
         * Almost always a title row sitting above the real headings, so the
         * package read "Enrollment Details" and a row of nulls as the column
         * names. Said plainly, with what was actually found, because the
         * alternative is an import that reports nought rows and no reason.
         */
        $headings = $rows->isEmpty() ? [] : array_keys(collect($rows->first())->all());
        $known = array_intersect($headings, array_keys($map));

        if ($rows->isNotEmpty() && $known === []) {
            $found = collect($headings)->filter()->take(6)->implode(', ');

            $this->errors[] = 'None of the columns in this sheet were recognized. '
                .($found === '' ? 'The first row appears to be blank.' : 'The first row reads: '.$found.'.')
                .' The first row must be the column headings — delete any title or blank rows above it.';

            return;
        }

        foreach ($rows as $index => $row) {
            // The first row holds the headings, so the second is row 2.
            $rowNumber = $index + 2;
            $row = collect($row)->all();

            $data = [];

            foreach ($map as $heading => $field) {
                if (! array_key_exists($heading, $row)) {
                    continue;
                }

                $value = $row[$heading];

                // Blank means "not in this spreadsheet", so the record keeps
                // whatever it already has.
                if ($value === null || (is_string($value) && trim($value) === '')) {
                    continue;
                }

                $data[$field] = is_string($value) ? trim($value) : $value;
            }

            // A row with nothing on it is the empty tail every spreadsheet has.
            if ($data === []) {
                continue;
            }

            // Every problem on the row, said together (QA retest, 18 Nov 2026).
            $problems = [];
            $notes = [];

            try {
                $data = $this->normalise($data, $problems, $notes);
            } catch (\Throwable $e) {
                $problems[] = $e->getMessage();
            }

            $validator = Validator::make($data, $this->rules());

            if ($validator->fails()) {
                array_push($problems, ...$validator->errors()->all());
            }

            if ($problems !== []) {
                $this->errors[] = "Row {$rowNumber}: ".implode(' ', array_merge($problems, array_map(fn ($n) => ucfirst($n).'.', $notes)));

                continue;
            }

            if (blank($data['lan'] ?? null)) {
                $notes[] = 'no LAN on the sheet';
            }

            $child = $this->find($data);

            if ($child) {
                /*
                 * Made Active by the sheet only if it is ready to be (QA bug
                 * 6, Nov 2026) — the same rule the edit form asks, after the
                 * row's own guardians and emergency contacts are linked, so a
                 * sheet that adds the missing contact can still activate. A
                 * child already Active is left alone, as the form leaves it.
                 */
                $activating = ($data['status'] ?? null) === 'Active' && $child->status !== 'Active';
                $fill = $activating ? array_diff_key($data, ['status' => true]) : $data;

                $child->fill($fill)->save();
                $this->linkPeople($child, $data);

                if ($activating) {
                    $missing = $child->load('personLinks')->missingForActive();

                    if ($missing === []) {
                        $child->update(['status' => 'Active']);
                    } else {
                        $this->notActive[] = "Row {$rowNumber}: ".$this->nameOf($child).' kept as '
                            .Child::statusLabel($child->status).', not made Active — '.Child::activeMissingReason($missing).'.';
                    }
                }

                if ($child->wasChanged(self::TIMES) && ($outside = $this->hoursOutside($child))) {
                    $notes[] = $outside;
                }
                $this->noteRow($rowNumber, $notes, $child);
                $this->updated++;

                continue;
            }

            // Nothing on record to update, so this row is making a child —
            // and a child cannot be made without a name. An update needs
            // none, because the name is already there.
            if (blank($data['first_name'] ?? null) && blank($data['last_name'] ?? null)) {
                $this->errors[] = "Row {$rowNumber}: no name, so there is nothing to file this child under."
                    .($notes === [] ? '' : ' '.ucfirst(implode('; ', $notes)).'.');

                continue;
            }

            /*
             * A child already on file under another LAN, or written another
             * way ("ADA  lovelace"), is held back and listed for the person
             * importing to confirm (second QA brief, Nov 2026) — not added a
             * second time, and not dropped without a word. Uploading the
             * file again with "add them anyway" ticked adds them.
             */
            // Since 16 Dec 2026 the name alone, and no "add them anyway":
            // two children never share a name (confirmDuplicates is ignored).
            if (($same = Child::findDuplicate($data['first_name'] ?? null, $data['last_name'] ?? null, null))) {
                $this->duplicates[] = "Row {$rowNumber}: ".trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? ''))
                    .' was not added. '.$same->duplicateSummary(null);

                continue;
            }

            // A centre's own sheet rarely carries a LAN — the number is this
            // app's, not theirs — so one is issued here. See nextLan.
            $data['lan'] = $data['lan'] ?? $this->nextLan();

            /*
             * A row with no status is added as Active, as before — but only
             * when it carries what the Add form asks of an Active child (QA
             * bug 6, Nov 2026). Otherwise it is added as Pending and named,
             * which is what the form tells a person to do by hand.
             */
            $data['status'] = $data['status'] ?? 'Active';
            $missing = $data['status'] === 'Active' ? Child::missingForActiveOnAdd($data) : [];

            if ($missing !== []) {
                $data['status'] = 'Pending';
            }

            $child = Child::create($data);

            $this->linkPeople($child, $data);
            if ($outside = $this->hoursOutside($child)) {
                $notes[] = $outside;
            }
            $this->noteRow($rowNumber, $notes, $child);
            $this->created++;

            if ($missing !== []) {
                $this->notActive[] = "Row {$rowNumber}: ".$this->nameOf($child).' created as Pending — '.Child::activeMissingReason($missing).'.';
            }
        }
    }

    /** "Row 4: Ada Lovelace — days 'Xyz' not recognised — left blank; no LAN on the sheet — given 10023." */
    private function noteRow(int $rowNumber, array $notes, Child $child): void
    {
        if ($notes === []) {
            return;
        }

        $notes = array_map(fn ($note) => $note === 'no LAN on the sheet'
            ? $note.($child->wasRecentlyCreated ? ' — given '.$child->lan : ' — matched by name to '.$child->lan)
            : $note, $notes);

        $this->notes[] = "Row {$rowNumber}: ".$this->nameOf($child).' — '.implode('; ', $notes).'.';
    }

    /**
     * Hours outside when the centre or room is open, said in the import's
     * notes (QA B-07: five Jace Millers at 7:00 AM – 8:00 PM). A sheet has no
     * "agreed with the director" box to tick, so the row is saved and the
     * person importing is told, row by row, to check it.
     */
    private function hoursOutside(Child $child): ?string
    {
        $text = Child::hoursOutsideOpening($child->drop_off_time, $child->pick_up_time, $child->classroom);

        return $text === null ? null : lcfirst(rtrim($text, '.'));
    }

    private function nameOf(Child $child): string
    {
        return trim($child->first_name.' '.$child->last_name);
    }

    /**
     * The alert list this child should end up with, given an allergy line.
     *
     * Whatever they already have, plus this one — unless it is already on
     * there. A centre's spreadsheet carries the allergy; the court orders and
     * medical notes were typed into this app, and an import must not throw
     * them away.
     *
     * @return array<int, array{type: string, text: string}>
     */
    private function withAllergy(string $text, ?string $lan, array $data): array
    {
        $existing = $this->find($data)?->alerts ?? [];

        if (! is_array($existing)) {
            $existing = [];
        }

        foreach ($existing as $alert) {
            if (trim((string) ($alert['text'] ?? '')) === trim($text)) {
                return $existing;
            }
        }

        $existing[] = ['type' => 'allergy', 'text' => trim($text)];

        return $existing;
    }
    /**
     * Turn the row's adults into people, and say what each is for this child.
     *
     * The mapping is the one the rest of the app already assumes — see
     * CheckPeopleBackfill, which is the test that the original migration got it
     * right:
     *
     *   mother / father      a guardian, and may collect
     *   pickup 1, 2, 3       may collect
     *   emergency 1, 2       an emergency contact, in that order
     *
     * One adult can be several of those. A mother who is also pickup 1 is one
     * person with both facts on one link, not two rows — which is why the links
     * are gathered by person first and written once.
     */
    private function linkPeople(Child $child, array $data): void
    {
        $roles = [];

        foreach ([['mother', 'Mother'], ['father', 'Father']] as [$prefix, $relationship]) {
            if (blank($data[$prefix.'_name'] ?? null)) {
                continue;
            }

            $this->addRole($roles, [
                'name' => $data[$prefix.'_name'],
                'address' => $data[$prefix.'_address'] ?? null,
                'home_phone' => $data[$prefix.'_home_phone'] ?? null,
                'work_phone' => $data[$prefix.'_work_phone'] ?? null,
                'cell' => $data[$prefix.'_cell'] ?? null,
                'fax' => $data[$prefix.'_fax'] ?? null,
                'email' => $data[$prefix.'_email'] ?? null,
                'employer' => $data[$prefix.'_employer'] ?? null,
                'title' => $data[$prefix.'_title'] ?? null,
                'ssn' => $data[$prefix.'_ssn'] ?? null,
            ], [
                'relationship' => $relationship,
                'is_guardian' => true,
                'can_pickup' => true,
            ]);
        }

        foreach ([1, 2, 3] as $slot) {
            if (blank($data['pickup_'.$slot.'_name'] ?? null)) {
                continue;
            }

            $this->addRole($roles, [
                'name' => $data['pickup_'.$slot.'_name'],
                'address' => $data['pickup_'.$slot.'_address'] ?? null,
                'cell' => $data['pickup_'.$slot.'_telephone'] ?? null,
                'alternate_phone' => $data['pickup_'.$slot.'_alternate'] ?? null,
                'drivers_license' => $data['pickup_'.$slot.'_license_number'] ?? null,
            ], [
                'relationship' => $data['pickup_'.$slot.'_relationship'] ?? null,
                'can_pickup' => true,
            ]);
        }

        // In the order the form lists them, which is the order somebody rings.
        foreach ([['emergency_contact', 1], ['secondary_emergency_contact', 2]] as [$column, $priority]) {
            if (blank($data[$column] ?? null)) {
                continue;
            }

            $this->addRole($roles, [
                'name' => $data[$column],
                // Only the first emergency block has a number and a licence on
                // the centre's sheet; the second is a name and a relationship.
                'cell' => $priority === 1 ? ($data['emergency_telephone'] ?? null) : null,
                'drivers_license' => $priority === 1 ? ($data['emergency_license_number'] ?? null) : null,
            ], [
                'relationship' => $priority === 1 ? ($data['emergency_relationship'] ?? null) : null,
                'is_emergency' => true,
                'priority' => $priority,
            ]);
        }

        foreach ($roles as $role) {
            $person = $this->personFor($role['person']);

            $link = ChildPerson::firstOrNew([
                'child_id' => $child->id,
                'person_id' => $person->id,
            ]);

            /*
             * A flag already set is never turned off here. The sheet says what
             * it knows; a tick somebody added in the app — or a restriction
             * they wrote — is not something a spreadsheet should quietly
             * withdraw.
             */
            $link->fill([
                'relationship' => $link->relationship ?: ($role['link']['relationship'] ?? null),
                'is_guardian' => ($link->is_guardian ?? false) || ($role['link']['is_guardian'] ?? false),
                'can_pickup' => ($link->can_pickup ?? false) || ($role['link']['can_pickup'] ?? false),
                'is_emergency' => ($link->is_emergency ?? false) || ($role['link']['is_emergency'] ?? false),
                'priority' => $link->priority ?: ($role['link']['priority'] ?? null),
                'source' => $link->exists ? $link->source : 'import',
            ])->save();
        }
    }

    /**
     * Gather one adult's details and what they are, keyed by who they are.
     *
     * A mother who is also pickup 1 appears twice on the sheet and is one
     * person here, so the two entries are folded together — the details from
     * whichever block gave them, and every flag either block set.
     */
    private function addRole(array &$roles, array $person, array $link): void
    {
        $person = array_filter($person, fn ($value) => filled($value));

        $key = Person::normalizeName($person['name'] ?? '');

        if ($key === '') {
            return;
        }

        if (! isset($roles[$key])) {
            $roles[$key] = ['person' => $person, 'link' => $link];

            return;
        }

        // Details already gathered win: the parent block is read first and
        // carries more than a pickup slot does.
        $roles[$key]['person'] += $person;
        $roles[$key]['link'] = [
            'relationship' => $roles[$key]['link']['relationship'] ?? ($link['relationship'] ?? null),
            'is_guardian' => ($roles[$key]['link']['is_guardian'] ?? false) || ($link['is_guardian'] ?? false),
            'can_pickup' => ($roles[$key]['link']['can_pickup'] ?? false) || ($link['can_pickup'] ?? false),
            'is_emergency' => ($roles[$key]['link']['is_emergency'] ?? false) || ($link['is_emergency'] ?? false),
            'priority' => $roles[$key]['link']['priority'] ?? ($link['priority'] ?? null),
        ];
    }

    /**
     * The person this is, whether the centre already has them or not.
     *
     * Matched through the same service the rest of the app uses — by mobile
     * number first, then by name where neither has a number — so importing a
     * second child does not make a second copy of their mother.
     *
     * An existing person is filled in rather than overwritten: the spreadsheet
     * may carry a number the record lacks, and must not blank one the record
     * has and the sheet does not.
     */
    private function personFor(array $details): Person
    {
        $existing = app(PersonMatcher::class)->findExisting($details);

        if (! $existing) {
            return Person::create($details);
        }

        foreach ($details as $field => $value) {
            if (blank($existing->{$field})) {
                $existing->{$field} = $value;
            }
        }

        if ($existing->isDirty()) {
            $existing->save();
        }

        return $existing;
    }
    /**
     * The child this row is about, if the centre already has them.
     *
     * By LAN where the sheet carries one: it is the number on the cabinet and
     * the parent letter, and it is exact.
     *
     * By name and birthday otherwise, which is what the centre's own sheet
     * gives us. It is not a key and never will be — two children called Ava
     * Cruz born on the same day would collide — but the alternative is that
     * importing the same file twice creates every child twice, and that is the
     * failure people actually hit.
     */
    private function find(array $data): ?Child
    {
        if (filled($data['lan'] ?? null)) {
            return Child::where('lan', $data['lan'])->first();
        }

        $query = Child::where('first_name', $data['first_name'] ?? null)
            ->where('last_name', $data['last_name'] ?? null);

        if (filled($data['dob'] ?? null)) {
            $query->whereDate('dob', $data['dob']);
        }

        return $query->first();
    }

    /**
     * The next learner account number.
     *
     * Counted off the highest one in use rather than the number of rows, so a
     * centre that has deleted a child does not have the next one land on a
     * number a parent letter already carries.
     */
    private function nextLan(): string
    {
        // Kept on this import, not in a function static: a static outlives
        // the import, and the next one in the same process would carry on
        // from numbers it never read.
        if ($this->nextLan === null) {
            $highest = Child::query()
                ->selectRaw('MAX(CAST(lan AS UNSIGNED)) AS top')
                ->value('top');

            // 10001 upwards, matching what the centre's records already use.
            $this->nextLan = max((int) $highest, 10000) + 1;
        }

        return (string) $this->nextLan++;
    }

    private ?int $nextLan = null;

    /**
     * "Adkins, Maeve" or "Maeve Adkins" into a first and a last name.
     *
     * Every list this app draws is sorted by surname, so one column of names
     * has to be split to be of any use. A comma is the centre saying which way
     * round it is; without one the last word is taken as the surname, which is
     * right far more often than not and is visible on the child's record for
     * anybody it is wrong for.
     *
     * @return array{0: string, 1: string}
     */
    private function splitName(string $name): array
    {
        $name = trim(preg_replace('~\s+~', ' ', $name));

        if (str_contains($name, ',')) {
            [$last, $first] = array_map('trim', explode(',', $name, 2));

            return [$first, $last];
        }

        $parts = explode(' ', $name);

        if (count($parts) === 1) {
            return [$name, ''];
        }

        $last = array_pop($parts);

        return [implode(' ', $parts), $last];
    }
    /**
     * Heading → field, including the sixty parent and pickup columns.
     *
     * Built once per import rather than per row: a file of four hundred
     * children would otherwise rebuild it four hundred times.
     *
     * @return array<string, string>
     */
    private function columnMap(): array
    {
        $map = [];

        foreach (self::ALIASES as $field => $headings) {
            foreach ($headings as $heading) {
                $map[$heading] = $field;
            }
        }

        foreach (['mother', 'father'] as $parent) {
            foreach (self::PARENT_FIELDS as $part) {
                $map[$parent.'_'.$part] = $parent.'_'.$part;
            }
        }

        foreach ([1, 2, 3] as $slot) {
            foreach (self::PICKUP_FIELDS as $part) {
                $map['pickup_'.$slot.'_'.$part] = 'pickup_'.$slot.'_'.$part;
                // "Pickup 1 License #" loses its hash on the way in.
                $map['pickup_'.$slot.'_license'] = 'pickup_'.$slot.'_license_number';
                // "Pickup 1 Name" and "Authorized Pickup 1 Name" both happen.
                $map['authorized_pickup_'.$slot.'_'.$part] = 'pickup_'.$slot.'_'.$part;
            }
        }

        return $map;
    }

    /**
     * Turn what a spreadsheet stores into what the record expects.
     *
     * Every problem on the row is gathered rather than stopping at the first
     * (QA retest, 18 Nov 2026): $problems stop the row, $notes do not — the
     * row is imported and the note says what was left blank.
     *
     * @param  list<string>  $problems
     * @param  list<string>  $notes
     */
    private function normalise(array $data, array &$problems = [], array &$notes = []): array
    {
        /*
         * "Known Allergies" is one entry on a list, not the list itself.
         *
         * Added to what is already there rather than replacing it, so a
         * second import does not wipe a court order somebody typed in by
         * hand — and not added twice if the same text is already on it.
         */
        if (filled($data['allergy_text'] ?? null)) {
            $data['alerts'] = $this->withAllergy($data['allergy_text'], $data['lan'] ?? null, $data);
        }

        unset($data['allergy_text']);

        // One column of names on the sheet, a first and a last on the record.
        // Only where the sheet did not give them separately.
        if (filled($data['child_name'] ?? null)
            && blank($data['first_name'] ?? null)
            && blank($data['last_name'] ?? null)) {
            [$data['first_name'], $data['last_name']] = $this->splitName($data['child_name']);
        }

        foreach (self::DATES as $field) {
            if (isset($data[$field])) {
                try {
                    $data[$field] = $this->asDate($data[$field], $field);
                } catch (\RuntimeException $e) {
                    $problems[] = ucfirst($e->getMessage());
                    unset($data[$field]);
                }
            }
        }

        foreach (self::TIMES as $field) {
            if (isset($data[$field])) {
                try {
                    $data[$field] = $this->asTime($data[$field]);
                } catch (\RuntimeException $e) {
                    $problems[] = ucfirst($e->getMessage());
                    unset($data[$field]);
                }
            }
        }

        // "Mon, Wed, Fri", "M,W,F", "1,3,5", "MWF" — all the same three days.
        // Anything still unreadable is left blank and said so, never dropped
        // without a word (QA retest, 18 Nov 2026: "M,W,F" made a child
        // with no days).
        if (isset($data['schedule_days'])) {
            $days = self::parseDays($data['schedule_days']);

            if ($days === null) {
                $notes[] = "days '{$data['schedule_days']}' not recognised — left blank";
                unset($data['schedule_days']);
            } else {
                $data['schedule_days'] = $days;
            }
        }

        // A plain age comes back as a number and the string rule would reject it.
        foreach (['age', 'lan', 'zip', 'telephone', 'expected_hours_per_week'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (string) $data[$field];
            }
        }

        if (isset($data['status'])) {
            $data['status'] = ucfirst(strtolower($data['status']));
        }

        // "NY", "ny" or "New York" all land as NY; anything else is left as
        // typed for the rule to report, rather than dropped without a word.
        if (isset($data['state'])) {
            $state = trim((string) $data['state']);
            $code = strtoupper($state);
            $byName = array_search(strtolower($state), array_map('strtolower', Child::STATES), true);
            $data['state'] = isset(Child::STATES[$code]) ? $code : ($byName ?: $state);
        }

        $data = $this->foldAppearance($data);

        return $data;
    }

    /**
     * One description from however many columns the sheet spread it over.
     *
     * "blonde long girl | White | Blonde | Long" reads back as "blonde long
     * girl, light skin", each extra column adding only what the description
     * did not already say. A skin colour is written as skin so the picker
     * does not take "brown" for the hair.
     */
    private function foldAppearance(array $data): array
    {
        $parts = array_filter([
            trim((string) ($data['description'] ?? '')),
            $this->skinWords($data['skin'] ?? null),
            filled($data['hair_colour'] ?? null) ? strtolower(trim($data['hair_colour'])).' hair' : '',
            filled($data['hair_length'] ?? null) ? strtolower(trim($data['hair_length'])).' hair' : '',
        ]);

        unset($data['skin'], $data['hair_colour'], $data['hair_length']);

        if ($parts === []) {
            return $data;
        }

        $said = strtolower($parts[0] ?? '');
        $kept = [array_shift($parts)];

        foreach ($parts as $part) {
            $new = array_filter(
                preg_split('/[^a-z]+/', strtolower($part), -1, PREG_SPLIT_NO_EMPTY),
                fn (string $word) => $word !== 'hair' && $word !== 'skin' && ! str_contains($said, $word)
            );

            if ($new !== []) {
                $kept[] = $part;
                $said .= ' '.$part;
            }
        }

        $data['description'] = implode(', ', array_filter($kept));

        return $data;
    }

    /** "White", "Brown", "Black" in a skin column, said as skin. */
    private function skinWords(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        return match ($value) {
            '' => '',
            'white', 'light', 'pale', 'fair', 'caucasian' => 'light skin',
            'brown', 'tan', 'olive', 'medium' => 'tan skin',
            'black', 'dark' => 'dark skin',
            default => $value,
        };
    }

    private function asDate(mixed $value, string $field): ?string
    {
        if (is_numeric($value)) {
            // Excel keeps a date as a count of days since 1900.
            return Carbon::instance(Date::excelToDateTimeObject((float) $value))->toDateString();
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            // Named the way the spreadsheet names it, not the way the column
            // is spelled: whoever fixes the file is looking at a heading, not
            // at a database.
            $labels = [
                'dob' => 'date of birth',
                'birth_date' => 'birth date',
                'enrolled_on' => 'enrollment date',
                'withdrawn_on' => 'withdrawal date',
            ];

            throw new \RuntimeException(
                "the ".($labels[$field] ?? str_replace('_', ' ', $field))." \"{$value}\" is not a date the importer can read."
            );
        }
    }

    private function asTime(mixed $value): ?string
    {
        if (is_numeric($value)) {
            // Excel keeps a time as a fraction of a day.
            return Carbon::instance(Date::excelToDateTimeObject((float) $value))->format('H:i');
        }

        try {
            return Carbon::parse($value)->format('H:i');
        } catch (\Throwable) {
            throw new \RuntimeException("\"{$value}\" is not a time the importer can read.");
        }
    }

    /**
     * What each way of writing one weekday means, longest first so "th" is
     * read before "t". "T" on its own is Tuesday and "R" Thursday — the
     * timetable convention "MTWRF", which "MWF" sheets already used here;
     * Thursday is written Th, Thu, Thur, Thurs or R.
     */
    private const DAY_WORDS = [
        'wednesday' => 3, 'thursday' => 4, 'tuesday' => 2, 'monday' => 1, 'friday' => 5,
        'thurs' => 4, 'tues' => 2, 'thur' => 4, 'weds' => 3,
        'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5,
        'mo' => 1, 'tu' => 2, 'we' => 3, 'th' => 4, 'fr' => 5,
        'm' => 1, 't' => 2, 'w' => 3, 'r' => 4, 'f' => 5,
    ];

    /**
     * The days a child comes, however the sheet writes them: "M,W,F",
     * "M W F", "MWF", "Mon, Wed, Fri", "monday wednesday", "Tu,Th", "TTh",
     * "1,3,5", "M-F", "Mon-Thu", "daily". Any case.
     *
     * [] for a blank cell; null when any part of it is not a weekday this
     * can read ("Xyz", "Sat") — the caller reports it rather than guess.
     *
     * @return list<int>|null ISO weekdays, ascending
     */
    public static function parseDays(mixed $value): ?array
    {
        $text = strtolower(trim((string) $value));

        if ($text === '') {
            return [];
        }

        if (preg_match('~^(daily|every\s*day|weekdays|all\s*week)$~', $text)) {
            return [1, 2, 3, 4, 5];
        }

        // "Mon – Thu" is one range: dashes of any kind, spaces round them gone.
        $text = preg_replace('~\s*[-–—]\s*~u', '-', $text);
        $days = [];

        foreach (preg_split('~[\s,/;|&+.]+|\band\b~u', $text, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            // A range: "M-F", "Mon - Thu", "1-5".
            if (str_contains($part, '-')) {
                [$a, $b] = array_map('trim', explode('-', $part, 2)) + [1 => ''];
                $from = self::oneDay($a);
                $to = self::oneDay($b);

                if ($from === null || $to === null || $from > $to) {
                    return null;
                }

                array_push($days, ...range($from, $to));

                continue;
            }

            if (($one = self::oneDay($part)) !== null) {
                $days[] = $one;

                continue;
            }

            // Letters run together: "MWF", "TTh", "MTWThF".
            $run = self::letterRun($part);

            if ($run === null) {
                return null;
            }

            array_push($days, ...$run);
        }

        if ($days === []) {
            return null;
        }

        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /** One weekday — a name, an abbreviation, a letter or 1–5 — or null. */
    private static function oneDay(string $word): ?int
    {
        if (preg_match('~^[1-5]$~', $word)) {
            return (int) $word;
        }

        return self::DAY_WORDS[$word] ?? null;
    }

    /** "mwf" or "tth" read letter by letter, Th before T; null if anything is left over. */
    private static function letterRun(string $word): ?array
    {
        if (! preg_match('~^[mtwrfh]+$~', $word)) {
            return null;
        }

        $days = [];

        while ($word !== '') {
            if (str_starts_with($word, 'th')) {
                $days[] = 4;
                $word = substr($word, 2);
            } elseif (isset(self::DAY_WORDS[$word[0]]) && strlen($word[0]) === 1 && $word[0] !== 'h') {
                $days[] = self::DAY_WORDS[$word[0]];
                $word = substr($word, 1);
            } else {
                return null;
            }
        }

        return $days;
    }

    /** @return array<string, array<int, string>> */
    private function rules(): array
    {
        return [
            // Issued here when the sheet has none, so it cannot be required of
            // the file — see nextLan.
            'lan' => ['nullable', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:255'],
            'dob' => ['nullable', 'date'],
            'birth_date' => ['nullable', 'date'],
            'enrolled_on' => ['nullable', 'date'],
            'withdrawn_on' => ['nullable', 'date', 'after_or_equal:enrolled_on'],
            'email_address' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Child::STATES))],
            'mother_email' => ['nullable', 'string', 'max:255'],
            'father_email' => ['nullable', 'string', 'max:255'],
            'schedule_days' => ['nullable', 'array'],
            'schedule_days.*' => ['integer', 'between:1,5'],
        ];
    }
}
