ALTER TABLE llx_lmdbplanning_route ADD UNIQUE INDEX uk_lmdbroute_ref (entity, ref);
ALTER TABLE llx_lmdbplanning_route ADD INDEX idx_lmdbroute_owner (entity, fk_user_creat, status, route_date);
