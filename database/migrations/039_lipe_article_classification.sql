CREATE TABLE IF NOT EXISTS lipe_article_classifications (
    organization_id BIGINT UNSIGNED NOT NULL,
    fiscal_year SMALLINT UNSIGNED NOT NULL,
    vat_code VARCHAR(20) NOT NULL,
    active_treatment ENUM('REVIEW','INCLUDE','EXCLUDE') NOT NULL DEFAULT 'REVIEW',
    passive_treatment ENUM('REVIEW','INCLUDE','EXCLUDE') NOT NULL DEFAULT 'REVIEW',
    reason VARCHAR(255) NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, fiscal_year, vat_code),
    CONSTRAINT fk_lipe_article_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
