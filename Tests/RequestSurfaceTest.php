<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries\DB;
use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\Paths;

/**
 * What a request can reach on DeskReservations (1.10.1).
 *
 * Before the module declared REQUEST_METHODS, PostRouter would call any public
 * method on it by name, and the constructor's sign-in "gate" only set a 401
 * header on an ajax post. So anyone — signed in or not — could delete any event
 * on the shared desk calendar (calendar_event_delete) or any reservation
 * (delete).
 *
 * Booking and cancelling for a colleague is allowed on purpose: anyone signed
 * in may do it. Being signed in is the whole gate.
 */
final class RequestSurfaceTest extends TestCase
{
    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
    }

    public function testTheSurfaceIsExactlyWhatThePageUses(): void
    {
        $this->assertSame([
            'week_navigator',
            'get_week_ajax',
            'add_room_reservation',
            'generate_standard_holidays',
            'widget',
            'offsite_panel',
            'save_offsite',
            'remove_offsite',
            'ajax_reports_people',
            'ajax_reports_days',
            'save_settings',
            'ajax_plan_upload',
            'ajax_plan_save',
            'ajax_plan_discard',
        ], DeskReservations::REQUEST_METHODS);
    }

    public function testEveryDeclaredMethodIsPublic(): void
    {
        foreach (DeskReservations::REQUEST_METHODS as $method) {
            $this->assertTrue(
                (new ReflectionMethod(DeskReservations::class, $method))->isPublic(),
                "{$method}() is declared but not public"
            );
        }
    }

    /**
     * The point of declaring a surface: these stay PHP API and are never
     * request handlers. process() is out too — its usemethod branch would call
     * any method by name.
     */
    public function testTheDangerousMethodsAreNotReachable(): void
    {
        foreach (['calendar_event_delete', 'calendar_event_set', 'calendar_event_update',
                  'delete', 'process', 'get_day_form', 'get_reservation'] as $method) {
            $this->assertNotContains($method, DeskReservations::REQUEST_METHODS, $method);
        }
    }

    /**
     * Read from the source, so a new AJAX call added to the page without being
     * declared fails here rather than as a dead button in production.
     */
    public function testEveryMethodThePagePostsIsDeclared(): void
    {
        $named = [];

        $js = file_get_contents(Paths::module('DeskReservations') . '/assets/js/javascript.js');
        preg_match_all("/['\"]usemethod['\"]\s*:\s*['\"](\w+)['\"]/", $js, $m);
        $named = array_merge($named, $m[1]);

        foreach (glob(Paths::module('DeskReservations') . '/assets/templates/*.twig') as $twig) {
            preg_match_all('/data-usemethod="(\w+)"/', file_get_contents($twig), $m);
            $named = array_merge($named, $m[1]);
        }

        $php = file_get_contents(Paths::module('DeskReservations') . '/DeskReservations.php');
        preg_match_all("/hidden\('usemethod',\s*'(\w+)'\)/", $php, $m);
        $named = array_merge($named, $m[1]);

        $this->assertNotEmpty($named, 'found no usemethod in the page at all — the patterns have drifted');

        foreach (array_unique($named) as $method) {
            $this->assertContains($method, DeskReservations::REQUEST_METHODS, "the page posts {$method}() but it is not declared");
        }
    }

    /**
     * Anonymous: refused before the database or the calendar is touched.
     */
    public function testAnAnonymousBookingIsRefused(): void
    {
        $module = $this->module([]);

        $out = $module->add_room_reservation([], [
            'action'                    => 'ajax',
            'deskreservations_desks_id' => 1,
            'date'                      => '2030-01-07',
            'user_id'                   => 28,
            'add_reservation'           => 'add_reservation',
        ]);

        $this->assertStringContainsString('Sign in', $out);
    }

    public function testRolesWithoutAUserAreNotSignedIn(): void
    {
        $module = $this->module(['user_roles' => [3]]);

        $out = json_decode($module->get_week_ajax([], ['week_start' => strtotime('2030-01-07')]), true);

        $this->assertStringContainsString('Sign in', $out['signed_out']);
        $this->assertArrayNotHasKey('table', $out);
    }

    /**
     * Built without its constructor (no real Core, see NoRealCoreInTestsTest),
     * with a DB that fails the test on any call.
     */
    private function module(array $session): DeskReservations
    {
        $core = $this->createStub(Core::class);
        $core->session = $session;

        $db = $this->createMock(DB::class);
        $db->expects($this->never())->method($this->anything());

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $db;
        $module->session = $session;
        $module->post = ['action' => 'ajax'];

        return $module;
    }
}
