<?php

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/providers.php';

function allstat_admin_domains(PDO $pdo, bool $includeInactive = true): array
{
    $sql = 'SELECT d.*, COUNT(ds.id) AS source_count FROM domains d LEFT JOIN domain_sources ds ON ds.domain_id = d.id';
    $where = [];
    $params = [];

    if (!$includeInactive) {
        $where[] = 'd.is_active = 1';
    }

    // Uživatel s přístupem jen k vybraným webům (Reporty) vidí jen je, administrátor všechny.
    $scope = function_exists('allstat_domain_scope') ? allstat_domain_scope() : null;
    if ($scope === []) {
        return [];
    }
    if ($scope !== null) {
        $where[] = 'd.id IN (' . implode(',', array_fill(0, count($scope), '?')) . ')';
        $params = $scope;
    }

    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' GROUP BY d.id ORDER BY d.is_active DESC, d.name ASC';

    return allstat_fetch_all($pdo, $sql, $params);
}

function allstat_save_domain(PDO $pdo, ?int $actorId, array $data): array
{
    $id = (int) ($data['id'] ?? 0);
    $name = trim((string) ($data['name'] ?? ''));
    $url = trim((string) ($data['url'] ?? ''));
    $isActive = !empty($data['is_active']) ? 1 : 0;

    if ($name === '' || $url === '') {
        return ['ok' => false, 'message' => t('Vyplňte název i doménu.')];
    }

    $url = preg_replace('#^https?://#', '', $url) ?? $url;
    $url = trim($url, '/');

    try {
        if ($id > 0) {
            $statement = $pdo->prepare('UPDATE domains SET name = ?, url = ?, is_active = ? WHERE id = ?');
            $statement->execute([$name, $url, $isActive, $id]);
            allstat_audit($pdo, $actorId, null, 'domain_updated', $url);
            return ['ok' => true, 'message' => t('Doména byla uložena.')];
        }

        $statement = $pdo->prepare('INSERT INTO domains (name, url, is_active) VALUES (?, ?, ?)');
        $statement->execute([$name, $url, $isActive]);
        allstat_audit($pdo, $actorId, null, 'domain_created', $url);
        return ['ok' => true, 'message' => t('Doména byla vytvořena.')];
    } catch (Throwable $exception) {
        return ['ok' => false, 'message' => str_contains($exception->getMessage(), 'Duplicate') ? t('Tato doména už existuje.') : t('Doménu se nepodařilo uložit.')];
    }
}

function allstat_delete_domain(PDO $pdo, ?int $actorId, int $id): array
{
    $connectionIds = array_map('intval', array_column(allstat_fetch_all($pdo, 'SELECT id FROM domain_sources WHERE domain_id = ?', [$id]), 'id'));
    $pdo->beginTransaction();

    try {
        allstat_purge_domain_metrics($pdo, $id);
        $pdo->prepare('DELETE FROM allstat_user_domains WHERE domain_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_funnels WHERE domain_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_annotations WHERE domain_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_goals WHERE domain_id = ?')->execute([$id]);
        // Doručování zpráv: odběry, přiřazení profilů a zprávy ve frontě o tomto webu (i sloučené s jinými weby).
        $pdo->prepare('DELETE FROM allstat_notify_subscriptions WHERE domain_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_domain_webhooks WHERE domain_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_domain_delivery WHERE domain_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_outbox WHERE domain_id = ? OR FIND_IN_SET(?, domain_ids) > 0')->execute([$id, (string) $id]);
        $statement = $pdo->prepare('DELETE FROM domains WHERE id = ?');
        $statement->execute([$id]);
        allstat_audit($pdo, $actorId, null, 'domain_deleted', (string) $id);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        return ['ok' => false, 'message' => t('Doménu se nepodařilo odstranit.')];
    }

    require_once __DIR__ . '/social-thumbs.php';
    foreach ($connectionIds as $connectionId) {
        allstat_thumbs_delete_connection($connectionId);
    }

    return ['ok' => true, 'message' => t('Doména byla odstraněna včetně navázaných dat.')];
}

function allstat_data_sources(PDO $pdo): array
{
    return allstat_fetch_all($pdo, 'SELECT * FROM data_sources ORDER BY category ASC, name ASC');
}

function allstat_source_connections(PDO $pdo, ?int $domainId = null): array
{
    $params = [];
    $where = '';

    if ($domainId) {
        $where = 'WHERE ds.domain_id = ?';
        $params[] = $domainId;
    }

    return allstat_fetch_all($pdo, "
        SELECT ds.*, d.name AS domain_name, d.url AS domain_url, s.provider_key, s.name AS source_name, s.category, s.supports_oauth, s.docs_url
        FROM domain_sources ds
        INNER JOIN domains d ON d.id = ds.domain_id
        INNER JOIN data_sources s ON s.id = ds.source_id
        $where
        ORDER BY d.name ASC, s.category ASC, s.name ASC
    ", $params);
}

function allstat_get_connection(PDO $pdo, int $id): ?array
{
    $row = allstat_fetch_one($pdo, '
        SELECT ds.*, d.name AS domain_name, d.url AS domain_url, s.provider_key, s.name AS source_name, s.category, s.supports_oauth, s.default_scopes, s.docs_url
        FROM domain_sources ds
        INNER JOIN domains d ON d.id = ds.domain_id
        INNER JOIN data_sources s ON s.id = ds.source_id
        WHERE ds.id = ?
    ', [$id]);

    if ($row && !empty($row['config_json_enc'])) {
        global $config;
        if (is_array($config)) {
            $decrypted = allstat_decrypt_secret($row['config_json_enc'], $config);
            if ($decrypted !== null) {
                $row['config_json'] = $decrypted;
            }
        }
    }

    return $row;
}

function allstat_prefill_connection(PDO $pdo, int $sourceId): array
{
    $source = allstat_fetch_one($pdo, 'SELECT * FROM data_sources WHERE id = ?', [$sourceId]);

    if (!$source) {
        return [];
    }

    return [
        'source_id' => (int) $source['id'],
        'source_name' => $source['name'],
        'category' => $source['category'],
        'scopes' => $source['default_scopes'] ?? '',
        'auth_url' => $source['auth_url'] ?? '',
        'token_url' => $source['token_url'] ?? '',
        'api_base_url' => $source['api_base_url'] ?? '',
        'status' => 'warning',
        'is_enabled' => 1,
    ];
}

/**
 * OAuth "family" = providers that share one OAuth app/client, so credentials can be reused:
 * all Google APIs share a Google Cloud OAuth client; all Meta APIs share a Meta app.
 */
function allstat_oauth_family(string $providerKey): ?string
{
    if (in_array($providerKey, ['ga4', 'gsc', 'google_ads', 'youtube', 'google_business', 'google_merchant'], true)) { return 'google'; }
    if (in_array($providerKey, ['facebook_pages', 'instagram_business', 'meta_ads'], true)) { return 'meta'; }

    return null;
}

function allstat_oauth_family_providers(string $family): array
{
    return match ($family) {
        'google' => ['ga4', 'gsc', 'google_ads', 'youtube', 'google_business', 'google_merchant'],
        'meta' => ['facebook_pages', 'instagram_business', 'meta_ads'],
        default => [],
    };
}

/**
 * Find an existing connection in the same OAuth family that already has Client ID + Secret,
 * so a new connection can reuse the same OAuth app (e.g. GA4 → GSC). GA4 is preferred as donor.
 */
function allstat_oauth_donor(PDO $pdo, int $excludeConnectionId, string $providerKey): ?array
{
    return allstat_oauth_donors($pdo, $excludeConnectionId, $providerKey)[0] ?? null;
}

/**
 * All same-family donors, one per DISTINCT Client ID (= one per OAuth app / Google project). Two Google
 * connections can legitimately live in different projects (jeden web = interní Workspace projekt jen pro
 * @vase-firma.cz účty, jiný web = externí publikovaný projekt); the user must be able to pick which one to
 * reuse, otherwise a Gmail-authorized OAuth on the internal app ends with "403 org_internal".
 * Each row: id, client_id, client_secret_enc, name (provider), domain_url, account_label, label (for buttons).
 */
function allstat_oauth_donors(PDO $pdo, int $excludeConnectionId, string $providerKey): array
{
    $family = allstat_oauth_family($providerKey);
    if ($family === null) {
        return [];
    }
    $providers = allstat_oauth_family_providers($family);
    $placeholders = implode(',', array_fill(0, count($providers), '?'));

    $rows = allstat_fetch_all($pdo, "
        SELECT ds.id, ds.client_id, ds.client_secret_enc, ds.account_label, s.name, d.url AS domain_url
        FROM domain_sources ds
        INNER JOIN data_sources s ON s.id = ds.source_id
        INNER JOIN domains d ON d.id = ds.domain_id
        WHERE s.provider_key IN ($placeholders)
          AND ds.id <> ?
          AND ds.client_id IS NOT NULL AND ds.client_id <> ''
          AND ds.client_secret_enc IS NOT NULL AND ds.client_secret_enc <> ''
        ORDER BY (s.provider_key = 'ga4') DESC, ds.updated_at DESC
    ", array_merge($providers, [$excludeConnectionId]));

    $out = [];
    foreach ($rows as $row) {
        $cid = (string) $row['client_id'];
        if (isset($out[$cid])) {
            continue;
        }
        $row['label'] = (string) $row['name'] . ' (' . (string) $row['domain_url'] . ')';
        $out[$cid] = $row;
    }

    return array_values($out);
}

/**
 * Copy Client ID + (encrypted) Client secret from a same-family donor connection into this one.
 * The encrypted secret is copied as-is (same encryption key), so no decrypt/re-encrypt is needed.
 */
function allstat_inherit_oauth_credentials(PDO $pdo, int $connectionId, int $donorId = 0): array
{
    $connection = allstat_get_connection($pdo, $connectionId);
    if (!$connection) {
        return ['ok' => false, 'message' => t('Napojení neexistuje.')];
    }

    $donors = allstat_oauth_donors($pdo, $connectionId, (string) $connection['provider_key']);
    $donor = $donors[0] ?? null;
    if ($donorId > 0) {
        // Konkrétní dárce z tlačítka (víc Google projektů) – musí být mezi platnými kandidáty.
        $donor = null;
        foreach ($donors as $d) {
            if ((int) $d['id'] === $donorId) { $donor = $d; break; }
        }
        if (!$donor) {
            return ['ok' => false, 'message' => t('Zvolené napojení nejde použít jako zdroj údajů (chybí Client ID/Secret nebo je z jiné rodiny).')];
        }
    }
    if (!$donor) {
        return ['ok' => false, 'message' => t('Nenašel jsem jiné napojení (stejná rodina) s vyplněným Client ID a Secret, ze kterého převzít údaje.')];
    }

    $pdo->prepare('UPDATE domain_sources SET client_id = ?, client_secret_enc = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$donor['client_id'], $donor['client_secret_enc'], $connectionId]);

    return ['ok' => true, 'message' => t('Převzato Client ID i Client secret z „{name}" (Client ID {client_id}…). Teď už stačí jen Spustit OAuth.', ['name' => ($donor['label'] ?? $donor['name']), 'client_id' => substr((string) $donor['client_id'], 0, 12)])];
}

function allstat_save_connection(PDO $pdo, array $config, ?int $actorId, array $data): array
{
    $id = (int) ($data['id'] ?? 0);
    $domainId = (int) ($data['domain_id'] ?? 0);
    $sourceId = (int) ($data['source_id'] ?? 0);
    $status = in_array(($data['status'] ?? 'warning'), ['ok', 'warning', 'error'], true) ? $data['status'] : 'warning';
    $existing = $id > 0 ? allstat_get_connection($pdo, $id) : null;

    if ($domainId <= 0 || $sourceId <= 0) {
        return ['ok' => false, 'message' => t('Vyberte web i zdroj dat.')];
    }

    // Uložené tokeny patří k providerovi, pro kterého vznikly. Přepnutím zdroje by šly poslat jinému API.
    if ($existing && (int) $existing['source_id'] !== $sourceId) {
        return ['ok' => false, 'message' => t('Zdroj dat u existujícího napojení nejde změnit. Založte pro něj nové napojení.')];
    }

    $source = allstat_fetch_one($pdo, 'SELECT provider_key FROM data_sources WHERE id = ?', [$sourceId]);
    $providerKey = (string) ($source['provider_key'] ?? '');

    foreach (['auth_url' => 'Authorization URL', 'token_url' => 'Token URL', 'api_base_url' => 'API Base URL'] as $field => $label) {
        if (!allstat_provider_url_allowed($providerKey, (string) ($data[$field] ?? ''))) {
            return ['ok' => false, 'message' => t('{field} musí používat HTTPS a povolenou doménu providera.', ['field' => $label])];
        }
    }

    if ($providerKey === 'microsoft_ads' && allstat_microsoft_ads_identity_provider($data) === null) {
        return ['ok' => false, 'message' => t('Microsoft Ads: Authorization URL a Token URL musí být odpovídající oficiální dvojice Google nebo Microsoft OAuth.')];
    }

    if ($providerKey === 'microsoft_ads' && !allstat_microsoft_ads_api_base_allowed((string) ($data['api_base_url'] ?? ''))) {
        return ['ok' => false, 'message' => t('Microsoft Ads: API Base URL musí být oficiální Reporting API host.')];
    }

    $identityChanged = $providerKey === 'microsoft_ads' && $existing
        && allstat_microsoft_ads_identity_provider($existing) !== allstat_microsoft_ads_identity_provider($data);
    $oauthEndpointsChanged = $providerKey === 'microsoft_ads' && $existing
        && ((string) ($existing['auth_url'] ?? '') !== (string) ($data['auth_url'] ?? '')
            || (string) ($existing['token_url'] ?? '') !== (string) ($data['token_url'] ?? ''));
    if ($identityChanged && (trim((string) ($data['client_id'] ?? '')) === '' || trim((string) ($data['client_secret'] ?? '')) === '')) {
        return ['ok' => false, 'message' => t('Microsoft Ads: při změně způsobu přihlášení vyplň nový Client ID a Client secret.')];
    }

    $configJson = trim((string) ($data['config_json'] ?? ''));
    if ($configJson !== '') {
        json_decode($configJson, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['ok' => false, 'message' => t('Doplňková konfigurace musí být validní JSON.')];
        }
    }

    $secretFields = ['client_secret' => 'client_secret_enc', 'access_token' => 'access_token_enc', 'refresh_token' => 'refresh_token_enc'];
    $encrypted = [];

    foreach ($secretFields as $input => $column) {
        $newValue = trim((string) ($data[$input] ?? ''));
        $encrypted[$column] = $newValue !== '' ? allstat_encrypt_secret($newValue, $config) : ($existing[$column] ?? null);
    }

    if ($identityChanged || $oauthEndpointsChanged) {
        $encrypted['access_token_enc'] = null;
        $encrypted['refresh_token_enc'] = null;
    }

    $propertyId = trim((string) ($data['property_id'] ?? ''));
    if ($providerKey === 'microsoft_ads' && $propertyId !== '' && !ctype_digit($propertyId)) {
        return ['ok' => false, 'message' => t('Microsoft Ads: Account ID musí obsahovat jen číslice.')];
    }
    if ($providerKey === 'ga4' && $propertyId !== '' && !str_starts_with($propertyId, 'properties/') && ctype_digit($propertyId)) {
        $propertyId = 'properties/' . $propertyId;
    }

    if ($providerKey === 'woocommerce') {
        require_once __DIR__ . '/woocommerce.php';
        $urlError = allstat_woo_url_error($propertyId, $config);
        if ($urlError !== null) {
            return ['ok' => false, 'message' => $urlError];
        }
        // Uložený klíč patří tomuto obchodu, jinému serveru se poslat nesmí. A historie dvou obchodů by se smíchala.
        if ($existing && trim((string) ($existing['property_id'] ?? '')) !== '' && !allstat_woo_same_shop((string) $existing['property_id'], $propertyId)) {
            return ['ok' => false, 'message' => t('WooCommerce: adresu na jiný e-shop u existujícího napojení změnit nejde. Založ pro něj nové napojení.')];
        }
        $propertyId = allstat_woo_shop_url($propertyId);
    }

    $values = [
        'domain_id' => $domainId,
        'source_id' => $sourceId,
        'account_label' => trim((string) ($data['account_label'] ?? '')) ?: null,
        'property_id' => $propertyId ?: null,
        'external_account_id' => trim((string) ($data['external_account_id'] ?? '')) ?: null,
        'client_id' => trim((string) ($data['client_id'] ?? '')) ?: null,
        'client_secret_enc' => $encrypted['client_secret_enc'],
        'access_token_enc' => $encrypted['access_token_enc'],
        'refresh_token_enc' => $encrypted['refresh_token_enc'],
        'scopes' => trim((string) ($data['scopes'] ?? '')) ?: null,
        'auth_url' => trim((string) ($data['auth_url'] ?? '')) ?: null,
        'token_url' => trim((string) ($data['token_url'] ?? '')) ?: null,
        'api_base_url' => trim((string) ($data['api_base_url'] ?? '')) ?: null,
        'config_json' => null,
        'config_json_enc' => $configJson !== '' ? allstat_encrypt_secret($configJson, $config) : null,
        'status' => $status,
        'last_sync_at' => str_replace('T', ' ', trim((string) ($data['last_sync_at'] ?? ''))) ?: null,
        'token_expires_at' => ($identityChanged || $oauthEndpointsChanged) ? null : (str_replace('T', ' ', trim((string) ($data['token_expires_at'] ?? ''))) ?: null),
        'note' => trim((string) ($data['note'] ?? '')) ?: null,
        'is_enabled' => !empty($data['is_enabled']) ? 1 : 0,
    ];

    // Přihlášení přes Google účet (admin/google-accounts.php): jen GA4 a Search Console a jen existující účet.
    // Když pole ve formuláři není, zůstane uložená hodnota.
    $values['oauth_account_id'] = $existing ? ((int) ($existing['oauth_account_id'] ?? 0) ?: null) : null;
    if (array_key_exists('oauth_account_id', $data)) {
        $requested = (int) $data['oauth_account_id'];
        $values['oauth_account_id'] = $requested > 0 && in_array($providerKey, ['ga4', 'gsc'], true)
            && allstat_fetch_one($pdo, "SELECT id FROM allstat_oauth_accounts WHERE id = ? AND provider = 'google'", [$requested]) ? $requested : null;
    }

    if ($id > 0) {
        $sql = 'UPDATE domain_sources SET domain_id = :domain_id, source_id = :source_id, oauth_account_id = :oauth_account_id, account_label = :account_label, property_id = :property_id, external_account_id = :external_account_id, client_id = :client_id, client_secret_enc = :client_secret_enc, access_token_enc = :access_token_enc, refresh_token_enc = :refresh_token_enc, scopes = :scopes, auth_url = :auth_url, token_url = :token_url, api_base_url = :api_base_url, config_json = :config_json, config_json_enc = :config_json_enc, status = :status, last_sync_at = :last_sync_at, token_expires_at = :token_expires_at, note = :note, is_enabled = :is_enabled WHERE id = :id';
        $values['id'] = $id;
        $statement = $pdo->prepare($sql);
        $statement->execute($values);
        if ($providerKey === 'microsoft_ads') {
            $pdo->prepare('DELETE FROM microsoft_ads_report_jobs WHERE connection_id = ?')->execute([$id]);
        }
        allstat_audit($pdo, $actorId, null, 'source_connection_updated', (string) $id);

        return ['ok' => true, 'id' => $id, 'message' => t('Napojení zdroje bylo uloženo.')];
    }

    try {
        $sql = 'INSERT INTO domain_sources (domain_id, source_id, oauth_account_id, account_label, property_id, external_account_id, client_id, client_secret_enc, access_token_enc, refresh_token_enc, scopes, auth_url, token_url, api_base_url, config_json, config_json_enc, status, last_sync_at, token_expires_at, note, is_enabled) VALUES (:domain_id, :source_id, :oauth_account_id, :account_label, :property_id, :external_account_id, :client_id, :client_secret_enc, :access_token_enc, :refresh_token_enc, :scopes, :auth_url, :token_url, :api_base_url, :config_json, :config_json_enc, :status, :last_sync_at, :token_expires_at, :note, :is_enabled)';
        $statement = $pdo->prepare($sql);
        $statement->execute($values);
        $id = (int) $pdo->lastInsertId();
        allstat_audit($pdo, $actorId, null, 'source_connection_created', (string) $id);

        return ['ok' => true, 'id' => $id, 'message' => t('Napojení zdroje bylo vytvořeno.')];
    } catch (Throwable $exception) {
        return ['ok' => false, 'message' => str_contains($exception->getMessage(), 'Duplicate') ? t('Tento zdroj už je pro daný web založený.') : t('Napojení se nepodařilo uložit.')];
    }
}

function allstat_delete_connection(PDO $pdo, ?int $actorId, int $id): array
{
    $connection = allstat_fetch_one($pdo, 'SELECT domain_id, source_id FROM domain_sources WHERE id = ?', [$id]);

    if (!$connection) {
        return ['ok' => false, 'message' => t('Napojení neexistuje.')];
    }

    $domainId = (int) $connection['domain_id'];
    $pdo->beginTransaction();

    try {
        $statement = $pdo->prepare('INSERT INTO domain_source_deletions (domain_id, source_id, reason) VALUES (?, ?, ?)');
        $statement->execute([$domainId, (int) $connection['source_id'], 'source_deleted']);

        $statement = $pdo->prepare('DELETE FROM domain_sources WHERE id = ?');
        $statement->execute([$id]);
        $pdo->prepare('DELETE FROM microsoft_ads_report_jobs WHERE connection_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_settings WHERE setting_key IN (?, ?, ?, ?, ?)')->execute(array_map(
            static fn (string $pk): string => $pk . '.currency.' . $id,
            ['microsoft_ads', 'openai_ads', 'google_ads', 'meta_ads', 'tiktok_ads']
        ));
        $pdo->prepare('DELETE FROM allstat_settings WHERE setting_key = ?')->execute(['clarity.day.' . $id]);
        // Objednávky e-shopu (otisky zákazníků) zmizí hned s napojením, denní souhrny zůstanou podle retence.
        $pdo->prepare('DELETE FROM shop_orders WHERE connection_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_settings WHERE setting_key IN (?, ?, ?)')->execute(array_map(static fn (string $k): string => 'woocommerce.' . $k . '.' . $id, ['currency', 'customers', 'state']));

        allstat_audit($pdo, $actorId, null, 'source_connection_deleted', (string) $id);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        return ['ok' => false, 'message' => t('Napojení se nepodařilo odstranit.')];
    }
    require_once __DIR__ . '/social-thumbs.php';
    allstat_thumbs_delete_connection($id);

    return ['ok' => true, 'message' => t('Napojení zdroje bylo odstraněno. Statistiky zůstanou v DB minimálně 30 dnů pro export.')];
}

function allstat_purge_domain_metrics(PDO $pdo, int $domainId): void
{
    foreach (['search_queries_daily', 'landing_pages_daily', 'traffic_sources_daily', 'metrics_daily', 'events_source_daily', 'sync_logs'] as $table) {
        $statement = $pdo->prepare("DELETE FROM $table WHERE domain_id = ?");
        $statement->execute([$domainId]);
    }
}

function allstat_sync_logs(PDO $pdo, int $limit = 100): array
{
    return allstat_fetch_all($pdo, '
        SELECT l.*, d.name AS domain_name, d.url AS domain_url, s.name AS source_name
        FROM sync_logs l
        INNER JOIN domains d ON d.id = l.domain_id
        INNER JOIN data_sources s ON s.id = l.source_id
        ORDER BY l.created_at DESC
        LIMIT ' . max(1, min(500, $limit))
    );
}

function allstat_add_sync_log(PDO $pdo, int $domainId, int $sourceId, string $level, string $message): void
{
    $level = in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info';
    $statement = $pdo->prepare('INSERT INTO sync_logs (domain_id, source_id, level, message) VALUES (?, ?, ?, ?)');
    $statement->execute([$domainId, $sourceId, $level, mb_substr($message, 0, 255)]); // délka sloupce: dlouhá zpráva nesmí shodit hotové stažení
}
