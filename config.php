<?php

declare(strict_types=0);

$config = [
    "module_machine_name"=>"mdsg_desk_reservations",
    "version_number"=> '1.16.1',
    // templates render with Twig autoescape on (Templater::declares_autoescape())
    'autoescape' => true,
    "module_name"=> "Desk Reservations",
    "author"=> "Kevin Bruce",
    // install_tables() iterates THIS list, not the contents of assets/install/,
    // so a .sql file whose table is missing here is never read. Until 1.7 the
    // key was absent altogether, which meant set_module_config() skipped the
    // install pass entirely and the three tables below existed only because
    // someone had created them by hand.
    //
    // Deskreservations_holidays really is spelled with a lowercase "r" — see
    // the note at the top of its .sql file before you tidy it.
    /*
     * Facts — numbers about a person that are not counts of points.
     *
     * Achievements reads these as $s['facts'][key] in a badge test. Nothing
     * here scores: booking a desk is worth a badge and is emphatically not
     * worth farming, which is the whole reason facts exist separately from
     * points sources.
     *
     * No 'date' key, so this is LIFETIME rather than windowed by the points
     * start date. "The furthest ahead you have ever booked" is a thing you did,
     * not a thing you did this season, and it should not evaporate when a new
     * season starts.
     */
    'facts' => [
        'desk_lead_days' => [
            'label' => 'Furthest a desk is booked ahead',
            'table' => 'DeskReservations',
            'user'  => 'user_id',
            'agg'   => 'MAX',
            //Worked out rather than stored: `date` is the day being booked and
            //`date_added` is when it was booked, and the gap between them is
            //the whole question. Backticked because `date` is a keyword.
            'value' => 'DATEDIFF(`date`, `date_added`)',
        ],
    ],

    /*
     * The badge that fact exists for.
     *
     * Declared here rather than in Achievements' badges.php because it is about
     * this module — the same split KnowledgeRepo uses. badges.php keeps the
     * cross-cutting ladder; a module keeps what is its own.
     *
     * A NOTE ON THE NAME. The ladder in badges.php is named from the
     * organization's own topics A-Z list — species, craft, habitat,
     * vocation — and "Camper" is not on it. That is Kevin's call and a deliberate widening
     * rather than a slip, so it should not be "corrected" back to a fish. The
     * hard rule badges.php sets out is untouched: never a real honour, award or
     * credential, and never one of the hazard topics.
     *
     * THE THRESHOLD IS CALIBRATED, not invented, which is the rule badges.php
     * states and the reason its eleventh badge was cut for being unearnable.
     * Measured over the 5,324 reservations on this site, 2026-08-31: the
     * furthest anyone has ever booked is 281 days, five people are past 150,
     * and the median booker is nowhere near. 180 is a real target three people
     * already hold and the rest can reach by deciding to; a year would be a
     * badge nobody ever earns.
     */
    'badges' => [

        'camper' => [
            'title'     => 'Camper',
            'blurb'     => 'Pitched six months out. The desk was always going to be yours.',
            'first'     => "You have booked a desk half a year ahead. Nobody is taking that one.",
            'icon'      => 'fa-solid fa-tent',
            'type'      => 'behaviour',
            'threshold' => 180,
            //Reads the fact declared above. Lifetime, so this is not lost when
            //a new season starts — you did book that far ahead, once.
            'test'      => static fn(array $s): bool => ($s['facts']['desk_lead_days'] ?? 0) >= 180,
            //Drives the progress bar on the locked tile. Capped by the wall, so
            //a booking 281 days out does not overflow the bar.
            'progress'  => static fn(array $s): int => $s['facts']['desk_lead_days'] ?? 0,
            'goal_text' => 'Book a desk six months ahead',
        ],
    ],

    'db_tables'=>[
        'DeskReservations',
        'DeskReservations_desks',
        'Deskreservations_holidays',
        // Off-Site (1.14.0): created by the install pass the version bump
        // triggers, so updates.php has nothing to run
        'DeskReservations_offsite',
    ],
    // Which of this module's rout_ routes belong in the main menu, and what to
    // call them there. Written into core_nav_items as children of whichever page
    // opts in via nav_links in its module_vars — see Modules::sync_nav_links().
    // Array order is the order they are first added in; after that the menu is
    // Navigation admin's to arrange.
    //
    // 'index' is deliberately absent. The page's own menu item already links to
    // it, so a child pointing at the same place would be the parent repeated
    // one level down. These are the two screens the menu could not otherwise
    // reach.
    // Both of these screens redirect a non-admin straight back to the booking
    // page, so without the roles here the menu offered a door that bounced you:
    // anyone who could open the page — a [Desk Reservations] User included —
    // saw them. Named, not numbered: the id is created per environment.
    // [core] Super User and Admin are merged in by sync_nav_links(), the same
    // floor SimpleCRUD's admin_roles starts from, so only this module's own
    // role is named here.
    'nav_links'=>[
        'holidays' => ['label' => 'Holidays Admin', 'roles' => ['[Desk Reservations] Admin']],
        'rooms'    => ['label' => 'Rooms Admin',    'roles' => ['[Desk Reservations] Admin']],
    ],
    // Bare names: Core::version_asset() appends ?v={mtime}, so a deploy is
    // picked up and an unchanged file stays cached. It skips anything already
    // carrying a query string, which is why the old ?new=rand() made every
    // page load download both files again.
    "css"=> [
        "styles.css"
    ],
    "js"=> [
        "javascript.js",
        // Arrange plan (1.16.0): the admin's floor plan editor; after
        // javascript.js, whose DeskWeek it uses
        "plan-editor.js",
        // Reports (1.15.0): draws the .es_dr_chart placeholders; does nothing
        // on a page without one, and loads ECharts only where there is one
        "reports.js",
    ],
    'roles'=>[
        '[Desk Reservations] Admin',
        '[Desk Reservations] User',
    ],
    // Shown in the welcome email sent to a new user account holding one of the
    // roles above. guide_method names a method on this module's class that
    // returns the user guide as HTML; guide_takes_roles hands that method the
    // recipient's roles, so an admin is sent the desk-management section as
    // well. There is no guide_roles here on purpose — every role gets a guide,
    // just not the same one.
    'welcome'=>[
        'title' => 'Desk Reservations',
        'blurb' => 'Book a hot desk for a day in the office, and see who else will be in.',
        // Deliberately empty: welcome-email.twig prints this straight into an
        // href, and a site-relative path in an email resolves against the mail
        // client's own document, not the site. The guide opens with the
        // absolute address, built at send time from the page it is mounted on.
        'url'   => '',
        'guide_method' => 'guide_html',
        'guide_takes_roles' => true,
    ],
    // Declares this module's dashboard widget. use_class and the page it
    // belongs to are resolved at scan time rather than written here, because
    // both differ between environments.
    // See estuaries_modules\Dashboard::declared_widgets().
    'widget'=>[
        'title'  => 'Desk Reservations',
        'method' => 'widget',
    ],
    // the quick links pane's entries for this module (core 2.65.0,
    // CoreQuicklinks): keyed by route, under whichever page carries it
    'quick_actions' => [
        'index' => ['label' => 'Reserve a desk', 'icon' => 'fa-chair', 'group' => 'reserve', 'order' => 30],
    ],
];
