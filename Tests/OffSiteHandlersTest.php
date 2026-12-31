<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries_modules\Google\GoogleAPI;
use estuaries\User;
use estuaries\UsersExternal;
use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\Paths;

if (!defined('DEFAULT_HOMEPAGE')) {
    define('DEFAULT_HOMEPAGE', '/');
}

/**
 * Off-Site through the page (DeskReservations 1.14.0): the day panel, saving
 * and removing, the grid's row, the desk-hours step when booking, and the
 * widget. Google is a mock; nothing here reaches the real calendar.
 */
#[AllowMockObjectsWithoutExpectations]
final class OffSiteHandlersTest extends TestCase
{
    private const DAY  = '2030-01-08';   // a Tuesday
    private const PAST = '2020-01-07';
    private const ME   = 7;

    private FakeDB $db;

    /** user_id => entry row, as DeskReservations_offsite would hold for DAY */
    private array $offsite = [];

    /** this person's desk bookings for DAY, as get_reservation() answers */
    private array $held = [];

    private bool $holiday = false;

    /** What the existing-row check in OffSite::save() finds. */
    private array $existing = [];

    /** user ids get_user() answers as "not found" (empty array), for finding 6's refusal. */
    private array $unknownUserIds = [];

    private function module(bool $admin = false, array $roles = [3]): DeskReservations
    {
        $session = ['user_roles' => $roles, 'user' => ['user_id' => self::ME]];
        $core = $this->createStub(Core::class);
        $core->session = $session;

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date = :date' => fn () => $this->holiday ? [['1' => 1]] : [],
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date >= :start' => [],
            'SELECT DeskReservations_offsite_id FROM DeskReservations_offsite' => fn () => $this->existing,
            'location, desk_from, desk_to, deleted FROM DeskReservations_offsite' => fn (array $p) => isset($this->offsite[$p['user']]) ? $this->offsite[$p['user']] + ['deleted' => 0] : [],
            'WHERE deleted = 0 AND `date` BETWEEN :from AND :to' => fn () => array_values(array_map(fn ($r) => $r + ['date' => self::DAY], $this->offsite)),
            'GROUP BY location' => [['location' => 'Horn Point Lab']],
            "AND `date` >= :today" => [],
            'FROM DeskReservations DR LEFT JOIN' => fn () => $this->held,
            'FROM DeskReservations_desks DRd WHERE DRd.deleted=0' => [
                ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'user_id' => 0, 'comments' => '',
                 'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0],
            ],
            'WHERE DRd.user_id=:user_id' => [],
            'JOIN DeskReservations_desks d ON' => [],
            'FROM DeskReservations dr' => [],
        ]);

        $users = $this->createStub(User::class);
        $users->method('get_user')->willReturnCallback(
            fn ($id) => in_array((int) $id, $this->unknownUserIds, true) ? [] : ['user_first' => 'Person', 'user_last' => (string) $id]
        );
        $users->method('user_drop')->willReturn('<select id="es_dr_off_person" name="offsite_user_id"></select>');

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $this->db;
        $module->session = $session;
        $module->post = ['action' => 'ajax'];
        $module->userObj = $users;
        $module->module_path = Paths::module('DeskReservations');
        $module->module_name = 'DeskReservations';
        $module->is_admin = $admin;
        $module->google_cal_id = 'cal-test';

        foreach (['extUserObj' => $this->createStub(UsersExternal::class), 'google_obj' => $this->createMock(GoogleAPI::class)] as $prop => $value) {
            (new ReflectionProperty(DeskReservations::class, $prop))->setValue($module, $value);
        }

        return $module;
    }

    private function writes(string $method): array
    {
        return array_values(array_filter($this->db->callsTo($method), fn ($c) => str_contains($c['query'], 'DeskReservations_offsite')));
    }

    /* ---------------------------------------------------------------- panel */

    public function testThePanelListsTheDayAndEscapesWhereTheyAre(): void
    {
        $this->offsite = [3 => ['user_id' => 3, 'location' => '<b>Horn Point</b>', 'desk_from' => null, 'desk_to' => null]];

        $html = $this->module()->offsite_panel([], ['date' => self::DAY]);

        self::assertStringContainsString('id="es_dr_offsite_panel"', $html);
        self::assertStringContainsString('Person 3', $html);
        self::assertStringContainsString('&lt;b&gt;Horn Point&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>Horn Point</b>', $html);
        self::assertStringContainsString('id="es_dr_off_location"', $html);
        self::assertStringContainsString('<option value="Horn Point Lab">', $html, 'recent places are offered');
        self::assertStringNotContainsString('id="es_dr_off_from"', $html, 'no desk that day, so no hours');
        self::assertStringNotContainsString('id="es_dr_off_person"', $html, 'only an admin picks a person');
    }

    public function testThePanelAsksForDeskHoursWhenTheyHaveADesk(): void
    {
        $this->held = [['DeskReservations_id' => 40, 'DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A']];

        $html = $this->module()->offsite_panel([], ['date' => self::DAY]);

        self::assertStringContainsString('id="es_dr_off_from"', $html);
        self::assertStringContainsString('value="08:00"', $html);
        self::assertStringContainsString('value="17:00"', $html);
        self::assertStringContainsString('0101-A', $html);
    }

    public function testAnAdminGetsThePersonPicker(): void
    {
        self::assertStringContainsString('id="es_dr_off_person"', $this->module(admin: true)->offsite_panel([], ['date' => self::DAY]));
    }

    public function testAPastDayShowsTheListWithoutTheForm(): void
    {
        $html = $this->module()->offsite_panel([], ['date' => self::PAST]);

        self::assertStringNotContainsString('id="es_dr_offsite_form"', $html);
        self::assertStringContainsString('has passed', $html);
    }

    public function testThePanelCarriesTheCsrfField(): void
    {
        self::assertStringContainsString('{{ csrf_field }}', (string) file_get_contents(Paths::module('DeskReservations') . '/assets/templates/offsite-panel.twig'));
    }

    /** A CSRF-carrying form must never be able to submit its token in a URL. */
    public function testThePanelFormPosts(): void
    {
        $html = $this->module()->offsite_panel([], ['date' => self::DAY]);

        self::assertMatchesRegularExpression('/<form id="es_dr_offsite_form"[^>]*\bmethod="post"/', $html);
    }

    /* ----------------------------------------------------------------- save */

    public function testSavingYourOwnEntryWritesItAndRedrawsTheWeek(): void
    {
        $answer = json_decode($this->module()->save_offsite([], ['date' => self::DAY, 'location' => '  Horn   Point Lab ']), true);

        self::assertSame('success', $answer['message']['type']);
        self::assertArrayHasKey('table', $answer);
        $insert = $this->writes('insert')[0];
        self::assertSame(self::ME, $insert['params']['user']);
        self::assertSame(self::ME, $insert['params']['submitter']);
        self::assertSame('Horn Point Lab', $insert['params']['location']);
        self::assertNull($insert['params']['from']);
    }

    public function testSomeoneElsesIdIsIgnoredUnlessAnAdminSendsIt(): void
    {
        $this->module()->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis', 'offsite_user_id' => 3]);
        self::assertSame(self::ME, $this->writes('insert')[0]['params']['user']);

        $this->module(admin: true)->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis', 'offsite_user_id' => 3]);
        $insert = $this->writes('insert')[0];
        self::assertSame(3, $insert['params']['user']);
        self::assertSame(self::ME, $insert['params']['submitter']);
    }

    /**
     * Finding 6: offsite_user_id is not trusted just because it is a positive
     * int from an admin — get_user() has to find a real account.
     */
    public function testSaveRefusesAnAdminNamingAnUnknownPerson(): void
    {
        $this->unknownUserIds = [3];

        $answer = json_decode($this->module(admin: true)->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis', 'offsite_user_id' => 3]), true);

        self::assertStringContainsString('could not be found', $answer['message']['text']);
        self::assertSame([], $this->writes('insert'));
        self::assertSame([], $this->writes('update'));
    }

    public function testRemoveRefusesAnAdminNamingAnUnknownPerson(): void
    {
        $this->unknownUserIds = [3];

        $answer = json_decode($this->module(admin: true)->remove_offsite([], ['date' => self::DAY, 'offsite_user_id' => 3]), true);

        self::assertStringContainsString('could not be found', $answer['message']['text']);
        self::assertSame([], $this->writes('update'));
    }

    public function testPanelRefusesAnAdminNamingAnUnknownPerson(): void
    {
        $this->unknownUserIds = [3];

        $html = $this->module(admin: true)->offsite_panel([], ['date' => self::DAY, 'offsite_user_id' => 3]);

        self::assertStringContainsString('could not be found', $html);
    }

    public static function refusals(): array
    {
        return [
            'no place'     => [['location' => '   '], 'Say where'],
            'past day'     => [['date' => self::PAST], 'has passed'],
            'a weekend'    => [['date' => '2030-01-12'], 'not a day on the desk grid'],
            'not a date'   => [['date' => 'tomorrow'], 'not a day on the desk grid'],
        ];
    }

    /** @dataProvider-like: each refusal writes nothing and says why */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testARefusedSaveWritesNothingAndSaysWhy(array $override, string $says): void
    {
        $answer = $this->module()->save_offsite([], $override + ['date' => self::DAY, 'location' => 'Annapolis']);

        self::assertStringContainsString($says, $answer);
        self::assertSame([], $this->writes('insert'));
        self::assertSame([], $this->writes('update'));
    }

    public function testAHolidayIsRefused(): void
    {
        $this->holiday = true;

        self::assertStringContainsString('closed that day', $this->module()->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis']));
        self::assertSame([], $this->writes('insert'));
    }

    public function testWithADeskTheHoursAreRequiredAndChecked(): void
    {
        $this->held = [['DeskReservations_id' => 40, 'DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A']];

        $missing = json_decode($this->module()->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis']), true);
        self::assertStringContainsString('from and a to', $missing['panel']);

        $backwards = json_decode($this->module()->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis', 'desk_from' => '17:00', 'desk_to' => '08:00']), true);
        self::assertStringContainsString('earlier', $backwards['panel']);
        self::assertSame([], $this->writes('insert'));

        $this->module()->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']);
        $insert = $this->writes('insert')[0];
        self::assertSame(['13:00', '16:30'], [$insert['params']['from'], $insert['params']['to']]);
    }

    public function testWithoutADeskPostedHoursAreDropped(): void
    {
        $this->module()->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']);

        $insert = $this->writes('insert')[0];
        self::assertNull($insert['params']['from']);
        self::assertNull($insert['params']['to']);
    }

    public function testSignedOutIsAskedToSignIn(): void
    {
        $module = $this->module(roles: []);
        $module->session['user']['user_id'] = 0;

        self::assertStringContainsString('signed_out', $module->save_offsite([], ['date' => self::DAY, 'location' => 'Annapolis']));
        self::assertSame([], $this->writes('insert'));
    }

    /* --------------------------------------------------------------- remove */

    public function testRemovingYourOwnLeavesTheDeskAlone(): void
    {
        $answer = json_decode($this->module()->remove_offsite([], ['date' => self::DAY]), true);

        self::assertSame('success', $answer['message']['type']);
        $update = $this->writes('update')[0];
        self::assertSame(['user' => self::ME, 'date' => self::DAY], $update['params']);
        self::assertSame([], array_values(array_filter($this->db->callsTo('delete'), fn ($c) => str_contains($c['query'], 'DeskReservations '))));
    }

    public function testANonAdminCannotRemoveSomeoneElses(): void
    {
        $this->module()->remove_offsite([], ['date' => self::DAY, 'offsite_user_id' => 3]);

        self::assertSame(self::ME, $this->writes('update')[0]['params']['user']);
    }

    public function testAPastDayCannotBeRemoved(): void
    {
        self::assertStringContainsString('has passed', $this->module()->remove_offsite([], ['date' => self::PAST]));
        self::assertSame([], $this->writes('update'));
    }

    /* ----------------------------------------------------------------- grid */

    private function grid(): string
    {
        return $this->module()->week_table([['date' => self::DAY, 'holiday' => false]], ['user_id' => self::ME]);
    }

    private function offCell(string $html): string
    {
        self::assertSame(1, preg_match('~<button[^>]*data-desk-id="offsite"[^>]*>.*?</button>~s', $html, $m), 'no off-site cell');

        return $m[0];
    }

    private function deskCell(string $html, int $desk_id = 1): string
    {
        self::assertSame(1, preg_match('~<button[^>]*data-desk-id="' . $desk_id . '"[^>]*>.*?</button>~s', $html, $m), 'no desk cell');

        return $m[0];
    }

    public function testNobodyOffSiteIsAnAddButton(): void
    {
        $cell = $this->offCell($this->grid());

        self::assertStringContainsString('es_dr_off-add', $cell);
        self::assertStringContainsString('Add', $cell);
        self::assertStringContainsString('data-date="' . self::DAY . '"', $cell);
    }

    public function testOthersOffSiteShowsTheCountAndFirstNames(): void
    {
        $this->offsite = [3 => ['user_id' => 3, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null],
                          4 => ['user_id' => 4, 'location' => 'Home', 'desk_from' => null, 'desk_to' => null]];

        $cell = $this->offCell($this->grid());

        self::assertStringContainsString('es_dr_off-some', $cell);
        self::assertStringContainsString('2 off-site', $cell);
        self::assertStringContainsString('Person, Person', $cell);
    }

    public function testYouOffSiteIsMarkedAsYours(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null]];

        $cell = $this->offCell($this->grid());

        self::assertStringContainsString('es_dr_off-you', $cell);
        self::assertStringContainsString('fa-check', $cell);
        //the accessible name reads "...Off-Site: You...": the check icon's
        //own markup sits between the two spans, so this is checked as two
        //pieces rather than one literal substring.
        self::assertStringContainsString('Off-Site: ', $cell);
        self::assertStringContainsString('<span class="es_dr_short">You</span>', $cell);
    }

    /** Only you off-site: the place is spoken, since cell.names is aria-hidden (finding 5). */
    public function testYouAloneOffSiteNamesThePlaceToScreenReaders(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null]];

        $cell = $this->offCell($this->grid());

        self::assertStringContainsString('<span class="es_dr_sr">, at Horn Point Lab. Select to see or change.</span>', $cell);
    }

    /** Grammar (finding 2): "with 1 other", never "with 1 others". */
    public function testYouOffSiteWithExactlyOneOtherSaysOneOtherNotOthers(): void
    {
        $this->offsite = [
            self::ME => ['user_id' => self::ME, 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null],
            3        => ['user_id' => 3, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null],
        ];

        $cell = $this->offCell($this->grid());

        self::assertStringContainsString(', with 1 other.', $cell);
        self::assertStringNotContainsString(', with 1 others', $cell);
    }

    public function testYouOffSiteWithTwoOthersSaysOthersPlural(): void
    {
        $this->offsite = [
            self::ME => ['user_id' => self::ME, 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null],
            3        => ['user_id' => 3, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null],
            4        => ['user_id' => 4, 'location' => 'Home', 'desk_from' => null, 'desk_to' => null],
        ];

        $cell = $this->offCell($this->grid());

        self::assertStringContainsString(', with 2 others.', $cell);
    }

    public function testThePlaceIsEscapedInTheGrid(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => '<script>x()</script>', 'desk_from' => null, 'desk_to' => null]];

        $html = $this->grid();

        self::assertStringNotContainsString('<script>x()</script>', $html);
    }

    public function testAHolidayAndAPastDayHaveNothingToAdd(): void
    {
        $closed = $this->module()->week_table([['date' => self::DAY, 'holiday' => true]], ['user_id' => self::ME]);
        self::assertSame(0, preg_match('~data-desk-id="offsite"~', $closed));

        $past = $this->module()->week_table([['date' => self::PAST, 'holiday' => false]], ['user_id' => self::ME]);
        $cell = $this->offCell($past);
        self::assertStringContainsString('es_dr_off-none', $cell);
        self::assertStringContainsString('aria-disabled="true"', $cell);
    }

    public function testADeskCellShowsTheHoursOfSomeoneAlsoOffSite(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => '13:00:00', 'desk_to' => '16:30:00']];
        $module = $this->module();
        $this->db->answerByQuery(['FROM DeskReservations dr' => [['date' => self::DAY, 'DeskReservations_desks_id' => 1, 'user_id' => self::ME, 'users_external_id' => null, 'submitter_user_id' => self::ME]]]);

        $html = $module->week_table([['date' => self::DAY, 'holiday' => false]], ['user_id' => self::ME]);

        self::assertStringContainsString('1–4:30', $html);
        self::assertStringContainsString('1:00 PM to 4:30 PM', $html);

        //spoken order (finding 7): before + short + hours + after. It used
        //to read "...Select to cancel., at the desk 1:00 PM to 4:30 PM" —
        //the hours AFTER the sentence that ends the cell.
        $cell   = $this->deskCell($html, 1);
        $before = strpos($cell, 'Booked for');
        $short  = strpos($cell, 'Person 7');
        $hours  = strpos($cell, '1:00 PM to 4:30 PM');
        $after  = strpos($cell, 'Select to cancel');
        self::assertNotFalse($before);
        self::assertNotFalse($short);
        self::assertNotFalse($hours);
        self::assertNotFalse($after);
        self::assertLessThan($short, $before, 'before comes first');
        self::assertLessThan($hours, $short, 'then the short word');
        self::assertLessThan($after, $hours, 'then the hours, then after');
    }

    /* -------------------------------------------------------------- booking */

    private function book(DeskReservations $m, array $extra = []): array
    {
        $this->db->answerByQuery([
            'FROM DeskReservations_desks WHERE DeskReservations_desks_id' => ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'user_id' => 0, 'deleted' => 0, 'can_reserve_whole_office' => 0],
            'FROM DeskReservations_desks WHERE user_id = :for' => [],
            "FROM DeskReservations\n             WHERE date = :date AND DeskReservations_desks_id = :desk" => [],
            'FROM DeskReservations WHERE google_calendar_id = :token' => ['DeskReservations_id' => 101],
        ]);
        (new ReflectionProperty(DeskReservations::class, 'google_obj'))->getValue($m)->method('set_event')->willReturn('evt1');

        return (array) json_decode($m->add_room_reservation([], $extra + ['deskreservations_desks_id' => 1, 'date' => self::DAY, 'add_reservation' => 'add_reservation', 'user_id' => self::ME]), true);
    }

    public function testBookingWhileOffSiteAsksForTheHoursFirstAndClaimsNothing(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null]];

        $answer = $this->book($this->module());

        self::assertArrayHasKey('need_hours', $answer);
        self::assertStringContainsString('id="es_dr_hours_form"', $answer['need_hours']);
        self::assertStringContainsString('value="08:00"', $answer['need_hours']);
        self::assertMatchesRegularExpression('/<form id="es_dr_hours_form"[^>]*\bmethod="post"/', $answer['need_hours']);
        self::assertSame([], array_values(array_filter($this->db->callsTo('insert'), fn ($c) => str_contains($c['query'], 'INSERT IGNORE INTO DeskReservations'))));
    }

    public function testBadHoursAskAgainWithTheReason(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null]];

        $answer = $this->book($this->module(), ['desk_from' => '17:00', 'desk_to' => '08:00']);

        self::assertStringContainsString('earlier', $answer['need_hours']);
    }

    public function testGoodHoursBookAndAreWrittenOntoTheEntry(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => null, 'desk_to' => null]];

        $answer = $this->book($this->module(), ['desk_from' => '13:00', 'desk_to' => '16:30']);

        self::assertSame('success', $answer['message']['type']);
        $hours = array_values(array_filter($this->writes('update'), fn ($c) => str_contains($c['query'], 'SET desk_from = :from')));
        self::assertSame(['from' => '13:00', 'to' => '16:30', 'user' => self::ME, 'date' => self::DAY], $hours[0]['params']);
    }

    /**
     * Finding 1 (Kevin, 2026-11-20): moving to a new desk while off-site with
     * hours already saved books at once, with no need_hours step, and keeps
     * the saved hours.
     */
    public function testMovingDesksWhileOffSiteWithSavedHoursBooksWithoutAsking(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']];
        //a desk in a DIFFERENT room than the one being booked, and not a
        //whole-office desk: moving desks deletes it, the ordinary way.
        $this->held = [['DeskReservations_id' => 50, 'DeskReservations_desks_id' => 2, 'room_number' => '0102', 'desk_number' => 'B', 'date' => self::DAY,
            'can_reserve_whole_office' => 0, 'google_calendar_id' => 'evt_old', 'user_id' => self::ME, 'users_external_id' => null]];
        $m = $this->module();
        (new ReflectionProperty(DeskReservations::class, 'google_obj'))->getValue($m)->method('delete_calendar_event')->willReturn(true);

        $answer = $this->book($m);

        self::assertArrayNotHasKey('need_hours', $answer);
        self::assertSame('success', $answer['message']['type']);
        $hours = array_values(array_filter($this->writes('update'), fn ($c) => str_contains($c['query'], 'SET desk_from = :from')));
        self::assertSame(['from' => '13:00', 'to' => '16:30', 'user' => self::ME, 'date' => self::DAY], $hours[0]['params']);
    }

    /**
     * Finding 1b: taking the second desk of a whole office while off-site
     * with saved hours — also no need_hours, and the first desk is kept
     * (can_reserve_whole_office, same room as the one being booked).
     */
    public function testTakingTheSecondDeskOfAWholeOfficeWhileOffSiteKeepsSavedHours(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']];
        //same room_number as the desk being booked (0101), so the office
        //counts as "whole" and the first desk is NOT removed.
        $this->held = [['DeskReservations_id' => 50, 'DeskReservations_desks_id' => 2, 'room_number' => '0101', 'desk_number' => 'B', 'date' => self::DAY,
            'can_reserve_whole_office' => 1, 'google_calendar_id' => 'evt_old', 'user_id' => self::ME, 'users_external_id' => null]];
        $m = $this->module();

        $answer = $this->book($m);

        self::assertArrayNotHasKey('need_hours', $answer);
        self::assertSame('success', $answer['message']['type']);
        self::assertSame(
            [],
            array_values(array_filter($this->db->callsTo('delete'), fn ($c) => str_contains($c['query'], 'DeskReservations_id=:id2delete'))),
            'the whole-office desk is kept, not deleted'
        );
        $hours = array_values(array_filter($this->writes('update'), fn ($c) => str_contains($c['query'], 'SET desk_from = :from')));
        self::assertSame(['from' => '13:00', 'to' => '16:30', 'user' => self::ME, 'date' => self::DAY], $hours[0]['params']);
    }

    /** Finding 1: posted hours still win over hours already saved. */
    public function testPostedHoursOverrideSavedOnesWhenMovingDesks(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']];
        $this->held = [['DeskReservations_id' => 50, 'DeskReservations_desks_id' => 2, 'room_number' => '0102', 'desk_number' => 'B', 'date' => self::DAY,
            'can_reserve_whole_office' => 0, 'google_calendar_id' => 'evt_old', 'user_id' => self::ME, 'users_external_id' => null]];
        $m = $this->module();
        (new ReflectionProperty(DeskReservations::class, 'google_obj'))->getValue($m)->method('delete_calendar_event')->willReturn(true);

        $answer = $this->book($m, ['desk_from' => '09:00', 'desk_to' => '12:00']);

        self::assertArrayNotHasKey('need_hours', $answer);
        $hours = array_values(array_filter($this->writes('update'), fn ($c) => str_contains($c['query'], 'SET desk_from = :from')));
        self::assertSame(['from' => '09:00', 'to' => '12:00', 'user' => self::ME, 'date' => self::DAY], $hours[0]['params']);
    }

    public function testBookingWhenNotOffSiteIsUnchanged(): void
    {
        $answer = $this->book($this->module());

        self::assertArrayNotHasKey('need_hours', $answer);
        self::assertSame('success', $answer['message']['type']);
        self::assertSame([], $this->writes('update'));
    }

    public function testCancellingTheDeskClearsTheHoursAndKeepsTheEntry(): void
    {
        $this->offsite = [self::ME => ['user_id' => self::ME, 'location' => 'Annapolis', 'desk_from' => '13:00', 'desk_to' => '16:30']];
        $this->held = [['DeskReservations_id' => 40, 'DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'google_calendar_id' => 'evt1', 'date' => self::DAY, 'user_id' => self::ME, 'users_external_id' => null]];
        $m = $this->module();
        (new ReflectionProperty(DeskReservations::class, 'google_obj'))->getValue($m)->method('delete_calendar_event')->willReturn(true);
        $this->db->answerByQuery(['FROM DeskReservations_desks WHERE DeskReservations_desks_id' => ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'user_id' => 0, 'deleted' => 0, 'can_reserve_whole_office' => 0]]);

        $m->add_room_reservation([], ['deskreservations_desks_id' => 1, 'date' => self::DAY, 'add_reservation' => '', 'user_id' => self::ME]);

        $clear = array_values(array_filter($this->writes('update'), fn ($c) => str_contains($c['query'], 'SET desk_from = :from')));
        self::assertSame(['from' => null, 'to' => null, 'user' => self::ME, 'date' => self::DAY], $clear[0]['params']);
        self::assertSame([], array_values(array_filter($this->writes('update'), fn ($c) => str_contains($c['query'], 'deleted = 1'))), 'the entry stays');
    }

    /* --------------------------------------------------------------- widget */

    public function testTheWidgetMixesDeskAndOffSiteDaysInDateOrder(): void
    {
        $m = $this->module();
        $m->is_user = true;
        $this->db->answerByQuery([
            'JOIN DeskReservations_desks d ON' => [['DeskReservations_id' => 1, 'date' => '2030-01-09', 'user_id' => self::ME, 'users_external_id' => null, 'DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A']],
            'AND `date` >= :today' => [['date' => '2030-01-08', 'location' => 'Horn <i>Point</i>']],
        ]);

        $html = $m->widget();

        $off  = strpos($html, 'Off-site: Horn &lt;i&gt;Point&lt;/i&gt;');
        $desk = strpos($html, '0101-A');
        self::assertNotFalse($off);
        self::assertNotFalse($desk);
        self::assertLessThan($desk, $off, 'the 8th before the 9th');
    }

    public function testTheWidgetSaysThereIsMoreWhenOffSiteDaysOverflow(): void
    {
        $m = $this->module();
        $m->is_user = true;
        //Seven off-site rows, all future weekdays in 2030
        $away = [
            ['date' => '2030-01-08', 'location' => 'Place 1'],
            ['date' => '2030-01-09', 'location' => 'Place 2'],
            ['date' => '2030-01-10', 'location' => 'Place 3'],
            ['date' => '2030-01-11', 'location' => 'Place 4'],
            ['date' => '2030-01-14', 'location' => 'Place 5'],
            ['date' => '2030-01-15', 'location' => 'Place 6'],
            ['date' => '2030-01-16', 'location' => 'Place 7'],
        ];
        $this->db->answerByQuery([
            'JOIN DeskReservations_desks d ON' => [],
            'AND `date` >= :today' => $away,
        ]);

        $html = $m->widget();

        $offsite_count = substr_count($html, 'Off-site:');
        self::assertSame(6, $offsite_count, 'widget shows exactly 6 off-site entries');
        self::assertStringContainsString('es_dr_widget_more', $html, 'more indicator present');
    }
}
