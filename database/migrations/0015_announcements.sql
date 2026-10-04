-- Migration 0015 - company announcements / notice board.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS announcements (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title         VARCHAR(190) NOT NULL,
    body          TEXT NOT NULL,
    audience      ENUM('all','office','remote') NOT NULL DEFAULT 'all',
    pinned        TINYINT(1) NOT NULL DEFAULT 0,
    published_at  DATETIME NOT NULL,
    expires_at    DATE NULL,
    created_by    INT UNSIGNED NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at    DATETIME NULL,
    KEY idx_ann_live (deleted_at, published_at),
    CONSTRAINT fk_ann_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
