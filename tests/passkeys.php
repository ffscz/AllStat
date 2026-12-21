<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/passkeys.php
 * Passkeys (lib/passkeys.php) proti simulovanému autentikátoru: skutečné klíče P-256 a RSA 2048 z OpenSSL, odpovědi
 * podepsané stejně jako v prohlížeči. Kromě úspěšné registrace a přihlášení ověřuje každou kontrolu navíc proti
 * přibalené knihovně lbuchs/WebAuthn (origin, crossOrigin, tokenBinding, attStmt, BE/BS, délka credential ID,
 * počítadlo, userHandle, jednorázová výzva, typ klíče). Založí dočasnou databázi ze schema.sql a na konci ji smaže,
 * druhou kopii struktury ze zdrojové databáze použije na test migrace.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/users.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

date_default_timezone_set('Europe/Prague');
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$_SESSION = [];

final class CborMap { public function __construct(public array $items) {} }
final class CborBytes { public function __construct(public string $bytes) {} }

function cbor_head(int $major, int $length): string
{
    $m = $major << 5;
    return match (true) {
        $length < 24 => chr($m | $length),
        $length < 256 => chr($m | 24) . chr($length),
        $length < 65536 => chr($m | 25) . pack('n', $length),
        default => chr($m | 26) . pack('N', $length),
    };
}

function cbor(mixed $value): string
{
    if (is_int($value)) { return $value >= 0 ? cbor_head(0, $value) : cbor_head(1, -1 - $value); }
    if ($value instanceof CborBytes) { return cbor_head(2, strlen($value->bytes)) . $value->bytes; }
    if (is_string($value)) { return cbor_head(3, strlen($value)) . $value; }
    if ($value instanceof CborMap) {
        $out = cbor_head(5, count($value->items));
        foreach ($value->items as $k => $v) { $out .= cbor($k) . cbor($v); }
        return $out;
    }
    if (is_array($value)) { return cbor_head(4, count($value)) . implode('', array_map('cbor', $value)); }
    throw new InvalidArgumentException('cbor: nepodporovaný typ');
}

function b64u(string $bin): string { return allstat_passkey_b64url_encode($bin); }

/** Autentikátor v paměti: drží klíč, credential ID a počítadlo, vytváří odpovědi jako navigator.credentials. */
final class FakeAuthenticator
{
    public OpenSSLAsymmetricKey $key;
    public string $credentialId;
    public int $counter = 0;

    public function __construct(public string $alg = 'ES256', ?string $credentialId = null, public bool $backupEligible = true)
    {
        $options = $alg === 'ES256' ? ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] : ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $alg === 'RS256-1024' ? 1024 : 2048];
        $key = @openssl_pkey_new($options);
        if ($key === false) {
            // PHP na Windows bez OPENSSL_CONF: konfigurace přibalená k PHP.
            $key = openssl_pkey_new($options + ['config' => dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf']);
        }
        if ($key === false) { throw new RuntimeException('OpenSSL nevytvořil klíč: ' . openssl_error_string()); }
        $this->key = $key;
        $this->credentialId = $credentialId ?? random_bytes(32);
    }

    public function coseKey(): string
    {
        $d = openssl_pkey_get_details($this->key);
        if ($this->alg === 'ES256') {
            $pad = static fn (string $v): string => str_pad($v, 32, "\0", STR_PAD_LEFT);
            return cbor(new CborMap([1 => 2, 3 => -7, -1 => 1, -2 => new CborBytes($pad($d['ec']['x'])), -3 => new CborBytes($pad($d['ec']['y']))]));
        }
        return cbor(new CborMap([1 => 3, 3 => -257, -1 => new CborBytes($d['rsa']['n']), -2 => new CborBytes($d['rsa']['e'])]));
    }

    private function flags(array $o, bool $attested): int
    {
        $flags = 0x01 | 0x04 | ($this->backupEligible ? 0x08 | 0x10 : 0) | ($attested ? 0x40 : 0);
        return $o['flags'] ?? $flags;
    }

    private function clientData(string $type, string $challenge, string $origin, array $o): string
    {
        $data = ['type' => $o['type'] ?? $type, 'challenge' => b64u($o['challenge'] ?? $challenge), 'origin' => $o['origin'] ?? $origin, 'crossOrigin' => false];
        return json_encode(array_merge($data, $o['client_extra'] ?? []), JSON_UNESCAPED_SLASHES);
    }

    /** Odpověď navigator.credentials.create() (attestation none) ve tvaru toJSON(). */
    public function create(string $rpId, string $challenge, string $origin, array $o = []): array
    {
        $credentialId = $o['auth_credential_id'] ?? $this->credentialId;
        $authData = hash('sha256', $o['rp_id'] ?? $rpId, true) . chr($this->flags($o, true)) . pack('N', $this->counter)
            . str_repeat("\0", 16) . pack('n', strlen($credentialId)) . $credentialId . ($o['cose'] ?? $this->coseKey());
        $attestation = cbor(new CborMap(['fmt' => $o['fmt'] ?? 'none', 'attStmt' => new CborMap($o['att_stmt'] ?? []), 'authData' => new CborBytes($authData)]));
        $rawId = $o['raw_id'] ?? $this->credentialId;

        return ['id' => b64u($rawId), 'rawId' => b64u($rawId), 'type' => 'public-key', 'response' => [
            'clientDataJSON' => b64u($this->clientData('webauthn.create', $challenge, $origin, $o)),
            'attestationObject' => b64u($attestation),
        ]];
    }

    /** Odpověď navigator.credentials.get() ve tvaru toJSON(), podpis ES256/RS256 nad authData || SHA-256(clientData). */
    public function get(string $rpId, string $challenge, string $origin, string $userHandle, array $o = []): array
    {
        if (!array_key_exists('counter', $o)) { $this->counter += $this->alg === 'ES256' && $this->backupEligible ? 0 : 1; }
        $counter = $o['counter'] ?? $this->counter;
        $authData = hash('sha256', $o['rp_id'] ?? $rpId, true) . chr($this->flags($o, false)) . pack('N', $counter);
        $clientData = $this->clientData('webauthn.get', $challenge, $origin, $o);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $o['sign_key'] ?? $this->key, OPENSSL_ALGO_SHA256);

        return ['id' => b64u($this->credentialId), 'rawId' => b64u($this->credentialId), 'type' => 'public-key', 'response' => [
            'clientDataJSON' => b64u($clientData), 'authenticatorData' => b64u($authData), 'signature' => b64u($signature),
            'userHandle' => array_key_exists('user_handle', $o) ? $o['user_handle'] : b64u($userHandle),
        ]];
    }
}

$config = ['app' => ['name' => 'AllStat'], 'security' => ['encryption_key' => 'test-key-only-for-tests-0123456789']];
$rp = ['id' => 'stat.example.org', 'origin' => 'https://stat.example.org'];
$dsn = getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4';
$root = new PDO($dsn, getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$dbName = 'allstat_test_passkeys_' . getmypid();
$migName = $dbName . '_mig';

try {
    echo "Migrace\n";
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    $root->exec("CREATE DATABASE `$migName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
    $root->exec("USE `$migName`");
    foreach ($root->query('SELECT table_name AS t FROM information_schema.tables WHERE table_type = \'BASE TABLE\' AND table_schema = ' . $root->quote($srcDb))->fetchAll() as $t) {
        $root->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $root->exec("INSERT INTO allstat_settings (setting_key, setting_value) VALUES ('schema.version', '2026-12-09.1') ON DUPLICATE KEY UPDATE setting_value = '2026-12-09.1'");
    allstat_migrate($root);
    allstat_migrate($root);
    check(allstat_table_exists($root, 'allstat_passkeys') && allstat_column_exists($root, 'allstat_users', 'passkey_user_handle') && allstat_column_exists($root, 'allstat_users', 'passkey_requires_totp'),
        'migrace z 1.5.8 přidá tabulku allstat_passkeys a sloupce účtu (i při druhém běhu)');

    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
    $root->exec("USE `$dbName`");
    $pdo = $root;
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    allstat_migrate($pdo);
    $migCols = $root->query("SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$migName' AND TABLE_NAME = 'allstat_passkeys' ORDER BY ORDINAL_POSITION")->fetchAll();
    $newCols = $root->query("SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$dbName' AND TABLE_NAME = 'allstat_passkeys' ORDER BY ORDINAL_POSITION")->fetchAll();
    check($migCols === $newCols && count($newCols) === 14, 'schema.sql (nová instalace) a migrace dávají stejnou tabulku allstat_passkeys');

    $insertUser = $pdo->prepare("INSERT INTO allstat_users (email, name, role, password_hash, totp_secret_enc) VALUES (?, ?, 'admin', ?, ?)");
    $insertUser->execute(['anna@example.org', 'Anna Testová', password_hash('heslo-anna-123456', PASSWORD_DEFAULT), 'enc-totp']);
    $annaId = (int) $pdo->lastInsertId();
    $insertUser->execute(['bert@example.org', 'Bert Testový', password_hash('heslo-bert-123456', PASSWORD_DEFAULT), 'enc-totp']);
    $bertId = (int) $pdo->lastInsertId();
    $insertUser->execute(['cyril@example.org', 'Cyril bez 2FA', password_hash('heslo-cyril-12345', PASSWORD_DEFAULT), null]);
    $cyrilId = (int) $pdo->lastInsertId();
    $anna = allstat_get_user($pdo, $annaId);

    echo "Pomocné funkce\n";
    $_SERVER['HTTP_HOST'] = 'Stat.Example.org';
    $_SERVER['HTTPS'] = 'on';
    check(allstat_passkey_rp() === $rp, 'RP ID a origin z hostitele (malá písmena)');
    $_SERVER['HTTP_HOST'] = 'stat.example.org:443';
    check(allstat_passkey_rp() === $rp, 'výchozí port 443 v originu není');
    $_SERVER['HTTP_HOST'] = 'stat.example.org:8443';
    check(allstat_passkey_rp() === ['id' => 'stat.example.org', 'origin' => 'https://stat.example.org:8443'], 'jiný port v originu zůstane, v RP ID ne');
    unset($_SERVER['HTTPS']);
    $_SERVER['HTTP_HOST'] = 'stat.example.org';
    check(allstat_passkey_rp() === $rp, 'za proxy bez HTTPS v $_SERVER je origin stejně https');
    $_SERVER['HTTP_HOST'] = 'localhost:8080';
    check(allstat_passkey_rp() === ['id' => 'localhost', 'origin' => 'http://localhost:8080'], 'localhost smí http');
    foreach (['192.168.1.10', '[::1]', 'evil.org/x', 'a..b', '', 'stat.example.org:99999'] as $badHost) {
        $_SERVER['HTTP_HOST'] = $badHost;
        check(allstat_passkey_rp() === null, 'hostitel „' . $badHost . '“ se pro passkey odmítne');
    }
    $_SERVER['HTTP_HOST'] = 'stat.example.org';
    $_SERVER['HTTPS'] = 'on';
    check(allstat_passkey_b64url_decode('YWJj', 10) === 'abc' && allstat_passkey_b64url_decode('YWJj!', 10) === null && allstat_passkey_b64url_decode('YWJjZA', 3) === null
        && allstat_passkey_b64url_decode(['YWJj'], 10) === null && allstat_passkey_b64url_decode('', 10) === null && allstat_passkey_b64url_decode("YWJj\n", 10) === null,
        'base64url: přísné znaky (ani konec řádku), horní mez délky, jen řetězec');
    $rootInstall = ['app' => ['base_path' => '']];
    check(allstat_is_local_next($rootInstall, '/admin/sites.php?x=1') && !allstat_is_local_next($rootInstall, "/\t/evil.example")
        && !allstat_is_local_next($rootInstall, "/\n/evil.example") && !allstat_is_local_next($rootInstall, '//evil.example')
        && !allstat_is_local_next(['app' => ['base_path' => '/allstat']], '/jinde/'), 'návrat po přihlášení (next) nevede ven ani přes tabulátor nebo konec řádku');
    check(allstat_passkey_normalize_name("  Můj\u{0007}  telefon\n ") === 'Můj telefon' && mb_strlen(allstat_passkey_normalize_name(str_repeat('á', 200))) === ALLSTAT_PASSKEY_NAME_MAX
        && str_starts_with(allstat_passkey_normalize_name(''), 'Passkey z '), 'název passkey: bez řídicích znaků, délka, výchozí');

    echo "Registrace\n";
    $register = static function (array $user, FakeAuthenticator $auth, array $o = [], ?callable $tamperState = null) use ($pdo, $config, $rp): array {
        [$options, $state] = allstat_passkey_registration_options($pdo, $config, $user, $rp, 'Testovací klíč');
        if ($tamperState) { $state = $tamperState($state); }
        $challenge = allstat_passkey_b64url_decode($options['challenge'], 64);
        return allstat_passkey_register_verify($pdo, $config, (int) $user['id'], $state, $auth->create($rp['id'], $challenge, $rp['origin'], $o)) + ['options' => $options];
    };
    $reject = static function (array $result, string $reason, string $message): void {
        check($result['ok'] === false && ($result['reason'] ?? '') === $reason, $message . ' (' . ($result['reason'] ?? 'ok') . ')');
    };

    $phone = new FakeAuthenticator('ES256');
    $result = $register($anna, $phone);
    check($result['ok'] === true && $result['id'] > 0, 'passkey P-256 se přidá');
    $opts = $result['options'];
    check($opts['authenticatorSelection'] === ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'] && $opts['attestation'] === 'none'
        && array_column($opts['pubKeyCredParams'], 'alg') === [-7, -257] && $opts['rp']['id'] === 'stat.example.org', 'volby: resident key, UV povinné, attestation none, jen ES256 a RS256');
    $handleHex = (string) $pdo->query("SELECT passkey_user_handle FROM allstat_users WHERE id = $annaId")->fetchColumn();
    check(preg_match('/^[0-9a-f]{64}$/', $handleHex) === 1 && allstat_passkey_b64url_decode($opts['user']['id'], 64) === hex2bin($handleHex) && !str_contains($opts['user']['id'], 'anna'),
        'user.id je náhodných 32 bajtů bez e-mailu, uložený u účtu');
    $row = $pdo->query('SELECT * FROM allstat_passkeys WHERE id = ' . (int) $result['id'])->fetch();
    check($row['rp_id'] === $rp['id'] && $row['origin'] === $rp['origin'] && $row['credential_hash'] === hash('sha256', $phone->credentialId) && (int) $row['backup_eligible'] === 1
        && str_contains($row['public_key'], 'BEGIN PUBLIC KEY') && $row['aaguid'] === null, 'uloží se RP ID, origin, otisk ID, klíč v PEM a příznak zálohy');
    check((int) $pdo->query("SELECT COUNT(*) FROM allstat_user_audit_log WHERE action = 'passkey_added' AND target_user_id = $annaId")->fetchColumn() === 1, 'přidání je v auditu');
    $result2 = $register($anna, new FakeAuthenticator('ES256'));
    check(count(array_filter($result2['options']['excludeCredentials'], static fn (array $c): bool => $c['id'] === b64u($phone->credentialId))) === 1, 'excludeCredentials obsahuje už přidané passkeys');

    $key = new FakeAuthenticator('RS256', null, false);
    check($register($anna, $key)['ok'] === true, 'passkey RSA 2048 (Windows Hello) se přidá');
    $reject($register($anna, new FakeAuthenticator('RS256-1024')), 'verify', 'RSA 1024 se odmítne');
    $reject($register($anna, $phone), 'duplicate', 'stejný passkey podruhé se odmítne');

    $fresh = static fn (): FakeAuthenticator => new FakeAuthenticator('ES256');
    $reject($register($anna, $fresh(), ['origin' => 'https://evilstat.example.org']), 'origin', 'jiný origin se odmítne');
    $reject($register($anna, $fresh(), ['origin' => 'https://xstat.example.org']), 'origin', 'origin, který jen končí na RP ID (lbuchs #122), se odmítne');
    $reject($register($anna, $fresh(), ['origin' => 'http://stat.example.org']), 'origin', 'http místo https se odmítne');
    $reject($register($anna, $fresh(), ['rp_id' => 'example.org']), 'rp_id', 'jiný otisk RP ID se odmítne');
    $reject($register($anna, $fresh(), ['type' => 'webauthn.get']), 'type', 'typ webauthn.get při registraci se odmítne');
    $reject($register($anna, $fresh(), ['challenge' => random_bytes(32)]), 'challenge', 'cizí výzva se odmítne');
    $reject($register($anna, $fresh(), ['client_extra' => ['crossOrigin' => true]]), 'cross_origin', 'crossOrigin true (lbuchs #124) se odmítne');
    $reject($register($anna, $fresh(), ['client_extra' => ['topOrigin' => 'https://evil.org']]), 'cross_origin', 'topOrigin se odmítne');
    $reject($register($anna, $fresh(), ['client_extra' => ['tokenBinding' => ['status' => 'present', 'id' => 'x']]]), 'token_binding', 'tokenBinding present (lbuchs #130) se odmítne');
    $reject($register($anna, $fresh(), ['flags' => 0x01 | 0x40]), 'user_verified', 'bez ověření uživatele (UV) se odmítne');
    $reject($register($anna, $fresh(), ['flags' => 0x04 | 0x40]), 'user_present', 'bez přítomnosti uživatele (UP) se odmítne');
    $reject($register($anna, $fresh(), ['flags' => 0x01 | 0x04 | 0x10 | 0x40]), 'backup_flags', 'BS bez BE (lbuchs #128) se odmítne');
    $reject($register($anna, $fresh(), ['fmt' => 'packed', 'att_stmt' => ['alg' => -7, 'sig' => new CborBytes('x')]]), 'attestation', 'jiný formát než none se odmítne');
    $reject($register($anna, $fresh(), ['att_stmt' => ['x5c' => [new CborBytes('cert')]]]), 'attestation', 'none s neprázdným attStmt (lbuchs #126) se odmítne');
    $short = new FakeAuthenticator('ES256', random_bytes(8));
    $reject($register($anna, $short), 'credential_id', 'credential ID kratší než 16 bajtů (lbuchs #132) se odmítne');
    $reject($register($anna, $fresh(), ['auth_credential_id' => random_bytes(32)]), 'credential_id', 'ID v datech autentikátoru jiné než od prohlížeče se odmítne');
    $reject($register($anna, $fresh(), [], static fn (array $s): array => ['created_at' => time() - ALLSTAT_PASSKEY_CHALLENGE_TTL - 1] + $s), 'challenge', 'prošlá výzva se odmítne');
    $reject($register($anna, $fresh(), [], static fn (array $s): array => ['user_id' => $bertId] + $s), 'challenge', 'výzva jiného účtu se odmítne');
    $reject($register($anna, $fresh(), [], static fn (): ?array => null), 'challenge', 'bez výzvy v session se odmítne');
    $cyril = allstat_get_user($pdo, $cyrilId);
    $reject($register($cyril, $fresh()), 'no_totp', 'účet bez 2FA passkey nepřidá');
    [$o, $s] = allstat_passkey_registration_options($pdo, $config, $anna, $rp, 'x');
    $huge = $fresh()->create($rp['id'], allstat_passkey_b64url_decode($o['challenge'], 64), $rp['origin']);
    $huge['response']['attestationObject'] = b64u(str_repeat("\x81", 5000));
    $reject(allstat_passkey_register_verify($pdo, $config, $annaId, $s, $huge), 'input', 'příliš velký attestationObject se odmítne před rozborem CBOR');
    $deep = $fresh()->create($rp['id'], allstat_passkey_b64url_decode($o['challenge'], 64), $rp['origin']);
    $deep['response']['attestationObject'] = b64u(str_repeat("\x81", 4000) . "\x00");
    $reject(allstat_passkey_register_verify($pdo, $config, $annaId, $s, $deep), 'attestation', 'hluboce vnořené CBOR (4000 úrovní) skončí chybou, ne pádem');
    $phpWarnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$phpWarnings): bool { $phpWarnings[] = $message; return true; });
    $badCose = $register($anna, $fresh(), ['cose' => cbor(new CborMap([1 => 2, 3 => -7, -1 => 1, -2 => new CborBytes(random_bytes(32))]))]);
    $oddCose = $register($anna, $fresh(), ['cose' => cbor(new CborMap([1 => 3, 3 => -7, -1 => 'x', -2 => 5]))]);
    restore_error_handler();
    check($badCose['ok'] === false && $oddCose['ok'] === false && $phpWarnings === [], 'vadný klíč COSE (chybí souřadnice, špatné typy) se odmítne bez varování PHP ('
        . ($badCose['reason'] ?? 'ok') . ', ' . ($oddCose['reason'] ?? 'ok') . ($phpWarnings ? ': ' . implode(' | ', $phpWarnings) : '') . ')');
    $count = allstat_passkey_count($pdo, $annaId);
    check($count === 3, 'po odmítnutých pokusech má účet jen 3 platné passkeys');
    for ($i = $count; $i < ALLSTAT_PASSKEY_MAX_PER_USER; $i++) { $register($anna, $fresh()); }
    $reject($register($anna, $fresh()), 'limit', 'nad ' . ALLSTAT_PASSKEY_MAX_PER_USER . ' passkeys na účet se další nepřidá');
    $pdo->prepare('DELETE FROM allstat_passkeys WHERE user_id = ? AND credential_hash NOT IN (?, ?)')->execute([$annaId, hash('sha256', $phone->credentialId), hash('sha256', $key->credentialId)]);

    $bert = allstat_get_user($pdo, $bertId);
    $bertKey = new FakeAuthenticator('ES256');
    check($register($bert, $bertKey)['ok'] === true, 'druhý účet má vlastní passkey');
    $bertHandle = hex2bin((string) $pdo->query("SELECT passkey_user_handle FROM allstat_users WHERE id = $bertId")->fetchColumn());

    echo "Přihlášení\n";
    $annaHandle = hex2bin($handleHex);
    $login = static function (FakeAuthenticator $auth, string $handle, array $o = [], ?callable $tamperState = null) use ($pdo, $rp): array {
        [$options, $state] = allstat_passkey_login_options($rp);
        if ($tamperState) { $state = $tamperState($state); }
        $challenge = allstat_passkey_b64url_decode($options['challenge'], 64);
        $input = $auth->get($rp['id'], $challenge, $rp['origin'], $handle, $o);
        return allstat_passkey_login_verify($pdo, $state, $input) + ['options' => $options, 'input' => $input, 'state' => $state];
    };
    $result = $login($phone, $annaHandle);
    check($result['ok'] === true && (int) $result['user']['id'] === $annaId, 'přihlášení synchronizovaným passkey (počítadlo 0)');
    check($result['options']['allowCredentials'] === [] && $result['options']['userVerification'] === 'required' && $result['options']['rpId'] === 'stat.example.org',
        'volby přihlášení: bez seznamu passkeys (nic neprozradí), UV povinné');
    check($pdo->query('SELECT last_used_at FROM allstat_passkeys WHERE credential_hash = ' . $pdo->quote(hash('sha256', $phone->credentialId)))->fetchColumn() !== null, 'uloží se čas použití');
    $replay = allstat_passkey_login_verify($pdo, $result['state'], $result['input']);
    check($replay['ok'] === true, 'kontrola: stejný stav a podpis projde funkcí znovu (jednorázovost zajišťuje session, viz admin/passkey.php)');

    $result = $login($key, $annaHandle);
    check($result['ok'] === true, 'přihlášení RSA klíčem s počítadlem 1');
    $result = $login($key, $annaHandle);
    check($result['ok'] === true && (int) $pdo->query('SELECT sign_count FROM allstat_passkeys WHERE credential_hash = ' . $pdo->quote(hash('sha256', $key->credentialId)))->fetchColumn() === 2, 'počítadlo se uloží (2)');
    $reject($login($key, $annaHandle, ['counter' => 2]), 'counter', 'stejné počítadlo podruhé (možná kopie klíče) se odmítne');
    $reject($login($key, $annaHandle, ['counter' => 1]), 'counter', 'nižší počítadlo se odmítne');
    $reject($login($key, $annaHandle, ['counter' => 0]), 'counter', 'počítadlo 0 po nenulovém se odmítne');
    $raced = $login($key, $annaHandle, ['counter' => 7]);
    $race = allstat_passkey_login_verify($pdo, $raced['state'], $raced['input']);
    check($raced['ok'] === true && $race['ok'] === false && $race['reason'] === 'counter', 'stejný podpis s počítadlem podruhé neprojde ani souběžně (podmíněný UPDATE)');

    $reject($login($phone, $bertHandle), 'user_handle', 'userHandle jiného účtu se odmítne');
    $reject($login($phone, $annaHandle, ['user_handle' => null]), 'user_handle', 'bez userHandle se odmítne');
    $reject($login($phone, $annaHandle, ['sign_key' => $bertKey->key]), 'signature', 'podpis jiným klíčem se odmítne');
    $reject($login($phone, $annaHandle, ['origin' => 'https://xstat.example.org']), 'origin', 'origin končící na RP ID se odmítne');
    $reject($login($phone, $annaHandle, ['rp_id' => 'example.org']), 'rp_id', 'jiný otisk RP ID se odmítne');
    $reject($login($phone, $annaHandle, ['type' => 'webauthn.create']), 'type', 'typ webauthn.create při přihlášení se odmítne');
    $reject($login($phone, $annaHandle, ['flags' => 0x01 | 0x08 | 0x10]), 'user_verified', 'přihlášení bez ověření uživatele (UV) se odmítne');
    $reject($login($phone, $annaHandle, ['flags' => 0x01 | 0x04]), 'backup_flags', 'změněný příznak BE proti registraci se odmítne');
    $reject($login($key, $annaHandle, ['flags' => 0x01 | 0x04 | 0x40]), 'attested_data', 'přihlášení s přiloženými daty klíče (AT) se odmítne');
    $reject($login($phone, $annaHandle, ['client_extra' => ['crossOrigin' => true]]), 'cross_origin', 'crossOrigin při přihlášení se odmítne');
    $reject($login($phone, $annaHandle, [], static fn (array $s): array => ['created_at' => time() - ALLSTAT_PASSKEY_CHALLENGE_TTL - 1] + $s), 'challenge', 'prošlá výzva se odmítne');
    $reject($login($phone, $annaHandle, ['challenge' => random_bytes(32)]), 'challenge', 'podpis jiné výzvy se odmítne');
    $reject($login(new FakeAuthenticator('ES256'), $annaHandle), 'unknown', 'neznámý passkey se odmítne');

    $pdo->exec("UPDATE allstat_users SET is_active = 0 WHERE id = $bertId");
    $reject($login($bertKey, $bertHandle), 'unknown', 'vypnutý účet se passkey nepřihlásí');
    $pdo->exec("UPDATE allstat_users SET is_active = 1 WHERE id = $bertId");

    echo "Dokončení přihlášení\n";
    allstat_auth_key(['db' => ['host' => 'localhost', 'port' => 3306, 'database' => 'passkeys']]);
    $_SESSION = ['current_domain_id' => 9, 'flashes' => [['type' => 'ok', 'message' => 'Aktualizováno']]];
    allstat_auth_update(['user_id' => $bertId, 'totp_verified' => false, 'mcp_pw_confirmed_at' => time()]);
    $anna = allstat_get_user($pdo, $annaId);
    check(allstat_passkey_complete_login($pdo, $anna, 1) === false && allstat_auth_state()['user_id'] === $annaId && allstat_auth_state()['totp_verified'] === true
        && allstat_auth_state()['user_authed_at'] === 0 && !isset(allstat_auth_state()['mcp_pw_confirmed_at']) && !isset($_SESSION['current_domain_id']) && isset($_SESSION['flashes']),
        'režim „passkey stačí“: plné přihlášení, ze session zbudou jen zprávy, heslo se nepočítá za čerstvé');
    allstat_passkey_set_requires_totp($pdo, $annaId, true);
    $anna = allstat_get_user($pdo, $annaId);
    check(allstat_passkey_complete_login($pdo, $anna, 1) === true && allstat_auth_state()['totp_verified'] === false, 'režim „passkey a kód z aplikace“: session čeká na kód');
    check((int) $pdo->query("SELECT COUNT(*) FROM allstat_user_audit_log WHERE action = 'passkey_mode' AND target_user_id = $annaId")->fetchColumn() === 1, 'změna režimu je v auditu');
    allstat_passkey_set_requires_totp($pdo, $annaId, false);

    allstat_passkey_record_failure($pdo, ['reason' => 'signature', 'user' => $anna]);
    check((int) $pdo->query("SELECT COUNT(*) FROM allstat_login_attempts WHERE ip_address = '203.0.113.7' AND was_success = 0")->fetchColumn() === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM allstat_user_audit_log WHERE action = 'login_passkey_failed' AND detail = 'signature'")->fetchColumn() === 1, 'neúspěch jde do limitu pokusů z IP i do auditu');
    for ($i = 0; $i < 4; $i++) { allstat_passkey_record_failure($pdo, ['reason' => 'unknown']); }
    check(allstat_login_is_throttled($pdo, '203.0.113.7'), 'po 5 neúspěších z IP platí stejný limit jako u hesla');
    $pdo->exec('DELETE FROM allstat_login_attempts');
    for ($i = 0; $i < 6; $i++) { allstat_passkey_record_failure($pdo, ['reason' => 'challenge']); }
    check(!allstat_login_is_throttled($pdo, '203.0.113.7') && (int) $pdo->query("SELECT COUNT(*) FROM allstat_user_audit_log WHERE action = 'login_passkey_failed' AND detail = 'challenge'")->fetchColumn() === 0,
        'prošlá výzva nejde do limitu pokusů ani do auditu (sdílená IP se nezamkne, audit nejde plnit bez omezení)');
    allstat_passkey_record_failure($pdo, ['reason' => 'user_handle', 'user' => $anna]);
    allstat_passkey_record_failure($pdo, ['reason' => 'counter', 'user' => $anna]);
    $targets = $pdo->query("SELECT detail, target_user_id FROM allstat_user_audit_log WHERE action = 'login_passkey_failed' AND detail IN ('user_handle', 'counter')")->fetchAll(PDO::FETCH_KEY_PAIR);
    check($targets['user_handle'] === null && (int) $targets['counter'] === $annaId
        && $pdo->query("SELECT email FROM allstat_login_attempts ORDER BY id DESC LIMIT 1")->fetchColumn() === 'anna@example.org',
        'neúspěch se účtu připíše jen u počítadla (platný podpis, možná kopie klíče), jinak by ho mohl vyvolat kdokoli');
    $pdo->exec('DELETE FROM allstat_login_attempts');

    echo "Správa\n";
    $phoneId = (int) $pdo->query('SELECT id FROM allstat_passkeys WHERE credential_hash = ' . $pdo->quote(hash('sha256', $phone->credentialId)))->fetchColumn();
    check(allstat_passkey_rename($pdo, $annaId, $phoneId, 'iPhone Anny') && $pdo->query("SELECT name FROM allstat_passkeys WHERE id = $phoneId")->fetchColumn() === 'iPhone Anny', 'přejmenování vlastního passkey');
    check(!allstat_passkey_rename($pdo, $bertId, $phoneId, 'cizí') && !allstat_passkey_delete($pdo, $bertId, $phoneId), 'cizí passkey nejde přejmenovat ani smazat');
    check(allstat_passkey_delete($pdo, $annaId, $phoneId) && allstat_passkey_count($pdo, $annaId) === 1, 'smazání vlastního passkey');
    $reject($login($phone, $annaHandle), 'unknown', 'smazaný passkey nepřihlásí');
    check(allstat_passkey_any($pdo), 'přihlašovací stránka pozná, že nějaký passkey existuje');

    $insertUser->execute(['dana@example.org', 'Dana Testová', password_hash('heslo-dana-123456', PASSWORD_DEFAULT), 'enc-totp']);
    $danaId = (int) $pdo->lastInsertId();
    $dana = allstat_get_user($pdo, $danaId);
    check($register($dana, new FakeAuthenticator('ES256'))['ok'] === true, 'třetí účet má passkey');
    $danaData = ['email' => 'dana@example.org', 'name' => 'Dana Testová', 'role' => 'admin', 'is_active' => 1];
    $saved = allstat_update_user($pdo, $annaId, $danaId, $danaData + ['password' => '']);
    check($saved['ok'] === true && allstat_passkey_count($pdo, $danaId) === 1, 'úprava účtu bez nového hesla passkeys nechá');
    $saved = allstat_update_user($pdo, $annaId, $danaId, $danaData + ['password' => 'Nove-heslo-dany-2026']);
    check($saved['ok'] === true && allstat_passkey_count($pdo, $danaId) === 0 && str_contains($saved['message'], 'passkeys')
        && (int) $pdo->query("SELECT COUNT(*) FROM allstat_user_audit_log WHERE action = 'passkeys_deleted_all' AND target_user_id = $danaId")->fetchColumn() === 1,
        'nové heslo od administrátora smaže passkeys účtu (jako odpojí AI) a řekne to');

    allstat_reset_user_totp($pdo, $annaId, $annaId);
    check(allstat_passkey_count($pdo, $annaId) === 0 && (int) $pdo->query("SELECT COUNT(*) FROM allstat_user_audit_log WHERE action = 'passkeys_deleted_all' AND target_user_id = $annaId")->fetchColumn() === 1,
        'reset 2FA smaže i passkeys a zapíše to do auditu');
    $pdo->exec("UPDATE allstat_users SET totp_secret_enc = NULL WHERE id = $bertId");
    $reject($login($bertKey, $bertHandle), 'no_totp', 'passkey účtu, který přišel o 2FA jinou cestou, nepřihlásí');
    allstat_delete_user($pdo, $annaId, $bertId);
    check((int) $pdo->query("SELECT COUNT(*) FROM allstat_passkeys WHERE user_id = $bertId")->fetchColumn() === 0, 'smazání účtu smaže jeho passkeys');
    check(!allstat_passkey_any($pdo), 'bez passkeys se tlačítko na přihlášení neukáže');

    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
    $root->exec("DROP DATABASE IF EXISTS `$migName`");
}
