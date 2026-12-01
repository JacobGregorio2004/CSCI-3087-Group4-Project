-- MyPlanner+ password reset migration. Run against the intended database only.
-- Back up first. No existing tables are altered; existing planner data is untouched.
-- Example: mariadb -u group4f26 -p group4f26 < database/password_reset.sql
-- The uploaded upgrade_existing.sql uses signed INT for users.user_id references.
CREATE TABLE IF NOT EXISTS password_reset_tokens (
    user_id INT NOT NULL PRIMARY KEY,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    requested_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    UNIQUE KEY uq_password_reset_token (token_hash),
    CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id)
        REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_reset_limits (
    scope VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ip_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    window_start BIGINT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    PRIMARY KEY (scope, ip_hash),
    INDEX idx_reset_limits_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
