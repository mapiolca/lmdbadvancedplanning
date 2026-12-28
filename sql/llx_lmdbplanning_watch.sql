CREATE TABLE llx_lmdbplanning_watch (
 rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
 entity integer DEFAULT 1 NOT NULL,
 fk_route integer NOT NULL,
 revision integer NOT NULL,
 slot_code varchar(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 service_index integer NOT NULL,
 starts_at bigint NOT NULL,
 ends_at bigint NOT NULL,
 latitude double NOT NULL,
 longitude double NOT NULL,
 thresholds text NOT NULL,
 checked_at bigint DEFAULT 0 NOT NULL,
 severity smallint DEFAULT 0 NOT NULL,
 uncertain smallint DEFAULT 1 NOT NULL,
 urgent smallint DEFAULT 0 NOT NULL,
 last_event varchar(24),
 event_at bigint
) ENGINE=innodb;
