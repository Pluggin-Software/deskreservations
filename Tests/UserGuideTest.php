<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Paths;

/**
 * The Desk Reservations user guide (rewritten for 1.13.3).
 *
 * Mailed in the welcome email, split by role: everyone gets the everyday
 * sections, a [Desk Reservations] Admin also gets the desks and holidays.
 * Pins who gets what by heading, so a renamed or dropped section fails here,
 * and pins the links, which in an email must be absolute and must be the
 * addresses the site really answers on.
 */
#[AllowMockObjectsWithoutExpectations]
final class UserGuideTest extends TestCase
{
    private const EVERYONE = [
        'Finding your way',
        'Booking a desk',
        'Reading the table',
        'The floor plan',
        'Your upcoming bookings',
        'Off-site',
        'Booking for someone else',
        'Assigned desks',
        'On a phone, by keyboard, or with a screen reader',
    ];

    private const ADMIN = ['Managing the desks', 'Holidays'];

    private function guide(array $roles): string
    {
        $core = $this->createStub(Core::class);
        $core->full_base_web_url = 'https://intranet.example.org';
        $core->reserved_url_words = ['module_marker' => 'm~'];

        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        (new \ReflectionProperty($module, 'url_up_to_module'))->setValue($module, '/apps/desk-reservations/m~');
        $module->module_path = Paths::module('DeskReservations');

        return $module->guide_html($roles);
    }

    private function headings(string $html): array
    {
        preg_match_all('#<h3[^>]*>(.*?)</h3>#s', $html, $m);
        return array_map(fn ($h) => trim(html_entity_decode(strip_tags($h))), $m[1]);
    }

    public function testEveryoneGetsTheEverydaySections(): void
    {
        $this->assertSame(self::EVERYONE, $this->headings($this->guide(['[Desk Reservations] User'])));
    }

    public function testAnAdminAlsoGetsTheDesksAndHolidays(): void
    {
        $this->assertSame(array_merge(self::EVERYONE, self::ADMIN), $this->headings($this->guide(['[Desk Reservations] Admin'])));
    }

    /** No roles is the preview: the whole document. */
    public function testThePreviewIsTheWholeGuide(): void
    {
        $this->assertSame(array_merge(self::EVERYONE, self::ADMIN), $this->headings($this->guide([])));
    }

    /**
     * The booking page without the module marker, the admin screens with it:
     * the addresses the site answers on, absolute because mail clients
     * resolve a relative link against nothing useful.
     */
    public function testTheLinksAreTheRealAbsoluteAddresses(): void
    {
        $html = $this->guide([]);

        $this->assertStringContainsString('<a href="https&#x3A;&#x2F;&#x2F;intranet.example.org&#x2F;apps&#x2F;desk-reservations">https://intranet.example.org/apps/desk-reservations</a>', $html);
        $this->assertStringContainsString('https://intranet.example.org/apps/desk-reservations/m~/rooms</a>', $html);
        $this->assertStringContainsString('https://intranet.example.org/apps/desk-reservations/m~/holidays</a>', $html);
        $this->assertDoesNotMatchRegularExpression('/href="(?!https|&#x)/', $html, 'no relative links in an email');
    }

    /** An admin is told how to make the floor plan (1.16.0); staff are not. */
    public function testAnAdminIsToldHowToArrangeThePlan(): void
    {
        $words = '<strong>Your floor plan.</strong> Press Arrange plan under the plan to add a picture of your office, drag each desk onto it and save. Positions are kept as a share of the picture, so the plan fits any screen.';

        $this->assertStringContainsString($words, $this->guide(['[Desk Reservations] Admin']));
        $this->assertStringNotContainsString('Your floor plan.', $this->guide(['[Desk Reservations] User']));
    }

    /** It describes the page as it is, not the one it replaced. */
    public function testItDescribesTheCurrentPage(): void
    {
        $html = $this->guide([]);

        foreach (['first person to book a desk gets it', 'Change', 'Back to me', 'Show', 'Cancel',
                  'single Tab stop', 'Office closed', 'See note below', 'Not available'] as $phrase) {
            $this->assertStringContainsString($phrase, $html);
        }
        foreach (['green', 'grayed out', 'bottom of the page', 'is a picture', 'Holiday</em>', 'until a developer'] as $old) {
            $this->assertStringNotContainsString($old, $html, "the old page's \"{$old}\"");
        }
    }
}
