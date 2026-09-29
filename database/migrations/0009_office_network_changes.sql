-- Migration 0009 - detect when the office internet address changes.
-- An employee who could sign in except that their network is not an office network is
-- recorded here (once per network, employee and day); HR is told and can switch the
-- office network to it with one click.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS network_sightings (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_address   VARCHAR(45) NOT NULL,
    employee_id  INT UNSIGNED NOT NULL,
    seen_on      DATE NOT NULL,
    first_at     DATETIME NOT NULL,
    last_at      DATETIME NOT NULL,
    attempts     INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_network_sighting (ip_address, employee_id, seen_on),
    KEY idx_network_sightings_day (seen_on, ip_address),
    CONSTRAINT fk_network_sightings_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO migrations (migration) VALUES ('0009_office_network_changes');
