<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries\DB;
use estuaries_modules\Google\GoogleAPI;
use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Task 8 (Kevin, 2026-11-20): a new holiday wipes the desk bookings and
 * off-site entries already sitting on that day. Google is a mock throughout —
 * nothing here reaches the real calendar.
 */
#[AllowMockObjectsWithoutExpectations]
final class HolidayWipeTest extends TestCase
{
    private const FUTURE = '2030-01-08'; // a Tuesday
    private const PAST   = '2020-01-07';

    private FakeDB $db;

    /** rout_holidays()'s path reaches holiday_generator_form(), which reads/writes $_SESSION for its CSRF token. */
    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
    }

    /** The module, built without its constructor (NoRealCoreInTestsTest). */
    private function module(): DeskReservations
    {
        $core = $this->createStub(Core::class);
        $this->db = new FakeDB();

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $this->db;
        $module->module_name = 'DeskReservations';
        $module->google_cal_id = 'cal-test';

        (new ReflectionProperty(DeskReservations::class, 'google_obj'))
            ->setValue($module, $this->createMock(GoogleAPI::class));

        return $module;
    }

    private function google(DeskReservations $module): GoogleAPI
    {
        return (new ReflectionProperty(DeskReservations::class, 'google_obj'))->getValue($module);
    }

    /* ----------------------------------------------------------- clear_holiday */

    public function testClearsBothDeskBookingsAndTheOffsiteEntry(): void
    {
        $module = $this->module();
        $this->db->answerByQuery([
            'WHERE `date` = :date AND (user_id > 0' => [
                ['DeskReservations_id' => 10, 'date' => self::FUTURE, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7],
                ['DeskReservations_id' => 11, 'date' => self::FUTURE, 'user_id' => null, 'users_external_id' => 3, 'submitter_user_id' => 7],
            ],
            'FROM DeskReservations DR LEFT JOIN' => fn (array $p) => [
                ['DeskReservations_id' => $p['DeskReservations_id'], 'google_calendar_id' => 'evt' . $p['DeskReservations_id']],
            ],
            'FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0' => ['c' => 1],
        ]);
        $this->google($module)->method('delete_calendar_event')->willReturn(true);

        $result = $module->clear_holiday(self::FUTURE);

        self::assertSame(['desks' => 2, 'offsite' => 1, 'failed' => 0], $result);

        //the guest row (no DeskReservations_id used) deletes by date+external id
        $deletes = $this->db->callsTo('delete');
        self::assertCount(2, $deletes);

        $update = $this->db->callsTo('update');
        self::assertSame(['date' => self::FUTURE], $update[0]['params']);
    }

    public function testACalendarRefusalLeavesThatBookingAndCountsItFailed(): void
    {
        $module = $this->module();
        $this->db->answerByQuery([
            'WHERE `date` = :date AND (user_id > 0' => [
                ['DeskReservations_id' => 10, 'date' => self::FUTURE, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7],
                ['DeskReservations_id' => 11, 'date' => self::FUTURE, 'user_id' => 8, 'users_external_id' => null, 'submitter_user_id' => 8],
            ],
            'FROM DeskReservations DR LEFT JOIN' => fn (array $p) => [
                ['DeskReservations_id' => $p['DeskReservations_id'], 'google_calendar_id' => 'evt' . $p['DeskReservations_id']],
            ],
            'FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0' => ['c' => 0],
        ]);
        //id 10's event refuses to delete; 11's succeeds
        $this->google($module)->method('delete_calendar_event')->willReturnCallback(
            fn ($cal, $event) => $event !== 'evt10'
        );

        $result = $module->clear_holiday(self::FUTURE);

        self::assertSame(['desks' => 1, 'offsite' => 0, 'failed' => 1], $result);

        //the failed row is never deleted
        $deletes = $this->db->callsTo('delete');
        self::assertCount(1, $deletes);
        self::assertSame(['id2delete' => 11], $deletes[0]['params']);
    }

    public function testAPastDateDoesNothingAndAnswersZeros(): void
    {
        $module = $this->module();
        //any call at all fails the test — a past date must not even ask
        $db = $this->createMock(DB::class);
        $db->expects($this->never())->method($this->anything());
        $module->db = $db;

        $result = $module->clear_holiday(self::PAST);

        self::assertSame(['desks' => 0, 'offsite' => 0, 'failed' => 0], $result);
    }

    public function testNoBookingsOrEntriesAnswersZerosWithoutWriting(): void
    {
        $module = $this->module();
        $this->db->answerByQuery([
            'WHERE `date` = :date AND (user_id > 0' => [],
            'FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0' => ['c' => 0],
        ]);

        $result = $module->clear_holiday(self::FUTURE);

        self::assertSame(['desks' => 0, 'offsite' => 0, 'failed' => 0], $result);
        self::assertSame([], $this->db->callsTo('update'));
        self::assertSame([], $this->db->callsTo('delete'));
    }

    /* ---------------------------------------------------- generate_standard_holidays */

    /**
     * What a captured post_save_action() report says. 1.16.0's checkbox form
     * only adds what is ticked (HolidayChoiceTest.php covers the picking
     * itself), so every one of these wipe-behavior tests ticks all nine —
     * they are about clear_holiday(), not about which holidays were chosen.
     */
    private function generatedReport(DeskReservations $module, int $year): string
    {
        $core = $module->core;
        $report = null;
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error, $where) use (&$report): void {
            $report = $ok ?? $error;
        });

        $module->generate_standard_holidays([], [
            'holiday_year' => $year,
            'holidays'     => array_keys($module->standard_holidays($year)),
        ]);

        return (string) $report;
    }

    public function testGeneratorReportsWhatItClearedFromTheNewDates(): void
    {
        $module = $this->module();
        $module->is_admin = true;
        $module->links = ['holidays' => '/x', 'index' => '/y'];

        //Every date-existence check answers "not listed yet" (insert path);
        //every booking/off-site query answers one cleared booking, no
        //off-site entry, on every date touched.
        $this->db->answerByQuery([
            'SELECT Deskreservations_holidays_id, deleted FROM Deskreservations_holidays WHERE date = :date' => [],
            'WHERE `date` = :date AND (user_id > 0' => fn (array $p) => [
                ['DeskReservations_id' => 1, 'date' => $p['date'], 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7],
            ],
            'FROM DeskReservations DR LEFT JOIN' => fn (array $p) => [
                ['DeskReservations_id' => $p['DeskReservations_id'], 'google_calendar_id' => 'evt' . $p['DeskReservations_id']],
            ],
            'FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0' => ['c' => 0],
        ]);
        $this->google($module)->method('delete_calendar_event')->willReturn(true);

        $report = $this->generatedReport($module, 2030);

        self::assertStringContainsString('Cleared 9 desk bookings and 0 off-site entries from those days.', $report);
    }

    public function testGeneratorSaysNothingAboutClearingWhenNothingWasCleared(): void
    {
        $module = $this->module();
        $module->is_admin = true;
        $module->links = ['holidays' => '/x', 'index' => '/y'];

        $this->db->answerByQuery([
            'SELECT Deskreservations_holidays_id, deleted FROM Deskreservations_holidays WHERE date = :date' => [],
            'WHERE `date` = :date AND (user_id > 0' => [],
            'FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0' => ['c' => 0],
        ]);

        $report = $this->generatedReport($module, 2030);

        self::assertStringNotContainsString('Cleared', $report);
        self::assertStringNotContainsString('could not be removed', $report);
    }

    public function testGeneratorReportsAFailedRemoval(): void
    {
        $module = $this->module();
        $module->is_admin = true;
        $module->links = ['holidays' => '/x', 'index' => '/y'];

        $this->db->answerByQuery([
            'SELECT Deskreservations_holidays_id, deleted FROM Deskreservations_holidays WHERE date = :date' => [],
            'WHERE `date` = :date AND (user_id > 0' => fn (array $p) => [
                ['DeskReservations_id' => 1, 'date' => $p['date'], 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7],
            ],
            'FROM DeskReservations DR LEFT JOIN' => fn (array $p) => [
                ['DeskReservations_id' => $p['DeskReservations_id'], 'google_calendar_id' => 'evt' . $p['DeskReservations_id']],
            ],
            'FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0' => ['c' => 0],
        ]);
        $this->google($module)->method('delete_calendar_event')->willReturn(false);

        $report = $this->generatedReport($module, 2030);

        self::assertStringContainsString('9 desk bookings could not be removed because the desk calendar did not respond; try again from the Holidays page.', $report);
    }

    /* -------------------------------------------------------------- rout_holidays */

    /** A partial mock so the sweep's calls to clear_holiday() can be recorded without rendering SimpleCRUD. */
    private function routHolidaysModule(): DeskReservations
    {
        $this->db = new FakeDB();

        $module = $this->getMockBuilder(DeskReservations::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['module_simplecrud', 'clear_holiday'])
            ->getMock();
        $module->method('module_simplecrud')->willReturn('<div class="sc-list"><h1>Holidays</h1></div>');

        //A mock, not a stub: three of these tests set expectations on it
        //(set_message_success/error), which Stub::expects() refuses.
        $module->core = $this->createMock(Core::class);
        //read and written by set_area_flag(), which rout_holidays() calls
        //first; Core::$session is a typed property with no default.
        $module->core->session = [];
        $module->db = $this->db;
        $module->module_name = 'DeskReservations';
        $module->is_admin = true;
        $module->links = ['holidays' => '/x', 'index' => '/y'];

        return $module;
    }

    public function testTheSweepSelectsNotDeletedHolidaysFromTodayOnward(): void
    {
        $module = $this->routHolidaysModule();
        $this->db->answerByQuery(['FROM Deskreservations_holidays WHERE deleted = 0' => []]);

        $module->rout_holidays();

        $select = $this->db->callsTo('select');
        $sweep = array_values(array_filter($select, fn ($c) => str_contains($c['query'], 'Deskreservations_holidays')))[0];
        self::assertStringContainsString('deleted = 0', $sweep['query']);
        self::assertStringContainsString('`date` >= :today', $sweep['query']);
        self::assertSame(['today' => date('Y-m-d')], $sweep['params']);
    }

    public function testTheSweepCallsClearHolidayForEveryDateTheQueryReturns(): void
    {
        $module = $this->routHolidaysModule();
        $this->db->answerByQuery([
            'FROM Deskreservations_holidays WHERE deleted = 0' => [['date' => self::FUTURE], ['date' => '2030-02-01']],
        ]);

        $seen = [];
        $module->method('clear_holiday')->willReturnCallback(function (string $date) use (&$seen): array {
            $seen[] = $date;

            return ['desks' => 0, 'offsite' => 0, 'failed' => 0];
        });

        $module->rout_holidays();

        self::assertSame([self::FUTURE, '2030-02-01'], $seen);
    }

    public function testTheSweepShowsASuccessMessageWhenSomethingWasCleared(): void
    {
        $module = $this->routHolidaysModule();
        $this->db->answerByQuery(['FROM Deskreservations_holidays WHERE deleted = 0' => [['date' => self::FUTURE]]]);
        $module->method('clear_holiday')->willReturn(['desks' => 3, 'offsite' => 1, 'failed' => 0]);

        $module->core->expects($this->once())->method('set_message_success')
            ->with($this->stringContains('Cleared 3 desk bookings and 1 off-site entry from holiday dates.'));
        $module->core->expects($this->never())->method('set_message_error');

        $module->rout_holidays();
    }

    public function testTheSweepShowsAnErrorMessageWhenSomethingFailed(): void
    {
        $module = $this->routHolidaysModule();
        $this->db->answerByQuery(['FROM Deskreservations_holidays WHERE deleted = 0' => [['date' => self::FUTURE]]]);
        $module->method('clear_holiday')->willReturn(['desks' => 0, 'offsite' => 0, 'failed' => 2]);

        $module->core->expects($this->once())->method('set_message_error')
            ->with($this->stringContains('2 desk bookings could not be removed'));
        $module->core->expects($this->never())->method('set_message_success');

        $module->rout_holidays();
    }

    public function testTheSweepShowsNoMessageWhenNothingWasClearedOrFailed(): void
    {
        $module = $this->routHolidaysModule();
        $this->db->answerByQuery(['FROM Deskreservations_holidays WHERE deleted = 0' => [['date' => self::FUTURE]]]);
        $module->method('clear_holiday')->willReturn(['desks' => 0, 'offsite' => 0, 'failed' => 0]);

        $module->core->expects($this->never())->method('set_message_success');
        $module->core->expects($this->never())->method('set_message_error');

        $module->rout_holidays();
    }

    public function testTheIntroSaysBookingsAndOffsiteEntriesAreRemoved(): void
    {
        $module = $this->routHolidaysModule();
        $this->db->answerByQuery(['FROM Deskreservations_holidays WHERE deleted = 0' => []]);

        $html = $module->rout_holidays();

        self::assertStringContainsString('any desk bookings or off-site entries already on it are removed', $html);
    }
}
