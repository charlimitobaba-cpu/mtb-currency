-- MTB CURRENCY — À importer dans une base vide, quel que soit son nom.

SET NAMES utf8mb4;

-- 1. DEVISES
CREATE TABLE currencies (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code CHAR(3) NOT NULL,
    name VARCHAR(100) NOT NULL,
    symbol VARCHAR(15) DEFAULT NULL,
    flag VARCHAR(20) DEFAULT NULL,
    decimal_places TINYINT UNSIGNED NOT NULL DEFAULT 2,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_currency_code (code),
    INDEX idx_currency_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. SOURCES DES TAUX
CREATE TABLE api_sources (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    provider_code VARCHAR(100) NOT NULL,
    base_url VARCHAR(500) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    priority SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    last_success_at DATETIME DEFAULT NULL,
    last_error_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_provider_code (provider_code),
    INDEX idx_source_priority (is_active, priority)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. HISTORIQUE DES TAUX
CREATE TABLE exchange_rates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id BIGINT UNSIGNED NOT NULL,
    base_currency_id BIGINT UNSIGNED NOT NULL,
    quote_currency_id BIGINT UNSIGNED NOT NULL,
    rate DECIMAL(30,14) NOT NULL,
    -- 'latest' : taux courant ; 'historical' : journée passée récupérée après coup
    observation_type ENUM('latest','historical') NOT NULL DEFAULT 'latest',
    provider_published_at DATETIME DEFAULT NULL,
    fetched_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_rate_source
        FOREIGN KEY (source_id)
        REFERENCES api_sources(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_rate_base
        FOREIGN KEY (base_currency_id)
        REFERENCES currencies(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_rate_quote
        FOREIGN KEY (quote_currency_id)
        REFERENCES currencies(id)
        ON DELETE RESTRICT,

    CONSTRAINT chk_rate_positive CHECK (rate > 0),

    INDEX idx_rate_lookup (
        source_id,
        base_currency_id,
        quote_currency_id,
        fetched_at
    ),

    INDEX idx_rate_latest (observation_type, fetched_at),

    INDEX idx_rate_history (
        base_currency_id,
        quote_currency_id,
        fetched_at
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. HISTORIQUE DES CONVERSIONS
CREATE TABLE conversion_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_token_hash CHAR(64) NOT NULL,
    base_currency_code CHAR(3) NOT NULL,
    quote_currency_code CHAR(3) NOT NULL,
    amount DECIMAL(24,8) NOT NULL,
    exchange_rate DECIMAL(30,14) NOT NULL,
    converted_amount DECIMAL(24,8) NOT NULL,
    source_id BIGINT UNSIGNED DEFAULT NULL,
    converted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_conversion_source
        FOREIGN KEY (source_id)
        REFERENCES api_sources(id)
        ON DELETE SET NULL,

    INDEX idx_conversion_client (
        client_token_hash,
        converted_at
    ),

    INDEX idx_conversion_pair (
        base_currency_code,
        quote_currency_code
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. DEVISES FAVORITES
CREATE TABLE favorites (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_token_hash CHAR(64) NOT NULL,
    currency_code CHAR(3) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_client_currency (
        client_token_hash,
        currency_code
    ),

    INDEX idx_favorite_client (client_token_hash),

    CONSTRAINT fk_favorite_currency
        FOREIGN KEY (currency_code)
        REFERENCES currencies(code)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. JOURNAL DES ACTUALISATIONS
CREATE TABLE rate_update_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id BIGINT UNSIGNED DEFAULT NULL,
    status ENUM('success','partial','failed') NOT NULL,
    currencies_updated INT UNSIGNED NOT NULL DEFAULT 0,
    error_message TEXT DEFAULT NULL,
    started_at DATETIME NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_update_source
        FOREIGN KEY (source_id)
        REFERENCES api_sources(id)
        ON DELETE SET NULL,

    INDEX idx_update_status (status),
    INDEX idx_update_date (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. PARAMÈTRES
CREATE TABLE app_settings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_setting_key (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. DEVISES INITIALES
INSERT INTO currencies
(code, name, symbol, flag, decimal_places)
VALUES
('XOF', 'Franc CFA BCEAO', 'FCFA', '🇧🇯', 0),
('EUR', 'Euro', '€', '🇪🇺', 2),
('USD', 'Dollar américain', '$', '🇺🇸', 2),
('CAD', 'Dollar canadien', 'C$', '🇨🇦', 2),
('NGN', 'Naira nigérian', '₦', '🇳🇬', 2),
('GHS', 'Cedi ghanéen', 'GH₵', '🇬🇭', 2);

-- 9. SOURCES DE TAUX (aucune ne demande de clé API)
INSERT INTO api_sources (name, provider_code, base_url, is_active, priority)
VALUES
('ExchangeRate-API (open.er-api.com)', 'open_er_api', 'https://open.er-api.com', 1, 1),
('Currency API (fawazahmed0)', 'currency_api', 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api', 1, 2);

-- 10. PARAMÈTRES INITIAUX
INSERT INTO app_settings (setting_key, setting_value)
VALUES
('default_currency', 'XOF'),
('cache_duration_seconds', '900'),
('application_name', 'MTB CURRENCY'),
('default_theme', 'dark'),
('history_enabled', '1'),
('favorites_enabled', '1');
