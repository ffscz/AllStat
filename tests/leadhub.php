<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/leadhub.php
 * Leadhub proti simulovanému API (žádná síť, žádný token): stránkování kampaní, joby s gzip JSONL,
 * opakování po 429, vyřazení konceptů, objednávky připsané více kampaním započtené jednou, měny,
 * snímky listů a segmentů, dlaždice a výpis detailu. Založí dočasnou databázi a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/repository.php';
require_once __DIR__ . '/../lib/email.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

date_default_timezone_set('Europe/Prague');

$campaign = static fn (string $id, string $type, string $state, ?string $sent, string $name, string $created = '2026-10-01T08:00:00Z'): array => array_filter([
    'campaign_id' => $id, 'campaign_type' => $type, 'state' => $state, 'name' => $name, 'created_date' => $created,
    'scheduled_date' => $sent, 'subject_preview' => 'Předmět ' . $name, 'utm_enabled' => true, 'utm' => ['utm_campaign' => 'utm_' . $id],
], static fn ($v): bool => $v !== null);
$campaigns = [
    $campaign('A', 'targeted-emailing', 'sent', '2026-11-10T09:00:00Z', 'Listopad 1'),
    $campaign('B', 'targeted-emailing', 'sent', '2026-11-20T23:30:00Z', 'Listopad 2'), // v Praze už 21. 11.
    $campaign('C', 'targeted-emailing', 'draft', null, 'Koncept'),
    $campaign('D', 'targeted-emailing', 'scheduled', '2026-12-17T08:00:00Z', 'Naplánovaná'),
    $campaign('E', 'incremental-emailing', 'active', null, 'Opuštěný košík'),
    $campaign('F', 'popup', 'active', null, 'Soutěž'),
    $campaign('G', 'incremental-emailing', 'draft', null, 'Rozpracovaná automatizace'),
    $campaign('H', 'targeted-sms', 'sent', '2026-11-15T10:00:00Z', 'SMS výprodej'),
];
$fillers = 22 - count($campaigns);
for ($i = 1; count($campaigns) < 22; $i++) {
    $campaigns[] = $campaign('OLD' . $i, 'targeted-emailing', 'sent', sprintf('2025-03-%02dT08:00:00Z', $i), 'Stará ' . $i);
}
$stat = static fn (int $recipients, int $delivered, int $opens, int $clicks, int $unsub, int $orders, int $cents): array => [
    'recipients_count' => $recipients, 'delivered_count' => $delivered, 'opens_count' => $opens * 2, 'unique_opens_count' => $opens,
    'clicks_count' => $clicks * 2, 'unique_clicks_count' => $clicks, 'bounces_count' => $recipients - $delivered, 'spam_complaints_count' => 0,
    'unsubscribes_count' => $unsub, 'orders_count' => $orders, 'orders_revenue_cents' => $cents, 'new_orders_count' => 1, 'new_orders_revenue_cents' => 50000,
    'attribution_model' => 'v48h14d',
];
$stats = [
    'A' => $stat(100, 98, 40, 10, 1, 2, 150000),
    'B' => $stat(200, 196, 60, 20, 2, 2, 52000),
    'E' => $stat(500, 490, 300, 80, 3, 1, 100000),
    'H' => $stat(50, 49, 0, 5, 0, 0, 0),
    'F' => ['impressions_teaser_count' => 900, 'impressions_content_count' => 400, 'reach_count' => 350, 'leads_count' => 25],
];
$order = static fn (string $id, string $date, int $cents, string $currency = 'CZK'): array => ['order_id' => $id, 'date' => $date, 'value_cents' => $cents, 'currency' => $currency];
$orders = [
    'A' => [$order('O1', '2026-11-10T12:00:00Z', 100000), $order('O2', '2026-11-11', 50000)],
    'B' => [$order('O2', '2026-11-11', 50000), $order('O3', '2026-11-21', 2000, 'EUR')],
    'E' => [$order('O1', '2026-11-10T12:00:00Z', 100000)],
];

$calls = [];
$jobs = [];
$pending = [];
$rateLimitOnce = true;
$faults = []; // cesta => odpověď, 'corrupt' (nečitelný výsledek jobu), 'failjob' (job skončí stavem failed) nebo 'empty' (prázdný výsledek)
$modelEcho = null; // jak API vrátí atribuční model ve statistikách (null = stejně, jak přišel v dotazu)
$GLOBALS['allstat_http_mock'] = static function (string $method, string $url, array $headers, ?string $body) use (&$calls, &$jobs, &$pending, &$rateLimitOnce, &$faults, &$campaigns, &$modelEcho, $stats, $orders): array {
    $calls[] = $url;
    $path = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    if (($headers['Authorization'] ?? '') !== 'LH_TOKEN') {
        return ['status' => 401, 'json' => ['error' => 'unauthorized', 'message' => 'Invalid token'], 'body' => '', 'headers' => []];
    }
    $json = static fn (int $status, array $data): array => ['status' => $status, 'json' => $data, 'body' => json_encode($data), 'headers' => []];
    $job = static function (array|string $rows) use (&$jobs, &$pending, $json): array {
        $id = 'job' . (count($jobs) + 1);
        $jobs[$id] = $rows;
        $pending[$id] = count($jobs) === 1; // první job je při prvním dotazu ještě rozpracovaný
        return $json(202, ['job_id' => $id]);
    };

    if (is_array($faults[$path] ?? null)) {
        return $faults[$path];
    }
    if (is_string($faults[$path] ?? null)) {
        return $job($faults[$path]);
    }

    if ($path === '/campaigns') {
        if ($rateLimitOnce) {
            $rateLimitOnce = false;
            return ['status' => 429, 'json' => null, 'body' => 'Too Many Requests', 'headers' => ['retry-after' => '1']];
        }
        return $json(200, array_slice($campaigns, (int) ($q['page'] ?? 0) * 20, 20));
    }
    if (preg_match('~^/campaigns/([^/]+)/(statistics|attributed-orders)$~', $path, $m)) {
        $model = (string) ($q['attribution_model'] ?? '');
        if (!in_array($model, ['v48h14d', 'v24h7d'], true)) {
            throw new RuntimeException('Chybí atribuční model z nastavení: ' . $url);
        }
        $rows = $m[2] === 'statistics'
            ? [['campaign_id' => $m[1], 'attribution_model' => $modelEcho ? $modelEcho($model) : $model] + ($stats[$m[1]] ?? $stats['A'])]
            : array_map(static fn (array $o): array => ['campaign_id' => $m[1], 'attribution_model' => 'v48h14d'] + $o, $orders[$m[1]] ?? []);
        return $job($rows);
    }
    if (preg_match('~^/jobs/(job\d+)(/result)?$~', $path, $m)) {
        if (empty($m[2])) {
            if ($jobs[$m[1]] === 'failjob') {
                return $json(200, ['job_id' => $m[1], 'state' => 'failed', 'errors' => [['error_code' => 'campaign_not_supported', 'error_message' => 'Nelze']]]);
            }
            $state = $pending[$m[1]] ? 'running' : 'done';
            $pending[$m[1]] = false;
            return $json(200, ['job_id' => $m[1], 'state' => $state]);
        }
        if ($jobs[$m[1]] === 'corrupt') {
            return ['status' => 200, 'json' => null, 'body' => gzencode("<html>chyba</html>\n"), 'headers' => []];
        }
        $jsonl = $jobs[$m[1]] === 'empty' ? '' : implode("\n", array_map('json_encode', $jobs[$m[1]])) . "\n";
        return ['status' => 200, 'json' => null, 'body' => gzencode($jsonl), 'headers' => []];
    }
    if ($path === '/interest-lists') {
        return $json(200, [['interest_list_code' => 'newsletters', 'name' => 'Newsletter', 'interest_list_type' => 'email'],
            ['interest_list_code' => 'sms', 'name' => 'SMS', 'interest_list_type' => 'sms']]);
    }
    if ($path === '/interest-lists/newsletters/statistics') {
        return $job([['total_entities_cnt' => 1150, 'subscribed_cnt' => 696, 'unsubscribed_cnt' => 454]]);
    }
    if ($path === '/segments') {
        return $json(200, [['id' => 's1', 'name' => 'VIP zákazníci']]);
    }
    if ($path === '/segments/s1/statistics') {
        return $job([['total_user_count' => 70]]);
    }

    throw new RuntimeException('Neočekávaný požadavek: ' . $method . ' ' . $url); // pojistka: nikdy skutečná síť
};

$dbName = 'allstat_test_leadhub_' . getmypid();
$root = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo = $root;
    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = " . $pdo->quote($srcDb))->fetchAll() as $t) {
        $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");
    allstat_migrate($pdo);
    allstat_migrate($pdo);
    $sid = static fn (string $pk): int => (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = " . $pdo->quote($pk))->fetchColumn();
    check($sid('leadhub') > 0 && $sid('ecomail') > 0, 'migrace založila Leadhub a Ecomail v kategorii e-mail');
    check(allstat_table_exists($pdo, 'email_campaigns') && allstat_table_exists($pdo, 'email_campaign_orders'), 'migrace založila tabulky kampaní a objednávek (i při druhém běhu)');
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Test', 'example.org')");
    $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, property_id, api_base_url, config_json, status, is_enabled) VALUES (21, 1, ?, 'Test', 'https://api.leadhub.co', ?, 'ok', 1)")
        ->execute([$sid('leadhub'), json_encode(['attribution_model' => 'v48h14d'])]);
    $conn = $pdo->query('SELECT ds.*, s.provider_key FROM domain_sources ds JOIN data_sources s ON s.id = ds.source_id WHERE ds.id = 21')->fetch();
    check(allstat_connection_urls_error($conn) === null, 'API adresa Leadhubu je povolená');

    echo "Test napojení\n";
    $rateLimitOnce = false;
    check(allstat_leadhub_test($conn, 'LH_TOKEN')['ok'] === true, 'platný token projde');
    $bad = allstat_leadhub_test($conn, 'WRONG');
    check($bad['ok'] === false && str_contains($bad['message'], 'campaigns:read'), 'neplatný token vypíše potřebná oprávnění');

    echo "Synchronizace\n";
    $rateLimitOnce = true;
    $res = allstat_engine_leadhub($pdo, [], $conn, 'LH_TOKEN', '2026-12-01', '2026-12-09', allstat_sync_recipe('leadhub'));
    check(count(array_filter($calls, static fn (string $u): bool => str_contains($u, '/campaigns?page=1'))) === 1, 'kampaně načtené ze dvou stránek');
    check($res['pending'] === 0 && $res['progress'] > 0, 'vše stihnuto v jednom běhu');
    $ids = $pdo->query('SELECT campaign_id FROM email_campaigns WHERE connection_id = 21')->fetchAll(PDO::FETCH_COLUMN);
    check(!array_intersect(['C', 'D', 'G'], $ids) && in_array('A', $ids, true) && in_array('F', $ids, true), 'koncepty a naplánované kampaně se neukládají');
    $b = $pdo->query("SELECT * FROM email_campaigns WHERE connection_id = 21 AND campaign_id = 'B'")->fetch();
    check($b['metric_date'] === '2026-11-21' && $b['sent_at'] === '2026-11-21 00:30:00', 'čas odeslání převedený do zóny aplikace (den odeslání 21. 11.)');
    check((float) $b['revenue'] === 520.0 && $b['attribution_model'] === 'v48h14d' && $b['utm_campaign'] === 'utm_B', 'statistiky, tržby z haléřů a UTM kampaně');
    $f = $pdo->query("SELECT * FROM email_campaigns WHERE connection_id = 21 AND campaign_id = 'F'")->fetch();
    check($f['kind'] === 'popup' && json_decode($f['extra_json'], true)['leads'] === 25, 'pop-up má dosah a získané kontakty');

    $sum = static fn (string $key, string $dim = ''): float => (float) $pdo->query("SELECT COALESCE(SUM(metric_value), 0) FROM provider_metrics_daily WHERE connection_id = 21 AND metric_key = " . $pdo->quote($key) . ' AND dimension = ' . $pdo->quote($dim))->fetchColumn();
    $day = static fn (string $key, string $date): float => (float) $pdo->query("SELECT COALESCE(SUM(metric_value), 0) FROM provider_metrics_daily WHERE connection_id = 21 AND dimension = '' AND metric_key = " . $pdo->quote($key) . ' AND metric_date = ' . $pdo->quote($date))->fetchColumn();
    check($day('emails_sent', '2026-11-10') === 100.0 && $day('emails_sent', '2026-11-21') === 200.0, 'odeslané e-maily podle dne odeslání');
    check($sum('emails_sent') === 300.0 + 100.0 * $fillers, 'automatizace ani SMS se do odeslaných e-mailů nesčítají');
    check($sum('orders') === 3.0, 'objednávka připsaná více kampaním se počítá jednou (3, ne 5)');
    check($sum('revenue') === 1500.0 && $sum('revenue', 'EUR') === 20.0, 'tržby v hlavní měně zvlášť od EUR (1 500 Kč + 20 EUR)');
    check($day('orders', '2026-11-10') === 1.0 && $day('orders', '2026-11-21') === 1.0, 'objednávky podle dne objednávky');
    $today = date('Y-m-d');
    check($day('subscribers', $today) === 696.0, 'odběratelé = přihlášení největšího e-mailového listu');
    check((float) $pdo->query("SELECT metric_value FROM provider_metrics_daily WHERE connection_id = 21 AND metric_key = 'segment_users' AND dimension = 'VIP zákazníci'")->fetchColumn() === 70.0, 'velikost segmentu podle názvu');
    check((int) $pdo->query("SELECT COUNT(*) FROM provider_metrics_daily WHERE connection_id = 21 AND metric_key = 'list_subscribed' AND dimension = 'SMS'")->fetchColumn() === 0, 'SMS list se do odběratelů e-mailů nepočítá');
    check($day('automation_sent_total', $today) === 500.0, 'snímek odeslaných e-mailů automatizací');
    check(!preg_match('/O[123]/', (string) $pdo->query('SELECT GROUP_CONCAT(order_ref) FROM email_campaign_orders')->fetchColumn()), 'čísla objednávek se neukládají, jen otisk');

    echo "Opakovaný běh\n";
    $called = static function (string $part) use (&$calls): int {
        return count(array_filter($calls, static fn (string $u): bool => str_contains($u, $part)));
    };
    $orderRows = static fn (string $cid = ''): int => (int) $pdo->query('SELECT COUNT(*) FROM email_campaign_orders WHERE connection_id = 21' . ($cid !== '' ? ' AND campaign_id = ' . $pdo->quote($cid) : ''))->fetchColumn();
    $age = static fn (int $minutes) => $pdo->exec("UPDATE email_campaigns SET stats_at = stats_at - INTERVAL $minutes MINUTE, orders_at = orders_at - INTERVAL $minutes MINUTE WHERE connection_id = 21");
    $run = static fn (array $c): array => allstat_engine_leadhub($pdo, [], $c, 'LH_TOKEN', '2026-12-01', '2026-12-09', allstat_sync_recipe('leadhub'));
    $calls = [];
    $again = $run($conn);
    check($called('/statistics') === 0 && $again['pending'] === 0 && $again['progress'] === 0, 'hned opakovaný běh nic nestahuje (čísla jsou čerstvá), „Stáhnout historii“ se netočí dokola');
    $age(20);
    $calls = [];
    $run($conn);
    check($sum('orders') === 3.0 && $orderRows() === 5, 'opakovaný běh nic nezdvojí');
    check($called('/campaigns/OLD1/') === 0, 'staré kampaně se čerstvými čísly se znovu nestahují');
    check($called('/campaigns/E/statistics') === 1, 'automatizace se po 15 minutách obnoví');
    check($called('/interest-lists') === 0, 'listy a segmenty jen jednou denně');

    echo "Chyby API\n";
    $age(20);
    $calls = [];
    $faults = ['/campaigns/A/statistics' => ['status' => 500, 'json' => null, 'body' => 'Server error', 'headers' => []], '/campaigns/E/attributed-orders' => 'corrupt'];
    $res = $run($conn);
    check(str_contains($res['summary'], '2 selhalo') && $res['progress'] > 0 && $res['pending'] === 0, 'chyba jedné kampaně běh nezastaví, ohlásí se v souhrnu');
    check($orderRows('E') === 1 && $sum('orders') === 3.0, 'nečitelný výsledek jobu objednávky kampaně nesmaže, denní čísla zůstanou');
    $retry = allstat_email_retry_get($pdo, 21);
    check(isset($retry['A'], $retry['E']) && $retry['A'][0] > time() + 3000 && $retry['A'][1] === 1, 'kampaně, které selhaly, se odloží asi o hodinu');
    $age(20);
    $faults = [];
    $calls = [];
    $res = $run($conn);
    check($called('/campaigns/A/') === 0 && $called('/campaigns/E/') === 0 && str_contains($res['summary'], '2 odloženo po chybě'), 'odložené kampaně další běh přeskočí a jdou ostatní');
    $pdo->exec("UPDATE allstat_settings SET setting_value = REPLACE(setting_value, '" . $retry['A'][0] . "', '1') WHERE setting_key = 'email.retry.21'");
    $calls = [];
    $run($conn);
    check($called('/campaigns/A/statistics') === 1 && !isset(allstat_email_retry_get($pdo, 21)['A']), 'po odkladu se kampaň zkusí znovu a po úspěchu odklad zmizí');
    $pdo->exec("DELETE FROM allstat_settings WHERE setting_key = 'email.retry.21'");
    $age(20);
    $faults = ['/campaigns/F/statistics' => 'failjob'];
    $calls = [];
    $res = $run($conn);
    check(str_contains($res['summary'], '1 bez statistik') && $called('/campaigns/A/statistics') === 1, 'kampaň, kterou Leadhub odmítne, se odloží a nezdrží ostatní');
    $calls = [];
    $run($conn);
    check($called('/campaigns/F/') === 0, 'odmítnutá kampaň se hned znovu nezkouší');
    $age(20);
    $faults = ['/campaigns/B/statistics' => ['status' => 400, 'json' => ['error' => 'bad_request'], 'body' => '', 'headers' => []]];
    $res = $run($conn);
    check(str_contains($res['summary'], '1 bez statistik') && !str_contains($res['summary'], 'selhalo') && !isset(allstat_email_retry_get($pdo, 21)['B']),
        'HTTP 400 je odmítnutí jako u Ecomailu: dřív stažená čísla zůstanou, běh se nezastaví');
    $age(20);
    $faults = ['/campaigns/A/statistics' => ['status' => 429, 'json' => ['error' => 'too_many_requests'], 'body' => '', 'headers' => []]];
    $res = $run($conn);
    check($res['pending'] > 0 && str_contains($res['summary'], 'omezil počet dotazů') && allstat_email_retry_get($pdo, 21) === [],
        'limit dotazů u kampaně: nic se neodloží ani nespadne, zbytek vezme další běh');
    $faults = [];
    $run($conn);
    $age(20);
    $faults = ['/campaigns/B/attributed-orders' => ['status' => 403, 'json' => ['error' => 'forbidden'], 'body' => '', 'headers' => []]];
    $calls = [];
    $res = $run($conn);
    check(str_contains($res['summary'], 'objednávky: Leadhub API HTTP 403') && $res['progress'] >= 4 && $called('/attributed-orders') === 1, 'token bez orders:read: statistiky jedou dál, objednávky se nezkouší u každé kampaně');
    check($orderRows('B') === 2, 'objednávky kampaně zůstanou, když je token nesmí číst');
    $age(20);
    $faults = ['/campaigns/A/statistics' => ['status' => 401, 'json' => ['error' => 'unauthorized'], 'body' => '', 'headers' => []]];
    $before = $pdo->query("SELECT COUNT(*) FROM provider_metrics_daily WHERE connection_id = 21 AND metric_key = 'emails_sent'")->fetchColumn();
    try {
        $run($conn);
        check(false, 'neplatný token ve statistikách skončí chybou');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'HTTP 401') && $pdo->query("SELECT COUNT(*) FROM provider_metrics_daily WHERE connection_id = 21 AND metric_key = 'emails_sent'")->fetchColumn() === $before, 'neplatný token: chyba, denní čísla přepočítaná a celá');
    }
    $faults = [];
    $lock = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '');
    $lock->query("SELECT GET_LOCK('allstat_email_21', 0)");
    check(allstat_email_locked($pdo, $conn, static fn (): array => ['ok']) === ['ok'], 'zámek jiné instalace na stejném serveru MySQL stahování neblokuje');
    $lock->query("SELECT GET_LOCK('allstat_email_" . substr(md5((string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 12) . "_21', 0)");
    try {
        allstat_email_locked($pdo, $conn, static fn (): array => []);
        check(false, 'souběžné stahování téhož napojení se odmítne');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'už běží'), 'souběžné stahování téhož napojení se odmítne');
    }
    $lock = null;
    check(allstat_email_locked($pdo, $conn, static fn (): array => ['ok']) === ['ok'], 'po uvolnění zámku stahování proběhne');

    echo "Snímky po částech\n";
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE connection_id = 21 AND metric_date = CURDATE() AND metric_key IN ('subscribers', 'list_subscribed', 'list_unsubscribed', 'list_total', 'segment_users')");
    $pdo->exec("DELETE FROM allstat_settings WHERE setting_key = 'email.snapshot_day.21'");
    $faults = ['/segments/s1/statistics' => ['status' => 500, 'json' => null, 'body' => '', 'headers' => []]];
    $res = $run($conn);
    check($day('subscribers', $today) === 696.0 && str_contains($res['summary'], 'selhalo') && $sum('segment_users', 'VIP zákazníci') === 0.0, 'selhaný segment: listy a odběratelé uložené, den nehotový');
    $faults = [];
    $calls = [];
    $run($conn);
    check($called('/interest-lists/newsletters/statistics') === 0 && $sum('segment_users', 'VIP zákazníci') === 70.0, 'další běh doplní jen chybějící segment');
    $calls = [];
    $res = $run($conn);
    check($called('/interest-lists') === 0 && $called('/segments') === 0 && str_contains($res['summary'], 'listy 1, segmenty 1'), 'hotový den se už nestahuje, souhrn ukáže dnes uložené');
    $resetDay = static function () use ($pdo): void {
        $pdo->exec("DELETE FROM provider_metrics_daily WHERE connection_id = 21 AND metric_date = CURDATE() AND metric_key IN ('subscribers', 'list_subscribed', 'list_unsubscribed', 'list_total', 'segment_users')");
        $pdo->exec("DELETE FROM allstat_settings WHERE setting_key = 'email.snapshot_day.21'");
    };
    $resetDay();
    $age(20);
    $calls = [];
    $run($conn);
    $firstCall = static function (string $part) use (&$calls): ?int {
        return array_key_first(array_filter($calls, static fn (string $u): bool => str_contains($u, $part)));
    };
    check($firstCall('/interest-lists/newsletters/statistics') !== null && $firstCall('/campaigns/A/statistics') !== null
        && $firstCall('/interest-lists/newsletters/statistics') < $firstCall('/campaigns/A/statistics'), 'listy a segmenty jdou před kampaněmi (stav k datu později doplnit nejde)');
    $resetDay();
    $age(20);
    $faults = ['/interest-lists/newsletters/statistics' => ['status' => 429, 'json' => ['error' => 'too_many_requests'], 'body' => '', 'headers' => []]];
    $calls = [];
    $res = $run($conn);
    check($called('/segments') === 0 && $called('/campaigns/A/statistics') === 0 && $res['pending'] > 0 && str_contains($res['summary'], 'nedokončené'),
        'token drží nedoběhlý job nebo je vyčerpaný limit: snímky i kampaně počkají na další běh');
    $faults = ['/interest-lists' => ['status' => 429, 'json' => ['error' => 'too_many_requests'], 'body' => '', 'headers' => []]];
    $res = $run($conn);
    check(str_contains($res['summary'], 'jednou za minutu') && !str_contains($res['summary'], 'HTTP 429') && $res['pending'] > 0, 'limit seznamu listů: srozumitelná poznámka, dotáhne další běh');
    $resetDay();
    $faults = ['/segments' => ['status' => 429, 'json' => ['error' => 'too_many_requests'], 'body' => '', 'headers' => []]];
    $res = $run($conn);
    check($res['progress'] >= 1 && $day('subscribers', $today) === 696.0 && str_contains($res['summary'], 'nedokončené') && !str_contains($res['summary'], 'HTTP 429'),
        'limit seznamu segmentů nezahodí listy stažené v tomto běhu');
    $faults = ['/segments/s1/statistics' => 'empty'];
    $run($conn);
    $vipToday = (float) $pdo->query("SELECT metric_value FROM provider_metrics_daily WHERE connection_id = 21 AND metric_key = 'segment_users' AND dimension = 'VIP zákazníci' AND metric_date = CURDATE()")->fetchColumn();
    check($vipToday === 0.0 && $day('subscribers', $today) === 696.0, 'prázdný výsledek segmentu se uloží jako 0');
    $faults = [];
    $calls = [];
    $run($conn);
    check($called('/segments') === 0, 'den s prázdným segmentem je hotový, znovu se nestahuje');
    $calls = [];
    $r = ['stats' => 0, 'orders' => 0, 'pending' => 0, 'orders_blocked' => ''];
    allstat_leadhub_sync_item($pdo, $conn, 'https://api.leadhub.co', 'LH_TOKEN', ['id' => 'A', 'kind' => 'campaign', 'date' => '2026-11-10', 'stats' => true, 'orders' => true, 'new' => false], 'v48h14d', microtime(true) + 5, $r);
    check($r['stats'] === 1 && $r['orders'] === 0 && $r['pending'] === 1 && $called('/attributed-orders') === 0,
        'job objednávek se bez času nespustí (nedoběhlý job by blokoval token), statistiky se uloží');
    // Job doběhne, ale bez dat: uložené statistiky ani objednávky kampaně nesmí zmizet.
    $before = $pdo->query("SELECT recipients, delivered, unique_opens, orders, revenue, (SELECT CONCAT(COUNT(*), '/', SUM(value)) FROM email_campaign_orders o WHERE o.connection_id = 21 AND o.campaign_id = 'A') AS o FROM email_campaigns WHERE connection_id = 21 AND campaign_id = 'A'")->fetch(PDO::FETCH_NUM);
    foreach ([['/campaigns/A/statistics' => 'empty', '/campaigns/A/attributed-orders' => 'empty'], ['/campaigns/A/attributed-orders' => 'empty']] as $faults) {
        allstat_leadhub_sync_item($pdo, $conn, 'https://api.leadhub.co', 'LH_TOKEN', ['id' => 'A', 'kind' => 'campaign', 'date' => '2026-11-10', 'stats' => true, 'orders' => true, 'new' => false], 'v48h14d', microtime(true) + 100, $r);
        $after = $pdo->query("SELECT recipients, delivered, unique_opens, orders, revenue, (SELECT CONCAT(COUNT(*), '/', SUM(value)) FROM email_campaign_orders o WHERE o.connection_id = 21 AND o.campaign_id = 'A') AS o FROM email_campaigns WHERE connection_id = 21 AND campaign_id = 'A'")->fetch(PDO::FETCH_NUM);
        check($before === $after && (int) $before[0] > 0 && (int) $before[3] > 0 && $before[5] !== null, 'prázdný výsledek jobu nesmaže statistiky ani objednávky kampaně (' . count($faults) . ')');
    }
    $faults = [];

    echo "Pořadí práce\n";
    $ago = static fn (string $modify): array => ['stats_at' => date('Y-m-d H:i:s', strtotime($modify)), 'orders_at' => date('Y-m-d H:i:s', strtotime($modify))];
    $plan = allstat_email_plan(
        ['X' => ['campaign', '2024-01-01'], 'Y' => ['campaign', $today], 'Z' => ['automation', '2026-01-01'], 'W' => ['campaign', $today], 'Q' => ['campaign', '2025-01-01'], 'R' => ['campaign', '2025-02-01']],
        ['Y' => $ago('-2 hours'), 'Z' => $ago('-1 hour'), 'W' => $ago('-1 minute'), 'Q' => $ago('-8 days'), 'R' => $ago('-1 day')], $today);
    check(array_column($plan, 'id') === ['X', 'Q', 'Y', 'Z'], 'nejdřív bez statistik, pak od nejdéle neobnovené; čerstvé a nedávno obnovené staré se přeskočí');

    echo "Zobrazení\n";
    $kpis = allstat_get_email_kpis($pdo, 1, 21, '2026-11-01', '2026-11-30', 'day');
    $tiles = array_column($kpis['metrics'], 'displayValue', 'key');
    check($tiles['emails_sent'] === allstat_number(300, 0) && $tiles['open_rate'] === allstat_percent(round(100 / 294 * 100, 1), 1), 'dlaždice: odesláno 300, míra otevření z doručených');
    check($tiles['revenue'] === allstat_number(1500, 0) . ' CZK + ' . allstat_number(20, 0) . ' EUR' && !isset($tiles['subscribers']), 'tržby s měnou, cizí měna vedle hlavní, odběratelé jen když je snímek v období');
    check(count($kpis['labels']) === count($kpis['metrics'][0]['series']), 'řada grafu odpovídá popiskům');
    check(count($kpis['labels']) === 21 && $kpis['metrics'][0]['series'][1] === 0.0, 'graf má každý den od prvních dat (10. až 30. 11.), dny bez odeslání jsou nula');
    $openSeries = array_column($kpis['metrics'], 'series', 'key')['open_rate'];
    check($openSeries[1] === null && $openSeries[0] === round(40 / 98 * 100, 2), 'míra otevření jen ve dnech s odeslanými e-maily');
    $camps = allstat_get_email_campaigns($pdo, 21, '2026-11-01', '2026-11-30');
    check(array_column($camps, 'campaign_id') === ['B', 'H', 'A'] && $camps[2]['click_rate'] === round(10 / 98 * 100, 1), 'kampaně v období od nejnovější i s SMS, míra prokliku');
    $autos = allstat_get_email_automations($pdo, 21);
    check(array_column($autos, 'campaign_id') === ['E', 'F'], 'automatizace a pop-upy bez konceptů');
    $summary = allstat_get_email_summary($pdo, 21, '2026-11-01', '2026-11-30');
    check($summary['campaigns'] === 2.0 && $summary['orders'] === 3.0 && $summary['currency'] === 'CZK' && $summary['revenue_other'] === ['EUR' => 20.0], 'souhrn období i s tržbami v cizí měně');

    $_SESSION = [];
    require_once __DIR__ . '/../views/_ui.php';
    $selectedProvider = ['name' => 'Leadhub', 'provider_key' => 'leadhub'];
    $emailCampaigns = $camps;
    $emailAutomations = $autos;
    $emailLists = allstat_get_email_snapshots($pdo, 21, 'list_subscribed', '2026-11-01', $today);
    $emailSegments = allstat_get_email_snapshots($pdo, 21, 'segment_users', '2026-11-01', $today);
    $emailCurrency = 'CZK';
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool { throw new ErrorException($msg, 0, $no, $file, $line); });
    ob_start();
    include __DIR__ . '/../views/provider/leadhub.php';
    $html = (string) ob_get_clean();
    restore_error_handler();
    check(str_contains($html, 'Listopad 2') && str_contains($html, 'Opuštěný košík') && str_contains($html, 'Newsletter') && str_contains($html, 'VIP zákazníci'), 'výpis detailu bez varování PHP');
    check(!preg_match('/[\x{2014}\x{2022}\x{00B7}]/u', $html), 'výpis bez dlouhé pomlčky a puntíků');

    echo "Změna atribučního modelu\n";
    $conn24 = ['config_json' => json_encode(['attribution_model' => 'v24h7d'])] + $conn;
    $sentBefore = $sum('emails_sent');
    $resetDay();
    $faults = ['/interest-lists/newsletters/statistics' => ['status' => 429, 'json' => ['error' => 'too_many_requests'], 'body' => '', 'headers' => []]];
    $run($conn24);
    check($sum('emails_sent') === $sentBefore && (int) $pdo->query("SELECT COUNT(*) FROM email_campaigns WHERE connection_id = 21 AND stats_at = '2000-01-01 00:00:00'")->fetchColumn() > 0,
        'po změně modelu zůstanou čísla vidět, dokud se kampaně znovu nestáhnou');
    $faults = [];
    $modelEcho = 'strtoupper';
    $calls = [];
    $run($conn24);
    check($called('/campaigns/OLD1/statistics') === 1 && (int) $pdo->query("SELECT COUNT(*) FROM email_campaigns WHERE connection_id = 21 AND attribution_model = 'v48h14d'")->fetchColumn() === 0,
        'jiný model: všechno se stáhne znovu, nic nezůstane ze starého modelu');
    $age(20);
    $calls = [];
    $run($conn24);
    check($called('/campaigns/OLD1/statistics') === 0, 'model se ukládá podle nastavení, ne podle tvaru v odpovědi API (jinak by se stahovalo pořád dokola)');
    $modelEcho = null;
    $faults = ['/campaigns/OLD1/statistics' => ['status' => 404, 'json' => ['error' => 'not_found'], 'body' => '', 'headers' => []]];
    $run($conn);
    $faults = [];
    $age(20);
    $calls = [];
    $run($conn);
    check($called('/campaigns/OLD1/statistics') === 0, 'kampaň odmítnutá po změně modelu se nevrací na začátek fronty v každém běhu');

    echo "Retence a smazané automatizace\n";
    $pdo->exec("INSERT INTO allstat_settings (setting_key, setting_value) VALUES ('storage.metric_retention_days', '30') ON DUPLICATE KEY UPDATE setting_value = '30'");
    $retentionStart = allstat_email_retention_start($pdo);
    $run($conn24);
    $pdo->prepare('DELETE FROM email_campaigns WHERE connection_id = 21 AND metric_date < ?')->execute([$retentionStart]); // údržba
    $autoBefore = $day('automation_sent_total', $today);
    $campaigns = array_values(array_filter($campaigns, static fn (array $c): bool => $c['campaign_id'] !== 'E'));
    $calls = [];
    $run($conn24);
    check($autoBefore === 500.0 && $day('automation_sent_total', $today) === $autoBefore, 'smazaná automatizace zůstává v celoživotním součtu, přírůstek nevyjde záporný');
    check((int) $pdo->query("SELECT COUNT(*) FROM email_campaigns WHERE connection_id = 21 AND campaign_id LIKE 'OLD%'")->fetchColumn() === 0 && $called('/campaigns/OLD1/') === 0,
        'kampaně starší než retence se po údržbě znovu nezakládají ani nestahují');
    $floor = (new DateTimeImmutable($retentionStart))->modify('+30 days')->format('Y-m-d');
    check($pdo->query("SELECT metric_date FROM email_campaigns WHERE connection_id = 21 AND campaign_id = 'F'")->fetchColumn() === $floor, 'pop-up starší než retence dostane datum uvnitř retence (údržba ho nesmaže)');
    check($pdo->query("SELECT state FROM email_campaigns WHERE connection_id = 21 AND campaign_id = 'E'")->fetchColumn() === 'deleted'
        && array_column(allstat_get_email_automations($pdo, 21), 'campaign_id') === ['F'], 'automatizace, která z Leadhubu zmizela, je smazaná a z výpisu zmizí');

    allstat_email_retry_put($pdo, 21, ['ZZZ' => [time() + 3600, 1], 'F' => [time() + 3600, 1]]);
    allstat_email_retry_prune($pdo, 21, ['F' => ['popup', $today]]);
    check(array_keys(allstat_email_retry_get($pdo, 21)) === ['F'], 'odklady smazaných kampaní z mapy zmizí');
    $big = [];
    for ($i = 0; $i < 600; $i++) {
        $big['c' . $i] = [time() + $i, 1];
    }
    allstat_email_retry_put($pdo, 21, $big);
    $kept = allstat_email_retry_get($pdo, 21);
    check(count($kept) === ALLSTAT_EMAIL_RETRY_MAX && isset($kept['c599']) && !isset($kept['c0']), 'mapa odkladů má strop, odpadnou nejdřív končící');

    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}
