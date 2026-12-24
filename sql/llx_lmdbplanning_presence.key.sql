ALTER TABLE llx_lmdbplanning_presence ADD UNIQUE INDEX uk_lmdbplanning_presence_client (entity, board_id, fk_user, client_id);
ALTER TABLE llx_lmdbplanning_presence ADD INDEX idx_lmdbplanning_presence_seen (seen_at);
