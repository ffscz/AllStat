<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/security.php
 * Opravy z bezpečnostního auditu 1.6.0: adresa klienta a HTTPS za proxy, verze sezení (session_epoch) a jeho
 * nejdelší život, šifrovací klíč (výchozí klíč, rotace, nešifrované hodnoty), souběh u limitu 2FA a další.
 * Založí dočasnou databázi ze schema.sql a na konci ji smaže.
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
$_SESSION = [];

// Skutečná session v souboru: musí začít před prvním výpisem.
$sessionDir = sys_get_temp_dir() . '/allstat-test-' . getmypid();
mkdir($sessionDir);
session_save_path($sessionDir);
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_start();
$rotated = ['before' => session_id()];
$_SESSION = ['tajne' => 'prihlaseni'];
allstat_session_rotate();
$rotated += ['after' => session_id(), 'data' => $_SESSION];
session_write_close();
$rotated += ['old_file' => (string) @file_get_contents($sessionDir . '/sess_' . $rotated['before']), 'new_file' => (string) @file_get_contents($sessionDir . '/sess_' . $rotated['after'])];
array_map('unlink', glob($sessionDir . '/sess_*'));
rmdir($sessionDir);
$_SESSION = [];

echo "Změna id session po přihlášení\n";
check($rotated['before'] !== $rotated['after'] && $rotated['data'] === ['tajne' => 'prihlaseni'] && str_contains($rotated['new_file'], 'prihlaseni'), 'přihlášení má nové id a obsah zůstane');
check($rotated['old_file'] !== '' && !str_contains($rotated['old_file'], 'prihlaseni'), 'staré id zůstane známé, ale bez přihlášení: souběžný požadavek nedostane novou cookie');

echo "Adresa klienta a HTTPS za proxy\n";
check(allstat_ip_in_cidr('104.16.5.9', '104.16.0.0/13') && !allstat_ip_in_cidr('104.24.0.1', '104.16.0.0/13'), 'IPv4 rozsah /13');
check(allstat_ip_in_cidr('2606:4700:10::1', '2606:4700::/32') && !allstat_ip_in_cidr('2606:4701::1', '2606:4700::/32'), 'IPv6 rozsah /32');
check(allstat_ip_in_cidr('::ffff:10.1.2.3', '10.0.0.0/8') && allstat_ip_in_cidr('10.1.2.3', '10.1.2.3') && !allstat_ip_in_cidr('x', '10.0.0.0/8'), 'IPv4 v IPv6, jedna adresa, neplatný vstup');

allstat_trusted_proxies([]);
$_SERVER['REMOTE_ADDR'] = '104.16.5.9';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.20';
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
unset($_SERVER['HTTPS']);
check(allstat_request_ip() === '104.16.5.9' && !allstat_is_https(), 'bez nastavených proxy se hlavičkám nevěří');

allstat_trusted_proxies(['cloudflare']);
check(allstat_request_ip() === '198.51.100.20' && allstat_is_https(), 'od Cloudflare platí CF-Connecting-IP a X-Forwarded-Proto');

$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
check(allstat_request_ip() === '203.0.113.9' && !allstat_is_https(), 'požadavek mimo proxy si adresu ani HTTPS nepodvrhne');

allstat_trusted_proxies(['10.0.0.0/8']);
$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 198.51.100.30, 10.0.0.7';
check(allstat_request_ip() === '198.51.100.30', 'X-Forwarded-For se čte zprava, podvržená levá adresa se nepoužije');
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'nesmysl';
check(allstat_request_ip() === '10.0.0.5', 'neplatná X-Forwarded-For: adresa proxy');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.30:51234, [2001:db8::1]:443';
check(allstat_request_ip() === '2001:db8::1', 'X-Forwarded-For s portem a závorkami');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.31';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '6.6.6.6';
check(allstat_request_ip() === '198.51.100.31', 'CF-Connecting-IP od jiné proxy než Cloudflare se nepoužije');
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
check(!allstat_ip_in_cidr('8.8.8.8', '10.0.0.0/x') && !allstat_ip_in_cidr('8.8.8.8', '10.0.0.0/'), 'překlep v masce není rozsah /0');
unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
allstat_trusted_proxies([]);
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

$dsn = getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4';
$root = new PDO($dsn, getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$dbName = 'allstat_test_security_' . getmypid();

try {
    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
    $root->exec("USE `$dbName`");
    $pdo = $root;
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    allstat_migrate($pdo);

    $config = ['app' => ['name' => 'AllStat', 'base_path' => '/allstat'], 'security' => ['encryption_keys' => [str_repeat('k', 40)]]];
    $created = allstat_create_user($pdo, null, ['email' => 'a@example.com', 'name' => 'Admin', 'role' => 'admin', 'password' => 'Heslo-pro-test-123', 'is_active' => 1]);
    $created2 = allstat_create_user($pdo, null, ['email' => 'b@example.com', 'name' => 'Druhý', 'role' => 'user', 'password' => 'Heslo-pro-test-456', 'is_active' => 1]);
    check(!empty($created['ok']) && !empty($created2['ok']), 'testovací účty založené');
    $adminId = (int) $created['id'];
    $otherId = (int) $created2['id'];

    // Go, Komplan nebo druhá instalace AllStatu na stejném hostingu ukládají session do téže složky, takže jejich
    // session jde předložit AllStatu pod jeho cookie (a naopak).
    echo "Přihlášení z jiné aplikace\n";
    $installs = [['db' => ['host' => 'localhost', 'port' => 3306, 'database' => 'prvni']], ['db' => ['host' => 'localhost', 'port' => 3306, 'database' => 'druha']]];
    $foreign = ['user_id' => $adminId, 'user_authed_at' => time(), 'totp_verified' => true];
    $legacy = $foreign + ['session_epoch' => 0, 'session_started_at' => time(), 'totp_action_verified_at' => time(), 'totp_login_at' => time(), 'mcp_pw_confirmed_at' => time()];
    $_SESSION = $foreign;
    check(allstat_auth_key() === null && allstat_auth_state() === [] && allstat_current_user($pdo) === null, 'bez klíče instalace není nikdo přihlášený');
    // V CLI po výpisu session nezačne (proto @), klíč instalace se ale nastaví ještě před ní.
    @allstat_session_start($installs[1]);
    $secondKey = allstat_auth_key();
    @allstat_session_start($installs[0]);
    check(is_string($secondKey) && is_string(allstat_auth_key()) && allstat_auth_key() !== $secondKey, 'spuštění session nastaví klíč podle databáze instalace');
    $_SESSION = $foreign;
    check(allstat_current_user($pdo) === null && !allstat_is_authenticated($pdo), 'session jiné aplikace s číslem správce nepřihlásí');
    $_SESSION = $legacy;
    check(allstat_current_user($pdo) === null, 'ani session starší nebo jiné instalace AllStatu se stejnou epochou');
    $_SESSION = [];
    @allstat_login($pdo, $config, 'b@example.com', 'Heslo-pro-test-456');
    check((int) (allstat_current_user($pdo)['id'] ?? 0) === $otherId, 'přihlášení heslem funguje');
    check(!array_intersect_key($_SESSION, $legacy), 'AllStat neukládá klíče, podle kterých poznávají přihlášení ostatní aplikace');
    $_SESSION = $foreign + $_SESSION;
    check((int) (allstat_current_user($pdo)['id'] ?? 0) === $otherId, 'kdo se s touž session přihlásí jinde jako správce, zůstane v AllStatu sám sebou');
    $pdo->exec("UPDATE allstat_users SET totp_secret_enc = 'x' WHERE id = $otherId");
    $_SESSION = [];
    @allstat_login($pdo, $config, 'b@example.com', 'Heslo-pro-test-456');
    $_SESSION = $foreign + $_SESSION;
    check(allstat_current_user($pdo) !== null && !allstat_is_authenticated($pdo), 'druhý faktor splněný v jiné aplikaci neplatí');
    $pdo->exec("UPDATE allstat_users SET totp_secret_enc = NULL WHERE id = $otherId");
    $_SESSION = $legacy + ['totp_setup_secret' => 'PODSTRCENE', 'csrf' => 'znamy', 'flashes' => [['type' => 'ok', 'message' => 'Aktualizováno']]];
    @allstat_login($pdo, $config, 'b@example.com', 'Heslo-pro-test-456');
    check(!array_intersect_key($_SESSION, $legacy + ['totp_setup_secret' => 1, 'csrf' => 1]) && isset($_SESSION['flashes']), 'přihlášení nechá ze session jen zprávy, ne zbytky po starší verzi ani podstrčené nastavení 2FA');

    // Druhá instalace AllStatu má v téže session vlastní stav, čísla účtů se nepletou.
    $_SESSION = [];
    allstat_auth_key($installs[0]);
    @allstat_login($pdo, $config, 'a@example.com', 'Heslo-pro-test-123');
    $first = allstat_current_user($pdo);
    allstat_auth_key($installs[1]);
    $second = allstat_current_user($pdo);
    allstat_auth_key($installs[0]);
    check($first !== null && $second === null && allstat_current_user($pdo) !== null, 'přihlášení z jedné instalace AllStatu neplatí v druhé');

    echo "Verze sezení\n";
    $login = @allstat_login($pdo, $config, 'b@example.com', 'Heslo-pro-test-456');
    check(!empty($login['ok']) && allstat_current_user($pdo) !== null, 'přihlášení heslem');
    $victimSession = $_SESSION;

    // Admin změní uživateli heslo: jeho dosavadní přihlášení (třeba převzaté útočníkem) skončí.
    $_SESSION = [];
    allstat_auth_update(['user_id' => $adminId, 'session_epoch' => 0, 'session_started_at' => time()]);
    $upd = allstat_update_user($pdo, $adminId, $otherId, ['email' => 'b@example.com', 'name' => 'Druhý', 'role' => 'user', 'is_active' => 1, 'password' => 'Nove-heslo-pro-test-789']);
    check(!empty($upd['ok']), 'admin uloží nové heslo uživatele');
    check(allstat_current_user($pdo) !== null, 'admin, který mění cizí heslo, zůstane přihlášený');
    $_SESSION = $victimSession;
    check(allstat_current_user($pdo) === null, 'staré přihlášení uživatele po změně hesla skončí');

    // Vlastní změna: aktuální session si novou verzi převezme.
    $_SESSION = [];
    @allstat_login($pdo, $config, 'b@example.com', 'Nove-heslo-pro-test-789');
    $otherDevice = $_SESSION;
    allstat_user_bump_session_epoch($pdo, $otherId);
    check(allstat_current_user($pdo) !== null, 'vlastní změna nechá aktuální přihlášení platné');
    $_SESSION = $otherDevice;
    check(allstat_current_user($pdo) === null, 'přihlášení na jiném zařízení po vlastní změně skončí');

    // Reset 2FA a režim passkey zvyšují verzi.
    $before = (int) $pdo->query("SELECT session_epoch FROM allstat_users WHERE id = $otherId")->fetchColumn();
    allstat_reset_user_totp($pdo, $adminId, $otherId);
    require_once __DIR__ . '/../lib/passkeys.php';
    allstat_passkey_set_requires_totp($pdo, $otherId, true);
    $after = (int) $pdo->query("SELECT session_epoch FROM allstat_users WHERE id = $otherId")->fetchColumn();
    check($after === $before + 2, 'reset 2FA i změna režimu passkey zvýší verzi sezení');

    // Deaktivace účtu zvyšuje verzi, uložení beze změny ne.
    allstat_update_user($pdo, $adminId, $otherId, ['email' => 'b@example.com', 'name' => 'Druhý', 'role' => 'user', 'is_active' => 1]);
    check((int) $pdo->query("SELECT session_epoch FROM allstat_users WHERE id = $otherId")->fetchColumn() === $after, 'uložení beze změny hesla verzi nemění');
    allstat_update_user($pdo, $adminId, $otherId, ['email' => 'b@example.com', 'name' => 'Druhý', 'role' => 'user', 'is_active' => 0]);
    check((int) $pdo->query("SELECT session_epoch FROM allstat_users WHERE id = $otherId")->fetchColumn() === $after + 1, 'deaktivace verzi zvýší');

    // Nejdelší život přihlášení a stav bez verze.
    $_SESSION = [];
    allstat_auth_update(['user_id' => $adminId, 'session_epoch' => 0, 'session_started_at' => time() - ALLSTAT_SESSION_MAX_AGE - 5]);
    check(allstat_current_user($pdo) === null, 'přihlášení starší než ALLSTAT_SESSION_MAX_AGE skončí');
    $_SESSION = [];
    allstat_auth_update(['user_id' => $adminId]);
    check(allstat_current_user($pdo) === null, 'přihlášení bez verze přihlašovacích údajů neplatí');

    echo "Limity přihlášení\n";
    $pdo->exec('DELETE FROM allstat_login_attempts');
    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '198.51.100.1';
    check(!empty(@allstat_login($pdo, $config, 'a@example.com', 'Heslo-pro-test-123')['ok']), 'správce se přihlásí ze své adresy');
    for ($i = 0; $i < 10; $i++) {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.' . (10 + $i);
        @allstat_login($pdo, $config, 'a@example.com', 'spatne-heslo');
    }
    $_SERVER['REMOTE_ADDR'] = '203.0.113.99';
    check(empty(@allstat_login($pdo, $config, 'a@example.com', 'Heslo-pro-test-123')['ok']), 'po 10 chybách z různých adres nová adresa neprojde ani se správným heslem');
    $_SERVER['REMOTE_ADDR'] = '198.51.100.1';
    check(!empty(@allstat_login($pdo, $config, 'a@example.com', 'Heslo-pro-test-123')['ok']), 'majitel se ze známé adresy přihlásí dál (účet nejde zamknout)');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

    // 2FA: chyby se počítají pod zámkem účtu, platný kód projde.
    require_once __DIR__ . '/../lib/totp.php';
    $secret = allstat_totp_generate_secret();
    $pdo->prepare('UPDATE allstat_users SET totp_secret_enc = ?, totp_last_window = NULL WHERE id = ?')->execute([allstat_encrypt_secret($secret, $config), $adminId]);
    $adminRow = allstat_get_user($pdo, $adminId);
    $good = allstat_hotp($secret, (int) floor(time() / 30));
    $bad = $good === '000000' ? '111111' : '000000';
    check(allstat_confirm_totp($pdo, $config, $adminRow, $good, 'test') === null, 'platný kód při potvrzení akce projde');
    for ($i = 0; $i < ALLSTAT_TOTP_MAX_FAILURES; $i++) {
        allstat_confirm_totp($pdo, $config, $adminRow, $bad, 'test');
    }
    check(allstat_totp_recent_failures($pdo, $adminId) === ALLSTAT_TOTP_MAX_FAILURES
        && str_contains((string) allstat_confirm_totp($pdo, $config, $adminRow, $good, 'test'), '15'), 'po vyčerpání limitu neprojde ani platný kód');
    // Zámek drží jiné spojení (souběžný požadavek): ověření počká a pak vrátí hlášku, nic nezapíše.
    $lock = new PDO($dsn, getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '');
    $lock->query("SELECT GET_LOCK('allstat_totp_$adminId', 0)");
    $failuresBefore = allstat_totp_recent_failures($pdo, $adminId);
    $busy = allstat_confirm_totp($pdo, $config, $adminRow, $bad, 'test');
    $lock->query("SELECT RELEASE_LOCK('allstat_totp_$adminId')");
    $lock = null;
    check(str_contains((string) $busy, 'jiného okna') && allstat_totp_recent_failures($pdo, $adminId) === $failuresBefore
        && (int) $pdo->query("SELECT IS_FREE_LOCK('allstat_totp_$adminId')")->fetchColumn() === 1, 'při drženém zámku účtu ověření nic nezapíše a vrátí hlášku');

    echo "AI konektor (MCP)\n";
    require_once __DIR__ . '/../lib/mcp-oauth.php';
    allstat_set_setting($pdo, 'mcp.enabled', '1');
    allstat_set_setting($pdo, 'mcp.host_url', 'https://mcp.example.com');
    allstat_set_setting($pdo, 'mcp.app_url', 'https://app.example.com');
    $resource = 'https://mcp.example.com/mcp';
    $grantId = bin2hex(random_bytes(16));
    $clientId = 'mcp_' . bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO allstat_mcp_clients (client_id, type, client_name, redirect_uris, created_at, last_used_at) VALUES (?, 'dcr', 'Test', '[]', NOW(), NOW())")->execute([$clientId]);
    $pdo->prepare('INSERT INTO allstat_mcp_grants (grant_id, user_id, client_id, client_name, scope, created_at) VALUES (?, ?, ?, ?, ?, NOW())')->execute([$grantId, $adminId, $clientId, 'Test', 'allstat.read']);
    $grantRevoked = static fn(): bool => $pdo->query("SELECT revoked_at FROM allstat_mcp_grants WHERE grant_id = '$grantId'")->fetchColumn() !== null;
    check(allstat_mcp_oauth_active_admin($pdo, $adminId) !== null, 'admin s 2FA může mít připojení AI');

    $_SERVER['HTTP_USER_AGENT'] = 'Claude-Test/1.0';
    $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
    $pair = allstat_mcp_oauth_issue_tokens($pdo, $grantId, $adminId, $clientId, 'allstat.read', $resource);
    $refresh = static fn(string $t): array => allstat_mcp_oauth_token_request($pdo, ['grant_type' => 'refresh_token', 'refresh_token' => $t, 'client_id' => $clientId]);
    $first = $refresh((string) $pair['refresh_token']);
    check($first['status'] === 200, 'obnovení tokenu projde');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
    $dup = $refresh((string) $pair['refresh_token']);
    check($dup['status'] !== 200 && !$grantRevoked(), 'souběžné obnovení stejného klienta (i z jiné sítě) připojení neodvolá');
    $_SERVER['HTTP_USER_AGENT'] = 'curl/8.0';
    $stolen = $refresh((string) $pair['refresh_token']);
    check($stolen['status'] !== 200 && $grantRevoked(), 'stejný token v jiném programu i v okně 15 s připojení odvolá');
    $_SERVER['HTTP_USER_AGENT'] = 'Claude-Test/1.0';

    // Bez 2FA připojení neplatí: přístupový token se odmítne a připojení odvolá.
    $pdo->prepare('UPDATE allstat_mcp_grants SET revoked_at = NULL WHERE grant_id = ?')->execute([$grantId]);
    $pair = allstat_mcp_oauth_issue_tokens($pdo, $grantId, $adminId, $clientId, 'allstat.read', $resource);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $pair['access_token'];
    check(!empty(allstat_mcp_authenticate($pdo)['ok']), 'platný přístupový token s 2FA projde');
    $pdo->prepare('UPDATE allstat_users SET totp_secret_enc = NULL WHERE id = ?')->execute([$adminId]);
    $auth = allstat_mcp_authenticate($pdo);
    check(empty($auth['ok']) && $auth['status'] === 403 && $grantRevoked() && allstat_mcp_oauth_active_admin($pdo, $adminId) === null, 'po vypnutí 2FA se token odmítne a připojení odvolá');
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_USER_AGENT']);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

    // Strop registrací: plná tabulka nedokončených klientů nezablokuje novou registraci.
    $pdo->exec("DELETE FROM allstat_mcp_clients WHERE type = 'dcr' AND last_used_at IS NULL");
    $ins = $pdo->prepare("INSERT INTO allstat_mcp_clients (client_id, type, client_name, redirect_uris, created_at, created_ip) VALUES (?, 'dcr', 'Spam', '[]', NOW(), ?)");
    for ($i = 0; $i < 500; $i++) {
        $ins->execute(['mcp_spam_' . $i, '192.0.2.' . ($i % 250)]);
    }
    $reg = allstat_mcp_oauth_register_client($pdo, ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none']);
    check(in_array($reg["status"], [200, 201], true) && (int) $pdo->query("SELECT COUNT(*) FROM allstat_mcp_clients WHERE type = 'dcr'")->fetchColumn() <= 501, 'při plném stropu se smaže nejstarší nedokončený klient a registrace projde');

    echo "SMTP\n";
    require_once __DIR__ . '/../lib/delivery.php';
    $GLOBALS['allstat_dns_mock'] = static fn (string $h): array => ['mail.local-hosts.cz' => ['127.0.0.1'], 'mail.nat.cz' => ['10.1.2.3'], 'smtp.example.org' => ['93.184.216.34']][$h] ?? [];
    check(allstat_delivery_smtp_host_error('localhost', true) === null && allstat_delivery_smtp_host_error('mail.local-hosts.cz', true) === null, 'localhost i název přeložený jen na 127.0.0.1 projdou');
    check(allstat_delivery_smtp_host_error('mail.nat.cz', true) !== null && allstat_delivery_smtp_host_error('192.168.1.5') !== null && allstat_delivery_smtp_host_error('smtp.example.org', true) === null, 'soukromá adresa neprojde, veřejná ano');
    unset($GLOBALS['allstat_dns_mock']);
    $smtpBase = ['kind' => 'smtp', 'name' => 'T', 'smtp_host' => 'smtp.example.org', 'smtp_security' => 'starttls', 'from_email' => 'a@example.org'];
    check(!allstat_delivery_save_profile($pdo, $config, $adminId, ['smtp_port' => 8080] + $smtpBase)['ok'], 'port mimo 25, 465, 587, 2525 se neuloží');

    echo "Šifrovací klíč\n";
    $default = ['security' => []];
    $k1 = ['security' => ['encryption_keys' => ['prvni-klic-jen-pro-testy-0123456789abcdef']]];
    $thrown = false;
    try { allstat_encrypt_secret('tajne', $default); } catch (AllstatCryptoKeyException) { $thrown = true; }
    check($thrown && str_starts_with((string) allstat_encrypt_secret('tajne', $k1), 'enc:v1:'), 'výchozím klíčem nejde šifrovat, vlastním ano');
    check(allstat_decrypt_secret('stary-text', $default) === 'stary-text' && allstat_decrypt_secret('stary-text', $k1) === null, 'nešifrovaná hodnota se čte jen s výchozím klíčem');

    // Stará data: nešifrované tajemství ve sloupci i v nastavení.
    $pdo->prepare('UPDATE allstat_users SET totp_secret_enc = ? WHERE id = ?')->execute(['JBSWY3DPEHPK3PXP', $otherId]);
    allstat_set_setting($pdo, 'meta.app_secret_enc', 'meta-tajemstvi');
    check(allstat_crypto_encrypt_plaintext($pdo, $default) === 0, 's výchozím klíčem se stará data nešifrují');
    check(allstat_crypto_encrypt_plaintext($pdo, $k1) === 2 && allstat_crypto_encrypt_plaintext($pdo, $k1) === 0, 'migrace zašifruje obě nešifrované hodnoty, podruhé už nic');
    $readTotp = static fn(array $c): ?string => allstat_decrypt_secret((string) $pdo->query("SELECT totp_secret_enc FROM allstat_users WHERE id = $otherId")->fetchColumn(), $c);
    $readMeta = static fn(array $c): ?string => allstat_decrypt_secret((string) allstat_setting($pdo, 'meta.app_secret_enc', ''), $c);
    check($readTotp($k1) === 'JBSWY3DPEHPK3PXP' && $readMeta($k1) === 'meta-tajemstvi', 'po migraci jdou hodnoty přečíst klíčem');

    // Rotace s keystore v dočasném souboru.
    $keystore = sys_get_temp_dir() . '/allstat-test-keys-' . getmypid() . '.php';
    $salt = random_bytes(32);
    $k2key = 'druhy-klic-jen-pro-testy-0123456789abcdef';
    $rotated = allstat_crypto_rotate($pdo, $k1, $k2key, $salt, $keystore);
    $stored = include $keystore;
    $k2 = ['security' => ['encryption_keys' => [$k2key]]];
    check($rotated === 2 && $stored['keys'] === [$k2key] && $readTotp($k2) === 'JBSWY3DPEHPK3PXP' && $readMeta($k2) === 'meta-tajemstvi' && $readTotp($k1) === null,
        'rotace přešifruje vše novým klíčem a v keystore nechá jen ten');

    // Selhání transakce: keystore musí držet nový i dosavadní klíč, data zůstanou čitelná.
    $pdo->exec("CREATE TRIGGER allstat_test_fail BEFORE UPDATE ON allstat_users FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test'");
    $k3key = 'treti-klic-jen-pro-testy-0123456789abcdef';
    $failed = false;
    try { allstat_crypto_rotate($pdo, $k2, $k3key, $salt, $keystore); } catch (Throwable) { $failed = true; }
    $pdo->exec('DROP TRIGGER allstat_test_fail');
    $stored = include $keystore;
    check($failed && $stored['keys'] === [$k3key, $k2key] && $readTotp(['security' => ['encryption_keys' => $stored['keys']]]) === 'JBSWY3DPEHPK3PXP',
        'když rotace selže, keystore drží nový i dosavadní klíč a data jdou přečíst');

    // Rotace z výchozího klíče: stará data zašifrovaná veřejným klíčem.
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt('z-vychoziho', 'aes-256-gcm', hash('sha256', ALLSTAT_DEFAULT_ENCRYPTION_KEY, true), OPENSSL_RAW_DATA, $iv, $tag);
    $pdo->prepare('UPDATE allstat_users SET totp_secret_enc = ? WHERE id = ?')->execute(['enc:v1:' . base64_encode($iv . $tag . $ct), $otherId]);
    allstat_set_setting($pdo, 'meta.app_secret_enc', '');
    check(allstat_decrypt_secret((string) $pdo->query("SELECT totp_secret_enc FROM allstat_users WHERE id = $otherId")->fetchColumn(), $default) === 'z-vychoziho', 'data zašifrovaná výchozím klíčem jdou přečíst');
    allstat_crypto_rotate($pdo, $default, $k3key, $salt, $keystore);
    $stored = include $keystore;
    check($stored['keys'] === [$k3key] && $readTotp(['security' => ['encryption_keys' => [$k3key]]]) === 'z-vychoziho', 'rotace projde i z výchozího klíče');
    @unlink($keystore);

    echo "\nHotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}
