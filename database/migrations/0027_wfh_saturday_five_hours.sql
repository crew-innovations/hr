-- Migration 0027 - Saturday work-from-home full day becomes 5 hours (300 active minutes) unless HR already changed it.
UPDATE settings SET setting_value = '300' WHERE setting_key = 'wfh_saturday_minutes' AND setting_value = '280';
