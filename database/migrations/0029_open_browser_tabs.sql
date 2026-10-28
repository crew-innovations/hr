-- Migration 0029 - open browser tabs seen on the tracker (read via Windows accessibility; titles only).
CREATE TABLE time_open_tabs (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_id  INT UNSIGNED NOT NULL,
    work_date    DATE NOT NULL,
    title        VARCHAR(160) NOT NULL,
    category     ENUM('work','distraction','other') NOT NULL DEFAULT 'work',
    first_at     DATETIME NOT NULL,
    last_at      DATETIME NOT NULL,
    UNIQUE KEY uq_open_tabs (employee_id, work_date, title),
    KEY idx_open_tabs_emp (employee_id, work_date),
    CONSTRAINT fk_open_tabs_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
