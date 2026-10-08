-- Migration 0020 - External (S3 / R2) storage for remote-tracker screenshots.
-- When external storage is on, the Crew Tracker app uploads screenshots straight
-- to the bucket (never through this server). We keep only the object key here.
SET NAMES utf8mb4;

ALTER TABLE time_screenshots
    ADD COLUMN storage      VARCHAR(10) NOT NULL DEFAULT 'server' AFTER activity,
    ADD COLUMN object_key   VARCHAR(255) NULL AFTER storage,
    ADD COLUMN confirmed_at DATETIME NULL AFTER object_key;
