<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries_modules\DeskReservations\DeskReservations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The Desks and Holidays admin screens' frame (Desk Reservations 1.13.5).
 *
 * A back link to the booking page instead of the cyan "<< Back" button, and
 * the intro (plus the holiday generator) placed right after SimpleCRUD's own
 * heading, on the list only, so the page keeps one h1 and a form keeps its
 * own heading.
 */
final class AdminScreenFrameTest extends TestCase
{
    private function frame(string $crud, string $intro = 'What this list is.', string $extra = ''): string
    {
        $module = (new ReflectionClass(DeskReservations::class))->newInstanceWithoutConstructor();
        $module->links = ['index' => '/apps/desk-reservations'];

        return (new ReflectionMethod($module, 'admin_screen'))->invoke($module, $crud, $intro, $extra);
    }

    public function testTheListGetsItsIntroAndExtraRightAfterItsHeading(): void
    {
        $html = $this->frame(
            '<div class="Holiday-css es_list sc-list"><h1>Holidays</h1><div class="sc-list-search"></div></div>',
            'A holiday takes its date out of the week.',
            '<div class="es_dr_generator">gen</div>'
        );

        $this->assertStringContainsString(
            '<h1>Holidays</h1><p class="es_dr_intro">A holiday takes its date out of the week.</p><div class="es_dr_generator">gen</div><div class="sc-list-search">',
            $html
        );
        $this->assertSame(1, substr_count($html, '<h1'), 'one heading on the page');
    }

    public function testTheBackLinkGoesToTheBookingPageNotACyanButton(): void
    {
        $html = $this->frame('<div class="sc-list"><h1>Desks</h1></div>');

        $this->assertStringContainsString('class="es_dr_backlink" href="/apps/desk-reservations"', $html);
        $this->assertStringNotContainsString('btn-info', $html);
        $this->assertStringContainsString('es_dr_admin_page', $html, 'the scope the styles hang on');
    }

    public function testAFormKeepsItsOwnHeadingAndGetsNoIntro(): void
    {
        $form = '<form><h1>Desks - Edit Desk</h1></form>';

        $html = $this->frame($form, 'Intro.', '<div class="es_dr_generator">gen</div>');

        $this->assertStringContainsString($form, $html);
        $this->assertStringNotContainsString('es_dr_intro', $html);
        $this->assertStringNotContainsString('es_dr_generator', $html);
    }

    public function testTheIntroIsEscaped(): void
    {
        $html = $this->frame('<div class="sc-list"><h1>Desks</h1></div>', 'A desk\'s <owner>');

        $this->assertStringContainsString('A desk&#039;s &lt;owner&gt;', $html);
    }
}
