<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries_modules\Google\GoogleAPI;
use estuaries\Settings;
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
use Tests\Support\SourceOf;

if (!defined('DEFAULT_HOMEPAGE')) {
    define('DEFAULT_HOMEPAGE', '/');
}

/**
 * Where bookings are copied to (1.16.0): the Settings screen's calendar, else
 * config['api']['reservations_calendar_id'], else none — and with none a
 * booking is saved with no calendar event and Google is never called.
 *
 * Until 1.16.0 an unset config booked onto one site's own calendar, written
 * into the class. Google is a mock throughout.
 */
#[AllowMockObjectsWithoutExpectations]
final class CalendarSettingTest extends TestCase
{
    private const DATE = '2030-01-07';

    private FakeDB $db;
    private GoogleAPI&MockObject $google;
    private Core&MockObject $core;

    /** core_settings' value for the calendar, or null for no row. */
    private ?string $setting = null;

    private array $saved_session = [];

    private array $desks = [
        ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0],
    ];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
        Settings::forget();
    }

    protected function tearDown(): void
    {
        Settings::forget();
        $_SESSION = $this->saved_session;
    }

    /* ------------------------------------------------------- calendar_id() */

    public function testTheSettingWinsOverTheConfig(): void
    {
        $this->setting = 'cal-set';

        $this->assertSame('cal-set', $this->module(config: 'cal-config')->calendar_id());
    }

    public function testABlankSettingFallsBackToTheConfig(): void
    {
        $this->assertSame('cal-config', $this->module(config: 'cal-config')->calendar_id());

        Settings::forget();
        $this->setting = '   ';
        $this->assertSame('cal-config', $this->module(config: 'cal-config')->calendar_id());
    }

    public function testNeitherMeansNoCalendar(): void
    {
        $this->assertSame('', $this->module()->calendar_id());
    }

    /* ----------------------------------------------------- no calendar set */

    public function testWithNoCalendarABookingIsSavedWithNoEvent(): void
    {
        $module = $this->module();
        $module->google_cal_id = $module->calendar_id();
        $this->google->expects($this->never())->method('set_event');

        $out = $module->add_room_reservation([], [
            'action'                    => 'ajax',
            'deskreservations_desks_id' => 1,
            'date'                      => self::DATE,
            'user_id'                   => 28,
            'add_reservation'           => 'add_reservation',
        ]);

        $this->assertSame('Reservation Saved', json_decode($out, true)['message']['text'] ?? null, $out);

        $saved = array_values(array_filter(
            $this->db->callsTo('update'),
            static fn ($c) => str_contains($c['query'], 'UPDATE DeskReservations SET google_calendar_id')
        ));
        $this->assertCount(1, $saved);
        $this->assertSame(['google_calendar_id' => '', 'id' => 101], $saved[0]['params']);
    }

    public function testWithNoCalendarACancelNeverAsksGoogle(): void
    {
        $module = $this->module();
        $this->google->expects($this->never())->method('delete_calendar_event');

        $this->assertTrue($module->calendar_event_delete('abc'));
    }

    /**
     * calendar_events_get() / calendar_event_get() (1.16.1): a blank
     * calendar id has nothing to ask Google for, same as the setters already
     * did.
     */
    public function testCalendarEventsGetIsEmptyWithNoCalendarAndAsksGoogleNothing(): void
    {
        $module = $this->module();
        $this->google->expects($this->never())->method('get_calendar_events');

        $this->assertSame([], $module->calendar_events_get());
    }

    public function testCalendarEventGetIsEmptyWithNoCalendarAndAsksGoogleNothing(): void
    {
        $module = $this->module();
        $this->google->expects($this->never())->method('get_calendar_event');

        $this->assertSame([], $module->calendar_event_get('abc'));
    }

    /* ------------------------------------------------------ save_settings */

    /**
     * A non-blank calendar id is checked against Google before it is
     * trusted (1.16.1): a 404 or 403 means the id is wrong or not shared
     * with this site's Google account, and the save is refused outright.
     */
    public function testA404RefusesTheIdAndSavesNothing(): void
    {
        $module = $this->module(admin: true);
        $this->google->method('get_calendar_events')->willThrowException(new \Google_Service_Exception('Not Found', 404));
        $this->core->expects($this->once())->method('post_save_action')->with(
            null,
            "Google can't find that calendar, or this site's Google account can't see it. Check the calendar id and its sharing.",
            $this->anything()
        );

        $this->assertFalse($module->save_settings([], ['calendar_id' => 'bad-cal']));
        $this->assertSame([], $this->settingsWrites());
    }

    public function testA403RefusesTheIdAndSavesNothing(): void
    {
        $module = $this->module(admin: true);
        $this->google->method('get_calendar_events')->willThrowException(new \Google_Service_Exception('Forbidden', 403));

        $this->assertFalse($module->save_settings([], ['calendar_id' => 'bad-cal']));
        $this->assertSame([], $this->settingsWrites());
    }

    /**
     * Anything else Google throws (a network blip, a quota) is not the id's
     * fault: the setting is still saved, with a warning it could not be
     * checked just now.
     */
    public function testANetworkErrorStillSavesWithAWarning(): void
    {
        $module = $this->module(admin: true);
        $this->google->method('get_calendar_events')->willThrowException(new \RuntimeException('connection reset'));
        $this->core->expects($this->once())->method('post_save_action')->with(
            "Saved, but Google couldn't be reached to check the calendar. Bookings will show an error if the id is wrong.",
            null,
            $this->anything()
        );

        $this->assertTrue($module->save_settings([], ['calendar_id' => 'cal-new']));
        $this->assertCount(1, $this->settingsWrites());
    }

    /** A debug site never calls Google for real: the id is trusted unchecked. */
    public function testADebugSiteSavesWithoutCheckingGoogle(): void
    {
        $module = $this->module(admin: true);
        $module->core->debug = true;
        $this->google->expects($this->never())->method('get_calendar_events');

        $this->assertTrue($module->save_settings([], ['calendar_id' => 'cal-new']));
        $this->assertCount(1, $this->settingsWrites());
    }

    /**
     * No Google object at all (null — never configured) means no check is
     * possible either, the same as a debug site: saved plainly, with no
     * "couldn't be reached" warning, since nothing was actually attempted
     * (1.16.1 review fix).
     */
    public function testWithNoGoogleObjectSavesWithoutAWarning(): void
    {
        $module = $this->module(admin: true);
        (new ReflectionProperty(DeskReservations::class, 'google_obj'))->setValue($module, null);
        $this->core->expects($this->once())->method('post_save_action')->with(
            'Settings saved.',
            null,
            $this->anything()
        );

        $this->assertTrue($module->save_settings([], ['calendar_id' => 'cal-new']));
        $this->assertCount(1, $this->settingsWrites());
    }

    public function testANonAdminCannotSave(): void
    {
        $module = $this->module();

        $this->assertFalse($module->save_settings([], ['calendar_id' => 'cal-new']));
        $this->assertSame([], $this->settingsWrites());
    }

    public function testAnAdminSavesTheTrimmedId(): void
    {
        $module = $this->module(admin: true);

        $this->assertTrue($module->save_settings([], ['calendar_id' => "  cal-new@group.calendar.google.com \n"]));

        $writes = $this->settingsWrites();
        $this->assertCount(1, $writes);
        $this->assertSame(
            ['k' => DeskReservations::CALENDAR_SETTING, 'v' => 'cal-new@group.calendar.google.com', 'u' => 28],
            $writes[0]['params']
        );
    }

    public function testABlankClearsTheSetting(): void
    {
        $module = $this->module(admin: true);

        $this->assertTrue($module->save_settings([], ['calendar_id' => '   ']));

        $writes = $this->settingsWrites();
        $this->assertCount(1, $writes);
        $this->assertNull($writes[0]['params']['v']);
    }

    /* ------------------------------------------------------ rout_settings */

    public function testTheScreenShowsTheSettingAndTheConfigAsPlaceholder(): void
    {
        $this->setting = 'cal-set';
        $module = $this->module(admin: true, config: 'cal-config');

        $html = $module->rout_settings();

        $this->assertStringContainsString('name="calendar_id"', $html);
        $this->assertStringContainsString('value="cal-set"', $html);
        $this->assertStringContainsString('placeholder="cal-config"', $html);
        $this->assertStringContainsString('name="usemethod" value="save_settings"', $html);
        $this->assertStringContainsString('method="post" action="/apps/desk-reservations/m~/settings"', $html);
        $this->assertStringContainsString('class="es_dr_backlink" href="/apps/desk-reservations"', $html);
        $this->assertStringContainsString('Google calendar for desk bookings', $html);
        $this->assertStringContainsString("Leave it blank for no calendar events. This site's config file names a calendar, which is used while this field is blank.", $html);
        $this->assertStringContainsString("Find a calendar's id in Google Calendar: open the calendar's own Settings, then Integrate calendar, and copy the Calendar ID. It is checked against Google when you save it here.", $html);
    }

    public function testWithNoConfigCalendarBlankMeansNone(): void
    {
        $html = $this->module(admin: true)->rout_settings();

        $this->assertStringContainsString('Leave it blank for no calendar events.</p>', $html);
        $this->assertStringNotContainsString('config file', $html);
        $this->assertStringNotContainsString('placeholder=', $html);
    }

    /**
     * Rooms Admin's desk form never draws or writes the floor plan columns
     * (core 2.99.10 not_in_form): there they would post '' and save an
     * unplaced desk at 0,0 on every edit.
     */
    public function testTheDesksFormLeavesThePlanColumnsOut(): void
    {
        $source = SourceOf::method(DeskReservations::class, '__construct');

        $this->assertStringContainsString("'not_in_form' => ['plan_x', 'plan_y', 'plan_w', 'plan_h'],", $source);
        $this->assertSame(1, substr_count($source, "'not_in_form'"), 'on the desks definition only');
        $this->assertLessThan(strpos($source, "'holidays' => ["), strpos($source, "'not_in_form'"), 'inside the desks definition');
    }

    public function testASignedInNonAdminIsToldPlainly(): void
    {
        $html = $this->module()->rout_settings();

        $this->assertStringContainsString('Settings are for Desk Reservations admins.', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    /* ------------------------------------------------------------ helpers */

    private function settingsWrites(): array
    {
        return array_values(array_filter(
            $this->db->callsTo('insert'),
            static fn ($c) => str_contains($c['query'], 'INSERT INTO core_settings') && ($c['params']['k'] ?? '') === DeskReservations::CALENDAR_SETTING
        ));
    }

    /** Built without its constructor (NoRealCoreInTestsTest); trimmed from DayFormAndBookingTest::module(). */
    private function module(bool $admin = false, ?string $config = null): DeskReservations
    {
        $session = ['user_roles' => [3], 'user' => ['user_id' => 28]];

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            'FROM core_settings' => fn () => $this->setting === null
                ? []
                : [['setting_key' => DeskReservations::CALENDAR_SETTING, 'setting_value' => $this->setting]],
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date = :date' => [],
            'FROM DeskReservations_desks WHERE user_id = :for'                 => [],
            'FROM DeskReservations WHERE google_calendar_id = :token'          => ['DeskReservations_id' => 101],
            "FROM DeskReservations\n             WHERE date = :date AND DeskReservations_desks_id = :desk" => [],
            'FROM DeskReservations DR LEFT JOIN'                               => [],
            'WHERE DRd.user_id=:user_id'                                       => [],
            'FROM DeskReservations_desks DRd WHERE DRd.deleted=0'              => $this->desks,
            'JOIN DeskReservations_desks d ON'                                 => [],
            'FROM DeskReservations dr'                                         => [],
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date >= :start' => [],
            'FROM DeskReservations_desks WHERE DeskReservations_desks_id'      => fn () => $this->desks[0],
        ]);

        $this->core = $this->createMock(Core::class);
        $core = $this->core;
        $core->session = $session;
        $core->db = $this->db;
        $core->config = $config === null ? [] : ['api' => ['reservations_calendar_id' => $config]];
        $core->site = ['site_name' => 'Test Site'];
        $core->debug = false;

        $users = $this->createStub(User::class);
        $users->method('get_user_link')->willReturnCallback(fn ($id) => "<a class='user-{$id}'>u{$id}</a>");
        $users->method('get_user')->willReturnCallback(fn ($id) => ['user_first' => 'User', 'user_last' => (string) $id]);

        $this->google = $this->createMock(GoogleAPI::class);

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $this->db;
        $module->session = $session;
        $module->post = ['action' => 'ajax'];
        $module->get = [];
        $module->userObj = $users;
        $module->module_path = Paths::module('DeskReservations');
        $module->module_name = 'DeskReservations';
        $module->is_admin = $admin;
        $module->links = [
            'index'    => '/apps/desk-reservations',
            'settings' => '/apps/desk-reservations/m~/settings',
        ];

        foreach (['extUserObj' => $this->createStub(UsersExternal::class), 'google_obj' => $this->google] as $prop => $value) {
            (new ReflectionProperty(DeskReservations::class, $prop))->setValue($module, $value);
        }

        return $module;
    }
}
