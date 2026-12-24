ALTER TABLE llx_lmdbplanning_day ADD UNIQUE INDEX uk_lmdbplanning_day_task_date (fk_task, work_date);
ALTER TABLE llx_lmdbplanning_day ADD CONSTRAINT fk_lmdbplanning_day_task FOREIGN KEY (fk_task) REFERENCES llx_projet_task (rowid) ON DELETE CASCADE;
