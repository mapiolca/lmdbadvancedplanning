CREATE TABLE llx_lmdbplanning_presence (
    rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
    entity integer NOT NULL,
    board_id integer NOT NULL,
    client_id varchar(64) NOT NULL,
    fk_user integer NOT NULL,
    seen_at integer NOT NULL,
    editing text
) ENGINE=innodb;
