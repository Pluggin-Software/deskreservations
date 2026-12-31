<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries\CoreUploads;
use estuaries_modules\Google\GoogleAPI;
use estuaries\Settings;
use estuaries\User;
use estuaries\UsersExternal;
use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\Paths;

if (!defined('DEFAULT_HOMEPAGE')) {
    define('DEFAULT_HOMEPAGE', '/');
}

/**
 * The floor plan editor's three writes: ajax_plan_upload() stages the office
 * picture, ajax_plan_save() is where a staged picture actually becomes the
 * plan (1.16.1) along with the desks' positions and the plan's words, and
 * ajax_plan_discard() removes a staged picture nobody saved. Admins only,
 * each answering JSON even when it refuses.
 *
 * The module is built without its constructor (NoRealCoreInTestsTest) from a
 * subclass that hands it the uploaded file and a stubbed CoreUploads, so no
 * test writes under the real uploads folder. core->app_root points at this
 * test's own scratch folder, under the system temp folder, removed — with
 * whatever it grew under it — in tearDown; that is where ajax_plan_save()
 * reads a "pending" picture's real bytes back off disk to work out its ratio.
 */
final class PlanHandlersTest extends TestCase
{
    private const WEEK = '2030-01-07';

    /** Where store() would have written a desk-plan upload, for this test's fixtures. */
    private const UPLOAD_DIR = '/assets/uploads';

    private FakeDB $db;

    private array $saved_session = [];

    private string $scratch = '';

    /** What uploaded_file() answers. */
    private ?array $file = null;

    /** What the stubbed CoreUploads::store() answers, and what it was given. */
    private ?array $stored = ['id' => 7, 'path' => '/assets/uploads/desk-plan/abc.png', 'url' => '/assets/uploads/desk-plan/abc.png'];
    private array $store_calls = [];

    /** core_files rows, by id, for the stubbed CoreUploads::get_entry() and the old-picture lookup. */
    private array $core_files = [];

    /** core_files ids the stubbed CoreUploads::delete() was called with. */
    private array $delete_calls = [];

    private array $desks = [
        ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0,
         'plan_x' => null, 'plan_y' => null, 'plan_w' => null, 'plan_h' => null],
        ['DeskReservations_desks_id' => 2, 'room_number' => '0101', 'desk_number' => 'B', 'user_id' => 0, 'comments' => '',
         'standing_desk' => 0, 'can_reserve_whole_office' => 0, 'number_of_monitors' => 0, 'has_desktop_computer' => 0, 'deleted' => 0,
         'plan_x' => '10.000', 'plan_y' => '10.000', 'plan_w' => '8.000', 'plan_h' => '8.000'],
    ];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
        Settings::forget();
        $this->scratch = sys_get_temp_dir() . '/es_dr_plan_' . bin2hex(random_bytes(6));
        mkdir($this->scratch);
        $this->core_files = [];
        $this->delete_calls = [];
    }

    protected function tearDown(): void
    {
        Settings::forget();
        $_SESSION = $this->saved_session;
        $this->rrmdir($this->scratch);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /* ------------------------------------------------------------ admins only */

    public function testANonAdminIsRefusedByAllThreeWithNothingWritten(): void
    {
        $this->file = $this->upload($this->png(20, 10), 'plan.png');
        $module = $this->module(admin: false);

        $upload  = json_decode($module->ajax_plan_upload([], ['action' => 'ajax']), true);
        $save    = json_decode($module->ajax_plan_save([], [
            'action' => 'ajax', 'positions' => json_encode(['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]]), 'caption' => 'x',
        ]), true);
        $discard = json_decode($module->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '1']), true);

        $this->assertNotEmpty($upload['error']);
        $this->assertNotEmpty($save['error']);
        $this->assertNotEmpty($discard['error']);
        $this->assertSame([], $this->db->calls, 'no query at all, so no desk and no Settings write');
        $this->assertSame([], $this->store_calls);
        $this->assertSame([], $this->delete_calls);
    }

    /* ------------------------------------------------------------ upload */

    public function testAnSvgIsRefused(): void
    {
        $this->file = $this->upload('<svg xmlns="http://www.w3.org/2000/svg"/>', 'plan.svg');

        $this->assertUploadRefused();
    }

    public function testATextFileNamedPngIsRefused(): void
    {
        $this->file = $this->upload("just some words\n", 'plan.png');

        $this->assertUploadRefused();
    }

    public function testAnSvgNamedPngIsRefused(): void
    {
        $this->file = $this->upload('<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10"/>', 'plan.png');

        $this->assertUploadRefused();
    }

    public function testAFileOverFiveMegabytesIsRefused(): void
    {
        $png = $this->png(20, 10);
        $this->file = $this->upload($png . str_repeat("\0", 5242880 + 1 - strlen($png)), 'plan.png');
        $this->assertSame(5242881, filesize($this->file['tmp_name']));

        $out = $this->assertUploadRefused();
        $this->assertStringContainsString('5 MB', $out['error']);
    }

    public function testNoFileOrAFailedUploadIsRefused(): void
    {
        $this->file = null;
        $this->assertUploadRefused();

        $this->file = ['name' => 'plan.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0];
        $this->assertUploadRefused();
    }

    /**
     * Since 1.16.1 the upload only stages the picture: it answers a file id
     * and the picture's own URL and ratio, and leaves Settings untouched —
     * Save layout is where it becomes the plan.
     */
    public function testARealPngIsStoredWithAFileIdAndNoSettingsWrite(): void
    {
        $this->file = $this->upload($this->png(20, 10), 'Office Plan.PNG');
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertSame(['file_id' => 7, 'image' => '/assets/uploads/desk-plan/abc.png', 'ratio' => 0.5], $out);
        $this->assertCount(1, $this->store_calls);
        $this->assertSame(['floor-plan.png', 'desk-plan', true], array_slice($this->store_calls[0], 1));
        $this->assertSame(file_get_contents($this->file['tmp_name']), $this->store_calls[0][0]);
        $this->assertSame([], $this->settingsWrites(), 'the upload stages the picture; it does not become the plan');
    }

    public function testAJpegIsAccepted(): void
    {
        $this->file = $this->upload($this->jpeg(30, 20), 'plan.jpg');
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertSame(0.6667, $out['ratio']);
        $this->assertSame(7, $out['file_id']);
        $this->assertSame('floor-plan.jpg', $this->store_calls[0][1]);
    }

    public function testTheStoredExtensionComesFromTheBytesNotTheName(): void
    {
        $this->file = $this->upload($this->png(20, 10), 'plan.jpg');
        $this->module(admin: true)->ajax_plan_upload([], ['action' => 'ajax']);

        $this->assertSame('floor-plan.png', $this->store_calls[0][1], 'a PNG named plan.jpg');

        $this->store_calls = [];
        $this->file = $this->upload($this->jpeg(30, 20), 'plan.png');
        $this->module(admin: true)->ajax_plan_upload([], ['action' => 'ajax']);

        $this->assertSame('floor-plan.jpg', $this->store_calls[0][1], 'a JPEG named plan.png');
    }

    public function testAStoreThatFailsSaysSoAndWritesNoSetting(): void
    {
        $this->file = $this->upload($this->png(20, 10), 'plan.png');
        $this->stored = null;
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertSame(['error' => 'The picture could not be saved.'], $out);
        $this->assertSame([], $this->settingsWrites());
    }

    /* ------------------------------------------------------------ save: positions and words */

    public function testALiveDeskIsClampedAndWritten(): void
    {
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_save([], $this->savePost([
            '1' => ['x' => 98, 'y' => -5, 'w' => 8, 'h' => 70],
        ])), true);

        $updates = $this->deskUpdates();
        $this->assertCount(1, $updates);
        $this->assertSame(['x' => 92.0, 'y' => 0.0, 'w' => 8.0, 'h' => 50.0, 'id' => 1], $updates[0]['params']);
        $this->assertStringContainsString('UPDATE DeskReservations_desks SET plan_x = :x, plan_y = :y, plan_w = :w, plan_h = :h WHERE DeskReservations_desks_id = :id', $updates[0]['query']);

        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message']);
        $this->assertStringContainsString('es_dr_week', $out['table']);
        $this->assertArrayHasKey('strip', $out);
    }

    public function testTheWeekOnScreenIsRedrawn(): void
    {
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_save([], $this->savePost([])), true);

        $this->assertStringContainsString('January 7', $out['table']);
    }

    public function testNullUnplacesADesk(): void
    {
        $module = $this->module(admin: true);

        $module->ajax_plan_save([], $this->savePost(['2' => null]));

        $updates = $this->deskUpdates();
        $this->assertCount(1, $updates);
        $this->assertSame(['x' => null, 'y' => null, 'w' => null, 'h' => null, 'id' => 2], $updates[0]['params']);
    }

    public function testAnUnknownDeskIsNotWritten(): void
    {
        $module = $this->module(admin: true);

        $module->ajax_plan_save([], $this->savePost(['99' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]]));

        $this->assertSame([], $this->deskUpdates());
    }

    public function testABodyThatIsNotJsonIsRefused(): void
    {
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_save([], ['action' => 'ajax', 'positions' => 'not json', 'caption' => 'x']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->deskUpdates());
        $this->assertSame([], $this->settingsWrites());
    }

    /** strip_tags() is gone (1.16.1): the words are trimmed and length-capped, not stripped. */
    public function testTheWordsAreSavedAsPlainText(): void
    {
        $module = $this->module(admin: true);

        $module->ajax_plan_save([], $this->savePost([], [
            'caption' => '  Kitchen <b>not</b> shown ',
            'text'    => "Front <i>row</i>\nBack row",
            'alt'     => '   ',
        ]));

        $writes = $this->settingsWrites();
        $this->assertSame('Kitchen <b>not</b> shown', $writes[DeskReservations::PLAN_CAPTION]['v']);
        $this->assertSame("Front <i>row</i>\nBack row", $writes[DeskReservations::PLAN_TEXT]['v']);
        $this->assertArrayHasKey(DeskReservations::PLAN_ALT, $writes);
        $this->assertNull($writes[DeskReservations::PLAN_ALT]['v'], 'a blank alt clears it, so the default is used');
    }

    public function testTheWordsAreCutToLength(): void
    {
        $module = $this->module(admin: true);

        $module->ajax_plan_save([], $this->savePost([], [
            'caption' => str_repeat('é', 300),
            'text'    => str_repeat('a', 4100),
            'alt'     => str_repeat('b', 300),
        ]));

        $writes = $this->settingsWrites();
        $this->assertSame(255, mb_strlen($writes[DeskReservations::PLAN_CAPTION]['v']));
        $this->assertSame(4000, mb_strlen($writes[DeskReservations::PLAN_TEXT]['v']));
        $this->assertSame(255, mb_strlen($writes[DeskReservations::PLAN_ALT]['v']));
    }

    /**
     * A posted `caption[]=` arrives as an array (1.16.1 review fix): the old
     * `(string) $post[$field]` cast raised "Array to string conversion" into
     * the JSON reply. Anything that is not a plain string is now treated as
     * blank, with no warning along the way — asserted directly, since
     * phpunit.xml.dist's failOnWarning would otherwise only fail this test
     * for the wrong reason (a warning anywhere in the run, not necessarily
     * this call).
     */
    public function testAnArrayCaptionRaisesNoWarningAndSavesBlank(): void
    {
        $module = $this->module(admin: true);

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        });
        try {
            $out = json_decode($module->ajax_plan_save([], $this->savePost([], ['caption' => ['x', 'y']])), true);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message']);
        $this->assertNull($this->settingsWrites()[DeskReservations::PLAN_CAPTION]['v']);
    }

    /* ------------------------------------------------------------ save: plan_file_id */

    /**
     * The one path that actually makes an uploaded picture the plan: a valid
     * pending file id becomes PLAN_IMAGE/PLAN_RATIO (the ratio read back off
     * the real file, never the post), and the picture it replaces is removed
     * through CoreUploads::delete() by its own core_files id.
     */
    public function testAValidPendingPictureMakesItCurrentAndDeletesTheOld(): void
    {
        $oldPath = self::UPLOAD_DIR . '/desk-plan/old.png';
        $newPath = $this->writeDeskPlanFile('new.png', $this->png(30, 20));
        $this->core_files[55] = ['core_files_id' => 55, 'file_path' => $newPath, 'deleted' => 0];
        $this->core_files[44] = ['core_files_id' => 44, 'file_path' => $oldPath, 'deleted' => 0];

        $module = $this->module(admin: true, settings_rows: [
            ['setting_key' => DeskReservations::PLAN_IMAGE, 'setting_value' => $oldPath],
            ['setting_key' => DeskReservations::PLAN_RATIO, 'setting_value' => '0.75'],
        ]);

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            [],
            55
        )), true);

        $writes = $this->settingsWrites();
        $this->assertSame($newPath, $writes[DeskReservations::PLAN_IMAGE]['v']);
        $this->assertSame('0.6667', $writes[DeskReservations::PLAN_RATIO]['v'], 'read back off the file, never the post');
        $this->assertSame([44], $this->delete_calls, 'the old picture, by its own core_files row');
        $this->assertCount(1, $this->deskUpdates(), 'the positions still save alongside the new picture');
        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message']);
    }

    /**
     * The old picture is removed only once the new one has actually taken
     * its place in Settings (1.16.1 review fix). If the PLAN_IMAGE write
     * fails, the plan is still pointing at the old file — deleting it there
     * would leave Settings naming a file that no longer exists.
     */
    public function testAFailedImageSettingsWriteLeavesTheOldFileAloneAndReportsFailure(): void
    {
        $oldPath = self::UPLOAD_DIR . '/desk-plan/old.png';
        $newPath = $this->writeDeskPlanFile('new.png', $this->png(30, 20));
        $this->core_files[55] = ['core_files_id' => 55, 'file_path' => $newPath, 'deleted' => 0];
        $this->core_files[44] = ['core_files_id' => 44, 'file_path' => $oldPath, 'deleted' => 0];

        $module = $this->module(admin: true, settings_rows: [
            ['setting_key' => DeskReservations::PLAN_IMAGE, 'setting_value' => $oldPath],
            ['setting_key' => DeskReservations::PLAN_RATIO, 'setting_value' => '0.75'],
        ]);
        $this->db->willReturn('insert', false); // the PLAN_IMAGE settings write fails

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            [],
            55
        )), true);

        $this->assertSame([], $this->delete_calls, 'the old picture is kept; the new one never actually took its place');
        $this->assertSame(['text' => 'Some of the floor plan did not save. Try again in a minute.', 'type' => 'error'], $out['message']);
    }

    /** The posted ratio, if any, is ignored; it is always read back off the file. */
    public function testAPostedRatioIsIgnored(): void
    {
        $newPath = $this->writeDeskPlanFile('new.png', $this->png(30, 20));
        $this->core_files[55] = ['core_files_id' => 55, 'file_path' => $newPath, 'deleted' => 0];
        $module = $this->module(admin: true);

        $post = $this->savePost([], [], 55);
        $post['ratio'] = '99';
        $module->ajax_plan_save([], $post);

        $this->assertSame('0.6667', $this->settingsWrites()[DeskReservations::PLAN_RATIO]['v']);
    }

    public function testSaveRefusesAForeignFileIdAndChangesNothing(): void
    {
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            ['caption' => 'x'],
            999
        )), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->deskUpdates(), 'nothing saved at all, not even the positions');
        $this->assertSame([], $this->settingsWrites(), 'nor the words');
        $this->assertSame([], $this->delete_calls);
    }

    public function testSaveRefusesADeletedFileIdAndChangesNothing(): void
    {
        $this->core_files[7] = ['core_files_id' => 7, 'file_path' => self::UPLOAD_DIR . '/desk-plan/gone.png', 'deleted' => 28];
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            ['caption' => 'x'],
            7
        )), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->deskUpdates());
        $this->assertSame([], $this->settingsWrites());
    }

    public function testSaveRefusesAFileOutsideDeskPlanAndChangesNothing(): void
    {
        $this->core_files[7] = ['core_files_id' => 7, 'file_path' => self::UPLOAD_DIR . '/avatars/x.png', 'deleted' => 0];
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            ['caption' => 'x'],
            7
        )), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->deskUpdates());
        $this->assertSame([], $this->settingsWrites());
    }

    public function testSaveRefusesAPathTraversalFileIdAndChangesNothing(): void
    {
        $this->core_files[7] = [
            'core_files_id' => 7,
            'file_path'     => self::UPLOAD_DIR . '/desk-plan/../../../../etc/passwd',
            'deleted'       => 0,
        ];
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            ['caption' => 'x'],
            7
        )), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->deskUpdates());
        $this->assertSame([], $this->settingsWrites());
    }

    /**
     * desk_plan_folder_prefix() rtrims the configured site_upload_directory,
     * but CoreUploads::store() does not — a server configured with a
     * trailing slash ('/assets/uploads/') therefore really writes (and
     * records) a doubled slash right before 'desk-plan' (1.16.1 review
     * fix). Both sides are now normalized before comparing, so a legitimate
     * upload is still accepted.
     */
    public function testATrailingSlashUploadDirStillAcceptsALegitUpload(): void
    {
        $configured = self::UPLOAD_DIR . '/';
        $relative   = $configured . '/desk-plan/new.png'; // the doubled slash store() would really write
        $dir = $this->scratch . self::UPLOAD_DIR . '/desk-plan';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($this->scratch . $relative, $this->png(30, 20));
        $this->core_files[55] = ['core_files_id' => 55, 'file_path' => $relative, 'deleted' => 0];

        $module = $this->module(admin: true, upload_dir: $configured);

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            [],
            55
        )), true);

        $this->assertSame(['text' => 'Floor plan saved', 'type' => 'success'], $out['message'], (string) json_encode($out));
        $this->assertSame($relative, $this->settingsWrites()[DeskReservations::PLAN_IMAGE]['v']);
    }

    /** The '..' refusal still holds with a trailing-slash upload directory. */
    public function testSaveRefusesAPathTraversalFileIdWithATrailingSlashUploadDir(): void
    {
        $configured = self::UPLOAD_DIR . '/';
        $this->core_files[7] = [
            'core_files_id' => 7,
            'file_path'     => $configured . '/desk-plan/../../../../etc/passwd',
            'deleted'       => 0,
        ];
        $module = $this->module(admin: true, upload_dir: $configured);

        $out = json_decode($module->ajax_plan_save([], $this->savePost(
            ['1' => ['x' => 1, 'y' => 1, 'w' => 5, 'h' => 5]],
            ['caption' => 'x'],
            7
        )), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->deskUpdates());
        $this->assertSame([], $this->settingsWrites());
    }

    /* ------------------------------------------------------------ discard */

    public function testDiscardDeletesAnUnusedUpload(): void
    {
        $this->core_files[9] = ['core_files_id' => 9, 'file_path' => self::UPLOAD_DIR . '/desk-plan/new.png', 'deleted' => 0];
        $module = $this->module(admin: true, settings_rows: [
            ['setting_key' => DeskReservations::PLAN_IMAGE, 'setting_value' => self::UPLOAD_DIR . '/desk-plan/current.png'],
        ]);

        $out = json_decode($module->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertSame(['ok' => true], $out);
        $this->assertSame([9], $this->delete_calls);
    }

    public function testDiscardRefusesTheCurrentPicture(): void
    {
        $current = self::UPLOAD_DIR . '/desk-plan/current.png';
        $this->core_files[9] = ['core_files_id' => 9, 'file_path' => $current, 'deleted' => 0];
        $module = $this->module(admin: true, settings_rows: [
            ['setting_key' => DeskReservations::PLAN_IMAGE, 'setting_value' => $current],
        ]);

        $out = json_decode($module->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->delete_calls);
    }

    public function testDiscardRefusesAFileOutsideDeskPlan(): void
    {
        $this->core_files[9] = ['core_files_id' => 9, 'file_path' => self::UPLOAD_DIR . '/avatars/x.png', 'deleted' => 0];
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '9']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->delete_calls);
    }

    public function testDiscardRefusesAForeignId(): void
    {
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_discard([], ['action' => 'ajax', 'plan_file_id' => '404']), true);

        $this->assertNotEmpty($out['error']);
        $this->assertSame([], $this->delete_calls);
    }

    /* -------------------------------------------------------------- helpers */

    private function assertUploadRefused(): array
    {
        $this->store_calls = [];
        $module = $this->module(admin: true);

        $out = json_decode($module->ajax_plan_upload([], ['action' => 'ajax']), true);

        $this->assertIsArray($out);
        $this->assertNotEmpty($out['error'] ?? null);
        $this->assertArrayNotHasKey('image', $out);
        $this->assertSame([], $this->store_calls, 'store() is never reached');
        $this->assertSame([], $this->settingsWrites());

        return $out;
    }

    private function savePost(array $positions, array $words = [], ?int $plan_file_id = null): array
    {
        $post = $words + [
            'action'     => 'ajax',
            'positions'  => json_encode((object) $positions),
            'caption'    => '',
            'text'       => '',
            'alt'        => '',
            'week_start' => (string) strtotime(self::WEEK),
        ];
        if ($plan_file_id !== null) {
            $post['plan_file_id'] = (string) $plan_file_id;
        }

        return $post;
    }

    /** A $_FILES entry for $bytes written to the scratch folder. */
    private function upload(string $bytes, string $name): array
    {
        $path = $this->scratch . '/' . bin2hex(random_bytes(4));
        file_put_contents($path, $bytes);

        return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
    }

    /**
     * $bytes written under this test's scratch folder at the relative path
     * CoreUploads::store() would have written it to (core->app_root is the
     * scratch folder), so ajax_plan_save()'s own getimagesize()/
     * file_get_contents() on the "pending" picture read something real.
     * Returns that relative path, for use as a core_files row's file_path.
     */
    private function writeDeskPlanFile(string $name, string $bytes): string
    {
        $relative = self::UPLOAD_DIR . '/desk-plan/' . $name;
        $dir = $this->scratch . self::UPLOAD_DIR . '/desk-plan';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($this->scratch . $relative, $bytes);

        return $relative;
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        $path = $this->scratch . '/make.png';
        imagepng($im, $path);
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    private function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        $path = $this->scratch . '/make.jpg';
        imagejpeg($im, $path);
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** core_settings writes, key => bound params (the StartupCache stamp left out). */
    private function settingsWrites(): array
    {
        $out = [];
        foreach ($this->db->callsTo('insert') as $c) {
            if (str_contains($c['query'], 'INSERT INTO core_settings (setting_key, setting_value, updated_by)')) {
                $out[$c['params']['k']] = $c['params'];
            }
        }

        return $out;
    }

    private function deskUpdates(): array
    {
        return array_values(array_filter(
            $this->db->callsTo('update'),
            static fn ($c) => str_contains($c['query'], 'UPDATE DeskReservations_desks SET plan_x')
        ));
    }

    private function module(bool $admin, array $settings_rows = [], ?string $upload_dir = null): DeskReservations
    {
        $session = ['user_roles' => [3], 'user' => ['user_id' => 28]];

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            'FROM core_settings'                                     => $settings_rows,
            'SELECT DeskReservations_desks_id FROM DeskReservations_desks WHERE deleted = 0' => fn () => array_map(
                fn ($d) => ['DeskReservations_desks_id' => $d['DeskReservations_desks_id']],
                $this->desks
            ),
            'WHERE DRd.user_id=:user_id'                             => [],
            'FROM DeskReservations_desks DRd WHERE DRd.deleted=0'    => fn () => $this->desks,
            'FROM DeskReservations dr'                               => [],
            'FROM Deskreservations_holidays WHERE deleted = 0 AND date >= :start' => [],
            //the old picture, looked up by path when a new one replaces it
            'SELECT core_files_id FROM core_files WHERE file_path'   => function (array $params) {
                foreach ($this->core_files as $row) {
                    if (($row['file_path'] ?? null) === ($params['path'] ?? null) && (int) ($row['deleted'] ?? 0) === 0) {
                        return ['core_files_id' => $row['core_files_id']];
                    }
                }

                return [];
            },
        ]);

        $core = $this->createStub(Core::class);
        $core->session = $session;
        $core->db = $this->db;
        $core->config = ['site_upload_directory' => $upload_dir ?? self::UPLOAD_DIR];
        $core->site = ['site_name' => 'Test Site'];
        $core->app_root = $this->scratch;

        $users = $this->createStub(User::class);
        $users->method('get_user_link')->willReturnCallback(fn ($id) => "<a class='user-{$id}'>u{$id}</a>");
        $users->method('get_user')->willReturnCallback(fn ($id) => ['user_first' => 'User', 'user_last' => (string) $id]);

        $uploads = $this->createStub(CoreUploads::class);
        $uploads->method('store')->willReturnCallback(function (...$args) {
            $this->store_calls[] = $args;

            return $this->stored;
        });
        $uploads->method('get_entry')->willReturnCallback(function ($id) {
            return $this->core_files[(int) $id] ?? [];
        });
        $uploads->method('delete')->willReturnCallback(function ($id) {
            $this->delete_calls[] = (int) $id;

            return $this->core_files[(int) $id] ?? [];
        });

        $test = $this;
        $class = new class extends DeskReservations {
            public $test_file;
            public $test_uploads;

            public function __construct() {}

            protected function uploaded_file(): ?array
            {
                return $this->test_file;
            }

            protected function uploads(): CoreUploads
            {
                return $this->test_uploads;
            }
        };

        $module = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $module->test_file = $test->file;
        $module->test_uploads = $uploads;
        $module->core = $core;
        $module->db = $this->db;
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
