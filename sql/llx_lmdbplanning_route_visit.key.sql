ALTER TABLE llx_lmdbplanning_route_visit ADD UNIQUE INDEX uk_lmdbvisit_slot (entity,fk_route,slot_code);
ALTER TABLE llx_lmdbplanning_route_visit ADD INDEX idx_lmdbvisit_route (fk_route,rang);
