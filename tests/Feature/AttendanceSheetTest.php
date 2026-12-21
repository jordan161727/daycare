<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PlacesChildrenInRooms;
use Tests\TestCase;

class AttendanceSheetTest extends TestCase
{
    use PlacesChildrenInRooms, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_children_are_listed_in_a_table(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $response = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk();

        $response->assertSee('<table', false);
        $response->assertSee('<thead', false);
        $response->assertSee('<tbody', false);
        $response->assertSee('Student');
    }

    public function test_either_header_sorts_the_sheet_by_its_own_column(): void
    {
        /*
         * Two sortable columns now, so pressing one has to say which it is.
         * A new column starts ascending — arriving at a column already
         * reversed reads as a bug rather than a choice — and only the column
         * actually in use carries the arrow.
         */
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->assertSee("toggleSort('lan')", false)
            ->assertSee("toggleSort('name')", false)
            ->assertSee("sortedBy('lan')", false)
            ->assertSee("sortedBy('name')", false);
    }

    /*
     * Attendance mode or avatar mode. The sheet, or the same children as a
     * card each for today — a second rendering of one set of rows on this
     * page, switched from the ⋯ menu and remembered for the viewer.
     */
    public function test_the_register_opens_on_the_table_with_the_view_menu_parked(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)->get(route('attendance.classic'))->assertOk()->getContent();

        // The table, and no ⋯ menu to change it (Jordan, 28 Oct 2026). The
        // menu's markup is parked behind @if(false), so it is not sent.
        $this->assertStringContainsString("mode: 'sheet',", $html);
        $this->assertStringNotContainsString('aria-label="More"', $html);
        $this->assertStringNotContainsString('@click="setMode(option[0]); menu = false"', $html);

        // The sheet's two layouts step aside for the cards.
        $this->assertStringContainsString('<template x-if="mode === \'avatar\'">', $html);
        $this->assertStringContainsString('<template x-if="! isPhone && mode === \'sheet\'">', $html);
        $this->assertStringContainsString('<template x-if="isPhone && mode === \'sheet\'">', $html);
    }

    /**
     * A tap on a card opens a pop-up, and the pop-up is the clock alone.
     *
     * The client's ask for the director's cards: confirm before clocking,
     * but no health code here. The face, the name, where the day stands,
     * and one button saying Clock in or Clock out — quiet once both are done.
     */
    public function test_a_card_opens_a_pop_up_with_the_clock_and_no_health_code(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)->get(route('attendance.classic'))->assertOk()->getContent();

        // The tap opens the pop-up rather than clocking on the spot.
        $this->assertStringContainsString('this.cardChild = child;', $html);
        $this->assertStringContainsString('this.cardOpen = true;', $html);
        $this->assertStringContainsString('data-card-dialog', $html);

        // Its one button runs the step the card would have taken.
        $this->assertStringContainsString('@click="pressCard()"', $html);
        $this->assertStringContainsString("{in: 'Clock in', out: 'Clock out', done: 'Clocked out'}[step.action]", $html);

        // And nothing about symptoms inside it.
        $dialog = substr($html, strpos($html, 'data-card-dialog'));
        $dialog = substr($dialog, 0, strpos($dialog, '</template>'));
        $this->assertStringNotContainsString('Health code', $dialog);
        $this->assertStringNotContainsString('health_code', $dialog);
        $this->assertStringNotContainsString('<select', $dialog);
    }

    public function test_a_card_is_the_childs_today_cell(): void
    {
        /*
         * The point of drawing the cards here rather than linking elsewhere:
         * a tap on a card is the very same tapCell() the today column runs,
         * so signing in Live and correcting in Edit work identically, and
         * the card's face is the child's own avatar.
         */
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)->get(route('attendance.classic'))->assertOk()->getContent();

        // Live, a tap steps the child through the day — in, then out, a
        // session at a time; in Edit it is the today cell's own cycle.
        $this->assertStringContainsString('@click="editing ? tapCell(child.id, today, sessionsOf(child)[0]) : tapCard(child)"', $html);
        $this->assertStringContainsString('x-html="child.avatar"', $html);

        // The next step is worked out a session at a time, so School Age's
        // morning and afternoon are two ins and two outs, each its own row.
        $this->assertStringContainsString("if (! this.isPresent(child.id, this.today, session)) return {session, action: 'in'};", $html);
        $this->assertStringContainsString("if (! this.isOut(child.id, this.today, session)) return {session, action: 'out'};", $html);

        // And a clock-out is the register's own retime, given the hour of now.
        $this->assertStringContainsString("child_id: childId, attendance_date: date, session, signed_out_time: at,", $html);
        $this->assertStringContainsString("out: {", $html);

        // A day with every session out is not the end of the card: a child
        // collected early can come back, and the tap brings them back on the
        // last session — a return, never a second arrival.
        // One arrival and one departure a session: once every session is
        // out the card is done, and a tap does nothing but say so.
        $this->assertStringContainsString("return {session: sessions[sessions.length - 1], action: 'done'};", $html);
        $this->assertStringContainsString("if (step.action === 'done') return;", $html);
        $this->assertStringContainsString("'Clocked out for the day'", $html);
        $this->assertStringNotContainsString("'Tap: clock in again'", $html);
        $this->assertStringContainsString('returns: {', $html);

        // One empty-search line for every layout, under them — the cards
        // carried a second and a search that matched nothing said so twice.
        $this->assertSame(1, substr_count($html, 'No children match this search.'));
    }

    public function test_the_mode_is_remembered_for_the_viewer_and_never_trusted_to_be_there(): void
    {
        // A per-viewer convenience in browser storage, which can be missing or
        // refuse in a private window or on a kiosk — so every touch is guarded
        // and the cards are the answer when it is.
        $html = $this->actingAs($this->admin)->get(route('attendance.classic'))->assertOk()->getContent();

        $this->assertStringContainsString("try { localStorage.setItem('attendance.view', this.mode); } catch", $html);
        $this->assertStringContainsString("if (localStorage.getItem('attendance.view') === 'sheet') this.mode = 'sheet';", $html);
    }

    public function test_a_search_can_be_cleared_in_one_press(): void
    {
        // The way out of a search, beside the box, only while there is
        // something to clear; it hands focus back so the next name can be typed.
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)->get(route('attendance.classic'))->assertOk()->getContent();

        $this->assertStringContainsString('x-show="search" x-cloak @click="search = \'\'; $refs.sheetSearch.focus()"', $html);
        $this->assertStringContainsString('aria-label="Clear search">×</button>', $html);
        $this->assertStringContainsString('x-ref="sheetSearch"', $html);

        // A bare ×, no disc behind it; and Escape clears the box as well.
        $this->assertStringNotContainsString('rounded-full text-slate-400 transition hover:bg-slate-100', $html);
        $this->assertStringContainsString('x-ref="sheetSearch" x-model="search" @keydown.escape="search = \'\'"', $html);
    }

    public function test_teacher_attendance_offers_the_months_export(): void
    {
        /*
         * The cards are the door's reading of the room; the month workbook —
         * the paper sheet, a sheet a room — is what the door hands to the
         * office. So Teacher attendance carries the export, for the month the
         * week on screen falls in, beside Print.
         */
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic', ['date' => '2026-07-15']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('x-show="mode === \'avatar\'" x-cloak', $html);
        // Blade escapes the & between the two query parameters, so the
        // address is asserted the way the page prints it.
        $this->assertMatchesRegularExpression('/href="'.preg_quote(e(route('attendance.month-sheet.export', ['month' => 7, 'year' => 2026])), '/').'&amp;t=\d+"/', $html);
        $this->assertStringContainsString('title="July 2026 as the paper sheet', $html);
        $this->assertStringContainsString('>Export</a>', $html);
    }

    public function test_the_sheet_opens_in_lan_order(): void
    {
        // The same order as the roll, because it is the same children read
        // by the same people — and the LAN is what somebody arrives holding.
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->assertSee("sortBy: 'lan'", false);
    }

    public function test_pagination_and_the_sort_and_show_dropdowns_are_gone(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        foreach (['pagedChildren', 'pageNumbers', 'prevPage', 'nextPage', 'pageSize', '>Previous<', '>Next<'] as $removed) {
            $this->assertStringNotContainsString($removed, $html);
        }

        // Every matching child renders, not a page of them.
        $this->assertStringContainsString('x-for="child in filteredChildren"', $html);
    }

    public function test_the_header_shows_counts_as_inline_chips(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');
        $this->makeChild('Turing', 'Alan', 'School Age');

        $response = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk();

        $response->assertSee('enrolled');
        $response->assertSee('in');
        $response->assertSee('not in');
        $response->assertDontSee('Present today');       // the old stat card
        $response->assertDontSee('DAYCARE MANAGEMENT');  // the old eyebrow
    }

    /**
     * The first column names the child the way the office does.
     *
     * It used to count rows, which answers nothing: the number changed when the
     * sort flipped or a room was filtered, so it was never the same child twice.
     */
    public function test_the_first_column_is_the_lan_not_a_row_number(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        // A pressable heading now, so the text sits inside a button.
        $this->assertStringContainsString('<span>LAN</span>', $html);
        $this->assertStringContainsString("x-text=\"child.lan || '—'\"", $html);
        // The rows are handed to Alpine as JSON, so the LAN has to be in them
        // as well as named in the markup that draws the column.
        $this->assertSame(1, preg_match("/childrenData: JSON\.parse\('(.*?)'\)/", $html, $rows));
        $this->assertSame(
            '1001',
            json_decode(json_decode('"'.$rows[1].'"'), associative: true)[0]['lan'],
            'the LAN never reached the browser'
        );

        // Nothing left counting rows, in either layout.
        $this->assertStringNotContainsString('index + 1', $html);

        // And a number on the sheet can be typed into the box beside it.
        $this->assertStringContainsString("child.lan ?? ''", $html);
        $this->assertStringContainsString('Search name or LAN', $html);
    }

    /**
     * LAN, the child, then what the week is staffed and billed against, then
     * the days.
     *
     * The room is a column and only a column: read down it groups the sheet,
     * and a child sitting in a room nobody else on screen is in stands out.
     */
    public function test_the_sheet_carries_the_facts_a_week_is_staffed_against(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->assertSeeInOrder(['<span>LAN</span>', '>Student<', '>Classroom</th>', '>Hours</th>'], escape: false);

        $html = $this->actingAs($this->admin)->get(route('attendance.classic'))->assertOk()->getContent();

        // On the sheet the room is its column and nothing else. The page also
        // carries the checklist, which has a room control of its own for
        // setting it — a different view, and not a second copy of this one.
        $this->assertStringNotContainsString('att-room', $html);
        $this->assertStringContainsString('att-th att-meta att-w-room', $html);

        // Age and date of birth ride under the name, not in columns of their
        // own: those two columns were what pushed Friday off a laptop.
        // (The checklist further down the page keeps its own DOB and Age.)
        $this->assertStringNotContainsString('att-w-dob', $html);
        $this->assertStringNotContainsString('att-w-age', $html);
        $this->assertStringContainsString('class="att-sub truncate"', $html);
        $this->assertStringContainsString('min-w-[63rem]', $html);
    }

    public function test_the_week_grid_is_replaced_by_cards_on_small_screens(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        // Which layout exists, not merely which one is visible. Hidden with a
        // class, both were built on every load — the whole roll five days wide,
        // twice — and the page sat empty while Alpine worked through the one
        // nobody would see. Each is gated on the breakpoint instead.
        // And, since avatar mode arrived, on the mode as well: the cards are a
        // third layout, and the two sheet layouts are built only when they
        // are the one being read.
        $this->assertStringContainsString('x-if="! isPhone && mode === \'sheet\'"', $html);
        $this->assertStringContainsString('x-if="isPhone && mode === \'sheet\'"', $html);
        $this->assertStringNotContainsString('hidden overflow-x-auto md:block', $html);

        // All three layouts — the desktop sheet, the phone list and the avatar
        // cards — loop the same filtered children, so the room chips and the
        // search box narrow every one of them alike.
        $this->assertSame(3, substr_count($html, 'child in filteredChildren"'));
        // The desktop grid has a sortable heading per column, and the phone
        // list the same two as buttons (QA, 15 Dec 2026: it had only one that
        // turned the current order round, so a phone could not sort by name).
        // The cards sort themselves — whoever is in, to the top — with no button.
        $this->assertSame(2, substr_count($html, "toggleSort('lan')"));
        $this->assertSame(2, substr_count($html, "toggleSort('name')"));
        $this->assertSame(0, substr_count($html, 'toggleSort(sortBy)'));
    }

    public function test_both_layouts_render_the_same_sign_in_controls(): void
    {
        $this->makeChild('Turing', 'Alan', 'School Age');
        $date = today()->startOfWeek()->toDateString();

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        // One box per weekday per layout; the session comes from the child's own
        // list at runtime rather than being hardcoded per room.
        // Counted on the box rather than on a click handler: the taps are
        // caught once on the table now, so the box is what there are ten of.
        $this->assertSame(10, substr_count($html, "cellAttrs(child, '"));
        $this->assertSame(2, substr_count($html, "cellAttrs(child, '".$date."', session)"));
        $this->assertStringContainsString('x-for="session in child.sessions"', $html);

        // And a tap on any of them still reaches the same place.
        $this->assertStringContainsString('this.tapCell(Number(childId), date, session);', $html);
    }

    public function test_the_toolbar_stacks_on_narrow_screens(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        // The toolbar wraps onto more lines rather than overflowing.
        $this->assertStringContainsString('flex flex-wrap items-center gap-x-3 gap-y-2', $html);
        // Room pills scroll sideways rather than stacking rows.
        $this->assertStringContainsString('overflow-x-auto px-1 pb-0.5 sm:mx-0 sm:flex-wrap', $html);
        // The search box is dropped below sm: on a phone the sheet is scrolled
        // rather than searched, and the box would take the whole line.
        $label = substr($html, 0, strpos($html, 'Search name or LAN'));
        $label = substr($label, strrpos($label, '<label'));
        $this->assertStringContainsString('hidden', $label);
        $this->assertStringContainsString('sm:block', $label);

        // And it is the control that gives width back, so the buttons beside
        // it keep theirs and the row stays on one line for longer.
        $this->assertStringContainsString('min-w-0', $label);
        $this->assertStringContainsString('flex-1', $label);
        // The overflow menu is off the line altogether now (28 Oct 2026).
        $this->assertStringNotContainsString('aria-label="More"', $html);
    }

    public function test_each_child_carries_the_sessions_their_room_uses(): void
    {
        $this->makeChild('Turing', 'Alan', 'School Age');
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        // School Age splits into halves, everyone else is one full-day stamp.
        // Blade's @js() ships the roster as JSON.parse('...') with " for quotes.
        $q = chr(92)."u0022";
        $this->assertStringContainsString("School Age{$q},{$q}sessions{$q}:[{$q}AM{$q},{$q}PM{$q}]", $html);
        $this->assertStringContainsString("Toddler{$q},{$q}sessions{$q}:[{$q}FULL{$q}]", $html);
    }

    /**
     * Each room chip reads "in out of enrolled".
     *
     * "Infant 3/6" answers what the morning is actually asking — who is still
     * to come — for every room at once. Before, the chip carried the roll and
     * the arrivals were only readable one room at a time, by filtering to it
     * and looking at the line beside the filters.
     *
     * Both halves are counted off the attendance the sheet below is drawn from,
     * so a chip cannot drift from the grid under it: a sign-in updates the chip
     * by updating the sheet, with nothing kept in step by hand.
     */
    public function test_each_room_chip_counts_who_is_in_against_who_is_enrolled(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString("roomIn('Toddler') + '/' + roomCount('Toddler')", $html);

        // The whole centre reads the same way, or the row is two formats side
        // by side — a bare number beside a pair of them reads as a third thing.
        $this->assertStringContainsString("centreIn + '/'", $html);

        // Off the same attendance as the grid, for the same day the counts line
        // uses, rather than a running total of its own. Today that is who is
        // here now (isHere, the dashboard's rule); another day, who arrived.
        $this->assertMatchesRegularExpression(
            '/roomIn\(room\) \{\s*return this\.childrenData\.filter\(child => child\.classroom === room && this\.chipCounts\(child\)\)/',
            $html
        );
        $this->assertStringContainsString('return this.countingToday ? this.isHere(child) : this.hasAnyAttendanceForDate(child.id, this.countDate);', $html);
    }

    /**
     * The dates open a month that picks weeks, not days.
     *
     * The control it replaced was a date box: it asked for a day, and then the
     * page threw six sevenths of the answer away, because a sheet that runs
     * Monday to Friday is addressed by its Monday. The month says what it means
     * instead — every cell resolves to the Monday of its row, so hovering lights
     * seven at once and the footer names the week before the press is made.
     */
    public function test_the_dates_open_a_month_that_picks_whole_weeks(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        // The trigger is the dates themselves, not a control beside them.
        $this->assertStringContainsString('x-data="weekPicker()"', $html);
        $this->assertStringContainsString('aria-label="Pick a week"', $html);

        // A row at a time: the cell is lit by its Monday, which every cell in a
        // Sunday-to-Saturday row shares.
        $this->assertStringContainsString("cell.monday === (this.hover || this.current)", $html);
        $this->assertStringContainsString("@mouseenter=\"hover = cell.monday\"", $html);
        $this->assertStringContainsString("'Week of ' + label(hover || current)", $html);
        $this->assertStringContainsString('Jump to this week', $html);

        // Teleported, because the toolbar is a glass card and a backdrop-blur
        // clips what hangs out of it.
        $this->assertMatchesRegularExpression('/x-teleport="body">\s*<div x-show="open"/', $html);

        // And the day box it replaced is gone, not merely hidden.
        $this->assertStringNotContainsString('id="attendance-date"', $html);
    }

    /**
     * A cleared date box arrives as null, which used to fail "required"
     * validation.
     *
     * It was read off the date input echoing the value back; that control is
     * gone, so it is read off where the page landed instead — on the current
     * week, which is what falling back to today means.
     */
    public function test_a_blank_date_falls_back_to_today(): void
    {
        $this->makeChild('Lovelace', 'Ada', 'Toddler');

        $this->actingAs($this->admin)
            ->get(route('attendance.classic', ['date' => '']))
            ->assertOk()
            ->assertSee('aria-current="date"', false);
    }
    public function test_an_unparsable_date_is_rejected(): void
    {
        $this->actingAs($this->admin)
            ->get(route('attendance.classic', ['date' => 'not-a-date']))
            ->assertSessionHasErrors('date');
    }

    public function test_signing_in_records_the_session(): void
    {
        $child = $this->makeChild('Turing', 'Alan', 'School Age');

        $this->actingAs($this->admin)
            ->postJson(route('attendance.signin'), [
                'child_id' => $child->id,
                'attendance_date' => today()->toDateString(),
                'session' => 'AM',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'session' => 'AM']);

        $this->assertDatabaseHas('attendances', [
            'child_id' => $child->id,
            'session' => 'AM',
        ]);
    }

    public function test_am_and_pm_are_separate_stamps_but_signing_in_twice_is_idempotent(): void
    {
        $child = $this->makeChild('Turing', 'Alan', 'School Age');
        $payload = ['child_id' => $child->id, 'attendance_date' => today()->toDateString()];

        $this->actingAs($this->admin)->postJson(route('attendance.signin'), $payload + ['session' => 'AM'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('attendance.signin'), $payload + ['session' => 'PM'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('attendance.signin'), $payload + ['session' => 'AM'])->assertOk();

        $this->assertSame(2, Attendance::where('child_id', $child->id)->count());
    }

    /**
     * The sheet never offers a tap it would have to explain away afterwards.
     *
     * Today always; a day already gone only once Edit is on, and only for
     * somebody who may correct one; tomorrow never.
     */
    public function test_the_sheet_only_offers_the_days_it_can_take(): void
    {
        $this->makeChild('Turing', 'Alan', 'Toddler');

        $html = $this->actingAs($this->admin)
            ->get(route('attendance.classic'))
            ->assertOk()
            ->getContent();

        // canTap: signing in today, or in Edit setting the plan for any day.
        $this->assertStringContainsString("! canTap('", $html);
        $this->assertStringContainsString('if (date === this.today) return true;', $html);
        $this->assertStringContainsString('return this.editing && this.canAmend && date < this.today;', $html);

        // On for whoever may correct the register, with no switch to throw
        // (HANDOFF §7.1, 28 Oct 2026). Tomorrow is still never a time.
        $this->assertStringContainsString('editing: true,', $html);
    }

    /**
     * The rule is the record's, not the page's.
     *
     * A hand-made post gets the same answer the sheet would have given, and the
     * two things that stay refused are refused here rather than in the markup.
     */
    public function test_the_server_draws_the_boundary_the_sheet_only_shows(): void
    {
        // Mid-week, so "yesterday" and "tomorrow" are both inside it.
        $this->travelTo(Carbon::parse('2026-09-16 09:00:00'));
        $child = $this->makeChild('Turing', 'Alan', 'Toddler');

        // Yesterday, inside this week: a correction, and allowed.
        $this->actingAs($this->admin)
            ->postJson(route('attendance.signin'), [
                'child_id' => $child->id,
                'attendance_date' => '2026-09-15',
                'session' => 'FULL',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        // Tomorrow: an arrival that has not happened is a guess, not a record.
        $message = $this->actingAs($this->admin)
            ->postJson(route('attendance.signin'), [
                'child_id' => $child->id,
                'attendance_date' => '2026-09-17',
                'session' => 'FULL',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attendance_date')
            ->json('errors.attendance_date.0');

        // Named dates: the sheet shows a whole week at once, and "today" alone
        // does not say which column was meant.
        $this->assertStringContainsString('Thursday, Sep 17', $message);
        $this->assertStringContainsString('has not happened yet', $message);

        // Last week is open too: a missing day is usually noticed when the
        // month is being reconciled, which is weeks after the fact. The frozen
        // week still locks its *plan* — this is its record.
        $this->actingAs($this->admin)
            ->postJson(route('attendance.signin'), [
                'child_id' => $child->id,
                'attendance_date' => '2026-09-11',
                'session' => 'FULL',
            ])
            ->assertOk();

        $this->assertSame(2, Attendance::count());
    }

    private function makeChild(string $last, string $first, string $room): Child
    {
        return Child::create([
            'lan' => (string) (1000 + Child::count() + 1),
            'status' => 'Active',
            'first_name' => $first,
            'last_name' => $last,
            'dob' => $this->dobForRoom($room),
        ]);
    }
}
