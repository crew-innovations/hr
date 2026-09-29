-- Migration 0011 - absence emails and phone push notifications.
SET NAMES utf8mb4;

-- when the employee and HR were told about an absence (sent once per day record)
ALTER TABLE attendance_records
    ADD COLUMN absence_alert_at DATETIME NULL AFTER source;

-- phones / browsers that receive push notifications for a login
CREATE TABLE IF NOT EXISTS push_subscriptions (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id          INT UNSIGNED NOT NULL,
    endpoint         TEXT NOT NULL,
    endpoint_hash    CHAR(64) NOT NULL,
    p256dh           VARCHAR(120) NOT NULL,
    auth             VARCHAR(50) NOT NULL,
    user_agent       VARCHAR(255) NULL,
    failures         TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_success_at  DATETIME NULL,
    UNIQUE KEY uq_push_endpoint (endpoint_hash),
    KEY idx_push_user (user_id),
    CONSTRAINT fk_push_subscriptions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- outgoing push notifications (sent in the background, never blocking a request)
CREATE TABLE IF NOT EXISTS push_messages (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    title       VARCHAR(190) NOT NULL,
    body        VARCHAR(500) NULL,
    url         VARCHAR(255) NULL,
    status      ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    error       VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at     DATETIME NULL,
    KEY idx_push_messages_status (status, id),
    CONSTRAINT fk_push_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO migrations (migration) VALUES ('0011_absence_alerts_push');
