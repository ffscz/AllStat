<?php

const ALLSTAT_DEFAULT_ENCRYPTION_KEY = 'allstat-local-dev-key-change-me';

/** Šifrovat nejde: chybí vlastní klíč (platí jen veřejný výchozí). Admin ukáže hlášku s odkazem na Bezpečnost. */
final class AllstatCryptoKeyException extends RuntimeException {}

/**
 * Kde všude jsou šifrovaná tajemství. Používá je rotace klíče i zašifrování starých nešifrovaných hodnot.
 * Nový šifrovaný sloupec nebo nastavení patří sem, jinak by ho rotace nechala starým klíčem.
 *
 * @return array{columns: array<string, list<string>>, settings: list<string>}
 */
function allstat_crypto_encrypted_fields(): array
{
    return [
        'columns' => [
            'domain_sources' => ['client_secret_enc', 'access_token_enc', 'refresh_token_enc', 'config_json_enc'],
            'allstat_users' => ['totp_secret_enc'],
            'allstat_oauth_accounts' => ['access_token_enc', 'refresh_token_enc'],
            // Profily odesílání zpráv (lib/delivery.php): heslo SMTP a adresa webhooku (obsahuje podpis, je to tajemství).
            'allstat_delivery_profiles' => ['smtp_password_enc', 'webhook_url_enc'],
        ],
        // Meta App Secret a Google OAuth klient.
        'settings' => ['meta.app_secret_enc', 'google.client_secret_enc'],
    ];
}

function allstat_crypto_keystore_path(): string
{
    return dirname(__DIR__) . '/config-keys.php';
}

function allstat_crypto_raw_keys(array $config): array
{
    $keystorePath = allstat_crypto_keystore_path();
    if (is_file($keystorePath)) {
        $keystore = require $keystorePath;
        if (is_array($keystore) && !empty($keystore['keys'])) {
            return array_values(array_map('strval', $keystore['keys']));
        }
    }

    $keys = $config['security']['encryption_keys'] ?? null;
    if (is_array($keys) && $keys !== []) {
        return array_values(array_map('strval', $keys));
    }

    return [(string) ($config['security']['encryption_key'] ?? ALLSTAT_DEFAULT_ENCRYPTION_KEY)];
}

function allstat_crypto_keys(array $config): array
{
    return array_map(static fn($k) => hash('sha256', $k, true), allstat_crypto_raw_keys($config));
}

function allstat_crypto_uses_default_key(array $config): bool
{
    $primary = allstat_crypto_raw_keys($config)[0] ?? '';
    return $primary === '' || $primary === ALLSTAT_DEFAULT_ENCRYPTION_KEY;
}

/**
 * Hláška, když nejde ukládat tajemství (platí jen výchozí klíč), jinak null. Obnovení tokenu u poskytovatele ji
 * kontroluje PŘED voláním: rotující refresh token by se jinak spotřeboval a nový by nešel uložit.
 */
function allstat_crypto_key_missing_message(array $config): ?string
{
    return allstat_crypto_uses_default_key($config)
        ? t('Tajemství nejde uložit: AllStat nemá vlastní šifrovací klíč. Nastavte ho v Nastavení, Bezpečnost (admin/security.php).')
        : null;
}

function allstat_encrypt_secret(?string $value, array $config): ?string
{
    $value = trim((string) $value);

    if ($value === '') {
        return null;
    }

    // Výchozí klíč je veřejný (je v open-source kódu): zašifrovat jím = nechat tajemství čitelné pro každého.
    if (allstat_crypto_uses_default_key($config)) {
        throw new AllstatCryptoKeyException(t('Tajemství nejde uložit: AllStat nemá vlastní šifrovací klíč. Nastavte ho v Nastavení, Bezpečnost (admin/security.php).'));
    }

    return allstat_crypto_encrypt_with_key($value, allstat_crypto_keys($config)[0]);
}

/** Zašifruje hodnotu zadaným klíčem (32 bajtů, sha256 klíče z keystore). */
function allstat_crypto_encrypt_with_key(string $value, string $primaryKey): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($value, 'aes-256-gcm', $primaryKey, OPENSSL_RAW_DATA, $iv, $tag);

    if ($ciphertext === false) {
        throw new RuntimeException('Tajnou hodnotu se nepodařilo zašifrovat.');
    }

    return 'enc:v1:' . base64_encode($iv . $tag . $ciphertext);
}

function allstat_decrypt_secret(?string $value, array $config): ?string
{
    if (!$value) {
        return null;
    }

    if (!str_starts_with($value, 'enc:v1:')) {
        // Nešifrovaná hodnota ze staré verze: migrace (allstat_crypto_encrypt_plaintext) ji zašifruje, jakmile je
        // nastavený vlastní klíč. Do té doby (jen s výchozím klíčem) se čte, potom už ne: podstrčený text v databázi
        // se nesmí vydávat za tajemství.
        return allstat_crypto_uses_default_key($config) ? $value : null;
    }

    return allstat_crypto_decrypt_with_keys($value, allstat_crypto_keys($config));
}

/** Dešifruje enc:v1: hodnotu kterýmkoli z klíčů (32 bajtů každý); null, když žádný nesedí. */
function allstat_crypto_decrypt_with_keys(string $value, array $keys): ?string
{
    $raw = str_starts_with($value, 'enc:v1:') ? base64_decode(substr($value, 7), true) : false;

    if ($raw === false || strlen($raw) < 29) {
        return null;
    }

    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ciphertext = substr($raw, 28);

    foreach ($keys as $key) {
        $plain = @openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain !== false) {
            return $plain;
        }
    }

    return null;
}

function allstat_secret_present(?string $value): bool
{
    return is_string($value) && $value !== '';
}

/** Zapíše config-keys.php (klíče, první je aktivní, a sůl otisků objednávek). */
function allstat_crypto_write_keystore(string $path, array $keys, string $orderSalt): void
{
    $exported = "<?php\n\nreturn ['keys' => [\n";
    foreach ($keys as $key) {
        $exported .= "    " . var_export((string) $key, true) . ",\n";
    }
    $exported .= "], 'order_salt' => " . var_export(bin2hex($orderSalt), true) . "];\n";

    if (file_put_contents($path, $exported, LOCK_EX) === false) {
        throw new RuntimeException(t('Nepodařilo se zapsat {path}. Zkontroluj práva zápisu na server.', ['path' => $path]));
    }
    @chmod($path, 0640);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($path, true);
    }
}

/**
 * Všechna uložená tajemství: [['table','column','id','value'] nebo ['setting','value']]. S $plaintextOnly jen
 * hodnoty bez prefixu enc: (stará data).
 *
 * @return list<array<string, mixed>>
 */
function allstat_crypto_stored_values(PDO $pdo, bool $plaintextOnly = false): array
{
    $fields = allstat_crypto_encrypted_fields();
    $out = [];
    foreach ($fields['columns'] as $table => $columns) {
        foreach ($columns as $column) {
            try {
                $rows = $pdo->query("SELECT id, $column AS v FROM $table WHERE $column IS NOT NULL AND $column <> ''"
                    . ($plaintextOnly ? " AND $column NOT LIKE 'enc:%'" : ''))->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $exception) {
                // Přeskočit jen chybějící tabulku nebo sloupec (starší schéma); jiná chyba nesmí tiše vynechat
                // tajemství, které by rotace pak nechala starým klíčem.
                if (!in_array((string) $exception->getCode(), ['42S02', '42S22'], true)) {
                    throw $exception;
                }
                continue;
            }
            foreach ($rows as $row) {
                $out[] = ['table' => $table, 'column' => $column, 'id' => $row['id'], 'value' => (string) $row['v']];
            }
        }
    }
    foreach ($fields['settings'] as $key) {
        try {
            $statement = $pdo->prepare('SELECT setting_value FROM allstat_settings WHERE setting_key = ?');
            $statement->execute([$key]);
            $value = (string) $statement->fetchColumn();
        } catch (PDOException) {
            continue;
        }
        if ($value !== '' && (!$plaintextOnly || !str_starts_with($value, 'enc:'))) {
            $out[] = ['setting' => $key, 'value' => $value];
        }
    }

    return $out;
}

function allstat_crypto_store_value(PDO $pdo, array $item, ?string $value): void
{
    if (isset($item['setting'])) {
        $pdo->prepare('UPDATE allstat_settings SET setting_value = ? WHERE setting_key = ?')->execute([(string) $value, $item['setting']]);

        return;
    }
    $pdo->prepare("UPDATE {$item['table']} SET {$item['column']} = ? WHERE id = ?")->execute([$value, $item['id']]);
}

/**
 * Zašifruje tajemství, která jsou v databázi ještě nešifrovaná (stará data). S výchozím klíčem nedělá nic.
 * Vrací počet zašifrovaných hodnot.
 */
function allstat_crypto_encrypt_plaintext(PDO $pdo, array $config): int
{
    if (allstat_crypto_uses_default_key($config)) {
        return 0;
    }
    $items = allstat_crypto_stored_values($pdo, true);
    if ($items === []) {
        return 0;
    }
    $pdo->beginTransaction();
    try {
        foreach ($items as $item) {
            allstat_crypto_store_value($pdo, $item, allstat_encrypt_secret($item['value'], $config));
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    return count($items);
}

/** Konfigurace z config.php pro kód, který ji nedostává (migrace). Prázdné pole, když soubor chybí. */
function allstat_crypto_file_config(): array
{
    $file = dirname(__DIR__) . '/config.php';
    $config = is_file($file) ? (include $file) : [];

    return is_array($config) ? $config : [];
}

/**
 * Rotace šifrovacího klíče. Všechna tajemství dešifruje dosavadními klíči (do paměti), zapíše keystore s novým
 * klíčem a VŠEMI dosavadními, v jedné transakci je zašifruje novým a nakonec v keystore nechá jen nový. Když
 * transakce selže, keystore drží nový i všechny staré klíče, takže data zůstanou čitelná. Nešifrované hodnoty
 * ze staré verze se při tom zašifrují také. Vrací počet přešifrovaných hodnot.
 */
function allstat_crypto_rotate(PDO $pdo, array $config, string $newKey, string $orderSalt, ?string $keystorePath = null): int
{
    $keystorePath ??= allstat_crypto_keystore_path();
    $currentKeys = allstat_crypto_raw_keys($config);
    $currentConfig = ['security' => ['encryption_keys' => $currentKeys]];

    $buffer = [];
    foreach (allstat_crypto_stored_values($pdo) as $item) {
        if (str_starts_with($item['value'], 'enc:')) {
            $plain = allstat_decrypt_secret($item['value'], $currentConfig);
            if ($plain === null) {
                $where = isset($item['setting']) ? $item['setting'] : $item['table'] . '.' . $item['column'] . ' id=' . $item['id'];
                throw new RuntimeException(t('Nelze dešifrovat {where}.', ['where' => $where]));
            }
        } else {
            $plain = $item['value'];
        }
        $buffer[] = $item + ['plain' => $plain];
    }

    allstat_crypto_write_keystore($keystorePath, array_values(array_unique(array_merge([$newKey], $currentKeys))), $orderSalt);

    // Šifruje se přímo novým klíčem (ne přes keystore načtený z disku, který může opcache držet starý) a každá
    // hodnota se před uložením zkusí dešifrovat jen novým klíčem.
    $newBin = hash('sha256', $newKey, true);
    $pdo->beginTransaction();
    try {
        foreach ($buffer as $item) {
            $plain = trim((string) $item['plain']);
            $enc = allstat_crypto_encrypt_with_key($plain, $newBin);
            if (allstat_crypto_decrypt_with_keys($enc, [$newBin]) !== $plain) {
                throw new RuntimeException(t('Rotace selhala: kontrola nového šifrování nesedí.'));
            }
            allstat_crypto_store_value($pdo, $item, $enc);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    allstat_crypto_write_keystore($keystorePath, [$newKey], $orderSalt);

    return count($buffer);
}
