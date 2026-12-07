-- Apps that count as WORK time for this employee (not idle), but are still recorded/monitored.
-- Different from allowed_distractions (which also stops the clip): active_apps keep recording.
-- e.g. a support agent on WhatsApp: time counts as active, and the screen clip still records.
ALTER TABLE employees
    ADD COLUMN active_apps VARCHAR(255) NULL AFTER allowed_distractions;
