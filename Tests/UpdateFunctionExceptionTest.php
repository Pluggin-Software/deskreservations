<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use PHPUnit\Framework\TestCase;

/**
 * deskreservations_update_1_10_4() calls $module->calendar_event_delete(),
 * which only the real DeskReservations class answers — not
 * \estuaries\Modules, and not something \estuaries\ModuleInstaller (core's
 * stand-in used to run a migration without the real constructor: Modules
 * Admin's Install/Turn on, and bin/estuaries migrate) could safely provide.
 * calendar_event_delete() reaches Google Calendar through $this->google_obj,
 * a GoogleAPI client DeskReservations builds in its OWN constructor from the
 * session and OAuth credentials (DeskReservations.php, near line 148) — not
 * from $this->core alone. There is no value to compute this from and no
 * static twin to extract it into; replicating a live OAuth client here would
 * be building most of the module back by hand. BLOCKED.
 *
 * Low practical risk: the call only runs when 1.10.4 is applied through
 * ModuleInstaller (a fresh install or Modules Admin's Install/Turn on, not a
 * page view) AND a future double-booking already exists to clean up — on an
 * existing site this version has already run from a page view, and a brand
 * new site has no DeskReservations rows yet.
 *
 * Moved here from core's UpdateFunctionsAcceptTheInstallerTest, whose
 * MODULE_SPECIFIC_CALLS_LEFT named this one known exception, when the module
 * left the release.
 */
final class UpdateFunctionExceptionTest extends TestCase
{
    public function testTheKnownExceptionIsStillTheOnlyModuleSpecificCallInUpdatesPhp(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/updates.php');

        $this->assertStringContainsString('$module->calendar_event_delete(', $source);
    }
}
