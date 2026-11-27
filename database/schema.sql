CREATE DATABASE IF NOT EXISTS subiza_db
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE subiza_db;

CREATE TABLE IF NOT EXISTS users (
    user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    phone VARCHAR(30) NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('ADMIN', 'USER') NOT NULL DEFAULT 'USER',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS categories (
    category_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(100) NOT NULL UNIQUE,
    description VARCHAR(500) NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS locations (
    location_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    location_name VARCHAR(150) NOT NULL UNIQUE,
    district VARCHAR(100) NULL,
    sector VARCHAR(100) NULL,
    description VARCHAR(500) NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS item_reports (
    report_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    item_name VARCHAR(150) NOT NULL,
    report_type ENUM('LOST', 'FOUND') NOT NULL,
    description TEXT NOT NULL,
    image VARCHAR(100) NULL,
    report_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    item_date DATE NOT NULL,
    status ENUM('ACTIVE', 'MATCHED', 'CLAIMED', 'RECOVERED', 'CLOSED') NOT NULL DEFAULT 'ACTIVE',
    CONSTRAINT fk_report_user FOREIGN KEY (user_id) REFERENCES users(user_id),
    CONSTRAINT fk_report_category FOREIGN KEY (category_id) REFERENCES categories(category_id),
    CONSTRAINT fk_report_location FOREIGN KEY (location_id) REFERENCES locations(location_id),
    INDEX idx_report_search (report_type, status, category_id, item_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS matches (
    match_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lost_report_id INT UNSIGNED NOT NULL,
    found_report_id INT UNSIGNED NOT NULL,
    score TINYINT UNSIGNED NOT NULL DEFAULT 0,
    match_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    match_status ENUM('PENDING', 'CONFIRMED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    CONSTRAINT fk_match_lost FOREIGN KEY (lost_report_id) REFERENCES item_reports(report_id),
    CONSTRAINT fk_match_found FOREIGN KEY (found_report_id) REFERENCES item_reports(report_id),
    CONSTRAINT uq_report_pair UNIQUE (lost_report_id, found_report_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS claims (
    claim_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    found_report_id INT UNSIGNED NOT NULL,
    match_id INT UNSIGNED NULL,
    proof_description TEXT NOT NULL,
    claim_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    claim_status ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    CONSTRAINT fk_claim_user FOREIGN KEY (user_id) REFERENCES users(user_id),
    CONSTRAINT fk_claim_report FOREIGN KEY (found_report_id) REFERENCES item_reports(report_id),
    CONSTRAINT fk_claim_match FOREIGN KEY (match_id) REFERENCES matches(match_id),
    INDEX idx_claim_review (claim_status, claim_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS handovers (
    handover_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    claim_id INT UNSIGNED NOT NULL UNIQUE,
    handled_by INT UNSIGNED NOT NULL,
    handover_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    remarks VARCHAR(1000) NULL,
    CONSTRAINT fk_handover_claim FOREIGN KEY (claim_id) REFERENCES claims(claim_id),
    CONSTRAINT fk_handover_admin FOREIGN KEY (handled_by) REFERENCES users(user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
    notification_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    message VARCHAR(500) NOT NULL,
    link VARCHAR(100) NOT NULL DEFAULT '?page=notifications',
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    related_match_id INT UNSIGNED NULL,
    related_report_id INT UNSIGNED NULL,
    related_claim_id INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_notification_match FOREIGN KEY (related_match_id) REFERENCES matches(match_id) ON DELETE SET NULL,
    CONSTRAINT fk_notification_report FOREIGN KEY (related_report_id) REFERENCES item_reports(report_id) ON DELETE SET NULL,
    CONSTRAINT fk_notification_claim FOREIGN KEY (related_claim_id) REFERENCES claims(claim_id) ON DELETE SET NULL,
    INDEX idx_notification_inbox (user_id, is_read, created_at)
) ENGINE=InnoDB;

INSERT IGNORE INTO categories (category_name, description) VALUES
('Electronics', 'Phones, computers, chargers and other electronic devices'),
('Documents', 'Identity cards, certificates, books and paperwork'),
('Clothing', 'Clothing, shoes and wearable items'),
('Bags & Accessories', 'Bags, wallets, keys and personal accessories'),
('Other', 'Items that do not fit another category');

INSERT IGNORE INTO locations (location_name, district, sector) VALUES
('Karongi College', 'Karongi', 'Bwishyura'),
('Karongi town', 'Karongi', NULL),
('Public transport', NULL, NULL),
('Other location', NULL, NULL);
