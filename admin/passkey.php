<?php

/**
 * Passkeys: JSON pro assets/js/passkey.js. Přihlášení (login_options, login_verify) a přidání passkey k přihlášenému
 * účtu (register_options, register_verify). Ověření a pravidla jsou v lib/passkeys.php. Každý požadavek je POST
 * s CSRF tokenem stránky, výzva žije jen v session a platí jednou.
 */

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../lib/passkeys.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function allstat_passkey_json(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function allstat_passkey_json_error(string $message, int $status = 400): never
{
    allstat_passkey_json(['ok' => false, 'message' => $message], $status);
}

/** PublicKeyCredential z prohlížeče (JSON v poli credential), nejvýš 16 kB. */
function allstat_passkey_input(): array
{
    $raw = $_POST['credential'] ?? null;
    $input = is_string($raw) && strlen($raw) <= 16384 ? json_decode($raw, true, 8) : null;

    return is_array($input) ? $input : [];
}

if (!$pdo || !allstat_tables_ready($pdo)) {
    allstat_passkey_json_error(t('Databáze není dostupná.'), 503);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    allstat_passkey_json_error(t('Neplatný požadavek.'), 405);
}

$token = $_POST['csrf'] ?? '';
if (!is_string($token) || !hash_equals(allstat_csrf_token(), $token)) {
    allstat_passkey_json_error(t('Neplatný bezpečnostní token. Obnovte stránku a zkuste to znovu.'), 403);
}

$rp = allstat_passkey_rp();
if ($rp === null) {
    allstat_passkey_json_error(t('Passkey jde použít jen na adrese s doménovým jménem přes HTTPS.'));
}

$action = (string) ($_POST['action'] ?? '');
$loginFailed = t('Přihlášení passkey se nepodařilo. Zkuste to znovu, nebo se přihlaste heslem.');
$throttled = t('Příliš mnoho pokusů. Zkuste to znovu za 15 minut.');

if ($action === 'login_options' || $action === 'login_verify') {
    if (allstat_login_is_throttled($pdo, allstat_request_ip())) {
        allstat_passkey_json_error($throttled, 429);
    }

    if ($action === 'login_options') {
        [$options, $state] = allstat_passkey_login_options($rp);
        $_SESSION['passkey_login'] = $state;
        allstat_passkey_json(['ok' => true, 'publicKey' => $options]);
    }

    // Výzva platí jednou: ze session zmizí před ověřením, ať dopadne jakkoli.
    $state = $_SESSION['passkey_login'] ?? null;
    unset($_SESSION['passkey_login']);

    $result = allstat_passkey_login_verify($pdo, $state, allstat_passkey_input());
    if (!$result['ok']) {
        allstat_passkey_record_failure($pdo, $result);
        allstat_passkey_json_error($loginFailed);
    }

    $next = (string) ($_POST['next'] ?? '');
    if (!allstat_is_local_next($config, $next)) {
        $next = allstat_url($config, '');
    }

    $requiresTotp = allstat_passkey_complete_login($pdo, $result['user'], (int) $result['passkey_id']);
    allstat_passkey_json(['ok' => true, 'redirect' => $requiresTotp ? allstat_url($config, 'admin/login-2fa.php') . '?next=' . urlencode($next) : $next]);
}

if ($action === 'register_options' || $action === 'register_verify') {
    // Jen plně přihlášený účet (i s 2FA) a jen s vlastním 2FA: passkey pak smí přihlásit bez kódu z aplikace.
    $user = allstat_is_authenticated($pdo) ? allstat_current_user($pdo) : null;
    if (!$user) {
        allstat_passkey_json_error(t('Přihlaste se prosím znovu.'), 401);
    }
    $userId = (int) $user['id'];
    if (!allstat_user_has_totp($user)) {
        allstat_passkey_json_error(t('Passkey jde přidat jen k účtu se zapnutým 2FA.'), 403);
    }

    if ($action === 'register_options') {
        allstat_auth_update(['passkey_register' => null]);
        if (allstat_passkey_count($pdo, $userId) >= ALLSTAT_PASSKEY_MAX_PER_USER) {
            allstat_passkey_json_error(t('Účet už má nejvíc {count} passkeys. Některý smažte a zkuste to znovu.', ['count' => ALLSTAT_PASSKEY_MAX_PER_USER]), 409);
        }

        // Heslo i kód z aplikace: převzatá session nesmí stačit na trvalý přístup přes vlastní passkey.
        $error = allstat_confirm_password($pdo, $user, $_POST['password'] ?? null, 'passkey_add')
            ?? allstat_confirm_totp($pdo, $config, $user, $_POST['totp_code'] ?? null, 'passkey_add');
        if ($error !== null) {
            allstat_passkey_json_error($error);
        }

        [$options, $state] = allstat_passkey_registration_options($pdo, $config, $user, $rp, allstat_passkey_normalize_name($_POST['name'] ?? ''));
        allstat_auth_update(['passkey_register' => $state]);
        allstat_passkey_json(['ok' => true, 'publicKey' => $options]);
    }

    $state = allstat_auth_state()['passkey_register'] ?? null;
    allstat_auth_update(['passkey_register' => null]);

    $result = allstat_passkey_register_verify($pdo, $config, $userId, $state, allstat_passkey_input());
    if (!$result['ok']) {
        allstat_audit($pdo, $userId, $userId, 'passkey_add_failed', (string) ($result['reason'] ?? 'unknown'));
        allstat_passkey_json_error($result['message']);
    }

    // Stejný tvar jako allstat_flash() z admin/_layout.php, který tenhle soubor nenačítá.
    $_SESSION['flashes'][] = ['type' => 'ok', 'message' => $result['message']];
    allstat_passkey_json(['ok' => true, 'redirect' => allstat_url($config, 'admin/setup-2fa.php') . '#passkeys']);
}

allstat_passkey_json_error(t('Neplatný požadavek.'));
