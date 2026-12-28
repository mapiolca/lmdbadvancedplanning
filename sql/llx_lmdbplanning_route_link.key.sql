ALTER TABLE llx_lmdbplanning_route_link ADD UNIQUE INDEX uk_lmdbroute_slot (entity, fk_route, slot_code);
ALTER TABLE llx_lmdbplanning_route_link ADD INDEX idx_lmdbroute_project (fk_project);
ALTER TABLE llx_lmdbplanning_route_link ADD INDEX idx_lmdbroute_user (fk_user);
