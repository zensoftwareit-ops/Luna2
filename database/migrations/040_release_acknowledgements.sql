CREATE TABLE IF NOT EXISTS release_acknowledgements (
    user_id BIGINT UNSIGNED NOT NULL,
    release_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    seen_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, release_id),
    CONSTRAINT fk_release_ack_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
