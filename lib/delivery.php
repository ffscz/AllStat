<?php

/**
 * Doručování zpráv: profily odesílání, přiřazení k webům, odběry uživatelů a fronta (allstat_outbox).
 *
 * Profil odesílání (jen správce, admin/delivery.php) je e-mail (SMTP, PHP mail() hostingu) nebo webhook (Microsoft Teams,
 * Slack, Discord, obecný JSON). Jeden e-mailový profil je výchozí instalace: přes něj jdou systémové zprávy a zprávy webů
 * bez přiřazeného profilu. Web má e-mailový profil „výchozí“ nebo konkrétní a libovolný počet webhooků po typech zpráv.
 * Příjemci e-mailů jsou jen uživatelé AllStatu s přístupem k webu, kteří si typ zprávy u webu sami zapnuli (výchozí
 * vypnuto, admin/notifications.php). Adresa a jazyk příjemce = přihlašovací e-mail a jazyk účtu.
 *
 * Generátory zpráv (upozornění, týdenní souhrn) volají jen allstat_notify_enqueue(); zprávy se odešlou dávkou v cronu
 * po syncu (allstat_outbox_process), ve webovém požadavku se posílá jen zkušební zpráva profilu.
 *
 * Kopie databáze (staging, lokál s daty z produkce) nesmí rozesílat zprávy skutečným lidem: profil si pamatuje otisk
 * instalace (počítač + složka aplikace), na jiném otisku jeho zprávy čekají, dokud odesílání správce nepotvrdí.
 */

require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/delivery-transport.php';

/** Typy e-mailových profilů a webhooků (allstat_delivery_profiles.kind). */
const ALLSTAT_DELIVERY_EMAIL_KINDS = ['smtp', 'mail'];
const ALLSTAT_DELIVERY_WEBHOOK_KINDS = ['teams', 'slack', 'discord', 'webhook'];

/** Typy zpráv k webu, které si uživatel zapíná po webech (obsah dodají generátory zpráv). */
const ALLSTAT_NOTIFY_TYPES = ['alerts', 'weekly'];
/** Systémové zprávy (selhání cronu, aktualizace, bezpečnost): jen správci, vždy přes výchozí profil. */
const ALLSTAT_NOTIFY_SYSTEM = 'system';
/** Zkušební zpráva profilu (jen záznam ve frontě, posílá se hned). */
const ALLSTAT_NOTIFY_TEST = 'test';
/** Týdenní souhrn odchází ve zvolený den (Moje upozornění, výchozí v Odesílání) od této hodiny, po ranním syncu. */
const ALLSTAT_NOTIFY_WEEKLY_HOUR = 6;

/** Pokusy o odeslání a odstup před dalším pokusem (sekundy po N-tém neúspěchu). */
const ALLSTAT_OUTBOX_MAX_ATTEMPTS = 3;
const ALLSTAT_OUTBOX_BACKOFF = [1 => 600, 2 => 3600];
/** Zpráva, která do té doby neodešla (pozastavené odesílání, limity), propadne: stará upozornění nikomu nepomůžou. */
const ALLSTAT_OUTBOX_EXPIRE_HOURS = 72;
/** Zpráva rozpracovaná déle (pád skriptu uprostřed odeslání) se vrátí do fronty. */
const ALLSTAT_OUTBOX_STUCK_MINUTES = 15;
/** Nejvýš webů v jedné zprávě (sloupec domain_ids). */
const ALLSTAT_OUTBOX_MAX_DOMAINS = 200;
/** Kolik otisků instalace si profil pamatuje (víc serverů za jedním webem, cron na jiném stroji). */
const ALLSTAT_DELIVERY_MAX_FINGERPRINTS = 5;

function allstat_delivery_now(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
}

/** Popisky typů zpráv pro odběry: klíč => [label, popis]. */
function allstat_notify_type_labels(): array
{
    return [
        'alerts' => ['label' => tc('typ zprávy', 'Upozornění'), 'desc' => t('Problém s napojením (token vyprší, sync selhává, zdroj bez nových dat), neobvyklé změny a cíle, které se nedaří plnit.')],
        'weekly' => ['label' => t('Týdenní souhrn'), 'desc' => t('Ve zvolený den hlavní čísla za minulý týden, největší změny a plnění cílů.')],
    ];
}

/** Dny, ve kterých může chodit týdenní souhrn: 1 = pondělí až 5 = pátek. */
function allstat_notify_weekly_day_labels(): array
{
    return [1 => t('pondělí'), 2 => t('úterý'), 3 => t('středa'), 4 => t('čtvrtek'), 5 => t('pátek')];
}

/** Platný den souhrnu (1 až 5), jinak null. */
function allstat_notify_weekly_day_clean(mixed $day): ?int
{
    $day = is_numeric($day) ? (int) $day : 0;

    return $day >= 1 && $day <= 5 ? $day : null;
}

/** Výchozí den souhrnu instalace: pro webhooky a uživatele, kteří si den nevybrali. */
function allstat_notify_weekly_default_day(PDO $pdo): int
{
    return allstat_notify_weekly_day_clean(allstat_setting($pdo, 'notify.weekly_day', '1')) ?? 1;
}

/**
 * Dny souhrnu, které si uživatelé sami vybrali (ostatní mají výchozí den instalace).
 *
 * @return array<int, int> id uživatele => den
 */
function allstat_notify_weekly_user_days(PDO $pdo): array
{
    $out = [];
    foreach (allstat_fetch_all($pdo, 'SELECT id, notify_weekly_day FROM allstat_users WHERE notify_weekly_day IS NOT NULL') as $row) {
        $day = allstat_notify_weekly_day_clean($row['notify_weekly_day']);
        if ($day !== null) {
            $out[(int) $row['id']] = $day;
        }
    }

    return $out;
}

/** Uloží den souhrnu uživatele (null = výchozí den instalace). */
function allstat_notify_save_weekly_day(PDO $pdo, int $userId, ?int $day): void
{
    $pdo->prepare('UPDATE allstat_users SET notify_weekly_day = ? WHERE id = ?')->execute([allstat_notify_weekly_day_clean($day), $userId]);
}

/** Popisky typů profilů. */
function allstat_delivery_kind_labels(): array
{
    return [
        'smtp' => t('E-mail přes SMTP'),
        'mail' => t('E-mail přes PHP mail() hostingu'),
        'teams' => 'Microsoft Teams',
        'slack' => 'Slack',
        'discord' => 'Discord',
        'webhook' => t('Obecný webhook (JSON)'),
    ];
}

function allstat_delivery_is_email_kind(string $kind): bool
{
    return in_array($kind, ALLSTAT_DELIVERY_EMAIL_KINDS, true);
}

/* ===================== Otisk instalace (ochrana kopie databáze) ===================== */

/**
 * Otisk instalace: název počítače a skutečná cesta ke složce aplikace. Stejný ve webovém požadavku i v cronu z příkazové
 * řádky na stejném serveru; kopie databáze na jiném počítači nebo v jiné složce (staging, lokál) má jiný.
 */
function allstat_delivery_fingerprint(): string
{
    $info = allstat_delivery_fingerprint_info();

    return hash('sha256', 'allstat-install|' . $info['host'] . '|' . $info['path']);
}

/** @return array{host: string, path: string} */
function allstat_delivery_fingerprint_info(): array
{
    $host = (string) (gethostname() ?: php_uname('n'));
    $path = (string) (realpath(dirname(__DIR__)) ?: dirname(__DIR__));

    return ['host' => strtolower($host), 'path' => str_replace('\\', '/', $path)];
}

/** @return list<string> */
function allstat_delivery_profile_fingerprints(array $profile): array
{
    $list = json_decode((string) ($profile['fingerprints'] ?? ''), true);

    return is_array($list) ? array_values(array_filter($list, static fn ($v): bool => is_string($v) && preg_match('/^[a-f0-9]{64}$/', $v) === 1)) : [];
}

function allstat_delivery_profile_confirmed(array $profile, ?string $fingerprint = null): bool
{
    return in_array($fingerprint ?? allstat_delivery_fingerprint(), allstat_delivery_profile_fingerprints($profile), true);
}

/** Přidá otisky k profilu (nejnovější na konec, nejvýš ALLSTAT_DELIVERY_MAX_FINGERPRINTS). */
function allstat_delivery_merge_fingerprints(array $existing, array $add): string
{
    $list = array_values(array_unique(array_merge(array_diff($existing, $add), $add)));

    return (string) json_encode(array_slice($list, -ALLSTAT_DELIVERY_MAX_FINGERPRINTS));
}

/**
 * Zapamatuje si otisk, na kterém odesílání čeká na potvrzení (typicky cron na jiném počítači než web), aby ho správce
 * mohl potvrdit z webu. Nejvýš 5 posledních, s názvem počítače a složkou pro výzvu.
 */
function allstat_delivery_note_unconfirmed(PDO $pdo, string $fingerprint): void
{
    $list = allstat_delivery_unconfirmed($pdo);
    $info = allstat_delivery_fingerprint_info();
    $list = array_values(array_filter($list, static fn (array $item): bool => ($item['fp'] ?? '') !== $fingerprint));
    $list[] = ['fp' => $fingerprint, 'host' => mb_substr($info['host'], 0, 120), 'path' => mb_substr($info['path'], 0, 250), 'sapi' => PHP_SAPI === 'cli' ? 'cli' : 'web', 'at' => allstat_delivery_now()];
    allstat_set_setting($pdo, 'delivery.unconfirmed', (string) json_encode(array_slice($list, -5), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** @return list<array{fp: string, host: string, path: string, sapi: string, at: string}> */
function allstat_delivery_unconfirmed(PDO $pdo): array
{
    $list = json_decode((string) allstat_setting($pdo, 'delivery.unconfirmed', ''), true);
    if (!is_array($list)) {
        return [];
    }
    $cutoff = (new DateTimeImmutable('-30 days'))->format('Y-m-d H:i:s');

    return array_values(array_filter($list, static fn ($item): bool => is_array($item) && preg_match('/^[a-f0-9]{64}$/', (string) ($item['fp'] ?? '')) === 1 && (string) ($item['at'] ?? '') >= $cutoff));
}

/**
 * Profily, které na otisku webu nebo zaznamenaném otisku cronu nesmí odesílat (čekají na potvrzení).
 *
 * @return array{web: bool, profiles: list<array>, seen: list<array>}
 */
function allstat_delivery_pause_state(PDO $pdo, array $profiles): array
{
    $current = allstat_delivery_fingerprint();
    $seen = allstat_delivery_unconfirmed($pdo);
    $paused = [];
    foreach ($profiles as $profile) {
        $fps = allstat_delivery_profile_fingerprints($profile);
        $missing = !in_array($current, $fps, true);
        foreach ($seen as $item) {
            $missing = $missing || !in_array($item['fp'], $fps, true);
        }
        if ($missing) {
            $paused[] = $profile;
        }
    }
    $seen = array_values(array_filter($seen, static function (array $item) use ($profiles): bool {
        foreach ($profiles as $profile) {
            if (!allstat_delivery_profile_confirmed($profile, $item['fp'])) {
                return true;
            }
        }

        return false;
    }));

    // Pozastavení platí pro celou instalaci (viz allstat_outbox_process): čeká-li jeden profil, čekají všechny.
    return ['web' => $paused !== [], 'profiles' => $paused !== [] ? array_values($profiles) : [], 'seen' => $seen];
}

/**
 * Výstraha pro správce na každé stránce administrace: odesílání čeká na potvrzení (kopie DB, přestěhování nebo cron
 * s jiným otiskem než web). Bez ní by si toho správce všiml, až když zprávy po 72 hodinách propadnou.
 */
function allstat_delivery_install_paused(PDO $pdo): bool
{
    try {
        $profiles = allstat_fetch_all($pdo, 'SELECT id, fingerprints FROM allstat_delivery_profiles');
    } catch (Throwable) {
        return false;
    }

    return $profiles !== [] && allstat_delivery_pause_state($pdo, $profiles)['web'];
}

/**
 * Správce potvrdil odesílání z této instalace: všechny profily dostanou otisk webu a otisky, na kterých čekal cron.
 * $discardPending zahodí zprávy, které mezitím čekaly (třeba týden staré upozornění po přesunu na nový server).
 */
function allstat_delivery_confirm_install(PDO $pdo, ?int $actorId, bool $discardPending): int
{
    $add = array_merge(array_column(allstat_delivery_unconfirmed($pdo), 'fp'), [allstat_delivery_fingerprint()]);
    $update = $pdo->prepare('UPDATE allstat_delivery_profiles SET fingerprints = ? WHERE id = ?');
    $count = 0;
    foreach (allstat_fetch_all($pdo, 'SELECT id, fingerprints FROM allstat_delivery_profiles') as $profile) {
        $update->execute([allstat_delivery_merge_fingerprints(allstat_delivery_profile_fingerprints($profile), $add), (int) $profile['id']]);
        $count++;
    }
    allstat_set_setting($pdo, 'delivery.unconfirmed', '[]');
    if ($discardPending) {
        $pdo->prepare("UPDATE allstat_outbox SET status = 'cancelled', last_error = ? WHERE status = 'pending'")->execute([t('Zahozeno při potvrzení odesílání z této instalace.')]);
    }
    allstat_audit($pdo, $actorId, null, 'delivery_install_confirmed', 'profiles=' . $count . ($discardPending ? ' discard=1' : ''));

    return $count;
}

/**
 * Otisky nového profilu: otisk webu a otisky, které tahle instalace už potvrdila u ostatních profilů (cron z příkazové
 * řádky mívá jiný otisk než web). Z cizí instalace (kopie DB) se nic nepřebírá: tam ostatní profily otisk webu nemají.
 */
function allstat_delivery_new_profile_fingerprints(PDO $pdo): string
{
    $current = allstat_delivery_fingerprint();
    $inherit = [];
    foreach (allstat_fetch_all($pdo, 'SELECT fingerprints FROM allstat_delivery_profiles') as $profile) {
        $fps = allstat_delivery_profile_fingerprints($profile);
        if (in_array($current, $fps, true)) {
            $inherit = array_merge($inherit, $fps);
        }
    }

    return allstat_delivery_merge_fingerprints(array_values(array_unique($inherit)), [$current]);
}

/* ===================== Profily ===================== */

/** Všechny profily bez dešifrovaných tajemství, s počtem webů, které je používají. */
function allstat_delivery_profiles(PDO $pdo): array
{
    return allstat_fetch_all($pdo, "SELECT p.*,
            (SELECT COUNT(*) FROM allstat_domain_delivery dd WHERE dd.email_profile_id = p.id) AS email_domains,
            (SELECT COUNT(DISTINCT dw.domain_id) FROM allstat_domain_webhooks dw WHERE dw.profile_id = p.id) AS webhook_domains
        FROM allstat_delivery_profiles p
        ORDER BY p.is_default DESC, p.name ASC, p.id ASC");
}

function allstat_delivery_profile(PDO $pdo, int $id): ?array
{
    return $id > 0 ? allstat_fetch_one($pdo, 'SELECT * FROM allstat_delivery_profiles WHERE id = ?', [$id]) : null;
}

function allstat_delivery_default_profile(PDO $pdo): ?array
{
    return allstat_fetch_one($pdo, "SELECT * FROM allstat_delivery_profiles WHERE is_default = 1 AND kind IN ('smtp', 'mail')");
}

/** Hostitel bez schématu, mezer a portu; prázdný řetězec, když není platný. */
function allstat_delivery_clean_host(string $host): string
{
    $host = strtolower(trim($host));
    if ($host === '' || strlen($host) > 253) {
        return '';
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return $host;
    }

    return preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) === 1 ? $host : '';
}

/** Text na jeden řádek (jméno odesílatele, předmět): bez zalomení a řídicích znaků. */
function allstat_delivery_one_line(string $value, int $max): string
{
    $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

    return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, $max);
}

/**
 * Uloží profil. $data z formuláře: id (0 = nový), name, kind (jen u nového, typ nejde změnit), smtp_host, smtp_port,
 * smtp_security, smtp_user, smtp_password (prázdné = beze změny), clear_password, from_email, from_name, reply_to,
 * hourly_limit, webhook_url (prázdné = beze změny), make_default.
 *
 * @return array{ok: bool, message: string, id?: int}
 */
function allstat_delivery_save_profile(PDO $pdo, array $config, ?int $actorId, array $data): array
{
    $id = (int) ($data['id'] ?? 0);
    $existing = $id > 0 ? allstat_delivery_profile($pdo, $id) : null;
    if ($id > 0 && !$existing) {
        return ['ok' => false, 'message' => t('Profil neexistuje.')];
    }
    $kind = $existing ? (string) $existing['kind'] : (string) ($data['kind'] ?? '');
    if (!isset(allstat_delivery_kind_labels()[$kind])) {
        return ['ok' => false, 'message' => t('Vyber typ profilu.')];
    }
    $name = allstat_delivery_one_line((string) ($data['name'] ?? ''), 120);
    if ($name === '') {
        return ['ok' => false, 'message' => t('Vyplň název profilu.')];
    }

    $row = [
        'name' => $name, 'smtp_host' => null, 'smtp_port' => null, 'smtp_security' => null, 'smtp_user' => null,
        'from_email' => null, 'from_name' => null, 'reply_to' => null, 'hourly_limit' => 0, 'webhook_host' => null,
    ];
    $secretColumn = null;
    $secretValue = null; // null = beze změny, '' = smazat

    if (allstat_delivery_is_email_kind($kind)) {
        $fromEmail = allstat_normalize_email((string) ($data['from_email'] ?? ''));
        if (!allstat_is_valid_email($fromEmail)) {
            return ['ok' => false, 'message' => t('Vyplň platnou adresu odesílatele.')];
        }
        $replyTo = allstat_normalize_email((string) ($data['reply_to'] ?? ''));
        if ($replyTo !== '' && !allstat_is_valid_email($replyTo)) {
            return ['ok' => false, 'message' => t('Adresa pro odpovědi (Reply-To) není platná.')];
        }
        $row['from_email'] = $fromEmail;
        $row['from_name'] = allstat_delivery_one_line((string) ($data['from_name'] ?? ''), 120) ?: null;
        $row['reply_to'] = $replyTo !== '' ? $replyTo : null;
        $row['hourly_limit'] = max(0, min(10000, (int) ($data['hourly_limit'] ?? 0)));

        if ($kind === 'smtp') {
            $host = allstat_delivery_clean_host((string) ($data['smtp_host'] ?? ''));
            if ($host === '') {
                return ['ok' => false, 'message' => t('Vyplň server SMTP (například smtp.example.cz, bez https:// a portu).')];
            }
            $security = (string) ($data['smtp_security'] ?? 'starttls');
            if (!in_array($security, ['ssl', 'starttls', 'none'], true)) {
                $security = 'starttls';
            }
            $port = (int) ($data['smtp_port'] ?? 0);
            if ($port <= 0) {
                $port = ['ssl' => 465, 'starttls' => 587, 'none' => 25][$security];
            }
            if (!in_array($port, ALLSTAT_SMTP_PORTS, true)) {
                return ['ok' => false, 'message' => t('Port SMTP musí být 25, 465, 587 nebo 2525.')];
            }
            if (($hostError = allstat_delivery_smtp_host_error($host)) !== null) {
                return ['ok' => false, 'message' => $hostError];
            }
            $smtpUser = allstat_delivery_one_line((string) ($data['smtp_user'] ?? ''), 255);
            $row['smtp_host'] = $host;
            $row['smtp_port'] = $port;
            $row['smtp_security'] = $security;
            $row['smtp_user'] = $smtpUser !== '' ? $smtpUser : null;
            $secretColumn = 'smtp_password_enc';
            $password = (string) ($data['smtp_password'] ?? '');
            if ($smtpUser === '' || !empty($data['clear_password'])) {
                $secretValue = '';
            } elseif ($password !== '') {
                if (strlen($password) > 1000 || preg_match('/[\r\n\0]/', $password)) {
                    return ['ok' => false, 'message' => t('Heslo obsahuje nepovolené znaky.')];
                }
                if (trim($password) !== $password) {
                    return ['ok' => false, 'message' => t('Heslo nesmí začínat ani končit mezerou.')]; // šifrování okraje ořízne
                }
                $secretValue = $password;
            } elseif ($existing && allstat_secret_present($existing['smtp_password_enc'] ?? null)
                && ((string) $existing['smtp_host'] !== $host || (int) $existing['smtp_port'] !== $port || (string) $existing['smtp_security'] !== $security || (string) $existing['smtp_user'] !== $smtpUser)) {
                // Uložené heslo nesmí bez zadání odejít na jiný server (převzatý účet správce by si ho tak poslal k sobě).
                return ['ok' => false, 'message' => t('Při změně serveru, portu, šifrování nebo uživatele zadej heslo znovu.')];
            } elseif (!$existing || !allstat_secret_present($existing['smtp_password_enc'] ?? null)) {
                return ['ok' => false, 'message' => t('Vyplň heslo k SMTP účtu (nebo nech prázdného uživatele, když server přihlášení nechce).')];
            }
        }
    } else {
        $url = trim((string) ($data['webhook_url'] ?? ''));
        $secretColumn = 'webhook_url_enc';
        if ($url !== '') {
            $error = allstat_webhook_url_error($url, $kind, $config);
            if ($error !== null) {
                return ['ok' => false, 'message' => $error];
            }
            $secretValue = $url;
            $row['webhook_host'] = (string) parse_url($url, PHP_URL_HOST);
        } elseif (!$existing || !allstat_secret_present($existing['webhook_url_enc'] ?? null)) {
            return ['ok' => false, 'message' => t('Vlož adresu webhooku.')];
        } else {
            $row['webhook_host'] = $existing['webhook_host'];
        }
    }

    $columns = array_keys($row);
    $values = array_values($row);
    if ($secretColumn !== null && $secretValue !== null) {
        $columns[] = $secretColumn;
        $values[] = $secretValue === '' ? null : allstat_encrypt_secret($secretValue, $config);
    }

    try {
        if ($existing) {
            $set = implode(', ', array_map(static fn (string $c): string => $c . ' = ?', $columns));
            $pdo->prepare("UPDATE allstat_delivery_profiles SET $set WHERE id = ?")->execute([...$values, $id]);
            allstat_audit($pdo, $actorId, null, 'delivery_profile_updated', 'id=' . $id . ' kind=' . $kind);
        } else {
            // Nový profil vzniká v této instalaci: odesílat z ní smí hned (otisk webu). Kopie DB ho pak pozastaví.
            $columns[] = 'kind';
            $values[] = $kind;
            $columns[] = 'fingerprints';
            $values[] = allstat_delivery_new_profile_fingerprints($pdo);
            $pdo->prepare('INSERT INTO allstat_delivery_profiles (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')->execute($values);
            $id = (int) $pdo->lastInsertId();
            allstat_audit($pdo, $actorId, null, 'delivery_profile_created', 'id=' . $id . ' kind=' . $kind);
        }
    } catch (Throwable $exception) {
        error_log('AllStat delivery: profil se nepodařilo uložit: ' . $exception->getMessage());

        return ['ok' => false, 'message' => t('Profil se nepodařilo uložit.')];
    }

    // První e-mailový profil se stane výchozím sám, jinak jen na přání.
    if (allstat_delivery_is_email_kind($kind) && (!empty($data['make_default']) || !allstat_delivery_default_profile($pdo))) {
        allstat_delivery_set_default($pdo, $actorId, $id);
    }

    return ['ok' => true, 'message' => $existing ? t('Profil byl uložen.') : t('Profil byl vytvořen.'), 'id' => $id];
}

/** @return array{ok: bool, message: string} */
function allstat_delivery_set_default(PDO $pdo, ?int $actorId, int $id): array
{
    $profile = allstat_delivery_profile($pdo, $id);
    if (!$profile || !allstat_delivery_is_email_kind((string) $profile['kind'])) {
        return ['ok' => false, 'message' => t('Výchozím profilem může být jen e-mailový profil.')];
    }
    $pdo->beginTransaction();
    try {
        $pdo->exec('UPDATE allstat_delivery_profiles SET is_default = NULL WHERE is_default = 1');
        $pdo->prepare('UPDATE allstat_delivery_profiles SET is_default = 1 WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();

        return ['ok' => false, 'message' => t('Výchozí profil se nepodařilo nastavit.')];
    }
    allstat_audit($pdo, $actorId, null, 'delivery_profile_default', 'id=' . $id);

    return ['ok' => true, 'message' => t('Profil {name} je teď výchozí.', ['name' => $profile['name']])];
}

/** @return array{ok: bool, message: string} */
function allstat_delivery_delete_profile(PDO $pdo, ?int $actorId, int $id): array
{
    $profile = allstat_delivery_profile($pdo, $id);
    if (!$profile) {
        return ['ok' => false, 'message' => t('Profil neexistuje.')];
    }
    if ((int) ($profile['is_default'] ?? 0) === 1 && allstat_fetch_one($pdo, "SELECT id FROM allstat_delivery_profiles WHERE id <> ? AND kind IN ('smtp', 'mail') LIMIT 1", [$id])) {
        return ['ok' => false, 'message' => t('Tohle je výchozí profil. Nejdřív nastav jako výchozí jiný e-mailový profil, pak ho půjde smazat.')];
    }
    $pdo->beginTransaction();
    try {
        // Čekající zprávy profilu neodejdou jinou cestou (jiný odesílatel nebo kanál by příjemce překvapil).
        $pdo->prepare("UPDATE allstat_outbox SET status = 'cancelled', last_error = ? WHERE profile_id = ? AND status IN ('pending', 'sending')")->execute([t('Profil odesílání byl smazán.'), $id]);
        $pdo->prepare('DELETE FROM allstat_domain_webhooks WHERE profile_id = ?')->execute([$id]);
        $pdo->prepare('UPDATE allstat_domain_delivery SET email_profile_id = NULL WHERE email_profile_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM allstat_delivery_profiles WHERE id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();

        return ['ok' => false, 'message' => t('Profil se nepodařilo smazat.')];
    }
    allstat_audit($pdo, $actorId, null, 'delivery_profile_deleted', 'id=' . $id . ' kind=' . $profile['kind']);

    return ['ok' => true, 'message' => t('Profil {name} byl smazán.', ['name' => $profile['name']])];
}

/** Zapíše výsledek testu profilu (bez tajemství, hláška se zkrátí). */
function allstat_delivery_record_test(PDO $pdo, int $profileId, bool $ok, string $message): void
{
    $pdo->prepare('UPDATE allstat_delivery_profiles SET last_test_at = ?, last_test_ok = ?, last_test_message = ? WHERE id = ?')
        ->execute([allstat_delivery_now(), $ok ? 1 : 0, mb_substr($message, 0, 500), $profileId]);
}

/* ===================== Přiřazení k webům ===================== */

/**
 * Přiřazení všech webů: domain_id => ['email' => profile_id|null (null = výchozí), 'webhooks' => [profile_id => list<typ>]].
 *
 * @return array<int, array{email: ?int, webhooks: array<int, list<string>>}>
 */
function allstat_delivery_routes(PDO $pdo): array
{
    $routes = [];
    foreach (allstat_fetch_all($pdo, 'SELECT domain_id, email_profile_id FROM allstat_domain_delivery') as $row) {
        $routes[(int) $row['domain_id']]['email'] = $row['email_profile_id'] !== null ? (int) $row['email_profile_id'] : null;
    }
    foreach (allstat_fetch_all($pdo, 'SELECT domain_id, profile_id, message_type FROM allstat_domain_webhooks ORDER BY profile_id, message_type') as $row) {
        $routes[(int) $row['domain_id']]['webhooks'][(int) $row['profile_id']][] = (string) $row['message_type'];
    }
    foreach ($routes as $domainId => $route) {
        $routes[$domainId] = ['email' => $route['email'] ?? null, 'webhooks' => $route['webhooks'] ?? []];
    }

    return $routes;
}

/** @param list<int> $domainIds @return list<int> jen existující weby */
function allstat_delivery_existing_domains(PDO $pdo, array $domainIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $domainIds), static fn (int $id): bool => $id > 0)));
    if (!$ids) {
        return [];
    }

    return array_map('intval', array_column(allstat_fetch_all($pdo, 'SELECT id FROM domains WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), 'id'));
}

/**
 * E-mailový profil vybraných webů: $profileId 0 = výchozí profil instalace.
 *
 * @param list<int> $domainIds
 * @return array{ok: bool, message: string}
 */
function allstat_delivery_assign_email(PDO $pdo, ?int $actorId, array $domainIds, int $profileId): array
{
    $ids = allstat_delivery_existing_domains($pdo, $domainIds);
    if (!$ids) {
        return ['ok' => false, 'message' => t('Vyber aspoň jeden web.')];
    }
    if ($profileId > 0) {
        $profile = allstat_delivery_profile($pdo, $profileId);
        if (!$profile || !allstat_delivery_is_email_kind((string) $profile['kind'])) {
            return ['ok' => false, 'message' => t('Vyber e-mailový profil.')];
        }
    }
    $statement = $pdo->prepare('INSERT INTO allstat_domain_delivery (domain_id, email_profile_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE email_profile_id = VALUES(email_profile_id)');
    foreach ($ids as $id) {
        $statement->execute([$id, $profileId > 0 ? $profileId : null]);
    }
    allstat_audit($pdo, $actorId, null, 'delivery_assign_email', 'profile=' . $profileId . ' domains=' . implode(',', array_slice($ids, 0, 50)));

    return ['ok' => true, 'message' => tn(count($ids), 'E-mailový profil nastaven u {count} webu.', 'E-mailový profil nastaven u {count} webů.', 'E-mailový profil nastaven u {count} webů.')];
}

/**
 * Přidá webhook k vybraným webům pro dané typy zpráv, nebo ho odebere ($types prázdné při odebrání = všechny typy).
 *
 * @param list<int> $domainIds
 * @param list<string> $types
 * @return array{ok: bool, message: string}
 */
function allstat_delivery_assign_webhook(PDO $pdo, ?int $actorId, array $domainIds, int $profileId, array $types, bool $remove): array
{
    $ids = allstat_delivery_existing_domains($pdo, $domainIds);
    if (!$ids) {
        return ['ok' => false, 'message' => t('Vyber aspoň jeden web.')];
    }
    $profile = allstat_delivery_profile($pdo, $profileId);
    if (!$profile || allstat_delivery_is_email_kind((string) $profile['kind'])) {
        return ['ok' => false, 'message' => t('Vyber webhook.')];
    }
    $types = array_values(array_intersect(ALLSTAT_NOTIFY_TYPES, $types));
    if ($remove) {
        $types = $types ?: ALLSTAT_NOTIFY_TYPES;
        $statement = $pdo->prepare('DELETE FROM allstat_domain_webhooks WHERE domain_id = ? AND profile_id = ? AND message_type = ?');
    } else {
        if (!$types) {
            return ['ok' => false, 'message' => t('Vyber, které zprávy má webhook dostávat.')];
        }
        $statement = $pdo->prepare('INSERT IGNORE INTO allstat_domain_webhooks (domain_id, profile_id, message_type) VALUES (?, ?, ?)');
    }
    foreach ($ids as $id) {
        foreach ($types as $type) {
            $statement->execute([$id, $profileId, $type]);
        }
    }
    allstat_audit($pdo, $actorId, null, $remove ? 'delivery_webhook_removed' : 'delivery_webhook_added', 'profile=' . $profileId . ' types=' . implode(',', $types) . ' domains=' . implode(',', array_slice($ids, 0, 50)));

    return ['ok' => true, 'message' => $remove
        ? tn(count($ids), 'Webhook odebrán u {count} webu.', 'Webhook odebrán u {count} webů.', 'Webhook odebrán u {count} webů.')
        : tn(count($ids), 'Webhook přidán k {count} webu.', 'Webhook přidán ke {count} webům.', 'Webhook přidán k {count} webům.')];
}

/* ===================== Odběry ===================== */

/**
 * Weby, které uživatel vidí (aktivní): administrátor a účet „Všechny weby“ všechny, jinak přidělené.
 *
 * @return list<array{id: int, name: string, url: string}>
 */
function allstat_notify_visible_domains(PDO $pdo, array $user): array
{
    $ids = allstat_user_domain_ids($pdo, $user);
    if ($ids === []) {
        return [];
    }
    $sql = 'SELECT id, name, url FROM domains WHERE is_active = 1';
    if ($ids !== null) {
        $sql .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }
    $rows = allstat_fetch_all($pdo, $sql . ' ORDER BY name ASC, id ASC', $ids ?? []);

    return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'url' => (string) $r['url']], $rows);
}

/** @return array{system: bool, domains: array<int, array<string, bool>>} */
function allstat_notify_user_subscriptions(PDO $pdo, int $userId): array
{
    $out = ['system' => false, 'domains' => []];
    foreach (allstat_fetch_all($pdo, 'SELECT domain_id, message_type FROM allstat_notify_subscriptions WHERE user_id = ?', [$userId]) as $row) {
        if ($row['domain_id'] === null) {
            $out['system'] = $out['system'] || $row['message_type'] === ALLSTAT_NOTIFY_SYSTEM;
        } else {
            $out['domains'][(int) $row['domain_id']][(string) $row['message_type']] = true;
        }
    }

    return $out;
}

/**
 * Uloží odběry uživatele: $matrix = [domain_id => [typ => '1']]. Uloží se jen viditelné weby a známé typy, systémové
 * zprávy jen správci. Odběry webů, které uživatel nevidí, zůstanou beze změny (nejde je měnit, ani se neposílají).
 */
function allstat_notify_save_subscriptions(PDO $pdo, array $user, array $matrix, bool $system): int
{
    $userId = (int) $user['id'];
    $visible = array_column(allstat_notify_visible_domains($pdo, $user), 'id');
    $pdo->beginTransaction();
    try {
        if ($visible) {
            $pdo->prepare('DELETE FROM allstat_notify_subscriptions WHERE user_id = ? AND domain_id IN (' . implode(',', array_fill(0, count($visible), '?')) . ')')->execute([$userId, ...$visible]);
        }
        $pdo->prepare('DELETE FROM allstat_notify_subscriptions WHERE user_id = ? AND domain_id IS NULL')->execute([$userId]);
        $insert = $pdo->prepare('INSERT IGNORE INTO allstat_notify_subscriptions (user_id, domain_id, message_type) VALUES (?, ?, ?)');
        $count = 0;
        foreach ($visible as $domainId) {
            $types = $matrix[$domainId] ?? [];
            if (!is_array($types)) {
                continue;
            }
            foreach (ALLSTAT_NOTIFY_TYPES as $type) {
                if (!empty($types[$type])) {
                    $insert->execute([$userId, $domainId, $type]);
                    $count++;
                }
            }
        }
        if ($system && ($user['role'] ?? '') === 'admin') {
            $insert->execute([$userId, null, ALLSTAT_NOTIFY_SYSTEM]);
            $count++;
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
    allstat_audit($pdo, $userId, $userId, 'notify_subscriptions_updated', 'count=' . $count);

    return $count;
}

/* ===================== Zařazení zprávy (API pro generátory) ===================== */

/** Adresa AllStatu pro odkazy ve zprávách (nastavení delivery.app_url, doplní se samo z webového požadavku správce). */
function allstat_notify_app_url(PDO $pdo, string $path = ''): string
{
    $base = rtrim((string) allstat_setting($pdo, 'delivery.app_url', ''), '/');
    if ($base === '' || $path === '') {
        return $base;
    }

    return $base . '/' . ltrim($path, '/');
}

/** Absolutní adresa AllStatu podle aktuálního webového požadavku (jen pro předvyplnění), jinak ''. */
function allstat_notify_detect_app_url(array $config): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (PHP_SAPI === 'cli' || $host === '' || preg_match('/^[a-z0-9.\-:\[\]]+$/i', $host) !== 1) {
        return '';
    }
    $scheme = allstat_request_scheme();

    return $scheme . '://' . strtolower($host) . rtrim(allstat_base_path($config), '/');
}

/** @return array<int, array{id: int, name: string, url: string}> */
function allstat_notify_domains_by_id(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    if (!$ids) {
        return [];
    }
    $out = [];
    foreach (allstat_fetch_all($pdo, 'SELECT id, name, url FROM domains WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY name ASC, id ASC', $ids) as $row) {
        $out[(int) $row['id']] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'url' => (string) $row['url']];
    }

    return $out;
}

/**
 * Normalizuje zprávu od generátoru: subject (povinný), title, intro, sections [{heading, lines[]}], link {url, label}.
 * Vše jen text (HTML se při sestavení escapuje); odkaz jen http(s).
 */
function allstat_notify_normalize_message(array $message): ?array
{
    $subject = allstat_delivery_one_line((string) ($message['subject'] ?? ''), 200);
    if ($subject === '') {
        return null;
    }
    $text = static fn ($v, int $max): string => mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v)), 0, $max);
    $sections = [];
    foreach (array_slice(is_array($message['sections'] ?? null) ? $message['sections'] : [], 0, 100) as $section) {
        if (!is_array($section)) {
            continue;
        }
        $lines = array_values(array_filter(array_map(static fn ($l): string => $text($l, 2000), array_slice(is_array($section['lines'] ?? null) ? $section['lines'] : [], 0, 200)), static fn (string $l): bool => $l !== ''));
        $heading = allstat_delivery_one_line((string) ($section['heading'] ?? ''), 200);
        if ($heading !== '' || $lines) {
            $sections[] = ['heading' => $heading, 'lines' => $lines];
        }
    }
    $link = null;
    $url = trim((string) ($message['link']['url'] ?? ''));
    if ($url !== '' && preg_match('#^https?://#i', $url) === 1 && strlen($url) <= 2000 && !preg_match('/[\s<>"]/', $url)) {
        $link = ['url' => $url, 'label' => allstat_delivery_one_line((string) ($message['link']['label'] ?? ''), 80) ?: t('Otevřít AllStat')];
    }

    return [
        'subject' => $subject,
        'title' => allstat_delivery_one_line((string) ($message['title'] ?? ''), 200) ?: $subject,
        'intro' => $text($message['intro'] ?? '', 4000),
        'sections' => $sections,
        'link' => $link,
    ];
}

/**
 * Zavolá generátor v jazyce příjemce a vrátí normalizovanou zprávu (null = nic k odeslání).
 *
 * @param callable(array): ?array $render
 */
function allstat_notify_render(callable $render, array $context): ?array
{
    $previous = allstat_locale();
    allstat_locale($context['locale']);
    try {
        $message = $render($context);
    } finally {
        allstat_locale($previous);
    }

    return is_array($message) ? allstat_notify_normalize_message($message) : null;
}

/**
 * Zařadí zprávu do fronty. Jediný vstup pro generátory zpráv (upozornění, týdenní souhrn, systémové zprávy).
 *
 * $request:
 *   - type: typ zprávy z ALLSTAT_NOTIFY_TYPES (zpráva k webům) nebo ALLSTAT_NOTIFY_SYSTEM (systémová, jen správcům).
 *   - domain_ids: weby, kterých se zpráva týká (u systémové se ignoruje). Souhrn za víc webů se rozdělí: e-mail dostane
 *     každý odběratel zvlášť za každou skupinu svých webů se stejným e-mailovým profilem (weby se slučují jen se stejným
 *     profilem), webhook dostane jednu zprávu za své weby.
 *   - render: callable(array $context): ?array, volá se v jazyce příjemce (t() funguje). $context = [
 *       'channel' => 'email'|'webhook', 'locale' => 'cs', 'type' => typ, 'domains' => list<{id, name, url}> (jen weby
 *       této zprávy), 'user' => {id, name, email, locale, role}|null (u webhooku null), 'profile_id' => profil
 *       odesílání, 'app_url' => adresa AllStatu nebo ''].
 *     Vrací ['subject' => ..., 'title' => ?, 'intro' => ?, 'sections' => [['heading' => ?, 'lines' => [...]]],
 *     'link' => ['url' => ..., 'label' => ?]] (jen text, bez HTML), nebo null, když pro tohoto příjemce není co poslat.
 *   - key: klíč proti dvojímu zařazení (např. 'weekly:2026-W50', 'alerts:5:2026-12-10'). Stejný klíč pro stejného
 *     příjemce, kanál, profil a stejnou sadu webů se zařadí jen jednou, i když generátor běží znovu. Generátor, který běží
 *     po dávkách cronu, má souhrn zařadit jednou za všechny weby: jiná sada webů se stejným klíčem je nová zpráva.
 *   Víc než ALLSTAT_OUTBOX_MAX_DOMAINS webů se ořízne a vrátí se varování too_many_domains.
 *
 * @return array{queued: int, duplicates: int, skipped: int, warnings: list<string>}
 */
function allstat_notify_enqueue(PDO $pdo, array $config, array $request): array
{
    $type = (string) ($request['type'] ?? '');
    $render = $request['render'] ?? null;
    $key = (string) ($request['key'] ?? '');
    $result = ['queued' => 0, 'duplicates' => 0, 'skipped' => 0, 'warnings' => []];
    if (!is_callable($render) || ($type !== ALLSTAT_NOTIFY_SYSTEM && !in_array($type, ALLSTAT_NOTIFY_TYPES, true))) {
        throw new InvalidArgumentException('allstat_notify_enqueue: neznámý typ zprávy nebo chybí render.');
    }

    $default = allstat_delivery_default_profile($pdo);
    $profiles = [];
    foreach (allstat_fetch_all($pdo, 'SELECT id, kind FROM allstat_delivery_profiles') as $row) {
        $profiles[(int) $row['id']] = (string) $row['kind'];
    }
    $appLocale = (string) allstat_setting($pdo, 'app.locale', 'cs');
    $appUrl = allstat_notify_app_url($pdo);
    $plans = []; // [channel, profile_id, user|null, domain ids]
    $domains = [];

    if ($type === ALLSTAT_NOTIFY_SYSTEM) {
        if (!$default) {
            $result['warnings'][] = 'no_default_profile';
        }
        $admins = allstat_fetch_all($pdo, "SELECT DISTINCT u.id, u.name, u.email, u.locale FROM allstat_users u
            JOIN allstat_notify_subscriptions s ON s.user_id = u.id AND s.domain_id IS NULL AND s.message_type = ?
            WHERE u.is_active = 1 AND u.role = 'admin' ORDER BY u.id", [ALLSTAT_NOTIFY_SYSTEM]);
        foreach ($admins as $admin) {
            if ($default) {
                $plans[] = ['email', (int) $default['id'], $admin, []];
            } else {
                $result['skipped']++;
            }
        }
    } else {
        $requested = array_values(array_unique(array_map('intval', (array) ($request['domain_ids'] ?? []))));
        if (count($requested) > ALLSTAT_OUTBOX_MAX_DOMAINS) {
            $result['warnings'][] = 'too_many_domains';
        }
        $domains = allstat_notify_domains_by_id($pdo, array_slice($requested, 0, ALLSTAT_OUTBOX_MAX_DOMAINS));
        if (!$domains) {
            return $result;
        }
        $ids = array_keys($domains);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $routes = allstat_delivery_routes($pdo);

        // E-mail: odběratelé typu u těchto webů, kteří k webu mají přístup; po skupinách webů se stejným profilem.
        $rows = allstat_fetch_all($pdo, "SELECT s.domain_id, u.id, u.name, u.email, u.locale, u.role, u.domain_access
            FROM allstat_notify_subscriptions s JOIN allstat_users u ON u.id = s.user_id
            WHERE s.message_type = ? AND s.domain_id IN ($in) AND u.is_active = 1 ORDER BY u.id, s.domain_id", [$type, ...$ids]);
        $byUser = [];
        foreach ($rows as $row) {
            $byUser[(int) $row['id']]['user'] = $row;
            $byUser[(int) $row['id']]['domains'][] = (int) $row['domain_id'];
        }
        foreach ($byUser as $item) {
            $user = $item['user'];
            $access = allstat_user_domain_ids($pdo, $user);
            $groups = [];
            foreach ($item['domains'] as $domainId) {
                if ($access !== null && !in_array($domainId, $access, true)) {
                    continue;
                }
                $profileId = $routes[$domainId]['email'] ?? null;
                if ($profileId === null || !isset($profiles[$profileId])) {
                    $profileId = $default ? (int) $default['id'] : 0;
                }
                if ($profileId === 0) {
                    $result['skipped']++;
                    $result['warnings'][] = 'no_default_profile';
                    continue;
                }
                $groups[$profileId][] = $domainId;
            }
            foreach ($groups as $profileId => $groupDomains) {
                $plans[] = ['email', $profileId, $user, $groupDomains];
            }
        }

        // Webhooky: každý webhook jednu zprávu za své weby z tohoto zařazení.
        $hooks = [];
        foreach ($ids as $domainId) {
            foreach ($routes[$domainId]['webhooks'] ?? [] as $profileId => $types) {
                if (in_array($type, $types, true) && isset($profiles[$profileId])) {
                    $hooks[$profileId][] = $domainId;
                }
            }
        }
        foreach ($hooks as $profileId => $groupDomains) {
            $plans[] = ['webhook', $profileId, null, $groupDomains];
        }
    }

    $insert = $pdo->prepare('INSERT IGNORE INTO allstat_outbox (message_type, channel, profile_id, user_id, domain_id, domain_ids, locale, subject, message_json, dedupe_hash, status, attempts, next_attempt_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', 0, ?, ?)');
    $now = allstat_delivery_now();
    foreach ($plans as [$channel, $profileId, $user, $groupDomains]) {
        $locale = $user !== null && isset(ALLSTAT_LOCALES[(string) ($user['locale'] ?? '')]) ? (string) $user['locale'] : (isset(ALLSTAT_LOCALES[$appLocale]) ? $appLocale : 'cs');
        $context = [
            'channel' => $channel,
            'locale' => $locale,
            'type' => $type,
            'domains' => array_values(array_intersect_key($domains, array_flip($groupDomains))),
            'user' => $user !== null ? ['id' => (int) $user['id'], 'name' => (string) $user['name'], 'email' => (string) $user['email'], 'locale' => $locale, 'role' => (string) ($user['role'] ?? 'user')] : null,
            'profile_id' => (int) $profileId,
            'app_url' => $appUrl,
        ];
        $message = allstat_notify_render($render, $context);
        if ($message === null) {
            $result['skipped']++;
            continue;
        }
        $scope = $groupDomains;
        sort($scope);
        $dedupe = $key !== '' ? hash('sha256', implode('|', [$key, $type, $channel, $profileId, $user !== null ? (int) $user['id'] : 0, implode(',', $scope)])) : null;
        $insert->execute([
            $type, $channel, $profileId, $user !== null ? (int) $user['id'] : null, $groupDomains[0] ?? null,
            $groupDomains ? implode(',', $groupDomains) : null, $locale, $message['subject'],
            (string) json_encode($message + ['domains' => $context['domains']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            $dedupe, $now, $now,
        ]);
        $insert->rowCount() > 0 ? $result['queued']++ : $result['duplicates']++;
    }
    $result['warnings'] = array_values(array_unique($result['warnings']));

    return $result;
}

/* ===================== Odeslání fronty ===================== */

/** Okna limitů profilu: list<[sekundy, nejvýš zpráv]>. Teams 4 za sekundu, 60 za 30 s, 100 za hodinu (s rezervou). */
function allstat_delivery_rate_windows(array $profile): array
{
    return match ((string) $profile['kind']) {
        'teams' => [[300, 20], [3600, 90]],
        'slack' => [[60, 30]],
        'discord' => [[60, 25]],
        'webhook' => [[60, 30]],
        default => (int) ($profile['hourly_limit'] ?? 0) > 0 ? [[3600, (int) $profile['hourly_limit']]] : [],
    };
}

function allstat_outbox_rate_ok(PDO $pdo, array $profile): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM allstat_outbox WHERE profile_id = ? AND last_attempt_at >= ?');
    foreach (allstat_delivery_rate_windows($profile) as [$seconds, $max]) {
        $statement->execute([(int) $profile['id'], (new DateTimeImmutable('-' . $seconds . ' seconds'))->format('Y-m-d H:i:s')]);
        if ((int) $statement->fetchColumn() >= $max) {
            return false;
        }
    }

    return true;
}

/**
 * Může příjemce zprávu dostat: účet aktivní a pořád vidí všechny její weby; u typů po webech musí mít aspoň jeden
 * z nich pořád zapnutý. Sloučená zpráva se po zařazení nepřepisuje: odejde celá, když uživatel aspoň jeden její web
 * odebírá, a zruší se celá, když ztratil přístup k některému z nich (neuvidí data webu, ke kterému už nesmí).
 * Vrací null, nebo důvod zrušení.
 */
function allstat_outbox_recipient_problem(PDO $pdo, array $item, ?array $user): ?string
{
    if (!$user || (int) $user['is_active'] !== 1) {
        return t('Účet příjemce je vypnutý nebo smazaný.');
    }
    if ($item['message_type'] === ALLSTAT_NOTIFY_SYSTEM) {
        return $user['role'] === 'admin' ? null : t('Příjemce už není správce.');
    }
    $domainIds = array_values(array_filter(array_map('intval', explode(',', (string) ($item['domain_ids'] ?? '')))));
    $access = allstat_user_domain_ids($pdo, $user);
    if ($access !== null && array_diff($domainIds, $access) !== []) {
        return t('Příjemce už nemá přístup ke všem webům zprávy.');
    }
    if (in_array($item['message_type'], ALLSTAT_NOTIFY_TYPES, true) && $domainIds) {
        $count = (int) allstat_fetch_one($pdo, 'SELECT COUNT(*) AS n FROM allstat_notify_subscriptions WHERE user_id = ? AND message_type = ? AND domain_id IN (' . implode(',', array_fill(0, count($domainIds), '?')) . ')', [(int) $user['id'], $item['message_type'], ...$domainIds])['n'];
        if ($count === 0) {
            return t('Příjemce odběr vypnul.');
        }
    }

    return null;
}

/**
 * Webhook zprávy po webech je pořád přiřazený ke všem jejím webům pro tento typ, jinak se zpráva zruší (přiřazení je
 * u webhooku zároveň oprávnění: odpojený web už do kanálu nesmí, stejně jako e-mail při ztrátě přístupu).
 */
function allstat_outbox_webhook_problem(PDO $pdo, array $item): ?string
{
    $domainIds = array_values(array_filter(array_map('intval', explode(',', (string) ($item['domain_ids'] ?? '')))));
    if (!in_array($item['message_type'], ALLSTAT_NOTIFY_TYPES, true) || !$domainIds) {
        return null;
    }
    $count = (int) allstat_fetch_one($pdo, 'SELECT COUNT(DISTINCT domain_id) AS n FROM allstat_domain_webhooks WHERE profile_id = ? AND message_type = ? AND domain_id IN (' . implode(',', array_fill(0, count($domainIds), '?')) . ')', [(int) $item['profile_id'], $item['message_type'], ...$domainIds])['n'];

    return $count < count(array_unique($domainIds)) ? t('Webhook už není přiřazený k webům zprávy.') : null;
}

/**
 * Chyba, která by stejně postihla i další zprávy profilu (spojení, DNS, TLS, přihlášení, odesílatel, limit služby,
 * zrušený webhook): zbytek běhu profil přeskočí a jeho další zprávy počkají do dalšího pokusu zkoušené zprávy
 * (při výpadku každý běh zkusí jen jednu).
 */
function allstat_outbox_profile_blocked(array $profile, array $result): bool
{
    $code = (string) ($result['code'] ?? '');
    if (!empty($result['ok']) || $code === 'message') {
        return false;
    }
    if (allstat_delivery_is_email_kind((string) $profile['kind'])) {
        return $code !== 'recipient' && !($code === 'data' && empty($result['retry']));
    }

    return !in_array((int) ($result['status'] ?? 0), [400, 413, 422], true);
}

/**
 * Odešle dávku čekajících zpráv (cron po syncu). Respektuje pozastavení na jiném otisku instalace, limity profilů
 * a opakování (3 pokusy s prodlužujícím se odstupem).
 *
 * @return array{sent: int, failed: int, retry: int, cancelled: int, paused: int, limited: int, deferred: int, locked?: bool}
 */
function allstat_outbox_process(PDO $pdo, array $config, int $maxMessages = 40, int $maxSeconds = 60): array
{
    $stats = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'cancelled' => 0, 'paused' => 0, 'limited' => 0, 'deferred' => 0];
    // Zámek platí pro celý server MySQL: název nese databázi, aby se dvě instalace na jednom serveru neblokovaly.
    $lock = $pdo->quote('allstat_outbox_' . substr(md5((string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 12));
    if ((int) $pdo->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) {
        return $stats + ['locked' => true];
    }
    $startedAt = microtime(true);
    try {
        $now = allstat_delivery_now();
        // Zpráva rozpracovaná při pádu skriptu: zpět do fronty, po vyčerpání pokusů jako neodeslaná.
        $stuck = (new DateTimeImmutable('-' . ALLSTAT_OUTBOX_STUCK_MINUTES . ' minutes'))->format('Y-m-d H:i:s');
        $pdo->prepare("UPDATE allstat_outbox SET status = IF(attempts >= ?, 'failed', 'pending'), last_error = ? WHERE status = 'sending' AND claimed_at < ?")
            ->execute([ALLSTAT_OUTBOX_MAX_ATTEMPTS, t('Odeslání se přerušilo (skript skončil uprostřed).'), $stuck]);
        $expired = (new DateTimeImmutable('-' . ALLSTAT_OUTBOX_EXPIRE_HOURS . ' hours'))->format('Y-m-d H:i:s');
        $expire = $pdo->prepare("UPDATE allstat_outbox SET status = 'cancelled', last_error = ? WHERE status = 'pending' AND created_at < ?");
        $expire->execute([t('Zpráva neodešla do {hours} hodin, propadla.', ['hours' => ALLSTAT_OUTBOX_EXPIRE_HOURS]), $expired]);
        $stats['cancelled'] += $expire->rowCount();

        $fingerprint = allstat_delivery_fingerprint();
        $appUrl = allstat_notify_app_url($pdo);
        $listUnsubscribe = allstat_delivery_list_unsubscribe($pdo);
        $profiles = [];
        $skip = []; // profily, jejichž zprávy teď čekají: pozastavené na tomto otisku nebo na limitu
        $paused = [];
        foreach (allstat_fetch_all($pdo, 'SELECT * FROM allstat_delivery_profiles') as $profile) {
            $profiles[(int) $profile['id']] = $profile;
            if (!allstat_delivery_profile_confirmed($profile, $fingerprint)) {
                $paused[(int) $profile['id']] = true;
            }
        }
        // Potvrzení platí pro celou instalaci: dokud na tomto otisku čeká aspoň jeden profil (kopie DB, přestěhování),
        // neodchází nic, ani přes profil založený až tady (na kopii by jím dostali zprávy skuteční odběratelé).
        if ($paused) {
            $paused = array_fill_keys(array_keys($profiles), true);
            $skip = $paused;
        }
        $claim = $pdo->prepare("UPDATE allstat_outbox SET status = 'sending', attempts = attempts + 1, claimed_at = ?, last_attempt_at = ? WHERE id = ? AND status = 'pending'");
        $cancel = $pdo->prepare("UPDATE allstat_outbox SET status = 'cancelled', last_error = ? WHERE id = ?");
        $limited = [];
        $blocked = [];
        $postpone = $pdo->prepare("UPDATE allstat_outbox SET next_attempt_at = GREATEST(next_attempt_at, ?) WHERE profile_id = ? AND status = 'pending'");
        $processed = 0;
        $lastWebhookAt = [];
        $seen = [];

        // Po stránkách a bez čekajících profilů, aby zprávy jednoho pozastaveného nebo limitovaného profilu nezablokovaly ostatní.
        for ($page = 0; $page < 50; $page++) {
            $sql = "SELECT * FROM allstat_outbox WHERE status = 'pending' AND next_attempt_at <= ?";
            $params = [$now];
            if ($skip) {
                $sql .= ' AND (profile_id IS NULL OR profile_id NOT IN (' . implode(',', array_fill(0, count($skip), '?')) . '))';
                array_push($params, ...array_keys($skip));
            }
            $items = array_values(array_filter(allstat_fetch_all($pdo, $sql . ' ORDER BY next_attempt_at ASC, id ASC LIMIT 50', $params), static fn (array $i): bool => !isset($seen[(int) $i['id']])));
            if (!$items) {
                break;
            }
            foreach ($items as $item) {
                $seen[(int) $item['id']] = true;
                if ($processed >= $maxMessages || microtime(true) - $startedAt >= $maxSeconds) {
                    break 2;
                }
                $profileId = (int) ($item['profile_id'] ?? 0);
                $profile = $profiles[$profileId] ?? null;
                if (!$profile) {
                    $cancel->execute([t('Profil odesílání byl smazán.'), (int) $item['id']]);
                    $stats['cancelled']++;
                    continue;
                }
                if (isset($skip[$profileId])) {
                    continue;
                }
                if (!allstat_outbox_rate_ok($pdo, $profile)) {
                    $limited[$profileId] = true;
                    $skip[$profileId] = true;
                    continue 2; // další stránka už bez tohoto profilu
                }
                $result = allstat_outbox_send_one($pdo, $config, $profile, $item, $appUrl, $claim, $cancel, $lastWebhookAt, $stats, $listUnsubscribe);
                if ($result === null) {
                    continue;
                }
                $processed++;
                if (allstat_outbox_profile_blocked($profile, $result)) {
                    $blocked[$profileId] = true;
                    $skip[$profileId] = true;
                    // Ostatní zprávy profilu počkají do dalšího pokusu zkoušené zprávy (u HTTP 429 podle Retry-After), aby každý
                    // další běh při výpadku zkusil jen jednu zprávu a nespotřebovával pokusy ostatních.
                    $tried = allstat_fetch_one($pdo, 'SELECT status, next_attempt_at FROM allstat_outbox WHERE id = ?', [(int) $item['id']]);
                    $until = ($tried['status'] ?? '') === 'pending' ? (string) $tried['next_attempt_at'] : (new DateTimeImmutable('+' . ALLSTAT_OUTBOX_BACKOFF[1] . ' seconds'))->format('Y-m-d H:i:s');
                    $postpone->execute([$until, $profileId]);
                    continue 2; // další stránka už bez tohoto profilu
                }
            }
        }
        // Čekající zprávy profilů, na které v tomto běhu nedošlo (zpráva zkoušená teď a čekající na další pokus je v retry).
        $waiting = static function (array $ids) use ($pdo, $now): int {
            if (!$ids) {
                return 0;
            }

            return (int) allstat_fetch_one($pdo, "SELECT COUNT(*) AS n FROM allstat_outbox WHERE status = 'pending' AND (last_attempt_at IS NULL OR last_attempt_at < ?) AND profile_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', [$now, ...array_keys($ids)])['n'];
        };
        $stats['paused'] = $waiting($paused);
        $stats['limited'] = $waiting($limited);
        $stats['deferred'] = $waiting($blocked);
        if ($stats['paused'] > 0) {
            allstat_delivery_note_unconfirmed($pdo, $fingerprint);
            $stats['notice'] = t('Odesílání je pozastavené: AllStat tu běží na jiném počítači nebo v jiné složce, než kde byly profily nastavené. Potvrď odesílání na stránce Odesílání, nebo jde-li o kopii databáze, nic nedělej.');
        }
        allstat_set_setting($pdo, 'delivery.last_run', allstat_delivery_now());
        allstat_set_setting($pdo, 'delivery.last_run_summary', (string) json_encode($stats));
    } finally {
        $pdo->query("SELECT RELEASE_LOCK($lock)");
    }

    return $stats;
}

/**
 * Jedna zpráva z fronty: kontrola příjemce, převzetí (status sending), odeslání a zápis výsledku.
 * Vrací výsledek odeslání, nebo null, když se o odeslání nepokusila (zrušená nebo převzatá jiným během).
 */
function allstat_outbox_send_one(PDO $pdo, array $config, array $profile, array $item, string $appUrl, PDOStatement $claim, PDOStatement $cancel, array &$lastWebhookAt, array &$stats, bool $listUnsubscribe = false): ?array
{
    $profileId = (int) $profile['id'];
    $user = null;
    if ($item['channel'] === 'email') {
        $user = allstat_fetch_one($pdo, 'SELECT id, name, email, role, domain_access, is_active FROM allstat_users WHERE id = ?', [(int) $item['user_id']]);
        $problem = allstat_outbox_recipient_problem($pdo, $item, $user);
    } else {
        $problem = allstat_outbox_webhook_problem($pdo, $item);
    }
    if ($problem !== null) {
        $cancel->execute([$problem, (int) $item['id']]);
        $stats['cancelled']++;

        return null;
    }
    $stamp = allstat_delivery_now();
    $claim->execute([$stamp, $stamp, (int) $item['id']]);
    if ($claim->rowCount() !== 1) {
        return null; // mezitím ji převzal jiný běh nebo ji správce zrušil
    }
    $attempt = (int) $item['attempts'] + 1;
    // Webhooky stejného profilu nejvýš 4 za sekundu (Teams), s rezervou.
    if ($item['channel'] === 'webhook' && isset($lastWebhookAt[$profileId]) && ($wait = 0.3 - (microtime(true) - $lastWebhookAt[$profileId])) > 0) {
        usleep((int) ($wait * 1000000));
    }
    $result = allstat_outbox_send_item($config, $profile, $item, $user, $appUrl, $listUnsubscribe);
    if ($item['channel'] === 'webhook') {
        $lastWebhookAt[$profileId] = microtime(true);
    }
    try {
        allstat_outbox_finish($pdo, (int) $item['id'], $attempt, $result);
    } catch (Throwable $exception) {
        // Výsledek se nezapsal (spojení s DB po dlouhém odeslání): zpráva se po 15 minutách vrátí do fronty a může odejít
        // podruhé (doručení aspoň jednou). Běh končí, další dotazy by selhaly stejně.
        error_log('AllStat delivery: výsledek zprávy ' . (int) $item['id'] . ' se nezapsal (' . ($result['ok'] ? 'odesláno' : 'neodesláno') . '): ' . $exception->getMessage());
        throw $exception;
    }
    if ($result['ok']) {
        $stats['sent']++;
    } elseif (!empty($result['retry']) && $attempt < ALLSTAT_OUTBOX_MAX_ATTEMPTS) {
        $stats['retry']++;
    } else {
        $stats['failed']++;
    }

    return $result;
}

/** Zapíše výsledek pokusu: odesláno, další pokus později, nebo konečně neodesláno. */
function allstat_outbox_finish(PDO $pdo, int $id, int $attempt, array $result): void
{
    $error = mb_substr((string) ($result['error'] ?? ''), 0, 500);
    if (!empty($result['ok'])) {
        $pdo->prepare("UPDATE allstat_outbox SET status = 'sent', sent_at = ?, last_error = NULL, claimed_at = NULL WHERE id = ?")->execute([allstat_delivery_now(), $id]);
    } elseif (!empty($result['retry']) && $attempt < ALLSTAT_OUTBOX_MAX_ATTEMPTS) {
        $delay = max((int) ($result['retry_after'] ?? 0), ALLSTAT_OUTBOX_BACKOFF[$attempt] ?? 3600);
        $next = (new DateTimeImmutable('+' . min($delay, 86400) . ' seconds'))->format('Y-m-d H:i:s');
        $pdo->prepare("UPDATE allstat_outbox SET status = 'pending', next_attempt_at = ?, last_error = ?, claimed_at = NULL WHERE id = ?")->execute([$next, $error, $id]);
    } else {
        $pdo->prepare("UPDATE allstat_outbox SET status = 'failed', last_error = ?, claimed_at = NULL WHERE id = ?")->execute([$error, $id]);
    }
}

/**
 * Sestaví a odešle jednu zprávu z fronty v jazyce příjemce.
 *
 * @return array{ok: bool, error: string, retry: bool, retry_after?: int}
 */
function allstat_outbox_send_item(array $config, array $profile, array $item, ?array $user, string $appUrl = '', bool $listUnsubscribe = false): array
{
    $message = json_decode((string) $item['message_json'], true);
    if (!is_array($message)) {
        return ['ok' => false, 'error' => t('Zpráva ve frontě je poškozená.'), 'retry' => false, 'code' => 'message'];
    }
    $previous = allstat_locale();
    allstat_locale(isset(ALLSTAT_LOCALES[(string) $item['locale']]) ? (string) $item['locale'] : 'cs');
    try {
        $footer = allstat_notify_footer((string) $item['message_type'], $appUrl);
        if ($item['channel'] === 'email') {
            $headers = $listUnsubscribe && $appUrl !== '' && $item['message_type'] !== ALLSTAT_NOTIFY_TEST
                ? ['List-Unsubscribe' => '<' . $appUrl . '/admin/notifications.php>']
                : [];

            return allstat_delivery_send_email($config, $profile, (string) $user['email'], (string) $user['name'], $message, $footer, $headers);
        }

        return allstat_delivery_send_webhook($config, $profile, $message, $footer, (string) $item['message_type']);
    } catch (Throwable $exception) {
        return ['ok' => false, 'error' => allstat_delivery_safe_error($exception->getMessage()), 'retry' => true];
    } finally {
        allstat_locale($previous);
    }
}

/**
 * Přidávat do e-mailů hlavičku List-Unsubscribe (Gmail a Outlook ukážou Odhlásit, odkaz vede na Moje upozornění)?
 * Výchozí ano, správce vypne v Odesílání (nastavení delivery.list_unsubscribe).
 */
function allstat_delivery_list_unsubscribe(PDO $pdo): bool
{
    return (string) allstat_setting($pdo, 'delivery.list_unsubscribe', '1') !== '0';
}

/** Patička zprávy podle typu (v aktuálním jazyce). */
function allstat_notify_footer(string $type, string $appUrl): string
{
    $where = $appUrl !== '' ? t('Poslal AllStat ({url}).', ['url' => $appUrl]) : t('Poslal AllStat.');
    $why = match ($type) {
        ALLSTAT_NOTIFY_SYSTEM => t('Dostáváš ji, protože máš jako správce zapnuté systémové zprávy.'),
        ALLSTAT_NOTIFY_TEST => t('Zkušební zpráva profilu odesílání.'),
        default => t('Dostáváš ji, protože máš u těchto webů zapnutý tento typ zpráv. Změníš to v AllStatu, v nabídce účtu, Moje upozornění.'),
    };

    return $where . ' ' . $why;
}

/* ===================== Zkušební zpráva ===================== */

/**
 * Pošle zkušební zprávu hned (jediné odesílání ve webovém požadavku): e-mail přihlášenému správci, webhook do kanálu.
 * Otisk instalace se tu nekontroluje, zprávu dostane jen sám správce nebo kanál, který právě nastavuje.
 *
 * @return array{ok: bool, message: string, warnings: list<string>}
 */
function allstat_delivery_test_profile(PDO $pdo, array $config, array $profile, array $admin): array
{
    $warnings = allstat_delivery_is_email_kind((string) $profile['kind']) ? allstat_delivery_sender_warnings($profile) : [];
    if (!empty($profile['last_test_at']) && strtotime((string) $profile['last_test_at']) > time() - 10) {
        return ['ok' => false, 'message' => t('Zkušební zprávu jde poslat nejvýš jednou za 10 sekund.'), 'warnings' => $warnings];
    }
    $appUrl = allstat_notify_app_url($pdo);
    $message = allstat_notify_normalize_message([
        'subject' => t('AllStat: zkušební zpráva profilu {name}', ['name' => $profile['name']]),
        'intro' => t('Tahle zpráva ověřuje profil odesílání {name}. Když ji vidíš, odesílání funguje.', ['name' => $profile['name']]),
        'sections' => [['heading' => t('Profil'), 'lines' => array_values(array_filter([
            t('Typ: {kind}', ['kind' => allstat_delivery_kind_labels()[$profile['kind']] ?? $profile['kind']]),
            allstat_delivery_is_email_kind((string) $profile['kind']) ? t('Odesílatel: {from}', ['from' => $profile['from_email']]) : '',
            t('Odesláno: {date}', ['date' => allstat_date_label(time(), true)]),
        ]))]],
        'link' => $appUrl !== '' ? ['url' => $appUrl . '/admin/delivery.php', 'label' => t('Otevřít Odesílání')] : null,
    ]);
    $footer = allstat_notify_footer(ALLSTAT_NOTIFY_TEST, $appUrl);
    $isEmail = allstat_delivery_is_email_kind((string) $profile['kind']);
    try {
        $result = $isEmail
            ? allstat_delivery_send_email($config, $profile, (string) $admin['email'], (string) $admin['name'], $message, $footer)
            : allstat_delivery_send_webhook($config, $profile, $message, $footer, ALLSTAT_NOTIFY_TEST);
    } catch (Throwable $exception) {
        $result = ['ok' => false, 'error' => allstat_delivery_safe_error($exception->getMessage()), 'retry' => false];
    }
    $text = $result['ok']
        ? ($isEmail ? t('Zkušební e-mail odešel na {email}. Zkontroluj doručenou poštu i spam.', ['email' => $admin['email']]) : t('Zkušební zpráva odešla do webhooku.'))
        : (string) $result['error'];
    allstat_delivery_record_test($pdo, (int) $profile['id'], (bool) $result['ok'], $text);

    // Záznam ve frontě: test se počítá do limitů profilu a je vidět v přehledu zpráv.
    $now = allstat_delivery_now();
    $pdo->prepare("INSERT INTO allstat_outbox (message_type, channel, profile_id, user_id, locale, subject, message_json, status, attempts, next_attempt_at, last_attempt_at, sent_at, last_error, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)")->execute([
        ALLSTAT_NOTIFY_TEST, $isEmail ? 'email' : 'webhook', (int) $profile['id'], $isEmail ? (int) $admin['id'] : null, allstat_locale(),
        $message['subject'], (string) json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $result['ok'] ? 'sent' : 'failed', $now, $now, $result['ok'] ? $now : null, $result['ok'] ? null : mb_substr($text, 0, 500), $now,
    ]);
    allstat_audit($pdo, (int) $admin['id'], null, 'delivery_profile_tested', 'id=' . (int) $profile['id'] . ' ok=' . ($result['ok'] ? 1 : 0));

    return ['ok' => (bool) $result['ok'], 'message' => $text, 'warnings' => $warnings];
}

/**
 * Upozornění k odesílateli e-mailového profilu (bez sítě): doména odesílatele jiná než doména SMTP účtu, Gmail
 * a Microsoft 365 s heslem, PHP mail() bez kontroly.
 *
 * @return list<string>
 */
function allstat_delivery_sender_warnings(array $profile): array
{
    $warnings = [];
    $fromDomain = strtolower((string) substr(strrchr((string) $profile['from_email'], '@') ?: '', 1));
    $user = strtolower((string) ($profile['smtp_user'] ?? ''));
    $host = strtolower((string) ($profile['smtp_host'] ?? ''));
    if ($profile['kind'] === 'smtp' && str_contains($user, '@')) {
        $userDomain = (string) substr(strrchr($user, '@') ?: '', 1);
        if ($fromDomain !== '' && $userDomain !== '' && $fromDomain !== $userDomain && !str_ends_with($fromDomain, '.' . $userDomain) && !str_ends_with($userDomain, '.' . $fromDomain)) {
            $warnings[] = t('Adresa odesílatele (@{from}) nepatří k SMTP účtu (@{user}). Bez záznamů SPF, DKIM a DMARC pro {from}, které tento server povolují, skončí zprávy ve spamu nebo je server odmítne.', ['from' => $fromDomain, 'user' => $userDomain]);
        }
    }
    if (preg_match('/(^|\.)(gmail|googlemail)\.com$/', $host) === 1 || $host === 'smtp.gmail.com') {
        $warnings[] = t('Gmail: místo hesla k účtu použij heslo aplikace (účet Google, Zabezpečení, Hesla aplikací, vyžaduje dvoufázové ověření). Přihlášení přes OAuth2 AllStat zatím neumí.');
    }
    if (preg_match('/(office365|outlook)\.com$/', $host) === 1) {
        $warnings[] = t('Microsoft 365 a Outlook.com přihlášení heslem přes SMTP (základní ověření) postupně vypínají. Když test skončí chybou přihlášení, použij SMTP hostingu nebo transakční službu (Ecomail, Brevo, Mailgun, Amazon SES). OAuth2 přijde později.');
    }
    if ($profile['kind'] === 'smtp' && ($profile['smtp_security'] ?? '') === 'none' && $user !== '' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        $warnings[] = t('Šifrování je vypnuté: uživatel a heslo jdou sítí nešifrovaně. Použij SSL/TLS (port 465) nebo STARTTLS (port 587).');
    }
    if ($profile['kind'] === 'mail') {
        $warnings[] = t('PHP mail() předá zprávu poštovnímu serveru hostingu, úspěch znamená jen převzetí, ne doručení. Zkontroluj, že zkušební e-mail opravdu přišel (i ve spamu).');
    }

    return $warnings;
}

/**
 * DNS záznamy domény odesílatele (SPF, DMARC) pro výsledek testu: jen informace, DKIM bez selektoru ověřit nejde.
 *
 * @return list<array{ok: bool, text: string}>
 */
function allstat_delivery_sender_dns(string $fromEmail): array
{
    $domain = strtolower((string) substr(strrchr($fromEmail, '@') ?: '', 1));
    if ($domain === '' || !function_exists('dns_get_record')) {
        return [];
    }
    $txt = static function (string $name): array {
        $records = @dns_get_record($name, DNS_TXT);

        return is_array($records) ? array_map(static fn (array $r): string => (string) ($r['txt'] ?? implode('', (array) ($r['entries'] ?? []))), $records) : [];
    };
    $spf = array_values(array_filter($txt($domain), static fn (string $t): bool => stripos($t, 'v=spf1') === 0));
    $dmarc = array_values(array_filter($txt('_dmarc.' . $domain), static fn (string $t): bool => stripos($t, 'v=DMARC1') === 0));

    return [
        $spf ? ['ok' => true, 'text' => t('SPF pro {domain}: {record}', ['domain' => $domain, 'record' => mb_substr($spf[0], 0, 200)])]
            : ['ok' => false, 'text' => t('SPF pro {domain} chybí: servery příjemců nepoznají, kdo smí za doménu posílat.', ['domain' => $domain])],
        $dmarc ? ['ok' => true, 'text' => t('DMARC pro {domain}: {record}', ['domain' => $domain, 'record' => mb_substr($dmarc[0], 0, 200)])]
            : ['ok' => false, 'text' => t('DMARC pro {domain} chybí. Gmail a Yahoo ho u hromadných odesílatelů vyžadují.', ['domain' => $domain])],
    ];
}

/** Přehled fronty pro správu: počty podle stavu a posledních N zpráv (bez obsahu). */
function allstat_outbox_overview(PDO $pdo, int $limit = 50): array
{
    $counts = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'cancelled' => 0];
    foreach (allstat_fetch_all($pdo, 'SELECT status, COUNT(*) AS n FROM allstat_outbox GROUP BY status') as $row) {
        $counts[(string) $row['status']] = (int) $row['n'];
    }
    $items = allstat_fetch_all($pdo, 'SELECT o.id, o.message_type, o.channel, o.profile_id, o.user_id, o.domain_ids, o.subject, o.status, o.attempts, o.next_attempt_at,
            o.sent_at, o.last_error, o.created_at, p.name AS profile_name, p.kind AS profile_kind, u.name AS user_name, u.email AS user_email
        FROM allstat_outbox o
        LEFT JOIN allstat_delivery_profiles p ON p.id = o.profile_id
        LEFT JOIN allstat_users u ON u.id = o.user_id
        ORDER BY o.id DESC LIMIT ' . max(1, min(500, $limit)));

    return ['counts' => $counts, 'items' => $items];
}

/** Ruční zásah do fronty ze správy: znovu zkusit neodeslanou, nebo zrušit čekající. */
function allstat_outbox_admin_action(PDO $pdo, ?int $actorId, int $id, string $action): array
{
    if ($action === 'retry') {
        $statement = $pdo->prepare("UPDATE allstat_outbox SET status = 'pending', attempts = 0, next_attempt_at = ?, created_at = ?, last_error = NULL WHERE id = ? AND status IN ('failed', 'cancelled') AND message_type <> ?");
        $statement->execute([allstat_delivery_now(), allstat_delivery_now(), $id, ALLSTAT_NOTIFY_TEST]);
        $ok = $statement->rowCount() === 1;
        $message = $ok ? t('Zpráva je znovu ve frontě, odejde při příštím běhu cronu.') : t('Tuto zprávu znovu odeslat nejde.');
    } else {
        $statement = $pdo->prepare("UPDATE allstat_outbox SET status = 'cancelled', last_error = ? WHERE id = ? AND status = 'pending'");
        $statement->execute([t('Zrušeno ve správě.'), $id]);
        $ok = $statement->rowCount() === 1;
        $message = $ok ? t('Zpráva byla zrušena.') : t('Zrušit jde jen čekající zprávu.');
    }
    if ($ok) {
        allstat_audit($pdo, $actorId, null, 'delivery_outbox_' . $action, 'id=' . $id);
    }

    return ['ok' => $ok, 'message' => $message];
}
