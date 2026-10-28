-- Migration 0031 - screenshot budget of 10 per hour, spent on distraction time first (WhatsApp/YouTube).
UPDATE settings SET setting_value = '10' WHERE setting_key = 'remote_shots_per_hour' AND setting_value IN ('6', '60');
