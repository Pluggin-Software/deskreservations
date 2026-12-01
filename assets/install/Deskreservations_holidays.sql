-- Named and charset-ed differently from the other two tables ON PURPOSE:
-- this is what production has, and an install script's job is to describe the
-- schema that exists, not the one we would design today.
--
-- Two things to leave alone unless you are migrating deliberately:
--   * the lowercase "r" in Deskreservations — DeskReservations_desks has a
--     capital one. On a case-sensitive filesystem (every Linux host we deploy
--     to) these are two different tables, so "fixing" the spelling here would
--     silently create an empty second table and the holiday lookup in
--     day_of_week_array_generator() would stop matching anything.
--   * utf8mb3 rather than utf8mb4.
--
-- The primary key and the `deleted` column were added in 1.7 so the holidays
-- admin panel could use SimpleCRUD, which soft-deletes and filters on
-- `deleted` and finds the id column by looking for Key == 'PRI'. The original
-- unique index is kept alongside the primary key because that is what the
-- migration leaves behind on an existing site, and this file has to match it.
create table Deskreservations_holidays
(
    Deskreservations_holidays_id int auto_increment
        primary key,
    date                         date          null,
    deleted                      int default 0 null,
    constraint Deskreservations_holidays_Deskreservations_holidays_id_uindex
        unique (Deskreservations_holidays_id),
    -- One row per date, added in 1.8. A duplicate date is not a meaningful
    -- state: the grid only asks "is this date listed", so a second row for it
    -- changes nothing and makes the list confusing to read. Enforced here
    -- rather than only in the generator, because the Add Holiday form writes
    -- straight to the table.
    constraint Deskreservations_holidays_date_uindex
        unique (`date`)
)
    comment 'holiday lookup table for the university'
    engine = InnoDB
    charset = utf8mb3
    collate = utf8mb3_unicode_ci;
