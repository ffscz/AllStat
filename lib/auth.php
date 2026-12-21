<?php

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/backup-codes.php';

/** Kolik chybných 2FA kódů smí účet zadat za 15 minut, než se ověření zablokuje. */
const ALLSTAT_TOTP_MAX_FAILURES = 5;

/** Nejdelší život přihlášení od zadání hesla nebo passkey (s); pak se přihlašuje znovu, i když je uživatel aktivní. */
const ALLSTAT_SESSION_MAX_AGE = 43200;

function allstat_session_start(array $config): void
{
    // Před kontrolou session: při session.auto_start=1 je session aktivní hned a funkce by skončila dřív.
    allstat_reject_path_info();
    allstat_auth_key($config);

    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $security = $config['security'] ?? [];
    $timeout = (int) ($security['idle_timeout'] ?? 3600);

    // Session GC musí mít stejné okno jako idle_timeout. Bez toho platí default gc_maxlifetime
    // (1440 s = 24 min) a PHP smaže session soubor dřív, než vyprší idle_timeout → uživatel je
    // odhlášen předčasně bez ohledu na nastavení výše. Musí se nastavit PŘED session_start().
    ini_set('session.gc_maxlifetime', (string) $timeout);
    // Neznámé id session z cookie PHP nepřijme a vytvoří nové (ochrana proti podstrčení session).
    ini_set('session.use_strict_mode', '1');
    session_name((string) ($security['session_name'] ?? 'allstat_admin_sid'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => (string) ($config['app']['base_path'] ?? '/allstat'),
        'secure' => allstat_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (!empty($_SESSION['user_last_seen']) && time() - (int) $_SESSION['user_last_seen'] > $timeout) {
        allstat_logout(false);
    }

    $_SESSION['user_last_seen'] = time();

    allstat_send_security_headers();
}

/**
 * Klíč v session, pod kterým má stav přihlášení jen tahle instalace. Na sdíleném hostingu ukládají session do téže
 * složky i jiné aplikace a další instalace AllStatu, takže jejich session jde předložit pod cookie AllStatu. Číslo
 * účtu přitom platí jen v databázi, ze které pochází, proto je klíč odvozený z ní. Nastavuje ho allstat_session_start();
 * bez něj (null) není nikdo přihlášený.
 */
function allstat_auth_key(?array $config = null): ?string
{
    static $key = null;

    if ($config !== null) {
        $db = $config['db'] ?? [];
        $key = 'allstat_auth_' . substr(hash('sha256', implode('|', [$db['host'] ?? '', $db['port'] ?? '', $db['database'] ?? ''])), 0, 16);
    }

    return $key;
}

/**
 * Stav přihlášení v této session: user_id, session_epoch, session_started_at, user_authed_at, totp_verified,
 * totp_action_verified_at, totp_login_at, mcp_pw_confirmed_at a passkey_register (výzva vydaná po ověření hesla a
 * kódu). Prázdné pole = nepřihlášeno. Nic z toho nečíst ani neukládat přímo do $_SESSION, stejné názvy používají
 * i jiné aplikace.
 */
function allstat_auth_state(): array
{
    $key = allstat_auth_key();
    $state = $key !== null ? ($_SESSION[$key] ?? null) : null;

    return is_array($state) ? $state : [];
}

function allstat_auth_update(array $values): void
{
    $key = allstat_auth_key() ?? throw new LogicException('Stav přihlášení jde uložit až po allstat_session_start().');
    $_SESSION[$key] = $values + allstat_auth_state();
}

/**
 * Nové id session se stejným obsahem. Staré id zůstane do úklidu PHP známé, ale bez přihlášení: kdyby zmizelo, dostal by
 * souběžný požadavek se starou cookie (druhá záložka, ikona webu) novou prázdnou session a její cookie by přihlášení
 * v prohlížeči přepsala.
 */
function allstat_session_rotate(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $data = $_SESSION;
    $_SESSION = ['user_last_seen' => time()];
    session_regenerate_id(false);
    $_SESSION = $data;
}

/**
 * Nové přihlášení: nové id a prázdná session. Nezůstane nic po dřívějším účtu na stejném prohlížeči, po starší verzi ani
 * po tom, kdo by session podstrčil (třeba rozdělané nastavení 2FA se známým tajemstvím). Přežijí jen zprávy: po
 * aktualizaci se může přihlášení vyžádat znovu a její výsledek se má ukázat.
 */
function allstat_auth_reset(): void
{
    allstat_session_rotate();
    $_SESSION = ['user_last_seen' => time()] + array_intersect_key($_SESSION, ['flashes' => true]);
}

/**
 * Adresy s cestou za skriptem (PATH_INFO, např. /admin/users.php/admin/login-2fa.php) aplikace nepoužívá.
 * Server by pod nimi spustil users.php a URL by přitom vypadala jako jiná stránka, proto je rovnou odmítneme.
 */
function allstat_reject_path_info(): void
{
    $path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));

    if (preg_match('~\.php/~i', $path) === 1) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit(t('Stránka neexistuje.'));
    }
}

/**
 * Per-request CSP nonce – použije se v každém inline <script nonce="…"> tagu, aby přísné CSP
 * (script-src 'self' 'nonce-…', BEZ 'unsafe-inline') povolilo naše inline skripty a přitom blokovalo XSS.
 */
function allstat_nonce(): string
{
    static $nonce = null;

    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(16));
    }

    return $nonce;
}

/**
 * Bezpečnostní hlavičky vč. přísného Content-Security-Policy. Skripty jen z vlastního originu
 * (self-hostované knihovny v assets/vendor) + nonce pro inline; styly self+inline (dynamické šířky
 * pruhů apod. – nízké riziko); žádné externí CDN. Voláno z allstat_session_start (před výstupem).
 */
function allstat_send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    $nonce = allstat_nonce();
    $csp = implode('; ', [
        "default-src 'self'",
        "script-src 'self' 'nonce-{$nonce}'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data:",
        "font-src 'self'",
        "connect-src 'self'",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
        "frame-ancestors 'none'",
    ]);

    header('Content-Security-Policy: ' . $csp);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');

    // HSTS jen přes HTTPS a zatím s krátkou platností (1 den): při chybě certifikátu se web dá rychle vrátit na HTTP.
    if (allstat_is_https()) {
        header('Strict-Transport-Security: max-age=86400');
    }
}

/**
 * Povolí formulářům na této stránce skončit u přihlášení poskytovatele (Google, Facebook). Chrome i Safari
 * uplatňují form-action i na přesměrování po odeslání formuláře, takže bez toho tlačítko, které vede na
 * přihlášení, nic neudělá. Volat před výstupem stránky, jen s pevnými původy https://host.
 */
function allstat_csp_allow_form_targets(array $origins): void
{
    if (headers_sent()) {
        error_log('AllStat: CSP form-action se nepodařilo rozšířit, hlavičky už byly odeslány (' . ($_SERVER['SCRIPT_NAME'] ?? '?') . ')');

        return;
    }

    $allowed = array_values(array_filter($origins, static fn($o): bool => is_string($o) && preg_match('~^https://[a-z0-9.-]+$~', $o) === 1));
    if ($allowed === []) {
        return;
    }

    $csp = '';
    foreach (headers_list() as $line) {
        if (stripos($line, 'Content-Security-Policy:') === 0) {
            $csp = trim(substr($line, strlen('Content-Security-Policy:')));
        }
    }
    if ($csp === '') {
        return;
    }

    $csp = (string) preg_replace('~form-action\s+[^;]*~i', "form-action 'self' " . implode(' ', $allowed), $csp, 1);
    header('Content-Security-Policy: ' . $csp);
}

function allstat_base_path(array $config): string
{
    return rtrim((string) ($config['app']['base_path'] ?? '/allstat'), '/');
}

function allstat_url(array $config, string $path = ''): string
{
    return allstat_base_path($config) . '/' . ltrim($path, '/');
}

/**
 * Návratová adresa po přihlášení smí vést jen dovnitř AllStatu: cesta pod base path, ne „//host“, bez zpětného
 * lomítka, mezer a řídicích znaků (prohlížeč tabulátor i konec řádku z adresy vypustí, „/\t/host“ by tak vedlo ven).
 * Při instalaci v kořeni webu je base path prázdná, proto se porovnává s „base/“.
 */
function allstat_is_local_next(array $config, string $next): bool
{
    return str_starts_with($next, allstat_base_path($config) . '/')
        && !str_starts_with($next, '//')
        && preg_match('~[\x00-\x20\x7f\\\\]~', $next) !== 1;
}

function allstat_redirect(array $config, string $path): never
{
    header('Location: ' . allstat_url($config, $path));
    exit;
}

function allstat_user_count(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM allstat_users')->fetchColumn();
}

function allstat_current_user(PDO $pdo): ?array
{
    $userId = allstat_auth_state()['user_id'] ?? null;

    if (!$userId) {
        return null;
    }

    $user = allstat_fetch_one($pdo, 'SELECT * FROM allstat_users WHERE id = ? AND is_active = 1', [(int) $userId]);

    if (!$user) {
        allstat_logout(false);
        return null;
    }

    if (!allstat_session_epoch_ok($user)) {
        allstat_logout(false);
        return null;
    }

    $user['id'] = (int) $user['id'];
    $user['is_active'] = (int) $user['is_active'];
    allstat_set_domain_scope(allstat_user_domain_ids($pdo, $user));
    allstat_locale_apply($pdo, $user);

    return $user;
}

/**
 * Weby, ke kterým má uživatel přístup: null = všechny (administrátor nebo účet s přístupem „Všechny weby"),
 * jinak seznam id (i prázdný). Čte se při každém requestu, takže odebrání webu platí okamžitě.
 *
 * @return list<int>|null
 */
function allstat_user_domain_ids(PDO $pdo, array $user): ?array
{
    if (($user['role'] ?? '') === 'admin' || ($user['domain_access'] ?? 'all') !== 'selected') {
        return null;
    }

    $rows = allstat_fetch_all($pdo, 'SELECT domain_id FROM allstat_user_domains WHERE user_id = ?', [(int) $user['id']]);

    return array_map(static fn (array $row): int => (int) $row['domain_id'], $rows);
}

/**
 * Omezení webů pro tento request. Nastaví ho allstat_current_user() podle přihlášeného uživatele a respektují ho
 * allstat_get_domains() i allstat_admin_domains(), takže výběr webu, zapamatovaný web i primární web pracují jen
 * s povolenými weby. null = bez omezení (administrátor, cron, MCP, veřejné sdílené odkazy a feedy).
 *
 * @param list<int>|null $ids
 */
function allstat_set_domain_scope(?array $ids): void
{
    allstat_domain_scope($ids, true);
}

/**
 * @param list<int>|null $ids jen spolu s $set
 * @return list<int>|null
 */
function allstat_domain_scope(?array $ids = null, bool $set = false): ?array
{
    static $scope = null;

    if ($set) {
        $scope = $ids === null ? null : array_values(array_unique(array_map('intval', $ids)));
    }

    return $scope;
}

function allstat_domain_in_scope(int $domainId): bool
{
    $scope = allstat_domain_scope();

    return $domainId > 0 && ($scope === null || in_array($domainId, $scope, true));
}

/**
 * Naváže session na verzi přihlašovacích údajů účtu (allstat_users.session_epoch) a začne počítat její život.
 * Volá se po přihlášení heslem a passkey.
 */
function allstat_session_bind(array $user): void
{
    allstat_auth_update(['session_epoch' => (int) ($user['session_epoch'] ?? 0), 'session_started_at' => time()]);
}

/**
 * Platí session pro tento účet? Ne, když se mezitím změnilo heslo, 2FA nebo režim passkey (vyšší session_epoch),
 * nebo když od přihlášení uběhlo víc než ALLSTAT_SESSION_MAX_AGE.
 */
function allstat_session_epoch_ok(array $user): bool
{
    $state = allstat_auth_state();

    if (!isset($state['session_epoch']) || (int) $state['session_epoch'] !== (int) ($user['session_epoch'] ?? 0)) {
        return false;
    }

    $started = (int) ($state['session_started_at'] ?? 0);

    return $started > 0 && time() - $started <= ALLSTAT_SESSION_MAX_AGE;
}

/**
 * Ukončí všechna přihlášení účtu (změna hesla, 2FA, režimu passkey, deaktivace). Když jde o vlastní účet, aktuální
 * session si novou hodnotu převezme, takže se správce sám neodhlásí.
 */
function allstat_user_bump_session_epoch(PDO $pdo, int $userId): void
{
    $pdo->prepare('UPDATE allstat_users SET session_epoch = session_epoch + 1 WHERE id = ?')->execute([$userId]);

    if ((int) (allstat_auth_state()['user_id'] ?? 0) === $userId) {
        $row = allstat_fetch_one($pdo, 'SELECT session_epoch FROM allstat_users WHERE id = ?', [$userId]);
        allstat_auth_update(['session_epoch' => (int) ($row['session_epoch'] ?? 0)]);
    }
}

function allstat_user_has_totp(array $user): bool
{
    return !empty($user['totp_secret_enc']);
}

function allstat_is_authenticated(PDO $pdo): bool
{
    $user = allstat_current_user($pdo);

    if (!$user) {
        return false;
    }

    if (allstat_user_has_totp($user) && empty(allstat_auth_state()['totp_verified'])) {
        return false;
    }

    return true;
}

/**
 * Přihlášený uživatel, jinak přesměrování na přihlášení / 2FA. Výjimku pro vynucené 2FA dostane jen stránka,
 * která to sama řekne parametrem ($totpSetupPage = admin/setup-2fa.php). Dřív se výjimka poznala podle konce
 * REQUEST_URI, a ten jde podvrhnout přes PATH_INFO (/admin/users.php/admin/setup-2fa.php spustí users.php).
 * Stránka 2FA ověření (admin/login-2fa.php) tuhle funkci nevolá, takže pro ni výjimka není potřeba.
 */
function allstat_require_user(PDO $pdo, array $config, bool $totpSetupPage = false): array
{
    if (allstat_user_count($pdo) === 0) {
        allstat_redirect($config, 'install.php');
    }

    $user = allstat_current_user($pdo);

    if (!$user) {
        $next = urlencode((string) ($_SERVER['REQUEST_URI'] ?? allstat_url($config, '')));
        allstat_redirect($config, 'admin/login.php?next=' . $next);
    }

    $enforce2fa = allstat_setting($pdo, 'security.enforce_2fa', '0') === '1';

    if (!allstat_user_has_totp($user) && $enforce2fa && !$totpSetupPage) {
        allstat_redirect($config, 'admin/setup-2fa.php');
    }

    if (allstat_user_has_totp($user) && empty(allstat_auth_state()['totp_verified'])) {
        allstat_redirect($config, 'admin/login-2fa.php');
    }

    return $user;
}

function allstat_require_admin(array $user): void
{
    if (($user['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit(t('K této stránce nemáte oprávnění.'));
    }
}

function allstat_login_is_throttled(PDO $pdo, string $ip): bool
{
    $row = allstat_fetch_one($pdo, "SELECT COUNT(*) AS attempts FROM allstat_login_attempts WHERE ip_address = ? AND was_success = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)", [$ip]);

    return (int) ($row['attempts'] ?? 0) >= 5;
}

/**
 * Měkký limit na účet: po 10 chybných heslech za 15 minut (z jakýchkoli adres) se účet dál zkouší jen z adresy,
 * ze které se do něj někdo za posledních 30 dní úspěšně přihlásil. Útok rozložený na mnoho IP se tím zastaví,
 * ale cizí účet nejde zamknout: majitel se ze své obvyklé adresy přihlásí dál.
 */
function allstat_login_account_throttled(PDO $pdo, string $email, string $ip): bool
{
    if ($email === '') {
        return false;
    }

    $row = allstat_fetch_one($pdo, 'SELECT COUNT(*) AS attempts FROM allstat_login_attempts WHERE email = ? AND was_success = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$email]);
    if ((int) ($row['attempts'] ?? 0) < 10) {
        return false;
    }

    $known = allstat_fetch_one($pdo, 'SELECT 1 AS ok FROM allstat_login_attempts WHERE email = ? AND ip_address = ? AND was_success = 1 AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT 1', [$email, $ip]);

    return !$known;
}

function allstat_record_login_attempt(PDO $pdo, string $ip, ?string $email, bool $success): void
{
    $statement = $pdo->prepare('INSERT INTO allstat_login_attempts (ip_address, email, was_success) VALUES (?, ?, ?)');
    $statement->execute([$ip, $email, $success ? 1 : 0]);

    if (random_int(1, 20) === 1) {
        $pdo->exec('DELETE FROM allstat_login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
    }
}

function allstat_login(PDO $pdo, array $config, string $email, string $password): array
{
    $email = allstat_normalize_email($email);
    $ip = allstat_request_ip();

    if (allstat_login_is_throttled($pdo, $ip) || allstat_login_account_throttled($pdo, $email, $ip)) {
        return ['ok' => false, 'message' => t('Příliš mnoho pokusů. Zkuste to znovu za 15 minut.')];
    }

    $user = allstat_fetch_one($pdo, 'SELECT * FROM allstat_users WHERE email = ? AND is_active = 1', [$email]);
    $hash = $user['password_hash'] ?? password_hash(random_bytes(16), PASSWORD_DEFAULT);
    $valid = password_verify($password, $hash);

    allstat_record_login_attempt($pdo, $ip, $email, $valid && (bool) $user);

    if (!$valid || !$user) {
        allstat_audit($pdo, null, null, 'login_failed', $email);
        return ['ok' => false, 'message' => t('E-mail nebo heslo nesedí.')];
    }

    allstat_auth_reset();
    allstat_auth_update(['user_id' => (int) $user['id'], 'user_authed_at' => time(), 'totp_verified' => empty($user['totp_secret_enc']), 'totp_action_verified_at' => 0, 'totp_login_at' => 0]);
    allstat_session_bind($user);
    // Zaznamenat poslední přihlášení už po úspěšném hesle – dřív se nastavovalo jen po 2FA, takže
    // účty bez 2FA měly v seznamu uživatelů navždy „Nikdy". U 2FA účtů to complete_totp_login přepíše.
    $pdo->prepare('UPDATE allstat_users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
    allstat_audit($pdo, (int) $user['id'], (int) $user['id'], 'login_password_ok');

    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        $statement = $pdo->prepare('UPDATE allstat_users SET password_hash = ? WHERE id = ?');
        $statement->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
    }

    return ['ok' => true, 'user' => $user, 'requires_totp' => !empty($user['totp_secret_enc'])];
}

/**
 * Zabere okno TOTP kódu, aby šel použít jen jednou: podmíněný UPDATE projde jen jednomu ze souběžných požadavků
 * a okno nikdy nevrátí zpět (pozdější požadavek se starším kódem neuvolní novější okno).
 */
function allstat_totp_claim_window(PDO $pdo, int $userId, int $window): bool
{
    $statement = $pdo->prepare('UPDATE allstat_users SET totp_last_window = ? WHERE id = ? AND (totp_last_window IS NULL OR totp_last_window < ?)');
    $statement->execute([$window, $userId, $window]);

    return $statement->rowCount() === 1;
}

/** Chybné 2FA kódy účtu za posledních 15 minut (počítají se ze záznamů login_2fa_failed v auditu). */
function allstat_totp_recent_failures(PDO $pdo, int $userId): int
{
    $row = allstat_fetch_one($pdo, "SELECT COUNT(*) AS attempts FROM allstat_user_audit_log WHERE target_user_id = ? AND action = 'login_2fa_failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)", [$userId]);

    return (int) ($row['attempts'] ?? 0);
}

/**
 * Druhý krok přihlášení kódem z aplikace, nebo ($backup = true) jednorázovým záložním kódem. Oba způsoby sdílejí
 * limit chybných pokusů a stejnou chybovou hlášku, takže z odpovědi nejde poznat, jestli účet záložní kódy má.
 */
/**
 * Zámek účtu pro ověření kódu 2FA (MySQL GET_LOCK). Kontrola počtu chyb, ověření a zápis chyby tak proběhnou
 * pro jeden účet postupně: souběžné požadavky nepřekročí ALLSTAT_TOTP_MAX_FAILURES. Vrací výsledek $callback,
 * nebo false, když se zámek do 10 s nepodařilo získat ($callback sám false nevrací).
 */
function allstat_with_totp_lock(PDO $pdo, int $userId, callable $callback): mixed
{
    $name = 'allstat_totp_' . $userId;
    $statement = $pdo->prepare('SELECT GET_LOCK(?, 10)');
    $statement->execute([$name]);
    if ((int) $statement->fetchColumn() !== 1) {
        return false;
    }

    try {
        return $callback();
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }
}

function allstat_complete_totp_login(PDO $pdo, array $config, string $code, bool $backup = false): array
{
    $user = allstat_current_user($pdo);

    if (!$user || empty($user['totp_secret_enc'])) {
        return ['ok' => false, 'message' => t('2FA ověření teď není dostupné.')];
    }

    $result = allstat_with_totp_lock($pdo, (int) $user['id'], static fn() => allstat_complete_totp_login_locked($pdo, $config, $user, $code, $backup));

    return $result === false ? ['ok' => false, 'message' => t('Ověření teď probíhá z jiného okna. Zkuste to znovu.')] : $result;
}

function allstat_complete_totp_login_locked(PDO $pdo, array $config, array $user, string $code, bool $backup): array
{
    $userId = (int) $user['id'];
    // Okno posledního kódu znovu z databáze: mohl ho mezitím zabrat souběžný požadavek.
    $user['totp_last_window'] = allstat_fetch_one($pdo, 'SELECT totp_last_window FROM allstat_users WHERE id = ?', [$userId])['totp_last_window'] ?? null;

    // Limit platí pro účet, ne pro session ani IP: nové přihlášení heslem ho nevynuluje. Po vyčerpání se
    // session odhlásí, takže další pokus znamená znovu heslo (a to hlídá allstat_login_is_throttled).
    $throttled = ['ok' => false, 'throttled' => true, 'message' => t('Příliš mnoho chybných kódů. Přihlaste se znovu za 15 minut.')];

    if (allstat_totp_recent_failures($pdo, $userId) >= ALLSTAT_TOTP_MAX_FAILURES) {
        allstat_audit($pdo, $userId, $userId, 'login_2fa_throttled');
        allstat_logout(false);
        return $throttled;
    }

    $matchedWindow = null;

    if ($backup) {
        $valid = allstat_backup_code_consume($pdo, $userId, $code);
    } else {
        $secret = allstat_decrypt_secret($user['totp_secret_enc'], $config);
        $lastWindow = isset($user['totp_last_window']) ? (int) $user['totp_last_window'] : -1;
        $valid = $secret && allstat_totp_verify($secret, $code, $lastWindow, $matchedWindow)
            && allstat_totp_claim_window($pdo, $userId, (int) $matchedWindow);
    }

    if (!$valid) {
        allstat_audit($pdo, $userId, $userId, 'login_2fa_failed', $backup ? 'backup' : null);

        if (allstat_totp_recent_failures($pdo, $userId) >= ALLSTAT_TOTP_MAX_FAILURES) {
            allstat_audit($pdo, $userId, $userId, 'login_2fa_throttled');
            allstat_logout(false);
            return $throttled;
        }

        return ['ok' => false, 'message' => t('Kód není platný nebo už byl použitý.')];
    }

    $pdo->prepare('UPDATE allstat_users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);
    allstat_session_rotate();
    // totp_login_at = čas přihlášení kódem z aplikace (ne záložním kódem): souhlas s připojením AI hned po přihlášení nežádá druhý kód.
    allstat_auth_update(['user_id' => $userId, 'totp_verified' => true, 'totp_action_verified_at' => time(), 'totp_login_at' => $backup ? 0 : time()]);
    allstat_audit($pdo, $userId, $userId, $backup ? 'login_backup_code_ok' : 'login_2fa_ok');

    return ['ok' => true, 'backup_remaining' => $backup ? allstat_backup_codes_remaining($pdo, $userId) : null];
}

/** Chybná hesla při potvrzení citlivé akce (reset 2FA, nové záložní kódy) za posledních 15 minut. */
function allstat_password_confirm_failures(PDO $pdo, int $userId): int
{
    $row = allstat_fetch_one($pdo, "SELECT COUNT(*) AS attempts FROM allstat_user_audit_log WHERE target_user_id = ? AND action = 'password_confirm_failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)", [$userId]);

    return (int) ($row['attempts'] ?? 0);
}

/**
 * Potvrzení citlivé akce heslem přihlášeného uživatele. Vrací null při shodě, jinak hlášku. Nejvýš 5 chybných
 * hesel za 15 minut na účet (stejně jako u přihlášení), pak se akce do té doby nepustí ani se správným heslem.
 */
function allstat_confirm_password(PDO $pdo, array $user, mixed $password, string $action): ?string
{
    $userId = (int) ($user['id'] ?? 0);

    if (!is_string($password) || $password === '') {
        return t('Pro potvrzení zadejte své heslo.');
    }

    if (allstat_password_confirm_failures($pdo, $userId) >= 5) {
        return t('Příliš mnoho nesprávných pokusů o zadání hesla. Zkuste to znovu za 15 minut.');
    }

    $row = allstat_fetch_one($pdo, 'SELECT password_hash FROM allstat_users WHERE id = ? AND is_active = 1', [$userId]);

    if (!password_verify($password, (string) ($row['password_hash'] ?? ''))) {
        allstat_audit($pdo, $userId, $userId, 'password_confirm_failed', $action);

        return t('Heslo nesedí. Zkuste to prosím znovu.');
    }

    // Čerstvé ověření heslem (platí 10 minut pro zapnutí 2FA a souhlas s připojením AI).
    allstat_auth_update(['user_authed_at' => time()]);

    return null;
}

/**
 * Čerstvý kód 2FA u citlivé akce (nové záložní kódy, vlastní reset 2FA): samotné heslo a otevřená session nestačí,
 * útočník by si jinak vyrobil trvalý obchvat 2FA. Šest číslic je kód z aplikace (jen jednou za okno, jako při
 * přihlášení), s $allowBackup se jinak zkusí jednorázový záložní kód. Chybné pokusy sdílí limit s přihlášením 2FA.
 * Vrací null při úspěchu, jinak hlášku.
 */
function allstat_confirm_totp(PDO $pdo, array $config, array $user, mixed $code, string $action, bool $allowBackup = false): ?string
{
    $userId = (int) ($user['id'] ?? 0);
    $code = is_string($code) ? trim($code) : '';

    if ($code === '') {
        return $allowBackup ? t('Zadejte kód z aplikace nebo záložní kód.') : t('Zadejte kód z autentizační aplikace.');
    }

    $result = allstat_with_totp_lock($pdo, $userId, static fn() => allstat_confirm_totp_locked($pdo, $config, $userId, $code, $action, $allowBackup));

    return $result === false ? t('Ověření teď probíhá z jiného okna. Zkuste to znovu.') : $result;
}

/** @return string|null chybová hláška, null = kód platí */
function allstat_confirm_totp_locked(PDO $pdo, array $config, int $userId, string $code, string $action, bool $allowBackup): ?string
{
    if (allstat_totp_recent_failures($pdo, $userId) >= ALLSTAT_TOTP_MAX_FAILURES) {
        return t('Příliš mnoho chybných kódů. Zkuste to znovu za 15 minut.');
    }

    $row = allstat_fetch_one($pdo, 'SELECT totp_secret_enc, totp_last_window FROM allstat_users WHERE id = ? AND is_active = 1', [$userId]);
    $valid = false;

    if (!empty($row['totp_secret_enc']) && preg_match('/^\d{6}$/', $code) === 1) {
        $secret = allstat_decrypt_secret($row['totp_secret_enc'], $config);
        $matchedWindow = null;
        $lastWindow = isset($row['totp_last_window']) ? (int) $row['totp_last_window'] : -1;
        $valid = $secret && allstat_totp_verify($secret, $code, $lastWindow, $matchedWindow)
            && allstat_totp_claim_window($pdo, $userId, (int) $matchedWindow);
    } elseif ($allowBackup && !empty($row['totp_secret_enc'])) {
        $valid = allstat_backup_code_consume($pdo, $userId, $code);
    }

    if (!$valid) {
        allstat_audit($pdo, $userId, $userId, 'login_2fa_failed', $action);

        return t('Kód není platný nebo už byl použitý.');
    }

    allstat_auth_update(['totp_action_verified_at' => time()]);

    return null;
}

function allstat_logout(bool $destroyCookie = true): void
{
    $_SESSION = [];

    if ($destroyCookie && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function allstat_setting(PDO $pdo, string $key, ?string $default = null): ?string
{
    $row = allstat_fetch_one($pdo, 'SELECT setting_value FROM allstat_settings WHERE setting_key = ?', [$key]);

    return $row ? (string) $row['setting_value'] : $default;
}

function allstat_set_setting(PDO $pdo, string $key, string $value): void
{
    $statement = $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $statement->execute([$key, $value]);
}

/**
 * Normalizace domény pro porovnání (bez schématu, „www." a lomítek) – stejný tvar pro HTTP_HOST i domains.url.
 */
function allstat_normalize_host(string $value): string
{
    $value = strtolower(trim($value));
    $value = (string) preg_replace('~^[a-z]+://~', '', $value);
    $value = (string) preg_replace('~[/:].*$~', '', $value);

    return (string) preg_replace('~^www\.~', '', $value);
}

/**
 * Primární web: nastavení `app.primary_domain_id` (když je platné a aktivní), jinak web se stejnou doménou,
 * na které AllStat běží (example.cz/allstat → example.cz), jinak první podle abecedy.
 *
 * @param array<int, array<string, mixed>> $domains aktivní weby (id, url)
 */
function allstat_primary_domain_id(PDO $pdo, array $domains): int
{
    if (!$domains) {
        return 0;
    }

    $ids = array_map(static fn (array $d): int => (int) $d['id'], $domains);
    $setting = (int) allstat_setting($pdo, 'app.primary_domain_id', '0');
    if ($setting && in_array($setting, $ids, true)) {
        return $setting;
    }

    $host = allstat_normalize_host((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '') {
        foreach ($domains as $d) {
            if (allstat_normalize_host((string) ($d['url'] ?? '')) === $host) {
                return (int) $d['id'];
            }
        }
    }

    return $ids[0];
}

/**
 * Aktuálně zvolený web. Volba se drží v session napříč celou administrací (přehled, reporty, zdroje…),
 * dokud ji uživatel sám nepřepne; po přihlášení začíná na primárním webu.
 *
 * Pořadí: explicitní volba v requestu (uloží se) → web ze session → primární web. Neplatné/neaktivní id
 * (např. smazaný web) se ignoruje.
 *
 * @param array<int, array<string, mixed>> $domains aktivní weby (id, url)
 * @param int|null $requested domain_id z requestu, null = nezadáno
 */
function allstat_current_domain_id(PDO $pdo, array $domains, ?int $requested = null): int
{
    $ids = array_map(static fn (array $d): int => (int) $d['id'], $domains);

    if ($requested && in_array($requested, $ids, true)) {
        allstat_remember_domain_id($requested);

        return $requested;
    }

    $remembered = (int) ($_SESSION['current_domain_id'] ?? 0);
    if ($remembered && in_array($remembered, $ids, true)) {
        return $remembered;
    }

    return allstat_primary_domain_id($pdo, $domains);
}

/**
 * Zapamatuje si zvolený web pro zbytek přihlášení (viz allstat_current_domain_id).
 */
function allstat_remember_domain_id(int $domainId): void
{
    if ($domainId > 0 && session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['current_domain_id'] = $domainId;
    }
}

function allstat_audit(PDO $pdo, ?int $actorUserId, ?int $targetUserId, string $action, ?string $detail = null): void
{
    $statement = $pdo->prepare('INSERT INTO allstat_user_audit_log (actor_user_id, target_user_id, action, detail, ip_address) VALUES (?, ?, ?, ?, ?)');
    $statement->execute([$actorUserId, $targetUserId, $action, $detail, allstat_request_ip()]);
}
