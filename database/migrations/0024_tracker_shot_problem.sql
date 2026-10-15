-- Migration 0024 - the Crew Tracker app reports why a screenshot failed, so HR can see it.
ALTER TABLE tracker_agents ADD COLUMN shot_error VARCHAR(255) NULL, ADD COLUMN shot_error_at DATETIME NULL;
