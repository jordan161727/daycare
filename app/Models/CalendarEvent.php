<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An entry on the centre's calendar that is not a closure: an event, open as
 * normal (picture day, a field trip, a parent meeting), or an early close.
 * Closed days and holidays are ClosureDay rows; the Calendar page shows both.
 *
 * rooms is null for the whole centre, or the rooms it is for ("PreK field
 * trip"): only those rooms' parents see it in the app.
 */
class CalendarEvent extends Model
{
    public const EVENT = 'event';

    public const EARLY_CLOSE = 'early_close';

    public const KINDS = [self::EVENT => 'Event', self::EARLY_CLOSE => 'Early close'];

    protected $fillable = ['kind', 'title', 'starts_on', 'ends_on', 'start_time', 'end_time', 'rooms', 'detail', 'created_by'];

    protected $casts = [
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
        'rooms' => 'array',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Entries that touch the days between two dates, both ends included. The
     * bounds are compared as Y-m-d strings, as ClosureDay::betweenDates does:
     * a Carbon bound would compare as text with a time on SQLite.
     */
    public function scopeBetweenDates(Builder $q, $from, $to): Builder
    {
        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();

        return $q->where('starts_on', '<=', $to)
            ->where(fn ($q) => $q->where('ends_on', '>=', $from)->orWhere(fn ($q) => $q->whereNull('ends_on')->where('starts_on', '>=', $from)));
    }

    public function lastDay(): Carbon
    {
        return ($this->ends_on ?? $this->starts_on)->copy();
    }

    public function isEarlyClose(): bool
    {
        return $this->kind === self::EARLY_CLOSE;
    }

    public function forWholeCentre(): bool
    {
        return empty($this->rooms);
    }

    /** Whether a parent or teacher of any of these rooms should see it. */
    public function concernsAny(array $rooms): bool
    {
        return $this->forWholeCentre() || array_intersect($this->rooms, $rooms) !== [];
    }

    public function coversDay($day): bool
    {
        $day = Carbon::parse($day)->toDateString();

        return $this->starts_on->toDateString() <= $day && $this->lastDay()->toDateString() >= $day;
    }

    /** "All rooms", or "PreK, Toddler". */
    public function roomsLabel(): string
    {
        return $this->forWholeCentre() ? 'All rooms' : implode(', ', $this->rooms);
    }

    /** "9:30 AM – 11:00 AM", "From 9:30 AM", "Closes 3:00 PM", or null for all day. */
    public function timeLabel(): ?string
    {
        $t = fn (?string $hm) => $hm ? Carbon::createFromFormat('H:i', $hm)->format('g:i A') : null;

        if ($this->isEarlyClose()) {
            return $this->end_time ? 'Closes '.$t($this->end_time) : null;
        }
        if ($this->start_time && $this->end_time) {
            return $t($this->start_time).' – '.$t($this->end_time);
        }

        return $this->start_time ? 'From '.$t($this->start_time) : null;
    }

    /** "Friday, Dec 18", or "Mon, Dec 28 – Fri, Jan 1" for more than one day. */
    public function datesLabel(): string
    {
        if (! $this->ends_on || $this->ends_on->isSameDay($this->starts_on)) {
            return $this->starts_on->format('l, M j');
        }

        return $this->starts_on->format('D, M j').' – '.$this->ends_on->format('D, M j');
    }

    /** The text sent to families when "Also send as an announcement" is ticked. */
    public function announcementText(): string
    {
        $text = $this->isEarlyClose()
            ? 'Early close '.$this->datesLabel().': we close at '.Carbon::createFromFormat('H:i', $this->end_time)->format('g:i A').'.'
            : $this->title.' · '.$this->datesLabel().($this->timeLabel() ? ', '.$this->timeLabel() : '').'.';
        if ($this->isEarlyClose() && $this->title !== self::KINDS[self::EARLY_CLOSE]) {
            $text = $this->title.'. '.$text;
        }

        return trim($text.' '.($this->detail ?? ''));
    }
}
