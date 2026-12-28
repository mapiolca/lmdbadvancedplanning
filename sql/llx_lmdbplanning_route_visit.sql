CREATE TABLE llx_lmdbplanning_route_visit (
 rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
 entity integer DEFAULT 1 NOT NULL,
 fk_route integer NOT NULL,
 slot_code varchar(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 input_position integer NOT NULL,
 rang integer DEFAULT 0 NOT NULL,
 scenario mediumtext NOT NULL
) ENGINE=innodb;
