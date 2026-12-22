CREATE TABLE IF NOT EXISTS vehicles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    plate VARCHAR(20) NOT NULL,
    vin VARCHAR(32) NULL,
    make VARCHAR(80) NOT NULL,
    model VARCHAR(100) NOT NULL,
    registration_date DATE NULL,
    odometer_km INT UNSIGNED NULL,
    archived TINYINT(1) NOT NULL DEFAULT 0,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vehicle_org_id (organization_id, id),
    UNIQUE KEY uq_vehicle_plate (organization_id, plate),
    UNIQUE KEY uq_vehicle_vin (organization_id, vin),
    CONSTRAINT fk_vehicle_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_documents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(120) NOT NULL,
    file_name VARCHAR(120) NOT NULL,
    mime_type VARCHAR(40) NOT NULL,
    file_bytes MEDIUMBLOB NOT NULL,
    sha256 CHAR(64) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vehicle_document_scope (organization_id, vehicle_id, id),
    CONSTRAINT fk_vehicle_document_vehicle FOREIGN KEY (organization_id, vehicle_id) REFERENCES vehicles(organization_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_ocr_reviews (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    base_revision INT UNSIGNED NOT NULL,
    proposed_json JSON NOT NULL,
    reviewed_json JSON NULL,
    status ENUM('PENDING','APPLIED','DISCARDED') NOT NULL DEFAULT 'PENDING',
    created_by BIGINT UNSIGNED NOT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL,
    KEY idx_vehicle_review (organization_id, vehicle_id, status),
    CONSTRAINT fk_vehicle_review_document FOREIGN KEY (organization_id, vehicle_id, document_id)
        REFERENCES vehicle_documents(organization_id, vehicle_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('DEADLINE','MAINTENANCE') NOT NULL,
    title VARCHAR(120) NOT NULL,
    due_date DATE NOT NULL,
    due_km INT UNSIGNED NULL,
    notes VARCHAR(1000) NULL,
    completed_date DATE NULL,
    completion_notes VARCHAR(1000) NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    completed_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_vehicle_task_scope (organization_id, vehicle_id, completed_date, due_date),
    CONSTRAINT fk_vehicle_task_vehicle FOREIGN KEY (organization_id, vehicle_id) REFERENCES vehicles(organization_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_rental_links (
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    rental_contract_id BIGINT UNSIGNED NOT NULL,
    linked_by BIGINT UNSIGNED NOT NULL,
    linked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, rental_contract_id),
    CONSTRAINT fk_vehicle_link_vehicle FOREIGN KEY (organization_id, vehicle_id) REFERENCES vehicles(organization_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_vehicle_link_rental FOREIGN KEY (rental_contract_id) REFERENCES rental_contracts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
