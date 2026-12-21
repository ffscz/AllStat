<?php

/**
 * Autorizační endpoint OAuth 2.1 pro AllStat MCP ({A}/oauth/authorize.php): přihlášení + stránka souhlasu.
 *
 * GET  = ověření požadavku aplikace (Claude, ChatGPT, Claude Code ...), přihlášení přes session AllStatu (vč. 2FA,
 *        návrat na tuto adresu přes next=) a stránka souhlasu. Souhlas smí udělit jen aktivní administrátor. Když
 *        poslední přihlášení heslem v session (nebo potvrzení hesla na této stránce) je starší než 10 minut, stránka žádá
 *        i heslo k AllStatu. Povolení vyžaduje čerstvý kód z autentizační aplikace (allstat_confirm_totp); místo něj
 *        jednou poslouží kód z přihlášení, které proběhlo nejvýš před 5 minutami (stejný kód podruhé platit nesmí).
 * POST = rozhodnutí (Povolit / Zamítnout): CSRF, podepsané pole `req` (10 minut, vázané na uživatele a jednorázové
 *        v rámci session), případně ověření hesla (pokus se rezervuje před ověřením: 5 za 15 minut na uživatele a
 *        adresu, 10 za hodinu na uživatele ze všech adres), znovu ověření klienta a návratové adresy, pak 303 zpět do
 *        aplikace (code + state + iss).
 *
 * Na návratovou adresu se nikdy nepřesměrovává, dokud není klient rozpoznán a adresa ověřena; předtím se zobrazí
 * jen česká chybová stránka. Neznámé a opakované parametry (např. ba_param od ChatGPT) i `prompt` se ignorují.
 * Neošetřená chyba skončí českou stránkou (HTTP 500) bez podrobností; podrobnosti jdou jen do error_log.
 */

ini_set('display_errors', '0');

/** Česká stránka při neočekávané chybě: bez podrobností, s HTTP 500 (rozpracovaný výstup se zahodí). */
function allstat_mcp_authz_crash_page(): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }

    // Překlady jdou i po pádu před načtením helpers.php (jádro i18n nemá závislosti).
    if (!function_exists('t') && is_file(__DIR__ . '/../lib/i18n.php')) {
        require_once __DIR__ . '/../lib/i18n.php';
    }
    $translate = function_exists('t');
    $message = $translate ? t('Při zpracování žádosti došlo k chybě. Zkuste připojení zopakovat, případně kontaktujte správce AllStatu.') : 'Při zpracování žádosti došlo k chybě. Zkuste připojení zopakovat, případně kontaktujte správce AllStatu.';
    $heading = $translate ? t('Něco se nepovedlo') : 'Něco se nepovedlo';

    try {
        if (isset($GLOBALS['config']) && is_array($GLOBALS['config']) && function_exists('allstat_url') && function_exists('allstat_nonce') && function_exists('h') && function_exists('allstat_stylesheets') && function_exists('allstat_icon')) {
            allstat_mcp_authz_error($GLOBALS['config'], 500, $heading, $message);
        }
    } catch (Throwable) {
        // sem se dostane jen zpráva bez stylů níže
    }

    $lang = function_exists('allstat_locale') ? allstat_locale() : 'cs';
    echo '<!doctype html><html lang="' . htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . ' | AllStat</title></head>'
        . '<body><h1>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
}

set_exception_handler(static function (Throwable $exception): void {
    error_log('allstat oauth/authorize: ' . get_class($exception) . ': ' . $exception->getMessage() . ' @ ' . basename($exception->getFile()) . ':' . $exception->getLine());
    allstat_mcp_authz_crash_page();
});

register_shutdown_function(static function (): void {
    $error = error_get_last();

    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('allstat oauth/authorize fatal: ' . $error['message'] . ' @ ' . basename($error['file']) . ':' . $error['line']);
        allstat_mcp_authz_crash_page();
    }
});

$config = require __DIR__ . '/../config.php';
date_default_timezone_set($config['app']['timezone']);

require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../lib/mcp-oauth.php';

allstat_session_start($config); // session + výchozí CSP a bezpečnostní hlavičky
header('Cache-Control: no-store');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');

/** Samostatná stránka ve stylu přihlášení (karta uprostřed), tělo je už escapované HTML. */
function allstat_mcp_authz_page(array $config, int $status, string $title, string $bodyHtml): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    $nonce = allstat_nonce();
    ?><!doctype html>
<html lang="<?= h(allstat_locale()) ?>" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title><?= h($title) ?> | AllStat</title>
    <script nonce="<?= h($nonce) ?>">document.documentElement.dataset.theme = localStorage.getItem('allstat-theme') || 'light';</script>
    <?= allstat_stylesheets($config) ?>
</head>
<body>
    <main class="auth">
        <section class="card auth-card">
            <a class="logo" href="<?= h(allstat_url($config, '')) ?>" aria-label="AllStat">
                <svg class="logo-mark" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="13" width="4.5" height="8" rx="1.5" fill="currentColor" opacity=".45"/><rect x="9.75" y="7" width="4.5" height="14" rx="1.5" fill="currentColor" opacity=".7"/><rect x="16.5" y="3" width="4.5" height="18" rx="1.5" fill="currentColor"/></svg>
                <span class="logo-name">AllStat</span>
            </a>
            <?= $bodyHtml ?>
        </section>
    </main>
    <script src="<?= h(allstat_asset_url($config, 'assets/js/otp.js')) ?>" nonce="<?= h($nonce) ?>"></script>
</body>
</html>
<?php
    exit;
}

/**
 * Povolit připojení AI smí jen administrátor s dvoufaktorovým ověřením: data všech webů jdou ven z AllStatu,
 * proto samotné heslo nestačí. Stránka odkáže na nastavení 2FA; připojení se pak zopakuje v aplikaci.
 */
function allstat_mcp_authz_totp_required_page(array $config): never
{
    $heading = t('Nejdřív nastavte dvoufaktorové ověření');
    allstat_mcp_authz_page(
        $config,
        403,
        $heading,
        '<div class="auth-head"><h1 class="h1">' . h($heading) . '</h1>'
        . '<p class="auth-desc">' . h(t('Připojení AI dostane přístup k datům všech webů, proto ho může povolit jen administrátor s dvoufaktorovým ověřením.')) . '</p></div>'
        . '<div class="callout tone-warn" role="alert">' . allstat_icon('info', 'icon-sm') . '<span>' . h(t('Nastavte si dvoufaktorové ověření a pak připojení v aplikaci zopakujte.')) . '</span></div>'
        . '<a class="btn btn-primary" href="' . h(allstat_url($config, 'admin/setup-2fa.php')) . '">' . h(t('Nastavit dvoufaktorové ověření')) . '</a>'
    );
}

/** Česká chybová stránka (bez jakéhokoli přesměrování). */
function allstat_mcp_authz_error(array $config, int $status, string $heading, string $message): never
{
    allstat_mcp_authz_page(
        $config,
        $status,
        $heading,
        '<div class="auth-head"><h1 class="h1">' . h($heading) . '</h1>'
        . '<p class="auth-desc">' . h(t('Vraťte se do aplikace a připojení zkuste zopakovat.')) . '</p></div>'
        . '<div class="callout tone-down" role="alert">' . allstat_icon('info', 'icon-sm') . '<span>' . h($message) . '</span></div>'
    );
}

/** Přesměrování zpět do aplikace; adresa je složená z ověřené redirect_uri a zakódovaných parametrů. */
function allstat_mcp_authz_redirect(string $url, int $status): never
{
    header('Location: ' . $url, true, $status);
    exit;
}

/**
 * Chrome uplatňuje form-action i na přesměrování po odeslání formuláře, proto se na této stránce (a jen na ní) do
 * CSP přidá původ ověřené návratové adresy. Ostatní direktivy zůstávají tak, jak je poslala session. Původ se skládá
 * jen z přísně ověřeného hosta (allstat_mcp_oauth_origin_of); při jakékoli pochybnosti vrací false a stránka se nezobrazí.
 */
function allstat_mcp_authz_allow_form_target(string $redirectUri): bool
{
    $origin = allstat_mcp_oauth_origin_of($redirectUri);
    if ($origin === '' || headers_sent()) {
        return false;
    }

    $csp = '';
    foreach (headers_list() as $line) {
        if (stripos($line, 'Content-Security-Policy:') === 0) {
            $csp = trim(substr($line, strlen('Content-Security-Policy:')));
        }
    }

    if ($csp === '') {
        $nonce = allstat_nonce();
        $csp = "default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; "
            . "connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
    }

    $csp = (string) preg_replace('~form-action\s+[^;]*~i', "form-action 'self' " . $origin, $csp, 1, $replaced);
    if ($replaced === 0) {
        $csp .= "; form-action 'self' " . $origin;
    }

    header('Content-Security-Policy: ' . $csp);

    return true;
}

/**
 * Čas posledního ověření heslem v této session: přihlášení heslem (user_authed_at, nastavuje se jen v
 * allstat_attempt_login() hned po ověření hesla a v allstat_confirm_password() po potvrzení heslem) nebo potvrzení hesla na této stránce. Záměrně se NEPOČÍTÁ
 * totp_action_verified_at: nastavuje ho i zapnutí 2FA (admin/setup-2fa.php), které heslo nevyžaduje, takže by
 * ukradená session mohla souhlas potvrdit bez znalosti hesla.
 */
function allstat_mcp_authz_last_auth(): int
{
    $state = allstat_auth_state();

    return min(time(), max((int) ($state['user_authed_at'] ?? 0), (int) ($state['mcp_pw_confirmed_at'] ?? 0)));
}

/** Souhlas vyžaduje potvrzení heslem, když poslední ověření heslem je starší než 10 minut. */
function allstat_mcp_authz_needs_password(): bool
{
    return time() - allstat_mcp_authz_last_auth() > 600;
}

/**
 * Ověří heslo zadané na stránce souhlasu (pravidla a limity viz allstat_mcp_oauth_consent_confirm_password()). Vrací
 * null při shodě, jinak [zpráva, HTTP stav]; při shodě si session zapamatuje čas potvrzení. Nikdy se nepřesměrovává
 * do aplikace.
 *
 * @return array{0: string, 1: int}|null
 */
function allstat_mcp_authz_confirm_password(PDO $pdo, array $user, mixed $password, array $request): ?array
{
    $failure = allstat_mcp_oauth_consent_confirm_password($pdo, $user, $password, allstat_mcp_oauth_uri_host_only($request['redirect_uri']));

    if ($failure === null) {
        allstat_auth_update(['mcp_pw_confirmed_at' => time()]);
    }

    return $failure;
}

/**
 * Bylo přihlášení kódem z aplikace (ne záložním kódem), které vyvolal souhlas (login-2fa.php s next na tuto stránku),
 * nejvýš před 5 minutami a ještě se nepoužilo? Uživatel by jinak musel čekat na další kód, protože stejný platí jen jednou.
 */
function allstat_mcp_authz_login_totp_fresh(): bool
{
    $at = (int) (allstat_auth_state()['totp_login_at'] ?? 0);

    return $at > 0 && $at <= time() && time() - $at <= 300;
}

/** Stránka souhlasu (administrátor) nebo upozornění pro běžného uživatele. */
function allstat_mcp_authz_consent_page(array $config, array $client, array $request, array $user, string $token, bool $isAdmin, bool $needsPassword = false, ?string $error = null, int $status = 200): never
{
    $redirectLabel = allstat_mcp_oauth_uri_host_label($request['redirect_uri']);
    $appName = $client['client_name'] !== '' ? $client['client_name'] : $redirectLabel;
    $identityHost = $client['type'] === 'cimd' ? allstat_mcp_oauth_uri_host_label($client['client_id']) : '';
    $needsCode = !allstat_mcp_authz_login_totp_fresh();

    ob_start();

    if ($isAdmin) {
        ?>
            <div class="auth-head">
                <h1 class="h1"><?= h(t('Povolit přístup k AllStatu?')) ?></h1>
                <p class="auth-desc"><?= t('Aplikace <strong>{app}</strong> chce číst data z AllStatu.', ['app' => h($appName)]) ?></p>
                <p class="auth-desc"><?= t('Po povolení se vrátíte na: <strong>{host}</strong>', ['host' => h($redirectLabel)]) ?></p>
                <?php if ($identityHost !== ''): ?>
                    <p class="auth-desc"><?= t('Identita aplikace ověřena z: <strong>{host}</strong>', ['host' => h($identityHost)]) ?></p>
                <?php endif; ?>
            </div>
            <?php if ($error !== null): ?>
                <div class="callout tone-down" role="alert"><?= allstat_icon('info', 'icon-sm') ?><span><?= h($error) ?></span></div>
            <?php endif; ?>
            <?php if ($identityHost === ''): ?>
                <div class="callout tone-warn"><?= allstat_icon('info', 'icon-sm') ?><span><?= h(t('Název aplikace si zvolila sama aplikace a nelze ho ověřit. Rozhodující je adresa, na kterou se po povolení vrátíte.')) ?></span></div>
            <?php endif; ?>
            <p class="auth-desc"><?= h(t('Bude moci číst metriky, reporty a přehledy všech webů v AllStatu. Nemůže nic měnit ani mazat.')) ?></p>
            <p class="auth-desc"><strong><?= h(t('Povolte jen tehdy, když jste připojení právě sami spustili v Claude, ChatGPT nebo jiné aplikaci.')) ?></strong></p>
            <p class="field-help"><?= t('Přihlášen(a) jako {email}', ['email' => h($user['email'])]) ?></p>
            <form method="post" class="auth-form"<?= $needsCode ? '' : ' data-submit-once' ?>>
                <?= allstat_csrf_field() ?>
                <input type="hidden" name="req" value="<?= h($token) ?>">
                <?php if ($needsPassword): ?>
                    <label class="field"><span class="field-label"><?= h(t('Pro potvrzení zadejte své heslo k AllStatu')) ?></span><input class="input" type="password" name="password" autocomplete="current-password" required></label>
                <?php endif; ?>
                <?php // Bez automatického odeslání: formulář má dvě tlačítka a odeslání bez tlačítka by znamenalo zamítnutí. ?>
                <?php if ($needsCode): ?>
                    <label class="field"><span class="field-label"><?= h(t('Kód z aplikace')) ?></span><input class="input input-code" type="text" name="totp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code" spellcheck="false" data-otp></label>
                <?php endif; ?>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit" name="decision" value="allow"><?= h(t('Povolit')) ?></button>
                    <button class="btn btn-secondary" type="submit" name="decision" value="deny" formnovalidate><?= h(t('Zamítnout')) ?></button>
                </div>
            </form>
            <p class="field-help"><?= h(t('Přístup můžete kdykoli zrušit v Administrace → AI konektory.')) ?></p>
        <?php
    } else {
        ?>
            <div class="auth-head">
                <h1 class="h1"><?= h(t('Povolit přístup k AllStatu?')) ?></h1>
            </div>
            <div class="callout tone-down" role="alert"><?= allstat_icon('info', 'icon-sm') ?><span><?= h(t('Připojení AI konektoru může povolit jen administrátor AllStatu.')) ?></span></div>
            <p class="field-help"><?= t('Přihlášen(a) jako {email}', ['email' => h($user['email'])]) ?></p>
            <form method="post" class="auth-form">
                <?= allstat_csrf_field() ?>
                <input type="hidden" name="req" value="<?= h($token) ?>">
                <div class="form-actions">
                    <button class="btn btn-secondary" type="submit" name="decision" value="deny"><?= h(t('Zpět do aplikace')) ?></button>
                </div>
            </form>
        <?php
    }

    allstat_mcp_authz_page($config, $status, t('Povolit přístup k AllStatu'), (string) ob_get_clean());
}

// ---------------------------------------------------------------------------------------------------------------

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    allstat_mcp_authz_error($config, 405, t('Metoda není povolená'), t('Tuto stránku lze otevřít jen z aplikace, která se chce připojit.'));
}

$pdo = allstat_db($config);
if (!$pdo || !allstat_tables_ready($pdo)) {
    allstat_mcp_authz_error($config, 503, t('AllStat není připravený'), t('Databáze AllStatu teď není dostupná. Zkuste to za chvíli.'));
}

allstat_migrate($pdo);

if (!allstat_mcp_is_enabled($pdo)) {
    allstat_mcp_authz_error($config, 404, t('Připojení AI je vypnuté'), t('Připojení AI konektorů je v AllStatu vypnuté. Požádejte administrátora, aby ho zapnul v Administrace → AI konektory.'));
}

// Limit hned na začátku: chrání i stahování popisu klienta (CIMD) před zneužitím.
if (!allstat_mcp_rate_hit($pdo, 'authorize:' . allstat_mcp_client_ip(), 30, 60)) {
    allstat_mcp_authz_error($config, 429, t('Příliš mnoho požadavků'), t('Z této adresy přišlo příliš mnoho požadavků na připojení. Zkuste to za minutu.'));
}

// ---------------------------------------------------------------------------------------------------------------
// POST: rozhodnutí na stránce souhlasu
// ---------------------------------------------------------------------------------------------------------------

if ($method === 'POST') {
    allstat_csrf_check();
    $user = allstat_require_user($pdo, $config);

    $token = is_string($_POST['req'] ?? null) ? (string) $_POST['req'] : '';
    $payload = allstat_mcp_oauth_consent_token_verify($config, $token);

    if ($payload === null || $payload['uid'] !== (int) $user['id']) {
        allstat_mcp_authz_error($config, 400, t('Požadavek vypršel'), t('Žádost o připojení vypršela nebo není platná. Vraťte se do aplikace a připojení zopakujte.'));
    }

    $fingerprint = hash('sha256', $token);
    $done = is_array($_SESSION['mcp_consent_done'] ?? null) ? $_SESSION['mcp_consent_done'] : [];
    if (isset($done[$fingerprint])) {
        allstat_mcp_authz_error($config, 400, t('Požadavek už byl vyřízen'), t('Tato žádost o připojení už byla vyřízena. Vraťte se do aplikace, případně připojení zopakujte.'));
    }

    // Znovu ověřit klienta, návratovou adresu a PKCE stejnou cestou jako u GET.
    $request = $payload['request'];
    $check = allstat_mcp_oauth_authorize_validate($pdo, [
        'client_id' => $request['client_id'],
        'redirect_uri' => $request['redirect_uri'],
        'response_type' => 'code',
        'code_challenge' => $request['code_challenge'],
        'code_challenge_method' => 'S256',
        'state' => $request['state'],
        'scope' => $request['scope'],
        'resource' => $request['resource'],
    ]);

    if (!$check['ok']) {
        if ($check['type'] === 'page') {
            allstat_mcp_authz_error($config, (int) $check['status'], t('Nelze pokračovat'), (string) $check['message']);
        }

        allstat_mcp_authz_redirect(allstat_mcp_oauth_redirect_url($pdo, $check['redirect_uri'], [
            'error' => $check['error'],
            'error_description' => $check['description'],
            'state' => $check['state'],
        ]), 303);
    }

    $client = $check['client'];
    $request = $check['request'];

    $name = mb_substr($client['client_name'] !== '' ? $client['client_name'] : allstat_mcp_oauth_uri_host_label($request['redirect_uri']), 0, 120);
    $host = allstat_mcp_oauth_uri_host_only($request['redirect_uri']);
    // Role a aktivní účet; 2FA se kontroluje zvlášť (stránka „zapněte 2FA“), active_admin by bez 2FA vrátil null.
    $isAdmin = ($user['role'] ?? '') === 'admin' && (int) ($user['is_active'] ?? 0) === 1;
    $decision = $_POST['decision'] ?? '';

    // Bez platné volby se nic nerozhodlo: nezamítat za uživatele, ale ukázat stránku souhlasu znovu.
    if ($decision !== 'allow' && $decision !== 'deny') {
        if ($isAdmin && !allstat_user_has_totp($user)) {
            allstat_mcp_authz_totp_required_page($config);
        }

        if (!allstat_mcp_authz_allow_form_target($request['redirect_uri'])) {
            allstat_mcp_authz_error($config, 400, t('Nelze pokračovat'), t('Návratová adresa aplikace není povolená.'));
        }

        allstat_mcp_authz_consent_page($config, $client, $request, $user, allstat_mcp_oauth_consent_token($config, $request, (int) $user['id']), $isAdmin, $isAdmin && allstat_mcp_authz_needs_password(), t('Volba se neodeslala, přístup zatím nebyl povolen ani zamítnut. Zkuste to znovu.'));
    }

    $allow = $decision === 'allow' && $isAdmin;

    if ($allow && !allstat_user_has_totp($user)) {
        allstat_mcp_authz_totp_required_page($config);
    }

    // Krok navíc: po delší době od přihlášení se před vydáním kódu ověří heslo. Chyba znamená znovu stránku souhlasu
    // (nikdy přesměrování do aplikace) a požadavek se za vyřízený nepovažuje.
    if ($allow && allstat_mcp_authz_needs_password()) {
        // Hodnota, která není řetězec (např. password[]=x), se bere jako nezadané heslo (bez varování PHP).
        $failure = allstat_mcp_authz_confirm_password($pdo, $user, is_string($_POST['password'] ?? null) ? $_POST['password'] : '', $request);

        if ($failure !== null) {
            if (!allstat_mcp_authz_allow_form_target($request['redirect_uri'])) {
                allstat_mcp_authz_error($config, 400, t('Nelze pokračovat'), t('Návratová adresa aplikace není povolená.'));
            }

            allstat_mcp_authz_consent_page($config, $client, $request, $user, allstat_mcp_oauth_consent_token($config, $request, (int) $user['id']), true, true, $failure[0], $failure[1]);
        }
    }

    // Čerstvý kód z aplikace: převzatá session se znalostí hesla nesmí stačit na připojení, které běží až 180 dní.
    // Jen kód z aplikace, záložní kódy jsou pro přihlášení bez telefonu. Heslo se ověřilo dřív, takže chybné heslo
    // okno kódu nespotřebuje. Výjimka: kód z přihlášení vyvolaného tímto připojením poslouží nejvýš 5 minut a pro
    // jeden souhlas (admin/login-2fa.php); převzatá session v tom okně kód nepotřebuje, je to vědomý kompromis.
    if ($allow && allstat_mcp_authz_login_totp_fresh()) {
        allstat_auth_update(['totp_login_at' => 0]);
    } elseif ($allow) {
        $codeError = allstat_confirm_totp($pdo, $config, $user, $_POST['totp_code'] ?? null, 'mcp_consent');

        if ($codeError !== null) {
            if (!allstat_mcp_authz_allow_form_target($request['redirect_uri'])) {
                allstat_mcp_authz_error($config, 400, t('Nelze pokračovat'), t('Návratová adresa aplikace není povolená.'));
            }

            allstat_mcp_authz_consent_page($config, $client, $request, $user, allstat_mcp_oauth_consent_token($config, $request, (int) $user['id']), true, allstat_mcp_authz_needs_password(), $codeError);
        }
    }

    $done[$fingerprint] = time();
    $_SESSION['mcp_consent_done'] = array_slice($done, -20, null, true);

    if ($allow) {
        allstat_mcp_authz_redirect(allstat_mcp_oauth_consent_allow($pdo, $user, $client, $request), 303);
    }

    allstat_audit($pdo, (int) $user['id'], null, 'mcp_consent_denied', 'client=' . $name . ' host=' . $host);
    allstat_mcp_authz_redirect(allstat_mcp_oauth_consent_deny_url($pdo, $request), 303);
}

// ---------------------------------------------------------------------------------------------------------------
// GET: ověření požadavku, přihlášení, stránka souhlasu
// ---------------------------------------------------------------------------------------------------------------

$check = allstat_mcp_oauth_authorize_validate($pdo, $_GET);

if (!$check['ok']) {
    if ($check['type'] === 'page') {
        allstat_mcp_authz_error($config, (int) $check['status'], t('Nelze pokračovat'), (string) $check['message']);
    }

    allstat_mcp_authz_redirect(allstat_mcp_oauth_redirect_url($pdo, $check['redirect_uri'], [
        'error' => $check['error'],
        'error_description' => $check['description'],
        'state' => $check['state'],
    ]), 302);
}

$client = $check['client'];
$request = $check['request'];

// Formulář odesílá zpět na tuto stránku a prohlížeč pak následuje přesměrování do aplikace.
if (!allstat_mcp_authz_allow_form_target($request['redirect_uri'])) {
    allstat_mcp_authz_error($config, 400, t('Nelze pokračovat'), t('Návratová adresa aplikace není povolená.'));
}

// Rozpracované přihlášení (heslo ověřeno, 2FA ne): allstat_require_user by ztratilo next=, proto ho předáme sami.
$sessionUser = allstat_current_user($pdo);
if ($sessionUser && allstat_user_has_totp($sessionUser) && empty(allstat_auth_state()['totp_verified'])) {
    allstat_redirect($config, 'admin/login-2fa.php?next=' . urlencode((string) ($_SERVER['REQUEST_URI'] ?? '')));
}

$user = allstat_require_user($pdo, $config);
$isAdmin = ($user['role'] ?? '') === 'admin';

if ($isAdmin && !allstat_user_has_totp($user)) {
    allstat_mcp_authz_totp_required_page($config);
}

allstat_mcp_authz_consent_page(
    $config,
    $client,
    $request,
    $user,
    allstat_mcp_oauth_consent_token($config, $request, (int) $user['id']),
    $isAdmin,
    $isAdmin && allstat_mcp_authz_needs_password()
);
