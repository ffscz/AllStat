<?php

/**
 * E-mailový marketing (Leadhub, Ecomail): společné ukládání a čtení dat kampaní.
 *
 * email_campaigns: jedna řada na kampaň nebo automatizaci s celoživotními čísly, sync je přepisuje.
 *   kind: campaign (jednorázová kampaň), ab (A/B test), sms, automation, sms_automation, popup.
 *   metric_date: den odeslání, u automatizace a popupu den založení.
 * email_campaign_orders: objednávky připsané kampaním (Leadhub). Místo čísla objednávky jen otisk,
 *   aby šly tržby sečíst bez dvojího započtení (jedna objednávka bývá připsaná více kampaním).
 *
 * provider_metrics_daily, klíče přepočítává allstat_email_rebuild_daily z tabulek výše (dimension ''):
 *   emails_sent, delivered, unique_opens, unique_clicks, unsubscribes, bounces, spam_complaints:
 *     jednorázové e-mailové kampaně (campaign, ab) podle dne odeslání, celoživotní čísla kampaně;
 *   orders, revenue: Leadhub připsané objednávky podle dne objednávky, každá jednou;
 *     Ecomail konverze jednorázových kampaní podle dne odeslání.
 * Denní snímky, stav k datu, NESČÍTAT (allstat_email_snapshot):
 *   subscribers (největší list), list_subscribed, list_unsubscribed, list_total (dimension = název listu),
 *   segment_users (dimension = segment), automation_sent_total (odesláno všemi automatizacemi od začátku).
 */

require_once __DIR__ . '/crypto.php';

/** Jednorázově odeslané e-maily: sčítají se do denních metrik a měr (SMS ne, neměla by otevření a zkreslila by míry). */
const ALLSTAT_EMAIL_SEND_KINDS = ['campaign', 'ab'];
/** Všechna jednorázová odeslání (den odeslání, výpis kampaní), včetně SMS. */
const ALLSTAT_EMAIL_ONE_OFF_KINDS = ['campaign', 'ab', 'sms'];
/** Kampaně mladší než tolik dní se obnovují při každém běhu (atribuce objednávek je nejvýš 30 dní), starší jednou za REFRESH_DAYS. */
const ALLSTAT_EMAIL_RECENT_DAYS = 45;
const ALLSTAT_EMAIL_REFRESH_DAYS = 7;
/** Položka obnovená před méně než tolika minutami se znovu nestahuje: „Stáhnout historii“ volá běhy za sebou, dokud něco zbývá. */
const ALLSTAT_EMAIL_FRESH_MINUTES = 15;
/** Odklad položky po chybě v sekundách: poprvé hodina, s každým dalším selháním dvojnásobek, nejvýš REFRESH_DAYS. */
const ALLSTAT_EMAIL_RETRY_FIRST = 3600;
const ALLSTAT_EMAIL_RETRY_MAX = 500;
/** Denní klíče, které přepočítává allstat_email_rebuild_daily. */
const ALLSTAT_EMAIL_DAILY_KEYS = ['emails_sent', 'delivered', 'unique_opens', 'unique_clicks', 'unsubscribes', 'bounces', 'spam_complaints', 'orders', 'revenue'];
/** Snímkové klíče (poslední hodnota v období, ne součet). */
const ALLSTAT_EMAIL_SNAPSHOT_KEYS = ['subscribers', 'list_subscribed', 'list_unsubscribed', 'list_total', 'segment_users', 'automation_sent_total'];
/** Sloupce email_campaigns, které smí engine zapsat. */
const ALLSTAT_EMAIL_CAMPAIGN_COLUMNS = ['kind', 'name', 'subject', 'state', 'metric_date', 'sent_at', 'utm_campaign',
    'recipients', 'delivered', 'opens', 'unique_opens', 'clicks', 'unique_clicks', 'bounces', 'spam_complaints', 'unsubscribes',
    'orders', 'revenue', 'new_orders', 'new_revenue', 'currency', 'attribution_model', 'extra_json', 'stats_at', 'orders_at'];

/**
 * Založí nebo doplní kampaň. Mění jen předané sloupce, takže základní údaje ze seznamu kampaní
 * a statistiky ze samostatného volání jdou zapisovat zvlášť.
 */
function allstat_email_campaign_upsert(PDO $pdo, array $connection, string $campaignId, array $fields): void
{
    $fields = array_intersect_key($fields, array_flip(ALLSTAT_EMAIL_CAMPAIGN_COLUMNS));
    if ($campaignId === '' || !$fields) {
        return;
    }
    foreach (['name' => 255, 'subject' => 255, 'utm_campaign' => 190, 'state' => 30, 'kind' => 20] as $col => $len) {
        if (isset($fields[$col])) {
            $fields[$col] = mb_substr((string) $fields[$col], 0, $len);
        }
    }
    $cols = array_keys($fields);
    $insertCols = array_merge(['domain_id', 'connection_id', 'campaign_id'], $cols);
    $values = array_merge([(int) $connection['domain_id'], (int) $connection['id'], mb_substr($campaignId, 0, 100)], array_values($fields));
    if (!isset($fields['metric_date'])) {
        // Nová řada potřebuje datum; u existující se nepřepíše (není v UPDATE).
        $insertCols[] = 'metric_date';
        $values[] = date('Y-m-d');
    }
    $update = implode(', ', array_map(static fn (string $c): string => "$c = VALUES($c)", $cols));
    $pdo->prepare('INSERT INTO email_campaigns (' . implode(', ', $insertCols) . ') VALUES (' . implode(', ', array_fill(0, count($insertCols), '?')) . ')
        ON DUPLICATE KEY UPDATE ' . $update)->execute($values);
}

/**
 * Časový rozpočet jednoho běhu v sekundách. Na webu krátký (proxy hostingu často utne požadavek po 100 s
 * a „Stáhnout historii“ se stejně volá znovu, dokud něco zbývá), v cronu delší, ale ne neomezený: cron projde
 * všechna napojení za sebou a sdílený hosting dlouhé procesy ukončuje. Co nestihne, dožene další běh.
 */
function allstat_email_time_budget(): int
{
    return PHP_SAPI === 'cli' ? 300 : 80;
}

/** Uložené kampaně napojení: campaign_id => řada (kvůli rozhodnutí, co znovu stáhnout). */
function allstat_email_campaigns_known(PDO $pdo, int $connectionId): array
{
    $out = [];
    foreach (allstat_fetch_all($pdo, 'SELECT campaign_id, kind, state, metric_date, stats_at, orders_at, recipients FROM email_campaigns WHERE connection_id = ?', [$connectionId]) as $row) {
        $out[(string) $row['campaign_id']] = $row;
    }
    foreach (allstat_email_retry_get($pdo, $connectionId) as $id => $entry) {
        if (isset($out[(string) $id])) {
            $out[(string) $id]['retry_until'] = (int) ($entry[0] ?? 0);
        }
    }

    return $out;
}

/** Odklady položek po chybě: [campaign_id => [odloženo do (unix), počet selhání za sebou]]. */
function allstat_email_retry_get(PDO $pdo, int $connectionId): array
{
    $row = allstat_fetch_one($pdo, 'SELECT setting_value FROM allstat_settings WHERE setting_key = ?', ['email.retry.' . $connectionId]);
    $map = json_decode((string) ($row['setting_value'] ?? ''), true);

    return is_array($map) ? $map : [];
}

/** Odkladů je nejvýš RETRY_MAX (setting_value je TEXT), přebytek s nejbližším koncem odkladu odpadne. */
function allstat_email_retry_put(PDO $pdo, int $connectionId, array $map): void
{
    if (count($map) > ALLSTAT_EMAIL_RETRY_MAX) {
        uasort($map, static fn (array $a, array $b): int => (int) ($a[0] ?? 0) <=> (int) ($b[0] ?? 0));
        $map = array_slice($map, -ALLSTAT_EMAIL_RETRY_MAX, null, true);
    }
    $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute(['email.retry.' . $connectionId, json_encode($map, JSON_FORCE_OBJECT)]);
}

/** Odloží položku, jejíž stažení selhalo: jinak by šla v každém běhu první a ostatní by se nedostaly na řadu. */
function allstat_email_defer(PDO $pdo, int $connectionId, string $id): void
{
    $map = allstat_email_retry_get($pdo, $connectionId);
    $count = (int) ($map[$id][1] ?? 0);
    $map[$id] = [time() + min(ALLSTAT_EMAIL_REFRESH_DAYS * 86400, ALLSTAT_EMAIL_RETRY_FIRST * 2 ** min($count, 10)), $count + 1];
    allstat_email_retry_put($pdo, $connectionId, $map);
}

/** Nechá jen odklady položek, které u poskytovatele ještě jsou (smazané a starší než retence odpadnou). */
function allstat_email_retry_prune(PDO $pdo, int $connectionId, array $eligible): void
{
    $map = allstat_email_retry_get($pdo, $connectionId);
    $kept = array_intersect_key($map, $eligible);
    if (count($kept) !== count($map)) {
        allstat_email_retry_put($pdo, $connectionId, $kept);
    }
}

function allstat_email_undefer(PDO $pdo, int $connectionId, string $id): void
{
    $map = allstat_email_retry_get($pdo, $connectionId);
    if (isset($map[$id])) {
        unset($map[$id]);
        allstat_email_retry_put($pdo, $connectionId, $map);
    }
}

/**
 * Pořadí práce: nejdřív kampaně bez statistik (nejnovější první), pak ostatní, kterým prošla obnova (mladé kampaně,
 * automatizace a pop-upy při každém běhu, starší kampaně jednou za REFRESH_DAYS), od nejdéle neobnovené. Co se do
 * běhu nevejde, vezme další běh jako první, takže se nic nezasekne ani netočí dokola. Položky odložené po chybě
 * (allstat_email_defer) do konce odkladu vynechá.
 * $eligible = [campaign_id => [kind, Y-m-d]], $known z allstat_email_campaigns_known.
 * Vrací [['id', 'kind', 'date', 'stats' => bool, 'orders' => bool, 'new' => bool]]; pop-up objednávky nemá,
 * new = položka ještě nemá statistiky.
 */
function allstat_email_plan(array $eligible, array $known, string $today): array
{
    $recentFrom = (new DateTimeImmutable($today))->modify('-' . ALLSTAT_EMAIL_RECENT_DAYS . ' days')->format('Y-m-d');
    $staleBefore = (new DateTimeImmutable($today))->modify('-' . ALLSTAT_EMAIL_REFRESH_DAYS . ' days')->format('Y-m-d H:i:s');
    $freshAfter = date('Y-m-d H:i:s', time() - ALLSTAT_EMAIL_FRESH_MINUTES * 60);
    $new = [];
    $due = [];
    $now = time();
    foreach ($eligible as $id => [$kind, $date]) {
        if ((int) ($known[$id]['retry_until'] ?? 0) > $now) {
            continue;
        }
        $live = !in_array($kind, ALLSTAT_EMAIL_ONE_OFF_KINDS, true) || $date >= $recentFrom;
        $isDue = static fn (string $at): bool => $at === '' || ($at < $freshAfter && ($live || $at < $staleBefore));
        $statsAt = (string) ($known[$id]['stats_at'] ?? '');
        $ordersAt = (string) ($known[$id]['orders_at'] ?? '');
        $needStats = $isDue($statsAt);
        $needOrders = $kind !== 'popup' && $isDue($ordersAt);
        if (!$needStats && !$needOrders) {
            continue;
        }
        $item = ['id' => (string) $id, 'kind' => $kind, 'date' => $date, 'stats' => $needStats, 'orders' => $needOrders, 'new' => $statsAt === ''];
        if ($statsAt === '') {
            $new[] = $item;
            continue;
        }
        $due[] = [min($needStats ? $statsAt : $ordersAt, $needOrders ? $ordersAt : $statsAt), $item];
    }
    usort($new, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));
    usort($due, static fn (array $a, array $b): int => [$a[0], $b[1]['date']] <=> [$b[0], $a[1]['date']]);

    return array_merge($new, array_column($due, 1));
}

/**
 * První den, který údržba nemaže (storage.metric_retention_days, výpočet jako v migrations.php). Starší kampaně
 * by sync po každé údržbě znovu zakládal a stahoval; automatizace a pop-upy dostanou datum nejvýš tady (+30 dní).
 */
function allstat_email_retention_start(PDO $pdo): string
{
    $value = '1095';
    try {
        $row = allstat_fetch_one($pdo, "SELECT setting_value FROM allstat_settings WHERE setting_key = 'storage.metric_retention_days'");
        $value = (string) ($row['setting_value'] ?? $value);
    } catch (Throwable) {
        // tabulka nastavení chybí: výchozí retence
    }
    $days = max(30, min(3650, (int) $value));

    return (new DateTimeImmutable('today'))->modify('-' . $days . ' days')->format('Y-m-d');
}

/**
 * Sync napojení pod zámkem MySQL: ruční stažení a cron by si jinak navzájem brali limity API (a u Leadhubu joby).
 * Zámek platí pro celý server MySQL, název proto nese i databázi (víc instalací na jednom hostingu).
 */
function allstat_email_locked(PDO $pdo, array $connection, callable $run): array
{
    $db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $lock = $pdo->quote('allstat_email_' . substr(md5($db), 0, 12) . '_' . (int) $connection['id']);
    if ((int) $pdo->query("SELECT GET_LOCK($lock, 0)")->fetchColumn() !== 1) {
        throw new RuntimeException(t('Stahování tohoto napojení už běží (cron nebo jiné okno). Zkus to za pár minut.'));
    }
    try {
        return $run();
    } finally {
        $pdo->query("SELECT RELEASE_LOCK($lock)");
    }
}

/**
 * Klíč otisku objednávek, mimo databázi: z config-keys.php ('order_salt'), jinak odvozený z nejstaršího
 * šifrovacího klíče. Rotace klíče (admin/security.php) odvozenou hodnotu zapíše do config-keys.php, takže otisky
 * zůstanou stejné a odstranění duplicit mezi kampaněmi drží dál.
 */
function allstat_email_order_salt(array $config): string
{
    $path = allstat_crypto_keystore_path();
    $keystore = is_file($path) ? require $path : null;
    $stored = is_array($keystore) ? (string) ($keystore['order_salt'] ?? '') : '';
    if (preg_match('/^[0-9a-f]{64}$/', $stored) === 1) {
        return (string) hex2bin($stored);
    }
    $keys = allstat_crypto_raw_keys($config);

    return hash('sha256', 'allstat-email-order|' . end($keys), true);
}

/** Otisk čísla objednávky: stačí k odstranění duplicit, číslo objednávky se neukládá. */
function allstat_email_order_ref(string $salt, int $connectionId, string $orderId): string
{
    return substr(hash_hmac('sha256', $connectionId . '|' . $orderId, $salt), 0, 32);
}

/**
 * Nahradí objednávky připsané kampani. $orders = [['order_id' => , 'date' => 'Y-m-d', 'value' => float, 'currency' => ]].
 */
function allstat_email_replace_orders(PDO $pdo, array $connection, string $campaignId, array $orders): int
{
    $connectionId = (int) $connection['id'];
    // order_salt nastavuje engine Leadhubu z $config; záloha bez configu jen pro volání mimo engine (testy).
    $salt = (string) ($connection['order_salt'] ?? allstat_email_order_salt([]));
    $insert = $pdo->prepare('INSERT INTO email_campaign_orders (domain_id, connection_id, campaign_id, order_ref, metric_date, value, currency)
        VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE metric_date = VALUES(metric_date), value = VALUES(value), currency = VALUES(currency)');
    $written = 0;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM email_campaign_orders WHERE connection_id = ? AND campaign_id = ?')->execute([$connectionId, $campaignId]);
        foreach ($orders as $o) {
            $orderId = trim((string) ($o['order_id'] ?? ''));
            $date = (string) ($o['date'] ?? '');
            if ($orderId === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }
            $currency = strtoupper(substr((string) ($o['currency'] ?? ''), 0, 3));
            $insert->execute([(int) $connection['domain_id'], $connectionId, $campaignId, allstat_email_order_ref($salt, $connectionId, $orderId), $date,
                round((float) ($o['value'] ?? 0), 2), preg_match('/^[A-Z]{3}$/', $currency) ? $currency : null]);
            $written++;
        }
        // Čas z PHP jako u stats_at: plán ho porovnává s časem PHP, MySQL může běžet v jiném pásmu.
        $pdo->prepare('UPDATE email_campaigns SET orders_at = ? WHERE connection_id = ? AND campaign_id = ?')->execute([date('Y-m-d H:i:s'), $connectionId, $campaignId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return $written;
}

/** Zapíše denní snímek (stav k datu). */
function allstat_email_snapshot(PDO $pdo, array $connection, string $date, string $key, float $value, string $dimension = ''): void
{
    static $stmt = null;
    static $stmtPdo = null;
    if ($stmt === null || $stmtPdo !== $pdo) {
        $stmt = allstat_pm_statement($pdo);
        $stmtPdo = $pdo;
    }
    allstat_pm_put($stmt, (int) $connection['domain_id'], (int) $connection['source_id'], (int) $connection['id'], $date, $key, $value, $dimension);
}

/**
 * Přepočítá denní klíče napojení z email_campaigns (a u Leadhubu z email_campaign_orders).
 * Počítá se vždy celé napojení: kampaní je málo a čísla starších kampaní se dál mění.
 */
function allstat_email_rebuild_daily(PDO $pdo, array $connection, bool $ordersFromAttribution): int
{
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $kinds = "'" . implode("','", ALLSTAT_EMAIL_SEND_KINDS) . "'";

    $days = allstat_fetch_all($pdo, "
        SELECT metric_date, SUM(recipients) AS emails_sent, SUM(delivered) AS delivered, SUM(unique_opens) AS unique_opens,
               SUM(unique_clicks) AS unique_clicks, SUM(unsubscribes) AS unsubscribes, SUM(bounces) AS bounces,
               SUM(spam_complaints) AS spam_complaints, SUM(orders) AS orders, SUM(revenue) AS revenue
        FROM email_campaigns
        WHERE connection_id = ? AND kind IN ($kinds) AND stats_at IS NOT NULL
        GROUP BY metric_date
    ", [$connectionId]);

    // Každá objednávka jednou: den a hodnota z kterékoli kampaně (v Leadhubu jsou u všech shodné).
    // Tržby v hlavní měně jdou do revenue bez dimenze, v jiné měně (e-shop v EUR i CZK) do revenue s dimenzí = měna.
    $orderDays = [];
    $mainCurrency = allstat_email_currency($pdo, $connectionId);
    if ($ordersFromAttribution) {
        foreach (allstat_fetch_all($pdo, "
            SELECT d AS metric_date, COALESCE(c, '') AS currency, COUNT(*) AS orders, SUM(v) AS revenue
            FROM (SELECT order_ref, MIN(metric_date) AS d, MAX(value) AS v, MAX(currency) AS c FROM email_campaign_orders WHERE connection_id = ? GROUP BY order_ref) o
            GROUP BY d, c
        ", [$connectionId]) as $row) {
            $date = (string) $row['metric_date'];
            $currency = (string) $row['currency'];
            $orderDays[$date]['orders'] = ($orderDays[$date]['orders'] ?? 0) + (float) $row['orders'];
            $dimension = $currency === '' || $currency === $mainCurrency ? '' : $currency;
            $orderDays[$date]['revenue'][$dimension] = ($orderDays[$date]['revenue'][$dimension] ?? 0) + (float) $row['revenue'];
        }
    }

    $stmt = allstat_pm_statement($pdo);
    $written = 0;
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND (dimension = '' OR metric_key = 'revenue') AND metric_key IN ('" . implode("','", ALLSTAT_EMAIL_DAILY_KEYS) . "')")
            ->execute([$domainId, $connectionId]);
        foreach ($days as $row) {
            $date = (string) $row['metric_date'];
            foreach (['emails_sent', 'delivered', 'unique_opens', 'unique_clicks', 'unsubscribes', 'bounces', 'spam_complaints'] as $key) {
                if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $key, (float) $row[$key])) {
                    $written++;
                }
            }
            if (!$ordersFromAttribution) {
                foreach (['orders', 'revenue'] as $key) {
                    if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $key, (float) $row[$key])) {
                        $written++;
                    }
                }
            }
        }
        foreach ($orderDays as $date => $row) {
            if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, (string) $date, 'orders', (float) $row['orders'])) {
                $written++;
            }
            foreach ($row['revenue'] as $dimension => $value) {
                if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, (string) $date, 'revenue', (float) $value, (string) $dimension)) {
                    $written++;
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return $written;
}

/** Hlavní měna tržeb napojení: nejčastější u připsaných objednávek, jinak u kampaní, jinak CZK. */
function allstat_email_currency(PDO $pdo, int $connectionId): string
{
    $currency = (string) (allstat_fetch_one($pdo, 'SELECT currency FROM email_campaign_orders WHERE connection_id = ? AND currency IS NOT NULL GROUP BY currency ORDER BY COUNT(*) DESC LIMIT 1', [$connectionId])['currency']
        ?? allstat_fetch_one($pdo, 'SELECT currency FROM email_campaigns WHERE connection_id = ? AND currency IS NOT NULL GROUP BY currency ORDER BY COUNT(*) DESC LIMIT 1', [$connectionId])['currency']
        ?? '');

    return preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'CZK';
}

/** Podíl v procentech na 1 desetinné místo, null když jmenovatel chybí. */
function allstat_email_rate(float $part, float $whole): ?float
{
    return $whole > 0 ? round($part / $whole * 100, 1) : null;
}

/** Odvozené míry jedné kampaně nebo souhrnu (doručení, otevření, prokliky, odhlášení, tržba na doručený e-mail). */
function allstat_email_rates(array $row): array
{
    $delivered = (float) ($row['delivered'] ?? 0);
    $basis = $delivered > 0 ? $delivered : (float) ($row['recipients'] ?? 0);

    return [
        'delivery_rate' => allstat_email_rate($delivered, (float) ($row['recipients'] ?? 0)),
        'open_rate' => allstat_email_rate((float) ($row['unique_opens'] ?? 0), $basis),
        'click_rate' => allstat_email_rate((float) ($row['unique_clicks'] ?? 0), $basis),
        'click_to_open' => allstat_email_rate((float) ($row['unique_clicks'] ?? 0), (float) ($row['unique_opens'] ?? 0)),
        'unsubscribe_rate' => allstat_email_rate((float) ($row['unsubscribes'] ?? 0), $basis),
        'bounce_rate' => allstat_email_rate((float) ($row['bounces'] ?? 0), (float) ($row['recipients'] ?? 0)),
        'revenue_per_email' => $basis > 0 && isset($row['revenue']) ? round((float) $row['revenue'] / $basis, 2) : null,
    ];
}

/**
 * Souhrn za období: jednorázové kampaně odeslané v období (součty a míry), objednávky a tržby z denních metrik,
 * počet kampaní. Objednávky u Leadhubu jsou podle dne objednávky (každá jednou), u Ecomailu podle dne odeslání.
 */
function allstat_get_email_summary(PDO $pdo, int $connectionId, string $start, string $end): array
{
    $kinds = "'" . implode("','", ALLSTAT_EMAIL_SEND_KINDS) . "'";
    $sums = allstat_fetch_one($pdo, "
        SELECT COUNT(*) AS campaigns, COALESCE(SUM(recipients), 0) AS recipients, COALESCE(SUM(delivered), 0) AS delivered,
               COALESCE(SUM(unique_opens), 0) AS unique_opens, COALESCE(SUM(unique_clicks), 0) AS unique_clicks,
               COALESCE(SUM(unsubscribes), 0) AS unsubscribes, COALESCE(SUM(bounces), 0) AS bounces,
               COALESCE(SUM(spam_complaints), 0) AS spam_complaints
        FROM email_campaigns
        WHERE connection_id = ? AND kind IN ($kinds) AND stats_at IS NOT NULL AND metric_date BETWEEN ? AND ?
    ", [$connectionId, $start, $end]) ?? [];
    $orders = allstat_fetch_one($pdo, "
        SELECT COALESCE(SUM(CASE WHEN metric_key = 'orders' THEN metric_value END), 0) AS orders,
               COALESCE(SUM(CASE WHEN metric_key = 'revenue' THEN metric_value END), 0) AS revenue
        FROM provider_metrics_daily
        WHERE domain_id = (SELECT domain_id FROM domain_sources WHERE id = ?) AND connection_id = ? AND dimension = ''
          AND metric_key IN ('orders', 'revenue') AND metric_date BETWEEN ? AND ?
    ", [$connectionId, $connectionId, $start, $end]) ?? [];
    $row = array_map('floatval', $sums) + ['orders' => (float) ($orders['orders'] ?? 0), 'revenue' => (float) ($orders['revenue'] ?? 0)];

    return $row + allstat_email_rates($row) + ['currency' => allstat_email_currency($pdo, $connectionId),
        'revenue_other' => allstat_email_revenue_other($pdo, $connectionId, $start, $end)];
}

/** Tržby objednávek v jiné než hlavní měně v období: [měna => částka]. Objednávky samotné jsou v počtu všech. */
function allstat_email_revenue_other(PDO $pdo, int $connectionId, string $start, string $end): array
{
    $out = [];
    foreach (allstat_fetch_all($pdo, "SELECT dimension, SUM(metric_value) AS v FROM provider_metrics_daily
        WHERE domain_id = (SELECT domain_id FROM domain_sources WHERE id = ?) AND connection_id = ? AND metric_key = 'revenue' AND dimension <> ''
          AND metric_date BETWEEN ? AND ? GROUP BY dimension ORDER BY v DESC", [$connectionId, $connectionId, $start, $end]) as $r) {
        $out[(string) $r['dimension']] = round((float) $r['v'], 2);
    }

    return $out;
}

/** Jednorázové kampaně (i SMS) odeslané v období, nejnovější první, s mírami. */
function allstat_get_email_campaigns(PDO $pdo, int $connectionId, string $start, string $end, int $limit = 50): array
{
    $kinds = "'" . implode("','", ALLSTAT_EMAIL_ONE_OFF_KINDS) . "'";
    $rows = allstat_fetch_all($pdo, "
        SELECT campaign_id, kind, name, subject, state, metric_date, sent_at, utm_campaign, recipients, delivered, opens, unique_opens,
               clicks, unique_clicks, bounces, spam_complaints, unsubscribes, orders, revenue, new_orders, new_revenue, currency, attribution_model, stats_at
        FROM email_campaigns
        WHERE connection_id = ? AND kind IN ($kinds) AND stats_at IS NOT NULL AND metric_date BETWEEN ? AND ?
        ORDER BY metric_date DESC, sent_at DESC, name ASC
        LIMIT " . max(1, min(500, $limit)), [$connectionId, $start, $end]);

    return array_map(static fn (array $r): array => $r + allstat_email_rates($r), $rows);
}

/** Automatizace (a popupy) s celoživotními čísly, bez konceptů. */
function allstat_get_email_automations(PDO $pdo, int $connectionId, int $limit = 50): array
{
    $rows = allstat_fetch_all($pdo, "
        SELECT campaign_id, kind, name, state, metric_date, utm_campaign, recipients, delivered, unique_opens, unique_clicks,
               unsubscribes, bounces, orders, revenue, currency, extra_json, stats_at
        FROM email_campaigns
        WHERE connection_id = ? AND kind IN ('automation', 'sms_automation', 'popup') AND stats_at IS NOT NULL
          AND COALESCE(state, '') NOT IN ('draft', 'deleted')
        ORDER BY recipients DESC, name ASC
        LIMIT " . max(1, min(200, $limit)), [$connectionId]);

    return array_map(static function (array $r): array {
        $extra = json_decode((string) ($r['extra_json'] ?? ''), true);
        unset($r['extra_json']);
        return $r + allstat_email_rates($r) + ['extra' => is_array($extra) ? $extra : []];
    }, $rows);
}

/**
 * Snímky podle dimenze (listy, segmenty) v období: poslední hodnota a změna proti první hodnotě v období.
 * $key = list_subscribed | segment_users.
 */
function allstat_get_email_snapshots(PDO $pdo, int $connectionId, string $key, string $start, string $end): array
{
    $rows = allstat_fetch_all($pdo, "
        SELECT dimension, metric_date, metric_value
        FROM provider_metrics_daily
        WHERE domain_id = (SELECT domain_id FROM domain_sources WHERE id = ?) AND connection_id = ? AND metric_key = ? AND dimension <> '' AND metric_date BETWEEN ? AND ?
        ORDER BY metric_date ASC
    ", [$connectionId, $connectionId, $key, $start, $end]);
    $out = [];
    foreach ($rows as $r) {
        $dim = (string) $r['dimension'];
        $value = (float) $r['metric_value'];
        if (!isset($out[$dim])) {
            $out[$dim] = ['name' => $dim, 'first' => $value, 'first_date' => (string) $r['metric_date']];
        }
        $out[$dim]['value'] = $value;
        $out[$dim]['date'] = (string) $r['metric_date'];
    }
    foreach ($out as &$row) {
        $row['change'] = $row['first_date'] < $row['date'] ? $row['value'] - $row['first'] : null;
    }
    unset($row);
    usort($out, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

    return $out;
}

/** Názvy druhů kampaní pro výpis. */
function allstat_email_kind_label(string $kind): string
{
    return match ($kind) {
        'ab' => t('A/B test'),
        'sms' => t('SMS'),
        'automation' => t('Automatizace'),
        'sms_automation' => t('SMS automatizace'),
        'popup' => t('Pop-up'),
        default => t('Kampaň'),
    };
}

/**
 * Záložky metrik a graf detailu e-mailového zdroje. Součty se sčítají po periodách, odběratelé jsou stav
 * (poslední hodnota v periodě, mezery dopočítané předchozí). Míry počítané ze součtů periody.
 * Kampaně chodí jednou za čas: graf má každý den od prvních dat (dny bez odeslání = 0), jinak by čára
 * spojila dvě kampaně a ukázala souvislé odesílání. Míra bez doručených e-mailů a odběratelé před prvním
 * snímkem jsou null (graf je přeskočí).
 */
function allstat_get_email_kpis(PDO $pdo, int $domainId, int $connectionId, string $start, string $end, string $granularity = 'day'): array
{
    [$start, $end] = allstat_limited_range($start, $end);
    $granularity = allstat_normalize_granularity($granularity);
    $countKeys = ['emails_sent', 'delivered', 'unique_opens', 'unique_clicks', 'unsubscribes', 'orders', 'revenue'];
    $keys = array_merge($countKeys, ['subscribers']);
    try {
        $rows = allstat_fetch_all($pdo, "
            SELECT metric_date, metric_key, metric_value
            FROM provider_metrics_daily
            WHERE domain_id = ? AND connection_id = ? AND dimension = '' AND metric_key IN ('" . implode("','", $keys) . "') AND metric_date BETWEEN ? AND ?
            ORDER BY metric_date ASC
        ", [$domainId, $connectionId, $start, $end]);
    } catch (Throwable) {
        return ['labels' => [], 'metrics' => [], 'hasData' => false];
    }

    $buckets = [];
    $bounds = [];
    $sum = array_fill_keys($countKeys, 0.0);
    $lastSubscribers = null;
    foreach ($rows as $r) {
        $d = (string) $r['metric_date'];
        $k = (string) $r['metric_key'];
        $v = (float) $r['metric_value'];
        $pk = allstat_period_key($d, $granularity);
        $bounds[$pk] = [min($bounds[$pk][0] ?? $d, $d), max($bounds[$pk][1] ?? $d, $d)];
        if ($k === 'subscribers') {
            $buckets[$pk][$k] = $v;
            $lastSubscribers = $v;
            continue;
        }
        $buckets[$pk][$k] = ($buckets[$pk][$k] ?? 0.0) + $v;
        $sum[$k] += $v;
    }
    if ($rows !== []) {
        $last = min($end, date('Y-m-d'));
        for ($d = new DateTimeImmutable((string) $rows[0]['metric_date']); $d->format('Y-m-d') <= $last; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $pk = allstat_period_key($day, $granularity);
            $buckets[$pk] ??= [];
            $bounds[$pk] = [min($bounds[$pk][0] ?? $day, $day), max($bounds[$pk][1] ?? $day, $day)];
        }
    }
    ksort($buckets);
    $labels = [];
    $carry = null;
    foreach ($buckets as $pk => &$bucket) {
        $labels[] = allstat_series_label(['period_start' => $bounds[$pk][0], 'period_end' => $bounds[$pk][1]], $granularity);
        if (isset($bucket['subscribers'])) {
            $carry = $bucket['subscribers'];
        } elseif ($carry !== null) {
            $bucket['subscribers'] = $carry;
        }
    }
    unset($bucket);

    $series = static fn (string $k): array => array_map(static fn (array $b): float => round((float) ($b[$k] ?? 0), 2), array_values($buckets));
    $rateSeries = static fn (string $num): array => array_map(
        static fn (array $b): ?float => (float) ($b['delivered'] ?? 0) > 0 ? round((float) ($b[$num] ?? 0) / (float) $b['delivered'] * 100, 2) : null,
        array_values($buckets)
    );
    $snapshotSeries = static fn (string $k): array => array_map(static fn (array $b): ?float => isset($b[$k]) ? round((float) $b[$k], 2) : null, array_values($buckets));
    $currency = allstat_email_currency($pdo, $connectionId);
    $other = allstat_email_revenue_other($pdo, $connectionId, $start, $end);
    $meta = allstat_provider_metric_meta('leadhub');
    $defs = [
        ['emails_sent', $sum['emails_sent'], allstat_number($sum['emails_sent'], 0), $series('emails_sent'), $meta['emails_sent']],
        ['open_rate', 0, allstat_email_rate($sum['unique_opens'], $sum['delivered']), $rateSeries('unique_opens'),
            ['label' => t('Míra otevření'), 'icon' => 'eye', 'color' => 'cyan', 'tooltip' => t('Unikátní otevření ÷ doručené e-maily kampaní v období. Orientační, Apple a některé schránky obrázky načítají samy a nadsazují ji.')]],
        ['click_rate', 0, allstat_email_rate($sum['unique_clicks'], $sum['delivered']), $rateSeries('unique_clicks'),
            ['label' => t('Míra prokliku'), 'icon' => 'mouse-pointer-click', 'color' => 'violet', 'tooltip' => t('Unikátní prokliky ÷ doručené e-maily. Spolehlivější ukazatel zájmu než otevření.')]],
        ['orders', $sum['orders'], allstat_number($sum['orders'], 0), $series('orders'), $meta['orders']],
        ['revenue', $sum['revenue'], implode(' + ', array_merge([allstat_number($sum['revenue'], 0) . ' ' . $currency],
            array_map(static fn (string $cur, float $v): string => allstat_number($v, 0) . ' ' . $cur, array_keys($other), $other))), $series('revenue'), $meta['revenue']],
        ['unsubscribe_rate', 0, allstat_email_rate($sum['unsubscribes'], $sum['delivered']), $rateSeries('unsubscribes'),
            ['label' => t('Míra odhlášení'), 'icon' => 'user-minus', 'color' => 'rose', 'tooltip' => t('Odhlášení ÷ doručené e-maily. Nad 0,5 % na kampaň stojí za kontrolu obsahu nebo frekvence.')]],
    ];
    if ($lastSubscribers !== null) {
        $defs[] = ['subscribers', $lastSubscribers, allstat_number($lastSubscribers, 0), $snapshotSeries('subscribers'), $meta['subscribers']];
    }

    $metrics = [];
    foreach ($defs as [$key, $value, $display, $points, $m]) {
        if (is_float($display) || $display === null) {
            $value = (float) ($display ?? 0);
            $display = $display === null ? '–' : allstat_percent($display, 1);
        }
        $metrics[] = ['key' => $key, 'label' => $m['label'], 'icon' => $m['icon'], 'color' => $m['color'], 'value' => (float) $value,
            'displayValue' => (string) $display, 'series' => $points, 'tooltip' => $m['tooltip']];
    }

    return ['labels' => $labels, 'metrics' => $metrics, 'hasData' => $rows !== [], 'currency' => $currency];
}
