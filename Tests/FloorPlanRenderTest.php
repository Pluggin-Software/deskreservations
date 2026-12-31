<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries_modules\Google\GoogleAPI;
use estuaries\Settings;
use estuaries\User;
use estuaries\UsersExternal;
use estuaries_modules\DeskReservations\DeskReservations;
use estuaries_modules\DeskReservations\FloorPlan;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\Paths;

if (!defined('DEFAULT_HOMEPAGE')) {
    define('DEFAULT_HOMEPAGE', '/');
}

/**
 * The floor plan drawn from each desk's saved position (1.16.0): the site's
 * own picture from Settings, desks placed in percent of it, and nothing at
 * all (or, for an admin, a way to add one) when there is no picture.
 *
 * Rendered through week_table() with the DayFormAndBookingTest fixtures and a
 * faked core_settings. Google is a stub; nothing here books anything.
 */
final class FloorPlanRenderTest extends TestCase
{
    private const DATE = '2030-01-07';

    /** core_settings rows, key => value. */
    private array $settings = [];

    /** What the week's bookings query answers. */
    private array $day_bookings = [];

    /** Dates the office is closed. */
    private array $closed = [];

    private array $saved_session = [];

    /** Two desks placed, one not. */
    private array $desks = [
        ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0,
         'plan_x' => '10.000', 'plan_y' => '20.000', 'plan_w' => '8.000', 'plan_h' => '10.000'],
        ['DeskReservations_desks_id' => 2, 'room_number' => '0101', 'desk_number' => 'B', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0,
         'plan_x' => '30.000', 'plan_y' => '20.000', 'plan_w' => '8.000', 'plan_h' => '10.000'],
        ['DeskReservations_desks_id' => 3, 'room_number' => '0102', 'desk_number' => 'C', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0,
         'plan_x' => null, 'plan_y' => null, 'plan_w' => null, 'plan_h' => null],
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

    private function withImage(): void
    {
        $this->settings[DeskReservations::PLAN_IMAGE] = '/assets/uploads/desk-plan/a.png';
        $this->settings[DeskReservations::PLAN_RATIO] = '0.5';
    }

    /* ------------------------------------------------------------ no picture */

    public function testNoPictureDrawsNoPlanForStaff(): void
    {
        $out = $this->week(admin: false);

        $this->assertStringNotContainsString('<figure id="map"', $out);
        $this->assertStringNotContainsString('Desk locations as text', $out);
        $this->assertStringNotContainsString('Add a floor plan', $out);
        $this->assertStringNotContainsString('data-plan-arrange', $out);
        $this->assertStringNotContainsString('es_dr_plan_unplaced', $out);
    }

    public function testNoPictureOffersAnAdminAWayToAddOne(): void
    {
        $this->settings[DeskReservations::PLAN_CAPTION] = 'Cap & tion';

        $out = $this->week(admin: true);

        $this->assertStringNotContainsString('<figure id="map"', $out);
        $this->assertStringNotContainsString('Desk locations as text', $out);
        $this->assertMatchesRegularExpression('#<div class="es_dr_plan_empty"[^>]*>\s*<p>No floor plan yet\. Add a picture of your office and place the desks on it\.</p>#', $out);
        $this->assertMatchesRegularExpression('#<button type="button" class="[^"]*" data-plan-arrange>Add a floor plan</button>#', $out);
        //what the editor (Task 5) needs, on the empty panel
        $this->assertMatchesRegularExpression('#<div class="es_dr_plan_empty" data-caption="Cap &amp; tion" data-text="" data-alt="">#', $out);
        $this->assertStringContainsString('<template id="es_dr_plan_unplaced">', $out);
    }

    /**
     * A desk that already has a saved position from before there was any
     * picture at all (1.16.1) is not lost: es_dr_plan_placed carries it, so
     * the editor can draw it once a picture is added.
     */
    public function testAPlacedTemplateCarriesPositionsForDesksWithNoPictureYet(): void
    {
        $out = $this->week(admin: true);

        $this->assertMatchesRegularExpression(
            '#<template id="es_dr_plan_placed">\s*<li data-desk-id="1" data-rank="0" data-label="0101A" data-x="10" data-y="20" data-w="8" data-h="10"></li>\s*<li data-desk-id="2" data-rank="1" data-label="0101B" data-x="30" data-y="20" data-w="8" data-h="10"></li>\s*</template>#',
            $out
        );
    }

    /* ------------------------------------------------------------ the picture */

    public function testThePictureAndPlacedDesksAreDrawnInViewBoxUnits(): void
    {
        $this->withImage();

        $out = $this->week();

        $this->assertStringContainsString('<image class="es_dr_plan_img" href="/assets/uploads/desk-plan/a.png" x="0" y="0" width="100" height="50" preserveAspectRatio="none"/>', $out);
        $this->assertMatchesRegularExpression('#<svg class="es_dr_plan" viewBox="0 0 100 50" role="img" aria-labelledby="es_dr_plan_title es_dr_plan_desc" data-col="1" data-ratio="0.5">#', $out);
        $this->assertStringContainsString('<rect x="10" y="10" width="8" height="5" rx="0.8"/>', $out);
        $this->assertStringContainsString('<rect x="30" y="10" width="8" height="5" rx="0.8"/>', $out);
        $this->assertSame(2, preg_match_all('/<g class="es_dr_plan_desk /', $out), 'the unplaced desk is not drawn');
        $this->assertDoesNotMatchRegularExpression('#<g [^>]*data-desk-id="3"#', $out);
        $this->assertStringContainsString('<text x="14" y="12.5">0101A</text>', $out);
    }

    public function testEachDeskCarriesItsPositionInPercentForTheEditor(): void
    {
        $this->withImage();

        $g = $this->planDesk($this->week(), '1');

        $this->assertStringContainsString('data-x="10" data-y="20" data-w="8" data-h="10"', $g);
    }

    /**
     * A placed desk's rank (1.16.1) — its place in the Desks list — lets the
     * editor put a desk taken off the plan during a session back in that
     * order, rather than always at the end of the tray.
     */
    public function testEachPlacedDeskCarriesItsRankForTheEditor(): void
    {
        $this->withImage();

        $g = $this->planDesk($this->week(), '1');

        $this->assertStringContainsString('data-rank="0"', $g);
    }

    public function testEachDeskCarriesItsStateForEachDay(): void
    {
        $this->withImage();
        $this->day_bookings = [['DeskReservations_desks_id' => 1, 'user_id' => 28, 'users_external_id' => null]];
        $this->closed = ['2030-01-09'];

        $out = $this->week();

        $g = $this->planDesk($out, '1');
        $this->assertStringContainsString('class="es_dr_plan_desk es_dr_mine"', $g);
        $this->assertStringContainsString('data-s1="mine"', $g);
        $this->assertStringContainsString('data-s2="free"', $g);
        $this->assertStringContainsString('data-s3="closed"', $g);
        $this->assertStringContainsString('data-s1="free"', $this->planDesk($out, '2'));
    }

    public function testTheTextVersionIsWrittenFromThePositions(): void
    {
        $this->withImage();

        $out = $this->week();

        $expected = FloorPlan::text(
            [['id' => 1, 'label' => '0101A', 'x' => 10.0, 'y' => 20.0, 'w' => 8.0, 'h' => 10.0],
             ['id' => 2, 'label' => '0101B', 'x' => 30.0, 'y' => 20.0, 'w' => 8.0, 'h' => 10.0]],
            ['0102C']
        );
        $this->assertStringContainsString('<summary>Desk locations as text</summary>', $out);
        $this->assertStringContainsString('<p>' . str_replace("\n", "<br />\n", $expected) . '</p>', $out);
        $this->assertStringContainsString('Not on the plan: 0102C.', $out);
        $this->assertStringNotContainsString('<ul>', explode('<details class="es_dr_map_text">', $out)[1]);
    }

    /**
     * A saved text still gets the generated "Not on the plan" line appended
     * (1.16.1), for whichever desks are not placed right now, so a desk
     * added later is never silently missing from it.
     */
    public function testAWrittenTextVersionIsPrintedEscapedAndGetsTheUnplacedLineAppended(): void
    {
        $this->withImage();
        $this->settings[DeskReservations::PLAN_TEXT] = "Front <b>row</b>\nBack row";

        $out = $this->week();

        $this->assertStringContainsString(
            '<p>Front &lt;b&gt;row&lt;/b&gt;<br />' . "\n" . 'Back row<br />' . "\n" . 'Not on the plan: 0102C.</p>',
            $out
        );
    }

    /** The saved text already ends with that identical line: it is not doubled. */
    public function testASavedTextAlreadyEndingWithTheUnplacedLineIsNotDuplicated(): void
    {
        $this->withImage();
        $this->settings[DeskReservations::PLAN_TEXT] = "Custom layout notes.\nNot on the plan: 0102C.";

        $out = $this->week();

        $this->assertSame(1, substr_count($out, 'Not on the plan: 0102C.'));
    }

    /** Every desk placed: nothing is appended at all, saved text or generated. */
    public function testNothingIsAppendedWhenEveryDeskIsPlaced(): void
    {
        $this->withImage();
        $this->desks[2]['plan_x'] = '50.000';
        $this->desks[2]['plan_y'] = '10.000';
        $this->desks[2]['plan_w'] = '8.000';
        $this->desks[2]['plan_h'] = '10.000';
        $this->settings[DeskReservations::PLAN_TEXT] = 'Every desk is placed.';

        $out = $this->week();

        $this->assertStringContainsString('<p>Every desk is placed.</p>', $out);
        $this->assertStringNotContainsString('Not on the plan', $out);
    }

    public function testTheCaptionIsPrintedEscapedAndOnlyWhenSet(): void
    {
        $this->withImage();
        $this->assertStringNotContainsString('<figcaption', $this->week());

        Settings::forget();
        $this->settings[DeskReservations::PLAN_CAPTION] = 'Kitchen <i>not</i> shown';
        $this->assertStringContainsString('<figcaption class="es_dr_plan_caption">Kitchen &lt;i&gt;not&lt;/i&gt; shown</figcaption>', $this->week());
    }

    public function testTheAltTextDefaultsAndCanBeSet(): void
    {
        $this->withImage();
        $this->assertStringContainsString('<title id="es_dr_plan_title">Office floor plan</title>', $this->week());

        Settings::forget();
        $this->settings[DeskReservations::PLAN_ALT] = 'Second floor & annex';
        $this->assertStringContainsString('<title id="es_dr_plan_title">Second floor &amp; annex</title>', $this->week());
    }

    public function testThePlanIsALabelledImageWithNoTabStop(): void
    {
        $this->withImage();

        $out = $this->week();

        $this->assertStringContainsString('<desc id="es_dr_plan_desc">Monday, January 7: 3 of 3 desks free.', $out);
        $this->assertDoesNotMatchRegularExpression('/<svg.*?(tabindex|<a |<button).*?<\/svg>/s', $out, 'no tab stop on the plan');
        $this->assertStringNotContainsString('es_dr_plan_wildlife', $out);
        $this->assertStringNotContainsString('es_dr_plan_wall', $out);
        $this->assertStringNotContainsString('Hallway', $out);
    }

    public function testAPastDayIsDescribedAsPast(): void
    {
        $this->withImage();

        $this->assertStringContainsString(': a day that has passed.', $this->week(date: '2020-01-06'));
    }

    /* ------------------------------------------------------------ arranging */

    public function testOnlyAnAdminCanArrange(): void
    {
        $this->withImage();

        $staff = $this->week(admin: false);
        $this->assertStringNotContainsString('data-can-arrange', $staff);
        $this->assertStringNotContainsString('data-plan-arrange', $staff);
        $this->assertStringNotContainsString('es_dr_plan_unplaced', $staff);
        $this->assertStringNotContainsString('data-caption', $staff);

        Settings::forget();
        $admin = $this->week(admin: true);
        $this->assertMatchesRegularExpression('#<svg class="es_dr_plan" [^>]*data-ratio="0.5" data-can-arrange>#', $admin);
        $this->assertStringContainsString('<button type="button" class="btn btn-default es_dr_plan_arrange" data-plan-arrange>Arrange plan</button>', $admin);
    }

    public function testAnAdminGetsWhatTheEditorNeeds(): void
    {
        $this->withImage();
        $this->settings[DeskReservations::PLAN_CAPTION] = 'A "caption"';
        $this->settings[DeskReservations::PLAN_TEXT] = "Line <1>\nLine 2";

        $out = $this->week(admin: true);

        $this->assertStringContainsString('<figure id="map" class="es_dr_plan_fig" data-caption="A &quot;caption&quot;" data-text="Line &lt;1&gt;' . "\n" . 'Line 2" data-alt="">', $out);
        $this->assertMatchesRegularExpression('#<template id="es_dr_plan_unplaced">\s*<li data-desk-id="3" data-rank="2" data-label="0102C">0102C</li>\s*</template>#', $out);
    }

    /** A word desk number over 5 characters takes the small type in the tray too (FloorPlan::label). */
    public function testATrayDeskSaysWhenItsLabelIsLong(): void
    {
        $this->withImage();
        $this->desks[2]['desk_number'] = 'Reception';

        $out = $this->week(admin: true);

        $this->assertStringContainsString('<li data-desk-id="3" data-rank="2" data-label="Reception" data-long="1">Reception</li>', $out);
    }

    /* --------------------------------------------- the key's link to it */

    /**
     * The key's "Floor plan is under the table" link points at #map, which
     * the week table draws only when there is a picture; with none, the link
     * would lead nowhere, so it is not drawn.
     */
    public function testTheKeyLinksToThePlanOnlyWhenThereIsOne(): void
    {
        $template = Paths::module('DeskReservations') . '/assets/templates/content-dashboard.twig';

        $with    = \estuaries\Templater::fill_template($template, null, ['has_plan' => true]);
        $without = \estuaries\Templater::fill_template($template, null, ['has_plan' => false]);

        $this->assertStringContainsString('href="#map"', $with);
        $this->assertStringContainsString('is under the table', $with);
        $this->assertStringNotContainsString('href="#map"', $without);
        $this->assertStringNotContainsString('is under the table', $without);
    }

    public function testThePageSaysWhetherThereIsAPlanFromThePictureSetting(): void
    {
        $source = \Tests\Support\SourceOf::method(DeskReservations::class, 'rout_index');

        $this->assertStringContainsString(
            "\$temp['has_plan'] = trim((string) (Settings::get(\$this->core, self::PLAN_IMAGE) ?? '')) !== '';",
            $source
        );
    }

    /* -------------------------------------------------------------- helpers */

    /** One plan desk's <g> opening tag, by desk id. */
    private function planDesk(string $html, string $id): string
    {
        preg_match('#<g class="es_dr_plan_desk[^"]*" data-desk-id="' . $id . '"[^>]*>#', $html, $m);
        $this->assertNotEmpty($m, "desk {$id} is on the plan");

        return $m[0];
    }

    private function week(bool $admin = false, string $date = self::DATE): string
    {
        $module = $this->module($admin);

        return $module->week_table($module->week_days(strtotime($date)), ['user_id' => 28]);
    }

    /** Built without its constructor (NoRealCoreInTestsTest); trimmed from DayFormAndBookingTest::module(). */
    private function module(bool $admin): DeskReservations
    {
        $session = ['user_roles' => [3], 'user' => ['user_id' => 28]];

        $db = new FakeDB();
        $db->answerByQuery([
            'FROM core_settings' => fn () => array_map(
                fn ($k, $v) => ['setting_key' => $k, 'setting_value' => $v],
                array_keys($this->settings),
                array_values($this->settings)
            ),
            'WHERE DRd.user_id=:user_id'                            => [],
            'FROM DeskReservations_desks DRd WHERE DRd.deleted=0'   => fn () => $this->desks,
            'FROM DeskReservations dr'                              => fn () => array_map(fn ($r) => $r + ['date' => self::DATE, 'submitter_user_id' => $r['user_id'] ?? 0], $this->day_bookings),
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date >= :start' => fn () => array_map(fn ($d) => ['date' => $d], $this->closed),
        ]);

        $core = $this->createStub(Core::class);
        $core->session = $session;
        $core->db = $db;
        $core->config = [];
        $core->site = ['site_name' => 'Test Site'];

        $users = $this->createStub(User::class);
        $users->method('get_user_link')->willReturnCallback(fn ($id) => "<a class='user-{$id}'>u{$id}</a>");
        $users->method('get_user')->willReturnCallback(fn ($id) => ['user_first' => 'User', 'user_last' => (string) $id]);

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $db;
        $module->session = $session;
        $module->post = ['action' => 'ajax'];
        $module->get = [];
        $module->userObj = $users;
        $module->module_path = Paths::module('DeskReservations');
        $module->module_name = 'DeskReservations';
        $module->is_admin = $admin;

        foreach (['extUserObj' => $this->createStub(UsersExternal::class), 'google_obj' => $this->createStub(GoogleAPI::class)] as $prop => $value) {
            (new ReflectionProperty(DeskReservations::class, $prop))->setValue($module, $value);
        }

        return $module;
    }
}
