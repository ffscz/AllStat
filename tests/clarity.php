<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/clarity.php
 * Clarity proti simulovanému API (žádná síť): ke kterému dni se uloží posledních 24 hodin, co se smí přepsat a kdy.
 * Založí dočasnou databázi a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/i18n.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/clarity-csv.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

date_default_timezone_set('Europe/Prague');
allstat_locale('cs');

echo "Ke kterému dni přehled patří\n";
$at = static fn (string $time): DateTimeImmutable => new DateTimeImmutable($time);
foreach ([
    ['2026-12-21 00:00:00', '2026-12-20', 0, 'o půlnoci celý včerejšek'],
    ['2026-12-21 00:00:40', '2026-12-20', 40, 'těsně po půlnoci včerejšek'],
    ['2026-12-21 03:00:00', '2026-12-20', 10800, 've 3 ráno včerejšek'],
    ['2026-12-21 11:59:59', '2026-12-20', 43199, 'těsně před polednem včerejšek'],
    ['2026-12-21 12:00:00', '2026-12-21', 43200, 'v poledne dnešek'],
    ['2026-12-21 23:59:30', '2026-12-21', 30, 'těsně před půlnocí dnešek'],
    ['2027-01-01 00:00:10', '2026-12-31', 10, 'přelom roku'],
    ['2026-10-26 00:00:05', '2026-10-25', 5, 'den přechodu na zimní čas'],
    ['2026-03-30 00:00:05', '2026-03-29', 5, 'den přechodu na letní čas'],
] as [$time, $date, $distance, $label]) {
    check(allstat_clarity_day($at($time)) === [$date, $distance], $label . ' (' . $time . ')');
}

/* Simulované API: $api drží odpověď, testy ji mezi běhy mění. */
$api = ['sessions' => 0, 'pages' => [], 'referrers' => [], 'status' => 200, 'referrer_status' => 200];
$calls = 0;
$GLOBALS['allstat_http_mock'] = static function (string $method, string $url) use (&$api, &$calls): array {
    $calls++;
    $bySource = str_contains($url, 'dimension1=Source');
    $status = $bySource ? $api['referrer_status'] : $api['status'];
    if ($status !== 200) { return ['status' => $status, 'json' => null, 'body' => 'chyba', 'headers' => []]; }
    $json = $bySource
        ? [['metricName' => 'Traffic', 'information' => array_map(static fn (string $s, int $n): array => ['Source' => $s, 'totalSessionCount' => (string) $n], array_keys($api['referrers']), $api['referrers'])]]
        : [
            ['metricName' => 'Traffic', 'information' => [['totalSessionCount' => (string) $api['sessions'], 'totalBotSessionCount' => '1']]],
            ['metricName' => 'PopularPages', 'information' => array_map(static fn (string $u, int $n): array => ['url' => $u, 'visitsCount' => (string) $n], array_keys($api['pages']), $api['pages'])],
        ];

    return ['status' => 200, 'json' => $json, 'body' => '', 'headers' => []];
};

$root = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$dbName = 'allstat_test_' . bin2hex(random_bytes(4));
$root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo = $root;
    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach (['provider_metrics_daily', 'allstat_settings'] as $table) {
        $pdo->exec("CREATE TABLE `$table` LIKE `$srcDb`.`$table`");
    }

    $connection = ['id' => 5, 'domain_id' => 1, 'source_id' => 3, 'api_base_url' => ''];
    $run = static fn (string $time, array $conn = []): array => allstat_engine_clarity($pdo, [], $conn + $connection, 'token', '2026-12-15', substr($time, 0, 10), [], $at($time));
    $value = static function (string $date, string $key = 'sessions', string $dimension = '', int $connectionId = 5) use ($pdo): ?int {
        $s = $pdo->prepare('SELECT metric_value FROM provider_metrics_daily WHERE connection_id = ? AND metric_date = ? AND metric_key = ? AND dimension = ?');
        $s->execute([$connectionId, $date, $key, $dimension]);
        $v = $s->fetchColumn();
        return $v === false ? null : (int) $v;
    };

    echo "Polední a půlnoční běh\n";
    $api = ['sessions' => 19, 'pages' => ['/stara' => 9, '/spolecna' => 4], 'referrers' => ['google' => 7, 'jen-vcera' => 3]] + $api;
    $run('2026-12-20 12:00:05');
    check($value('2026-12-20') === 19, 'v poledne průběžná čísla dneška');
    $api = ['sessions' => 69, 'pages' => ['/spolecna' => 30], 'referrers' => ['google' => 40, 'facebook' => 25]] + $api;
    $result = $run('2026-12-21 00:00:20');
    check($value('2026-12-20') === 69 && $value('2026-12-21') === null, 'o půlnoci se doplní celý včerejšek, nový den zůstane prázdný');
    check(str_contains($result['summary'], 'Clarity 2026-12-20: 69 sessions'), 'hláška ukazuje uložený den');
    check($value('2026-12-20', 'page', '/spolecna') === 30 && $value('2026-12-20', 'page', '/stara') === null, 'stránka z poledního přehledu ve dni nezůstane');
    check($value('2026-12-20', 'referrer', 'facebook') === 25 && $value('2026-12-20', 'referrer', 'jen-vcera') === null, 'odkazující web z poledního přehledu taky ne');

    echo "Přesnější den se nepřepíše\n";
    $api['sessions'] = 41;
    $before = $calls;
    $result = $run('2026-12-21 09:00:00');
    check($value('2026-12-20') === 69 && $value('2026-12-21') === null && $calls === $before, 'ruční běh dopoledne nic nepřepíše a API nevolá');
    check($result['rows'] === 0 && str_contains($result['summary'], 'už je uložený přesněji'), 'a řekne proč');
    $api['sessions'] = 12;
    $run('2026-12-21 12:00:05');
    check($value('2026-12-21') === 12 && $value('2026-12-20') === 69, 'polední běh založí nový den');
    $api['sessions'] = 33;
    $run('2026-12-21 18:00:00');
    check($value('2026-12-21') === 33, 'pozdější běh téhož dne je přesnější, přepíše');

    echo "Jiné rozvrhy cronu\n";
    foreach (['2026-12-17' => 50, '2026-12-18' => 60] as $date => $sessions) {
        $api['sessions'] = $sessions;
        $run($date . ' 03:00:00', ['id' => 6]);
    }
    check($value('2026-12-16', 'sessions', '', 6) === 50 && $value('2026-12-17', 'sessions', '', 6) === 60 && $value('2026-12-18', 'sessions', '', 6) === null, 'jen jeden běh ve 3 ráno: každý den jednou, vždy předchozí');
    $run('2026-12-18 02:00:00', ['id' => 7]);
    check($value('2026-12-17', 'sessions', '', 7) === 60, 'druhé napojení má vlastní stav');

    echo "Chyby a import\n";
    $api = ['status' => 429] + $api;
    try { $run('2026-12-22 00:00:10'); $thrown = false; } catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), '429'); }
    check($thrown && $value('2026-12-21') === 33, 'po chybě API zůstanou uložená data');
    $api = ['status' => 200, 'referrer_status' => 500, 'sessions' => 70] + $api;
    $result = $run('2026-12-22 00:20:00');
    check($value('2026-12-21') === 70 && $value('2026-12-21', 'referrer', 'facebook') === 25, 'další běh den opraví; bez rozpadu odkazů zůstane předchozí');
    check(str_contains($result['summary'], 'odkazující weby se nepodařilo stáhnout'), 'a hláška to řekne');
    allstat_clarity_remember_day($pdo, 8, '2026-12-21', 0);
    $before = $calls;
    $run('2026-12-22 08:00:00', ['id' => 8]);
    check($calls === $before, 'včerejšek z importu CSV dopolední běh nepřepíše');

    echo "Import CSV nic nezahodí\n";
    $csv = "\u{FEFF}" . <<<'CSV'
"Project name","example.org"
"Date range","12/10/2026 12:00 AM - 12/10/2026 11:59 PM"


"Metric","Sessions"
"","Total sessions","71"
"","Bot sessions","2"

"Metric","Pages per session"
"","Average","1.6056338028169015"

"Metric","Scroll depth"
"","Average","42.93"

"Metric","Active time spent"
"","Active time","45"
"","Total time","133"

"Metric","Users overview"
"","Unique users","64"
"","Sessions with new users","63"
"","Sessions with returning users","8"

"Metric","Insights","No. of sessions","% of sessions"
"","Rage clicks","0","0%"
"","Dead click","2","2.82%"
"","Excessive scrolling","0","0%"
"","Quick back click","6","8.45%"

"Metric","Browsers","No. of sessions","% of sessions"
"","FacebookApp","25","35.21%"

"Metric","Top pages","No. of sessions"
"","https://example.org/","11"

"Metric","Smart events","No. of sessions","% of sessions"

"Metric","JavaScript errors"
"","Sessions with JavaScript errors"
""," total JavaScript errors","8"
"","","No. of sessions","% of sessions"
"","error invoking postmessage","8","100%"
CSV;
    $day = allstat_parse_clarity_csv($csv);
    check($day['ok'] && $day['date'] === '2026-12-10' && $day['sessions'] === 71 && $day['bots'] === 2, 'den, návštěvy a boti');
    check($day['scalars']['distinct_users'] === 64.0 && $day['scalars']['total_time'] === 133.0 && $day['scalars']['quickbacks_pct'] === 8.45
        && $day['scalars']['rage_clicks'] === 0.0 && $day['at_least'] === ['dead_clicks' => 2.0, 'quickbacks' => 6.0], 'uživatelé, celkový čas a frustrační signály');
    check($day['scalars']['script_errors'] === 8.0 && !isset($day['scalars']['script_errors_pct']), 'u chyb JavaScriptu jen počet, podíl export nemá');
    check($day['breakdowns']['smart_event'] === [] && !isset($day['breakdowns']['referrer']), 'prázdný oddíl se pozná od chybějícího');
    $put = $pdo->prepare('INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (1, 3, ?, ?, ?, ?, ?)');
    foreach ([['sessions', '', 19], ['dead_clicks', '', 14], ['dead_clicks_pct', '', 2.8], ['quickbacks', '', 20], ['quickbacks_pct', '', 30], ['script_errors', '', 0], ['script_errors_pct', '', 0], ['rage_clicks', '', 5], ['error_clicks_pct', '', 3], ['page', '/stara', 9], ['smart_event', 'Checkout', 1],
        ['referrer', 'google', 7], ['device', 'Mobile', 15], ['country', 'Czechia', 18], ['os', 'Android', 11]] as [$key, $dimension, $v]) {
        $put->execute([5, '2026-12-10', $key, $dimension, $v]);
    }
    $put->execute([5, '2026-12-09', 'page', '/stara', 9]);
    $put->execute([6, '2026-12-10', 'page', '/stara', 9]);
    $dim = static fn (string $key, string $dimension = ''): ?int => $value('2026-12-10', $key, $dimension);
    check(allstat_clarity_csv_store($pdo, 1, 3, 5, $day) === 2 && $dim('sessions') === 71 && $dim('distinct_users') === 64, 'den se přepíše');
    check($dim('device', 'Mobile') === 15 && $dim('country', 'Czechia') === 18 && $dim('os', 'Android') === 11 && $dim('error_clicks_pct') === 3 && $dim('referrer', 'google') === 7, 'co export nemá, zůstane');
    check($dim('page', '/stara') === null && $dim('page', 'https://example.org/') === 11 && $dim('smart_event', 'Checkout') === null, 'oddíly z exportu se nahradí celé');
    check($dim('dead_clicks') === 14 && $dim('quickbacks') === 6 && $dim('rage_clicks') === 0, 'počet signálů: ze stejného dne zůstane, z jiného ne, nula je nula');
    check($dim('script_errors') === 8 && $dim('script_errors_pct') === null, 'nulový podíl z jiného dne nezůstane u osmi chyb');
    $put->execute([5, '2026-12-10', 'script_errors_pct', '', 11]);
    allstat_clarity_csv_store($pdo, 1, 3, 5, $day);
    check($dim('script_errors_pct') === 11 && $dim('dead_clicks') === 14 && $dim('quickbacks') === 6, 'opakovaný import téhož dne nic nezmění');
    check($value('2026-12-09', 'page', '/stara') === 9 && $value('2026-12-10', 'page', '/stara', 6) === 9, 'jiný den ani napojení se nezmění');
    $stored = $pdo->query("SELECT DISTINCT metric_key FROM provider_metrics_daily")->fetchAll(PDO::FETCH_COLUMN);
    $keys = [];
    foreach (['Traffic', 'EngagementTime', 'ScrollDepth', 'DeadClickCount', 'RageClickCount', 'QuickbackClick', 'ExcessiveScroll', 'ScriptErrorCount', 'ErrorClickCount', 'Browser', 'Device', 'OS', 'Country', 'PopularPages'] as $metric) {
        allstat_clarity_store_insights([['metricName' => $metric, 'information' => [['totalSessionCount' => 1, 'totalBotSessionCount' => 1, 'distinctUserCount' => 1, 'pagesPerSessionPercentage' => 1, 'activeTime' => 1,
            'totalTime' => 1, 'averageScrollDepth' => 1, 'sessionsWithMetricPercentage' => 1, 'subTotal' => 1, 'name' => 'x', 'url' => 'x', 'sessionsCount' => 1, 'visitsCount' => 1]]]],
            static function (string $key) use (&$keys): void { $keys[] = $key; });
    }
    check(count($keys) === 24 && array_diff($keys, ALLSTAT_CLARITY_KEYS) === [] && array_diff($stored, ALLSTAT_CLARITY_KEYS) === [], 'úklid starých dat nesmaže nic, co ukládá API nebo import');
    check(allstat_parse_clarity_csv(str_replace('- 12/10/2026', '- 12/11/2026', $csv))['ok'] === false, 'vícedenní export odmítne');

    echo "\nHotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}
