CREATE TABLE IF NOT EXISTS organization_logos (
    organization_id BIGINT UNSIGNED PRIMARY KEY,
    mime_type VARCHAR(16) NOT NULL,
    pixel_width SMALLINT UNSIGNED NOT NULL,
    pixel_height SMALLINT UNSIGNED NOT NULL,
    image_bytes MEDIUMBLOB NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_organization_logos_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
