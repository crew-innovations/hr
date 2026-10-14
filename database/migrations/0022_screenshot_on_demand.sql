-- Migration 0022 - HR "Take screenshot now": the tracker takes one on its next heartbeat.
SET NAMES utf8mb4;
ALTER TABLE employees ADD COLUMN shot_requested_at DATETIME NULL;
