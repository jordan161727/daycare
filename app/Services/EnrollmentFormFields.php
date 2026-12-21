<?php

namespace App\Services;

use App\Models\Child;

/**
 * Turns what the enrollment-form reader (Gemini) wrote down into values the
 * Add child form takes (B-35, Dec 2026): the days attending, the child's sex,
 * the state and the drop-off and pick-up times.
 *
 * Each reader returns null when it cannot tell, never a guess and never the
 * form's default: a field nobody read stays empty, and the review page marks
 * it "Not on the form — check this" (ChildDocumentController).
 */
class EnrollmentFormFields
{
    /** The fields the review page checks for, and flags when missing. */
    public const CHECKED = ['schedule_days', 'gender', 'state', 'drop_off_time', 'pick_up_time'];

    /** Weekday words and abbreviations => Child::WEEKDAYS number. */
    private const DAY_WORDS = [
        'monday' => 1, 'mon' => 1, 'mo' => 1, 'm' => 1,
        'tuesday' => 2, 'tues' => 2, 'tue' => 2, 'tu' => 2, 't' => 2,
        'wednesday' => 3, 'weds' => 3, 'wed' => 3, 'we' => 3, 'w' => 3,
        'thursday' => 4, 'thurs' => 4, 'thur' => 4, 'thu' => 4, 'th' => 4, 'r' => 4,
        'friday' => 5, 'fri' => 5, 'fr' => 5, 'f' => 5,
    ];

    /**
     * "Mon, Wed, Fri", "M/W/F", "MWF", "Monday–Friday", "M-F", "5 days",
     * "full time" => weekday numbers. Null when it does not say which days
     * ("3 days a week"), so the director picks them.
     *
     * @return list<int>|null
     */
    public static function days(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $raw = implode(', ', array_map(fn ($d) => (string) $d, $raw));
        }
        $text = strtolower(trim((string) $raw));
        if ($text === '' || in_array($text, ['n/a', 'na', 'none', '-'], true)) {
            return null;
        }

        $all = array_keys(Child::WEEKDAYS);

        if (preg_match('/\b(full[ -]?time|every ?day|daily|all week|week ?days|mon(day)?\s*(through|thru|to)\s*fri(day)?)\b/', $text)) {
            return $all;
        }
        if (preg_match('/^(\d)\s*(full\s*)?days?\b/', $text, $m)) {
            return (int) $m[1] === count($all) ? $all : null;
        }

        // A range: "Mon-Fri", "Monday – Thursday", "M-F", "Tue to Thu".
        $word = '(monday|tuesday|wednesday|thursday|friday|thurs|thur|tues|weds|mon|tue|wed|thu|fri|th|tu|mo|we|fr|[mtwrf])';
        if (preg_match('/^'.$word.'\.?\s*(?:-|–|—|to|through|thru)\s*'.$word.'\.?$/u', $text, $m)) {
            $from = self::DAY_WORDS[$m[1]] ?? null;
            $to = self::DAY_WORDS[$m[2]] ?? null;

            return $from && $to && $from <= $to ? range($from, $to) : null;
        }

        $days = [];
        foreach (preg_split('/[\s,\/&+;.|]+|\band\b/', $text, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (isset(self::DAY_WORDS[$token])) {
                $days[] = self::DAY_WORDS[$token];

                continue;
            }
            // Letters run together: "MWF", "TTh", "MTWThF".
            if (preg_match('/^(th|tu|[mtwrf])+$/', $token)) {
                preg_match_all('/th|tu|[mtwrf]/', $token, $letters);
                foreach ($letters[0] as $letter) {
                    $days[] = self::DAY_WORDS[$letter];
                }

                continue;
            }

            return null; // a word we do not know: not a guess
        }

        $days = array_values(array_unique($days));
        sort($days);

        return $days === [] ? null : $days;
    }

    /**
     * "8:00 AM", "8am", "8 a.m.", "08:00", "16:30", "noon" => "HH:MM".
     * A pick-up written without am/pm between 1 and 7 is the afternoon.
     */
    public static function time(mixed $raw, bool $pickUp = false): ?string
    {
        $text = strtolower(trim((string) $raw));
        $text = str_replace(['a.m.', 'p.m.', 'a.m', 'p.m', '.'], ['am', 'pm', 'am', 'pm', ':'], $text);
        if ($text === 'noon') {
            return '12:00';
        }
        if (! preg_match('/^(\d{1,2})(?::(\d{2}))?\s*(am|pm|a|p)?$/', $text, $m)) {
            return null;
        }

        [$hour, $minute, $half] = [(int) $m[1], (int) ($m[2] ?? 0), $m[3] ?? ''];
        if ($minute > 59 || $hour > 23 || ($half !== '' && ($hour < 1 || $hour > 12))) {
            return null;
        }
        if ($half !== '') {
            $hour = str_starts_with($half, 'p') ? ($hour % 12) + 12 : $hour % 12;
        } elseif ($pickUp && $hour >= 1 && $hour <= 7) {
            $hour += 12;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /** "F", "Female", "Girl" => Girl; "M", "Male", "Boy" => Boy (Child::GENDERS). */
    public static function gender(mixed $raw): ?string
    {
        $text = strtolower(trim((string) $raw));

        return match (true) {
            in_array($text, ['f', 'female', 'girl', 'fem'], true) => 'Girl',
            in_array($text, ['m', 'male', 'boy'], true) => 'Boy',
            default => null,
        };
    }

    /**
     * The two-letter state: the form's own state line when it has one ("NY",
     * "New York"), else read off the address ("…, Buffalo, NY 14201").
     */
    public static function state(mixed $raw, ?string $address = null, ?string $city = null): ?string
    {
        $named = self::stateCode((string) $raw);
        if ($named !== null) {
            return $named;
        }

        foreach ([(string) $address, (string) $city] as $line) {
            // ", NY 14201", " NY 14201-1234", ", NY" at the end.
            if (preg_match('/(?:^|[\s,])([A-Za-z]{2})\.?(?:\s+\d{5}(?:-\d{4})?)?\s*$/', trim($line), $m) && ($code = self::stateCode($m[1])) !== null) {
                return $code;
            }
            foreach (Child::STATES as $code => $name) {
                if (preg_match('/,\s*'.preg_quote($name, '/').'\b/i', $line)) {
                    return $code;
                }
            }
        }

        return null;
    }

    private static function stateCode(string $text): ?string
    {
        $text = trim($text, " \t.,");
        if ($text === '') {
            return null;
        }
        if (strlen($text) === 2 && isset(Child::STATES[strtoupper($text)])) {
            return strtoupper($text);
        }
        foreach (Child::STATES as $code => $name) {
            if (strcasecmp($name, $text) === 0) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Read all five from the reader's raw answer. Returns the values to put in
     * the form, and the fields to flag: field => what the form said (a string
     * that could not be read, e.g. "3 days") or null (nothing on the form).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string|null>}
     */
    public static function read(array $raw): array
    {
        $values = [
            'schedule_days' => self::days($raw['schedule_days'] ?? null),
            'gender' => self::gender($raw['gender'] ?? null),
            'state' => self::state($raw['state'] ?? null, $raw['address'] ?? null, $raw['city'] ?? null),
            'drop_off_time' => self::time($raw['drop_off_time'] ?? null),
            'pick_up_time' => self::time($raw['pick_up_time'] ?? null, pickUp: true),
        ];

        $flags = [];
        foreach ($values as $field => $value) {
            if ($value === null) {
                $said = $raw[$field] ?? null;
                $said = is_array($said) ? implode(', ', $said) : trim((string) $said);
                // The state read off the address needs no line of its own.
                $flags[$field] = $said === '' ? null : mb_substr($said, 0, 60);
            }
        }

        return [array_filter($values, fn ($v) => $v !== null), $flags];
    }
}
