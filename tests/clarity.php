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
    $run('2026-12-22 00:20:00');
    check($value('2026-12-21') === 70 && $value('2026-12-21', 'referrer', 'facebook') === 25, 'další běh den opraví; bez rozpadu odkazů zůstane předchozí');
    allstat_clarity_remember_day($pdo, 8, '2026-12-21', 0);
    $before = $calls;
    $run('2026-12-22 08:00:00', ['id' => 8]);
    check($calls === $before, 'včerejšek z importu CSV dopolední běh nepřepíše');

    echo "\nHotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}
