CREATE TABLE llx_lmdbplanning_route_link (
 rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
 entity integer DEFAULT 1 NOT NULL,
 fk_route integer NOT NULL,
 slot_code varchar(50) NOT NULL,
 fk_project integer,
 fk_user integer
) ENGINE=innodb;
