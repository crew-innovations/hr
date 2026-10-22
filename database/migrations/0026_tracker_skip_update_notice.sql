-- Migration 0026 - HR can switch off the "download the new Crew Tracker" notice for one employee.
ALTER TABLE tracker_agents ADD COLUMN skip_update_notice TINYINT(1) NOT NULL DEFAULT 0;
