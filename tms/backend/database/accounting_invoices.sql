CREATE TABLE IF NOT EXISTS tms_accounting_invoices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    invoice_number VARCHAR(40) NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    order_code VARCHAR(30) NOT NULL,
    theater_id BIGINT UNSIGNED NOT NULL,
    theater_name VARCHAR(180) NOT NULL,
    customer_name VARCHAR(180) NOT NULL,
    channel VARCHAR(12) NOT NULL,
    payment_method VARCHAR(30) NOT NULL,
    order_created_at DATETIME NOT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    discount_amount DECIMAL(12,2) NOT NULL,
    total_amount DECIMAL(12,2) NOT NULL,
    issued_by BIGINT UNSIGNED NOT NULL,
    issuer_name VARCHAR(120) NOT NULL,
    issued_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tms_invoice_order (order_id),
    UNIQUE KEY uq_tms_invoice_number (invoice_number),
    KEY idx_tms_invoice_theater_date (theater_id, issued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

CREATE TABLE IF NOT EXISTS tms_accounting_invoice_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    invoice_id BIGINT UNSIGNED NOT NULL,
    source_item_id BIGINT UNSIGNED NOT NULL,
    item_type VARCHAR(20) NOT NULL,
    item_code VARCHAR(60) NOT NULL,
    item_name VARCHAR(180) NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    unit_price DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tms_invoice_source_item (invoice_id, source_item_id),
    CONSTRAINT fk_tms_invoice_items_invoice FOREIGN KEY (invoice_id) REFERENCES tms_accounting_invoices (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
