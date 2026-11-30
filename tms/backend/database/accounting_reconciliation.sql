CREATE TABLE IF NOT EXISTS tms_payment_reconciliations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    theater_id BIGINT UNSIGNED NOT NULL,
    business_date DATE NOT NULL,
    payment_method VARCHAR(20) NOT NULL,
    revision INT UNSIGNED NOT NULL,
    system_count INT UNSIGNED NOT NULL,
    system_amount DECIMAL(16,2) NOT NULL,
    actual_amount DECIMAL(16,2) NOT NULL,
    reference_code VARCHAR(120) NOT NULL,
    note VARCHAR(500) NOT NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    recorder_name VARCHAR(120) NOT NULL,
    recorded_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reconciliation_revision (theater_id,business_date,payment_method,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
