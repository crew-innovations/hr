-- Migration 0036 - work-from-home workers who do not use the tracker and are always marked Present.
ALTER TABLE employees ADD COLUMN auto_present TINYINT(1) NOT NULL DEFAULT 0;
