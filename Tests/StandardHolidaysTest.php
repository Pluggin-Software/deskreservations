<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The nine holidays the module can work out for itself.
 *
 * The point of these tests is the table below: it is a published university
 * calendar the rules reproduce, transcribed for three consecutive years. If a
 * rule here ever stops reproducing it, the booking grid starts letting people
 * reserve desks on a day the office is shut — silently, because nothing else
 * in the system knows what a holiday is.
 *
 * DeskReservations::standard_holidays() touches no database and no session, so
 * it is tested on an instance built without its constructor. A real Core would
 * connect to the database in config.php, which is what
 * tests/Unit/Core/NoRealCoreInTestsTest.php exists to prevent.
 */
final class StandardHolidaysTest extends TestCase
{
    private DeskReservations $module;

    protected function setUp(): void
    {
        $this->module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
    }

    /**
     * A published university calendar's own observed dates. Not computed here
     * on purpose — these are typed from the calendar, so the test and the code
     * cannot drift together.
     *
     * @return array<string,array{int,array<string,string>}>
     */
    public static function publishedCalendars(): array
    {
        return [
            '2024' => [2024, [
                "New Year's Day"         => '2024-01-01',
                'Martin Luther King Day' => '2024-01-15',
                'Memorial Day'           => '2024-05-27',
                'Juneteenth'             => '2024-06-19',
                'Independence Day'       => '2024-07-04',
                'Labor Day'              => '2024-09-02',
                'Thanksgiving Day'       => '2024-11-28',
                'Thanksgiving Holiday'   => '2024-11-29',
                'Christmas Day'          => '2024-12-25',
            ]],
            '2025' => [2025, [
                "New Year's Day"         => '2025-01-01',
                'Martin Luther King Day' => '2025-01-20',
                'Memorial Day'           => '2025-05-26',
                'Juneteenth'             => '2025-06-19',
                'Independence Day'       => '2025-07-04',
                'Labor Day'              => '2025-09-01',
                'Thanksgiving Day'       => '2025-11-27',
                'Thanksgiving Holiday'   => '2025-11-28',
                'Christmas Day'          => '2025-12-25',
            ]],
            '2026' => [2026, [
                "New Year's Day"         => '2026-01-01',
                'Martin Luther King Day' => '2026-01-19',
                'Memorial Day'           => '2026-05-25',
                'Juneteenth'             => '2026-06-19',
                //July 4 2026 is a Saturday, and this calendar observes the Friday.
                'Independence Day'       => '2026-07-03',
                'Labor Day'              => '2026-09-07',
                'Thanksgiving Day'       => '2026-11-26',
                'Thanksgiving Holiday'   => '2026-11-27',
                'Christmas Day'          => '2026-12-25',
            ]],
        ];
    }

    /**
     * @param array<string,string> $published
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('publishedCalendars')]
    public function testReproducesThePublishedCalendar(int $year, array $published): void
    {
        self::assertSame($published, $this->module->standard_holidays($year));
    }

    public function testEveryYearYieldsTheSameNineHolidays(): void
    {
        $expected = [
            "New Year's Day", 'Martin Luther King Day', 'Memorial Day', 'Juneteenth',
            'Independence Day', 'Labor Day', 'Thanksgiving Day', 'Thanksgiving Holiday',
            'Christmas Day',
        ];

        foreach (range(2024, 2040) as $year) {
            self::assertSame($expected, array_keys($this->module->standard_holidays($year)), "year {$year}");
        }
    }

    /**
     * The grid only ever draws Monday to Friday, so a holiday left sitting on
     * its Saturday would not appear at all and the Friday people actually have
     * off would stay bookable.
     */
    public function testAFixedDateHolidayNeverLandsOnAWeekend(): void
    {
        foreach (range(2024, 2040) as $year) {
            foreach ($this->module->standard_holidays($year) as $name => $date) {
                $day = (int) date('N', strtotime($date));

                self::assertLessThan(6, $day, "{$name} {$year} fell on " . date('l', strtotime($date)));
            }
        }
    }

    /**
     * Jan 1 2028 is a Saturday, so it is observed on Friday Dec 31 2027 —
     * generating a year can legitimately produce a date outside it. Worth
     * pinning: the obvious "reject anything not in this year" guard would be
     * wrong.
     */
    public function testNewYearsDayCanFallIntoThePreviousYear(): void
    {
        self::assertSame('2027-12-31', $this->module->standard_holidays(2028)["New Year's Day"]);
    }

    public function testWeekendShiftGoesBackToFridayAndForwardToMonday(): void
    {
        //Jul 4 2026 is a Saturday -> Friday the 3rd.
        self::assertSame('2026-07-03', $this->module->standard_holidays(2026)['Independence Day']);

        //Jul 4 2027 is a Sunday -> Monday the 5th.
        self::assertSame('2027-07-05', $this->module->standard_holidays(2027)['Independence Day']);
    }

    /**
     * The banked December holidays are the organization's to decide, not
     * ours to guess. If one ever shows up in this list it means somebody has
     * invented a rule for a date that moves every year.
     */
    public function testTheHolidaysSetByHandAreNotInvented(): void
    {
        foreach (range(2024, 2030) as $year) {
            $names = array_keys($this->module->standard_holidays($year));

            foreach (['President', 'Veteran', 'Spring Break', 'Winter Break', 'Election', 'Indigenous', 'Columbus'] as $manual) {
                foreach ($names as $name) {
                    self::assertStringNotContainsStringIgnoringCase($manual, $name);
                }
            }
        }
    }
}
