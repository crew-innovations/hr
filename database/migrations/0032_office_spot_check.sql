-- Migration 0032 - silent office spot-check screenshots (tracker off): screenshot without a tracking session.
ALTER TABLE time_screenshots
    MODIFY session_id BIGINT UNSIGNED NULL,
    ADD COLUMN on_demand TINYINT(1) NOT NULL DEFAULT 0;
