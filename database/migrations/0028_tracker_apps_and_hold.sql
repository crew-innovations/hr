-- Migration 0028 - per-app/website usage on the tracker, HR manual "mark idle" (hold), WhatsApp as a distraction.
ALTER TABLE employees
    ADD COLUMN tracker_hold TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN tracker_hold_at DATETIME NULL;

CREATE TABLE time_app_usage (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_id  INT UNSIGNED NOT NULL,
    work_date    DATE NOT NULL,
    app_key      VARCHAR(120) NOT NULL,
    category     ENUM('work','distraction','other') NOT NULL DEFAULT 'work',
    seconds      INT UNSIGNED NOT NULL DEFAULT 0,
    last_at      DATETIME NOT NULL,
    UNIQUE KEY uq_app_usage (employee_id, work_date, app_key),
    KEY idx_app_usage_emp (employee_id, work_date),
    CONSTRAINT fk_app_usage_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- make sure WhatsApp counts as a distraction (append if HR has not removed it)
UPDATE settings SET setting_value = CONCAT(setting_value, ', whatsapp')
  WHERE setting_key = 'remote_distraction_words' AND setting_value NOT LIKE '%whatsapp%';
