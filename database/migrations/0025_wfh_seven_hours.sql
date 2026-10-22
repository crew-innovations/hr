-- Migration 0025 - work-from-home full day becomes 7 hours (420 active minutes) unless HR already changed it.
UPDATE settings SET setting_value = '420' WHERE setting_key = 'wfh_required_minutes' AND setting_value = '400';
