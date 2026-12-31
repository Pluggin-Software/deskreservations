<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries_modules\DeskReservations\OffSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDB;

/**
 * Off-Site's storage and rules (DeskReservations 1.14.0): one entry per
 * person per day, where they are, and their desk hours when they also have a
 * desk that day. Spec docs/superpowers/specs/2026-11-20-desk-reservations-offsite-design.md.
 */
final class OffSiteTest extends TestCase
{
    private FakeDB $db;

    protected function setUp(): void
    {
        $this->db = new FakeDB();
    }

    public function testAPlaceIsTrimmedCollapsedAndCapped(): void
    {
        self::assertSame('Horn Point Lab', OffSite::clean_location("  Horn   Point\n Lab "));
        self::assertSame(120, mb_strlen(OffSite::clean_location(str_repeat('é', 200))));
        self::assertSame('', OffSite::clean_location("  \t "));
    }

    public static function times(): array
    {
        return [
            'HH:MM'    => ['13:00', '13:00'],
            'HH:MM:SS' => ['08:30:00', '08:30'],
            'spaces'   => [' 09:15 ', '09:15'],
            'no hour'  => ['24:00', null],
            'words'    => ['noon', null],
            'empty'    => ['', null],
            'null'     => [null, null],
            'newline'  => ["13:00\n", null],
        ];
    }

    #[DataProvider('times')]
    public function testATimeIsHoursAndMinutesOrNothing(?string $in, ?string $out): void
    {
        self::assertSame($out, OffSite::time_value($in));
    }

    public function testDeskHoursNeedBothTimesWithFromFirst(): void
    {
        self::assertNull(OffSite::hours_problem('08:00', '17:00'));
        self::assertNull(OffSite::hours_problem('13:00:00', '16:30:00'));
        self::assertStringContainsString('from and a to', (string) OffSite::hours_problem('08:00', null));
        self::assertStringContainsString('from and a to', (string) OffSite::hours_problem('', '17:00'));
        self::assertStringContainsString('earlier', (string) OffSite::hours_problem('17:00', '08:00'));
        self::assertStringContainsString('earlier', (string) OffSite::hours_problem('09:00', '09:00'));
    }

    public function testHoursReadShortInTheGridAndInFullWhenSpoken(): void
    {
        self::assertSame('1–4:30', OffSite::hours_short('13:00', '16:30'));
        self::assertSame('8–5', OffSite::hours_short('08:00', '17:00'));
        self::assertSame('12–12:30', OffSite::hours_short('12:00', '12:30'));
        self::assertSame('1:00 PM to 4:30 PM', OffSite::hours_long('13:00', '16:30'));
    }

    public function testANewEntryIsInserted(): void
    {
        $this->db->answerByQuery(['SELECT DeskReservations_offsite_id FROM DeskReservations_offsite' => []]);

        self::assertTrue((new OffSite($this->db))->save(7, 7, '2030-01-08', 'Horn Point Lab', null, null));

        $insert = $this->db->callsTo('insert')[0];
        self::assertStringContainsString('INSERT INTO DeskReservations_offsite', $insert['query']);
        self::assertSame(['user' => 7, 'submitter' => 7, 'date' => '2030-01-08', 'location' => 'Horn Point Lab', 'from' => null, 'to' => null], $insert['params']);
    }

    public function testSavingAgainUpdatesTheRowAndRevivesARemovedOne(): void
    {
        $this->db->answerByQuery(['SELECT DeskReservations_offsite_id FROM DeskReservations_offsite' => ['DeskReservations_offsite_id' => 9]]);

        self::assertTrue((new OffSite($this->db))->save(7, 2, '2030-01-08', 'Annapolis', '13:00', '16:30'));

        self::assertSame([], $this->db->callsTo('insert'));
        $update = $this->db->callsTo('update')[0];
        self::assertStringContainsString('deleted = 0', $update['query']);
        self::assertSame(['location' => 'Annapolis', 'from' => '13:00', 'to' => '16:30', 'submitter' => 2, 'id' => 9], $update['params']);
    }

    public function testRemovingIsSoftAndClearsTheHours(): void
    {
        self::assertTrue((new OffSite($this->db))->remove(7, '2030-01-08'));

        $update = $this->db->callsTo('update')[0];
        self::assertStringContainsString('SET deleted = 1, desk_from = NULL, desk_to = NULL', $update['query']);
        self::assertSame(['user' => 7, 'date' => '2030-01-08'], $update['params']);
    }

    public function testDeskHoursAreWrittenOntoTheLiveEntryOnly(): void
    {
        (new OffSite($this->db))->set_desk_hours(7, '2030-01-08', '13:00', '16:30');

        $update = $this->db->callsTo('update')[0];
        self::assertStringContainsString('AND deleted = 0', $update['query']);
        self::assertSame(['from' => '13:00', 'to' => '16:30', 'user' => 7, 'date' => '2030-01-08'], $update['params']);
    }

    public function testTheWeekIsKeyedByDateThenPerson(): void
    {
        $this->db->answerByQuery(['WHERE deleted = 0 AND `date` BETWEEN :from AND :to' => [
            ['user_id' => 3, 'date' => '2030-01-07', 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null],
            ['user_id' => 7, 'date' => '2030-01-08', 'location' => 'Annapolis', 'desk_from' => '13:00:00', 'desk_to' => '16:30:00'],
        ]]);

        $week = (new OffSite($this->db))->week('2030-01-07', '2030-01-11');

        self::assertSame(['user_id' => 7, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30'], $week['2030-01-08'][7]);
        self::assertSame(['user_id' => 3, 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null], $week['2030-01-07'][3]);
    }

    public function testARemovedEntryIsNotAnEntry(): void
    {
        $this->db->answerByQuery(['location, desk_from, desk_to, deleted FROM DeskReservations_offsite' => ['user_id' => 7, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null, 'deleted' => 1]]);

        self::assertNull((new OffSite($this->db))->entry(7, '2030-01-08'));
    }

    public function testRecentPlacesAreDistinctNewestFirstAndCapped(): void
    {
        $this->db->answerByQuery(['GROUP BY location' => [['location' => 'Annapolis'], ['location' => 'Horn Point Lab']]]);

        self::assertSame(['Annapolis', 'Horn Point Lab'], (new OffSite($this->db))->recent_places(7));
        $q = $this->db->callsTo('select')[0]['query'];
        self::assertStringContainsString('ORDER BY MAX(DeskReservations_offsite_id) DESC', $q);
        self::assertStringContainsString('LIMIT 5', $q);
    }

    public function testUpcomingIsTodayOnwardSoonestFirstAndCapped(): void
    {
        $this->db->answerByQuery(['AND `date` >= :today' => [
            ['date' => '2030-01-08', 'location' => 'Annapolis', 'extra_field' => 'ignored'],
            ['date' => '2030-01-09', 'location' => 'Horn Point Lab', 'other_key' => 'also_ignored'],
        ]]);

        $result = (new OffSite($this->db))->upcoming(7, '2030-01-07', 6);

        self::assertSame([
            ['date' => '2030-01-08', 'location' => 'Annapolis'],
            ['date' => '2030-01-09', 'location' => 'Horn Point Lab'],
        ], $result);

        $select = $this->db->callsTo('select')[0];
        self::assertSame(['user' => 7, 'today' => '2030-01-07'], $select['params']);
        self::assertStringContainsString('ORDER BY `date`', $select['query']);
        self::assertStringContainsString('LIMIT 6', $select['query']);
        self::assertStringContainsString('deleted = 0', $select['query']);
    }

    public function testTheInstallScriptAndConfigAgree(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__) . '/assets/install/DeskReservations_offsite.sql');
        self::assertStringContainsString('create table DeskReservations_offsite', $sql);
        self::assertStringContainsString('unique (user_id, `date`)', $sql);
        self::assertStringContainsString('location                    varchar(120)', $sql);

        $config = null;
        include dirname(__DIR__) . '/config.php';
        self::assertContains('DeskReservations_offsite', $config['db_tables']);
        self::assertSame('1.16.3', $config['version_number']);
    }
}
