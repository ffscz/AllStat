<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/ecomail.php
 * Ecomail proti simulovanému API (žádná síť, žádný klíč): stránkování kampaní po 50, opakování po 429,
 * vyřazení konceptů, naplánovaných a jiných kanálů, den odeslání z UTC (i starý sent_at v místním čase),
 * A/B test, SMS mimo součty e-mailů, konverze podle dne odeslání, automatizace bez srážky id s kampaní,
 * snímky seznamů se zdravím, segmenty, historie odběratelů z kontaktů (bez e-mailů v datech), zdraví účtu,
 * detail kampaně, opakovaný běh bez zdvojení, test napojení a výpis detailu.
 * Založí dočasnou databázi a na konci ji smaže.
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

$campaign = static fn (int $id, int $status, ?string $sentAt, ?string $changedAt, string $title, array $extra = []): array => $extra + [
    'id' => $id, 'from_name' => 'Firma', 'from_email' => 'info@example.org', 'reply_to' => 'info@example.org', 'title' => $title,
    'subject' => 'Předmět ' . $title, 'ga' => 'utm_' . $id, 'sent_at' => $sentAt, 'created_at' => '2026-01-01 08:00:00', 'changed_at' => $changedAt,
    'updated_at' => '2026-01-01 08:00:00', 'recipients' => 100, 'status' => $status, 'scheduled_at' => null, 'template_id' => 1,
    'archive_url' => 'https://firma.ecomailapp.cz/campaigns/render/' . $id . '/hash', 'recepient_lists' => '[3]', 'smart_delivery' => null,
    'campaign_type' => 'email', 'parent_id' => null,
];
$campaigns = [
    $campaign(101, 3, '2026-11-10 08:00:00', '2026-11-10 08:00:05', 'Listopad 1'),
    $campaign(102, 3, '2026-11-20 23:20:00', '2026-11-20 23:30:00', 'Listopad 2'), // v Praze už 21. 11. 0:30
    $campaign(103, 3, '2026-06-01 10:54:38', '2026-06-01 08:55:21', 'Červen'), // starý sent_at v místním čase, changed_at v UTC
    $campaign(104, 3, '2026-11-30 23:10:00', null, 'Bez changed_at'), // jen sent_at (UTC), v Praze 1. 12.
    $campaign(105, 0, null, null, 'Koncept'),
    $campaign(106, 7, null, null, 'Naplánovaná', ['scheduled_at' => '2026-12-20 08:00:00']),
    $campaign(107, 4, '2026-11-05 08:00:00', '2026-11-05 08:00:00', 'Chyba při odeslání'),
    $campaign(108, 3, '2026-11-12 09:00:00', '2026-11-12 09:00:00', 'A/B předmět'),
    $campaign(109, 3, '2026-11-12 13:00:00', '2026-11-12 13:00:00', 'A/B předmět, vítěz', ['parent_id' => 108]),
    $campaign(110, 3, '2026-11-15 10:00:00', '2026-11-15 10:00:00', 'SMS výprodej', ['campaign_type' => 'sms']),
    $campaign(111, 3, '2026-11-16 10:00:00', '2026-11-16 10:00:00', 'Push', ['campaign_type' => 'push_notification']),
    $campaign(1, 3, '2025-02-01 09:00:00', '2025-02-01 09:00:00', 'První kampaň'), // stejné id jako automatizace 1
];
$fillers = 56 - count($campaigns);
for ($i = 1; count($campaigns) < 56; $i++) {
    $campaigns[] = $campaign(1000 + $i, 3, sprintf('2025-03-%02d 08:00:00', $i % 28 + 1), sprintf('2025-03-%02d 08:00:00', $i % 28 + 1), 'Stará ' . $i);
}
$stat = static fn (int $inject, int $bounce, int $open, int $click, int $unsub, int $conversions, float $value): array => [
    'inject' => $inject, 'delivery' => $inject - $bounce, 'delivery_rate' => 99.0, 'open' => $open, 'total_open' => $open * 2, 'open_rate' => 30.0,
    'prefetched' => 3, 'proxy' => 2, 'machine_open' => 5, 'total_user_open' => $open * 2 - 5, 'click' => $click, 'total_click' => $click * 3,
    'click_rate' => 5.0, 'bounce' => $bounce, 'bounce_rate' => 1.0, 'spam' => 1, 'spam_rate' => 0.1, 'unsub' => $unsub, 'unsub_rate' => 0.3,
    'conversions' => $conversions, 'conversions_value' => $value,
    'links' => [
        ['count' => 7, 'url' => 'https://example.org/akce?utm_source=ecomail&email=jan.novak@example.org', 'mail_name' => null],
        ['count' => 3, 'url' => 'https://example.org/akce#detail', 'mail_name' => null],
        ['count' => 2, 'url' => 'https://firma.ecomailapp.cz/public/unsubscribe/1/abc', 'mail_name' => null],
        ['count' => 1, 'url' => 'mailto:jan.novak@example.org', 'mail_name' => null],
        ['count' => 5, 'url' => 'https://example.org/u/jan.novak%40example.org', 'mail_name' => null],
    ],
    'ua' => ['' => ['count' => 4, 'versions' => []], 'Outlook' => ['count' => 9, 'versions' => []]],
    'os' => ['Windows' => ['count' => 10, 'versions' => []]],
    'location' => ['CZ' => ['count' => 12, 'regions' => ['' => ['count' => 12, 'cities' => []]]]],
];
$stats = [
    101 => $stat(1000, 10, 400, 50, 3, 4, 2500.5),
    102 => $stat(2000, 20, 600, 80, 5, 2, 1000.0),
    103 => $stat(800, 5, 300, 40, 2, 0, 0),
    104 => $stat(500, 0, 100, 10, 1, 1, 99.9),
    108 => $stat(100, 0, 40, 5, 0, 0, 0),
    109 => $stat(900, 9, 300, 30, 1, 1, 500),
    110 => $stat(300, 3, 0, 20, 0, 0, 0),
];
$pipeline = static fn (int $inject, int $bounce, int $conversions, float $value): array => [
    'triggered' => $inject, 'ended' => $inject - 10, 'send' => $inject, 'inject' => $inject, 'open' => 300, 'total_open' => 500, 'open_rate' => 40,
    'click' => 60, 'total_click' => 90, 'click_rate' => 8, 'bounce' => $bounce, 'soft_bounce' => 3, 'hard_bounce' => $bounce - 3, 'bounce_rate' => 1,
    'spam' => 0, 'unsub' => 2, 'conversions' => $conversions, 'conversions_value' => $value, 'delivery_rate' => 99,
];
$pipelines = [
    ['id' => 1, 'name' => 'Opuštěný košík', 'list_id' => 3, 'created_at' => '2026-01-15 10:00:00', 'updated_at' => '2026-02-01 10:00:00'],
    ['id' => 2, 'name' => 'Uvítací série', 'list_id' => 3, 'created_at' => '2026-03-01 23:30:00', 'updated_at' => '2026-03-01 23:30:00'], // v Praze 2. 3.
];
$pipelineStats = [1 => $pipeline(700, 7, 12, 8400), 2 => $pipeline(300, 3, 1, 100)];
$lists = [['id' => 3, 'name' => 'Newsletter', 'from_email' => 'info@example.org'], ['id' => 1, 'name' => 'První seznam'], ['id' => 6, 'name' => 'Newsletter']];
$segmentsByList = [3 => ['segments' => ['11' => ['id' => 11, 'name' => 'Aktivní', 'count' => 900], '12' => ['id' => 12, 'name' => 'Praha', 'count' => 300]]],
    6 => ['segments' => ['13' => ['id' => 13, 'name' => 'Aktivní', 'count' => 50]]]];
// Kontakty: jan je ve dvou seznamech (počítá se jednou, k dřívějšímu přihlášení), eva se odhlásila, zdroj s e-mailem se nesmí uložit.
$contacts = [
    3 => ['subscribed' => [
            ['email' => 'jan@example.org', 'status' => 1, 'subscribed_at' => '2026-11-02 10:00:00', 'unsubscribed_at' => null, 'source' => 'app_form'],
            // Skutečné API: ISO subscribed_at je o posun Prahy dřív, platí subscribed_at_utc (v Praze 3. 11.).
            ['email' => 'petr@example.org', 'status' => 1, 'subscribed_at' => '2026-11-02T22:30:00.000000Z', 'subscribed_at_utc' => '2026-11-02 23:30:00', 'unsubscribed_at' => null, 'source' => 'app_import'],
            ['email' => 'iva@example.org', 'status' => 1, 'subscribed_at' => '2026-11-05 08:00:00', 'unsubscribed_at' => null, 'source' => 'iva@example.org'],
        ],
        // Nedoručitelný: zdroj členství přepsaný na sp_log, původ je u kontaktu.
        'bounced' => [['email' => 'ola@example.org', 'status' => 4, 'subscribed_at' => '2026-11-06T08:00:00.000000Z', 'subscribed_at_utc' => '2026-11-06 09:00:00', 'unsubscribed_at' => null, 'source' => 'sp_log',
            'subscriber' => ['email' => 'ola@example.org', 'source' => 'app_form']]],
        'unsubscribed' => [['email' => 'eva@example.org', 'status' => 2, 'subscribed_at' => '2025-01-10 08:00:00', 'unsubscribed_at' => '2026-11-20 09:00:00', 'source' => 'form']],
    ],
    6 => ['subscribed' => [['email' => 'JAN@example.org', 'status' => 1, 'subscribed_at' => '2026-11-10 10:00:00', 'unsubscribed_at' => null, 'source' => 'api']]],
];
$listCounts = [
    3 => ['unknown' => 0, 'subscribed' => 1502, 'unsubscribed' => 71, 'hard_bounced' => 49, 'complained' => 0, 'unconfirmed' => 2],
    1 => ['unknown' => 0, 'subscribed' => 1, 'unsubscribed' => 1, 'hard_bounced' => 0, 'complained' => 0, 'unconfirmed' => 0],
    6 => ['unknown' => 0, 'subscribed' => 125, 'unsubscribed' => 0, 'hard_bounced' => 0, 'complained' => 0, 'unconfirmed' => 0],
];

$calls = [];
$rateLimitOnce = false;
$failures = []; // regulární výraz cesty => HTTP stav, kterým API odpoví
$GLOBALS['allstat_http_mock'] = static function (string $method, string $url, array $headers, ?string $body) use (&$calls, &$rateLimitOnce, &$failures, &$pipelines, &$campaigns, &$lists, $stats, $stat, $pipelineStats, $listCounts, $segmentsByList, $contacts): array {
    $calls[] = $url;
    if ($method !== 'GET' || $body !== null) {
        throw new RuntimeException('Ecomail se smí jen číst: ' . $method . ' ' . $url);
    }
    $path = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $json = static fn (int $status, array $data): array => ['status' => $status, 'json' => $data, 'body' => json_encode($data), 'headers' => []];
    if (($headers['key'] ?? '') !== 'EC_KEY') {
        return $json(401, ['message' => 'Wrong api key']);
    }
    foreach ($failures as $pattern => $status) {
        if (preg_match($pattern, $path)) {
            return $status === 0 ? ['status' => 0, 'json' => null, 'body' => '', 'headers' => [], 'error' => 'timeout', 'elapsed' => 30.0]
                : $json($status, ['message' => 'Simulated ' . $status]);
        }
    }

    if ($path === '/campaigns') {
        if ($rateLimitOnce) {
            $rateLimitOnce = false;
            return ['status' => 429, 'json' => null, 'body' => 'Too Many Requests', 'headers' => ['retry-after' => '1']];
        }
        $perPage = (int) ($q['per_page'] ?? 20);
        if ($perPage > 50) {
            return $json(422, ['errors' => ['per_page' => ['The per page may not be greater than 50.']]]);
        }
        return $json(200, array_slice($campaigns, ((int) ($q['page'] ?? 1) - 1) * $perPage, $perPage));
    }
    if (preg_match('~^/campaigns/(\d+)/stats$~', $path, $m)) {
        return $json(200, ['stats' => $stats[(int) $m[1]] ?? $stat(100, 1, 30, 3, 0, 0, 0)]);
    }
    if ($path === '/pipelines') {
        return $json(200, $pipelines);
    }
    if (preg_match('~^/pipelines/(\d+)/stats$~', $path, $m) && isset($pipelineStats[(int) $m[1]])) {
        return $json(200, ['stats' => $pipelineStats[(int) $m[1]]]);
    }
    if ($path === '/lists') {
        return $json(200, $lists);
    }
    if (preg_match('~^/lists/(\d+)/segments$~', $path, $m)) {
        return isset($segmentsByList[(int) $m[1]]) ? $json(200, $segmentsByList[(int) $m[1]]) : $json(200, ['segments' => []]);
    }
    if (preg_match('~^/lists/(\d+)/subscribers$~', $path, $m)) {
        $rows = $contacts[(int) $m[1]][(string) ($q['status'] ?? 'subscribed')] ?? [];
        $perPage = (int) ($q['per_page'] ?? 20);
        $page = array_slice($rows, ((int) ($q['page'] ?? 1) - 1) * $perPage, $perPage);
        // Jako skutečné API (Laravel): current_page a last_page.
        return $json(200, ['data' => $page, 'current_page' => (int) ($q['page'] ?? 1), 'last_page' => max(1, (int) ceil(count($rows) / max(1, $perPage))), 'total' => count($rows), 'per_page' => $perPage]);
    }
    if ($path === '/domains') {
        return $json(200, [['name' => 'example.org', 'valid' => true, 'blocked' => false, 'type' => 'sending'], ['name' => 'stara.example', 'valid' => false, 'blocked' => false, 'type' => 'sending']]);
    }
    if ($path === '/transactional/stats') {
        return $json(404, ['message' => 'Transactional not enabled']);
    }
    if ($path === '/transactional/stats/doi') {
        return $json(200, ['stats' => ['open_rate' => 70, 'click_rate' => 60, 'count_injected' => 100, 'count_delivered' => 98, 'count_unique_rendered' => 70,
            'count_unique_clicked' => 60, 'count_bounce' => 2, 'count_spam_complaint' => 0, 'count_rejected' => 0]]);
    }
    if (preg_match('~^/lists/(\d+)$~', $path, $m) && isset($listCounts[(int) $m[1]])) {
        return $json(200, ['list' => ['id' => $m[1], 'active_subscribers' => $listCounts[(int) $m[1]]['subscribed']], 'subscribers' => $listCounts[(int) $m[1]]]);
    }

    throw new RuntimeException('Neočekávaný požadavek: ' . $method . ' ' . $url); // pojistka: nikdy skutečná síť
};

$dbName = 'allstat_test_ecomail_' . getmypid();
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
    $sid = (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = 'ecomail'")->fetchColumn();
    check($sid > 0, 'migrace založila zdroj Ecomail');
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Test', 'example.org')");
    $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, property_id, api_base_url, status, is_enabled) VALUES (22, 1, ?, 'firma.ecomailapp.cz', 'https://api2.ecomailapp.cz', 'ok', 1)")
        ->execute([$sid]);
    $conn = $pdo->query('SELECT ds.*, s.provider_key FROM domain_sources ds JOIN data_sources s ON s.id = ds.source_id WHERE ds.id = 22')->fetch();
    check(allstat_connection_urls_error($conn) === null, 'API adresa Ecomailu je povolená');

    echo "Test napojení\n";
    $calls = [];
    $ok = allstat_ecomail_test($conn, 'EC_KEY');
    check($ok['ok'] === true && $ok['http'] === 200 && str_contains($ok['message'], '3') && count($calls) === 1, 'platný klíč projde jedním voláním (3 seznamy)');
    $bad = allstat_ecomail_test($conn, 'WRONG');
    check($bad['ok'] === false && $bad['http'] === 401 && str_contains($bad['message'], 'API klíč neplatí'), 'neplatný klíč: srozumitelná hláška');
    check(allstat_ecomail_test($conn, '  ')['ok'] === false, 'prázdný klíč se neposílá');

    echo "Synchronizace\n";
    $calls = [];
    $rateLimitOnce = true;
    $res = allstat_engine_ecomail($pdo, [], $conn, 'EC_KEY', '2026-12-01', '2026-12-09', allstat_sync_recipe('ecomail'));
    $called = static function (string $needle) use (&$calls): int {
        return count(array_filter($calls, static fn (string $u): bool => str_contains($u, $needle)));
    };
    check($called('/campaigns?per_page=50&page=1') === 2, 'po 429 se volání zopakuje');
    check($called('/campaigns?per_page=50&page=2') === 1 && $called('page=3') === 0, 'kampaně ze dvou stránek po 50, neúplná stránka je konec');
    check($res['pending'] === 0 && $res['progress'] === 12 - 4 + $fillers + 2 && str_contains($res['summary'], 'seznamy 3'), 'vše stihnuto v jednom běhu: ' . $res['summary']);
    $ids = $pdo->query('SELECT campaign_id FROM email_campaigns WHERE connection_id = 22')->fetchAll(PDO::FETCH_COLUMN);
    check(!array_intersect(['105', '106', '107', '111'], $ids) && in_array('101', $ids, true), 'koncepty, naplánované, chybové a push kampaně se neukládají');
    $row = static fn (string $id): array => $pdo->query("SELECT * FROM email_campaigns WHERE connection_id = 22 AND campaign_id = " . $pdo->quote($id))->fetch() ?: [];
    check($row('102')['metric_date'] === '2026-11-21' && $row('102')['sent_at'] === '2026-11-21 00:30:00', 'den odeslání z UTC v zóně aplikace (21. 11.)');
    check($row('103')['metric_date'] === '2026-06-01' && $row('103')['sent_at'] === '2026-06-01 10:55:21', 'starý sent_at v místním čase se nepoužije, rozhoduje changed_at v UTC');
    check($row('104')['metric_date'] === '2026-12-01', 'bez changed_at se bere sent_at v UTC');
    $a = $row('101');
    check([(int) $a['recipients'], (int) $a['delivered'], (int) $a['unique_opens'], (int) $a['opens'], (int) $a['unique_clicks'], (int) $a['clicks']] === [1000, 990, 400, 800, 50, 150],
        'odesláno, doručeno, unikátní a všechna otevření a prokliky');
    check([(int) $a['bounces'], (int) $a['spam_complaints'], (int) $a['unsubscribes'], (int) $a['orders'], (float) $a['revenue']] === [10, 1, 3, 4, 2500.5]
        && $a['utm_campaign'] === 'utm_101' && $a['subject'] === 'Předmět Listopad 1' && $a['state'] === 'sent', 'odrazy, spam, odhlášení, konverze a jejich hodnota, UTM a předmět');
    check($a['stats_at'] !== null && $a['orders_at'] !== null && $a['currency'] === null, 'statistiky i konverze označené jako stažené, měnu API nedává');
    $extra = json_decode((string) $a['extra_json'], true);
    check($extra['links'] === [['url' => 'https://example.org/akce', 'clicks' => 10]], 'odkazy bez query a kotvy, bez systémových odkazů Ecomailu a mailto');
    check($extra['machine_opens'] === 5 && $extra['human_opens'] === 795 && $extra['clients'] === ['Outlook' => 9, 'unknown' => 4] && $extra['countries'] === ['CZ' => 12], 'strojová otevření, klienti a země v extra_json');
    check($row('108')['kind'] === 'ab' && $row('109')['kind'] === 'ab' && $row('110')['kind'] === 'sms' && $row('1001')['kind'] === 'campaign', 'A/B test (rodič i varianta), SMS, běžná kampaň');
    $p1 = $row('pipeline-1');
    check($row('1')['kind'] === 'campaign' && $p1['kind'] === 'automation' && $p1['name'] === 'Opuštěný košík', 'automatizace se nepotká s kampaní stejného id');
    check((int) $p1['recipients'] === 700 && (int) $p1['delivered'] === 693 && (int) $p1['orders'] === 12 && (float) $p1['revenue'] === 8400.0
        && json_decode((string) $p1['extra_json'], true)['triggered'] === 700, 'statistiky automatizace, doručené = odesláno - odrazy');
    check($row('pipeline-2')['metric_date'] === '2026-03-02', 'automatizace s datem založení v zóně aplikace');
    $text = (string) $pdo->query("SELECT GROUP_CONCAT(CONCAT_WS('|', name, subject, utm_campaign, extra_json) SEPARATOR '|') FROM email_campaigns WHERE connection_id = 22")->fetchColumn()
        . (string) $pdo->query('SELECT GROUP_CONCAT(dimension) FROM provider_metrics_daily WHERE connection_id = 22')->fetchColumn();
    check($text !== '' && !str_contains($text, '@') && stripos($text, '%40') === false, 'žádné e-mailové adresy v uložených datech (ani zakódované)');

    $sum = static fn (string $key, string $dim = ''): float => (float) $pdo->query("SELECT COALESCE(SUM(metric_value), 0) FROM provider_metrics_daily WHERE connection_id = 22 AND metric_key = " . $pdo->quote($key) . ' AND dimension = ' . $pdo->quote($dim))->fetchColumn();
    $day = static fn (string $key, string $date, string $dim = ''): float => (float) $pdo->query("SELECT COALESCE(SUM(metric_value), 0) FROM provider_metrics_daily WHERE connection_id = 22 AND dimension = " . $pdo->quote($dim) . " AND metric_key = " . $pdo->quote($key) . ' AND metric_date = ' . $pdo->quote($date))->fetchColumn();
    check($day('emails_sent', '2026-11-10') === 1000.0 && $day('emails_sent', '2026-11-21') === 2000.0 && $day('emails_sent', '2026-11-12') === 1000.0, 'odeslané e-maily podle dne odeslání, A/B rodič i varianta');
    check($day('emails_sent', '2026-11-15') === 0.0, 'SMS se do odeslaných e-mailů nesčítá');
    $expectedSent = 1000 + 2000 + 800 + 500 + 100 + 900 + 100 + 100 * $fillers;
    check($sum('emails_sent') === (float) $expectedSent, 'součet odeslaných bez automatizací a SMS (' . $expectedSent . ')');
    check($day('orders', '2026-11-10') === 4.0 && abs($day('revenue', '2026-11-10') - 2500.5) < 0.001, 'konverze a tržby podle dne odeslání kampaně');
    check($sum('orders') === 8.0 && abs($sum('revenue') - 4100.4) < 0.001, 'součet konverzí a tržeb bez automatizací (8, 4 100,40)');
    $today = date('Y-m-d');
    check($day('subscribers', $today) === 1502.0, 'odběratelé = přihlášení největšího seznamu');
    check($day('list_subscribed', $today, 'Newsletter') === 1502.0 && $day('list_subscribed', $today, 'Newsletter (#6)') === 125.0 && $day('list_subscribed', $today, 'První seznam') === 1.0,
        'snímek seznamů podle názvu, stejný název odlišený číslem seznamu');
    check($day('list_unsubscribed', $today, 'Newsletter') === 71.0 && $day('list_total', $today, 'Newsletter') === 1624.0, 'odhlášení a kontakty seznamu ve všech stavech');
    check($day('automation_sent_total', $today) === 1000.0, 'snímek odeslaných e-mailů automatizací');
    check($day('list_unconfirmed', $today, 'Newsletter') === 2.0 && $day('list_bounced', $today, 'Newsletter') === 49.0 && $day('list_complained', $today, 'Newsletter') === 0.0,
        'zdraví seznamu: nepotvrzení, nedoručitelní, stížnosti');
    check($day('segment_users', $today, 'Aktivní (Newsletter)') === 900.0 && $day('segment_users', $today, 'Praha (Newsletter)') === 300.0 && $day('segment_users', $today, 'Aktivní (Newsletter (#6))') === 50.0,
        'segmenty s počty, při víc seznamech vždy s názvem seznamu');
    check($day('new_contacts', '2026-11-02') === 1.0 && $day('new_contacts', '2026-11-03') === 1.0 && $day('new_contacts', '2026-11-10') === 0.0 && $day('new_contacts', '2026-11-05') === 1.0,
        'noví kontakty podle prvního přihlášení v zóně aplikace, kontakt ve dvou seznamech jednou');
    check($day('new_contacts_source', '2026-11-02', 'form') === 1.0 && $day('new_contacts_source', '2026-11-03', 'import') === 1.0 && $day('new_contacts_source', '2026-11-05', 'other') === 1.0,
        'zdroj přihlášení, zdroj s e-mailem jako jiný (other)');
    check(!str_contains(allstat_ecomail_error(['status' => 200, 'json' => null, 'body' => '{"data":[{"email":"jan.novak@example.org']), '@'), 'useknutá odpověď 200: tělo s e-mailem se do hlášky nedostane');
    check(allstat_ecomail_source_label('Jan Novák +420777123456') === 'other' && allstat_ecomail_source_label('https://x.cz/f?u=1') === 'other'
        && allstat_ecomail_source_label('Form') === 'form' && allstat_ecomail_source_label('app_form') === 'form' && allstat_ecomail_source_label(null) === 'unknown'
        && allstat_ecomail_source_label('sp_log') === 'unknown', 'zdroj: jen krátké kódy, volný text jako other, sjednocená velikost písmen');
    check($day('new_contacts', '2026-11-06') === 1.0 && $day('new_contacts_source', '2026-11-06', 'form') === 1.0 && $day('new_contacts_source', '2026-11-06', 'sp_log') === 0.0,
        'nedoručitelný kontakt: zdroj z kontaktu místo sp_log');
    check(allstat_email_source_name('form') === 'Formulář' && allstat_email_source_name('api') === 'API' && allstat_email_source_name('jiny') === 'jiny', 'čitelné názvy zdrojů');
    check($day('unsubscribed_contacts', '2026-11-20') === 1.0 && $sum('unsubscribed_contacts') === 1.0, 'odhlášení podle dne odhlášení');
    $healthDim = ALLSTAT_EMAIL_HEALTH_DIMENSION;
    check($day('domain_status', $today, 'example.org') === 1.0 && $day('domain_status', $today, 'stara.example') === 0.0 && $day('doi_delivered', $today, $healthDim) === 98.0
        && $day('doi_unique_clicks', $today, $healthDim) === 60.0 && $sum('trans_delivered', $healthDim) === 0.0, 'zdraví účtu: domény, potvrzovací e-maily, transakční nezapnuté bez chyby');
    $cx = json_decode((string) $row('101')['extra_json'], true);
    check(($cx['archive_url'] ?? '') === 'https://firma.ecomailapp.cz/campaigns/render/101/hash' && ($cx['list_ids'] ?? []) === [3], 'webová verze a cílové seznamy kampaně');
    $det = allstat_get_email_campaign_detail($pdo, 22, '101');
    check($det !== null && $det['lists'] === ['Newsletter'] && $det['machine_opens'] === 5 && $det['links'][0]['clicks'] === 10 && $det['clicks_per_clicker'] === 3.0,
        'detail kampaně: názvy seznamů, strojová otevření, odkazy, prokliky na klikajícího');

    echo "Opakovaný běh\n";
    $state = static fn (): array => [$sum('emails_sent'), $sum('orders'), $sum('revenue'), (int) $pdo->query('SELECT COUNT(*) FROM email_campaigns WHERE connection_id = 22')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM provider_metrics_daily WHERE connection_id = 22')->fetchColumn()];
    $age = static fn (string $interval = '1 HOUR') => $pdo->exec("UPDATE email_campaigns SET stats_at = stats_at - INTERVAL $interval, orders_at = orders_at - INTERVAL $interval WHERE connection_id = 22");
    $run = static fn (string $key = 'EC_KEY'): array => allstat_engine_ecomail($pdo, [], $conn, $key, '2026-12-01', '2026-12-09', allstat_sync_recipe('ecomail'));
    $before = $state();
    $calls = [];
    $res = $run();
    check($called('/stats') === 0 && $res['progress'] === 0 && $res['pending'] === 0 && $state() === $before,
        'hned opakovaný běh (Stáhnout historii) čerstvé statistiky znovu nestahuje, smyčka skončí');
    $age();
    $calls = [];
    $pipelines = array_slice($pipelines, 0, 1); // automatizace 2 v Ecomailu smazaná
    $campaigns[0]['changed_at'] = '2026-11-11 08:00:00'; // kampaň 101: posunutý changed_at
    $res = $run();
    check($state() === $before, 'opakovaný běh nic nezdvojí');
    check($called('/campaigns/1001/stats') === 0 && $called('/campaigns/103/stats') === 0, 'staré kampaně se čerstvými čísly se znovu nestahují');
    check($called('/pipelines/1/stats') === 1 && $called('/pipelines/2/stats') === 0, 'automatizace se obnovují při každém běhu, smazaná už ne');
    check($called('/lists') === 0, 'seznamy jen jednou denně');
    check($row('pipeline-2')['state'] === 'deleted' && $day('automation_sent_total', $today) === 1000.0, 'smazaná automatizace se skryje, celoživotní snímek neklesne');
    check($row('101')['metric_date'] === '2026-11-10' && $row('101')['sent_at'] === '2026-11-10 09:00:05', 'den odeslání uložené kampaně se už nemění');

    echo "Chyby API\n";
    $pdo->exec("UPDATE email_campaigns SET stats_at = '2000-01-01 00:00:00' WHERE connection_id = 22 AND campaign_id = '1'");
    $campaigns[] = $campaign(112, 3, '2026-12-05 09:00:00', '2026-12-05 09:00:00', 'Nová, Ecomail ji odmítne');
    $failures = ['~^/campaigns/1/stats$~' => 404, '~^/campaigns/112/stats$~' => 404];
    $res = $run();
    check(str_contains($res['summary'], '2 bez statistik') && $sum('emails_sent') === (float) $expectedSent, 'kampaň odmítnutá API nezastaví ostatní a zachová čísla');
    check($row('1')['stats_at'] > '2000-01-01 00:00:00' && (int) $row('1')['recipients'] === 100, 'odmítnutí se zapamatuje, kampaň nepůjde v každém běhu první');
    check($row('112')['stats_at'] === null && isset(allstat_email_retry_get($pdo, 22)['112']), 'nová odmítnutá kampaň se odloží a neukazuje se s nulami');
    array_pop($campaigns);
    $pdo->exec("DELETE FROM email_campaigns WHERE connection_id = 22 AND campaign_id = '112'");
    $pdo->exec("DELETE FROM allstat_settings WHERE setting_key = 'email.retry.22'");

    $age('8 DAY'); // všechny kampaně k obnově
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE connection_id = 22 AND metric_key = 'subscribers'");
    $failures = ['~^/campaigns/101/stats$~' => 500, '~^/lists/1$~' => 0];
    $lists = array_reverse($lists);
    $res = $run();
    check(str_contains($res['summary'], '1 selhalo') && $res['progress'] > 0 && (int) $row('101')['recipients'] === 1000, 'chyba 5xx jedné kampaně nezastaví ostatní, čísla zůstanou');
    check(str_contains($res['summary'], '1 seznamů selhalo') && $day('list_subscribed', $today, 'Newsletter') === 1502.0, 'seznam, který selže, nezablokuje snímek ostatních');
    check($day('subscribers', $today) === 0.0, 'odběratelé se nezapíšou z neúplných seznamů (selhaný seznam mohl být největší)');
    $failures = [];
    $run();
    check($day('subscribers', $today) === 1502.0, 'další běh téhož dne seznamy dotáhne a odběratele zapíše');
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE connection_id = 22 AND metric_key = 'subscribers'");
    $failures = ['~^/lists/1$~' => 404];
    $res = $run();
    check(!str_contains($res['summary'], 'seznamů selhalo') && $day('subscribers', $today) === 1502.0, 'smazaný seznam (404) odběratele nezablokuje');
    $failures = [];
    check($day('list_subscribed', $today, 'Newsletter') === 1502.0 && $day('list_subscribed', $today, 'Newsletter (#6)') === 125.0, 'stejné názvy seznamů nezávisí na pořadí odpovědi');

    $age('8 DAY');
    $failures = ['~/stats$~' => 503];
    $calls = [];
    try {
        $run();
        check(false, 'výpadek statistik musí sync ohlásit');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'HTTP 503') && $called('/stats') === ALLSTAT_ECOMAIL_MAX_FAILURES && $state() === $before,
            'výpadek API: po ' . ALLSTAT_ECOMAIL_MAX_FAILURES . ' chybách konec, chyba ohlášená, data beze změny');
    }
    $failures = [];
    try {
        allstat_engine_ecomail($pdo, [], $conn, 'WRONG', '2026-12-01', '2026-12-09', allstat_sync_recipe('ecomail'));
        check(false, 'neplatný klíč musí sync zastavit');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'API klíč neplatí') && !str_contains($e->getMessage(), 'WRONG'), 'neplatný klíč zastaví sync, hláška klíč neprozradí');
    }

    echo "Zobrazení\n";
    $camps = allstat_get_email_campaigns($pdo, 22, '2026-11-01', '2026-11-30');
    check(array_column($camps, 'campaign_id') === ['102', '110', '109', '108', '101'], 'kampaně v období od nejnovější i s SMS');
    check($camps[4]['open_rate'] === round(400 / 990 * 100, 1), 'míra otevření z doručených');
    $autos = allstat_get_email_automations($pdo, 22);
    check(array_column($autos, 'campaign_id') === ['pipeline-1'], 'automatizace bez smazaných');
    $kpis = allstat_get_email_kpis($pdo, 1, 22, '2026-11-01', '2026-11-30', 'day');
    $tiles = array_column($kpis['metrics'], 'displayValue', 'key');
    check($tiles['emails_sent'] === allstat_number(4000, 0) && $tiles['orders'] === allstat_number(7, 0), 'dlaždice: odesláno 4 000, konverze 7 v listopadu');

    $_SESSION = [];
    require_once __DIR__ . '/../views/_ui.php';
    $selectedProvider = ['name' => 'Ecomail', 'provider_key' => 'ecomail'];
    $emailCampaigns = $camps;
    $emailAutomations = $autos;
    $emailLists = allstat_get_email_snapshots($pdo, 22, 'list_subscribed', '2026-11-01', $today);
    $emailSegments = allstat_get_email_snapshots($pdo, 22, 'segment_users', '2026-11-01', $today);
    $emailCurrency = 'CZK';
    $emailLists = allstat_get_email_lists($pdo, 22, '2026-11-01', $today);
    $emailDetail = allstat_get_email_campaign_detail($pdo, 22, '101');
    $emailFlow = allstat_get_email_contact_flow($pdo, 22, '2026-11-01', '2026-11-30');
    $emailSources = allstat_get_email_contact_sources($pdo, 22, '2026-11-01', '2026-11-30');
    $emailHealth = allstat_get_email_health($pdo, 22);
    $emailTestCount = 1;
    check($emailFlow === ['new_contacts' => 4.0, 'unsubscribed' => 1.0, 'net' => 3.0] && count($emailSources) === 3, 'souhrn odběratelů a zdrojů v listopadu');
    check($emailHealth['doi']['click_rate'] === round(60 / 98 * 100, 1) && $emailHealth['trans'] === null && count($emailHealth['domains']) === 2, 'zdraví účtu pro zobrazení');
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool { throw new ErrorException($msg, 0, $no, $file, $line); });
    ob_start();
    include __DIR__ . '/../views/provider/ecomail.php';
    $html = (string) ob_get_clean();
    restore_error_handler();
    check(str_contains($html, 'Listopad 2') && str_contains($html, 'Opuštěný košík') && str_contains($html, 'Newsletter (#6)') && !str_contains($html, 'Uvítací série'), 'výpis detailu bez varování PHP');
    check(str_contains($html, 'id="kampan"') && str_contains($html, 'example.org/akce') && str_contains($html, 'Odkud se noví přihlásili') && str_contains($html, 'Zdraví účtu')
        && str_contains($html, 'campaign=101'), 'detail kampaně, zdroje přihlášení, zdraví účtu a odkazy na detail');
    check(!preg_match('/[\x{2014}\x{2022}\x{00B7}]/u', $html), 'výpis bez dlouhé pomlčky a puntíků');

    echo "Retence\n";
    $pdo->exec("UPDATE allstat_settings SET setting_value = '300' WHERE setting_key = 'storage.metric_retention_days'");
    $cutoff = (new DateTimeImmutable('today'))->modify('-300 days')->format('Y-m-d');
    $pdo->prepare('DELETE FROM email_campaigns WHERE connection_id = 22 AND metric_date < ?')->execute([$cutoff]); // jako denní údržba
    $age();
    $calls = [];
    $res = $run();
    check((int) $pdo->query("SELECT COUNT(*) FROM email_campaigns WHERE connection_id = 22 AND kind <> 'automation' AND metric_date < " . $pdo->quote($cutoff))->fetchColumn() === 0
        && $called('/campaigns/1001/stats') === 0, 'kampaně starší než retence se po údržbě znovu nezakládají ani nestahují');
    check($row('pipeline-1')['metric_date'] > $cutoff, 'stará automatizace má datum uvnitř retence, údržba ji nesmaže');

    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}
