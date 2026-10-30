-- Migration 0033 - distraction clips: a short silent screen video (instead of a screenshot) when WhatsApp/YouTube is used.
ALTER TABLE time_screenshots ADD COLUMN media VARCHAR(10) NOT NULL DEFAULT 'image';
