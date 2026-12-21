<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/sync-guard.php
 * Stažení nesmí vynulovat ani smazat starší uložená čísla. Každý zdroj projde celou synchronizací proti podvrženému API,
 * které za staré dny vrací nuly nebo prázdnou odpověď (žádná síť, žádný token). Dál: oprava jednoho čísla na nulu projde,
 * chyba uprostřed nic nezničí, dny Instagramu sedí s Business Suite a posunutý dosah se sám opraví, čísla příspěvků
 * nespadnou na nulu.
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
    $connect = static function (string $provider, string $property) use ($pdo, $config, &$nextId): array {
        $id = ++$nextId;
        $sid = (int) $pdo->query('SELECT id FROM data_sources WHERE provider_key = ' . $pdo->quote($provider))->fetchColumn();
        if ($sid === 0) { throw new RuntimeException('Chybí zdroj ' . $provider); }
        $pdo->exec("INSERT INTO domains (id, name, url) VALUES ($id, 'Test $id', 'example$id.org')");
        $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, access_token_enc, status, is_enabled) VALUES (?, ?, ?, 't', ?, ?, 'ok', 1)")
            ->execute([$id, $id, $sid, $property, allstat_encrypt_secret('TOKEN', $config)]);

        return (array) allstat_get_connection($pdo, $id);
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
    foreach ($sources as $provider => [$property, $keys, $answers]) {
        foreach ($answers as $what => $handler) {
            $c = $connect($provider, $property);
            foreach ($days as $i => $d) { foreach ($keys as $k) { $put($c, $d, $k, 10 + $i, str_starts_with($k, 'campaign_') ? 'Jaro' : ''); } }
            $mock($handler);
            $result = $sync($c, $from, $to);
            if (!$result['ok']) { throw new RuntimeException($provider . ' skončil chybou: ' . $result['message']); }
            foreach ($days as $i => $d) {
                foreach ($keys as $k) {
                    $v = $get($c, $d, $k, str_starts_with($k, 'campaign_') ? 'Jaro' : '');
                    if ($v !== (float) (10 + $i)) { throw new RuntimeException("$provider ($what): $d $k = " . var_export($v, true) . ', mělo zůstat ' . (10 + $i)); }
                }
            }
            $warned = (int) $pdo->query("SELECT COUNT(*) FROM sync_logs WHERE domain_id = {$c['domain_id']} AND level = 'warning'")->fetchColumn();
            if ($warned !== 1 || !str_contains($result['message'], count($days) . ' starších dnů ponecháno')) { throw new RuntimeException("$provider: chybí upozornění ({$result['message']})"); }
            check(true, "$provider, $what: 30 starých dnů zůstalo, v záznamu je upozornění");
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
        check($result['ok'] && $sum() === $expected && str_contains($result['message'], '30 starších dnů ponecháno'), "$provider, nuly: souhrn webu zůstal");
    }

    // --- 2. běžné opravy dál procházejí --------------------------------------------------------------------------
    $c = $connect('google_ads', '1234567890');
    foreach ($days as $d) { foreach ($ads as $k) { $put($c, $d, $k, 4); } }
    $answer = [];
    $mock(static function (string $url, string $body) use ($reply, &$answer): array {
        return $reply(str_contains($body, 'FROM customer') ? [['results' => $answer]] : []);
    });
    $row = static fn (string $d, int $impressions, int $conversions): array => ['segments' => ['date' => $d], 'metrics' => ['impressions' => (string) $impressions, 'clicks' => '2', 'costMicros' => '3000000', 'conversions' => $conversions, 'conversionsValue' => $conversions * 100]];
    foreach ($days as $i => $d) { $answer[] = $row($d, 9, $i < 2 ? 0 : 1); }
    $result = $sync($c, $from, $to);
    check($get($c, $days[0], 'conversions') === 0.0 && $get($c, $days[0], 'impressions') === 9.0 && $get($c, $days[5], 'conversion_value') === 100.0 && !str_contains($result['message'], 'ponecháno'),
        'nová čísla se zapíšou a odebraná konverze ve dvou dnech spadne na nulu');
    $answer = array_map(static fn (string $d): array => $row($d, 8, 0), $days);
    $result = $sync($c, $from, $to);
    check($get($c, $days[5], 'conversions') === 1.0 && $get($c, $days[5], 'impressions') === 8.0 && str_contains($result['message'], '28 starších dnů ponecháno'),
        'metrika, která zmizí celá, zůstane uložená, ostatní se aktualizují');
    $put($c, $ago('-1 day'), 'impressions', 5);
    $put($c, $ago('-5 days'), 'impressions', 5);
    $answer = [$row($ago('-5 days'), 0, 0), $row($ago('-1 day'), 0, 0)];
    foreach ([0, 1] as $i) { $answer[$i]['metrics']['clicks'] = '0'; $answer[$i]['metrics']['costMicros'] = '0'; }
    $sync($c, $ago('-6 days'), $ago('today'));
    check($get($c, $ago('-1 day'), 'impressions') === 0.0 && $get($c, $ago('-5 days'), 'impressions') === 5.0, 'denní synchronizace: včerejšek se opravit smí, den starý 5 dní na nulu nespadne');

    // Chyba uprostřed: denní souhrn už se přepsal nulami, další dotaz spadl.
    $c = $connect('gsc', 'sc-domain:chyba.org');
    foreach ($days as $d) { $pdo->exec("INSERT INTO metrics_daily SET domain_id = {$c['domain_id']}, metric_date = '$d', clicks = 7, impressions = 90, visits = 11"); }
    $mock(static fn (string $url, string $body): array => (json_decode($body, true)['dimensions'] ?? []) === ['date']
        ? $reply(['rows' => array_map(static fn (string $d): array => ['keys' => [$d], 'clicks' => 0, 'impressions' => 0], $days)]) : $reply(['error' => ['message' => 'výpadek']], 500));
    $result = $sync($c, $from, $to);
    check(!$result['ok'] && $pdo->query("SELECT CONCAT(SUM(clicks), '/', SUM(impressions), '/', SUM(visits)) FROM metrics_daily WHERE domain_id = {$c['domain_id']}")->fetchColumn() === '210/2700/330', 'po chybě uprostřed stahování zůstala původní čísla');
    check(allstat_sync_guard($pdo, $connect('woocommerce', 'https://obchod.example'), allstat_sync_recipe('woocommerce'), $from, $to)() === 0, 'WooCommerce, Leadhub a Ecomail se nehlídají, čísla skládají z vlastních dat');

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

    $c = $connect('instagram_business', '904');
    $shifted($c);
    $edge = $ago('-40 days');
    $sync($c, $ago('-6 days'), $ago('today'));
    check($get($c, $ago('-80 days'), 'reach') === (float) $truth[$ago('-79 days')] && $wrong($c, $ago('-34 days')) === [], 'dny, které už Meta nedává, se nulou nepřepíšou');
    $edge = '2000-01-01';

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

    $c = $connect('youtube', 'UCx');
    $down = false;
    $views = 100;
    $dataGet = static fn (string $path, array $params): array => $path === 'playlistItems' ? ['items' => [['contentDetails' => ['videoId' => 'v1']]]]
        : ['items' => [['id' => 'v1', 'snippet' => ['title' => 'Video', 'publishedAt' => $ago('-20 days') . 'T10:00:00Z'], 'contentDetails' => ['duration' => 'PT5M'], 'status' => ['privacyStatus' => 'public'],
            'statistics' => ['viewCount' => $views, 'likeCount' => 6, 'commentCount' => 2]]]];
    $analytics = static function (array $params) use (&$down): array {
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

    echo "Hotovo.\n";
} finally {
    unset($GLOBALS['allstat_http_mock']);
    $pdo->exec("DROP DATABASE `$dbName`");
}
