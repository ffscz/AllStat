<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/breakdowns.php
 * Rozpady podle textu (kanál, stránka, dotaz, kampaň) proti podvrženým API (žádná síť): součet rozpadu musí sedět
 * s odpovědí i po opakované synchronizaci, neúplná odpověď nesmí nic smazat ani zapsat jako nulu a hodnoty, které
 * databáze bere jako stejné (diakritika, velikost písmen), se sčítají. Hlavně GA4 a Search Console, ke konci Bing,
 * Firemní profil Google, Google Ads a Clarity. Meta Ads má tests/meta-ads.php. Potřebuje lokální MySQL, založí si vlastní dočasnou
 * databázi (ALLSTAT_TEST_DSN / _USER / _PASS, výchozí root@127.0.0.1 bez hesla) a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/clarity-csv.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

/** Odpověď GA4 z řádků [[dimenze…], [metriky…]]; stránkuje podle limit a offset z požadavku jako skutečné API. */
function ga4_answer(array $rows, array $request): array
{
    $page = array_slice($rows, (int) ($request['offset'] ?? 0), (int) ($request['limit'] ?? 10000));

    return ['rowCount' => count($rows), 'rows' => array_map(static fn (array $r): array => [
        'dimensionValues' => array_map(static fn ($v): array => ['value' => (string) $v], $r[0]),
        'metricValues' => array_map(static fn ($v): array => ['value' => (string) $v], $r[1]),
    ], $page)];
}

$ok = static fn (array $json): array => ['status' => 200, 'json' => $json, 'body' => (string) json_encode($json), 'headers' => []];
$cut = ['status' => 200, 'json' => null, 'body' => '{"rows":[{"dimensionValues":[{"value":"2026', 'headers' => []];

// --- odpověď, která nejde přečíst ----------------------------------------------------------------------
$answer = $cut;
$GLOBALS['allstat_http_mock'] = static function () use (&$answer): array { return $answer; };
$json = ['Accept' => 'application/json'];
$resp = allstat_http_request('GET', 'https://api.example.test/', $json);
check($resp['status'] === 0 && $resp['json'] === null, 'useknutý JSON se stavem 200 je chyba spojení, ne prázdná odpověď');
check(!str_contains($resp['body'], 'dimensionValues') && str_contains(allstat_http_transport_detail($resp), 'neúplná'), 'hláška říká, že odpověď přišla neúplná, a tělo neukazuje');
$answer = ['status' => 200, 'json' => null, 'body' => '<html>', 'headers' => []];
check(allstat_http_request('GET', 'https://api.example.test/', $json)['status'] === 0, 'HTML místo JSON je chyba');
check(allstat_http_request('GET', 'https://api.example.test/', ['Accept' => 'image/*'])['status'] === 200, 'obrázek se jako JSON nekontroluje');
check(allstat_http_request('GET', 'https://api.example.test/', $json, null, 20, true, 1000)['status'] === 200, 'stahovaný soubor (s omezením velikosti) se jako JSON nekontroluje');
$answer = ['status' => 204, 'json' => null, 'body' => '', 'headers' => []];
check(allstat_http_request('GET', 'https://api.example.test/', $json)['status'] === 204, '204 bez těla zůstává 204');
$answer = ['status' => 500, 'json' => null, 'body' => 'Server error', 'headers' => []];
check(allstat_http_request('GET', 'https://api.example.test/', $json)['body'] === 'Server error', 'chybový stav zůstává, jak přišel');
$answer = $ok([]);
check(allstat_http_request('GET', 'https://api.example.test/', $json)['status'] === 200, 'prázdný seznam je platná odpověď');

$dbName = 'allstat_test_breakdowns_' . getmypid();
$pdo = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");

try {
    $pdo->exec("USE `$dbName`");
    // Struktura z existující lokální instalace (ALLSTAT_TEST_SOURCE_DB, výchozí allstat), bez dat kromě číselníku zdrojů.
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($srcDb))->fetchAll() as $t) {
        $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");
    allstat_migrate($pdo);
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Test', 'example.org'), (2, 'Druhý web', 'example.net')");
    foreach (['ga4' => [1, 'properties/1'], 'gsc' => [2, 'sc-domain:example.org']] as $key => [$cid, $property]) {
        $sid = (int) $pdo->query('SELECT id FROM data_sources WHERE provider_key = ' . $pdo->quote($key))->fetchColumn();
        $pdo->exec("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, status, is_enabled) VALUES ($cid, 1, $sid, 't', '$property', 'ok', 1)");
    }
    $ga4 = $pdo->query('SELECT * FROM domain_sources WHERE id = 1')->fetch();
    $gsc = $pdo->query('SELECT * FROM domain_sources WHERE id = 2')->fetch();
    $pairs = static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
    $one = static fn (string $sql) => $pdo->query($sql)->fetchColumn();

    // --- GA4 ---------------------------------------------------------------------------------------------
    $daily = [[['20261130'], [50, 40, 500, 40, 20, 2, 0]], [['20261201'], [100, 90, 1000, 80, 40, 5, 0]]];
    $data = [];      // dimenze bez data (spojené čárkou) => řádky; AI a odkazující weby mají stejné dimenze, liší je filtr
    $broken = null;  // dimenze => [od kterého offsetu, odpověď]
    $requests = [];
    $GLOBALS['allstat_http_mock'] = static function (string $method, string $url, array $headers, ?string $body) use (&$daily, &$data, &$broken, &$requests, $ok): array {
        $q = json_decode((string) $body, true);
        $dims = array_column($q['dimensions'] ?? [], 'name');
        $filter = $q['dimensionFilter']['filter']['fieldName'] ?? '';
        $key = implode(',', array_slice($dims, 1)) . ($filter !== '' ? '@' . $filter : '');
        $requests[] = $q;
        if ($broken !== null && $broken[0] === $key && (int) ($q['offset'] ?? 0) >= $broken[1]) { return $broken[2]; }

        return $ok(ga4_answer($dims === ['date'] ? $daily : ($data[$key] ?? []), $q));
    };
    $sync = static fn (): array => allstat_ga4_sync($pdo, ['app' => ['timezone' => 'Europe/Prague']], $ga4, 'TOKEN', '2026-11-30', '2026-12-01');
    $channel = 'sessionDefaultChannelGroup';

    $data = [
        $channel => [[['20261130', 'Direct'], [50, 2, 0]], [['20261201', 'Unassigned'], [60, 3, 0]], [['20261201', 'Direct'], [40, 2, 0]]],
        'sessionSource@sessionMedium' => [[['20261130', 'seznam.cz'], [5, 0]], [['20261201', 'firmy.cz'], [7, 1]]],
        'sessionSource@sessionSource' => [[['20261201', 'chatgpt.com'], [3, 0]], [['20261201', 'chat.openai.com'], [2, 1]]],
        'pagePath' => [[['20261201', '/behy'], [10, 5, 0]], [['20261201', '/běhy'], [4, 3, 1]], [['20261201', '/Behy'], [1, 1, 0]], [['20261201', '(not set)'], [9, 9, 9]]],
        'userAgeBracket,userGender' => [[['20261130', '25-34', 'female'], [12]], [['20261201', '25-34', 'female'], [15]]],
    ];
    $stats = $sync();
    check($pairs("SELECT source, sessions FROM traffic_sources_daily WHERE metric_date = '2026-12-01' ORDER BY source") === ['Direct' => 40, 'Unassigned' => 60], 'první synchronizace uloží kanály');
    check($pairs('SELECT path, views FROM pages_daily') === ['/behy' => 15], 'stránky lišící se jen diakritikou nebo velikostí písmen se sečtou, ne přepíšou');
    check((int) $one('SELECT sessions FROM ai_sources_daily') === 5 && (int) $one('SELECT conversions FROM ai_sources_daily') === 1, 'dvě adresy téhož nástroje AI se sečtou');
    check($stats['traffic_sources_rows'] === 3 && $stats['pages_rows'] === 3, 'počty řádků v souhrnu odpovídají uloženým řádkům');
    check(array_column(array_column($requests[1]['orderBys'], 'dimension'), 'dimensionName') === ['date', $channel], 'rozpad si říká o pevné pořadí řádků');
    $pdo->exec("INSERT INTO traffic_sources_daily (domain_id, metric_date, source, sessions) VALUES (1, '2026-11-29', 'Direct', 7), (2, '2026-12-01', 'Direct', 8)");

    // Google mezitím přesunul návštěvy z „Unassigned“ jinam a firmy.cz přestal vést jako odkazující web.
    $data[$channel] = [[['20261130', 'Direct'], [50, 2, 0]], [['20261201', 'Direct'], [70, 4, 0]], [['20261201', 'Organic Social'], [30, 1, 0]]];
    $data['sessionSource@sessionMedium'] = [[['20261130', 'seznam.cz'], [5, 0]]];
    $data['userAgeBracket,userGender'] = [[['20261201', '25-34', 'female'], [16]]];
    $sync();
    check($pairs("SELECT source, sessions FROM traffic_sources_daily WHERE domain_id = 1 AND metric_date = '2026-12-01' ORDER BY source") === ['Direct' => 70, 'Organic Social' => 30], 'přeřazené návštěvy po další synchronizaci ve starém kanálu nezůstanou');
    check((int) $one("SELECT SUM(sessions) FROM traffic_sources_daily WHERE domain_id = 1 AND metric_date = '2026-12-01'") === (int) $one("SELECT visits FROM metrics_daily WHERE domain_id = 1 AND metric_date = '2026-12-01'"), 'součet kanálů sedí s počtem návštěv');
    check($pairs('SELECT source, sessions FROM referrers_daily') === ['seznam.cz' => 5], 'odkazující web, který z odpovědi zmizel, zmizí i ze dne, kdy už žádný jiný není');
    check($pairs('SELECT metric_date, users FROM demographics_daily ORDER BY 1') === ['2026-11-30' => 12, '2026-12-01' => 16], 'demografie dne, který Google nevrátil, zůstane');
    check((int) $one("SELECT sessions FROM traffic_sources_daily WHERE metric_date = '2026-11-29'") === 7 && (int) $one('SELECT sessions FROM traffic_sources_daily WHERE domain_id = 2') === 8, 'jiné dny a jiné weby se nemění');

    // Prázdná odpověď hlavního rozpadu ani denního souhrnu nic nesmaže.
    $savedDaily = $daily;
    $savedData = $data;
    $daily = [];
    $data = [];
    $sync();
    check((int) $one("SELECT SUM(sessions) FROM traffic_sources_daily WHERE domain_id = 1 AND metric_date >= '2026-11-30'") === 150 && (int) $one('SELECT COUNT(*) FROM referrers_daily') === 1, 'prázdná odpověď Googlu uložené rozpady nesmaže');
    $daily = $savedDaily;
    $data = $savedData;

    // Víc než 10 000 řádků: všechny stránky, řádek opakovaný na rozhraní stránek jednou, chyba uprostřed nic nezmění.
    $data['landingPage'] = array_map(static fn (int $i): array => [['20261201', '/s' . $i], [1, 0]], range(1, 12000));
    array_splice($data['landingPage'], 10000, 0, [$data['landingPage'][9999]]);
    $data['country,region'] = array_map(static fn (int $i): array => [['20261201', 'Země ' . $i, 'Kraj'], [1, 1, 0]], range(1, 10500));
    $sync();
    check((int) $one('SELECT SUM(sessions) FROM landing_pages_daily') === 12000, 'řádek, který přišel na dvou stránkách odpovědi, se nesečte dvakrát');
    check((int) $one('SELECT SUM(sessions) FROM geo_daily') === 10500, 'země a kraje se stáhnou i nad 10 000 řádků');
    $broken = ['landingPage', 10000, $cut];
    $data['landingPage'] = [[['20261201', '/jina'], [99, 0]], ...array_slice($data['landingPage'], 1)];
    $error = '';
    try { $sync(); } catch (RuntimeException $e) { $error = $e->getMessage(); }
    check(str_contains($error, 'GA4') && str_contains($error, 'neúplná'), 'neúplná druhá stránka zastaví synchronizaci se srozumitelnou hláškou');
    check((int) $one('SELECT SUM(sessions) FROM landing_pages_daily') === 12000 && (int) $one("SELECT COUNT(*) FROM landing_pages_daily WHERE path = '/jina'") === 0, 'uložené vstupní stránky zůstanou, jak byly');
    $broken = ['pagePath', 0, ['status' => 400, 'json' => ['error' => ['message' => 'x']], 'body' => 'x', 'headers' => []]];
    check($sync()['pages_rows'] === 0 && $pairs('SELECT path, views FROM pages_daily') === ['/behy' => 15], 'chyba vedlejšího rozpadu zbytek neshodí a uložená data nechá');
    $broken = null;

    // --- Search Console ----------------------------------------------------------------------------------
    $gscData = [];
    $GLOBALS['allstat_http_mock'] = static function (string $method, string $url, array $headers, ?string $body) use (&$gscData, $ok): array {
        $q = json_decode((string) $body, true);
        $rows = $gscData[implode(',', $q['dimensions'])] ?? [];

        return isset($rows['status']) ? $rows : $ok(['rows' => array_map(static fn (array $r): array => ['keys' => $r[0], 'clicks' => $r[1], 'impressions' => $r[2], 'position' => $r[3] ?? 0], array_slice($rows, $q['startRow'], $q['rowLimit']))]);
    };
    $sync = static fn (): array => allstat_gsc_sync($pdo, [], $gsc, 'TOKEN', '2026-12-01', '2026-12-02');
    $gscData = [
        'date' => [[['2026-12-01'], 9, 400], [['2026-12-02'], 1, 10]],
        'date,query' => [[['2026-12-01', 'kurzy malování'], 6, 100, 2.0], [['2026-12-01', 'kurzy malovani'], 3, 300, 6.0], [['2026-12-02', 'stará'], 1, 10, 4.0]],
        'date,page' => [[['2026-12-01', 'https://example.org/A'], 5, 50, 1.0], [['2026-12-01', 'https://example.org/a'], 1, 50, 3.0]],
    ];
    $stats = $sync();
    check($stats['metrics_daily_rows'] === 2 && $stats['queries_rows'] === 3 && $stats['pages_rows'] === 2, 'Search Console: souhrn počítá uložené řádky');
    $row = $pdo->query("SELECT clicks, impressions, position FROM search_queries_daily WHERE metric_date = '2026-12-01'")->fetchAll();
    check(count($row) === 1 && (int) $row[0]['clicks'] === 9 && (int) $row[0]['impressions'] === 400, 'dotaz s diakritikou a bez ní se sečte do jednoho řádku');
    check((float) $row[0]['position'] === 5.0, 'jeho průměrná pozice se váží zobrazeními');
    check((int) $one('SELECT clicks FROM metrics_daily WHERE metric_date = \'2026-12-01\' AND domain_id = 1') === 9 && (int) $one('SELECT visits FROM metrics_daily WHERE metric_date = \'2026-12-01\' AND domain_id = 1') === 100, 'denní prokliky se zapíšou vedle návštěv z GA4');
    $gscData['date,query'] = [[['2026-12-02', 'nová'], 1, 10, 4.0]];
    $sync();
    check($pairs('SELECT query_text, metric_date FROM search_queries_daily ORDER BY 2') === ['kurzy malování' => '2026-12-01', 'nová' => '2026-12-02'], 'dny z odpovědi se nahradí celé, ostatní zůstanou');
    $gscData['date,query'] = $cut;
    $error = '';
    try { $sync(); } catch (RuntimeException $e) { $error = $e->getMessage(); }
    check(str_contains($error, 'GSC') && str_contains($error, 'neúplná') && (int) $one('SELECT COUNT(*) FROM search_queries_daily') === 2, 'neúplná odpověď Search Console je chyba a uložené dotazy zůstanou');

    // --- výsledek oříznutý stropem: nic se nemaže, řádky se přepíšou -----------------------------------------
    allstat_daily_replace($pdo, 'search_queries_daily', 1, ['query_text'], ['clicks', 'impressions', 'position'], static function (callable $add): bool {
        $add('2026-12-02', ['nová', 5, 50, 1.5], 'nová');
        return false;
    });
    check($pairs('SELECT query_text, clicks FROM search_queries_daily ORDER BY metric_date') === ['kurzy malování' => 9, 'nová' => 5], 'neúplný výsledek jen přepíše řádky, které přišly');

    // --- chyba při zápisu vrátí vše zpět --------------------------------------------------------------------
    $failed = false;
    try {
        allstat_daily_replace($pdo, 'search_queries_daily', 1, ['query_text'], ['clicks', 'impressions', 'position'], static function (callable $add): bool {
            $add('2026-12-01', ['x', 1.0e20, 1, 1.0], 'x'); // větší, než se do sloupce vejde
            return true;
        });
    } catch (PDOException) { $failed = true; }
    check($failed && !$pdo->inTransaction() && (int) $one("SELECT clicks FROM search_queries_daily WHERE metric_date = '2026-12-01'") === 9, 'chyba zápisu vrátí smazané dny zpět');

    // --- ostatní zdroje s rozpadem podle textu ------------------------------------------------------------------
    $connect = static function (int $id, string $key, string $property) use ($pdo): array {
        $sid = (int) $pdo->query('SELECT id FROM data_sources WHERE provider_key = ' . $pdo->quote($key))->fetchColumn();
        $pdo->exec("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, status, is_enabled) VALUES ($id, 1, $sid, 't', '$property', 'ok', 1)");
        return $pdo->query("SELECT * FROM domain_sources WHERE id = $id")->fetch();
    };
    $dims = static fn (int $cid, string $key): array => array_map('floatval', $pairs("SELECT dimension, metric_value FROM provider_metrics_daily WHERE connection_id = $cid AND metric_key = '$key' AND dimension <> '' ORDER BY dimension"));

    $day = '/Date(' . ((new DateTimeImmutable('2026-10-04 00:00:00', new DateTimeZone('-07:00')))->getTimestamp() * 1000) . '-0700)/';
    $GLOBALS['allstat_http_mock'] = static fn (string $method, string $url): array => $ok(['d' => match (basename((string) parse_url($url, PHP_URL_PATH))) {
        'GetUserSites' => [['Url' => 'https://example.org/', 'IsVerified' => true]],
        'GetQueryStats' => [
            ['Date' => $day, 'Query' => 'kurzy malování', 'Clicks' => 5, 'Impressions' => 100, 'AvgImpressionPosition' => 2.0],
            ['Date' => $day, 'Query' => 'kurzy malovani', 'Clicks' => 1, 'Impressions' => 300, 'AvgImpressionPosition' => 6.0],
            ['Date' => $day, 'Query' => 'akce', 'Clicks' => 2, 'Impressions' => 10, 'AvgImpressionPosition' => 1.5],
        ],
        default => [],
    }]);
    $bing = $connect(11, 'bing_wmt', 'https://example.org/');
    foreach ([1, 2] as $run) { allstat_engine_bing_wmt($pdo, [], $bing, 'KEY', '2026-10-01', '2026-10-31', allstat_sync_recipe('bing_wmt')); }
    check(array_values($dims(11, 'query_clicks')) === [2.0, 6.0] && array_values($dims(11, 'query_impressions')) === [10.0, 400.0], 'Bing: dotazy lišící se diakritikou se sečtou i po druhé synchronizaci');
    check(array_values($dims(11, 'query_position')) === [1.5, 5.0], 'Bing: jejich pozice se váží zobrazeními');

    $GLOBALS['allstat_http_mock'] = static fn (string $method, string $url): array => $ok(str_contains($url, '/searchkeywords/')
        ? ['searchKeywordsCounts' => [['searchKeyword' => 'kavárna', 'insightsValue' => ['value' => '42']], ['searchKeyword' => 'kavarna', 'insightsValue' => ['value' => '20']]]]
        : ['multiDailyMetricTimeSeries' => []]);
    $gbp = $connect(12, 'google_business', 'accounts/9/locations/555');
    foreach ([1, 2] as $run) { allstat_engine_google_business($pdo, [], $gbp, 'TOKEN', '2026-10-05', '2026-10-06', allstat_sync_recipe('google_business')); }
    check(array_values($dims(12, 'keyword_impressions')) === [62.0], 'Firemní profil: hledané výrazy lišící se diakritikou se sečtou');

    $campaign = static fn (string $name, int $impressions, int $cost): array => ['campaign' => ['name' => $name], 'segments' => ['date' => '2026-10-05'], 'metrics' => ['impressions' => (string) $impressions, 'clicks' => '1', 'costMicros' => (string) ($cost * 1000000), 'conversions' => 1, 'conversionsValue' => 10]];
    $campaigns = [$campaign('Podzim', 100, 10), $campaign('PODZIM', 50, 5), $campaign('Zima', 50, 5)];
    $GLOBALS['allstat_http_mock'] = static function (string $method, string $url, array $headers, ?string $body) use (&$campaigns, $ok): array {
        $q = (string) json_decode((string) $body, true)['query'];
        return $ok(match (true) {
            str_contains($q, 'currency_code') => [['results' => [['customer' => ['currencyCode' => 'CZK']]]]],
            str_contains($q, 'FROM campaign') => [['results' => $campaigns]],
            default => [['results' => [['segments' => ['date' => '2026-10-05'], 'metrics' => ['impressions' => '200', 'clicks' => '3', 'costMicros' => '20000000']]]]],
        });
    };
    $gads = $connect(13, 'google_ads', '1234567890');
    $sync = static fn (): array => allstat_engine_google_ads($pdo, [], $gads, 'TOKEN', '2026-10-05', '2026-10-05', allstat_sync_recipe('google_ads'));
    foreach ([1, 2] as $run) { $sync(); }
    check($dims(13, 'campaign_cost') === ['Podzim' => 15.0, 'Zima' => 5.0], 'Google Ads: kampaně lišící se velikostí písmen se sečtou');
    $campaigns[2] = $campaign('Zima 2027', 50, 5);
    $sync();
    check($dims(13, 'campaign_cost') === ['Podzim' => 15.0, 'Zima 2027' => 5.0], 'Google Ads: přejmenovaná kampaň nezůstane podruhé pod starým názvem');
    $campaigns = [$campaign('Podzim', 100, 10)];
    $sync();
    check($dims(13, 'campaign_cost') === ['Podzim' => 10.0, 'Zima 2027' => 5.0], 'Google Ads: kampaň, která v odpovědi chybí, si uloženou cenu nechá');

    $GLOBALS['allstat_http_mock'] = static fn (string $method, string $url): array => $ok(str_contains($url, 'dimension1')
        ? [] : [['metricName' => 'Traffic', 'information' => [['totalSessionCount' => '9']]], ['metricName' => 'PopularPages', 'information' => [['url' => 'https://example.org/A', 'visitsCount' => '4'], ['url' => 'https://example.org/a', 'visitsCount' => '3']]]]);
    $clarity = $connect(14, 'clarity', 'p');
    foreach ([1, 2] as $run) { allstat_engine_clarity($pdo, [], $clarity, 'TOKEN', '2026-12-20', '2026-12-20', allstat_sync_recipe('clarity'), new DateTimeImmutable('2026-12-20 23:50:00')); }
    check(array_values($dims(14, 'page')) === [7.0], 'Clarity: stránky lišící se velikostí písmen se sečtou');
    $csv = ['date' => '2026-12-18', 'sessions' => 9, 'bots' => 0, 'scalars' => [], 'at_least' => [], 'breakdowns' => ['referrer' => [['name' => 'Firmy.cz', 'value' => 5], ['name' => 'firmy.cz', 'value' => 2]]]];
    foreach ([1, 2] as $run) { allstat_clarity_csv_store($pdo, 1, (int) $clarity['source_id'], 14, $csv); }
    check(array_values($dims(14, 'referrer')) === [7.0], 'Clarity, import CSV: stejně a opakovaný import nezdvojí');

    echo "Breakdown tests passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
}
exit($exit ?? 0);
