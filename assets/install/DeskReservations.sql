create table DeskReservations
(
    DeskReservations_id       int auto_increment
        primary key,
    submitter_user_id         int                                 not null,
    user_id                   int                                 null,
    users_external_id         int                                 null,
    DeskReservations_desks_id int                                 null,
    google_calendar_id        varchar(255)                        null,
    date                      date                                null,
    date_added                datetime  default current_timestamp null,
    -- one booking per desk per day: first come gets it (1.10.4)
    constraint DeskReservations_date_desk_uindex
        unique (date, DeskReservations_desks_id)
)
    comment 'desk reservations: one row per desk per day'
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_general_ci;
