<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations\Tests;

use estuaries\Core;
use estuaries\Export;
use estuaries_modules\Google\GoogleAPI;
use estuaries\User;
use estuaries\UsersExternal;
use estuaries_modules\DeskReservations\DeskReservations;
use estuaries_modules\DeskReservations\Reports;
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
 * The Reports page (DeskReservations 1.15.0): who sees which report, the
 * charts' data, the two ListView fragments and their gates. The numbers are
 * Reports' and tested in ReportsTest; this is the page around them.
 */
#[AllowMockObjectsWithoutExpectations]
final class ReportsPageTest extends TestCase
{
    private const ME = 7;

    /** A past week, so "through today" covers it whatever today is. */
    private const WEEK = ['from' => '2020-01-06', 'to' => '2020-01-10'];

    private FakeDB $db;

    private string $last = '';

    private function module(bool $admin = false, array $roles = [3], ?array $dr_rows = null): DeskReservations
    {
        $session = ['user_roles' => $roles, 'user' => ['user_id' => self::ME]];
        $core = $this->createStub(Core::class);
        $core->session = $session;
        $core->site = ['fiscal_year_start' => 7];

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            'FROM Deskreservations_holidays' => [],
            'FROM DeskReservations_desks' => [
                ['DeskReservations_desks_id' => 1, 'room_number' => '0101', 'desk_number' => 'A', 'deleted' => 0],
                ['DeskReservations_desks_id' => 2, 'room_number' => '0101', 'desk_number' => 'B', 'deleted' => 0],
            ],
            'FROM DeskReservations_offsite' => [
                ['user_id' => 7, 'date' => '2020-01-09', 'location' => 'Horn Point Lab', 'desk_from' => null, 'desk_to' => null],
            ],
            'FROM DeskReservations dr' => $dr_rows ?? [
                ['date' => '2020-01-07', 'DeskReservations_desks_id' => 1, 'user_id' => 7, 'users_external_id' => null, 'submitter_user_id' => 7],
                ['date' => '2020-01-08', 'DeskReservations_desks_id' => 2, 'user_id' => 3, 'users_external_id' => null, 'submitter_user_id' => 3],
            ],
        ]);

        $users = $this->createStub(User::class);
        $users->method('get_user')->willReturnCallback(
            fn ($id) => ['user_first' => 'Person', 'user_last' => $this->last !== '' ? $this->last : (string) $id]
        );
        $users->method('user_drop')->willReturn('<select id="es_dr_rep_person" name="person"></select>');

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
        $module->links = ['index' => '/desk', 'reports' => '/desk/m~/reports', 'reports_csv' => '/desk/m~/reports/csv', 'reports_pdf' => '/desk/m~/reports/pdf'];

        foreach (['extUserObj' => $this->createStub(UsersExternal::class), 'google_obj' => $this->createStub(GoogleAPI::class)] as $prop => $value) {
            (new ReflectionProperty(DeskReservations::class, $prop))->setValue($module, $value);
        }

        return $module;
    }

    /** @return list<string> every data-chart attribute's value, decoded from HTML */
    private static function charts(string $html): array
    {
        preg_match_all('/<div class="es_dr_chart[^"]*" data-chart="([^"]*)"/', $html, $m);

        return array_map(static fn ($v) => html_entity_decode($v, ENT_QUOTES), $m[1]);
    }

    public function testAnAdminWithNoFiltersSeesTheOffice(): void
    {
        $html = $this->module(admin: true)->reports_content([]);

        self::assertStringContainsString('Office days', $html);
        self::assertStringContainsString('The whole office', $html);
        self::assertCount(4, self::charts($html));
        self::assertStringContainsString('id="es_dr_rep_people"', $html);
        self::assertStringContainsString('id="es_dr_rep_person"', $html, 'the Person picker');
        self::assertStringContainsString('This fiscal year (Jul–Jun)', $html);
        self::assertStringContainsString('/desk/m~/reports/csv?', $html);
        self::assertStringContainsString('/desk/m~/reports/pdf?', $html);
    }

    public function testAnAdminNamingAPersonSeesTheirReport(): void
    {
        $html = $this->module(admin: true)->reports_content(['person' => '3'] + self::WEEK);

        self::assertStringContainsString('Days in', $html);
        self::assertStringContainsString('Person 3', $html);
        self::assertCount(2, self::charts($html));
        self::assertStringContainsString('id="es_dr_rep_days"', $html);
        self::assertStringNotContainsString('id="es_dr_rep_people"', $html);
        self::assertStringContainsString('Wed Jan 8, 2020', $html, 'the day list is drawn with the page');
        self::assertStringContainsString('href="/desk/m~/reports/csv?from=2020-01-06&amp;to=2020-01-10&amp;person=3"', $html);
    }

    public function testAnAdminOnTheirOwnReportIsToldItIsTheirs(): void
    {
        self::assertStringContainsString('Your report', $this->module(admin: true)->reports_content(['person' => '7'] + self::WEEK));
    }

    public function testSomeoneElseAskingForTheOfficeGetsTheirOwnAndTheNote(): void
    {
        $html = $this->module()->reports_content(['person' => '0'] + self::WEEK);

        self::assertStringContainsString('Your report', $html);
        self::assertStringContainsString(Reports::STAFF_ONLY_NOTE, $html);
        self::assertStringContainsString('id="es_dr_rep_days"', $html);
        self::assertStringNotContainsString('id="es_dr_rep_person"', $html, 'no Person picker');
        self::assertStringNotContainsString('id="es_dr_rep_people"', $html);
    }

    public function testEveryChartCarriesValidJson(): void
    {
        foreach ([$this->module(admin: true)->reports_content(self::WEEK), $this->module()->reports_content(self::WEEK)] as $html) {
            $charts = self::charts($html);
            self::assertNotEmpty($charts);
            foreach ($charts as $json) {
                $chart = json_decode($json, true);
                self::assertIsArray($chart, $json);
                self::assertSame('bar', $chart['type']);
                self::assertNotEmpty($chart['series']);
            }
        }
    }

    public function testTheOfficeChartsCarryTheNumbers(): void
    {
        $charts = array_map(static fn ($j) => json_decode($j, true), self::charts($this->module(admin: true)->reports_content(self::WEEK)));

        self::assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $charts[1]['labels']);
        self::assertEquals([0, 1, 1, 0, 0], $charts[1]['series'][0]['values']);
        self::assertTrue($charts[2]['horizontal'], 'desk use is horizontal');
        self::assertSame('#C99A00', $charts[3]['series'][0]['color']);
    }

    public function testANameWithMarkupPrintsEscaped(): void
    {
        $this->last = '<b>X</b>';

        foreach ([$this->module(admin: true)->reports_content(self::WEEK), $this->module(admin: true)->reports_content(['person' => '3'] + self::WEEK)] as $html) {
            self::assertStringContainsString('&lt;b&gt;X&lt;/b&gt;', $html);
            self::assertStringNotContainsString('<b>X</b>', $html);
        }
    }

    public function testTheFilterFormIsAGetAndCarriesNoToken(): void
    {
        $html = $this->module(admin: true)->reports_content([]);

        self::assertMatchesRegularExpression('/<form[^>]*\bmethod="get"/', $html);
        self::assertStringNotContainsString('csrf_token', $html);
        self::assertStringNotContainsString('csrf_field', (string) file_get_contents(Paths::module('DeskReservations') . '/assets/templates/content-reports.twig'));
    }

    public function testThePeopleTableLinksEachPersonAndEndsWithNoLinkForGuests(): void
    {
        $html = $this->module(admin: true)->reports_content(self::WEEK);

        self::assertStringContainsString('href="?person=3&amp;from=2020-01-06&amp;to=2020-01-10"', $html);
        self::assertStringContainsString('Off-site', $html);
    }

    /** @return list<array<string,mixed>> 26 distinct staff bookings plus one guest booking, all on one office day — enough staff for two pages at 25 per page. */
    private static function manyStaffAndAGuestRows(): array
    {
        $rows = [];
        for ($id = 1; $id <= 26; $id++) {
            $rows[] = ['date' => '2020-01-06', 'DeskReservations_desks_id' => 1, 'user_id' => $id, 'users_external_id' => null, 'submitter_user_id' => $id];
        }
        $rows[] = ['date' => '2020-01-06', 'DeskReservations_desks_id' => 2, 'user_id' => null, 'users_external_id' => 501, 'submitter_user_id' => 1];

        return $rows;
    }

    public function testTheGuestsLineStaysLastSortedByNameAscending(): void
    {
        $module = $this->module(admin: true, dr_rows: self::manyStaffAndAGuestRows());

        $page1 = $module->ajax_reports_people([], self::WEEK + ['sort' => 'name', 'dir' => 'asc', 'page' => '1']);
        self::assertStringContainsString('<table', $page1);
        self::assertStringNotContainsString('Guests', $page1, 'the first page is all staff');

        $page2 = $module->ajax_reports_people([], self::WEEK + ['sort' => 'name', 'dir' => 'asc', 'page' => '2']);
        self::assertStringContainsString('Guests', $page2);
        self::assertStringContainsString('Guests', substr($page2, (int) strrpos($page2, '<tr>')), 'Guests is the final row of the last page');
    }

    public function testTheGuestsLineStaysLastSortedByDaysInDescending(): void
    {
        $module = $this->module(admin: true, dr_rows: self::manyStaffAndAGuestRows());

        $page1 = $module->ajax_reports_people([], self::WEEK + ['sort' => 'days_in', 'dir' => 'desc', 'page' => '1']);
        self::assertStringContainsString('<table', $page1);
        self::assertStringNotContainsString('Guests', $page1, 'the first page is all staff');

        $page2 = $module->ajax_reports_people([], self::WEEK + ['sort' => 'days_in', 'dir' => 'desc', 'page' => '2']);
        self::assertStringContainsString('Guests', $page2);
        self::assertStringContainsString('Guests', substr($page2, (int) strrpos($page2, '<tr>')), 'Guests is the final row of the last page');
    }

    /**
     * The Guests line is windowed separately from staff (see the two tests
     * above), but it used to be appended whenever there were guests and this
     * was the last page — even while a search in force matched no staff and
     * was not the word "Guests" itself. That showed a Guests row while the
     * template's own empty state ("Nothing matched that…") never got a
     * chance to run. Append only when there is no search term, or the term
     * would itself match "Guests".
     */
    public function testASearchMatchingNoStaffAndNotGuestsShowsTheEmptyStateAndNoGuestsRow(): void
    {
        $module = $this->module(admin: true, dr_rows: self::manyStaffAndAGuestRows());

        $html = $module->ajax_reports_people([], self::WEEK + ['value' => 'nonexistentname']);

        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('Guests', $html);
        self::assertStringContainsString('Nothing matched that', $html);
    }

    public function testASearchMatchingOneStaffNameShowsThatPersonAndNoGuestsRow(): void
    {
        $module = $this->module(admin: true, dr_rows: self::manyStaffAndAGuestRows());

        //"25" is one word of the two-word query and Search::matches() needs
        //every word found somewhere in the row — unlike "3" or "1", which
        //are also substrings of other ids in 1..26 (13, 23, 21…), 25 is not
        //a substring of any other id in that range, so this narrows to
        //exactly one row.
        $html = $module->ajax_reports_people([], self::WEEK + ['value' => 'Person 25']);

        self::assertStringContainsString('<table', $html);
        self::assertStringContainsString('Person 25', $html);
        self::assertStringNotContainsString('Guests', $html);
    }

    public function testThePeopleHandlerIsForAdminsOnly(): void
    {
        $refused = $this->module()->ajax_reports_people([], self::WEEK);
        self::assertStringContainsString('Reports for the whole office are for Desk Reservations admins.', $refused);
        self::assertStringNotContainsString('<table', $refused);

        $answer = $this->module(admin: true)->ajax_reports_people([], self::WEEK + ['value' => 'Person 3']);
        self::assertStringContainsString('<table', $answer);
        self::assertStringContainsString('Person 3', $answer);
        self::assertStringNotContainsString('Person 7', $answer, 'the search narrows the list');
    }

    public function testTheDaysHandlerKeepsSomeoneElseToTheirOwnDays(): void
    {
        $html = $this->module()->ajax_reports_days([], ['person' => '3'] + self::WEEK);

        self::assertStringContainsString('<table', $html);
        self::assertStringContainsString('Tue Jan 7, 2020', $html, 'their own booking');
        self::assertStringContainsString('Horn Point Lab', $html, 'their own off-site day');
        self::assertStringNotContainsString('Wed Jan 8, 2020', $html, "person 3's booking");
    }

    public function testSortingTheDaysListByHoursDoesNotThrowAndOrdersConsistently(): void
    {
        $module = $this->module();

        $asc = $module->ajax_reports_days([], self::WEEK + ['sort' => 'hours', 'dir' => 'asc']);
        self::assertStringContainsString('<table', $asc);
        self::assertTrue(strpos($asc, 'Tue Jan 7, 2020') < strpos($asc, 'Thu Jan 9, 2020'), 'tied (empty) hours fall back to the date, earliest first ascending');

        $desc = $module->ajax_reports_days([], self::WEEK + ['sort' => 'hours', 'dir' => 'desc']);
        self::assertStringContainsString('<table', $desc);
        self::assertTrue(strpos($desc, 'Thu Jan 9, 2020') < strpos($desc, 'Tue Jan 7, 2020'), 'descending flips the tie-break too');
    }

    public function testTheHandlersRefuseSomeoneSignedOut(): void
    {
        self::assertStringNotContainsString('<table', $this->module(roles: [])->ajax_reports_days([], self::WEEK));
        self::assertStringNotContainsString('<table', $this->module(admin: true, roles: [])->ajax_reports_people([], self::WEEK));
    }

    public function testSignedOutGetsThePrompt(): void
    {
        $html = $this->module(roles: [])->reports_content([]);

        self::assertNotSame('', $html);
        self::assertStringContainsString('permission', $html);
        self::assertStringNotContainsString('es_dr_chart', $html);
    }

    /* =====================================================================
     * The CSV and PDF downloads (1.15.0, Task 5)
     * ===================================================================== */

    public function testTheCsvBodyStartsWithTheBomAndHeaderAndNamesTheOfficeFile(): void
    {
        $csv = $this->module(admin: true)->reports_csv_body(self::WEEK);

        self::assertStringStartsWith("\xEF\xBB\xBF" . 'Date,Weekday,Person,Type,Desk,Place,"Desk hours","Booked by"', $csv['body']);
        self::assertStringContainsString('Desk', $csv['body']);
        self::assertSame('desk-reservations-office-2020-01-06-to-2020-01-10.csv', $csv['filename']);
    }

    public function testTheCsvFilenameNamesThePersonForUser7(): void
    {
        $csv = $this->module(admin: true)->reports_csv_body(['person' => '7'] + self::WEEK);

        self::assertSame('desk-reservations-person-7-2020-01-06-to-2020-01-10.csv', $csv['filename']);
    }

    /** Non-ASCII letters transliterate rather than simply vanishing from the slug. */
    public function testTheCsvFilenameTransliteratesNonAsciiLetters(): void
    {
        $module = $this->module(admin: true);
        $users = $this->createStub(User::class);
        $users->method('get_user')->willReturn(['user_first' => 'José', 'user_last' => 'García']);
        $users->method('user_drop')->willReturn('');
        $module->userObj = $users;

        $csv = $module->reports_csv_body(['person' => '9'] + self::WEEK);

        self::assertSame('desk-reservations-jose-garcia-2020-01-06-to-2020-01-10.csv', $csv['filename']);
    }

    /** A name that leaves nothing behind after slugging falls back to person-{id}, not an empty, double-dashed filename. */
    public function testTheCsvFilenameFallsBackToPersonIdWhenTheNameLeavesNothingBehind(): void
    {
        $module = $this->module(admin: true);
        $users = $this->createStub(User::class);
        $users->method('get_user')->willReturn(['user_first' => '', 'user_last' => '日本語']);
        $users->method('user_drop')->willReturn('');
        $module->userObj = $users;

        $csv = $module->reports_csv_body(['person' => '42'] + self::WEEK);

        self::assertSame('desk-reservations-person-42-2020-01-06-to-2020-01-10.csv', $csv['filename']);
    }

    public function testACsvForANonAdminAskingForSomeoneElseKeepsOnlyTheirOwnRows(): void
    {
        $csv = $this->module()->reports_csv_body(['person' => '3'] + self::WEEK);

        self::assertStringContainsString('2020-01-07', $csv['body'], "their own booking");
        self::assertStringContainsString('2020-01-09', $csv['body'], "their own off-site day");
        self::assertStringNotContainsString('2020-01-08', $csv['body'], "person 3's booking stays out");
    }

    public function testTheCsvAndPdfRoutesRefuseSomeoneSignedOut(): void
    {
        self::assertStringContainsString('permission', $this->module(roles: [])->rout_reports_csv());
        self::assertStringContainsString('permission', $this->module(roles: [])->rout_reports_pdf());
    }

    public function testThePdfHtmlForTheOfficeHasFourChartsAndTheHeadlineNumbers(): void
    {
        $pdf = $this->module(admin: true)->reports_pdf_html(self::WEEK);

        self::assertSame('Desk Reservations report: The whole office', $pdf['title']);
        self::assertSame(4, substr_count($pdf['html'], 'data:image/png;base64,'));
        self::assertMatchesRegularExpression('/<th>Office days<\/th>\s*<td>5<\/td>/', $pdf['html']);
        self::assertMatchesRegularExpression('/<th>Desks in use<\/th>\s*<td>0\.4 of 2 \(20% on an average day\)<\/td>/', $pdf['html']);
        self::assertMatchesRegularExpression('/<th>Busiest day<\/th>\s*<td>1 desks on Tue Jan 7, 2020<\/td>/', $pdf['html']);
        self::assertMatchesRegularExpression('/<th>People in<\/th>\s*<td>2<\/td>/', $pdf['html']);
        self::assertMatchesRegularExpression('/<th>Off-site<\/th>\s*<td>1 person-days<\/td>/', $pdf['html']);
        self::assertStringContainsString('<h2>Desk use</h2>', $pdf['html']);
        self::assertSame('Jan 6, 2020 – Jan 10, 2020', $pdf['meta']['Range']);
        self::assertSame('Jan 10, 2020', $pdf['meta']['Through']);
        self::assertMatchesRegularExpression('/^[A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} [AP]M$/', $pdf['meta']['Generated']);
    }

    public function testThePdfHtmlForAPersonHasTwoChartsAndTheHeadlineNumbers(): void
    {
        $pdf = $this->module(admin: true)->reports_pdf_html(['person' => '3'] + self::WEEK);

        self::assertSame('Desk Reservations report: Person 3', $pdf['title']);
        self::assertSame(2, substr_count($pdf['html'], 'data:image/png;base64,'));
        self::assertMatchesRegularExpression('/<th>Days in<\/th>\s*<td>1 \(20% of 5 office days\)<\/td>/', $pdf['html']);
        self::assertMatchesRegularExpression('/<th>Off-site<\/th>\s*<td>0 days<\/td>/', $pdf['html']);
        self::assertMatchesRegularExpression('/<th>Usual days<\/th>\s*<td>Wed<\/td>/', $pdf['html']);
        self::assertMatchesRegularExpression('/<th>Most-used desk<\/th>\s*<td>0101-B \(1 of 1 days\)<\/td>/', $pdf['html']);
    }

    public function testThePdfPeopleTableAndDaysTableCarryEveryRowWithNoPager(): void
    {
        $office = $this->module(admin: true)->reports_pdf_html(self::WEEK);
        self::assertStringContainsString('<h2>People</h2>', $office['html']);
        self::assertStringContainsString('Person 7', $office['html']);
        self::assertStringContainsString('Person 3', $office['html']);
        self::assertStringNotContainsString('es_list_pager', $office['html'], 'no pager in a PDF');

        $person = $this->module(admin: true)->reports_pdf_html(['person' => '3'] + self::WEEK);
        self::assertStringContainsString('<h2>Day by day</h2>', $person['html']);
        self::assertStringContainsString('Wed Jan 8, 2020', $person['html']);
    }

    public function testThePdfKeepsAnEscapedNameThroughExportsCleanHtml(): void
    {
        $this->last = '<b>X</b>';

        $pdf  = $this->module(admin: true)->reports_pdf_html(self::WEEK);
        $full = Export::pdf_document($pdf['title'], $pdf['html'], $pdf['meta']);

        self::assertStringContainsString('&lt;b&gt;X&lt;/b&gt;', $full);
        self::assertStringNotContainsString('<b>X</b>', $full);
    }

    public function testTheEntryPoints(): void
    {
        $dashboard = (string) file_get_contents(Paths::module('DeskReservations') . '/assets/templates/content-dashboard.twig');
        self::assertStringContainsString('href="{{ links.reports }}"', $dashboard);

        $upcoming = (string) file_get_contents(Paths::module('DeskReservations') . '/assets/templates/upcoming.twig');
        self::assertStringContainsString('{{ report_url }}', $upcoming);

        $config = [];
        require Paths::module('DeskReservations') . '/config.php';
        self::assertSame(['javascript.js', 'plan-editor.js', 'reports.js'], $config['js']);
    }
}
