<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/sync-guard.php
 * Stažení nesmí vynulovat ani smazat starší uložená čísla. Každý zdroj projde celou synchronizací proti podvrženému API,
 * které za staré dny vrací nuly nebo prázdnou odpověď (žádná síť, žádný token). Clarity tu není, zapisuje jen poslední den.
 * Dál: oprava jednoho čísla na nulu projde, stažení přerušené v kterémkoli místě ani dvě stažení najednou nic nezničí,
 * dny Instagramu sedí s Business Suite a posunutý dosah se sám opraví, čísla příspěvků nespadnou na nulu.
 * Potřebuje lokální MySQL, založí si vlastní dočasnou databázi (ALLSTAT_TEST_DSN / _USER / _PASS, výchozí
 * root@127.0.0.1 bez hesla) a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/providers.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/sync.php';
require_once __DIR__ . '/../lib/migrations.php';

// Držitel zámku pro zkoušku dvou stahování najednou: php sync-guard.php --lock <zámek> <sekundy>
if (($argv[1] ?? '') === '--lock') {
    $db = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '');
    $db->query('SELECT GET_LOCK(' . $db->quote($argv[2]) . ', 5)')->fetchColumn();
    echo "drzim\n";
    usleep((int) ((float) $argv[3] * 1000000));
    exit;
}

define('ALLSTAT_THUMBS_DIR', sys_get_temp_dir() . '/allstat-test-thumbs-guard-' . getmypid());
date_default_timezone_set('Europe/Prague');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

$ago = static fn (string $shift): string => (new DateTimeImmutable('today'))->modify($shift)->format('Y-m-d');
$range = static function (string $from, string $to): array {
    for ($d = new DateTimeImmutable($from), $out = []; $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) { $out[] = $d->format('Y-m-d'); }

    return $out;
};
$config = ['app' => ['timezone' => 'Europe/Prague'], 'security' => ['encryption_key' => str_repeat('k', 32)]];

$dbName = 'allstat_test_guard_' . getmypid();
$pdo = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");

try {
    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($srcDb))->fetchAll() as $t) {
        $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");
    allstat_migrate($pdo);

    $nextId = 0;
    $connect = static function (string $provider, string $property, array $extra = []) use ($pdo, $config, &$nextId): array {
        $id = ++$nextId;
        $sid = (int) $pdo->query('SELECT id FROM data_sources WHERE provider_key = ' . $pdo->quote($provider))->fetchColumn();
        if ($sid === 0) { throw new RuntimeException('Chybí zdroj ' . $provider); }
        $pdo->exec("INSERT INTO domains (id, name, url) VALUES ($id, 'Test $id', 'example$id.org')");
        $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, access_token_enc, status, is_enabled) VALUES (?, ?, ?, 't', ?, ?, 'ok', 1)")
            ->execute([$id, $id, $sid, $property, allstat_encrypt_secret('TOKEN', $config)]);

        return array_replace((array) allstat_get_connection($pdo, $id), $extra);
    };
    $sync = static fn (array $c, string $from, string $to): array => allstat_sync_connection($pdo, $config, $c, $from, $to, 'backfill');
    $put = static function (array $c, string $date, string $key, float $value, string $dimension = '') use ($pdo): void {
        allstat_pm_put(allstat_pm_statement($pdo), (int) $c['domain_id'], (int) $c['source_id'], (int) $c['id'], $date, $key, $value, $dimension);
    };
    $get = static function (array $c, string $date, string $key, string $dimension = '') use ($pdo): ?float {
        $s = $pdo->prepare('SELECT metric_value FROM provider_metrics_daily WHERE connection_id = ? AND metric_date = ? AND metric_key = ? AND dimension = ?');
        $s->execute([(int) $c['id'], $date, $key, $dimension]);
        $v = $s->fetchColumn();

        return $v === false ? null : (float) $v;
    };
    $reply = static fn (mixed $json, int $status = 200): array => ['status' => $status, 'json' => $json, 'body' => (string) json_encode($json), 'headers' => []];
    $mock = static function (callable $handler) use ($reply): void {
        $GLOBALS['allstat_http_mock'] = static fn (string $method, string $url, array $headers = [], mixed $body = null): array => $handler($url, is_string($body) ? $body : '') ?? $reply(['data' => []]);
    };

    // --- 1. staré dny: zdroj vrací nuly nebo nic -----------------------------------------------------------------
    $from = $ago('-100 days');
    $to = $ago('-71 days');
    $days = $range($from, $to);
    $ads = ['impressions', 'clicks', 'cost', 'conversions', 'conversion_value'];
    $campaign = ['campaign_impressions', 'campaign_clicks', 'campaign_cost', 'campaign_conversions', 'campaign_value'];
    $metaZeros = static fn (string $url, string $end): array => array_map(static fn (string $name): array => ['name' => $name, 'values' => array_map(
        static fn (string $d): array => ['value' => 0, 'end_time' => (new DateTimeImmutable($d))->modify($end)->format('Y-m-d') . 'T07:00:00+0000'], $days)],
        explode(',', urldecode(preg_match('/[?&]metric=([^&]+)/', $url, $m) ? $m[1] : '')));
    $sources = [
        'google_business' => ['locations/555', ['impressions', 'website_clicks', 'call_clicks'], ['prázdná odpověď' => static fn (string $url): array => $reply(['multiDailyMetricTimeSeries' => []])]],
        'google_ads' => ['1234567890', [...$ads, ...$campaign], ['nuly' => static fn (string $url, string $body): array => $reply(str_contains($body, 'FROM customer')
            ? [['results' => array_map(static fn (string $d): array => ['segments' => ['date' => $d], 'metrics' => ['impressions' => '0', 'clicks' => '0', 'costMicros' => '0']], $days)]] : [])]],
        'openai_ads' => ['acc', [...$ads, ...$campaign], ['prázdná odpověď' => static fn (string $url): array => $reply(['data' => [], 'has_more' => false])]],
        'tiktok_ads' => ['7000123', [...$ads, ...$campaign], ['prázdná odpověď' => static fn (string $url): array => $reply(['code' => 0, 'message' => 'OK', 'data' => ['list' => [], 'page_info' => ['total_page' => 1]]])]],
        'facebook_pages' => ['111', ['reach', 'page_impressions', 'new_follows'], ['nuly' => static fn (string $url): ?array => str_contains($url, 'period=day') ? $reply(['data' => $metaZeros($url, '+1 day')]) : null]],
        'instagram_business' => ['222', ['reach'], ['nuly' => static fn (string $url): ?array => str_contains($url, 'period=day') && !str_contains($url, 'total_value') ? $reply(['data' => $metaZeros($url, '+0 days')]) : null]],
        'linkedin_company' => ['333', ['impressions', 'clicks', 'likes'], ['nuly' => static function (string $url) use ($reply): ?array {
            if (!preg_match('/start:(\d+),end:(\d+)/', $url, $m)) { return $reply(['elements' => []]); }
            for ($t = intdiv((int) $m[1], 86400000) * 86400, $out = []; $t < (int) $m[2] / 1000; $t += 86400) { $out[] = ['timeRange' => ['start' => $t * 1000], 'totalShareStatistics' => ['impressionCount' => 0, 'clickCount' => 0]]; }

            return $reply(['elements' => $out]);
        }]],
        'youtube' => ['UCabc', ['views', 'watch_time_min', 'likes'], ['nuly' => static function (string $url) use ($reply, $days): array {
            if (str_contains($url, '/channels?')) { return $reply(['items' => [['id' => 'UCabc', 'snippet' => ['title' => 'Kanál'], 'statistics' => ['subscriberCount' => '5'], 'contentDetails' => ['relatedPlaylists' => ['uploads' => '']]]]]); }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $names = explode(',', (string) ($q['metrics'] ?? ''));

            return $reply(['columnHeaders' => array_map(static fn (string $n): array => ['name' => $n], ['day', ...$names]),
                'rows' => ($q['dimensions'] ?? '') === 'day' ? array_map(static fn (string $d): array => [$d, ...array_fill(0, count($names), 0)], $days) : []]);
        }]],
        'seznam_wmt' => ['https://example.org', ['indexed', 'downloaded', 'doc_count'], ['nuly' => static fn (string $url): array => $reply(array_map(static fn (string $d): array => ['date' => $d, 'counts' => []], $days))]],
        'bing_wmt' => ['https://example.org', ['clicks', 'impressions', 'in_index'], ['nuly' => static fn (string $url): array => $reply(['d' => str_contains($url, 'GetRankAndTrafficStats') || str_contains($url, 'GetCrawlStats')
            ? array_map(static fn (string $d): array => ['Date' => '/Date(' . (strtotime($d . ' 12:00:00 UTC') * 1000) . ')/', 'Clicks' => 0, 'Impressions' => 0, 'InIndex' => 0], $days) : []])]],
    ];
    // Reklamní systémy s vlastním tvarem odpovědi: nuly u účtu i kampaně, u Microsoftu a Mety navíc prázdná odpověď.
    $gmcDate = static fn (string $d): array => array_combine(['year', 'month', 'day'], array_map('intval', explode('-', $d)));
    $gmcQuery = static fn (string $body): string => (string) (json_decode($body, true)['query'] ?? '');
    $csvZip = static function (array $rows): string {
        $csv = implode("\n", array_map(static fn (array $row): string => implode(',', $row), $rows)) . "\n";
        $file = (string) tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('report.csv', $csv);
        $zip->close();
        $data = (string) file_get_contents($file);
        unlink($file);

        return $data;
    };
    $microsoft = static function (array $dates, array $values = [0, 0, 0, 0, 0]) use ($reply, $csvZip): Closure {
        $campaigns = false;

        return static function (string $url, string $body) use ($reply, $csvZip, $dates, $values, &$campaigns): array {
            if (str_ends_with($url, '/Submit')) { $campaigns = str_contains($body, 'CampaignName'); return $reply(['ReportRequestId' => $campaigns ? 'k' : 'u']); }
            if (str_ends_with($url, '/Poll')) { return $reply(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => 'https://example.blob.core.windows.net/report.zip?sig=t']]); }
            $head = ['TimePeriod', 'AccountId', 'AccountName', 'CurrencyCode', 'CampaignId', 'CampaignName', 'Impressions', 'Clicks', 'Spend', 'ConversionsQualified', 'Revenue'];

            return ['status' => 200, 'body' => $csvZip([$head, ...array_map(static fn (string $d): array => [$d, '1', 'Test', 'CZK', '9', 'Jaro', ...$values], $dates)]), 'headers' => []];
        };
    };
    $microsoftExtra = ['property_id' => '123', 'config_json' => json_encode(['customer_id' => '456', 'developer_token' => 'dev']), 'api_base_url' => 'https://reporting.api.bingads.microsoft.com',
        'auth_url' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize', 'token_url' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token'];
    $sources += [
        'meta_ads' => ['act_1', ['spend', 'impressions', 'clicks', 'reach', 'campaign_spend', 'campaign_impressions'], [
            'nuly' => static fn (string $url): array => $reply(['data' => str_contains($url, 'level=') && !str_contains($url, 'breakdowns=') ? array_map(static fn (string $d): array => ['date_start' => $d, 'campaign_name' => 'Jaro',
                'spend' => '0', 'impressions' => '0', 'clicks' => '0', 'reach' => '0'], $days) : []]),
            'prázdná odpověď' => static fn (string $url): array => $reply(['data' => []])]],
        'microsoft_ads' => ['123', [...$ads, ...$campaign], ['nuly' => $microsoft($days), 'prázdná odpověď' => $microsoft([])]],
        // Google vrátí prodeje jen za první a poslední den, ostatní dny období AllStat doplňuje nulou.
        'google_merchant' => ['777', ['clicks', 'product_clicks', 'impressions', 'conversions', 'conversion_value'], ['nuly' => static fn (string $url, string $body): array => $reply(
            str_contains($gmcQuery($body), ' FROM product_performance_view') ? ['results' => array_map(static fn (string $d): array => ['productPerformanceView' => ['date' => $gmcDate($d), 'marketingMethod' => 'ORGANIC',
                'customerCountryCode' => 'CZ', 'offerId' => 'A', 'title' => 'A', 'clicks' => '0', 'impressions' => '0', 'conversions' => 0]], [$days[0], $days[29]])] : [])]],
    ];
    foreach ($sources as $provider => [$property, $keys, $answers]) {
        foreach ($answers as $what => $handler) {
            $c = $connect($provider, $property, $provider === 'microsoft_ads' ? $microsoftExtra : []);
            $isCampaign = static fn (string $k): bool => str_starts_with($k, 'campaign_');
            if ($provider === 'google_merchant') { foreach ($days as $i => $d) { $put($c, $d, 'conversion_value_currency', 10 + $i, 'CZK'); $put($c, $d, 'clicks_country', 3, 'CZ'); } }
            // Snímky stavu (počet sledujících) nesmí ochranu dne vypnout.
            foreach ($days as $d) { $put($c, $d, 'followers_total', 55); }
            foreach ($days as $i => $d) { foreach ($keys as $k) { $put($c, $d, $k, 10 + $i, $isCampaign($k) ? 'Jaro' : ''); } }
            $mock($handler);
            $result = $sync($c, $from, $to);
            if (!$result['ok']) { throw new RuntimeException($provider . ' skončil chybou: ' . $result['message']); }
            foreach ($days as $i => $d) {
                foreach ($keys as $k) {
                    $v = $get($c, $d, $k, $isCampaign($k) ? 'Jaro' : '');
                    if ($v !== (float) (10 + $i)) { throw new RuntimeException("$provider ($what): $d $k = " . var_export($v, true) . ', mělo zůstat ' . (10 + $i)); }
                }
            }
            // Upozornění patří k nulám; prázdná odpověď nic nezapisuje, takže není co odmítnout.
            $warned = (int) $pdo->query("SELECT COUNT(*) FROM sync_logs WHERE domain_id = {$c['domain_id']} AND level = 'warning'")->fetchColumn();
            if ($what === 'nuly' && $provider !== 'linkedin_company' && ($warned !== 1 || !preg_match('/(30|28) starších dnů ponecháno/', $result['message']))) { throw new RuntimeException("$provider: chybí upozornění ({$result['message']})"); }
            if ($provider === 'google_merchant' && $get($c, $days[5], 'clicks_country', 'CZ') !== 3.0) { throw new RuntimeException('google_merchant: zmizel rozpad podle země'); }
            check(true, "$provider, $what: 30 starých dnů zůstalo");
        }
    }

    // GA4 a Search Console mají souhrn v metrics_daily.
    $ga4Row = static fn (string $d, array $v): array => ['dimensionValues' => [['value' => str_replace('-', '', $d)]], 'metricValues' => array_map(static fn ($x): array => ['value' => (string) $x], $v)];
    foreach (['ga4' => ['properties/1', 'visits = 50, conversions = 3, revenue = 1234.56'], 'gsc' => ['sc-domain:example.org', 'clicks = 7, impressions = 90']] as $provider => [$property, $set]) {
        $c = $connect($provider, $property);
        foreach ($days as $d) { $pdo->exec("INSERT INTO metrics_daily SET domain_id = {$c['domain_id']}, metric_date = '$d', $set"); }
        $sum = static fn (): string => implode('|', $pdo->query("SELECT COUNT(*), SUM(visits), SUM(conversions), SUM(revenue), SUM(clicks), SUM(impressions) FROM metrics_daily WHERE domain_id = {$c['domain_id']}")->fetch(PDO::FETCH_NUM));
        $expected = $sum();
        $mock(static function (string $url, string $body) use ($reply, $days, $ga4Row, $provider): array {
            $q = json_decode($body, true);
            if ($provider === 'gsc') { return $reply(['rows' => ($q['dimensions'] ?? []) === ['date'] && (int) ($q['startRow'] ?? 0) === 0 ? array_map(static fn (string $d): array => ['keys' => [$d], 'clicks' => 0, 'impressions' => 0], $days) : []]); }

            return $reply(['rows' => count($q['dimensions'] ?? []) === 1 ? array_map(static fn (string $d): array => $ga4Row($d, [0, 0, 0, 0, 0, 0, 0]), $days) : []]);
        });
        $result = $sync($c, $from, $to);
        check($result['ok'] && $sum() === $expected, "$provider, nuly: souhrn webu zůstal");
    }

    // --- 2. běžné opravy dál procházejí --------------------------------------------------------------------------
    $c = $connect('google_ads', '1234567890');
    foreach ($days as $d) { foreach ($ads as $k) { $put($c, $d, $k, 4); } }
    $answer = [];
    $mock(static function (string $url, string $body) use ($reply, &$answer): array {
        return $reply(str_contains($body, 'FROM customer') ? [['results' => $answer]] : []);
    });
    $row = static fn (string $d, int $impressions, int $conversions): array => ['segments' => ['date' => $d], 'metrics' => ['impressions' => (string) $impressions, 'clicks' => '2', 'costMicros' => '3000000', 'conversions' => $conversions, 'conversionsValue' => $conversions * 100]];
    foreach ($days as $i => $d) { $answer[] = $row($d, 9, in_array($i, [10, 20], true) ? 0 : 1); }
    $result = $sync($c, $from, $to);
    check($get($c, $days[10], 'conversions') === 0.0 && $get($c, $days[10], 'conversion_value') === 0.0 && $get($c, $days[10], 'impressions') === 9.0 && $get($c, $days[5], 'conversion_value') === 100.0
        && !str_contains($result['message'], 'ponecháno'), 'nová čísla se zapíšou a odebraná konverze ve dvou dnech spadne na nulu');
    $log = $pdo->query("SELECT GROUP_CONCAT(message SEPARATOR '|') FROM sync_logs WHERE domain_id = {$c['domain_id']} AND level = 'warning' AND message LIKE '%opraveno na nulu%'")->fetchColumn();
    check(str_contains($result['message'], 'opraveno na nulu') && str_contains((string) $log, "conversions $days[10]: ") && str_contains((string) $log, "conversion_value $days[20]: "), 'oprava na nulu je v záznamu i s původní hodnotou');
    allstat_add_sync_log($pdo, (int) $c['domain_id'], (int) $c['source_id'], 'info', str_repeat('ř', 400));
    check((int) $pdo->query("SELECT MAX(CHAR_LENGTH(message)) FROM sync_logs WHERE domain_id = {$c['domain_id']}")->fetchColumn() === 255, 'dlouhá zpráva záznamu stažení neshodí');
    $answer = array_map(static fn (string $d): array => $row($d, 8, 0), $days);
    $result = $sync($c, $from, $to);
    check($get($c, $days[5], 'conversions') === 1.0 && $get($c, $days[5], 'impressions') === 8.0 && str_contains($result['message'], '28 starších dnů ponecháno'),
        'metrika, která zmizí celá, zůstane uložená, ostatní se aktualizují');
    // Metrika, která uprostřed období ve třech a víc dnech chybí, není oprava.
    $answer = [];
    foreach ($days as $i => $d) { $answer[] = $row($d, 8, $i >= 14 && $i < 17 ? 0 : 1); }
    $sync($c, $from, $to);
    check([$get($c, $days[14], 'conversions'), $get($c, $days[15], 'conversions'), $get($c, $days[16], 'conversions')] === [1.0, 1.0, 1.0], 'nula ve třech dnech najednou není oprava, čísla zůstanou');
    // Konec historie: první dva dny období přijdou s nulou konverzí, starší den s konverzí v odpovědi není.
    foreach ($days as $d) { foreach (['conversions', 'conversion_value'] as $k) { $put($c, $d, $k, 5000); } }
    $answer = array_map(static fn (string $d): array => $row($d, 8, $d <= $days[1] ? 0 : 1), $days);
    $sync($c, $from, $to);
    check($get($c, $days[0], 'conversions') === 5000.0 && $get($c, $days[1], 'conversion_value') === 5000.0 && $get($c, $days[2], 'conversions') === 1.0, 'nula na začátku období není oprava, ale konec historie: číslo zůstane');

    // Výpadek přes několik dnů cronu: metrika přestane chodit, okno se posouvá. Dnešek se změnit smí, nic jiného.
    $c = $connect('google_ads', '1234567890');
    $week = $range($ago('-6 days'), $ago('today'));
    foreach ($range($ago('-9 days'), $ago('today')) as $d) { foreach ($ads as $k) { $put($c, $d, $k, 500); } }
    foreach ([$week, $week, []] as $dates) {
        $answer = array_map(static fn (string $d): array => $row($d, 0, 0), $dates);
        foreach ($answer as $i => $r) { $answer[$i]['metrics']['impressions'] = '600'; }
        $sync($c, $ago('-6 days'), $ago('today'));
    }
    $values = array_map(static fn (string $d): ?float => $get($c, $d, 'conversion_value'), $week);
    check($values === [500.0, 500.0, 500.0, 500.0, 500.0, 500.0, 0.0] && $get($c, $week[5], 'impressions') === 600.0, 'denní synchronizace: metrika, která přestane chodit, nevynuluje ani včerejšek');

    // --- 2b. den přijde, ale jedna metrika je v něm celá nulová -----------------------------------------------------
    // Kampaně: účet i rozpad si nechají konverze, zobrazení se aktualizují. $n = kolik dnů má uložené konverze.
    $campaignRow = static fn (string $d): array => ['campaign' => ['name' => 'Jaro']] + $row($d, 8, 0);
    $noValue = [
        'google_ads' => ['1234567890', static fn (string $url, string $body): array => $reply([['results' => array_map(str_contains($body, 'FROM customer') ? static fn (string $d): array => $row($d, 8, 0) : $campaignRow, $days)]])],
        'tiktok_ads' => ['7000123', static fn (string $url, string $body): array => str_contains(urldecode($url . $body), 'total_purchase_value') ? $reply(['code' => 40002, 'message' => 'Invalid metric'])
            : $reply(['code' => 0, 'message' => 'OK', 'data' => ['list' => array_map(static fn (string $d): array => ['dimensions' => ['campaign_id' => '1', 'stat_time_day' => $d . ' 00:00:00'],
                'metrics' => ['campaign_name' => 'Jaro', 'spend' => '3', 'impressions' => '8', 'clicks' => '2', 'conversion' => '0']], str_contains(urldecode($url), $days[0]) ? $days : []), 'page_info' => ['total_page' => 1]]])],
        'openai_ads' => ['acc', static fn (string $url): array => str_contains($url, 'campaign.conversions') ? $reply(['error' => ['message' => 'unknown field']], 400)
            : $reply(['data' => array_map(static fn (string $d): array => ['readable_time' => $d, 'campaign_id' => 'c1', 'campaign_name' => 'Jaro', 'impressions' => 8, 'clicks' => 2, 'spend' => 3], $days), 'has_more' => false])],
        'meta_ads' => ['act_1', static fn (string $url): array => $reply(['data' => str_contains($url, 'level=') && !str_contains($url, 'breakdowns=') && !str_contains($url, 'date_preset') ? array_map(static fn (string $d): array => ['date_start' => $d,
            'campaign_name' => 'Jaro', 'spend' => '3', 'impressions' => '8', 'clicks' => '2', 'reach' => '0'], $days) : []])],
        'microsoft_ads' => ['123', $microsoft($days, [8, 2, 3, 0, 0])],
    ];
    foreach ($noValue as $provider => [$property, $handler]) {
        foreach ([30, 2] as $n) {
            $c = $connect($provider, $property, $provider === 'microsoft_ads' ? $microsoftExtra : []);
            foreach (array_slice($days, 10, $n) as $d) {
                foreach (['conversions' => '', 'conversion_value' => '', 'campaign_conversions' => 'Jaro', 'campaign_value' => 'Jaro'] as $k => $dimension) { $put($c, $d, $k, 5000, $dimension); }
            }
            foreach ($days as $d) { $put($c, $d, 'impressions', 100); $put($c, $d, 'campaign_impressions', 100, 'Jaro'); }
            $mock($handler);
            $result = $sync($c, $from, $to);
            $n = min($n, 20);
            $sums = $pdo->query("SELECT metric_key, SUM(metric_value) FROM provider_metrics_daily WHERE connection_id = {$c['id']} GROUP BY metric_key")->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach (['conversions', 'conversion_value', 'campaign_conversions', 'campaign_value'] as $k) {
                if ((float) $sums[$k] !== 5000.0 * $n) { throw new RuntimeException("$provider ($n dnů): $k = {$sums[$k]}, mělo zůstat " . 5000 * $n . ' | ' . $result['message']); }
            }
            if (!$result['ok'] || (float) $sums['impressions'] !== 240.0 || (float) $sums['campaign_impressions'] !== 240.0) { throw new RuntimeException("$provider: zobrazení se neaktualizovala: " . json_encode($sums) . $result['message']); }
        }
        check(true, "$provider: konverze, které přestaly chodit, zůstanou u účtu i kampaní, zobrazení se aktualizují");
    }
    // Oprava na nulu projde i v kampaních: konverze ubyly ve dvou dnech uprostřed, ostatní dny je dál mají.
    $c = $connect('google_ads', '1234567890');
    foreach ($days as $d) { foreach ($campaign as $k) { $put($c, $d, $k, 50, 'Jaro'); } }
    $mock(static fn (string $url, string $body): array => $reply([['results' => array_map(static fn (string $d): array => (str_contains($body, 'FROM customer') ? [] : ['campaign' => ['name' => 'Jaro']])
        + $row($d, 8, in_array($d, [$days[10], $days[11]], true) ? 0 : 1), $days)]]));
    $sync($c, $from, $to);
    check(($get($c, $days[10], 'campaign_conversions', 'Jaro') ?? 0.0) === 0.0 && ($get($c, $days[11], 'campaign_value', 'Jaro') ?? 0.0) === 0.0 && $get($c, $days[12], 'campaign_conversions', 'Jaro') === 1.0
        && $get($c, $days[10], 'campaign_impressions', 'Jaro') === 8.0, 'odebraná konverze zmizí i z kampaně');
    $c = $connect('openai_ads', 'acc');
    foreach ($days as $d) { foreach ($campaign as $k) { $put($c, $d, $k, 50, 'Jaro'); } }
    $none = [$days[10], $days[11]];
    $mock(static function (string $url) use ($reply, $days, &$none): array {
        return $reply(['data' => array_map(static fn (string $d): array => ['readable_time' => $d, 'campaign_id' => 'c1', 'campaign_name' => 'Jaro', 'impressions' => 8, 'clicks' => 2, 'spend' => 3,
            'conversions' => in_array($d, $none, true) ? 0 : 1, 'order_created_attributed_sales' => in_array($d, $none, true) ? 0 : 100], $days), 'has_more' => false]);
    });
    $sync($c, $from, $to);
    $gone = $get($c, $days[10], 'campaign_conversions', 'Jaro') === null && $get($c, $days[11], 'campaign_value', 'Jaro') === null;
    $none = array_slice($days, 20, 3);
    $sync($c, $from, $to);
    check($gone && $get($c, $days[12], 'campaign_conversions', 'Jaro') === 1.0 && $get($c, $days[21], 'campaign_conversions', 'Jaro') === 1.0 && $get($c, $days[22], 'campaign_value', 'Jaro') === 100.0,
        'kampaně nahrazované po dnech: oprava ve dvou dnech projde, nula ve třech ne');

    // Google Merchant: kliknutí chodí, hodnota konverzí ne.
    $c = $connect('google_merchant', '777');
    foreach ($days as $d) {
        foreach (['clicks', 'product_clicks', 'impressions', 'conversions', 'conversion_value'] as $k) { $put($c, $d, $k, 100); }
        $put($c, $d, 'conversion_value_currency', 100, 'CZK');
        $put($c, $d, 'clicks_country', 100, 'CZ');
        $pdo->exec("INSERT INTO gmc_product_daily (domain_id, connection_id, metric_date, offer_id, title, marketing_method, currency, clicks, impressions, conversions, conversion_value) VALUES ({$c['domain_id']}, {$c['id']}, '$d', 'A', 'A', 'ORGANIC', '', 5, 50, 2, 100)");
    }
    $mock(static fn (string $url, string $body): array => $reply(str_contains($gmcQuery($body), ' FROM product_performance_view') ? ['results' => array_map(static fn (string $d): array => ['productPerformanceView' => ['date' => $gmcDate($d),
        'marketingMethod' => 'ORGANIC', 'customerCountryCode' => 'CZ', 'offerId' => 'A', 'title' => 'A', 'clicks' => '7', 'impressions' => '70', 'conversions' => 0]], $days)] : []));
    $result = $sync($c, $from, $to);
    $sums = $pdo->query("SELECT metric_key, SUM(metric_value) FROM provider_metrics_daily WHERE connection_id = {$c['id']} GROUP BY metric_key")->fetchAll(PDO::FETCH_KEY_PAIR);
    check((float) $sums['conversions'] === 3000.0 && (float) $sums['conversion_value'] === 3000.0 && (float) $sums['conversion_value_currency'] === 3000.0 && (float) $sums['clicks_country'] === 210.0
        && $pdo->query("SELECT CONCAT(SUM(conversions), '/', SUM(conversion_value)) FROM gmc_product_daily WHERE connection_id = {$c['id']}")->fetchColumn() === '60.00/3000.00', 'google_merchant: hodnota konverzí, která přestala chodit, zůstane u účtu, měn i produktů');

    // GA4 účtu bez práva na tržby: dotaz uspěje a tržby jsou samé nuly. Chráněný je souhrn i rozpad podle kanálů.
    $c = $connect('ga4', 'properties/3');
    foreach ($days as $d) {
        $pdo->exec("INSERT INTO metrics_daily SET domain_id = {$c['domain_id']}, metric_date = '$d', visits = 50, conversions = 3, revenue = 1000");
        $pdo->exec("INSERT INTO traffic_sources_daily (domain_id, metric_date, source, sessions, conversions, revenue) VALUES ({$c['domain_id']}, '$d', 'Direct', 50, 3, 1000)");
    }
    $revenue = static fn (string $d): int => 0;
    $mock(static function (string $url, string $body) use ($reply, $days, &$revenue): array {
        $q = json_decode($body, true);
        $dims = array_column($q['dimensions'] ?? [], 'name');
        if (!in_array($dims, [['date'], ['date', 'sessionDefaultChannelGroup']], true) || isset($q['dimensionFilter'])) { return $reply(['rows' => []]); }

        return $reply(['metadata' => ['schemaRestrictionResponse' => ['activeMetricRestrictions' => [['metricName' => 'totalRevenue', 'restrictedMetricTypes' => ['REVENUE_DATA']]]]], 'rowCount' => count($days),
            'rows' => array_map(static fn (string $d): array => ['dimensionValues' => array_map(static fn (string $n): array => ['value' => $n === 'date' ? str_replace('-', '', $d) : 'Direct'], $dims),
                'metricValues' => array_map(static fn (string $n): array => ['value' => (string) match ($n) { 'totalRevenue' => $revenue($d), 'keyEvents' => 4, default => 60 }], array_column($q['metrics'], 'name'))], $days)]);
    });
    $result = $sync($c, $from, $to);
    $ga4Sums = static fn (): string => $pdo->query("SELECT CONCAT(SUM(visits), '/', SUM(conversions), '/', SUM(revenue)) FROM metrics_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn() . ' '
        . $pdo->query("SELECT CONCAT(SUM(sessions), '/', SUM(conversions), '/', SUM(revenue)) FROM traffic_sources_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn();
    check($ga4Sums() === '1800/120/30000.00 1500/90/30000.00' && str_contains($result['message'], '30 starších dnů ponecháno') && str_contains($result['message'], 'nemá v GA4 právo na totalRevenue'), 'ga4: tržby, na které účet ztratil právo, zůstanou v souhrnu i v kanálech');
    $revenue = static fn (string $d): int => $d === $days[10] ? 0 : 1100;
    $sync($c, $from, $to);
    check($ga4Sums() === '1800/120/31900.00 1800/120/31900.00', 'ga4: vrácená objednávka tržbu dne vynulovat smí');

    // Bing: dotazy starých dnů se samými nulami.
    $c = $connect('bing_wmt', 'https://example.org');
    foreach ($days as $d) { $put($c, $d, 'query_clicks', 5, 'boty'); $put($c, $d, 'query_impressions', 50, 'boty'); $put($c, $d, 'query_position', 3, 'boty'); }
    $bing = 0;
    $mock(static function (string $url) use ($reply, $days, &$bing): array {
        return $reply(['d' => str_contains($url, 'GetQueryStats') ? array_map(static fn (string $d): array => ['Date' => '/Date(' . (strtotime($d . ' 12:00:00 UTC') * 1000) . ')/', 'Query' => 'boty', 'Clicks' => 0, 'Impressions' => $bing], $days) : []]);
    });
    $bingSums = static fn (): array => array_map('floatval', $pdo->query("SELECT metric_key, SUM(metric_value) FROM provider_metrics_daily WHERE connection_id = {$c['id']} GROUP BY metric_key ORDER BY 1")->fetchAll(PDO::FETCH_KEY_PAIR));
    $sync($c, $from, $to);
    $zero = $bingSums();
    $bing = 60;
    $sync($c, $from, $to);
    check($zero === ['query_clicks' => 150.0, 'query_impressions' => 1500.0, 'query_position' => 90.0] && $bingSums() === ['query_clicks' => 150.0, 'query_impressions' => 1800.0, 'query_position' => 90.0], 'bing: dotazy se samými nulami uložená čísla ani pozice nezmění');

    // Chyba uprostřed: denní souhrn už se přepsal nulami, další dotaz spadl.
    $c = $connect('gsc', 'sc-domain:chyba.org');
    foreach ($days as $d) { $pdo->exec("INSERT INTO metrics_daily SET domain_id = {$c['domain_id']}, metric_date = '$d', clicks = 7, impressions = 90, visits = 11"); }
    $mock(static fn (string $url, string $body): array => (json_decode($body, true)['dimensions'] ?? []) === ['date']
        ? $reply(['rows' => array_map(static fn (string $d): array => ['keys' => [$d], 'clicks' => 0, 'impressions' => 0], $days)]) : $reply(['error' => ['message' => 'výpadek']], 500));
    $result = $sync($c, $from, $to);
    check(!$result['ok'] && $pdo->query("SELECT CONCAT(SUM(clicks), '/', SUM(impressions), '/', SUM(visits)) FROM metrics_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn() === '210/2700/330', 'po chybě uprostřed stahování zůstala původní čísla');
    // Přerušení (časový limit, pád): zápis sám nulu odmítne, i když po něm už nic neproběhne.
    $c = $connect('google_ads', '1234567890');
    foreach ($days as $d) { foreach ($ads as $k) { $put($c, $d, $k, 4); } }
    $mock(static function (string $url, string $body) use ($reply, $row, $days): array {
        if (!str_contains($body, 'FROM customer')) { throw new Error('konec skriptu'); }

        return $reply([['results' => array_map(static fn (string $d): array => array_replace_recursive($row($d, 0, 0), ['metrics' => ['clicks' => '0', 'costMicros' => '0']]), $days)]]);
    });
    $recipe = allstat_sync_recipe('google_ads');
    try { allstat_run_engine($recipe['engine'], $pdo, $config, $c, 'TOKEN', $from, $to, $recipe); } catch (Throwable) { }
    check($pdo->query("SELECT CONCAT(COUNT(*), '/', MIN(metric_value)) FROM provider_metrics_daily WHERE connection_id = {$c['id']} AND metric_date <= '$to'")->fetchColumn() === '150/4.0000', 'přerušené stahování: žádné číslo nespadlo');

    // Dvě stahování téhož napojení: druhé počká, až první skončí.
    $lock = 'allstat_sync_' . md5($dbName . ':' . $c['id']);
    $holder = proc_open([PHP_BINARY, __FILE__, '--lock', $lock, '1.5'], [1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $mock(static fn (string $url, string $body): array => $reply([]));
    $started = microtime(true);
    $result = $sync($c, $from, $to);
    $waited = microtime(true) - $started;
    proc_close($holder);
    check($result['ok'] && $waited > 0.8 && $waited < 15, sprintf('druhé stahování téhož napojení počkalo (%.1f s)', $waited));
    check((int) $pdo->query('SELECT IS_FREE_LOCK(' . $pdo->quote($lock) . ')')->fetchColumn() === 1, 'po stažení je zámek volný');

    // Rozpad GA4, který za staré dny nevrátí nic nebo jen část dnů.
    $c = $connect('ga4', 'properties/2');
    foreach ($days as $d) {
        $pdo->exec("INSERT INTO metrics_daily SET domain_id = {$c['domain_id']}, metric_date = '$d', visits = 50");
        $pdo->exec("INSERT INTO referrers_daily (domain_id, metric_date, source, sessions) VALUES ({$c['domain_id']}, '$d', 'seznam.cz', 5)");
    }
    $referrers = [];
    $mock(static function (string $url, string $body) use ($reply, $ga4Row, $days, &$referrers): array {
        $q = json_decode($body, true);
        $isReferrer = ($q['dimensionFilter']['filter']['fieldName'] ?? '') === 'sessionMedium';

        return $reply(['rows' => count($q['dimensions'] ?? []) === 1 && isset($q['dateRanges']) && count($q['metrics'] ?? []) === 7 ? array_map(static fn (string $d): array => $ga4Row($d, [60, 1, 1, 1, 1, 0, 0]), $days)
            : ($isReferrer ? array_map(static fn (string $d): array => ['dimensionValues' => [['value' => str_replace('-', '', $d)], ['value' => 'seznam.cz']], 'metricValues' => [['value' => '6'], ['value' => '0']]], $referrers) : [])]);
    });
    $stored = static fn (): string => (string) $pdo->query("SELECT CONCAT(COUNT(*), '/', SUM(sessions)) FROM referrers_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn();
    $sync($c, $from, $to);
    $empty = $stored();
    $referrers = array_slice($days, 20);
    $sync($c, $from, $to);
    check($empty === '30/150' && $stored() === '30/160' && (int) $pdo->query("SELECT SUM(visits) FROM metrics_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn() === 1800, 'GA4: rozpad, který staré dny nevrátí, je nesmaže, vrácené dny se aktualizují');

    // Události trychtýře podle zdroje.
    $events = static fn (array $dates): array => array_map(static fn (string $d): array => ['date' => $d, 'event' => 'purchase', 'source' => 'seznam', 'event_count' => 2, 'total_users' => 1], $dates);
    allstat_funnel_store_source_rows($pdo, (int) $c['domain_id'], $from, $to, ['purchase'], $events($days));
    allstat_funnel_store_source_rows($pdo, (int) $c['domain_id'], $from, $to, ['purchase'], []);
    allstat_funnel_store_source_rows($pdo, (int) $c['domain_id'], $from, $to, ['purchase'], $events([$days[0]]));
    check((int) $pdo->query("SELECT SUM(event_count) FROM events_source_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn() === 60, 'události trychtýře: prázdná odpověď staré dny nesmaže');
    allstat_funnel_store_source_rows($pdo, (int) $c['domain_id'], $from, $to, ['purchase', 'add_to_cart'], [['date' => $days[0], 'event' => 'add_to_cart', 'source' => 'seznam', 'event_count' => 9, 'total_users' => 1]]);
    check((int) $pdo->query("SELECT SUM(event_count) FROM events_source_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn() === 69, 'události trychtýře: událost, která za den nepřišla, zůstane');

    // Unikátní dosah měsíce je uložený k 1. dni, mimo stahované období.
    $c = $connect('instagram_business', '899');
    $month = (new DateTimeImmutable('first day of last month'))->format('Y-m-d');
    $put($c, $month, 'reach_month_unique', 4321, substr($month, 0, 7));
    $mock(static fn (string $url): ?array => str_contains($url, 'total_value') ? $reply(['data' => [['total_value' => ['value' => 0]]]]) : null);
    $sync($c, $ago('-6 days'), $ago('today'));
    check($get($c, $month, 'reach_month_unique', substr($month, 0, 7)) === 4321.0, 'unikátní dosah měsíce nespadne na nulu');

    // WooCommerce skládá dny z vlastních objednávek: vrácená objednávka tržbu dne vynulovat smí.
    $c = $connect('woocommerce', 'https://obchod.example');
    $put($c, $days[3], 'revenue', 500);
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE connection_id = {$c['id']}");
    $put($c, $days[3], 'revenue', 0);
    $pdo->commit();
    check($get($c, $days[3], 'revenue') === 0.0, 'vlastní data obchodu se přepočítají i na nulu');

    // Celá kontrola objednávek, která nenašla žádnou, nic nesmaže.
    foreach ([1, 2, 3] as $i) {
        $pdo->prepare("INSERT INTO shop_orders (domain_id, connection_id, order_ref, status, currency, total, ordered_at, is_paid, seen_at) VALUES (?, ?, ?, 'completed', 'CZK', 1000, ?, 1, '2026-01-01')")
            ->execute([(int) $c['domain_id'], (int) $c['id'], md5((string) $i), $days[$i] . ' 10:00:00']);
    }
    [$removed, $note] = allstat_woo_remove_missing($pdo, (int) $c['id'], '2026-12-01 00:00:00');
    $pdo->exec("UPDATE shop_orders SET seen_at = NOW() WHERE connection_id = {$c['id']} ORDER BY ordered_at DESC LIMIT 2");
    check($removed === 0 && str_contains($note, 'nevrátil 3') && allstat_woo_remove_missing($pdo, (int) $c['id'], '2026-12-01 00:00:00')[0] === 1, 'e-shop, který nevrátí žádnou objednávku, uložené nesmaže; jedna chybějící se odebere');

    // --- 3. dny Instagramu a oprava posunu -----------------------------------------------------------------------
    // Skutečný dosah dne D je $truth[D]; Business Suite i API (end_time) ho mají u dne D. Starší než $edge už API nedává.
    $truth = [];
    foreach ($range($ago('-90 days'), $ago('today')) as $i => $d) { $truth[$d] = $i % 9 === 4 ? 0 : 100 + $i; }
    $edge = '2000-01-01';
    $calls = [];
    $failBefore = '';
    $insights = static function (string $url) use ($reply, &$truth, &$edge, &$calls, &$failBefore, $range): ?array {
        if (!preg_match('/insights\?metric=([^&]+)&period=day&since=(\d{4}-\d\d-\d\d)&until=(\d{4}-\d\d-\d\d)&/', $url, $m)) { return null; }
        $calls[] = [$m[2], $m[3]];
        if ($failBefore !== '' && $m[2] < $failBefore) { return $reply(['error' => ['code' => 2, 'message' => 'dočasná chyba']], 500); }
        $isPage = str_contains($url, 'page_total');
        $points = [];
        foreach ($range($m[2], (new DateTimeImmutable($m[3]))->modify('-1 day')->format('Y-m-d')) as $d) {
            $end = $isPage ? (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d') : $d;
            $points[] = ['value' => $d < $edge ? 0 : ($truth[$d] ?? 0), 'end_time' => $end . 'T07:00:00+0000'];
        }

        return $reply(['data' => array_map(static fn (string $n): array => ['name' => $n, 'values' => $points], explode(',', urldecode($m[1])))]);
    };
    $mock($insights);
    $wrong = static function (array $c, string $from) use ($range, $ago, $get, &$truth): array {
        return array_values(array_filter($range($from, $ago('today')), static fn (string $d): bool => $get($c, $d, 'reach') !== (float) $truth[$d]));
    };
    $shifted = static function (array $c) use ($put, &$truth): void {
        foreach ($truth as $d => $v) { $put($c, (new DateTimeImmutable($d))->modify('-1 day')->format('Y-m-d'), 'reach', $v); }
    };

    $c = $connect('instagram_business', '901');
    $result = $sync($c, $ago('-6 days'), $ago('today'));
    check($result['ok'] && $wrong($c, $ago('-6 days')) === [] && $get($c, $ago('-1 day'), 'new_follows') === (float) $truth[$ago('-1 day')], 'Instagram: dosah i noví sledující jsou u stejného dne jako v Business Suite');
    $page = $connect('facebook_pages', '902');
    $sync($page, $ago('-6 days'), $ago('today'));
    check($wrong($page, $ago('-6 days')) === [], 'Facebook: dny beze změny');

    $c = $connect('instagram_business', '903');
    $shifted($c);
    $put($c, $ago('-100 days'), 'followers_total', 55);
    $result = $sync($c, $ago('-6 days'), $ago('today'));
    check($result['ok'] && $wrong($c, $ago('-90 days')) === [] && $get($c, $ago('-100 days'), 'followers_total') === 55.0 && !str_contains($result['message'], 'ponecháno'), 'dosah uložený o den dřív se první synchronizací opraví v celé historii, i dny s nulou');
    $calls = [];
    $sync($c, $ago('-6 days'), $ago('today'));
    check(array_filter($calls, static fn (array $r): bool => $r[0] < $ago('-29 days')) === [], 'podruhé se historie nestahuje');

    // Hranice historie v různých místech 24denních úseků: od prvního nenulového dne, který Meta ještě vrátí, jsou dny
    // správně, starší zůstanou, jak byly (den se skutečnou nulou hned za hranicí se od konce historie nepozná).
    foreach (getenv('ALLSTAT_TEST_ALL_EDGES') ? range(-92, -7) : [-91, -90, -89, -88, -87, -86, -79, -78, -77, -56, -55, -54, -53, -52, -50, -34, -33, -32, -31, -30, -29, -8] as $i => $shift) {
        $c = $connect('instagram_business', '93' . (100 + $i));
        $shifted($c);
        $edge = $ago($shift . ' days');
        $sync($c, $ago('-6 days'), $ago('today'));
        for ($real = new DateTimeImmutable($edge); ($truth[$real->format('Y-m-d')] ?? 0) === 0; $real = $real->modify('+1 day')) { }
        $real = $real->format('Y-m-d');
        foreach ($range($ago('-91 days'), $ago('today')) as $d) {
            $value = $get($c, $d, 'reach');
            if ($value !== (float) ($truth[$d] ?? 0) && ($d >= $real || $value !== (float) $truth[(new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')])) {
                throw new RuntimeException("hranice $edge: $d = " . var_export($value, true) . ', mělo být ' . ($truth[$d] ?? '?'));
            }
        }
    }
    check(true, 'dny, které už Meta nedává, zůstanou, jak byly, ať hranice historie padne kamkoli');
    $edge = '2000-01-01';

    // Meta vynuluje jeden nebo dva dny v kterémkoli místě úseku: není to konec historie, oprava pokračuje dál.
    foreach ([[1, -30], [2, -30], [1, -31], [2, -31], [1, -33], [2, -33], [2, -34], [2, -54]] as [$n, $first]) {
        $c = $connect('instagram_business', '94' . $n . abs($first));
        $shifted($c);
        $saved = $truth;
        foreach (array_slice($range($ago($first . ' days'), $ago('-7 days')), 0, $n) as $d) { $truth[$d] = 0; }
        $sync($c, $ago('-6 days'), $ago('today'));
        // U vynulovaných dnů (uložené o den dřív) smí zůstat uložené číslo, všechny ostatní dny historie musí sedět.
        $bad = array_diff($wrong($c, $ago('-90 days')), $range($ago(($first - 1) . ' days'), $ago(($first + $n - 1) . ' days')));
        if ($bad) { throw new RuntimeException("oprava skončila na $n vynulovaných dnech od $first: " . implode(' ', $bad)); }
        $truth = $saved;
    }
    check(true, 'oprava dnů nekončí na jednom ani dvou vynulovaných dnech uprostřed historie');

    // Dočasná chyba (limit volání jako HTTP 400, prázdná odpověď) neznamená, že je oprava hotová.
    foreach (['limit' => [400, ['error' => ['code' => 80002, 'message' => 'too many calls']]], 'prázdná odpověď' => [200, ['data' => []]]] as $what => [$status, $json]) {
        $c = $connect('instagram_business', '91' . $status);
        $shifted($c);
        $mock(static fn (string $url): ?array => preg_match('/period=day&since=(\d{4}-\d\d-\d\d)&/', $url, $m) && $m[1] < $ago('-29 days') ? $reply($json, $status) : $insights($url));
        $sync($c, $ago('-6 days'), $ago('today'));
        $mock($insights);
        $partly = count($wrong($c, $ago('-90 days')));
        $sync($c, $ago('-6 days'), $ago('today'));
        check($partly > 0 && $wrong($c, $ago('-90 days')) === [], "$what při opravě: příště se pokračuje");
    }
    // Noví sledující posunutí o den: nuly mezi nimi se opraví také, protože se číslo našlo o den dál.
    $c = $connect('instagram_business', '920');
    foreach ($range($ago('-28 days'), $ago('-1 day')) as $d) { $put($c, (new DateTimeImmutable($d))->modify('-1 day')->format('Y-m-d'), 'new_follows', $truth[$d]); }
    $sync($c, $ago('-6 days'), $ago('today'));
    check(array_filter($range($ago('-28 days'), $ago('-1 day')), static fn (string $d): bool => $get($c, $d, 'new_follows') !== (float) $truth[$d]) === [], 'posunutí noví sledující se srovnají za posledních 28 dní');
    // Po hotové opravě už se nic nepřesouvá: nula u dne se stejným číslem jako následující ho nesmí smazat.
    $saved = $truth;
    foreach ($truth as $d => $v) { $truth[$d] = 7; }
    $c = $connect('instagram_business', '922');
    $sync($c, $ago('-6 days'), $ago('today'));
    foreach ($range($ago('-28 days'), $ago('-10 days')) as $d) { $truth[$d] = 0; }
    $sync($c, $ago('-6 days'), $ago('today'));
    check($get($c, $ago('-10 days'), 'new_follows') === 7.0 && $get($c, $ago('-28 days'), 'new_follows') === 7.0, 'po opravě dnů nula nového sledujícího nesmaže');
    $truth = $saved;
    $c = $connect('instagram_business', '921');
    $mock(static function (string $url) use ($insights, $ago): ?array {
        $answer = $insights($url);
        foreach ($answer['json']['data'] ?? [] as $i => $series) { $answer['json']['data'][$i]['values'][] = ['value' => 7, 'end_time' => $ago('+1 day') . 'T07:00:00+0000']; }

        return $answer;
    });
    $sync($c, $ago('-6 days'), $ago('today'));
    check((int) $pdo->query("SELECT COUNT(*) FROM provider_metrics_daily WHERE connection_id = {$c['id']} AND metric_date > CURDATE()")->fetchColumn() === 0, 'zítřejší den se neuloží');
    $mock($insights);

    $c = $connect('instagram_business', '905');
    $shifted($c);
    $failBefore = $ago('-50 days');
    $first = $sync($c, $ago('-6 days'), $ago('today'));
    $partly = count($wrong($c, $ago('-90 days')));
    $failBefore = '';
    $calls = [];
    $sync($c, $ago('-6 days'), $ago('today'));
    $repair = array_filter($calls, static fn (array $r): bool => $r[1] <= $ago('-6 days'));
    check($first['ok'] && $partly > 0 && $wrong($c, $ago('-90 days')) === [] && count($repair) < 4, 'přerušená oprava pokračuje příště tam, kde skončila');

    // --- 4. příspěvky --------------------------------------------------------------------------------------------
    $likes = 10;
    $c = $connect('instagram_business', '906');
    $mock(static function (string $url) use ($reply, $insights, &$likes, $ago): ?array {
        return str_contains($url, '/media?') ? $reply(['data' => [['id' => 'm1', 'caption' => 'Text', 'timestamp' => $ago('-2 days') . 'T10:00:00+0000', 'permalink' => 'https://www.instagram.com/p/x/', 'media_type' => 'IMAGE', 'media_product_type' => 'FEED']
            + ($likes === null ? [] : ['like_count' => $likes, 'comments_count' => 4])]]) : $insights($url);
    });
    $post = static fn (): string => (string) $pdo->query("SELECT CONCAT_WS('/', reactions, comments, engagement) FROM social_posts WHERE post_id = 'm1'")->fetchColumn();
    $seen = [];
    foreach ([10, null, 12, 9] as $likes) { $sync($c, $ago('-6 days'), $ago('today')); $seen[] = $post(); }
    check($seen === ['10/4/14', '10/4/14', '12/4/16', '9/4/13'], 'příspěvek: chybějící lajky a komentáře nepřepíšou uložené, skutečný pokles ano');
    foreach ([2, null] as $likes) { $sync($c, $ago('-6 days'), $ago('today')); }
    check($post() === '2/4/6', 'příspěvek: i jeden nebo dva lajky zůstanou, když údaj chybí');

    $c = $connect('youtube', 'UCx');
    $down = false;
    $views = 100;
    $dataGet = static fn (string $path, array $params): array => $path === 'playlistItems' ? ['items' => [['contentDetails' => ['videoId' => 'v1']]]]
        : ['items' => [['id' => 'v1', 'snippet' => ['title' => 'Video', 'publishedAt' => $ago('-20 days') . 'T10:00:00Z'], 'contentDetails' => ['duration' => 'PT5M'], 'status' => ['privacyStatus' => 'public'],
            'statistics' => ['viewCount' => $views, 'likeCount' => 6, 'commentCount' => 2]]]];
    $analytics = static function (array $params) use (&$down): array {
        if ($down === 'prázdno') { return []; }
        if ($down) { throw new RuntimeException('HTTP 503'); }

        return [['video' => 'v1', 'views' => 90, 'estimatedMinutesWatched' => 30, 'averageViewDuration' => 20, 'averageViewPercentage' => 40, 'shares' => 5, 'subscribersGained' => 1]];
    };
    $video = static fn (): array => $pdo->query("SELECT video_views, shares, watch_time_sec, engagement, stats_json FROM social_posts WHERE post_id = 'v1'")->fetch(PDO::FETCH_NUM);
    allstat_youtube_sync_videos($pdo, $c, 'UUx', 'channel==UCx', $dataGet, $analytics, new DateTimeZone('Europe/Prague'));
    $before = $video();
    $down = true;
    $views = 130;
    $dataGet2 = static fn (string $path, array $params): array => array_replace_recursive($dataGet($path, $params), $path === 'videos' ? ['items' => [['statistics' => ['viewCount' => 130]]]] : []);
    allstat_youtube_sync_videos($pdo, $c, 'UUx', 'channel==UCx', $dataGet2, $analytics, new DateTimeZone('Europe/Prague'));
    $after = $video();
    check((int) $before[1] === 5 && (int) $before[2] === 1800 && (int) $after[0] === 130 && array_slice($after, 1) === array_slice($before, 1), 'YouTube: když statistiky videí nepřijdou, sdílení a doba sledování zůstanou, zhlédnutí se aktualizují');

    $down = 'prázdno';
    $dataGet3 = static fn (string $path, array $params): array => $path === 'videos' ? ['items' => array_map(static fn (array $v): array => ['statistics' => ['viewCount' => 131]] + $v, $dataGet($path, $params)['items'])] : $dataGet($path, $params);
    allstat_youtube_sync_videos($pdo, $c, 'UUx', 'channel==UCx', $dataGet3, $analytics, new DateTimeZone('Europe/Prague'));
    $after = $video();
    $likesNow = (int) $pdo->query("SELECT reactions FROM social_posts WHERE post_id = 'v1'")->fetchColumn();
    check((int) $after[0] === 131 && $likesNow === 6 && array_slice($after, 1) === array_slice($before, 1), 'YouTube: prázdná odpověď statistik ani chybějící počet lajků uložená čísla nevynulují');

    echo "Hotovo.\n";
} finally {
    unset($GLOBALS['allstat_http_mock']);
    $pdo->exec("DROP DATABASE `$dbName`");
    foreach (glob(ALLSTAT_THUMBS_DIR . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) { @unlink($file); }
    @rmdir(ALLSTAT_THUMBS_DIR);
}
