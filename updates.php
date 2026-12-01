<?php
/**
 * database updates for this version
 *
 * $updates = [
 *     "-- version number (1.2.2) --" => [
 *          "table_name" => "-- SQL Statement --",
 *          "table_name2" => "-- another SQL Statement --"
 *      ],
 * ];
 *
 * A keyed statement ("table" => "SQL") requires that table to be listed in
 * config.php's db_tables so it can be backed up first. All three are.
 *
 * Keys are matched against core_updates by exact string, with no
 * version_compare anywhere, so renaming a key re-runs that migration. Add
 * forward; never renumber one that has shipped.
 */

$updates = [

    // 1.7: make Deskreservations_holidays usable by SimpleCRUD.
    //
    // The holidays admin panel is a SimpleCRUD screen, and SimpleCRUD makes two
    // assumptions this table did not meet. It soft-deletes with
    // "UPDATE ... SET deleted = 1" and lists with "WHERE deleted = 0", so a
    // table without that column cannot be listed or deleted from at all; and it
    // finds the id column by looking for Key == 'PRI' in SHOW COLUMNS, which
    // this table answered with 'UNI' because it was built with a unique index
    // and no primary key.
    //
    // Both changes are additive — no rename, no data touched, no column
    // dropped. The lowercase "r" in the table name stays exactly as it is; see
    // the note in assets/install/Deskreservations_holidays.sql.
    //
    // Written as a function rather than a keyed statement so it can check
    // before it alters: install_tables() runs BEFORE run_updates(), so on a
    // fresh install the .sql has already created the table in its final shape
    // and a blind ALTER would fail on a duplicate column.
    '1.7' => [
        '__run_update_function__' => 'deskreservations_update_1_7',
    ],

    // 1.8: one holiday per date, enforced by the database.
    //
    // The generator checks before it inserts, so pressing "Add them" twice was
    // already a no-op. That guard only covers the generator, though: the
    // SimpleCRUD Add Holiday form writes straight to the table, so the same
    // date could be typed in twice by hand, and two simultaneous requests could
    // in principle both pass the check before either wrote.
    //
    // A unique index closes all three at once. A duplicate date is not a
    // meaningful state — the grid asks "is this date in the list", so a second
    // row for it changes nothing and just makes the list confusing to read.
    '1.8' => [
        '__run_update_function__' => 'deskreservations_update_1_8',
    ],

    // 1.10.3: bookings saved for nobody go to whoever made them.
    //
    // Clearing "Who is this reservation for?" posted user_id '' and the
    // booking was saved with user_id 0 — a desk on the calendar held by
    // nobody. add_room_reservation() now books for the signed-in person in
    // that case; this gives the thirteen already saved that way (2023 to May
    // 2026) to their submitter, the only person they can have meant.
    //
    // A keyed statement so the table is backed up first: the change cannot be
    // told apart afterwards. Only rows with a submitter and no guest — a guest
    // booking has no user_id by design, and the nine 2022-23 rows with
    // submitter 0 belong to nobody. Re-running finds nothing to change.
    '1.10.3' => [
        'DeskReservations' => "UPDATE DeskReservations SET user_id = submitter_user_id "
                            . "WHERE user_id = 0 AND users_external_id IS NULL AND submitter_user_id > 0",
    ],

    // 1.10.4: one booking per desk per day, enforced by the database.
    //
    // First come gets the desk. Until now nothing on the server said so: a
    // booking checked only the booker's own reservations, so two people
    // clicking the same desk inside one refresh both got it. The unique index
    // is what makes add_room_reservation()'s claim atomic.
    //
    // The duplicates already there are resolved by that same rule, the
    // earliest booking keeps the desk, after a backup. A function rather than
    // a keyed statement because it has to clean before it can index; see
    // deskreservations_update_1_10_4().
    '1.10.4' => [
        '__run_update_function__' => 'deskreservations_update_1_10_4',
    ],

    // 1.16.0: where each desk sits on the floor plan.
    //
    // Four nullable columns, the desk's box as percents of the plan image; a
    // desk with them null is not on the plan. A function rather than keyed
    // statements so each column is added only if missing, and re-running
    // changes nothing; see deskreservations_update_1_16_0().
    '1.16.0' => [
        '__run_update_function__' => 'deskreservations_update_1_16_0',
    ],
];

/**
 * Add `deleted` and a real PRIMARY KEY to the holidays table, if they are
 * missing. Safe to run against a table that already has them.
 *
 * Guarded by function_exists(): a test that reads $updates by requiring this
 * file (rather than require_once) must be able to do so more than once in
 * the same process without redeclaring these.
 */
if (!function_exists('deskreservations_update_1_7')) {
function deskreservations_update_1_7($module): string
{
    $table = 'Deskreservations_holidays';
    $db    = $module->db;
    $log   = [];

    $has_deleted = $db->select("SHOW COLUMNS FROM `{$table}` LIKE 'deleted'") ?: [];

    if (!$has_deleted) {
        if ($db->install_script("ALTER TABLE `{$table}` ADD COLUMN `deleted` int(11) DEFAULT 0 NULL")) {
            $log[] = "added the deleted column to {$table}";
        } else {
            $log[] = "<span style='color: red'>could not add the deleted column to {$table}</span>";
        }
    } else {
        $log[] = "{$table} already had a deleted column";
    }

    $has_primary = $db->select("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'") ?: [];

    if (!$has_primary) {
        if ($db->install_script("ALTER TABLE `{$table}` ADD PRIMARY KEY (`{$table}_id`)")) {
            $log[] = "added a primary key on {$table}_id";
        } else {
            $log[] = "<span style='color: red'>could not add a primary key to {$table}</span>";
        }
    } else {
        $log[] = "{$table} already had a primary key";
    }

    return '&nbsp;&nbsp;&nbsp;- ' . implode('<br>&nbsp;&nbsp;&nbsp;- ', $log) . '<br>';
}
}

/**
 * Enforce one row per date.
 *
 * Refuses rather than fails if the table already holds a duplicate: an ALTER
 * that cannot succeed would mark the whole version incomplete and retry on
 * every page load, and the fix (deciding which duplicate to keep) is a
 * judgement call for a person, not something a migration should guess at.
 *
 * Guarded by function_exists(); see deskreservations_update_1_7()'s note.
 */
if (!function_exists('deskreservations_update_1_8')) {
function deskreservations_update_1_8($module): string
{
    $table = 'Deskreservations_holidays';
    $db    = $module->db;

    $existing = $db->select("SHOW KEYS FROM `{$table}` WHERE Column_name = 'date' AND Non_unique = 0") ?: [];

    if ($existing) {
        return "&nbsp;&nbsp;&nbsp;- {$table} already enforces one row per date<br>";
    }

    $dupes = $db->select(
        "SELECT `date`, COUNT(*) AS n FROM `{$table}` GROUP BY `date` HAVING n > 1"
    ) ?: [];

    if ($dupes) {
        $dates = implode(', ', array_column($dupes, 'date'));

        return "<span style='color: red'>&nbsp;&nbsp;&nbsp;- NOT adding the unique index to {$table}: "
             . count($dupes) . " date(s) already appear more than once ({$dates}). "
             . "Remove the extra rows in Holidays Admin and this will apply on the next run.</span><br>";
    }

    if ($db->install_script("ALTER TABLE `{$table}` ADD CONSTRAINT `{$table}_date_uindex` UNIQUE (`date`)")) {
        return "&nbsp;&nbsp;&nbsp;- {$table} now allows only one row per date<br>";
    }

    return "<span style='color: red'>&nbsp;&nbsp;&nbsp;- could not add the unique index to {$table}</span><br>";
}
}

/**
 * Clear the duplicates the unique (date, desk) index would refuse, then add it.
 *
 * Measured on the production copy, 2026-10-16: four dates with a desk held
 * twice or more, all in the past. Three are rows that belong to nobody
 * (submitter 0, no user, no guest — nine rows from 2022-23) beside a real
 * booking; one is a real double booking, desk 1 on 2024-09-11.
 *
 *   rows belonging to nobody  -> deleted
 *   a desk held twice         -> the earliest booking keeps it, the others
 *                                are deleted. A FUTURE one also has its
 *                                calendar event removed, and is logged by id
 *                                so the person who lost it can be told.
 *
 * The table is backed up first, but only when there is something to delete,
 * so a re-run costs nothing. If the index still cannot be added this THROWS,
 * which leaves the version unrecorded and retried rather than marked done
 * without its index.
 *
 * Guarded by function_exists(); see deskreservations_update_1_7()'s note.
 */
if (!function_exists('deskreservations_update_1_10_4')) {
function deskreservations_update_1_10_4($module): string
{
    $db  = $module->db;
    $log = [];

    if ($db->select("SHOW KEYS FROM DeskReservations WHERE Key_name = 'DeskReservations_date_desk_uindex'")) {
        return "&nbsp;&nbsp;&nbsp;- DeskReservations already allows one booking per desk per day<br>";
    }

    $nobody = "COALESCE(user_id, 0) = 0 AND COALESCE(users_external_id, 0) = 0 AND COALESCE(submitter_user_id, 0) = 0";

    $n_nobody = (int) ($db->select("SELECT COUNT(*) AS n FROM DeskReservations WHERE {$nobody}", [], 1)['n'] ?? 0);

    //Everything after the earliest booking of a desk on a day, ignoring the
    //rows that belong to nobody — those go regardless, and must not be what
    //decides who keeps a desk.
    $losers = $db->select(
        "SELECT d.DeskReservations_id, d.date, d.DeskReservations_desks_id, d.user_id,
                d.users_external_id, d.submitter_user_id, d.google_calendar_id
         FROM DeskReservations d
         JOIN (SELECT date, DeskReservations_desks_id, MIN(DeskReservations_id) AS keep_id
               FROM DeskReservations
               WHERE NOT ({$nobody})
               GROUP BY date, DeskReservations_desks_id
               HAVING COUNT(*) > 1) g
           ON g.date = d.date
          AND g.DeskReservations_desks_id = d.DeskReservations_desks_id
          AND d.DeskReservations_id <> g.keep_id
         WHERE NOT ({$nobody})"
    ) ?: [];

    if ($n_nobody > 0 || $losers) {
        $backup = $db->backup_table('DeskReservations');
        $module->core->record_db_table_install($backup, 'backup', 'Backup of DeskReservations before 1.10.4 removed duplicate bookings.');
        $log[] = "backed up DeskReservations to {$backup}";
    }

    if ($n_nobody > 0) {
        $db->delete("DELETE FROM DeskReservations WHERE {$nobody}", []);
        $log[] = "removed {$n_nobody} " . ($n_nobody === 1 ? 'booking' : 'bookings') . " that belonged to nobody";
    }

    foreach ($losers as $row) {
        $future = $row['date'] >= date('Y-m-d');

        //A past booking's event is history and stays on the calendar.
        if ($future) {
            $module->calendar_event_delete($row['google_calendar_id']);
            $module->core->logger(serialize([
                'DeskReservations 1.10.4' => 'removed a double booking; the earlier booking keeps the desk',
                'booking' => $row,
            ]));
        }

        $db->delete("DELETE FROM DeskReservations WHERE DeskReservations_id = :id", ['id' => (int) $row['DeskReservations_id']]);
        $log[] = "desk {$row['DeskReservations_desks_id']} on {$row['date']} was booked twice; removed the later booking #{$row['DeskReservations_id']}"
               . ($future ? ' and its calendar event (logged, so they can be told)' : '');
    }

    if (!$db->install_script(
        "ALTER TABLE DeskReservations ADD CONSTRAINT DeskReservations_date_desk_uindex UNIQUE (`date`, `DeskReservations_desks_id`)"
    )) {
        throw new \RuntimeException('Could not add the one-booking-per-desk index to DeskReservations; 1.10.4 will run again.');
    }

    $log[] = 'DeskReservations now allows one booking per desk per day';

    return '&nbsp;&nbsp;&nbsp;- ' . implode('<br>&nbsp;&nbsp;&nbsp;- ', $log) . '<br>';
}
}

/**
 * Add the floor plan columns to DeskReservations_desks (1.16.0), each only if
 * it is missing. Throws if an ALTER fails, so the update is not recorded and
 * runs again.
 */
if (!function_exists('deskreservations_update_1_16_0')) {
function deskreservations_update_1_16_0($module): string
{
    $db  = $module->db;
    $log = [];

    $columns = [
        'plan_x' => "decimal(6,3) NULL COMMENT 'floor plan box, percent of the image; null = not on the plan'",
        'plan_y' => 'decimal(6,3) NULL',
        'plan_w' => 'decimal(6,3) NULL',
        'plan_h' => 'decimal(6,3) NULL',
    ];

    foreach ($columns as $column => $definition) {
        if ($db->select("SHOW COLUMNS FROM DeskReservations_desks LIKE '{$column}'") ?: []) {
            $log[] = "DeskReservations_desks already had {$column}";
            continue;
        }

        if (!$db->install_script("ALTER TABLE DeskReservations_desks ADD COLUMN `{$column}` {$definition}")) {
            throw new \RuntimeException("Could not add {$column} to DeskReservations_desks; 1.16.0 will run again.");
        }

        $log[] = "added {$column} to DeskReservations_desks";
    }

    return '&nbsp;&nbsp;&nbsp;- ' . implode('<br>&nbsp;&nbsp;&nbsp;- ', $log) . '<br>';
}
}
