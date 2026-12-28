CREATE TABLE llx_lmdbplanning_route (
 rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
 entity integer DEFAULT 1 NOT NULL,
 ref varchar(128) NOT NULL,
 label varchar(180) NOT NULL,
 route_date date NOT NULL,
 status smallint DEFAULT 0 NOT NULL,
 revision integer DEFAULT 1 NOT NULL,
 note_public text,
 note_private text,
 scenario mediumtext NOT NULL,
 date_creation datetime NOT NULL,
 tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 fk_user_creat integer NOT NULL,
 fk_user_modif integer
) ENGINE=innodb;
