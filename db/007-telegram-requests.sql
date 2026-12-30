CREATE TABLE IF NOT EXISTS telegram_link_requests (
 bot_id VARCHAR(20) NOT NULL,
 telegram_id VARCHAR(20) NOT NULL,
 token_hash CHAR(64) NOT NULL,
 username VARCHAR(32) NOT NULL DEFAULT '',
 display_name VARCHAR(100) NOT NULL DEFAULT '',
 expires_at DATETIME NOT NULL,
 PRIMARY KEY (bot_id,telegram_id), UNIQUE KEY telegram_request_token (token_hash), KEY expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
