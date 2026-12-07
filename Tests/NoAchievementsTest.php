<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The desk_lead_days fact and the Camper badge moved to Spaces (1.16.2),
 * which books desks and rooms and declares the identical keys. Achievements
 * hands a key to whichever module declares it first alphabetically, and
 * "DeskReservations" sorts before "Spaces" — so this module must declare
 * neither any more, or it would keep winning and Spaces' definitions would
 * never take over. Awards already earned are untouched: Achievements_awards
 * rows are never deleted and stay keyed by 'camper'.
 */
final class NoAchievementsTest extends TestCase
{
    public function testConfigDeclaresNoFactsOrBadges(): void
    {
        $config = null;
        include dirname(__DIR__) . '/config.php';

        self::assertArrayNotHasKey('facts', $config, 'Desk Reservations must no longer declare any fact');
        self::assertArrayNotHasKey('badges', $config, 'Desk Reservations must no longer declare any badge');
    }
}
