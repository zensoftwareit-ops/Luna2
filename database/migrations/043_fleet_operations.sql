CREATE TABLE IF NOT EXISTS fleet_profiles (
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    tenure ENUM('UNKNOWN','OWNED','LEASING','LOAN','PASSIVE_RENTAL') NOT NULL DEFAULT 'UNKNOWN',
    registry_json JSON NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id,vehicle_id),
    CONSTRAINT fk_fleet_profile_vehicle FOREIGN KEY (organization_id,vehicle_id) REFERENCES vehicles(organization_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_agenda (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('RENTAL','ASSIGNMENT','SERVICE','UNAVAILABLE') NOT NULL,
    status ENUM('QUOTE','RESERVED','OUT','CLOSED','CANCELLED') NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    label VARCHAR(120) NOT NULL,
    customer_id BIGINT UNSIGNED NULL,
    assignee_id BIGINT UNSIGNED NULL,
    terms_json JSON NOT NULL,
    actual_start DATETIME NULL,
    actual_end DATETIME NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fleet_agenda_scope (organization_id,vehicle_id,id),
    KEY idx_fleet_agenda_range (organization_id,vehicle_id,starts_at,ends_at,status),
    CONSTRAINT fk_fleet_agenda_vehicle FOREIGN KEY (organization_id,vehicle_id) REFERENCES vehicles(organization_id,id) ON DELETE CASCADE,
    CONSTRAINT fk_fleet_agenda_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
    CONSTRAINT fk_fleet_agenda_assignee FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_deadlines (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    category ENUM('INSPECTION','INSURANCE','TAX','SERVICE','CONTRACT','CUSTOM') NOT NULL,
    label VARCHAR(120) NOT NULL,
    due_on DATE NULL,
    due_km INT UNSIGNED NULL,
    remind_days SMALLINT UNSIGNED NOT NULL,
    remind_km INT UNSIGNED NOT NULL DEFAULT 0,
    previous_id BIGINT UNSIGNED NULL,
    closed_on DATE NULL,
    expense DECIMAL(13,2) NULL,
    outcome VARCHAR(1000) NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    closed_by BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_fleet_deadline_renewal (previous_id),
    KEY idx_fleet_deadline_org (organization_id,closed_on,due_on),
    CONSTRAINT fk_fleet_deadline_vehicle FOREIGN KEY (organization_id,vehicle_id) REFERENCES vehicles(organization_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    agenda_id BIGINT UNSIGNED NULL,
    action VARCHAR(24) NOT NULL,
    event_key CHAR(32) NULL,
    payload_json JSON NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_fleet_history_vehicle (organization_id,vehicle_id,id),
    UNIQUE KEY uq_fleet_history_event (agenda_id,event_key),
    CONSTRAINT fk_fleet_history_vehicle FOREIGN KEY (organization_id,vehicle_id) REFERENCES vehicles(organization_id,id) ON DELETE CASCADE,
    CONSTRAINT fk_fleet_history_agenda FOREIGN KEY (organization_id,vehicle_id,agenda_id) REFERENCES fleet_agenda(organization_id,vehicle_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fleet_sales_links (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    agenda_id BIGINT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('QUOTE','INVOICE') NOT NULL,
    period_start DATETIME NOT NULL,
    period_end DATETIME NOT NULL,
    UNIQUE KEY uq_fleet_sales_doc (document_id),
    UNIQUE KEY uq_fleet_sales_period (agenda_id,kind,period_start,period_end),
    CONSTRAINT fk_fleet_sales_agenda FOREIGN KEY (organization_id,vehicle_id,agenda_id) REFERENCES fleet_agenda(organization_id,vehicle_id,id) ON DELETE CASCADE,
    CONSTRAINT fk_fleet_sales_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
