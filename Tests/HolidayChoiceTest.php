<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\FakeDB;

/**
 * Task 6 (1.16.0): the standard-holidays generator offers each of the nine
 * as its own checkbox, ticked by default, instead of adding all nine
 * blindly. Untick one and press "Add them", and that one is left off; the
 * words around the form no longer name any one employer either
 * (StandardHolidaysTest.php covers the wording, this covers the behavior).
 */
#[AllowMockObjectsWithoutExpectations]
final class HolidayChoiceTest extends TestCase
{
    private FakeDB $db;

    /** holiday_generator_form()'s path reaches csrf(), which reads/writes $_SESSION for its token. */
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
        $this->db = new FakeDB();

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $this->createMock(Core::class);
        $module->db = $this->db;
        $module->module_name = 'DeskReservations';

        return $module;
    }

    /* ----------------------------------------------------------- holiday_generator_form */

    public function testFormPrintsNineCheckedCheckboxesNamedForTheHolidays(): void
    {
        $module = $this->module();
        $module->links = ['holidays' => '/holidays'];

        $form = (new ReflectionMethod(DeskReservations::class, 'holiday_generator_form'))->invoke($module);

        $names = array_keys($module->standard_holidays((int) date('Y')));
        self::assertCount(9, $names, 'the generator still works out exactly nine');

        foreach ($names as $name) {
            //attr() (ENT_QUOTES) is how the form itself escapes the value, so
            //"New Year's Day" is checked against what actually posts back,
            //not against the raw name a single-quoted attribute would break on.
            $escaped = DeskReservations::attr($name);
            self::assertStringContainsString('value="' . $escaped . '"', $form, "{$name} is missing its checkbox");
        }

        self::assertSame(9, substr_count($form, 'name="holidays[]"'));
        self::assertSame(9, substr_count($form, 'checked="checked"'), 'every box starts ticked');
        self::assertStringContainsString('Holidays your office closes for', $form);
    }

    /* ---------------------------------------------------- generate_standard_holidays */

    /** What a captured post_save_action() report says. */
    private function generatedReport(DeskReservations $module, array $post): string
    {
        $core = $module->core;
        $report = null;
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error) use (&$report): void {
            $report = $ok ?? $error;
        });

        $module->generate_standard_holidays([], $post);

        return (string) $report;
    }

    /** No holiday is on the list yet, and nothing is sitting on any day to clear. */
    private function nothingOnTheListYet(): void
    {
        $this->db->answerByQuery([
            'SELECT Deskreservations_holidays_id, deleted FROM Deskreservations_holidays WHERE date = :date' => [],
            'WHERE `date` = :date AND (user_id > 0' => [],
            'FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0' => ['c' => 0],
        ]);
    }

    public function testOnlyTheTickedHolidaysAreInserted(): void
    {
        $module = $this->module();
        $module->is_admin = true;
        $module->links = ['holidays' => '/x', 'index' => '/y'];
        $this->nothingOnTheListYet();

        $this->generatedReport($module, [
            'holiday_year' => 2030,
            'holidays'     => ['Labor Day', 'Christmas Day'],
        ]);

        $inserts = $this->db->callsTo('insert');
        self::assertCount(2, $inserts);

        $dates = array_column(array_column($inserts, 'params'), 'date');
        self::assertSame(
            [
                $module->standard_holidays(2030)['Labor Day'],
                $module->standard_holidays(2030)['Christmas Day'],
            ],
            $dates
        );
    }

    public function testPostingNoHolidaysAddsNoneAndSaysSo(): void
    {
        $module = $this->module();
        $module->is_admin = true;
        $module->links = ['holidays' => '/x', 'index' => '/y'];

        $report = $this->generatedReport($module, ['holiday_year' => 2030]);

        self::assertSame('No holidays were ticked, so nothing was added.', $report);
        self::assertSame([], $this->db->callsTo('insert'));
        self::assertSame([], $this->db->callsTo('update'));
        self::assertSame([], $this->db->callsTo('select'), 'not even asked which dates already exist');
    }

    public function testAPostedNameNotOnTheListIsIgnored(): void
    {
        $module = $this->module();
        $module->is_admin = true;
        $module->links = ['holidays' => '/x', 'index' => '/y'];
        $this->nothingOnTheListYet();

        $this->generatedReport($module, [
            'holiday_year' => 2030,
            'holidays'     => ['Labor Day', 'Arbor Day'],
        ]);

        $inserts = $this->db->callsTo('insert');
        self::assertCount(1, $inserts);
        self::assertSame($module->standard_holidays(2030)['Labor Day'], $inserts[0]['params']['date']);
    }

    public function testANonAdminIsStillRefusedAndNothingIsWritten(): void
    {
        $module = $this->module();
        $module->is_admin = false;
        $module->links = ['holidays' => '/x', 'index' => '/y'];

        $report = $this->generatedReport($module, [
            'holiday_year' => 2030,
            'holidays'     => ['Labor Day', 'Christmas Day'],
        ]);

        self::assertSame('You do not have permission to change the holiday list.', $report);
        self::assertSame([], $this->db->callsTo('insert'));
        self::assertSame([], $this->db->callsTo('update'));
        self::assertSame([], $this->db->callsTo('select'));
    }
}
