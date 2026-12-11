-- 在宝塔已创建的本站数据库中导入。不覆盖已有数据。
CREATE TABLE IF NOT EXISTS recite_state (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
  payload JSON NULL,
  updated_at DATETIME(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO recite_state (id, revision) VALUES (1, 0);

CREATE TABLE IF NOT EXISTS recite_edit_sessions (
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  expires_at DATETIME(3) NOT NULL,
  INDEX ix_recite_session_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS recite_unlock_limits (
  client_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  attempts SMALLINT UNSIGNED NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  INDEX ix_recite_limit_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
