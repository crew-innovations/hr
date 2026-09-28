-- Migration 0007 - sign-in photos are deleted every evening (storage), employees use the installed app.
SET NAMES utf8mb4;

-- switch existing installs to the new default: delete sign-in photos daily once everyone has signed out
UPDATE settings SET setting_value = '0' WHERE setting_key = 'selfie_retention_days';

INSERT IGNORE INTO migrations (migration) VALUES ('0007_selfie_cleanup_app_required');
