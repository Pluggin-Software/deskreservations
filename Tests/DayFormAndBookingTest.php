<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries_modules\Google\GoogleAPI;
use estuaries\User;
use estuaries\UsersExternal;
use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\Paths;

//A default argument on UserRegistry, which the User stub needs resolved.
//Defined in loaders.php, which no unit test boots.
if (!defined('DEFAULT_HOMEPAGE')) {
    define('DEFAULT_HOMEPAGE', '/');
}

/**
 * The week table and a click on a desk (1.10.2; the table 1.11.0).
 *
 * Pins what the day's bookings are read from, what a desk label prints, and
 * what a click says when the Google calendar will not cooperate — which used
 * to be nothing at all: a refused insert threw out of the AJAX request, and a
 * refused cancel said "Reservation Removed" and left the booking standing.
 *
 * Google is a mock throughout. Nothing here can reach the real calendar.
 */
#[AllowMockObjectsWithoutExpectations]
final class DayFormAndBookingTest extends TestCase
{
    private const DATE = '2030-01-07';

    private FakeDB $db;
    private GoogleAPI&MockObject $google;

    /** The desk the tests click, and one other. */
    private array $desks = [
        ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0],
        ['DeskReservations_desks_id' => 2, 'room_number' => '0101', 'desk_number' => 'B', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0],
    ];

    /** What the day panel's bookings query answers. */
    private array $day_bookings = [];

    /** What get_reservation() answers for this person today, before any click. */
    private array $held = [];

    /** Whether the desk is already held by someone when booking_refusal() looks. */
    private bool $taken = false;

    /** Whether the office is closed that day. */
    private bool $holiday = false;

    /** The assigned desk of the person being booked for, if any. */
    private array $own_desk = [];

    /** Whether claim_desk()'s INSERT IGNORE went in, i.e. its token reads back. */
    private bool $claim_wins = true;

    /** Dates the office is closed, as day_of_week_array_generator() reads them. */
    private array $closed = [];

    /** What upcoming_bookings()' query answers. */
    private array $upcoming = [];

    /* ------------------------------------------------------------ day panel */

    public function testTheDayIsReadWithoutTheCrossJoinAndSkipsOwnerlessRows(): void
    {
        $this->week(['user_id' => 28]);

        $sql = $this->queryContaining('FROM DeskReservations dr');

        $this->assertStringNotContainsString('users usr', $sql, 'the three-table join is back');
        $this->assertDoesNotMatchRegularExpression('/\busers_external\b(?!_)/', $sql, 'the guest table is joined again');
        $this->assertMatchesRegularExpression('/dr\.user_id > 0 OR dr\.users_external_id > 0 OR dr\.submitter_user_id > 0/', $sql, 'rows that belong to nobody must stay hidden');
        $this->assertStringContainsString('ORDER BY dr.DeskReservations_id', $sql);
    }

    public function testADoubleBookedDeskShowsWhoeverBookedItFirst(): void
    {
        $this->day_bookings = [
            ['DeskReservations_desks_id' => 1, 'user_id' => 30, 'users_external_id' => null],
            ['DeskReservations_desks_id' => 1, 'user_id' => 181, 'users_external_id' => null],
        ];

        $out = $this->week(['user_id' => 28]);

        $this->assertStringContainsString('Booked by User 30', $this->spoken($out));
        $this->assertStringNotContainsString('User 181', $out);
    }

    public function testADeskNoteIsEscapedAndTiedToItsDesk(): void
    {
        $this->desks[0]['comments'] = "Alex's desk <b>by the window</b>";

        $out = $this->week(['user_id' => 28]);

        $this->assertStringContainsString('<dd id="es_dr_note_1">Alex&#039;s desk &lt;b&gt;by the window&lt;/b&gt;</dd>', $out);
        $this->assertSame(5, substr_count($out, 'aria-describedby="es_dr_note_1"'), "each of the desk's five days");
        $this->assertStringNotContainsString('<details', explode('</table>', $out)[0], 'no control inside the grid but the desks');
    }

    /* -------------------------------------------------------------- booking */

    public function testABookingClaimsTheDeskThenRecordsItsEvent(): void
    {
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString('Reservation Saved', $out);

        $insert = $this->calls('insert');
        $this->assertCount(1, $insert);
        $this->assertStringContainsString('INSERT IGNORE', $insert[0]['query'], 'a plain INSERT shows the loser a red database error');
        $this->assertStringStartsWith('claim:', $insert[0]['params']['token']);

        $update = $this->calls('update');
        $this->assertCount(1, $update);
        $this->assertSame(['google_calendar_id' => 'ev-new', 'id' => 101], $update[0]['params']);
    }

    /**
     * The race the polling could never close: both screens showed the desk
     * free, both clicked, the database kept the other claim. The loser gets no
     * calendar event and keeps whatever they had.
     */
    public function testALostClaimMakesNoEventAndKeepsTheOldBooking(): void
    {
        $this->held = [$this->booking(id: 900, desk: 2, event: 'ev-old')];
        $this->claim_wins = false;
        $module = $this->module();
        $this->google->expects($this->never())->method('set_event');
        $this->google->expects($this->never())->method('delete_calendar_event');

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString('Someone else booked that desk a moment ago', $out);
        $this->assertSame([], $this->calls('delete'));
    }

    public function testACalendarThatThrowsGivesTheDeskBack(): void
    {
        $module = $this->module();
        $this->google->method('set_event')->willThrowException(new \RuntimeException('token expired'));

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString('Reservation Failed', $out);
        $this->assertSame([], $this->calls('update'));
        $this->assertSame([['id' => 101]], array_column($this->calls('delete'), 'params'), 'the claimed row is released');
    }

    /**
     * Moving desks: the new one is claimed first, so a failure to release the
     * old one is undone rather than leaving two desks held.
     */
    public function testAMoveWhoseOldBookingCannotBeReleasedUndoesTheNewOne(): void
    {
        $this->held = [$this->booking(id: 900, desk: 2, event: 'ev-old')];
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');
        $this->google->method('delete_calendar_event')->willReturn(false);

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString('Nothing Changed', $out);
        $this->assertSame([['id' => 101]], array_column($this->calls('delete'), 'params'), 'only the new claim is removed; #900 stands');
    }

    public function testAMoveReleasesTheOldBooking(): void
    {
        $this->held = [$this->booking(id: 900, desk: 2, event: 'ev-old')];
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');
        $this->google->method('delete_calendar_event')->willReturn(true);

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString('Reservation Saved', $out);
        $this->assertSame([['id2delete' => 900]], array_column($this->calls('delete'), 'params'));
    }

    public function testTheOtherDeskOfAWholeOfficeIsKept(): void
    {
        $this->desks[0]['can_reserve_whole_office'] = 1;
        $this->desks[1]['can_reserve_whole_office'] = 1;
        $this->held = [$this->booking(id: 900, desk: 2, event: 'ev-old')];
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString('Reservation Saved', $out);
        $this->assertSame([], $this->calls('delete'));
    }

    /* ------------------------------------------------------------- refusals */

    /**
     * Each of these is a desk the page draws greyed out. A refusal changes
     * nothing: no claim, no event, no booking released.
     *
     * @return array<string, array{\Closure, string}>
     */
    public static function refusals(): array
    {
        return [
            'already taken'      => [fn (self $t) => $t->taken = true, 'Someone else booked that desk a moment ago'],
            'a holiday'          => [fn (self $t) => $t->holiday = true, 'The office is closed that day'],
            'a removed desk'     => [fn (self $t) => $t->desks[0]['deleted'] = 1, 'no longer in use'],
            "someone's desk"     => [fn (self $t) => $t->desks[0]['user_id'] = 9, 'assigned to someone else'],
            'they have their own' => [fn (self $t) => $t->own_desk = [['DeskReservations_desks_id' => 17]], 'They have an assigned desk'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testARefusedBookingChangesNothing(\Closure $arrange, string $says): void
    {
        $arrange($this);
        $this->held = [$this->booking(id: 900, desk: 2, event: 'ev-old')];
        $module = $this->module();
        $this->google->expects($this->never())->method('set_event');
        $this->google->expects($this->never())->method('delete_calendar_event');

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString($says, $out);
        $this->assertSame([], $this->calls('insert'));
        $this->assertSame([], $this->calls('delete'));
    }

    public function testTheOwnerMayBookTheirAssignedDesk(): void
    {
        $this->desks[0]['user_id'] = 28;
        $this->own_desk = [['DeskReservations_desks_id' => 1]];
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');

        $this->assertStringContainsString('Reservation Saved', $module->add_room_reservation([], $this->click(1, add: true)));
    }

    public function testAPastDayCannotBeBookedOrCancelled(): void
    {
        $this->held = [$this->booking(id: 900, desk: 1, event: 'ev-old')];

        foreach ([true, false] as $add) {
            $module = $this->module();
            $this->google->expects($this->never())->method('set_event');
            $this->google->expects($this->never())->method('delete_calendar_event');

            $out = $module->add_room_reservation([], ['date' => '2020-01-06'] + $this->click(1, add: $add));

            $this->assertStringContainsString('That day has passed', $out);
            $this->assertSame([], $this->calls('insert'));
            $this->assertSame([], $this->calls('delete'));
        }
    }

    public function testADeskAlreadyTheirsIsLeftAlone(): void
    {
        $this->held = [$this->booking(id: 900, desk: 1, event: 'ev-old')];
        $module = $this->module();
        $this->google->expects($this->never())->method('set_event');
        $this->google->expects($this->never())->method('delete_calendar_event');

        $out = $module->add_room_reservation([], $this->click(1, add: true));

        $this->assertStringContainsString('already booked for them', $out);
        $this->assertSame([], $this->calls('delete'));
    }

    /* ----------------------------------------------------------- cancelling */

    public function testACancelTheCalendarRefusesSaysSoAndKeepsTheRow(): void
    {
        $this->held = [$this->booking(id: 900, desk: 1, event: 'ev-old')];
        $module = $this->module();
        $this->google->method('delete_calendar_event')->willReturn(false);

        $out = $module->add_room_reservation([], $this->click(1, add: false));

        $this->assertStringContainsString('Reservation Not Removed', $out);
        $this->assertStringNotContainsString('Reservation Removed', $out);
        $this->assertSame([], $this->calls('delete'));
    }

    public function testACalendarThatThrowsOnCancelIsAFailureNotACrash(): void
    {
        $this->held = [$this->booking(id: 900, desk: 1, event: 'ev-old')];
        $module = $this->module();
        $this->google->method('delete_calendar_event')->willThrowException(new \RuntimeException('token expired'));

        $out = $module->add_room_reservation([], $this->click(1, add: false));

        $this->assertStringContainsString('Reservation Not Removed', $out);
        $this->assertSame([], $this->calls('delete'));
    }

    /** 164 bookings from 2021-24 carry no event id; there is nothing to wait for. */
    public function testABookingWithNoEventIdCanStillBeCancelled(): void
    {
        $this->held = [$this->booking(id: 900, desk: 1, event: '')];
        $module = $this->module();
        $this->google->expects($this->never())->method('delete_calendar_event');

        $out = $module->add_room_reservation([], $this->click(1, add: false));

        $this->assertStringContainsString('Reservation Removed', $out);
        $this->assertCount(1, $this->calls('delete'));
    }

    /** A request that died between claim and event leaves a token, not an event. */
    public function testABookingLeftHoldingAClaimTokenCanBeCancelled(): void
    {
        $this->held = [$this->booking(id: 900, desk: 1, event: 'claim:0123456789abcdef')];
        $module = $this->module();
        $this->google->expects($this->never())->method('delete_calendar_event');

        $this->assertStringContainsString('Reservation Removed', $module->add_room_reservation([], $this->click(1, add: false)));
    }

    /* ------------------------------------------------- nobody picked (1.10.3) */

    /**
     * A cleared "Who is this reservation for?" posts user_id ''. It used to be
     * saved as user_id 0, a desk held by nobody; it is the booker's now.
     */
    public function testABookingWithNobodyPickedIsTheBookersOwn(): void
    {
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');

        $module->add_room_reservation([], ['user_id' => ''] + $this->click(1, add: true));

        $this->assertSame(28, $this->calls('insert')[0]['params']['user_id']);
    }

    public function testAGuestBookingIsNotGivenToTheBooker(): void
    {
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');

        $module->add_room_reservation([], [
            'user_id'          => '',
            'user_other_email' => 'guest@example.org',
            'user_other_name'  => 'A Guest',
        ] + $this->click(1, add: true));

        $params = $this->calls('insert')[0]['params'];
        $this->assertNull($params['user_id']);
        $this->assertSame(5, $params['users_external_id']);
    }

    /** The week reads it the same way, so the booker sees the desk as theirs. */
    public function testTheWeekWithNobodyPickedIsReadAsTheBookers(): void
    {
        $this->day_bookings = [['DeskReservations_desks_id' => 1, 'user_id' => 28, 'users_external_id' => null]];

        $week = json_decode($this->module()->get_week_ajax([], ['week_start' => strtotime(self::DATE), 'user_id' => '']), true);

        $this->assertSame('mine', $this->states($week['table'])[1], 'the desk should show as theirs');
    }

    /**
     * The backfill is a keyed statement, so the table is backed up before it
     * runs, and it touches only rows that have a submitter and no guest.
     */
    public function testTheBackfillIsBackedUpAndLeavesGuestsAndNobodyAlone(): void
    {
        $updates = (static function (): array {
            require Paths::module('DeskReservations') . '/updates.php';
            return $updates;
        })();

        $this->assertArrayHasKey('DeskReservations', $updates['1.10.3'], 'keyed on the table, so it is backed up first');
        $sql = $updates['1.10.3']['DeskReservations'];

        $this->assertStringContainsString('SET user_id = submitter_user_id', $sql);
        $this->assertStringContainsString('user_id = 0', $sql);
        $this->assertStringContainsString('users_external_id IS NULL', $sql);
        $this->assertStringContainsString('submitter_user_id > 0', $sql);
    }

    /**
     * Core::version_asset() appends ?v={mtime} and skips any path already
     * carrying a query string, so a ?new=rand() here meant both files were
     * downloaded again on every page load.
     */
    public function testAssetsAreDeclaredBareSoCoreCanVersionThem(): void
    {
        $config = (static function (): array {
            require Paths::module('DeskReservations') . '/config.php';
            return $config;
        })();

        foreach (array_merge($config['css'], $config['js']) as $asset) {
            $this->assertStringNotContainsString('?', $asset);
        }
    }

    /* ------------------------------------------------- the week refresh (1.10.5) */

    public function testTheWeekComesBackAsOneTable(): void
    {
        $week = json_decode($this->module()->get_week_ajax([], ['week_start' => strtotime(self::DATE), 'user_id' => 28]), true);

        $this->assertSame(1, substr_count($week['table'], '<table'));
        foreach (['2030-01-07', '2030-01-08', '2030-01-09', '2030-01-10', '2030-01-11'] as $date) {
            $this->assertCount(2, $this->buttons($week['table'], $date), "both desks on {$date}");
        }
        $this->assertSame([], $this->buttons($week['table'], '2030-01-12'), 'no weekend');
    }

    /** One bookings query for the whole week, not one per day. */
    public function testTheWeekIsReadInOneBookingsQuery(): void
    {
        $this->week(['user_id' => 28]);

        $reads = array_filter($this->db->calls, fn ($c) => str_contains($c['query'], 'FROM DeskReservations dr'));
        $this->assertCount(1, $reads);
        $this->assertSame(['from' => '2030-01-07', 'to' => '2030-01-11'], array_values($reads)[0]['params']);
    }

    /** A week_start that is not a time draws this week rather than 1970. */
    public function testAWeekStartThatIsNotATimeDrawsThisWeek(): void
    {
        $week = json_decode($this->module()->get_week_ajax([], ['week_start' => 'soon', 'user_id' => 28]), true);

        preg_match_all('/data-date="([\d-]+)"/', $week['table'], $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $date) {
            //within a week of now; not naming a date keeps this true on any day
            $this->assertLessThan(8 * 86400, abs(strtotime($date) - time()), $date);
        }
    }

    /**
     * The polling lives in javascript.js and nowhere else. Inline scripts in
     * the week template were run twice (jQuery on insert, then eval()), which
     * is how every day came to be fetched on two timers.
     */
    public function testThePageHasOneRefreshAndItRespectsVisibility(): void
    {
        $dir = Paths::module('DeskReservations') . '/assets';

        foreach (glob($dir . '/templates/*.twig') as $twig) {
            $this->assertDoesNotMatchRegularExpression('/<script\b/i', preg_replace('/\{#.*?#\}/s', '', file_get_contents($twig)), basename($twig));
        }

        $js = file_get_contents($dir . '/js/javascript.js');
        $this->assertDoesNotMatchRegularExpression('/\beval\s*\(\s*[\w$]/', $js, 'no eval() call');
        $this->assertStringNotContainsString("'get_day_form_ajax'", $js);
        $this->assertStringContainsString('visibilitychange', $js);
        $this->assertMatchesRegularExpression('/REFRESH_MS:\s*30000/', $js);
        $this->assertMatchesRegularExpression('/global:\s*false/', $js, 'a background refresh must not fire page-wide ajax hooks');
    }

    /* --------------------------------------------- desk states and markup (1.10.6) */

    /** The week containing $date, as week_table() draws it. */
    private function week(array $post, string $date = self::DATE, ?DeskReservations $module = null): string
    {
        $module ??= $this->module();

        return $module->week_table($module->week_days(strtotime($date)), $post);
    }

    /**
     * What a screen reader is given for each desk button: its text with
     * anything aria-hidden left out, one button per line.
     */
    private function spoken(string $html): string
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        $xp = new \DOMXPath($doc);

        foreach (iterator_to_array($xp->query('//*[@aria-hidden="true"]')) as $hidden) {
            $hidden->parentNode->removeChild($hidden);
        }

        $lines = [];
        foreach ($xp->query('//button[contains(@class, "es_dr_desk")]') as $button) {
            $lines[] = trim(preg_replace('/\s+/', ' ', $button->textContent));
        }

        return implode("\n", $lines);
    }

    /** The state of each desk on one day, keyed by desk id, read from its class. */
    private function states(string $html, string $date = self::DATE): array
    {
        preg_match_all('/class="es_dr_desk es_dr_([\w-]+)"\s+data-desk-id="(\d+)"\s+data-date="' . $date . '"/', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $state, $id]) {
            $out[(int) $id] = $state;
        }
        return $out;
    }

    /** @return array<int,string> each desk's <button> markup on one day, keyed by desk id */
    private function buttons(string $html, string $date = self::DATE): array
    {
        preg_match_all('/<button\b(?:(?!<\/button>).)*data-desk-id="(\d+)"\s+data-date="' . $date . '"(?:(?!<\/button>).)*<\/button>/s', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [$button, $id]) {
            $out[(int) $id] = $button;
        }
        return $out;
    }

    /**
     * Every state is its own class AND its own words, so it never rests on
     * color alone.
     */
    public function testEachDeskStateIsNamedInWords(): void
    {
        $this->desks[] = ['DeskReservations_desks_id' => 3, 'room_number' => '0102', 'desk_number' => 'A', 'user_id' => 9, 'comments' => '',
            'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 1, 'has_desktop_computer' => 0, 'deleted' => 0];
        $this->desks[] = ['DeskReservations_desks_id' => 4, 'room_number' => '0105', 'desk_number' => 'A', 'user_id' => 20, 'comments' => '',
            'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 1, 'has_desktop_computer' => 0, 'deleted' => 0];
        $this->day_bookings = [
            ['DeskReservations_desks_id' => 1, 'user_id' => 28, 'users_external_id' => null, 'submitter_user_id' => 28],
            ['DeskReservations_desks_id' => 2, 'user_id' => 30, 'users_external_id' => null, 'submitter_user_id' => 30],
            ['DeskReservations_desks_id' => 4, 'user_id' => 20, 'users_external_id' => null, 'submitter_user_id' => 20],
        ];

        $out = $this->week(['user_id' => 28]);

        $this->assertSame([1 => 'mine', 2 => 'taken', 3 => 'assigned', 4 => 'assigned-in'], $this->states($out));
        $text = $this->spoken($out);
        $this->assertStringContainsString('Monday, January 7, 0101-A: Booked for User 28. Select to cancel.', $text);
        $this->assertStringContainsString('Monday, January 7, 0101-B: Booked by User 30.', $text);
        $this->assertStringContainsString('Monday, January 7, 0102-A: Assigned to User 9, Not in.', $text);
        $this->assertStringContainsString('Monday, January 7, 0105-A: User 20, In office.', $text);
    }

    public function testOnlyBookableDesksCanBePressed(): void
    {
        $this->day_bookings = [['DeskReservations_desks_id' => 2, 'user_id' => 30, 'users_external_id' => null, 'submitter_user_id' => 30]];

        $buttons = $this->buttons($this->week(['user_id' => 28]));

        $this->assertStringContainsString('type="button"', $buttons[1]);
        $this->assertStringNotContainsString('aria-disabled', $buttons[1], 'a free desk can be pressed');
        $this->assertStringContainsString('Select to book.', $buttons[1]);
        $this->assertStringContainsString('aria-disabled="true"', $buttons[2], 'a taken desk cannot');
        $this->assertDoesNotMatchRegularExpression('/\sdisabled[\s>]/', $buttons[2], 'aria-disabled, not disabled: the arrow keys must still reach it');
    }

    public function testAPastDayHasNothingToPress(): void
    {
        $this->day_bookings = [['DeskReservations_desks_id' => 1, 'user_id' => 28, 'users_external_id' => null, 'submitter_user_id' => 28, 'date' => '2020-01-06']];

        $buttons = $this->buttons($this->week(['user_id' => 28], '2020-01-06'), '2020-01-06');

        $this->assertNotEmpty($buttons);
        foreach ($buttons as $button) {
            $this->assertStringContainsString('aria-disabled="true"', $button);
            $this->assertStringNotContainsString('Select to', $button);
        }
    }

    public function testSomeoneWithAnAssignedDeskSeesOtherDesksAsUnavailable(): void
    {
        $this->desks[1]['user_id'] = 28;
        $this->own_desk = [['DeskReservations_desks_id' => 2]];

        $out = $this->week(['user_id' => 28]);

        $this->assertSame([1 => 'unavailable', 2 => 'free'], $this->states($out));
    }

    /**
     * Booking for a guest is not booking for yourself: the signed-in person's
     * assigned desk used to make every desk unavailable for their guest.
     */
    public function testAGuestIsNotHeldToTheBookersAssignedDesk(): void
    {
        $this->desks[1]['user_id'] = 28;
        $module = $this->module();

        $out = $this->week(['user_id' => '', 'user_other_email' => 'guest@example.org'], self::DATE, $module);

        $this->assertSame('free', $this->states($out)[1]);
        $this->assertSame([], array_filter($this->db->calls, fn ($c) => str_contains($c['query'], 'DRd.user_id=:user_id')),
            'no assigned-desk lookup for a guest');
    }

    /** A desk's features are said once, in its row header; the icons are hidden and spelled out. */
    public function testFeaturesAreSpelledOutForScreenReaders(): void
    {
        $this->desks[0]['standing_desk'] = 1;
        $this->desks[0]['number_of_monitors'] = 2;

        $out = $this->week(['user_id' => 28]);

        $this->assertStringContainsString('<span class="es_dr_sr">, standing desk, 2 monitors</span>', $out);
        $this->assertMatchesRegularExpression('/<span class="es_dr_features" aria-hidden="true">/', $out, 'the icons are hidden; the words beside them are read');
    }

    /**
     * The module's CSS styles the module. It used to set body line-height and
     * h1-h5 with !important, restyling the theme's header on this page.
     */
    public function testTheStylesheetTouchesOnlyTheModule(): void
    {
        $css = file_get_contents(Paths::module('DeskReservations') . '/assets/css/styles.css');
        $css = preg_replace('#/\*.*?\*/#s', '', $css);

        //a selector that STARTS with an element; ".es_dr_key h3" is scoped and fine
        $this->assertDoesNotMatchRegularExpression('/(^|[},])\s*(body|html|h[1-6])\b[^{]*\{/m', $css, 'a bare element selector restyles the theme');
        $this->assertSame(1, substr_count($css, '!important'), 'only .es_dr_sr may use !important');
    }

    /* --------------------------------------------------- the week table (1.11.0) */

    /**
     * A real table: column headers for the days, a row header per desk, and
     * role="grid" so the arrow keys move between cells.
     */
    public function testTheWeekIsAGridWithRowAndColumnHeaders(): void
    {
        $out = $this->week(['user_id' => 28]);

        $this->assertMatchesRegularExpression('/<table class="es_dr_table" role="grid" aria-labelledby="es_dr_weektitle"/', $out);
        $this->assertSame(6, preg_match_all('/<th scope="col"/', $out), 'Desk + five days');
        $this->assertSame(2, preg_match_all('/<th scope="row" class="es_dr_deskhead">/', $out), 'one per desk');
        $this->assertSame(1, preg_match_all('/<th scope="row" class="es_dr_deskhead es_dr_offhead">/', $out), 'and the Off-Site row');
    }

    /** One tab stop for the whole table; the arrow keys do the rest. */
    public function testTheTableHasExactlyOneTabStop(): void
    {
        $this->day_bookings = [['DeskReservations_desks_id' => 1, 'user_id' => 30, 'users_external_id' => null]];

        $out = $this->week(['user_id' => 28]);

        $this->assertSame(1, substr_count($out, 'tabindex="0"'));
        //reading row by row: desk 1 is taken on Monday, free on Tuesday
        $this->assertMatchesRegularExpression('/data-desk-id="1"\s+data-date="2030-01-08"\s+data-action="book"\s+tabindex="0"/', $out,
            'the first cell that can be pressed, not the taken one before it');
    }

    /** Label in name (WCAG 2.5.3): the word a cell shows is inside what it says. */
    public function testEveryCellSaysTheWordItShows(): void
    {
        $this->desks[] = ['DeskReservations_desks_id' => 3, 'room_number' => '0102', 'desk_number' => 'A', 'user_id' => 9, 'comments' => '',
            'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 1, 'has_desktop_computer' => 0, 'deleted' => 0];
        $this->day_bookings = [['DeskReservations_desks_id' => 2, 'user_id' => 30, 'users_external_id' => null]];

        $out = $this->week(['user_id' => 28]);

        preg_match_all('/<span class="es_dr_short">([^<]*)<\/span>/', $out, $shown);
        $spoken = explode("\n", $this->spoken($out));
        $this->assertCount(count($spoken), $shown[1]);
        foreach ($shown[1] as $i => $word) {
            $this->assertStringContainsString($word, $spoken[$i]);
        }
    }

    public function testAClosedDayIsAColumnWithNothingToPress(): void
    {
        $this->closed = ['2030-01-09'];

        $out = $this->week(['user_id' => 28]);

        $this->assertSame([], $this->buttons($out, '2030-01-09'));
        $this->assertSame(3, preg_match_all('/<td data-col="3" class="es_dr_cell es_dr_closed">Closed<\/td>/', $out), 'two desks and the Off-Site row');
        $this->assertStringContainsString('Office closed', $out);
    }

    /** A click answers JSON: what happened, and the week redrawn around it. */
    public function testAClickAnswersWithTheOutcomeAndTheWeek(): void
    {
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');

        $answer = json_decode($module->add_room_reservation([], $this->click(1, add: true)), true);

        $this->assertSame(['text' => 'Reservation Saved', 'type' => 'success'], $answer['message']);
        $this->assertSame(self::DATE, $answer['date']);
        $this->assertStringContainsString('<table class="es_dr_table"', $answer['table']);
        $this->assertStringContainsString('id="es_dr_result" tabindex="-1">Reservation Saved</p>', $answer['table'], 'shown, not only spoken');
    }

    /** The keyboard model lives in javascript.js: arrows, Home/End, one stop. */
    public function testTheGridIsDrivenByTheArrowKeys(): void
    {
        $js = file_get_contents(Paths::module('DeskReservations') . '/assets/js/javascript.js');

        foreach (["'ArrowRight'", "'ArrowLeft'", "'ArrowDown'", "'ArrowUp'", "'Home'", "'End'"] as $key) {
            $this->assertStringContainsString("case {$key}", $js);
        }
        $this->assertStringContainsString("aria-disabled", $js, 'an unbookable cell is reachable but does nothing');
        $this->assertStringContainsString("attr('tabindex', '-1')", $js);
    }

    /* ------------------------------------------- your bookings + widget (1.12.0) */

    private function upcomingRow(int $id, string $date, int $desk, ?int $user, ?int $guest = null): array
    {
        $d = $this->desks[$desk - 1];
        return ['DeskReservations_id' => $id, 'date' => $date, 'user_id' => $user, 'users_external_id' => $guest,
                'DeskReservations_desks_id' => $desk, 'room_number' => $d['room_number'], 'desk_number' => $d['desk_number']];
    }

    private function upcomingQuery(): array
    {
        $q = array_values(array_filter($this->db->calls, fn ($c) => str_contains($c['query'], 'JOIN DeskReservations_desks d ON')));
        $this->assertCount(1, $q);
        return $q[0];
    }

    public function testUpcomingIsTodayOnwardForThatPersonSoonestFirst(): void
    {
        $module = $this->module();
        $module->upcoming_bookings(['type' => 'internal', 'id' => 28]);

        $q = $this->upcomingQuery();
        $this->assertStringContainsString('dr.date >= :today', $q['query']);
        $this->assertStringContainsString('AND dr.user_id = :who', $q['query']);
        $this->assertStringContainsString('ORDER BY dr.date, d.room_number, d.desk_number', $q['query']);
        $this->assertStringContainsString('LIMIT 9', $q['query'], 'one more than the eight shown, to know there are more');
        $this->assertSame(['today' => date('Y-m-d'), 'who' => 28], $q['params']);
    }

    public function testTheWidgetAlsoCountsTheGuestsTheyBooked(): void
    {
        $module = $this->module();
        $module->upcoming_bookings(['type' => 'internal', 'id' => 28], true, 6);

        $q = $this->upcomingQuery();
        $this->assertStringContainsString('(dr.user_id = :who OR (dr.users_external_id > 0 AND dr.submitter_user_id = :booker))', $q['query']);
        $this->assertStringContainsString('LIMIT 7', $q['query']);
    }

    public function testAGuestsUpcomingAreTheirOwn(): void
    {
        $module = $this->module();
        $module->upcoming_bookings(['type' => 'external', 'id' => 5]);

        $this->assertStringContainsString('dr.users_external_id = :who', $this->upcomingQuery()['query']);
    }

    public function testNobodyHasNoUpcomingAndNoQuery(): void
    {
        $module = $this->module();

        $this->assertSame(['rows' => [], 'more' => false], $module->upcoming_bookings(['type' => 'internal', 'id' => '']));
        $this->assertSame([], array_filter($this->db->calls, fn ($c) => str_contains($c['query'], 'JOIN DeskReservations_desks d ON')));
    }

    public function testMoreIsSaidWhenThereAreMoreThanShown(): void
    {
        foreach (range(1, 9) as $i) {
            $this->upcoming[] = $this->upcomingRow(900 + $i, '2030-01-' . sprintf('%02d', $i + 6), 1, 28);
        }

        $list = $this->module()->upcoming_bookings(['type' => 'internal', 'id' => 28]);

        $this->assertCount(8, $list['rows']);
        $this->assertTrue($list['more']);
        $this->assertSame('Mon Jan 7', $list['rows'][0]['short']);
        $this->assertSame('0101-A', $list['rows'][0]['desk']);
    }

    public function testTheStripNamesWhoseBookingsTheyAre(): void
    {
        $this->upcoming = [$this->upcomingRow(901, self::DATE, 2, 28)];

        $mine = $this->module()->upcoming_strip(['user_id' => 28]);
        $this->assertStringContainsString('>Your upcoming bookings</h3>', $mine);

        $theirs = $this->module()->upcoming_strip(['user_id' => 30]);
        $this->assertStringContainsString('>Upcoming bookings for User 30</h3>', $theirs);
    }

    /** Show and Cancel say which booking, with their visible word inside. */
    public function testTheStripsButtonsNameTheBooking(): void
    {
        $this->upcoming = [$this->upcomingRow(901, self::DATE, 2, 28)];

        $out = $this->module()->upcoming_strip(['user_id' => 28]);

        $this->assertStringContainsString('data-date="2030-01-07" data-desk-id="2">Show<span class="es_dr_sr"> 0101-B on Monday, January 7 in the table</span></button>', $out);
        $this->assertStringContainsString('data-date="2030-01-07" data-desk-id="2">Cancel<span class="es_dr_sr"> 0101-B on Monday, January 7</span></button>', $out);
    }

    public function testAnEmptyStripSaysHowToBook(): void
    {
        $this->assertStringContainsString('Nothing booked from today on.', $this->module()->upcoming_strip(['user_id' => 28]));
    }

    public function testEveryWeekAnswerCarriesTheStrip(): void
    {
        $this->upcoming = [$this->upcomingRow(901, self::DATE, 2, 28)];
        $module = $this->module();
        $this->google->method('set_event')->willReturn('ev-new');

        $week = json_decode($module->get_week_ajax([], ['week_start' => strtotime(self::DATE), 'user_id' => 28]), true);
        $this->assertStringContainsString('id="es_dr_upcoming"', $week['strip']);

        $click = json_decode($module->add_room_reservation([], $this->click(1, add: true)), true);
        $this->assertStringContainsString('id="es_dr_upcoming"', $click['strip']);
    }

    /**
     * A Cancel in the strip can be for a date in another week; the answer
     * redraws the week on screen, not that date's week.
     */
    public function testAClickRedrawsTheWeekOnScreen(): void
    {
        $this->held = [$this->booking(id: 900, desk: 1, event: 'ev-old')];
        $this->held[0]['date'] = '2030-01-21';
        $module = $this->module();
        $this->google->method('delete_calendar_event')->willReturn(true);

        $answer = json_decode($module->add_room_reservation([], [
            'date' => '2030-01-21', 'week_start' => strtotime(self::DATE),
        ] + $this->click(1, add: false)), true);

        $this->assertSame('Reservation Removed', $answer['message']['text']);
        $this->assertNotEmpty($this->buttons($answer['table'], self::DATE), 'the week of the 7th, which is on screen');
        $this->assertSame([], $this->buttons($answer['table'], '2030-01-21'));
    }

    public function testTheWidgetListsTheirBookingsAndNamesTheirGuests(): void
    {
        $this->upcoming = [
            $this->upcomingRow(901, self::DATE, 1, 28),
            $this->upcomingRow(902, '2030-01-08', 2, null, 5),
        ];
        $module = $this->module();
        $module->is_user = true;
        $module->internal_links = ['index' => '/apps/desk-reservations'];

        $out = $module->widget();

        $this->assertStringContainsString('<link rel="stylesheet" href="/modules/DeskReservations/assets/css/styles.css"', $out);
        $this->assertStringContainsString('<span class="es_dr_widget_desk">0101-A</span>', $out, 'their own: no name repeated');
        $this->assertStringContainsString('0101-B <span class="es_dr_widget_guest">for A Guest (guest)</span>', $out);
        //html_attr escapes the slashes in the href, which browsers read as written
        $this->assertStringContainsString('es_dr_widget_book"><i class="fa-solid fa-plus" aria-hidden="true"></i> Book a desk</a>', $out, 'a link that says what it does');
    }

    /** 1.13.13: the widget's stylesheet comes from the module's folder (core 2.99.0). */
    public function testTheWidgetStylesheetFollowsTheModulesFolder(): void
    {
        $this->upcoming = [$this->upcomingRow(901, self::DATE, 1, 28)];
        $module = $this->module();
        $module->is_user = true;
        $module->internal_links = ['index' => '/apps/desk-reservations'];
        (new \ReflectionProperty($module, 'modules_folder'))->setValue($module, '/modules-added');

        $this->assertStringContainsString('<link rel="stylesheet" href="/modules-added/DeskReservations/assets/css/styles.css"', $module->widget());
    }

    public function testTheWidgetIsNothingWithoutTheModulesRoles(): void
    {
        $this->assertSame('', $this->module()->widget());
    }

    public function testTheStripsScriptKeepsTheWeekAndFocus(): void
    {
        $js = file_get_contents(Paths::module('DeskReservations') . '/assets/js/javascript.js');

        $this->assertSame(3, substr_count($js, "'week_start': DeskWeek.body().data('datestart')"), 'grid clicks, strip cancels and the Off-Site panel all say which week is showing');
        $this->assertStringContainsString("'week_of': weekOf || ''", $js);
        $this->assertStringContainsString("BookingStrip.paint(answer.strip, index)", $js);
    }

    /* ------------------------------------------------------- floor plan (1.13.0) */

    /*
     * What the plan draws (1.16.0, from each desk's saved position) is
     * FloorPlanRenderTest's; these pin only how the page and the grid use it.
     */

    public function testThePageNoLongerUsesTheImage(): void
    {
        $t = file_get_contents(Paths::module('DeskReservations') . '/assets/templates/content-dashboard.twig');
        $this->assertStringNotContainsString('map.png', $t);
    }

    public function testThePlanFollowsTheGrid(): void
    {
        $js = file_get_contents(Paths::module('DeskReservations') . '/assets/js/javascript.js');

        $this->assertStringContainsString('planSync: function', $js);
        $this->assertSame(2, substr_count($js, 'this.planSync();'), 'when the tab stop moves, and when a phone changes day');
        $this->assertStringContainsString("on('click', '#es_dr_weekbody g.es_dr_plan_desk'", $js);
    }

    /* -------------------------------------------------------------- helpers */

    private function click(int $desk, bool $add): array
    {
        return [
            'action'                    => 'ajax',
            'deskreservations_desks_id' => $desk,
            'date'                      => self::DATE,
            'user_id'                   => 28,
            'add_reservation'           => $add ? 'add_reservation' : null,
        ];
    }

    private function booking(int $id, int $desk, string $event): array
    {
        return $this->desks[$desk - 1] + [
            'DeskReservations_id' => $id,
            'date'                => self::DATE,
            'user_id'             => 28,
            'users_external_id'   => null,
            'google_calendar_id'  => $event,
        ];
    }

    private function module(): DeskReservations
    {
        $session = ['user_roles' => [3], 'user' => ['user_id' => 28]];

        $core = $this->createStub(Core::class);
        $core->session = $session;

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date = :date' => fn () => $this->holiday ? [['1' => 1]] : [],
            'FROM DeskReservations_desks WHERE user_id = :for'                 => fn () => $this->own_desk,
            'FROM DeskReservations WHERE google_calendar_id = :token'          => fn () => $this->claim_wins ? ['DeskReservations_id' => 101] : [],
            "FROM DeskReservations\n             WHERE date = :date AND DeskReservations_desks_id = :desk" => fn () => $this->taken ? [['1' => 1]] : [],
            //get_reservation(): by id when delete() asks, else this person's day
            'FROM DeskReservations DR LEFT JOIN' => function (array $p): array {
                if (isset($p['DeskReservations_id'])) {
                    return array_values(array_filter($this->held, fn ($r) => $r['DeskReservations_id'] == $p['DeskReservations_id']));
                }
                return $this->held;
            },
            //week_table()'s lookup of the assigned desk, one row
            'WHERE DRd.user_id=:user_id'                            => fn () => $this->own_desk[0] ?? [],
            'FROM DeskReservations_desks DRd WHERE DRd.deleted=0'   => fn () => $this->desks,
            //upcoming_bookings(): before the week's read, which it also contains
            'JOIN DeskReservations_desks d ON'                     => fn () => $this->upcoming,
            //the week's bookings; a fixture with no date is on DATE
            'FROM DeskReservations dr'                              => fn () => array_map(fn ($r) => $r + ['date' => self::DATE, 'submitter_user_id' => $r['user_id'] ?? 0], $this->day_bookings),
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date >= :start' => fn () => array_map(fn ($d) => ['date' => $d], $this->closed),
            'FROM DeskReservations_desks WHERE DeskReservations_desks_id' => fn (array $p) => $this->desks[(int) (reset($p)) - 1],
        ]);

        $users = $this->createStub(User::class);
        $users->method('get_user_link')->willReturnCallback(fn ($id) => "<a class='user-{$id}'>u{$id}</a>");
        $users->method('get_user')->willReturnCallback(fn ($id) => ['user_first' => 'User', 'user_last' => (string) $id]);

        $this->google = $this->createMock(GoogleAPI::class);

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $this->db;
        $module->session = $session;
        $module->post = ['action' => 'ajax'];
        $module->userObj = $users;
        $module->module_path = Paths::module('DeskReservations');
        $module->module_name = 'DeskReservations';
        //a calendar is set: with none (1.16.0) Google is never called, which
        //CalendarSettingTest pins
        $module->google_cal_id = 'cal-test';

        $guests = $this->createStub(UsersExternal::class);
        $guests->method('process')->willReturn(['users_external_id' => 5]);
        $guests->method('get_user')->willReturn(['username' => 'A Guest']);
        $guests->method('get_user_by_email')->willReturn([['users_external_id' => 5]]);
        $guests->method('get_user_link')->willReturn('<a>A Guest</a>');

        foreach (['extUserObj' => $guests, 'google_obj' => $this->google] as $prop => $value) {
            (new ReflectionProperty(DeskReservations::class, $prop))->setValue($module, $value);
        }

        return $module;
    }

    private function calls(string $method): array
    {
        return array_values(array_filter($this->db->calls, fn ($c) => $c['method'] === $method));
    }

    private function queryContaining(string $fragment): string
    {
        foreach ($this->db->calls as $call) {
            if (str_contains($call['query'], $fragment)) {
                return $call['query'];
            }
        }
        $this->fail("no query containing {$fragment}");
    }
}
