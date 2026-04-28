CREATE DATABASE IF NOT EXISTS it_asset_dashboard CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE it_asset_dashboard;

CREATE TABLE IF NOT EXISTS users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) UNIQUE NOT NULL,
    password_hash VARCHAR(255) DEFAULT NULL,
    avatar_url VARCHAR(512) DEFAULT NULL,
    role ENUM('admin','user') DEFAULT 'user',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS inventory (
    id INT PRIMARY KEY AUTO_INCREMENT,
    model VARCHAR(255) NOT NULL,
    category VARCHAR(100) DEFAULT 'Laptop',
    total_qty INT DEFAULT 0,
    available_qty INT DEFAULT 0,
    purchase_price DECIMAL(10,2) DEFAULT 0.00,
    lifecycle_years INT DEFAULT 3,
    notes TEXT,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS hardware_requests (
    id INT PRIMARY KEY AUTO_INCREMENT,
    task_number VARCHAR(50) UNIQUE NOT NULL,
    laptop_model VARCHAR(255) NOT NULL,
    employee_type ENUM('E','C') NOT NULL,
    quantity INT DEFAULT 1,
    requested_at DATETIME NOT NULL,
    status ENUM('under_review','approved','denied') NOT NULL DEFAULT 'under_review',
    request_description TEXT NULL,
    urgency_level VARCHAR(30) NOT NULL DEFAULT 'standard',
    ai_feasibility_status VARCHAR(50) NOT NULL DEFAULT 'under_review',
    ai_feasibility_reason TEXT NULL,
    fulfilled_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS market_prices (
    id INT PRIMARY KEY AUTO_INCREMENT,
    model VARCHAR(255) NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    category VARCHAR(100) DEFAULT 'Laptop',
    specs TEXT,
    source VARCHAR(255) DEFAULT 'Manual Entry',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS purchase_orders (
    id INT PRIMARY KEY AUTO_INCREMENT,
    model VARCHAR(255) NOT NULL,
    quantity INT NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    total_price DECIMAL(10,2) NOT NULL,
    reason TEXT,
    trigger_type ENUM('auto','manual') DEFAULT 'manual',
    status ENUM('draft','pending','approved','rejected') DEFAULT 'draft',
    created_by INT DEFAULT NULL,
    approved_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS ai_evaluations (
    id INT PRIMARY KEY AUTO_INCREMENT,
    new_product_id INT DEFAULT NULL,
    new_product_model VARCHAR(255) NOT NULL,
    new_product_price DECIMAL(10,2),
    new_product_specs TEXT,
    best_match_id INT DEFAULT NULL,
    best_match_model VARCHAR(255),
    similarity_score DECIMAL(5,2),
    cost_delta DECIMAL(10,2),
    recommendation TEXT,
    reasoning TEXT,
    reasoning_tokens INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_forecasts (
    id INT PRIMARY KEY AUTO_INCREMENT,
    category VARCHAR(100),
    forecast_period VARCHAR(50),
    current_monthly_demand DECIMAL(10,2),
    forecasted_demand DECIMAL(10,2),
    trend VARCHAR(50),
    confidence DECIMAL(5,2),
    recommendation TEXT,
    reasoning TEXT,
    reasoning_tokens INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_analysis_runs (
    id INT PRIMARY KEY AUTO_INCREMENT,
    run_type ENUM('evaluation','forecast','po_draft') NOT NULL,
    status ENUM('pending','completed','failed') DEFAULT 'pending',
    input_data JSON,
    output_data JSON,
    error_message TEXT,
    tokens_used INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    completed_at TIMESTAMP NULL
);

