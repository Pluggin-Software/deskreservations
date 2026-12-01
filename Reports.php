<?php
declare(strict_types=1);

namespace estuaries_modules\DeskReservations;

use estuaries\DB;

/**
 * Desk Reservations Reports (1.15.0, spec
 * docs/superpowers/specs/2026-11-20-desk-reservations-reports-design.md):
 * how full the office is and how often each person is in or off-site.
 *
 * Numbers only. DeskReservations::rout_reports() decides who may see which
 * report and draws it. Each report reads four row sets (bookings, off-site
 * entries, desks, holidays) and aggregates them here, in PHP: a year is about
 * 1,500 bookings, so there is no query per day or per person.
 */
final class Reports
{
    /** Never a request handler. */
    public const REQUEST_METHODS = [];

    public const WEEKDAYS  = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri'];
    public const WEEK_SPAN = 92;
    public const MAX_SPAN  = 1100;
    public const PRESETS   = [
        'month'      => 'This month',
        'last_month' => 'Last month',
        'fy'         => 'This fiscal year',
        'last_fy'    => 'Last fiscal year',
        'cy'         => 'Calendar year',
    ];
    public const STAFF_ONLY_NOTE = 'Reports for the whole office and for other people are for Desk Reservations admins.';
    public const CSV_HEADER = ['Date', 'Weekday', 'Person', 'Type', 'Desk', 'Place', 'Desk hours', 'Booked by'];

    public function __construct(private DB $db)
    {
    }

    /** @return array{from: string, to: string} */
    public static function preset(string $name, \DateTimeImmutable $today, int $fy_start = 7): array
    {
        $y = (int) $today->format('Y');

        return match ($name) {
            'month'      => ['from' => $today->format('Y-m-01'), 'to' => $today->format('Y-m-t')],
            'last_month' => ['from' => $today->modify('first day of last month')->format('Y-m-d'), 'to' => $today->modify('last day of last month')->format('Y-m-d')],
            'last_fy'    => \estuaries\FiscalYear::range($fy_start, $today, -1),
            'cy'         => ['from' => $y . '-01-01', 'to' => $y . '-12-31'],
            default      => \estuaries\FiscalYear::range($fy_start, $today),
        };
    }

    /**
     * What a request asked for, made safe. A preset wins; else readable From
     * and To (swapped when backwards, capped at MAX_SPAN days ending at
     * min(To, today));
     * else this fiscal year. Anyone but an admin always gets themselves.
     */
    public function filters(array $get, \DateTimeImmutable $today, bool $is_admin, int $me, int $fy_start = 7): array
    {
        $preset = (string) ($get['preset'] ?? '');
        $from   = self::date_or_null($get['from'] ?? null);
        $to     = self::date_or_null($get['to'] ?? null);

        $today_ymd = $today->format('Y-m-d');

        if (isset(self::PRESETS[$preset])) {
            ['from' => $from, 'to' => $to] = self::preset($preset, $today, $fy_start);
        } elseif ($from !== null && $to !== null) {
            $preset = '';
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            //The span is capped ending at THROUGH (min(To, today)), not at
            //To itself: a far-future To (2099-12-31, say) otherwise moved
            //the cap — and therefore From — out to the future as well, and
            //the report came back silently empty. To is kept exactly as
            //asked; only From moves.
            $through_cap = min($to, $today_ymd);
            $earliest    = (new \DateTimeImmutable($through_cap))->modify('-' . (self::MAX_SPAN - 1) . ' days')->format('Y-m-d');
            $from        = max($from, $earliest);
        } else {
            $preset = 'fy';
            ['from' => $from, 'to' => $to] = self::preset('fy', $today, $fy_start);
        }

        $through = min($to, $today_ymd);
        $span    = $through >= $from ? (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($through))->days + 1 : 0;

        $asked = array_key_exists('person', $get) ? (int) $get['person'] : null;
        if ($is_admin) {
            $person = max(0, (int) $asked);
            $note   = null;
        } else {
            $person = $me;
            $note   = $asked !== null && $asked !== $me ? self::STAFF_ONLY_NOTE : null;
        }

        return [
            'from' => $from, 'to' => $to, 'through' => $through, 'preset' => $preset,
            'person' => $person, 'note' => $note,
            'by' => $span <= self::WEEK_SPAN ? 'week' : 'month', 'span' => $span,
        ];
    }

    /** @return list<string> Monday–Friday dates from..through that are not holidays */
    public function office_days(array $f): array
    {
        if ($f['through'] < $f['from']) {
            return [];
        }

        $holidays = array_flip(array_map(static fn (array $r): string => (string) $r['date'], $this->db->select(
            "SELECT `date` FROM Deskreservations_holidays WHERE deleted = 0 AND `date` BETWEEN :from AND :through",
            ['from' => $f['from'], 'through' => $f['through']]
        ) ?: []));

        $days = [];
        for ($d = new \DateTimeImmutable($f['from']), $end = $f['through']; $d->format('Y-m-d') <= $end; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            if ((int) $d->format('N') <= 5 && !isset($holidays[$ymd])) {
                $days[] = $ymd;
            }
        }

        return $days;
    }

    private static function date_or_null(mixed $value): ?string
    {
        $value  = is_string($value) ? trim($value) : '';
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed && $parsed->format('Y-m-d') === $value ? $value : null;
    }

    /** @return array<string, array<string, array{desks: array<int,true>, staff: array<int,true>, guests: array<int,true>, booked_guests: array<int,int>}>> */
    private function bookings(array $f): array
    {
        $rows = $this->db->select(
            "SELECT dr.`date`, dr.DeskReservations_desks_id, dr.user_id, dr.users_external_id, dr.submitter_user_id
               FROM DeskReservations dr
              WHERE dr.`date` BETWEEN :from AND :through
                AND (dr.user_id > 0 OR dr.users_external_id > 0 OR dr.submitter_user_id > 0)",
            ['from' => $f['from'], 'through' => $f['through']]
        ) ?: [];

        $by_date = [];
        foreach ($rows as $r) {
            $d     = (string) $r['date'];
            $desk  = (int) $r['DeskReservations_desks_id'];
            $guest = (int) ($r['users_external_id'] ?? 0);
            $by_date[$d]['desks'][$desk] = true;
            if ($guest > 0) {
                $by_date[$d]['guests'][$guest] = true;
                $booker = (int) ($r['submitter_user_id'] ?? 0);
                $by_date[$d]['booked_guests'][$booker] = ($by_date[$d]['booked_guests'][$booker] ?? 0) + 1;
            } else {
                $person = (int) ($r['user_id'] ?? 0) ?: (int) $r['submitter_user_id'];
                $by_date[$d]['staff'][$person][] = $desk;
            }
        }

        return $by_date;
    }

    /** @return array<string, array<int, array{location: string, hours: string}>> date => user => entry */
    private function offsite(array $f): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT user_id, `date`, location, desk_from, desk_to FROM DeskReservations_offsite
              WHERE deleted = 0 AND `date` BETWEEN :from AND :through",
            ['from' => $f['from'], 'through' => $f['through']]
        ) ?: [] as $r) {
            $from = OffSite::time_value(isset($r['desk_from']) ? (string) $r['desk_from'] : null);
            $to   = OffSite::time_value(isset($r['desk_to']) ? (string) $r['desk_to'] : null);
            $out[(string) $r['date']][(int) $r['user_id']] = [
                'location' => (string) $r['location'],
                'hours'    => $from && $to ? OffSite::hours_long($from, $to) : '',
            ];
        }

        return $out;
    }

    /** @return array{labels: array<int,string>, live: list<int>} */
    private function desk_labels(): array
    {
        $labels = [];
        $live   = [];
        foreach ($this->db->select("SELECT DeskReservations_desks_id, room_number, desk_number, deleted FROM DeskReservations_desks ORDER BY room_number, desk_number", []) ?: [] as $d) {
            $id = (int) $d['DeskReservations_desks_id'];
            $labels[$id] = trim($d['room_number'] . '-' . $d['desk_number']);
            if (empty($d['deleted'])) {
                $live[] = $id;
            }
        }

        return ['labels' => $labels, 'live' => $live];
    }

    /** The period a date falls in: the Monday of its week, or the first of its month. */
    private static function period(string $date, string $by): array
    {
        $d = new \DateTimeImmutable($date);
        if ($by === 'week') {
            $monday = $d->modify('-' . ((int) $d->format('N') - 1) . ' days');

            return ['key' => $monday->format('Y-m-d'), 'label' => $monday->format('M j')];
        }

        return ['key' => $d->format('Y-m'), 'label' => $d->format('M Y')];
    }

    public function office(array $f, callable $name): array
    {
        $days    = $this->office_days($f);
        $desks   = $this->desk_labels();
        $book    = $days ? $this->bookings($f) : [];
        $away    = $days ? $this->offsite($f) : [];
        $n_desks = count($desks['live']);

        $total = 0;
        $busiest = null;
        $periods = $weekdays = $offsite_periods = $desk_days = $people = [];
        $staff_seen = [];
        $guests = 0;
        $offsite_days = 0;
        // A day's desk count, and by_desk, only ever count desks still in use
        // (the spec's definition of "a desk"); a booking on a since-deleted
        // desk still counts toward a person's own day in person(), below,
        // where the booking is their day regardless of the desk's fate.
        $live = array_flip($desks['live']);

        foreach (self::WEEKDAYS as $w => $label) {
            $weekdays[$w] = ['label' => $label, 'sum' => 0, 'days' => 0];
        }

        foreach ($days as $d) {
            $live_desks = array_intersect_key($book[$d]['desks'] ?? [], $live);
            $count = count($live_desks);
            $total += $count;
            if ($count > 0 && ($busiest === null || $count > $busiest['count'])) {
                $busiest = ['date' => $d, 'count' => $count];
            }

            $p = self::period($d, $f['by']);
            $periods[$p['key']] ??= ['label' => $p['label'], 'key' => $p['key'], 'sum' => 0, 'days' => 0];
            $periods[$p['key']]['sum'] += $count;
            $periods[$p['key']]['days']++;

            $w = (int) (new \DateTimeImmutable($d))->format('N');
            $weekdays[$w]['sum'] += $count;
            $weekdays[$w]['days']++;

            foreach (array_keys($live_desks) as $desk) {
                $desk_days[$desk] = ($desk_days[$desk] ?? 0) + 1;
            }
            foreach (array_keys($book[$d]['staff'] ?? []) as $person) {
                $staff_seen[$person] = true;
                $people[$person]['days_in'] = ($people[$person]['days_in'] ?? 0) + 1;
            }
            foreach ($book[$d]['booked_guests'] ?? [] as $booker => $n) {
                $people[$booker]['guests_booked'] = ($people[$booker]['guests_booked'] ?? 0) + $n;
            }
            $guests += count($book[$d]['guests'] ?? []);

            $offsite_periods[$p['key']] ??= ['label' => $p['label'], 'key' => $p['key'], 'count' => 0];
            foreach (array_keys($away[$d] ?? []) as $person) {
                $offsite_days++;
                $offsite_periods[$p['key']]['count']++;
                $people[$person]['offsite'] = ($people[$person]['offsite'] ?? 0) + 1;
            }
        }

        $n_days = count($days);
        $avg    = $n_days ? round($total / $n_days, 1) : 0.0;

        $by_desk = [];
        foreach ($desks['live'] as $id) {
            $booked = $desk_days[$id] ?? 0;
            $by_desk[] = ['desk' => $desks['labels'][$id], 'days' => $booked, 'pct' => $n_days ? (int) round($booked * 100 / $n_days) : 0];
        }
        usort($by_desk, static fn ($a, $b) => [$b['days'], $a['desk']] <=> [$a['days'], $b['desk']]);

        $rows = [];
        foreach ($people as $user_id => $p) {
            if ($user_id <= 0) {
                continue;
            }
            $rows[] = [
                'user_id' => $user_id, 'name' => $name($user_id, null),
                'days_in' => $p['days_in'] ?? 0, 'offsite' => $p['offsite'] ?? 0, 'guests_booked' => $p['guests_booked'] ?? 0,
            ];
        }
        usort($rows, static fn ($a, $b) => [$b['days_in'], $a['name']] <=> [$a['days_in'], $b['name']]);

        return [
            'office_days' => $n_days,
            'desks'       => $n_desks,
            'avg'         => (float) $avg,
            'pct'         => $n_desks && $n_days ? (int) round($total * 100 / ($n_days * $n_desks)) : 0,
            'busiest'     => $busiest,
            'people_in'   => count($staff_seen),
            'offsite_days' => $offsite_days,
            'by_period'   => array_values(array_map(static fn ($p) => ['label' => $p['label'], 'key' => $p['key'], 'avg' => round($p['sum'] / $p['days'], 1), 'days' => $p['days']], $periods)),
            'by_weekday'  => array_values(array_map(static fn ($w) => ['label' => $w['label'], 'avg' => $w['days'] ? round($w['sum'] / $w['days'], 1) : 0.0], $weekdays)),
            'by_desk'     => $by_desk,
            'offsite_by_period' => array_values($offsite_periods),
            'people'      => $rows,
            'guests'      => $guests,
        ];
    }

    public function person(array $f, int $user_id): array
    {
        $days  = $this->office_days($f);
        $desks = $this->desk_labels();
        $book  = $days ? $this->bookings($f) : [];
        $away  = $days ? $this->offsite($f) : [];

        $in = 0;
        $off = 0;
        $periods = $weekdays = $desk_days = $list = [];
        foreach (self::WEEKDAYS as $w => $label) {
            $weekdays[$w] = ['label' => $label, 'in' => 0, 'offsite' => 0, 'days' => 0];
        }

        foreach ($days as $d) {
            $p = self::period($d, $f['by']);
            $periods[$p['key']] ??= ['label' => $p['label'], 'key' => $p['key'], 'in' => 0, 'offsite' => 0];
            $w = (int) (new \DateTimeImmutable($d))->format('N');
            $weekdays[$w]['days']++;

            // Unlike office()'s counts, a person's own day in still counts a
            // booking on a since-deleted desk, and its label still shows.
            $mine  = array_values(array_unique($book[$d]['staff'][$user_id] ?? []));
            $entry = $away[$d][$user_id] ?? null;

            if ($mine) {
                $in++;
                $periods[$p['key']]['in']++;
                $weekdays[$w]['in']++;
                foreach ($mine as $desk) {
                    $desk_days[$desk] = ($desk_days[$desk] ?? 0) + 1;
                }
            }
            if ($entry) {
                $off++;
                $periods[$p['key']]['offsite']++;
                $weekdays[$w]['offsite']++;
            }
            if ($mine || $entry) {
                $labels = array_map(static fn ($id) => $desks['labels'][$id] ?? '?', $mine);
                sort($labels);
                $list[] = [
                    'date'  => $d,
                    'label' => (new \DateTimeImmutable($d))->format('D M j, Y'),
                    'desk'  => implode(', ', $labels),
                    'place' => $entry['location'] ?? '',
                    'hours' => $mine && $entry ? $entry['hours'] : '',
                ];
            }
        }

        $usual = [];
        foreach ($weekdays as $w) {
            if ($w['days'] > 0 && $w['in'] * 2 >= $w['days']) {
                $usual[] = $w['label'];
            }
        }

        $top = null;
        foreach ($desk_days as $id => $n) {
            $label = $desks['labels'][$id] ?? '?';
            if ($top === null || $n > $top['days'] || ($n === $top['days'] && strcmp($label, $top['desk']) < 0)) {
                $top = ['desk' => $label, 'days' => $n];
            }
        }

        return [
            'office_days'  => count($days),
            'days_in'      => $in,
            'pct'          => $days ? (int) round($in * 100 / count($days)) : 0,
            'offsite_days' => $off,
            'usual'        => $usual,
            'desk'         => $top,
            'by_period'    => array_values($periods),
            'by_weekday'   => array_values(array_map(static fn ($w) => ['label' => $w['label'], 'in' => $w['in'], 'offsite' => $w['offsite']], $weekdays)),
            'days'         => array_reverse($list),
        ];
    }

    /**
     * One row per desk booking (Type Desk) and per off-site entry (Type
     * Off-site), office days only; $f['person'] > 0 keeps only that person's
     * rows. Sorted by date, then person, then type.
     *
     * @return list<array{0:string,1:string,2:string,3:string,4:string,5:string,6:string,7:string}>
     */
    public function csv_rows(array $f, callable $name): array
    {
        $days = $this->office_days($f);
        if (!$days) {
            return [];
        }
        $desks  = $this->desk_labels()['labels'];
        $only   = (int) $f['person'];
        $rows   = [];
        $is_day = array_flip($days);

        //Like person(), and unlike office()'s counts: a booking on a
        //since-deleted desk is still that person's day and is still listed
        //here (as '?' if the desk's own label is gone too).
        foreach ($this->db->select(
            "SELECT dr.`date`, dr.DeskReservations_desks_id, dr.user_id, dr.users_external_id, dr.submitter_user_id
               FROM DeskReservations dr
              WHERE dr.`date` BETWEEN :from AND :through
                AND (dr.user_id > 0 OR dr.users_external_id > 0 OR dr.submitter_user_id > 0)",
            ['from' => $f['from'], 'through' => $f['through']]
        ) ?: [] as $r) {
            $d = (string) $r['date'];
            if (!isset($is_day[$d])) {
                continue;
            }
            $guest  = (int) ($r['users_external_id'] ?? 0);
            $person = $guest > 0 ? 0 : ((int) ($r['user_id'] ?? 0) ?: (int) $r['submitter_user_id']);
            if ($only > 0 && $person !== $only) {
                continue;
            }
            $rows[] = [$d, self::WEEKDAYS[(int) (new \DateTimeImmutable($d))->format('N')],
                $guest > 0 ? $name(0, $guest) . ' (guest)' : $name($person, null), 'Desk',
                $desks[(int) $r['DeskReservations_desks_id']] ?? '?', '', '', $name((int) $r['submitter_user_id'], null)];
        }

        foreach ($this->offsite($f) as $d => $people) {
            if (!isset($is_day[$d])) {
                continue;
            }
            foreach ($people as $user_id => $e) {
                if ($only > 0 && $user_id !== $only) {
                    continue;
                }
                $rows[] = [$d, self::WEEKDAYS[(int) (new \DateTimeImmutable($d))->format('N')], $name($user_id, null), 'Off-site', '', $e['location'], $e['hours'], ''];
            }
        }

        usort($rows, static fn ($a, $b) => [$a[0], $a[2], $a[3]] <=> [$b[0], $b[2], $b[3]]);

        return $rows;
    }

    /**
     * A CSV a spreadsheet opens cleanly, copied from Bluesheets\Reports::csv().
     */
    public static function csv(array $header, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'csv_cell'], $row), escape: '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Copied from Bluesheets\Reports::csv_cell(). */
    public static function csv_cell(mixed $value): string
    {
        $value = (string) $value;

        return (!is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value) === 1) ? "'" . $value : $value;
    }
}
