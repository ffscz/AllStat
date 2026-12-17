<?php

require_once __DIR__ . '/providers.php';

/**
 * Verze schématu – fast-path guard: když uložená verze v allstat_settings sedí, allstat_migrate()
 * přeskočí všech ~97 kontrolních dotazů (CREATE TABLE IF NOT EXISTS + information_schema) a stojí
 * 2 dotazy místo ~25 ms na KAŽDÉM requestu.
 *
 * DŮLEŽITÉ: při JAKÉKOLI změně migrací (nová tabulka / sloupec / index, změna katalogu providerů
 * v allstat_default_providers, nové výchozí settings) ZVEDNI tuhle konstantu – jinak se změna na
 * produkci neprovede. Formát: YYYY-MM-DD.N.
 */
const ALLSTAT_SCHEMA_VERSION = '2026-12-17.3';

function allstat_schema_is_current(PDO $pdo): bool
{
    try {
        $statement = $pdo->prepare('SELECT setting_value FROM allstat_settings WHERE setting_key = ?');
        $statement->execute(['schema.version']);

        return $statement->fetchColumn() === ALLSTAT_SCHEMA_VERSION;
    } catch (Throwable) {
        return false; // čerstvá instalace (allstat_settings ještě neexistuje) → plná migrace
    }
}

function allstat_table_exists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->execute([$table]);

    return (int) $statement->fetchColumn() > 0;
}

function allstat_column_exists(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $statement->execute([$table, $column]);

    return (int) $statement->fetchColumn() > 0;
}

function allstat_add_column(PDO $pdo, string $table, string $column, string $definition): void
{
    if (!allstat_column_exists($pdo, $table, $column)) {
        $pdo->exec('ALTER TABLE `' . str_replace('`', '``', $table) . '` ADD COLUMN ' . $definition);
    }
}

function allstat_index_exists(PDO $pdo, string $table, string $index): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $statement->execute([$table, $index]);

    return (int) $statement->fetchColumn() > 0;
}

function allstat_add_index(PDO $pdo, string $table, string $index, string $definition): void
{
    if (allstat_table_exists($pdo, $table) && !allstat_index_exists($pdo, $table, $index)) {
        $pdo->exec('ALTER TABLE `' . str_replace('`', '``', $table) . '` ADD ' . $definition);
    }
}

function allstat_drop_index(PDO $pdo, string $table, string $index): void
{
    if (allstat_table_exists($pdo, $table) && allstat_index_exists($pdo, $table, $index)) {
        try {
            $pdo->exec('ALTER TABLE `' . str_replace('`', '``', $table) . '` DROP INDEX `' . str_replace('`', '``', $index) . '`');
        } catch (Throwable) {
            // A leftover index may still back a foreign key on some engines – leaving it is harmless
            // because the newly-added key already governs writes. Never fatal the request over it.
        }
    }
}

/**
 * Marker migrace tabulek MCP konektoru: nezávislý na schema.version. Dokud sedí, DDL MCP se přeskakuje; zapisuje se až
 * po úspěšném doběhnutí, takže selhání se zkouší znovu při dalších požadavcích.
 */
const ALLSTAT_MCP_SCHEMA_VERSION = '2026-12-13.1';

function allstat_mcp_schema_is_current(PDO $pdo): bool
{
    try {
        $statement = $pdo->prepare('SELECT setting_value FROM allstat_settings WHERE setting_key = ?');
        $statement->execute(['mcp.schema.version']);

        return $statement->fetchColumn() === ALLSTAT_MCP_SCHEMA_VERSION;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Tabulky MCP konektoru (OAuth server Claude / ChatGPT, log požadavků, limiter) a výchozí nastavení. Je izolovaná od
 * zbytku migrace: chyba (např. chybějící právo CREATE) se jen zapíše do error_log a vrací false, zbytek migrace i celá
 * aplikace běží dál. Marker mcp.schema.version se zapíše až po úspěchu; po chybě se další pokus odloží o 5 minut
 * (mcp.schema.retry_after), aby se DDL nezkoušelo při každém požadavku. Dokud marker chybí, allstat_mcp_is_enabled()
 * vrací false.
 */
function allstat_migrate_mcp(PDO $pdo): bool
{
    try {
        if ((int) allstat_migration_setting_value($pdo, 'mcp.schema.retry_after', '0') > time()) {
            return false;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_mcp_clients (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            client_id VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            type ENUM('dcr','cimd') NOT NULL,
            client_name VARCHAR(190) NOT NULL DEFAULT '',
            redirect_uris TEXT NOT NULL,
            metadata MEDIUMTEXT NULL,
            created_at DATETIME NOT NULL,
            fetched_at DATETIME NULL,
            cache_until DATETIME NULL,
            last_used_at DATETIME NULL,
            created_ip VARCHAR(45) NULL,
            UNIQUE KEY uq_mcp_client (client_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_mcp_grants (
            grant_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            client_id VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            client_name VARCHAR(190) NOT NULL DEFAULT '',
            redirect_host VARCHAR(190) NOT NULL DEFAULT '',
            scope VARCHAR(190) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            last_used_at DATETIME NULL,
            revoked_at DATETIME NULL,
            created_ip VARCHAR(45) NULL,
            KEY idx_mcp_grant_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_mcp_tokens (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            kind ENUM('code','access','refresh') NOT NULL,
            grant_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            client_id VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            scope VARCHAR(190) NOT NULL DEFAULT '',
            resource VARCHAR(512) NOT NULL DEFAULT '',
            redirect_uri VARCHAR(1024) NULL,
            code_challenge VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            last_used_at DATETIME NULL,
            UNIQUE KEY uq_mcp_token (token_hash),
            KEY idx_mcp_token_grant (grant_id),
            KEY idx_mcp_token_exp (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

        // 1.6.0: síť a otisk klienta, který obnovovací token otočil (výjimka 15 s jen pro stejného klienta).
        allstat_add_column($pdo, 'allstat_mcp_tokens', 'used_net', 'used_net VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER used_at');
        allstat_add_column($pdo, 'allstat_mcp_tokens', 'used_ua', 'used_ua CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER used_net');

        $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_mcp_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            created_at DATETIME NOT NULL,
            user_id INT UNSIGNED NULL,
            grant_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
            client_name VARCHAR(190) NOT NULL DEFAULT '',
            method VARCHAR(64) NOT NULL,
            tool VARCHAR(64) NULL,
            args_json TEXT NULL,
            status ENUM('ok','error','denied') NOT NULL,
            error VARCHAR(255) NULL,
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            response_bytes INT UNSIGNED NOT NULL DEFAULT 0,
            ip VARCHAR(45) NULL,
            user_agent VARCHAR(190) NULL,
            KEY idx_mcp_log_time (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_mcp_ratelimit (
            bucket VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            window_start INT UNSIGNED NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (bucket, window_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

        // Výchozí stav: vypnuto; adresy (mcp.host_url, mcp.app_url) nastaví administrátor na stránce AI konektory.
        allstat_setting_default($pdo, 'mcp.enabled', '0');
        allstat_setting_default($pdo, 'mcp.access_ttl', '3600');
        allstat_setting_default($pdo, 'mcp.refresh_ttl', '5184000');

        allstat_migration_set_setting($pdo, 'mcp.schema.version', ALLSTAT_MCP_SCHEMA_VERSION);
        $pdo->prepare('DELETE FROM allstat_settings WHERE setting_key = ?')->execute(['mcp.schema.retry_after']);

        return true;
    } catch (Throwable $exception) {
        error_log('AllStat: migrace tabulek MCP selhala, MCP zůstává vypnuté a zkusí se to znovu: ' . $exception->getMessage());

        try {
            allstat_migration_set_setting($pdo, 'mcp.schema.retry_after', (string) (time() + 300));
        } catch (Throwable) {
            // bez zápisu se pokus prostě zopakuje při dalším požadavku
        }

        return false;
    }
}

function allstat_migrate(PDO $pdo): void
{
    // Fast-path: schéma už je na aktuální verzi → přeskočit DDL kontroly (viz ALLSTAT_SCHEMA_VERSION).
    // Denní údržba (retenční mazání) běží dál – sama je gated na 1× denně, takže stojí 1 dotaz.
    if (allstat_schema_is_current($pdo)) {
        if (!allstat_mcp_schema_is_current($pdo)) {
            allstat_migrate_mcp($pdo);
        }

        allstat_run_light_maintenance($pdo);

        return;
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_users (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(190) NOT NULL,
        name VARCHAR(120) NOT NULL,
        role ENUM('admin','user') NOT NULL DEFAULT 'user',
        password_hash VARCHAR(255) NOT NULL,
        totp_secret_enc TEXT NULL,
        totp_last_window BIGINT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        last_login_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY allstat_users_email_unique (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_user_audit_log (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        actor_user_id INT UNSIGNED NULL,
        target_user_id INT UNSIGNED NULL,
        action VARCHAR(80) NOT NULL,
        detail TEXT NULL,
        ip_address VARCHAR(64) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY allstat_user_audit_actor_idx (actor_user_id, created_at),
        KEY allstat_user_audit_target_idx (target_user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Přístup uživatele k webům (2026-10-01): 'all' = všechny weby (výchozí, platí i pro dřívější účty),
    // 'selected' = jen weby z allstat_user_domains. Administrátor vidí vždy všechny (allstat_user_domain_ids v auth.php).
    allstat_add_column($pdo, 'allstat_users', 'domain_access', "domain_access ENUM('all','selected') NOT NULL DEFAULT 'all' AFTER role");
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_user_domains (
        user_id INT UNSIGNED NOT NULL,
        domain_id INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, domain_id),
        KEY allstat_user_domains_domain_idx (domain_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_login_attempts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ip_address VARCHAR(64) NOT NULL,
        email VARCHAR(190) NULL,
        was_success TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY allstat_login_attempts_ip_idx (ip_address, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_settings (
        setting_key VARCHAR(120) PRIMARY KEY,
        setting_value TEXT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    if (allstat_table_exists($pdo, 'data_sources')) {
        allstat_add_column($pdo, 'data_sources', 'supports_oauth', 'supports_oauth TINYINT(1) NOT NULL DEFAULT 1 AFTER category');
        allstat_add_column($pdo, 'data_sources', 'default_scopes', 'default_scopes TEXT NULL AFTER supports_oauth');
        allstat_add_column($pdo, 'data_sources', 'auth_url', 'auth_url VARCHAR(255) NULL AFTER default_scopes');
        allstat_add_column($pdo, 'data_sources', 'token_url', 'token_url VARCHAR(255) NULL AFTER auth_url');
        allstat_add_column($pdo, 'data_sources', 'api_base_url', 'api_base_url VARCHAR(255) NULL AFTER token_url');
        allstat_add_column($pdo, 'data_sources', 'docs_url', 'docs_url VARCHAR(255) NULL AFTER api_base_url');
    }

    if (allstat_table_exists($pdo, 'metrics_daily')) {
        allstat_add_column($pdo, 'metrics_daily', 'engaged_sessions', 'engaged_sessions INT UNSIGNED NOT NULL DEFAULT 0 AFTER visits');
        allstat_add_column($pdo, 'metrics_daily', 'engagement_time_sec', 'engagement_time_sec INT UNSIGNED NOT NULL DEFAULT 0 AFTER engaged_sessions');
        allstat_add_column($pdo, 'metrics_daily', 'new_users', 'new_users INT UNSIGNED NOT NULL DEFAULT 0 AFTER users_count');
        allstat_add_column($pdo, 'metrics_daily', 'revenue', 'revenue DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER conversions');
    }

    if (allstat_table_exists($pdo, 'domain_sources')) {
        allstat_add_column($pdo, 'domain_sources', 'account_label', 'account_label VARCHAR(160) NULL AFTER source_id');
        allstat_add_column($pdo, 'domain_sources', 'property_id', 'property_id VARCHAR(120) NULL AFTER account_label');
        allstat_add_column($pdo, 'domain_sources', 'external_account_id', 'external_account_id VARCHAR(160) NULL AFTER property_id');
        allstat_add_column($pdo, 'domain_sources', 'client_id', 'client_id VARCHAR(255) NULL AFTER external_account_id');
        allstat_add_column($pdo, 'domain_sources', 'client_secret_enc', 'client_secret_enc TEXT NULL AFTER client_id');
        allstat_add_column($pdo, 'domain_sources', 'access_token_enc', 'access_token_enc TEXT NULL AFTER client_secret_enc');
        allstat_add_column($pdo, 'domain_sources', 'refresh_token_enc', 'refresh_token_enc TEXT NULL AFTER access_token_enc');
        allstat_add_column($pdo, 'domain_sources', 'scopes', 'scopes TEXT NULL AFTER refresh_token_enc');
        allstat_add_column($pdo, 'domain_sources', 'auth_url', 'auth_url VARCHAR(255) NULL AFTER scopes');
        allstat_add_column($pdo, 'domain_sources', 'token_url', 'token_url VARCHAR(255) NULL AFTER auth_url');
        allstat_add_column($pdo, 'domain_sources', 'api_base_url', 'api_base_url VARCHAR(255) NULL AFTER token_url');
        allstat_add_column($pdo, 'domain_sources', 'config_json', 'config_json TEXT NULL AFTER api_base_url');
        allstat_add_column($pdo, 'domain_sources', 'is_enabled', 'is_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER config_json');
        allstat_add_column($pdo, 'domain_sources', 'created_at', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER note');
        allstat_add_column($pdo, 'domain_sources', 'updated_at', 'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at');
        allstat_add_column($pdo, 'domain_sources', 'quota_json', 'quota_json TEXT NULL AFTER note');
        allstat_add_column($pdo, 'domain_sources', 'quota_updated_at', 'quota_updated_at DATETIME NULL AFTER quota_json');
        allstat_add_column($pdo, 'domain_sources', 'config_json_enc', 'config_json_enc TEXT NULL AFTER config_json');
        allstat_add_column($pdo, 'domain_sources', 'backfill_completed_at', 'backfill_completed_at DATETIME NULL AFTER quota_updated_at');
        // Kdy napojení naposledy zpracoval cron (i neúspěšně): dávkový režim podle toho bere jen napojení, která dnes ještě nedošla.
        allstat_add_column($pdo, 'domain_sources', 'last_cron_at', 'last_cron_at DATETIME NULL AFTER last_sync_at');

        // Allow multiple connections of the same provider per domain (two Facebook pages, two
        // Instagram accounts – possibly on different Meta accounts). Re-key uniqueness to include
        // property_id so distinct pages/accounts coexist, yet the exact same page can't be added
        // twice. Add the new (domain_id-leftmost) unique before dropping the old one so the
        // domain_id foreign key never loses its supporting index.
        allstat_add_index($pdo, 'domain_sources', 'domain_sources_provider_property_unique', 'UNIQUE KEY domain_sources_provider_property_unique (domain_id, source_id, property_id)');
        allstat_drop_index($pdo, 'domain_sources', 'domain_sources_unique');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS provider_metrics_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        source_id INT UNSIGNED NOT NULL,
        connection_id INT UNSIGNED NULL,
        metric_date DATE NOT NULL,
        metric_key VARCHAR(80) NOT NULL,
        dimension VARCHAR(120) NOT NULL DEFAULT '',
        metric_value DECIMAL(20,4) NOT NULL DEFAULT 0,
        UNIQUE KEY provider_metrics_conn_unique (domain_id, connection_id, metric_date, metric_key, dimension),
        KEY provider_metrics_conn_date_idx (domain_id, connection_id, metric_date),
        KEY provider_metrics_source_idx (source_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Microsoft Reporting API returns an asynchronous request ID valid for at most one day.
    // Keep it per connection/report/range so a later sync can resume polling.
    $pdo->exec("CREATE TABLE IF NOT EXISTS microsoft_ads_report_jobs (
        connection_id INT UNSIGNED NOT NULL,
        report_type VARCHAR(16) NOT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        report_request_id VARCHAR(40) NOT NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (connection_id, report_type, start_date, end_date),
        KEY microsoft_ads_report_jobs_created_idx (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Existing installs: re-key provider_metrics_daily from the provider grain (source_id =
    // data_sources.id) to the connection grain (connection_id = domain_sources.id). Without this,
    // two connections of the same provider on one domain (e.g. two Facebook pages, two Instagram
    // accounts on different Meta accounts) would overwrite each other's daily metrics.
    if (allstat_table_exists($pdo, 'provider_metrics_daily')) {
        allstat_add_column($pdo, 'provider_metrics_daily', 'connection_id', 'connection_id INT UNSIGNED NULL AFTER source_id');

        if (allstat_column_exists($pdo, 'provider_metrics_daily', 'connection_id') && allstat_table_exists($pdo, 'domain_sources')) {
            // Backfill from the historically-unique (domain_id, source_id) connection – a clean 1:1 today.
            try {
                $pdo->exec("
                    UPDATE provider_metrics_daily pm
                    INNER JOIN domain_sources ds ON ds.domain_id = pm.domain_id AND ds.source_id = pm.source_id
                    SET pm.connection_id = ds.id
                    WHERE pm.connection_id IS NULL
                ");
            } catch (Throwable) {
                // Mid-migration race on a fresh DB – the backfill simply retries on the next request.
            }
            // Add the connection-grain keys first, so the (domain_id-leftmost) FK never loses an index,
            // then drop the old provider-grain unique that would otherwise still merge two pages.
            allstat_add_index($pdo, 'provider_metrics_daily', 'provider_metrics_conn_unique', 'UNIQUE KEY provider_metrics_conn_unique (domain_id, connection_id, metric_date, metric_key, dimension)');
            allstat_add_index($pdo, 'provider_metrics_daily', 'provider_metrics_conn_date_idx', 'KEY provider_metrics_conn_date_idx (domain_id, connection_id, metric_date)');
            allstat_add_index($pdo, 'provider_metrics_daily', 'provider_metrics_source_idx', 'KEY provider_metrics_source_idx (source_id)');
            allstat_drop_index($pdo, 'provider_metrics_daily', 'provider_metrics_unique');
        }
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_sources_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        source VARCHAR(80) NOT NULL,
        sessions INT UNSIGNED NOT NULL DEFAULT 0,
        conversions INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY ai_sources_daily_unique (domain_id, metric_date, source),
        KEY ai_sources_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS referrers_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        source VARCHAR(190) NOT NULL,
        sessions INT UNSIGNED NOT NULL DEFAULT 0,
        conversions INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY referrers_daily_unique (domain_id, metric_date, source),
        KEY referrers_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS events_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        event_name VARCHAR(120) NOT NULL,
        event_count INT UNSIGNED NOT NULL DEFAULT 0,
        key_events INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY events_daily_unique (domain_id, metric_date, event_name),
        KEY events_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Trychtýře (2026-10-01): events_source_daily = eventy z trychtýřů rozpadlé podle zdroje/média/kampaně
    // (plní GA4 sync jen pro eventy z aktivních trychtýřů), allstat_funnels = konfigurace trychtýřů (kroky v JSON).
    // Unikátní klíč: 4 + 3 + 4 × 120 + 4 × 190 + 4 × 120 + 4 × 190 + 4 × 2 B = 2 495 B (< 3 072 B, MySQL 8.4 i MariaDB 11.4).
    $pdo->exec("CREATE TABLE IF NOT EXISTS events_source_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        event_name VARCHAR(120) NOT NULL,
        channel VARCHAR(80) NOT NULL DEFAULT '',
        source VARCHAR(190) NOT NULL DEFAULT '',
        medium VARCHAR(120) NOT NULL DEFAULT '',
        campaign VARCHAR(190) NOT NULL DEFAULT '',
        event_count INT UNSIGNED NOT NULL DEFAULT 0,
        total_users INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY events_source_daily_unique (domain_id, metric_date, event_name, source, medium, campaign),
        KEY events_source_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_funnels (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        name VARCHAR(120) NOT NULL,
        steps_json TEXT NOT NULL,
        breakdown VARCHAR(20) NOT NULL DEFAULT 'channel',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY allstat_funnels_domain_sort_idx (domain_id, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Události webu (1.6.0): ručně zapsané události pro graf, report pro AI a MCP (lib/annotations.php).
    // date_to NULL = jednodenní událost; created_by NULL = autor smazaný nebo zápis bez účtu.
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_annotations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        date_from DATE NOT NULL,
        date_to DATE NULL,
        title VARCHAR(160) NOT NULL,
        note VARCHAR(1000) NULL,
        category VARCHAR(20) NOT NULL DEFAULT 'other',
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY allstat_annotations_domain_date_idx (domain_id, date_from),
        CONSTRAINT allstat_annotations_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Cíle a tempo plnění (1.6.0, lib/goals.php): metrika z pevného katalogu, období měsíc nebo rok (period_start =
    // 1. den), connection_id = domain_sources.id u metrik zdroje, 0 u metrik webu (NOT NULL kvůli unikátnímu klíči).
    // direction: up = víc je lépe, down = méně je lépe (strop, např. útrata nebo PNO).
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_goals (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric VARCHAR(40) NOT NULL,
        connection_id INT UNSIGNED NOT NULL DEFAULT 0,
        period_type ENUM('month','year') NOT NULL DEFAULT 'month',
        period_start DATE NOT NULL,
        target_value DECIMAL(20,4) NOT NULL,
        direction ENUM('up','down') NOT NULL DEFAULT 'up',
        note VARCHAR(255) NULL,
        created_by INT UNSIGNED NULL,
        updated_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY allstat_goals_unique (domain_id, metric, connection_id, period_type, period_start),
        KEY allstat_goals_domain_period_idx (domain_id, period_start),
        CONSTRAINT allstat_goals_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS gsc_pages_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        page VARCHAR(255) NOT NULL,
        clicks INT UNSIGNED NOT NULL DEFAULT 0,
        impressions INT UNSIGNED NOT NULL DEFAULT 0,
        position DECIMAL(6,2) NOT NULL DEFAULT 0,
        UNIQUE KEY gsc_pages_daily_unique (domain_id, metric_date, page),
        KEY gsc_pages_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS geo_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        country VARCHAR(80) NOT NULL DEFAULT '(not set)',
        region VARCHAR(120) NOT NULL DEFAULT '(not set)',
        sessions INT UNSIGNED NOT NULL DEFAULT 0,
        users INT UNSIGNED NOT NULL DEFAULT 0,
        conversions INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY geo_daily_unique (domain_id, metric_date, country, region),
        KEY geo_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS device_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        device VARCHAR(40) NOT NULL DEFAULT '(other)',
        sessions INT UNSIGNED NOT NULL DEFAULT 0,
        users INT UNSIGNED NOT NULL DEFAULT 0,
        conversions INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY device_daily_unique (domain_id, metric_date, device),
        KEY device_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS pages_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        path VARCHAR(220) NOT NULL,
        views INT UNSIGNED NOT NULL DEFAULT 0,
        sessions INT UNSIGNED NOT NULL DEFAULT 0,
        conversions INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY pages_daily_unique (domain_id, metric_date, path),
        KEY pages_daily_path_idx (path),
        KEY pages_daily_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // UTM campaign tracking (GA4): campaign × source × medium × landing page per day → lets the
    // dashboard answer "people from utm_campaign=X landed on page Y and converted Z times".
    $pdo->exec("CREATE TABLE IF NOT EXISTS utm_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        campaign VARCHAR(150) NOT NULL DEFAULT '(not set)',
        source VARCHAR(120) NOT NULL DEFAULT '(not set)',
        medium VARCHAR(60) NOT NULL DEFAULT '(none)',
        content VARCHAR(120) NOT NULL DEFAULT '(not set)',
        landing_page VARCHAR(190) NOT NULL DEFAULT '',
        sessions INT UNSIGNED NOT NULL DEFAULT 0,
        conversions INT UNSIGNED NOT NULL DEFAULT 0,
        engaged_sessions INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY utm_daily_unique (domain_id, metric_date, campaign, source, medium, content, landing_page),
        KEY utm_daily_domain_date_idx (domain_id, metric_date),
        KEY utm_daily_campaign_idx (campaign)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // utm_content (GA4 sessionManualAdContent) for A/B variant tracking. Added after the table so existing
    // installs self-upgrade; the unique key is rebuilt ONCE to include it (table stays empty until the
    // first GA4 sync, so nothing is lost). The COLUMN_NAME check keeps the ALTER from running every request.
    allstat_add_column($pdo, 'utm_daily', 'content', "content VARCHAR(120) NOT NULL DEFAULT '(not set)' AFTER medium");
    $utmKeyHasContent = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utm_daily' AND INDEX_NAME = 'utm_daily_unique' AND COLUMN_NAME = 'content'")->fetchColumn();
    if ($utmKeyHasContent === 0) {
        try { $pdo->exec("ALTER TABLE utm_daily DROP INDEX utm_daily_unique"); } catch (Throwable) {}
        $pdo->exec("ALTER TABLE utm_daily ADD UNIQUE KEY utm_daily_unique (domain_id, metric_date, campaign, source, medium, content, landing_page)");
    }
    // Tržby (GA4 totalRevenue) podle kanálu a UTM, 1.5.5. Doplní je další synchronizace GA4.
    allstat_add_column($pdo, 'utm_daily', 'revenue', 'revenue DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER engaged_sessions');
    if (allstat_table_exists($pdo, 'traffic_sources_daily')) {
        allstat_add_column($pdo, 'traffic_sources_daily', 'revenue', 'revenue DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER conversions');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS social_posts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        connection_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        network VARCHAR(20) NOT NULL DEFAULT 'facebook',
        post_id VARCHAR(150) NOT NULL,
        message VARCHAR(500) NULL,
        permalink VARCHAR(400) NULL,
        reactions INT UNSIGNED NOT NULL DEFAULT 0,
        comments INT UNSIGNED NOT NULL DEFAULT 0,
        shares INT UNSIGNED NOT NULL DEFAULT 0,
        impressions INT UNSIGNED NOT NULL DEFAULT 0,
        reach INT UNSIGNED NOT NULL DEFAULT 0,
        engagement INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY social_posts_unique (connection_id, post_id),
        KEY social_posts_conn_date_idx (connection_id, metric_date),
        KEY social_posts_domain_date_idx (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Post type (post / reel / story) so the dashboard can label Reels/Stories – added after the
    // table so existing installs pick it up too.
    allstat_add_column($pdo, 'social_posts', 'post_type', "post_type VARCHAR(20) NOT NULL DEFAULT 'post' AFTER network");
    // Enriched post-level fields (added after the base table so existing prod installs self-upgrade):
    //  - published_at: EXACT publish datetime in the app timezone (Europe/Prague). metric_date stays the
    //    local date derived from it, but the full timestamp lets us show the real time + a best-time heatmap.
    //  - post_format: photo/video/reel/link/status/album/share – media format (vs post_type post/reel/story).
    //  - post_clicks / video_views: post-level insights (need read_insights; best-effort, 0 when unavailable).
    //  - r_*: reactions broken down by type (like/love/haha/wow/sad/angry) for the sentiment card.
    allstat_add_column($pdo, 'social_posts', 'published_at', "published_at DATETIME NULL AFTER metric_date");
    allstat_add_column($pdo, 'social_posts', 'post_format', "post_format VARCHAR(24) NOT NULL DEFAULT '' AFTER post_type");
    allstat_add_column($pdo, 'social_posts', 'post_clicks', "post_clicks INT UNSIGNED NOT NULL DEFAULT 0 AFTER impressions");
    allstat_add_column($pdo, 'social_posts', 'video_views', "video_views INT UNSIGNED NOT NULL DEFAULT 0 AFTER post_clicks");
    // Reels: total watch time (seconds) + plays. Populated by the FB video_reels / IG reels sync branch.
    allstat_add_column($pdo, 'social_posts', 'watch_time_sec', "watch_time_sec INT UNSIGNED NOT NULL DEFAULT 0 AFTER video_views");
    allstat_add_column($pdo, 'social_posts', 'plays', "plays INT UNSIGNED NOT NULL DEFAULT 0 AFTER watch_time_sec");
    // IG kvalita obsahu: uložení (saved) + celkové interakce (total_interactions = like+comment+save+share).
    // „Uložení" je nejsilnější signál kvality; plní IG media-insight batch v meta_graph enginu.
    allstat_add_column($pdo, 'social_posts', 'saved', "saved INT UNSIGNED NOT NULL DEFAULT 0 AFTER shares");
    allstat_add_column($pdo, 'social_posts', 'total_interactions', "total_interactions INT UNSIGNED NOT NULL DEFAULT 0 AFTER saved");
    // IG Stories: odpovědi + navigace (celkem posunů/odchodů) – retence stories. Plní story branch meta_graph enginu.
    allstat_add_column($pdo, 'social_posts', 'story_replies', "story_replies INT UNSIGNED NOT NULL DEFAULT 0 AFTER total_interactions");
    allstat_add_column($pdo, 'social_posts', 'story_navigation', "story_navigation INT UNSIGNED NOT NULL DEFAULT 0 AFTER story_replies");
    // Organic/paid split (Business Suite "Zobrazení/Dosah z Propagované"). Not in the Graph API since
    // 15.6.2026, so these are filled by the CSV import; organic = total (impressions/reach) minus paid.
    allstat_add_column($pdo, 'social_posts', 'views_paid', "views_paid INT UNSIGNED NOT NULL DEFAULT 0 AFTER impressions");
    allstat_add_column($pdo, 'social_posts', 'reach_paid', "reach_paid INT UNSIGNED NOT NULL DEFAULT 0 AFTER reach");
    foreach (['r_like', 'r_love', 'r_haha', 'r_wow', 'r_sad', 'r_angry'] as $rcol) {
        allstat_add_column($pdo, 'social_posts', $rcol, "$rcol INT UNSIGNED NOT NULL DEFAULT 0 AFTER reactions");
    }
    // FB „virální" protějšky: reakce/komentáře VČETNĚ přesdílení příspěvku. Sloupce reactions/comments drží
    // nově jen originál (= číslo z Business Suite), tyhle dva nesou širší insight (post_reactions_by_type_total
    // resp. post_activity_by_action_type), aby se dal rozdíl ukázat v detailu a nezmizel z dat.
    allstat_add_column($pdo, 'social_posts', 'reactions_viral', "reactions_viral INT UNSIGNED NOT NULL DEFAULT 0 AFTER r_angry");
    allstat_add_column($pdo, 'social_posts', 'comments_viral', "comments_viral INT UNSIGNED NOT NULL DEFAULT 0 AFTER comments");
    // Detail příspěvku po vzoru Business Suite: prokliky na odkaz zvlášť od ostatních klikům a dosah mezi sledujícími.
    allstat_add_column($pdo, 'social_posts', 'link_clicks', "link_clicks INT UNSIGNED NOT NULL DEFAULT 0 AFTER post_clicks");
    allstat_add_column($pdo, 'social_posts', 'fan_reach', "fan_reach INT UNSIGNED NOT NULL DEFAULT 0 AFTER reach_paid");
    allstat_add_column($pdo, 'social_posts', 'clicks_json', "clicks_json VARCHAR(255) NOT NULL DEFAULT '' AFTER link_clicks");
    // YouTube videa (network='youtube'): délka videa, průměrná doba/procento zhlédnutí, odběratelé získaní
    // z videa a náhled – JSON, ať kvůli každé další per-video metrice nevzniká nový sloupec.
    allstat_add_column($pdo, 'social_posts', 'stats_json', "stats_json VARCHAR(500) NOT NULL DEFAULT '' AFTER clicks_json");
    // Náhled příspěvku FB/IG uložený v media/thumbs (lib/social-thumbs.php): název souboru, '-' = příspěvek
    // obrázek nemá, '' = zatím nestaženo.
    allstat_add_column($pdo, 'social_posts', 'thumb_file', "thumb_file VARCHAR(64) NOT NULL DEFAULT '' AFTER stats_json");
    // One-time (idempotentní): LinkedIn napojení na verzované REST API. Neverzované /v2 LinkedIn ukončil 16. 12. 2024.
    try {
        $pdo->exec("UPDATE domain_sources SET api_base_url = 'https://api.linkedin.com/rest' WHERE api_base_url = 'https://api.linkedin.com/v2'");
        $pdo->exec("UPDATE data_sources SET api_base_url = 'https://api.linkedin.com/rest' WHERE provider_key = 'linkedin_company' AND api_base_url = 'https://api.linkedin.com/v2'");
    } catch (Throwable) { /* starší schéma bez sloupce */ }

    // One-time (idempotentní): denní zobrazení Instagramu jako běžná metrika `views` pro horní kartu „Zobrazení“.
    // Synchronizace je od 3. 11. 2026 ukládá sama; starší dny se doplní z uloženého rozpadu views_follow
    // (sledující + nesledující + neznámí = zobrazení za den). Doplní jen chybějící dny, hodnoty uložené synchronizací nepřepisuje.
    try {
        $pdo->exec("INSERT IGNORE INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value)
            SELECT domain_id, source_id, connection_id, metric_date, 'views', '', SUM(metric_value)
            FROM provider_metrics_daily WHERE metric_key = 'views_follow' AND dimension <> ''
            GROUP BY domain_id, source_id, connection_id, metric_date");
    } catch (Throwable) { /* bez okruhu není co doplňovat */ }
    // One-time cleanup (naturally idempotent): the now-retired video_reels edge stored reels under a BARE
    // video id (no underscore), on which post insights 400 → reach stayed 0; after a re-backfill they would
    // also duplicate the real pageid_postid reels that come from published_posts. The current engine never
    // creates bare-id reels, so this DELETE removes the orphans on the first run and then matches nothing.
    try {
        $pdo->exec("DELETE FROM social_posts WHERE network = 'facebook' AND post_type = 'reel' AND post_id NOT LIKE '%\\_%'");
    } catch (Throwable) { /* pre-post_type install, nothing to clean */ }

    // Zařazení příspěvků do kolekcí sítě (YouTube playlisty = „kategorie" kanálu). Jeden příspěvek smí být
    // ve více kolekcích; membership se při každém aktuálním syncu přepisuje celá (malá tabulka).
    $pdo->exec("CREATE TABLE IF NOT EXISTS social_collections (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        connection_id INT UNSIGNED NOT NULL,
        collection_id VARCHAR(150) NOT NULL,
        title VARCHAR(255) NOT NULL,
        post_id VARCHAR(150) NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY social_collections_unique (connection_id, collection_id, post_id),
        KEY social_collections_post_idx (connection_id, post_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Meta Ads souhrny za CELOU dobu kampaně / sestavy / reklamy (insights bez time_increment). Jen odtud jde
    // skutečná frekvence (zobrazení ÷ unikátní dosah): denní řádky v provider_metrics_daily počítají téhož
    // člověka každý den znovu. Plus cíl kampaně (objective) a optimalizace sestavy, podle kterých se kampaň
    // hodnotí (povědomí cenou za zobrazení, návštěvnost cenou za proklik). Přepisuje se při každém aktuálním syncu.
    $pdo->exec("CREATE TABLE IF NOT EXISTS meta_ads_totals (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        connection_id INT UNSIGNED NOT NULL,
        level VARCHAR(10) NOT NULL,
        entity_id VARCHAR(40) NOT NULL,
        name VARCHAR(120) NOT NULL,
        objective VARCHAR(40) NOT NULL DEFAULT '',
        optimization_goal VARCHAR(40) NOT NULL DEFAULT '',
        impressions BIGINT UNSIGNED NOT NULL DEFAULT 0,
        reach BIGINT UNSIGNED NOT NULL DEFAULT 0,
        spend DECIMAL(14,2) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY meta_ads_totals_unique (connection_id, level, entity_id),
        KEY meta_ads_totals_name_idx (connection_id, level, name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Temporary "Share for AI" links – tokenized, short-lived, public-while-valid export of one view.
    $pdo->exec("CREATE TABLE IF NOT EXISTS share_links (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        token CHAR(48) NOT NULL,
        domain_id INT UNSIGNED NOT NULL,
        view_source_id INT UNSIGNED NOT NULL DEFAULT 0,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        format VARCHAR(8) NOT NULL DEFAULT 'md',
        granularity VARCHAR(10) NOT NULL DEFAULT 'day',
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY share_links_token (token),
        KEY share_links_expires (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Long-lived, revocable read-only feed tokens for Google Sheets =IMPORTDATA (see lib/feed.php).
    // No fixed date range – the rolling window (range_key) resolves at request time.
    $pdo->exec("CREATE TABLE IF NOT EXISTS feed_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        token CHAR(48) NOT NULL,
        domain_id INT UNSIGNED NOT NULL,
        view_source_id INT UNSIGNED NOT NULL DEFAULT 0,
        shape VARCHAR(12) NOT NULL DEFAULT 'series',
        granularity VARCHAR(10) NOT NULL DEFAULT 'month',
        range_key VARCHAR(24) NOT NULL DEFAULT 'last_12_months',
        format VARCHAR(8) NOT NULL DEFAULT 'csv',
        label VARCHAR(120) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_access_at DATETIME NULL,
        revoked_at DATETIME NULL,
        UNIQUE KEY feed_tokens_token (token),
        KEY feed_tokens_domain (domain_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
    // 1.6.0: token se ukládá jen jako SHA-256 (únik databáze nedá funkční odkazy), volitelná platnost.
    allstat_add_column($pdo, 'feed_tokens', 'token_hash', 'token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER token');
    allstat_add_column($pdo, 'feed_tokens', 'expires_at', 'expires_at DATETIME NULL AFTER revoked_at');
    allstat_add_index($pdo, 'feed_tokens', 'feed_tokens_hash', 'UNIQUE KEY feed_tokens_hash (token_hash)');
    $pdo->exec('ALTER TABLE feed_tokens MODIFY token CHAR(48) NULL');
    $pdo->exec('UPDATE feed_tokens SET token_hash = SHA2(token, 256), token = NULL WHERE token IS NOT NULL');

    // E-commerce items (GA4 itemName report) → top products. Only populated on e-commerce properties.
    $pdo->exec("CREATE TABLE IF NOT EXISTS items_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        item_name VARCHAR(200) NOT NULL,
        items_viewed INT UNSIGNED NOT NULL DEFAULT 0,
        items_added_to_cart INT UNSIGNED NOT NULL DEFAULT 0,
        items_purchased INT UNSIGNED NOT NULL DEFAULT 0,
        item_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY items_daily_unique (domain_id, metric_date, item_name),
        KEY items_daily_domain_date (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Audience demographics (GA4 userAgeBracket × userGender). Needs Google Signals; aggregate-only estimate.
    $pdo->exec("CREATE TABLE IF NOT EXISTS demographics_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        age_bracket VARCHAR(20) NOT NULL DEFAULT 'unknown',
        gender VARCHAR(20) NOT NULL DEFAULT 'unknown',
        users INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY demographics_daily_unique (domain_id, metric_date, age_bracket, gender),
        KEY demographics_daily_domain_date (domain_id, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS domain_source_deletions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        source_id INT UNSIGNED NULL,
        deleted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reason VARCHAR(80) NOT NULL DEFAULT 'source_deleted',
        KEY domain_source_deletions_domain_idx (domain_id, deleted_at),
        KEY domain_source_deletions_source_idx (source_id),
        CONSTRAINT domain_source_deletions_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE,
        CONSTRAINT domain_source_deletions_source_fk FOREIGN KEY (source_id) REFERENCES data_sources (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Počet různých uživatelů za období (2026-10-06): GA4 activeUsers za celé období se z denních hodnot sečíst
    // nedá, proto ho GA4 sync ukládá pro běžná období (posledních 7/30/90/365 dní, měsíce, roky) zvlášť.
    $pdo->exec("CREATE TABLE IF NOT EXISTS period_users (
        domain_id INT UNSIGNED NOT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        active_users INT UNSIGNED NOT NULL DEFAULT 0,
        new_users INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (domain_id, start_date, end_date),
        KEY period_users_updated (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // One-time (idempotentní): stahování historie dřív ztlumilo IG follower_count na 30 dní (Meta ho dává jen za
    // posledních 30 dní a odmítnutí starého okna se bralo jako zrušená metrika). Zrušit tato ztlumení, ať denní
    // sync noví sledující hned zase stahuje a díru za posledních 29 dní sám dorovná.
    try {
        foreach ($pdo->query("SELECT setting_key, setting_value FROM allstat_settings WHERE setting_key LIKE 'meta.dead.%'")->fetchAll(PDO::FETCH_ASSOC) as $deadRow) {
            $deadList = json_decode((string) $deadRow['setting_value'], true);
            if (is_array($deadList) && array_key_exists('follower_count', $deadList)) {
                unset($deadList['follower_count']);
                allstat_migration_set_setting($pdo, (string) $deadRow['setting_key'], json_encode($deadList));
            }
        }
    } catch (Throwable) { /* nastavení nejsou kritická */ }

    // Google účty (2026-10-22): jedno přihlášení Googlem pro víc webů (lib/google-accounts.php). Napojení
    // s oauth_account_id bere token z účtu, ostatní napojení mají dál vlastní Client ID a tokeny.
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_oauth_accounts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        provider VARCHAR(20) NOT NULL DEFAULT 'google',
        label VARCHAR(120) NOT NULL,
        account_email VARCHAR(190) NULL,
        account_sub VARCHAR(64) NULL,
        access_token_enc TEXT NULL,
        refresh_token_enc TEXT NULL,
        token_expires_at DATETIME NULL,
        scopes TEXT NULL,
        status ENUM('ok','warning','error') NOT NULL DEFAULT 'warning',
        note VARCHAR(220) NULL,
        discovery_json MEDIUMTEXT NULL,
        discovered_at DATETIME NULL,
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY allstat_oauth_accounts_provider_idx (provider, account_email),
        UNIQUE KEY allstat_oauth_accounts_sub_unique (provider, account_sub)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
    // sub = stálé ID Google účtu (2026-10-22.2), podle něj se pozná stejný účet při obnovení připojení.
    allstat_add_column($pdo, 'allstat_oauth_accounts', 'account_sub', 'account_sub VARCHAR(64) NULL AFTER account_email');
    allstat_add_index($pdo, 'allstat_oauth_accounts', 'allstat_oauth_accounts_sub_unique', 'UNIQUE KEY allstat_oauth_accounts_sub_unique (provider, account_sub)');
    allstat_add_column($pdo, 'domain_sources', 'oauth_account_id', 'oauth_account_id INT UNSIGNED NULL AFTER source_id');

    // Jazyk rozhraní (2026-10-22.3, lib/i18n.php): u uživatele (NULL = výchozí jazyk instalace) a výchozí pro instalaci.
    allstat_add_column($pdo, 'allstat_users', 'locale', 'locale VARCHAR(5) NULL AFTER domain_access');
    allstat_setting_default($pdo, 'app.locale', 'cs');
    allstat_add_index($pdo, 'domain_sources', 'domain_sources_oauth_account_idx', 'KEY domain_sources_oauth_account_idx (oauth_account_id)');

    // Kontext pro AI u každého webu (2026-10-29.1, Administrace → AI konektory). Dřívější společný text z Nastavení
    // (share.org_context) se jednou zkopíruje k webům, které vlastní ještě nemají, takže se chování nezmění.
    // Nastavení zůstává kvůli návratu na 1.4 (čte jen ho); příznak brání tomu, aby pozdější migrace vrátila
    // text k webu, u kterého ho správce smazal.
    allstat_add_column($pdo, 'domains', 'ai_context', 'ai_context TEXT NULL AFTER url');
    $contextCopied = $pdo->query("SELECT 1 FROM allstat_settings WHERE setting_key = 'share.org_context_copied' LIMIT 1")->fetchColumn();
    if ($contextCopied === false) {
        $legacyContext = $pdo->query("SELECT setting_value FROM allstat_settings WHERE setting_key = 'share.org_context' LIMIT 1")->fetchColumn();
        if ($legacyContext !== false && trim((string) $legacyContext) !== '') {
            $pdo->prepare('UPDATE domains SET ai_context = ? WHERE ai_context IS NULL')->execute([trim((string) $legacyContext)]);
        }
        allstat_setting_default($pdo, 'share.org_context_copied', '1');
    }

    allstat_migrate_mcp($pdo); // izolované: selhání DDL MCP nesmí zastavit zbytek migrace ani aplikaci

    // Kratší platnost přístupového tokenu MCP (2026-10-30.1): výchozí 8 h → 1 h, AI aplikace si token obnoví sama
    // přes obnovovací token. Mění se jen dosavadní výchozí hodnota a jen jednou (příznak), vlastní hodnotu správce
    // ani pozdější změnu na 8 h migrace nepřepíše.
    $ttlMigrated = $pdo->query("SELECT 1 FROM allstat_settings WHERE setting_key = 'mcp.access_ttl_1h' LIMIT 1")->fetchColumn();
    if ($ttlMigrated === false) {
        $pdo->prepare("UPDATE allstat_settings SET setting_value = '3600' WHERE setting_key = 'mcp.access_ttl' AND setting_value = '28800'")->execute();
        allstat_setting_default($pdo, 'mcp.access_ttl_1h', '1');
    }

    // Záložní kódy 2FA (2026-10-30.2, lib/backup-codes.php): jen bcrypt hash, smazáním uživatele zmizí i kódy.
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_totp_backup_codes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        used_at DATETIME NULL,
        KEY allstat_totp_backup_codes_user_idx (user_id, used_at),
        CONSTRAINT allstat_totp_backup_codes_user_fk FOREIGN KEY (user_id) REFERENCES allstat_users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Passkeys (2026-12-09.2, lib/passkeys.php): veřejný klíč v PEM, credential ID v base64url a pro vyhledání jeho
    // SHA-256; na účtu náhodný identifikátor pro WebAuthn a režim přihlášení (0 = passkey stačí, 1 = ještě kód z aplikace).
    allstat_add_column($pdo, 'allstat_users', 'passkey_user_handle', 'passkey_user_handle CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER totp_last_window');
    allstat_add_column($pdo, 'allstat_users', 'passkey_requires_totp', 'passkey_requires_totp TINYINT(1) NOT NULL DEFAULT 0 AFTER passkey_user_handle');
    // 1.6.0: verze přihlašovacích údajů; změna hesla, 2FA nebo režimu passkey ji zvýší a ukončí ostatní přihlášení.
    allstat_add_column($pdo, 'allstat_users', 'session_epoch', 'session_epoch INT UNSIGNED NOT NULL DEFAULT 0 AFTER passkey_requires_totp');
    allstat_add_index($pdo, 'allstat_users', 'allstat_users_passkey_handle_unique', 'UNIQUE KEY allstat_users_passkey_handle_unique (passkey_user_handle)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_passkeys (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        credential_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        credential_id VARCHAR(1400) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        public_key TEXT NOT NULL,
        sign_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
        rp_id VARCHAR(253) NOT NULL,
        origin VARCHAR(300) NOT NULL,
        name VARCHAR(100) NOT NULL,
        aaguid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
        backup_eligible TINYINT(1) NOT NULL DEFAULT 0,
        backed_up TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME NULL,
        UNIQUE KEY allstat_passkeys_credential_unique (credential_hash),
        KEY allstat_passkeys_user_idx (user_id),
        CONSTRAINT allstat_passkeys_user_fk FOREIGN KEY (user_id) REFERENCES allstat_users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // E-mailové kampaně (2026-12-09.1, lib/email.php): jedna řada na kampaň nebo automatizaci, celoživotní čísla.
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_campaigns (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        connection_id INT UNSIGNED NOT NULL,
        campaign_id VARCHAR(100) NOT NULL,
        kind VARCHAR(20) NOT NULL DEFAULT 'campaign',
        name VARCHAR(255) NOT NULL DEFAULT '',
        subject VARCHAR(255) NULL,
        state VARCHAR(30) NULL,
        metric_date DATE NOT NULL,
        sent_at DATETIME NULL,
        utm_campaign VARCHAR(190) NULL,
        recipients INT UNSIGNED NOT NULL DEFAULT 0,
        delivered INT UNSIGNED NOT NULL DEFAULT 0,
        opens INT UNSIGNED NOT NULL DEFAULT 0,
        unique_opens INT UNSIGNED NOT NULL DEFAULT 0,
        clicks INT UNSIGNED NOT NULL DEFAULT 0,
        unique_clicks INT UNSIGNED NOT NULL DEFAULT 0,
        bounces INT UNSIGNED NOT NULL DEFAULT 0,
        spam_complaints INT UNSIGNED NOT NULL DEFAULT 0,
        unsubscribes INT UNSIGNED NOT NULL DEFAULT 0,
        orders INT UNSIGNED NOT NULL DEFAULT 0,
        revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
        new_orders INT UNSIGNED NOT NULL DEFAULT 0,
        new_revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
        currency CHAR(3) NULL,
        attribution_model VARCHAR(20) NULL,
        extra_json TEXT NULL,
        stats_at DATETIME NULL,
        orders_at DATETIME NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY email_campaigns_unique (connection_id, campaign_id),
        KEY email_campaigns_conn_date_idx (connection_id, metric_date),
        KEY email_campaigns_domain_date_idx (domain_id, metric_date),
        CONSTRAINT email_campaigns_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Objednávky připsané kampaním (Leadhub): jen otisk čísla objednávky, aby šly tržby sečíst bez dvojího započtení.
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_campaign_orders (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        connection_id INT UNSIGNED NOT NULL,
        campaign_id VARCHAR(100) NOT NULL,
        order_ref CHAR(32) NOT NULL,
        metric_date DATE NOT NULL,
        value DECIMAL(14,2) NOT NULL DEFAULT 0,
        currency CHAR(3) NULL,
        UNIQUE KEY email_campaign_orders_unique (connection_id, campaign_id, order_ref),
        KEY email_campaign_orders_conn_date_idx (connection_id, metric_date),
        CONSTRAINT email_campaign_orders_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Google Merchant Center (lib/google-merchant.php): výkon produktů po dnech a poslední stav produktů ve feedu.
    // ID produktu rozlišuje velikost písmen, proto binární porovnání.
    $pdo->exec("CREATE TABLE IF NOT EXISTS gmc_product_daily (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        connection_id INT UNSIGNED NOT NULL,
        metric_date DATE NOT NULL,
        offer_id VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        title VARCHAR(255) NOT NULL DEFAULT '',
        marketing_method VARCHAR(20) NOT NULL DEFAULT '',
        currency VARCHAR(3) NOT NULL DEFAULT '',
        clicks INT UNSIGNED NOT NULL DEFAULT 0,
        impressions INT UNSIGNED NOT NULL DEFAULT 0,
        conversions DECIMAL(12,2) NOT NULL DEFAULT 0,
        conversion_value DECIMAL(14,2) NOT NULL DEFAULT 0,
        UNIQUE KEY gmc_product_daily_unique (connection_id, metric_date, offer_id, marketing_method, currency),
        KEY gmc_product_daily_domain_date_idx (domain_id, metric_date),
        CONSTRAINT gmc_product_daily_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gmc_products (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        connection_id INT UNSIGNED NOT NULL,
        product_key VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        offer_id VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        language VARCHAR(10) NOT NULL DEFAULT '',
        feed_label VARCHAR(20) NOT NULL DEFAULT '',
        title VARCHAR(255) NOT NULL DEFAULT '',
        status VARCHAR(20) NOT NULL DEFAULT '',
        source_kind VARCHAR(10) NOT NULL DEFAULT '',
        issues_json TEXT NULL,
        availability VARCHAR(30) NOT NULL DEFAULT '',
        expires_on DATE NULL,
        price DECIMAL(14,2) NULL,
        currency VARCHAR(3) NULL,
        benchmark_price DECIMAL(14,2) NULL,
        benchmark_country VARCHAR(5) NULL,
        checked_on DATE NOT NULL,
        UNIQUE KEY gmc_products_unique (connection_id, product_key),
        KEY gmc_products_offer_idx (connection_id, offer_id),
        KEY gmc_products_status_idx (connection_id, source_kind, status),
        CONSTRAINT gmc_products_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
    // Ceny trhu v dalších zemích, kam produkt ze stejného feedu míří; cena z domácí země je přímo v gmc_products.
    $pdo->exec("CREATE TABLE IF NOT EXISTS gmc_product_prices (
        connection_id INT UNSIGNED NOT NULL,
        country CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        product_key VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        domain_id INT UNSIGNED NOT NULL,
        price DECIMAL(14,2) NOT NULL,
        benchmark_price DECIMAL(14,2) NOT NULL,
        currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        PRIMARY KEY (connection_id, country, product_key),
        CONSTRAINT gmc_product_prices_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // WooCommerce (lib/woocommerce.php): objednávky e-shopu bez osobních údajů, zákazník a číslo objednávky jen jako otisk.
    $pdo->exec("CREATE TABLE IF NOT EXISTS shop_orders (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        domain_id INT UNSIGNED NOT NULL,
        connection_id INT UNSIGNED NOT NULL,
        order_ref CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        customer_ref CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
        ordered_at DATETIME NOT NULL,
        status VARCHAR(30) NOT NULL DEFAULT '',
        is_paid TINYINT(1) NOT NULL DEFAULT 0,
        purchase_no INT UNSIGNED NULL,
        currency VARCHAR(3) NOT NULL DEFAULT '',
        total DECIMAL(14,2) NOT NULL DEFAULT 0,
        tax DECIMAL(14,2) NOT NULL DEFAULT 0,
        shipping DECIMAL(14,2) NOT NULL DEFAULT 0,
        refunded DECIMAL(14,2) NOT NULL DEFAULT 0,
        country VARCHAR(2) NOT NULL DEFAULT '',
        source_type VARCHAR(20) NOT NULL DEFAULT '',
        source_name VARCHAR(60) NOT NULL DEFAULT '',
        created_via VARCHAR(20) NOT NULL DEFAULT '',
        seen_at DATETIME NOT NULL,
        UNIQUE KEY shop_orders_unique (connection_id, order_ref),
        KEY shop_orders_date_idx (connection_id, ordered_at),
        KEY shop_orders_customer_idx (connection_id, customer_ref, ordered_at),
        CONSTRAINT shop_orders_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
    allstat_add_column($pdo, 'shop_orders', 'source_name', "source_name VARCHAR(60) NOT NULL DEFAULT '' AFTER source_type");

    // Doručování zpráv (1.6.0, lib/delivery.php): profily odesílání, přiřazení k webům, odběry a fronta.
    allstat_migrate_delivery($pdo);

    allstat_seed_provider_catalog($pdo);
    allstat_setting_default($pdo, 'security.enforce_2fa', '0');
    allstat_setting_default($pdo, 'sync.cron_secret', bin2hex(random_bytes(16)));
    allstat_setting_default($pdo, 'app.public_base_url', '/allstat');
    allstat_setting_default($pdo, 'storage.metric_retention_days', '1095');
    allstat_setting_default($pdo, 'storage.deleted_connection_retention_days', '30');

    allstat_add_index($pdo, 'domains', 'domains_active_name_idx', 'KEY domains_active_name_idx (is_active, name)');
    allstat_add_index($pdo, 'sync_logs', 'sync_logs_created_idx', 'KEY sync_logs_created_idx (created_at)');
    allstat_add_index($pdo, 'allstat_user_audit_log', 'allstat_user_audit_created_idx', 'KEY allstat_user_audit_created_idx (created_at)');
    allstat_add_index($pdo, 'allstat_login_attempts', 'allstat_login_attempts_email_created_idx', 'KEY allstat_login_attempts_email_created_idx (email, created_at)');

    // One-time (naturally idempotent): Graph API v20.0 končí 24. 9. 2026 (Marketing API v20 je mrtvé
    // už od 5/2025 a jen se tiše auto-přesouvalo na novější) → uložené URL napojení přepnout na v25.0
    // (vydáno 2/2026, nejnovější k 7/2026). Katalog data_sources se přepíše sám z providers.php přes
    // upsert v allstat_seed_provider_catalog; tady se opraví per-connection kopie v domain_sources.
    // Po přepnutí už REPLACE nic nenajde (WHERE nic nematchne).
    try {
        $pdo->exec("UPDATE domain_sources
            SET auth_url = REPLACE(auth_url, '/v20.0', '/v25.0'),
                token_url = REPLACE(token_url, '/v20.0', '/v25.0'),
                api_base_url = REPLACE(api_base_url, '/v20.0', '/v25.0')
            WHERE api_base_url LIKE '%facebook.com/v20.0%' OR token_url LIKE '%facebook.com/v20.0%' OR auth_url LIKE '%facebook.com/v20.0%'");
    } catch (Throwable) { /* stará instalace bez těch sloupců */ }

    // 1.6.0: tajemství uložená starou verzí bez šifry zašifrovat (dešifrování je už nepřijme). S výchozím klíčem
    // se nic nemění; rotace klíče v admin/security.php je zašifruje také.
    try {
        require_once __DIR__ . '/crypto.php';
        allstat_crypto_encrypt_plaintext($pdo, allstat_crypto_file_config());
    } catch (Throwable $exception) {
        // Verze schématu se nezapíše: migrace se zopakuje, jinak by nešifrovaná tajemství (i TOTP) zůstala nečitelná.
        error_log('AllStat: zašifrování starých tajemství selhalo: ' . $exception->getMessage());

        return;
    }

    // Až po úspěšném doběhnutí VŠECH kroků – kdyby cokoli výše selhalo, verze se nezapíše
    // a příští request migraci zopakuje (všechny kroky jsou idempotentní).
    allstat_migration_set_setting($pdo, 'schema.version', ALLSTAT_SCHEMA_VERSION);

    allstat_run_light_maintenance($pdo);
}

/**
 * Tabulky doručování zpráv (lib/delivery.php). Hesla SMTP a adresy webhooků jsou šifrované (allstat_encrypt_secret)
 * a zařazené do rotace klíče v admin/security.php. Smazání webu nebo uživatele maže jeho přiřazení, odběry
 * i zprávy ve frontě (cizí klíče, mazání v lib/admin-repository.php a lib/users.php, pojistka v údržbě).
 */
function allstat_migrate_delivery(PDO $pdo): void
{
    // Profil odesílání: e-mail (SMTP, PHP mail()) nebo webhook (Teams, Slack, Discord, obecný JSON). is_default je 1
    // jen u výchozího profilu, jinak NULL (unikátní index tak hlídá nejvýš jeden výchozí). fingerprints = otisky
    // instalace (JSON), na kterých správce odesílání potvrdil; jinde je odesílání pozastavené (kopie databáze).
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_delivery_profiles (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        kind VARCHAR(20) NOT NULL,
        is_default TINYINT(1) NULL,
        smtp_host VARCHAR(253) NULL,
        smtp_port SMALLINT UNSIGNED NULL,
        smtp_security VARCHAR(10) NULL,
        smtp_user VARCHAR(255) NULL,
        smtp_password_enc TEXT NULL,
        from_email VARCHAR(190) NULL,
        from_name VARCHAR(120) NULL,
        reply_to VARCHAR(190) NULL,
        hourly_limit SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        webhook_url_enc TEXT NULL,
        webhook_host VARCHAR(253) NULL,
        fingerprints TEXT NULL,
        last_test_at DATETIME NULL,
        last_test_ok TINYINT(1) NULL,
        last_test_message VARCHAR(500) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY allstat_delivery_profiles_default_unique (is_default)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // E-mailový profil webu (bez řádku nebo NULL = výchozí profil instalace). Smazaný profil vrátí web na výchozí.
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_domain_delivery (
        domain_id INT UNSIGNED NOT NULL PRIMARY KEY,
        email_profile_id INT UNSIGNED NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY allstat_domain_delivery_profile_idx (email_profile_id),
        CONSTRAINT allstat_domain_delivery_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE,
        CONSTRAINT allstat_domain_delivery_profile_fk FOREIGN KEY (email_profile_id) REFERENCES allstat_delivery_profiles (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Webhooky webu: libovolný počet, každý zvlášť pro typ zprávy (upozornění, týdenní souhrn).
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_domain_webhooks (
        domain_id INT UNSIGNED NOT NULL,
        profile_id INT UNSIGNED NOT NULL,
        message_type VARCHAR(30) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (domain_id, profile_id, message_type),
        KEY allstat_domain_webhooks_profile_idx (profile_id),
        CONSTRAINT allstat_domain_webhooks_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE,
        CONSTRAINT allstat_domain_webhooks_profile_fk FOREIGN KEY (profile_id) REFERENCES allstat_delivery_profiles (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");

    // Odběry: uživatel si sám zapíná typ zprávy po webech; domain_id NULL = systémové zprávy (jen správci). Výchozí vypnuto.
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_notify_subscriptions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        domain_id INT UNSIGNED NULL,
        message_type VARCHAR(30) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY allstat_notify_subscriptions_unique (user_id, domain_id, message_type),
        KEY allstat_notify_subscriptions_domain_idx (domain_id, message_type),
        CONSTRAINT allstat_notify_subscriptions_user_fk FOREIGN KEY (user_id) REFERENCES allstat_users (id) ON DELETE CASCADE,
        CONSTRAINT allstat_notify_subscriptions_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
    // Den týdenního souhrnu (2026-12-11.1): 1 = pondělí až 5 = pátek, NULL = výchozí den instalace (notify.weekly_day).
    allstat_add_column($pdo, 'allstat_users', 'notify_weekly_day', 'notify_weekly_day TINYINT UNSIGNED NULL AFTER locale');

    // Fronta zpráv: jedna řádka = jedna zpráva jednomu příjemci (e-mail) nebo jednomu webhooku. Obsah je strukturovaný
    // (message_json) v jazyce příjemce, podobu pro e-mail nebo službu sestaví až odeslání. Adresa příjemce se ve frontě
    // neukládá, čte se při odeslání z allstat_users. Časy zapisuje PHP (časové pásmo aplikace), ne MySQL.
    $pdo->exec("CREATE TABLE IF NOT EXISTS allstat_outbox (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message_type VARCHAR(30) NOT NULL,
        channel VARCHAR(10) NOT NULL,
        profile_id INT UNSIGNED NULL,
        user_id INT UNSIGNED NULL,
        domain_id INT UNSIGNED NULL,
        domain_ids VARCHAR(2000) NULL,
        locale VARCHAR(5) NOT NULL DEFAULT 'cs',
        subject VARCHAR(255) NOT NULL,
        message_json MEDIUMTEXT NOT NULL,
        dedupe_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        next_attempt_at DATETIME NOT NULL,
        last_attempt_at DATETIME NULL,
        claimed_at DATETIME NULL,
        sent_at DATETIME NULL,
        last_error VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY allstat_outbox_dedupe_unique (dedupe_hash),
        KEY allstat_outbox_status_next_idx (status, next_attempt_at),
        KEY allstat_outbox_profile_attempt_idx (profile_id, last_attempt_at),
        KEY allstat_outbox_user_idx (user_id),
        KEY allstat_outbox_domain_idx (domain_id),
        KEY allstat_outbox_created_idx (created_at),
        CONSTRAINT allstat_outbox_profile_fk FOREIGN KEY (profile_id) REFERENCES allstat_delivery_profiles (id) ON DELETE SET NULL,
        CONSTRAINT allstat_outbox_user_fk FOREIGN KEY (user_id) REFERENCES allstat_users (id) ON DELETE CASCADE,
        CONSTRAINT allstat_outbox_domain_fk FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci");
}

function allstat_seed_provider_catalog(PDO $pdo): void
{
    if (!allstat_table_exists($pdo, 'data_sources')) {
        return;
    }

    $statement = $pdo->prepare("INSERT INTO data_sources
        (provider_key, name, category, supports_oauth, default_scopes, auth_url, token_url, api_base_url, docs_url)
        VALUES (:provider_key, :name, :category, :supports_oauth, :default_scopes, :auth_url, :token_url, :api_base_url, :docs_url)
        ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            category = VALUES(category),
            supports_oauth = VALUES(supports_oauth),
            default_scopes = VALUES(default_scopes),
            auth_url = VALUES(auth_url),
            token_url = VALUES(token_url),
            api_base_url = VALUES(api_base_url),
            docs_url = VALUES(docs_url)");

    foreach (allstat_default_providers() as $provider) {
        $statement->execute($provider);
    }
}

function allstat_setting_default(PDO $pdo, string $key, string $value): void
{
    $statement = $pdo->prepare('INSERT IGNORE INTO allstat_settings (setting_key, setting_value) VALUES (?, ?)');
    $statement->execute([$key, $value]);
}

function allstat_migration_setting_value(PDO $pdo, string $key, string $fallback): string
{
    $row = allstat_fetch_one($pdo, 'SELECT setting_value FROM allstat_settings WHERE setting_key = ?', [$key]);

    return (string) ($row['setting_value'] ?? $fallback);
}

function allstat_migration_set_setting(PDO $pdo, string $key, string $value): void
{
    $statement = $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $statement->execute([$key, $value]);
}

function allstat_batched_delete(PDO $pdo, string $sql, array $params, int $batch = 5000, int $maxBatches = 200): void
{
    // DELETE ... LIMIT in a loop → never one giant locking statement on shared hosting.
    $statement = $pdo->prepare($sql . ' LIMIT ' . (int) $batch);
    for ($i = 0; $i < $maxBatches; $i++) {
        $statement->execute($params);
        if ($statement->rowCount() < $batch) {
            break;
        }
    }
}

function allstat_run_light_maintenance(PDO $pdo): void
{
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');

    // Daily-gated: skip the whole scan/purge if already run today (keeps per-request cost ~0).
    if (allstat_migration_setting_value($pdo, 'storage.last_maintenance_date', '') === $today) {
        return;
    }

    allstat_mark_orphan_metric_domains($pdo);

    $metricRetention = max(30, min(3650, (int) allstat_migration_setting_value($pdo, 'storage.metric_retention_days', '1095')));
    $deletedConnectionRetention = max(30, min(3650, (int) allstat_migration_setting_value($pdo, 'storage.deleted_connection_retention_days', '30')));
    $metricCutoff = (new DateTimeImmutable('today'))->modify('-' . $metricRetention . ' days')->format('Y-m-d');
    $deletedConnectionCutoff = (new DateTimeImmutable('today'))->modify('-' . $deletedConnectionRetention . ' days')->format('Y-m-d H:i:s');
    $syncCutoff = (new DateTimeImmutable('today'))->modify('-180 days')->format('Y-m-d H:i:s');
    $auditCutoff = (new DateTimeImmutable('today'))->modify('-365 days')->format('Y-m-d H:i:s');

    if (allstat_table_exists($pdo, 'period_users')) {
        allstat_batched_delete($pdo, 'DELETE FROM period_users WHERE end_date < ?', [$metricCutoff]);
    }

    foreach (['search_queries_daily', 'landing_pages_daily', 'pages_daily', 'device_daily', 'traffic_sources_daily', 'ai_sources_daily', 'referrers_daily', 'metrics_daily', 'geo_daily', 'events_daily', 'events_source_daily', 'gsc_pages_daily', 'provider_metrics_daily', 'items_daily', 'demographics_daily', 'utm_daily', 'social_posts', 'email_campaigns', 'email_campaign_orders', 'gmc_product_daily'] as $table) {
        if (allstat_table_exists($pdo, $table)) {
            allstat_batched_delete($pdo, "DELETE FROM $table WHERE metric_date < ?", [$metricCutoff]);

            if (allstat_table_exists($pdo, 'domain_sources') && allstat_table_exists($pdo, 'domain_source_deletions')) {
                allstat_batched_delete($pdo, "
                    DELETE FROM $table
                    WHERE domain_id IN (
                        SELECT domain_id FROM (
                            SELECT dsd.domain_id
                            FROM domain_source_deletions dsd
                            LEFT JOIN domain_sources ds ON ds.domain_id = dsd.domain_id
                            WHERE ds.id IS NULL
                            GROUP BY dsd.domain_id
                            HAVING MAX(dsd.deleted_at) < ?
                        ) expired_domains
                    )
                ", [$deletedConnectionCutoff]);
            }
        }
    }

    if (allstat_table_exists($pdo, 'sync_logs')) {
        allstat_batched_delete($pdo, 'DELETE FROM sync_logs WHERE created_at < ?', [$syncCutoff]);
    }

    // Kolekce (YouTube playlisty) po smazaném napojení: nemají domain_id ani metric_date, uklidit podle FK.
    if (allstat_table_exists($pdo, 'social_collections') && allstat_table_exists($pdo, 'domain_sources')) {
        allstat_batched_delete($pdo, 'DELETE FROM social_collections WHERE connection_id NOT IN (SELECT id FROM domain_sources)', []);
    }
    if (allstat_table_exists($pdo, 'meta_ads_totals') && allstat_table_exists($pdo, 'domain_sources')) {
        allstat_batched_delete($pdo, 'DELETE FROM meta_ads_totals WHERE connection_id NOT IN (SELECT id FROM domain_sources)', []);
    }
    if (allstat_table_exists($pdo, 'gmc_products') && allstat_table_exists($pdo, 'domain_sources')) {
        allstat_batched_delete($pdo, 'DELETE FROM gmc_products WHERE connection_id NOT IN (SELECT id FROM domain_sources)', []);
    }
    if (allstat_table_exists($pdo, 'gmc_product_prices') && allstat_table_exists($pdo, 'domain_sources')) {
        allstat_batched_delete($pdo, 'DELETE FROM gmc_product_prices WHERE connection_id NOT IN (SELECT id FROM domain_sources)', []);
        try {
            $pdo->exec("DELETE FROM allstat_settings WHERE setting_key LIKE 'gmc.issue\\_%' AND CAST(SUBSTRING_INDEX(setting_key, '.', -1) AS UNSIGNED) NOT IN (SELECT id FROM domain_sources)");
        } catch (Throwable $exception) {
            // Jen úklid: chyba nesmí zastavit migraci, která běží na každé stránce.
            error_log('AllStat: úklid souhrnů Merchant Center selhal: ' . $exception->getMessage());
        }
    }
    // Objednávky e-shopu nemají retenci podle dne (bez první objednávky by se z vracejícího zákazníka stal nový),
    // zmizí hned s napojením.
    if (allstat_table_exists($pdo, 'shop_orders') && allstat_table_exists($pdo, 'domain_sources')) {
        allstat_batched_delete($pdo, 'DELETE FROM shop_orders WHERE connection_id NOT IN (SELECT id FROM domain_sources)', []);
        try {
            $pdo->exec("DELETE FROM allstat_settings WHERE setting_key LIKE 'woocommerce.%' AND CAST(SUBSTRING_INDEX(setting_key, '.', -1) AS UNSIGNED) NOT IN (SELECT id FROM domain_sources)");
        } catch (Throwable $exception) {
            error_log('AllStat: úklid nastavení WooCommerce selhal: ' . $exception->getMessage());
        }
    }
    // Přidělené weby po smazaném uživateli nebo webu (mazání je uklízí samo, tohle je pojistka).
    if (allstat_table_exists($pdo, 'allstat_user_domains')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_user_domains WHERE user_id NOT IN (SELECT id FROM allstat_users) OR domain_id NOT IN (SELECT id FROM domains)', []);
    }
    // Trychtýře po smazaném webu (smazání webu je uklízí samo, tohle je pojistka).
    if (allstat_table_exists($pdo, 'allstat_funnels')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_funnels WHERE domain_id NOT IN (SELECT id FROM domains)', []);
    }
    // Události po smazaném webu (smazání webu je uklízí samo, tohle je pojistka); autor smazaný = bez autora.
    if (allstat_table_exists($pdo, 'allstat_annotations')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_annotations WHERE domain_id NOT IN (SELECT id FROM domains)', []);
        $pdo->exec('UPDATE allstat_annotations SET created_by = NULL WHERE created_by IS NOT NULL AND created_by NOT IN (SELECT id FROM allstat_users)');
    }

    // Cíle po smazaném webu (FK i smazání webu je uklízí samy, tohle je pojistka pro instalace bez FK).
    if (allstat_table_exists($pdo, 'allstat_goals')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_goals WHERE domain_id NOT IN (SELECT id FROM domains)', []);
    }

    if (allstat_table_exists($pdo, 'allstat_login_attempts')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_login_attempts WHERE created_at < ?', [$syncCutoff]);
    }

    // Fronta zpráv: odeslané a zrušené po 30 dnech, neodeslané po 90; odběry a přiřazení po smazaném webu nebo
    // uživateli (mazání i cizí klíče je uklízí samy, tohle je pojistka pro tabulky obnovené z dumpu bez constraintů).
    if (allstat_table_exists($pdo, 'allstat_outbox')) {
        $outboxCutoff = (new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d H:i:s');
        $outboxFailedCutoff = (new DateTimeImmutable('today'))->modify('-90 days')->format('Y-m-d H:i:s');
        allstat_batched_delete($pdo, "DELETE FROM allstat_outbox WHERE status IN ('sent', 'cancelled') AND created_at < ?", [$outboxCutoff]);
        allstat_batched_delete($pdo, 'DELETE FROM allstat_outbox WHERE created_at < ?', [$outboxFailedCutoff]);
        allstat_batched_delete($pdo, 'DELETE FROM allstat_outbox WHERE (user_id IS NOT NULL AND user_id NOT IN (SELECT id FROM allstat_users)) OR (domain_id IS NOT NULL AND domain_id NOT IN (SELECT id FROM domains))', []);
    }
    if (allstat_table_exists($pdo, 'allstat_notify_subscriptions')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_notify_subscriptions WHERE user_id NOT IN (SELECT id FROM allstat_users) OR (domain_id IS NOT NULL AND domain_id NOT IN (SELECT id FROM domains))', []);
    }
    if (allstat_table_exists($pdo, 'allstat_domain_webhooks')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_domain_webhooks WHERE domain_id NOT IN (SELECT id FROM domains) OR profile_id NOT IN (SELECT id FROM allstat_delivery_profiles)', []);
    }
    if (allstat_table_exists($pdo, 'allstat_domain_delivery')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_domain_delivery WHERE domain_id NOT IN (SELECT id FROM domains)', []);
    }

    if (allstat_table_exists($pdo, 'allstat_user_audit_log')) {
        allstat_batched_delete($pdo, 'DELETE FROM allstat_user_audit_log WHERE created_at < ?', [$auditCutoff]);
    }

    // MCP konektor: prošlé kódy a tokeny, odvolaná připojení, starý log. Funkce žije v lib/mcp-oauth.php; chybějící
    // nebo poškozený soubor (např. rozpracované FTP nahrání) nesmí shodit request.
    try {
        if (!function_exists('allstat_mcp_purge') && is_file(__DIR__ . '/mcp-oauth.php')) {
            require_once __DIR__ . '/mcp-oauth.php';
        }

        if (function_exists('allstat_mcp_purge') && allstat_mcp_schema_is_current($pdo)) {
            allstat_mcp_purge($pdo);
        }
    } catch (Throwable) {
        // úklid MCP tabulek je nepovinný
    }

    allstat_migration_set_setting($pdo, 'storage.last_maintenance_date', $today);
}

function allstat_mark_orphan_metric_domains(PDO $pdo): void
{
    if (!allstat_table_exists($pdo, 'domain_source_deletions') || !allstat_table_exists($pdo, 'domain_sources')) {
        return;
    }

    foreach (['metrics_daily', 'traffic_sources_daily', 'ai_sources_daily', 'referrers_daily', 'landing_pages_daily', 'pages_daily', 'device_daily', 'search_queries_daily', 'geo_daily', 'events_daily', 'events_source_daily', 'gsc_pages_daily', 'provider_metrics_daily', 'items_daily', 'demographics_daily', 'social_posts'] as $table) {
        if (!allstat_table_exists($pdo, $table)) {
            continue;
        }

        $pdo->exec("
            INSERT INTO domain_source_deletions (domain_id, source_id, reason)
            SELECT DISTINCT m.domain_id, NULL, 'orphan_detected'
            FROM $table m
            LEFT JOIN domain_sources ds ON ds.domain_id = m.domain_id
            LEFT JOIN domain_source_deletions dsd ON dsd.domain_id = m.domain_id
            WHERE ds.id IS NULL AND dsd.id IS NULL
        ");
    }
}
