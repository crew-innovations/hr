-- Migration 0034 - per-employee office video opt-in: HR ticks the office staff whose WhatsApp/YouTube
-- use should be auto-recorded as a silent video during office hours. Off by default (spot-check only).
ALTER TABLE employees ADD COLUMN office_video TINYINT(1) NOT NULL DEFAULT 0;
