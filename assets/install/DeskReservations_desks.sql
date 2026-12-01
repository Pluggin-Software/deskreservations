create table DeskReservations_desks
(
    DeskReservations_desks_id int auto_increment
        primary key,
    room_number               varchar(20)          null,
    desk_number               varchar(20)          null,
    standing_desk             tinyint(1) default 0 not null,
    number_of_monitors        int        default 1 not null,
    has_desktop_computer      tinyint(1) default 0 not null,
    can_reserve_whole_office  tinyint(1) default 0 not null,
    comments                  varchar(255)         null,
    user_id                   int        default 0 null comment 'Owner of desk. This indicates the desk is not reservable by anyone, but this user.',
    deleted                   int        default 0 null,
    plan_x                    decimal(6,3)         null comment 'floor plan box, percent of the image; null = not on the plan',
    plan_y                    decimal(6,3)         null,
    plan_w                    decimal(6,3)         null,
    plan_h                    decimal(6,3)         null
)
    comment 'desk info table'
    engine = InnoDB
    charset = utf8mb4
    collate = utf8mb4_general_ci;
