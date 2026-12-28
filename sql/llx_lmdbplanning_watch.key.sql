ALTER TABLE llx_lmdbplanning_watch ADD UNIQUE INDEX uk_lmdbwatch_visit (entity,fk_route,slot_code,service_index);
ALTER TABLE llx_lmdbplanning_watch ADD INDEX idx_lmdbwatch_due (entity,starts_at);
ALTER TABLE llx_lmdbplanning_watch ADD INDEX idx_lmdbwatch_route (fk_route);
