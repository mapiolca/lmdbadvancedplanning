CREATE TABLE llx_lmdbplanning_day (
    rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
    fk_task integer NOT NULL,
    work_date date NOT NULL,
    staff integer NOT NULL
) ENGINE=innodb;
