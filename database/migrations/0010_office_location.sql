-- Migration 0010 - sign-in by office location (GPS) as well as, or instead of, the office Wi-Fi.
-- Each sign-in / sign-out keeps where the phone was and how far that is from the office.
SET NAMES utf8mb4;

ALTER TABLE attendance_punches
    ADD COLUMN latitude DECIMAL(9,6) NULL AFTER user_agent,
    ADD COLUMN longitude DECIMAL(9,6) NULL AFTER latitude,
    ADD COLUMN location_accuracy INT UNSIGNED NULL COMMENT 'metres, as reported by the phone' AFTER longitude,
    ADD COLUMN office_distance INT UNSIGNED NULL COMMENT 'metres from the office location' AFTER location_accuracy;

INSERT IGNORE INTO migrations (migration) VALUES ('0010_office_location');
