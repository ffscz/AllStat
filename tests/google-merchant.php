<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/google-merchant.php
 * Google Merchant Center proti simulovanému Merchant API (žádná síť, žádné klíče): jen čtecí volání, výkon po dnech,
 * měny, snímek feedu s oddělením produktů nalezených Googlem, upozornění, Přehled, MCP a report pro AI.
 * Založí dočasnou databázi a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/repository.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/growth.php';
require_once __DIR__ . '/../lib/insights.php';
require_once __DIR__ . '/../lib/share.php';
require_once __DIR__ . '/../lib/mcp-tools.php';
require_once __DIR__ . '/../lib/layout.php';
require_once __DIR__ . '/../lib/notify-generators.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

function fails(callable $fn, string $needle, string $message): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        check(str_contains($e->getMessage(), $needle), $message . ' [' . $e->getMessage() . ']');
        return;
    }
    throw new RuntimeException($message . ': nevyhodilo chybu');
}

date_default_timezone_set('Europe/Prague');
allstat_locale('cs');

$today = new DateTimeImmutable('today');
$day = static fn (int $ago): string => $today->modify('-' . $ago . ' days')->format('Y-m-d');
$gd = static function (string $ymd): array {
    [$y, $m, $d] = array_map('intval', explode('-', $ymd));
    return ['year' => $y, 'month' => $m, 'day' => $d];
};
$micros = static fn (float $v, string $c): array => ['amountMicros' => (string) (int) round($v * 1000000), 'currencyCode' => $c];

/* Simulované API: $api drží data, testy ho mezi kroky mění. */
$api = ['registered' => true, 'role' => true, 'auth' => true, 'perf' => [], 'store' => [], 'feed' => [], 'sources' => true, 'benchmark' => false, 'feed_error' => false, 'too_old' => false];
$calls = [];
$GLOBALS['allstat_http_mock'] = static function (string $method, string $url, array $headers, ?string $body) use (&$api, &$calls): array {
    $path = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $calls[] = [$method, $path, $body];
    $ok = static fn (array $json): array => ['status' => 200, 'json' => $json, 'body' => '', 'headers' => []];
    $err = static fn (int $status, string $message): array => ['status' => $status, 'json' => ['error' => ['code' => $status, 'message' => $message]], 'body' => '', 'headers' => []];
    if (parse_url($url, PHP_URL_HOST) !== 'merchantapi.googleapis.com') { return $err(500, 'cizí host'); }
    if (!$api['auth']) { return $err(401, 'Request had invalid authentication credentials.'); }
    if (str_ends_with($path, ':getAccountForGcpRegistration')) {
        return $api['registered'] ? $ok(['name' => 'accounts/777']) : $err(401, 'The caller is unknown.');
    }
    if (!$api['registered']) { return $err(401, 'The GCP project is unknown.'); }
    if ($path === '/accounts/v1/accounts/777') { return $ok(['name' => 'accounts/777', 'accountName' => 'E-shop test']); }
    if ($path === '/datasources/v1/accounts/777/dataSources') {
        return $api['sources'] ? $ok(['dataSources' => [
            ['name' => 'accounts/777/dataSources/1', 'input' => 'API'],
            ['name' => 'accounts/777/dataSources/2', 'input' => 'AUTOFEED'],
        ]]) : $err(403, 'The caller does not have permission');
    }
    if ($path === '/products/v1/accounts/777/products') {
        // Dvě stránky: ověří stránkování.
        $all = array_map(static fn (array $p): array => ['offerId' => $p['offerId'], 'contentLanguage' => $p['languageCode'], 'feedLabel' => $p['feedLabel'], 'dataSource' => 'accounts/777/dataSources/' . ($p['found'] ? 2 : 1)], $api['feed']);
        $page = (int) ($q['pageToken'] ?? 0);
        return $ok(['products' => array_slice($all, $page * 2, 2)] + (count($all) > ($page + 1) * 2 ? ['nextPageToken' => (string) ($page + 1)] : []));
    }
    if ($path === '/reports/v1/accounts/777/reports:search') {
        if (!$api['role']) { return $err(403, 'The caller does not have permission'); }
        $query = (string) (json_decode((string) $body, true)['query'] ?? '');
        $between = static function (array $rows) use ($query): array {
            preg_match("/BETWEEN '([\d-]+)' AND '([\d-]+)'/", $query, $m);
            return array_values(array_filter($rows, static fn (array $r): bool => ($d = sprintf('%04d-%02d-%02d', ...array_values($r['date']))) >= $m[1] && $d <= $m[2]));
        };
        if (str_contains($query, ' FROM product_performance_view')) {
            if ($api['too_old']) { return $err(400, 'Date range is too old.'); }
            $byProduct = str_contains($query, 'offer_id');
            if ($byProduct && !empty($api['products_fail'])) { return $err(400, 'Too many rows.'); }
            if (!$byProduct && !str_contains($query, 'customer_country_code') && !empty($api['impressions_empty'])) { return $ok([]); }
            // Jako Google: řádky seskupí podle vybraných polí a zobrazení pod 20 v řádku skryje (vrátí 0).
            $groups = [];
            foreach ($between($api['perf']) as $r) {
                foreach (['marketingMethod' => 'marketing_method', 'customerCountryCode' => 'customer_country_code', 'offerId' => 'offer_id', 'title' => 'title', 'conversions' => 'conversions', 'conversionValue' => 'conversion_value'] as $k => $field) {
                    if (!str_contains($query, $field . ',') && !str_contains($query, $field . ' FROM')) { unset($r[$k]); }
                }
                $key = json_encode(array_diff_key($r, ['clicks' => 1, 'impressions' => 1, 'conversions' => 1, 'conversionValue' => 1]) + ['c' => $r['conversionValue']['currencyCode'] ?? '']);
                if (isset($groups[$key])) {
                    foreach (['clicks', 'impressions'] as $k) { $r[$k] = (string) ($r[$k] + $groups[$key][$k]); }
                    if (isset($r['conversions'])) { $r['conversions'] += $groups[$key]['conversions']; }
                    if (isset($r['conversionValue'])) { $r['conversionValue']['amountMicros'] = (string) ($r['conversionValue']['amountMicros'] + $groups[$key]['conversionValue']['amountMicros']); }
                }
                $groups[$key] = $r;
            }
            return $ok(['results' => array_map(static fn (array $r): array => ['productPerformanceView' => ($r['impressions'] < 20 ? ['impressions' => '0'] : []) + $r], array_values($groups))]);
        }
        if (str_contains($query, ' FROM non_product_performance_view')) {
            return $ok(['results' => array_map(static fn (array $r): array => ['nonProductPerformanceView' => $r], $between($api['store']))]);
        }
        if (str_contains($query, ' FROM product_view')) {
            if ($api['feed_error']) { return $err(400, 'Feed query failed.'); }
            return $ok(['results' => array_map(static fn (array $p): array => ['productView' => array_diff_key($p, ['found' => 1])], $api['feed'])]);
        }
        if (str_contains($query, ' FROM price_competitiveness_product_view')) {
            return $api['benchmark'] ? $ok(['results' => $api['benchmark']]) : $err(403, 'Not eligible for market insights.');
        }
    }

    return $err(404, 'nenalezeno: ' . $path);
};

$perf = static fn (string $date, string $method, string $country, string $offer, string $title, int $clicks, int $impressions, float $conversions = 0): array => [
    'date' => $gd($date), 'marketingMethod' => $method, 'customerCountryCode' => $country, 'offerId' => $offer, 'title' => $title,
    'clicks' => (string) $clicks, 'impressions' => (string) $impressions, 'conversions' => $conversions, 'conversionValue' => ['amountMicros' => '0', 'currencyCode' => ''],
];
$value = static fn (string $date, string $offer, float $v, string $c): array => [
    'date' => $gd($date), 'marketingMethod' => 'ORGANIC', 'customerCountryCode' => 'CZ', 'offerId' => $offer, 'title' => 'Hadice',
    'clicks' => '0', 'impressions' => '0', 'conversions' => 0, 'conversionValue' => $micros($v, $c),
];
$issue = static fn (string $code, string $attribute, string $severity): array => [
    'type' => ['code' => $code, 'canonicalAttribute' => $attribute],
    'severity' => ['aggregatedSeverity' => $severity, 'severityPerReportingContext' => [['reportingContext' => 'SHOPPING_ADS', ($severity === 'DEMOTED' ? 'demotedCountries' : 'disapprovedCountries') => ['CZ']]]],
    'resolution' => 'MERCHANT_ACTION',
];
$product = static fn (string $offer, string $title, string $status, array $issues = [], int $expiresIn = 25, bool $found = false, string $feed = 'CZ', ?array $price = null): array => [
    'id' => 'cs~' . $feed . '~' . $offer, 'offerId' => $offer, 'feedLabel' => $feed, 'languageCode' => 'cs', 'title' => $title, 'price' => $price ?? $micros(100, 'CZK'),
    'availability' => 'IN_STOCK', 'expirationDate' => $gd($today->modify('+' . $expiresIn . ' days')->format('Y-m-d')), 'aggregatedReportingContextStatus' => $status, 'itemIssues' => $issues, 'found' => $found,
];

echo "Jen čtecí volání\n";
foreach ([['POST', '/reports/v1/accounts/777/reports:search'], ['GET', '/accounts/v1/accounts/777'], ['GET', '/accounts/v1/accounts:getAccountForGcpRegistration'], ['GET', '/products/v1/accounts/777/products'], ['GET', '/datasources/v1/accounts/777/dataSources']] as [$m, $p]) {
    check(allstat_gmc_call_allowed($m, $p), "povoleno: $m $p");
}
$before = count($calls);
foreach ([['POST', '/accounts/v1/accounts/777/developerRegistration:registerGcp'], ['POST', '/products/v1/accounts/777/productInputs:insert'], ['DELETE', '/products/v1/accounts/777/productInputs/x'],
    ['POST', '/datasources/v1/accounts/777/dataSources'], ['PATCH', '/accounts/v1/accounts/777'], ['DELETE', '/accounts/v1/accounts/777'], ['GET', '/accounts/v1/accounts/777/users'],
    ['POST', '/reports/v1/accounts/777/reports:search/../../x'], ['GET', "/accounts/v1/accounts/777\n"], ['get', '/accounts/v1/accounts/777']] as [$m, $p]) {
    fails(static fn () => allstat_gmc_request($m, $p, 'T'), 'jen čte', 'odmítnuto: ' . $m . ' ' . trim($p));
}
check(count($calls) === $before, 'odmítnuté volání vůbec neodejde');

echo "Pomocné funkce\n";
check(allstat_gmc_account_id('accounts/777') === '777' && allstat_gmc_account_id(' 777-888 ') === '777888' && allstat_gmc_account_id('abc') === '' && allstat_gmc_account_id('') === '', 'Merchant Center ID');
check(allstat_gmc_date(['year' => 2026, 'month' => 2, 'day' => 30]) === '' && allstat_gmc_date(['year' => 2026, 'month' => 2, 'day' => 3]) === '2026-02-03' && allstat_gmc_date(null) === '', 'datum z API');
check(allstat_gmc_price($micros(12.5, 'CZK')) === [12.5, 'CZK'] && allstat_gmc_price(['amountMicros' => '0', 'currencyCode' => '']) === null, 'částka z API');

$dbName = 'allstat_test_gmc_' . getmypid();
$root = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo = $root;
    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = " . $pdo->quote($srcDb) . " AND table_name NOT LIKE 'gmc\\_%'")->fetchAll() as $t) {
        $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");

    echo "Migrace a katalog\n";
    allstat_migrate($pdo);
    check((int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$dbName' AND table_name IN ('gmc_products', 'gmc_product_daily')")->fetchColumn() === 2, 'tabulky vznikly');
    $pdo->exec("UPDATE allstat_settings SET setting_value = 'x' WHERE setting_key = 'schema.version'");
    allstat_migrate($pdo);
    check(true, 'migrace jde pustit znovu');
    $source = $pdo->query("SELECT * FROM data_sources WHERE provider_key = 'google_merchant'")->fetch();
    check($source && $source['default_scopes'] === 'https://www.googleapis.com/auth/content' && (int) $source['supports_oauth'] === 1, 'zdroj v katalogu');
    check(allstat_provider_form_schema('google_merchant')['connect'] === 'oauth' && allstat_oauth_family('google_merchant') === 'google', 'formulář a Google OAuth klient');
    foreach (['auth_url', 'token_url', 'api_base_url'] as $u) {
        check(allstat_provider_url_allowed('google_merchant', (string) $source[$u]), "povolená adresa $u");
    }

    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'E-shop', 'example.org')");
    $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, property_id, account_label, status, is_enabled, last_sync_at) VALUES (51, 1, ?, '777', 'Testovací účet', 'ok', 1, NOW())")->execute([$source['id']]);
    $conn = ['id' => 51, 'domain_id' => 1, 'source_id' => (int) $source['id'], 'property_id' => '777', 'api_base_url' => 'https://merchantapi.googleapis.com', 'provider_key' => 'google_merchant'];
    $run = static fn (string $s, string $e): array => allstat_run_engine('google_merchant', $pdo, [], $conn, 'T', $s, $e, allstat_sync_recipe('google_merchant'));
    $val = static fn (string $date, string $key, string $dim = ''): ?float => ($v = $pdo->query('SELECT metric_value FROM provider_metrics_daily WHERE connection_id = 51 AND metric_date = ' . $pdo->quote($date) . ' AND metric_key = ' . $pdo->quote($key) . ' AND dimension = ' . $pdo->quote($dim))->fetchColumn()) === false ? null : (float) $v;

    echo "Test napojení\n";
    $test = allstat_gmc_test($conn, 'T');
    check($test['ok'] === true && str_contains($test['message'], 'E-shop test'), 'v pořádku: ' . $test['message']);
    $api['registered'] = false;
    $test = allstat_gmc_test($conn, 'T');
    check($test['ok'] === false && str_contains($test['message'], 'není zaregistrovaný'), 'chybějící registrace: ' . $test['message']);
    $api['registered'] = true;
    $api['role'] = false;
    check(str_contains(allstat_gmc_test($conn, 'T')['message'], 'Přehled výkonu'), 'chybějící role');
    $api['role'] = true;
    $api['auth'] = false;
    check(str_contains(allstat_gmc_test($conn, 'T')['message'], 'přihlášení vypršelo'), 'vypršené přihlášení');
    $api['auth'] = true;
    check(str_contains(allstat_gmc_test(['property_id' => ''] + $conn, 'T')['message'], 'chybí Merchant Center ID'), 'bez ID účtu');

    echo "Výkon po dnech\n";
    $api['perf'] = [
        $perf($day(5), 'ORGANIC', 'CZ', '69', 'Hadice', 10, 200, 2),
        $perf($day(5), 'ADS', 'CZ', '69', 'Hadice', 5, 100),
        $perf($day(5), 'ORGANIC', 'SK', 'AB-1', 'Sekera', 3, 50),
        $perf($day(5), 'ORGANIC', 'SK', 'ab-1', 'Jiná sekera', 1, 10),
        $value($day(5), '69', 1500, 'CZK'),
        $value($day(5), '69', 40, 'EUR'),
        $value($day(4), '69', 500, 'CZK'),
        $perf($day(2), 'ORGANIC', 'ZZ', '69', 'Hadice nová', 4, 80, 1),
    ];
    $api['store'] = [
        ['date' => $gd($day(5)), 'clicks' => '20', 'impressions' => '400'],
        ['date' => $gd($day(2)), 'clicks' => '6', 'impressions' => '90'],
    ];
    $api['feed'] = [
        $product('69', 'Hadice', 'ELIGIBLE'),
        $product('69', 'Hadica', 'ELIGIBLE_LIMITED', [$issue('missing_gtin', 'n:gtin', 'DEMOTED')], 25, false, 'SK', $micros(4, 'EUR')),
        $product('AB-1', 'Sekera', 'NOT_ELIGIBLE_OR_DISAPPROVED', [$issue('missing_shipping', 'n:shipping', 'DISAPPROVED'), $issue('missing_shipping', 'n:shipping', 'DEMOTED')]),
        $product('EXP', 'Brzy pryč', 'ELIGIBLE', [], 2),
        $product('WEB-1', 'Našel Google', 'NOT_ELIGIBLE_OR_DISAPPROVED', [$issue('hidden', '', 'DISAPPROVED')], 1, true),
        $product('WEB-2', 'Našel Google 2', 'NOT_ELIGIBLE_OR_DISAPPROVED', [], 1, true),
    ];
    $r = $run($day(6), $day(0));
    check($val($day(5), 'product_clicks') === 19.0 && $val($day(5), 'store_clicks') === 20.0 && $val($day(5), 'clicks') === 39.0, 'kliknutí = produkty + e-shop');
    check($val($day(5), 'impressions') === 360.0 && $val($day(5), 'store_impressions') === 400.0 && $val($day(5), 'conversions') === 2.0, 'zobrazení a konverze');
    check($val($day(6), 'clicks') === null, 'den před prvními daty se nedoplní nulou');
    check($val($day(3), 'clicks') === 0.0 && $val($day(1), 'clicks') === null && $val($day(0), 'clicks') === null, 'nuly jen do posledního dne s daty');
    check($val($day(5), 'clicks_method', 'ORGANIC') === 14.0 && $val($day(5), 'clicks_method', 'ADS') === 5.0 && $val($day(5), 'clicks_country', 'SK') === 4.0 && $val($day(2), 'clicks_country', 'ZZ') === 4.0, 'rozpad podle způsobu a země');
    check(allstat_gmc_main_currency($pdo, 51) === 'CZK' && $val($day(5), 'conversion_value') === 1500.0 && $val($day(5), 'conversion_value_currency', 'EUR') === 40.0, 'měny se nesčítají, hlavní je CZK');
    check(allstat_get_gmc_values($pdo, 51, $day(6), $day(0)) === ['CZK' => 2000.0, 'EUR' => 40.0], 'hodnota po měnách, hlavní první');
    check((int) $pdo->query("SELECT COUNT(DISTINCT offer_id) FROM gmc_product_daily")->fetchColumn() === 3, 'ID produktů lišící se velikostí písmen zůstanou zvlášť');
    $snapshot = $pdo->query('SELECT metric_date, metric_key, dimension, metric_value FROM provider_metrics_daily ORDER BY 1, 2, 3')->fetchAll();
    $rowsBefore = $pdo->query('SELECT metric_date, offer_id, marketing_method, currency, clicks, impressions, conversions, conversion_value FROM gmc_product_daily ORDER BY 1, 2, 3, 4')->fetchAll();
    $run($day(6), $day(0));
    check($snapshot === $pdo->query('SELECT metric_date, metric_key, dimension, metric_value FROM provider_metrics_daily ORDER BY 1, 2, 3')->fetchAll()
        && $rowsBefore === $pdo->query('SELECT metric_date, offer_id, marketing_method, currency, clicks, impressions, conversions, conversion_value FROM gmc_product_daily ORDER BY 1, 2, 3, 4')->fetchAll(), 'opakovaná synchronizace nic nezmění');

    echo "Zobrazení pod 20, která Google v rozpadu skrývá\n";
    $saved = $api['perf'];
    foreach (['DE', 'AT', 'PL'] as $c) { $api['perf'][] = $perf($day(5), 'ORGANIC', $c, 'M-' . $c, 'Malý ' . $c, 1, 15); }
    $pdo->exec("INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) SELECT domain_id, source_id, connection_id, metric_date, 'impressions_country', 'CZ', 300 FROM provider_metrics_daily WHERE metric_key = 'clicks' AND dimension = '' AND metric_date = '" . $day(5) . "'");
    check($val($day(5), 'impressions_country', 'CZ') === 300.0, 'starý řádek zobrazení podle země je v databázi');
    $run($day(6), $day(0));
    check($val($day(5), 'impressions') === 405.0 && $val($day(5), 'impressions_method', 'ORGANIC') === 305.0, 'celkem i podle způsobu včetně malých řádků');
    $split = array_column(allstat_get_gmc_split($pdo, 51, $day(5), $day(5), 'country'), null, 'key');
    check($split['DE']['clicks'] === 1.0 && $split['DE']['impressions'] === null && $split['DE']['ctr'] === null && $val($day(5), 'impressions_country', 'CZ') === null, 'u zemí jen kliknutí, neúplná zobrazení se neukládají');
    $top = allstat_get_gmc_top_products($pdo, 51, $day(5), $day(5));
    check($top !== [] && !array_key_exists('ctr', $top[0]) && !array_key_exists('impressions', $top[0]), 'u produktů se CTR z neúplných zobrazení nepočítá');
    $api['impressions_empty'] = true;
    $run($day(6), $day(0));
    check($val($day(5), 'impressions') === 405.0 && $val($day(5), 'impressions_method', 'ORGANIC') === 305.0 && $val($day(5), 'clicks') === 42.0, 'prázdná odpověď na zobrazení nepřepíše uložená čísla');
    $api['impressions_empty'] = false;
    $api['perf'] = $saved;
    $run($day(6), $day(0));

    echo "Opravy dat a prázdné odpovědi\n";
    $api['perf'][2] = $perf($day(5), 'ORGANIC', 'CZ', 'AB-1', 'Sekera', 2, 50);
    $api['perf'][3] = $perf($day(5), 'ORGANIC', 'CZ', 'ab-1', 'Jiná sekera', 1, 10);
    $run($day(6), $day(0));
    check($val($day(5), 'clicks') === 38.0 && $val($day(5), 'clicks_country', 'SK') === null, 'opravené číslo nahradí staré a zmizelá země zmizí');
    $keep = $api;
    $api['perf'] = $api['store'] = [];
    $run($day(6), $day(0));
    check($val($day(5), 'clicks') === 38.0 && (int) $pdo->query('SELECT COUNT(*) FROM gmc_product_daily')->fetchColumn() > 0, 'prázdná odpověď uložená data nesmaže');
    $api['perf'] = $keep['perf'];
    $api['store'] = [['date' => $gd($day(2)), 'clicks' => '9', 'impressions' => '90']];
    $api['products_fail'] = true;
    $rowsBefore = (int) $pdo->query('SELECT COUNT(*) FROM gmc_product_daily')->fetchColumn();
    $r = $run($day(6), $day(0));
    check($val($day(2), 'store_clicks') === 9.0 && str_contains($r['summary'], 'výkon produktů se nestáhl') && (int) $pdo->query('SELECT COUNT(*) FROM gmc_product_daily')->fetchColumn() === $rowsBefore, 'selhání produktů nezahodí denní součty ani dřívější produkty');
    $api['products_fail'] = false;
    $pdo->exec("UPDATE provider_metrics_daily SET metric_value = 70 WHERE metric_key = 'product_clicks' AND dimension = '' AND metric_date = '" . $day(2) . "'");
    $splitRows = (int) $pdo->query("SELECT COUNT(*) FROM provider_metrics_daily WHERE metric_key = 'clicks_method'")->fetchColumn();
    $api['perf'] = [];
    $run($day(6), $day(0));
    check($val($day(2), 'product_clicks') === 70.0 && $val($day(2), 'clicks') === 79.0 && (int) $pdo->query('SELECT COUNT(*) FROM gmc_product_daily')->fetchColumn() === $rowsBefore
        && (int) $pdo->query("SELECT COUNT(*) FROM provider_metrics_daily WHERE metric_key = 'clicks_method'")->fetchColumn() === $splitRows, 'prázdná jen sestava produktů: uložená čísla produktů zůstanou, e-shop se obnoví');
    $pdo->exec("INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) SELECT domain_id, source_id, connection_id, '" . $day(200) . "', metric_key, dimension, 33 FROM provider_metrics_daily WHERE metric_key IN ('clicks', 'store_clicks') AND dimension = '' AND metric_date = '" . $day(2) . "'");
    $pdo->exec("INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) SELECT domain_id, source_id, connection_id, '" . $day(220) . "', metric_key, dimension, 1 FROM provider_metrics_daily WHERE metric_key = 'clicks' AND dimension = '' AND metric_date = '" . $day(2) . "'");
    $api['store'] = [['date' => $gd($day(190)), 'clicks' => '5', 'impressions' => '50']];
    $run($day(210), $day(181));
    check($val($day(200), 'clicks') === 33.0 && $val($day(190), 'clicks') === 5.0, 'starý měsíc jen s koncem období nepřepíše dřívější dny nulou');
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE metric_date < '" . $day(150) . "'");
    $api['perf'] = $api['store'] = [];
    $r = $run($day(300), $day(271));
    check($r['rows'] === 0 && $val($day(280), 'clicks') === null, 'měsíc bez dat se nevyplní nulami');
    $api['too_old'] = true;
    $r = $run($day(300), $day(271));
    check($r['rows'] === 0 && str_contains($r['summary'], 'přeskočeno'), 'příliš starý měsíc nezastaví stahování historie: ' . $r['summary']);
    fails(static fn () => $run($day(6), $day(0)), 'too old', 'stejná chyba u čerstvých dat je chyba');
    $api = $keep;

    echo "Stav feedu\n";
    $feed = allstat_get_gmc_feed($pdo, 51);
    check($feed['date'] === $day(0) && $feed['sourceKnown'], 'snímek je z dneška');
    check($feed['own'] === array_merge($feed['own'], ['total' => 4, 'eligible' => 2, 'limited' => 1, 'pending' => 0, 'disapproved' => 1]), 'vlastní produkty podle stavu');
    check($feed['found']['total'] === 2 && $feed['found']['disapproved'] === 2 && $feed['foundIssues'][0]['key'] === 'hidden', 'produkty nalezené Googlem zvlášť');
    check($feed['expiring'] === 1 && array_column(allstat_get_gmc_expiring($pdo, 51), 'offer_id') === ['EXP'], 'brzy vyprší jen vlastní produkt');
    check(count($feed['issues']) === 2 && $feed['issues'][0] === ['key' => 'missing_shipping|shipping', 'label' => 'missing shipping (shipping)', 'severity' => 'disapproved', 'products' => 1], 'stejný problém produktu se počítá jednou, s vyšší závažností');
    $run($day(40), $day(11));
    check($val($day(11), 'feed_total') === null && (int) $pdo->query("SELECT COUNT(DISTINCT metric_date) FROM provider_metrics_daily WHERE metric_key = 'feed_total'")->fetchColumn() === 1, 'stahování historie snímek feedu neukládá');
    $api['feed_error'] = true;
    $r = $run($day(6), $day(0));
    check(str_contains($r['summary'], 'stav feedu se nestáhl') && allstat_get_gmc_feed($pdo, 51)['own']['total'] === 4, 'chyba feedu nezahodí výkon ani poslední stav');
    $api['feed_error'] = false;
    $full = $api['feed'];
    $api['feed'] = [];
    $r = $run($day(6), $day(0));
    check(str_contains($r['summary'], 'prázdný seznam') && allstat_get_gmc_feed($pdo, 51)['own']['total'] === 4 && (int) $pdo->query('SELECT COUNT(*) FROM gmc_products')->fetchColumn() === 6, 'prázdná odpověď nesmaže poslední stav feedu');
    $api['feed'] = $full;
    $api['sources'] = false;
    $run($day(6), $day(0));
    $feed = allstat_get_gmc_feed($pdo, 51);
    check(!$feed['sourceKnown'] && $feed['own']['total'] === 4 && $feed['found']['total'] === 2, 'bez seznamu zdrojů platí dříve zjištěný původ produktů');
    $api['sources'] = true;
    check(allstat_get_gmc_price_comparison($pdo, 51) === null, 'bez nároku na ceny trhu sekce není');
    $api['benchmark'] = [
        ['priceCompetitivenessProductView' => ['id' => 'cs~CZ~69', 'reportCountryCode' => 'CZ', 'price' => $micros(100, 'CZK'), 'benchmarkPrice' => $micros(80, 'CZK')]],
        ['priceCompetitivenessProductView' => ['id' => 'cs~SK~69', 'reportCountryCode' => 'SK', 'price' => $micros(4, 'EUR'), 'benchmarkPrice' => $micros(100, 'CZK')]],
    ];
    $run($day(6), $day(0));
    $prices = allstat_get_gmc_price_comparison($pdo, 51);
    check($prices['products'] === 1 && $prices['above'] === 1 && (float) $prices['rows'][0]['diff_pct'] === 25.0, 'cena proti trhu jen ve stejné měně');
    $saved = $api['benchmark'];
    $bench = static fn (string $id, string $country, float $market): array => ['priceCompetitivenessProductView' => ['id' => $id, 'reportCountryCode' => $country, 'price' => $micros(100, 'CZK'), 'benchmarkPrice' => $micros($market, 'CZK')]];
    $api['benchmark'] = [$bench('cs~CZ~69', 'HR', 50), $bench('cs~CZ~69', 'CZ', 80), $bench('cs~CZ~69', 'BE', 40), $bench('cs~CZ~EXP', 'AT', 60)];
    $run($day(6), $day(0));
    $prices = allstat_get_gmc_price_comparison($pdo, 51);
    check($prices['products'] === 1 && $prices['rows'][0]['benchmark_country'] === 'CZ' && (float) $prices['rows'][0]['benchmark_price'] === 80.0, 'cena trhu jen ze země feedu, cizí země se nepoužije ani jako náhrada');
    check(allstat_gmc_label_country('cz') === 'CZ' && allstat_gmc_label_country('UK') === 'GB' && allstat_gmc_label_country('EU') === null && allstat_gmc_label_country('HLAVNI') === null, 'země podle štítku feedu');
    $feedSaved = $api['feed'];
    $api['feed'] = [$product('L1', 'Štítek', 'ELIGIBLE', [], 25, false, 'HLAVNI'), $product('L2', 'Štítek 2', 'ELIGIBLE', [], 25, false, 'HLAVNI')];
    $api['benchmark'] = [$bench('cs~HLAVNI~L1', 'AT', 50), $bench('cs~HLAVNI~L1', 'CZ', 80), $bench('cs~HLAVNI~L2', 'CZ', 90)];
    $run($day(6), $day(0));
    check(array_column(allstat_get_gmc_price_comparison($pdo, 51)['rows'], 'benchmark_country') === ['CZ', 'CZ'], 'štítek feedu, který není země: rozhodne nejčastější země');
    $api['feed'] = $feedSaved;
    $api['benchmark'] = $saved;
    $run($day(6), $day(0));

    echo "Upozornění\n";
    $alerts = static fn (): array => array_column(allstat_gmc_feed_alerts($pdo, 1, $today), null, 'kind');
    $a = $alerts();
    check($a === [], 'první snímek nic nehlásí, není s čím porovnat');
    // Včerejší snímek: tehdy nebyl neschválený žádný vlastní produkt.
    // Přímý zápis: synchronizace včerejší snímek nikdy nemění a nulou by ho ani přepsat nesměla (lib/sync-guard.php).
    $copy = static function (string $date, array $values) use ($pdo, $source): void {
        $st = $pdo->prepare("INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (1, ?, 51, ?, ?, '', ?) ON DUPLICATE KEY UPDATE metric_value = VALUES(metric_value)");
        foreach ($values as $k => $v) { $st->execute([(int) $source['id'], $date, $k, (float) $v]); }
    };
    $copy($day(1), ['feed_total' => 4, 'feed_disapproved' => 0, 'feed_source_known' => 1, 'feed_expiring' => 0]);
    check(!isset($alerts()['feed_expiring']), 'vypršení v jediném snímku se ještě nehlásí');
    $copy($day(1), ['feed_expiring' => 1]);
    $a = $alerts();
    check($a['feed_disapproved']['count'] === 1 && $a['feed_disapproved']['total'] === 1 && $a['feed_disapproved']['reasons'] === ['missing shipping (shipping)' => 1], 'přibyl neschválený s důvodem, nalezené Googlem se nepočítají');
    $line = allstat_notify_feed_line($a['feed_disapproved'] + ['reminder' => false]);
    check(str_contains($line, 'přibyl 1 neschválený produkt') && str_contains($line, 'missing shipping'), $line);
    check(str_contains(allstat_notify_feed_line($a['feed_expiring'] + ['reminder' => false]), '1 produkt brzy vyprší'), allstat_notify_feed_line($a['feed_expiring']));
    $copy($day(1), ['feed_source_known' => 0]);
    check(!isset($alerts()['feed_disapproved']), 'snímek bez známého původu produktů se neporovnává');
    $copy($day(1), ['feed_source_known' => 1, 'feed_disapproved' => 5]);
    check(!isset($alerts()['feed_disapproved']), 'pokles neschválených neupozorňuje');
    check(allstat_gmc_feed_alerts($pdo, 1, $today->modify('+5 days')) === [], 'starý snímek neupozorňuje');
    $copy($day(1), ['feed_disapproved' => 0]);
    $copy($day(3), ['feed_total' => 4, 'feed_disapproved' => 1, 'feed_source_known' => 1, 'feed_expiring' => 0]);
    check(!isset($alerts()['feed_disapproved']), 'návrat na počet z posledních 7 dní není nový přírůstek (kolísání, výpadek feedu)');
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE metric_key LIKE 'feed%' AND metric_date = '" . $day(3) . "'");
    $pdo->exec("UPDATE provider_metrics_daily SET metric_date = metric_date - INTERVAL 10 DAY WHERE metric_key LIKE 'feed%' ORDER BY metric_date ASC");
    $stale = $alerts();
    check(array_keys($stale) === ['feed_stale'] && str_contains(allstat_notify_feed_line($stale['feed_stale']), 'nedaří stáhnout stav feedu'), 'když se feed přestane stahovat a výkon jde dál, upozornění to řekne');
    $pdo->exec("UPDATE provider_metrics_daily SET metric_date = metric_date + INTERVAL 10 DAY WHERE metric_key LIKE 'feed%' ORDER BY metric_date DESC");
    $rendered = allstat_notify_render_alerts(['user' => ['role' => 'admin'], 'domains' => [['id' => 1, 'name' => 'E-shop']], 'app_url' => ''], [1 => array_map(static fn (array $i): array => $i + ['reminder' => false, 'first_sent' => $day(0)], array_values($alerts()))]);
    check(count($rendered['sections'][0]['lines']) === 2, 'obě zprávy jdou do upozornění');
    $sel = allstat_notify_alerts_select([1 => array_values($alerts())], [], $day(0), [1]);
    $sel2 = allstat_notify_alerts_select([1 => array_values($alerts())], $sel['state'], $today->modify('+1 day')->format('Y-m-d'), [1]);
    check(count($sel['send'][1]) === 2 && $sel2['send'] === [], 'druhý den se nic neopakuje');

    $three = ['count' => 3] + $alerts()['feed_disapproved'];
    $first = allstat_notify_alerts_select([1 => [$three]], [], $day(0), [1]);
    check(allstat_notify_alerts_select([1 => array_values($alerts())], $first['state'], $day(0), [1])['send'][1][0]['kind'] === 'feed_expiring', 'jiný počet neschválených tentýž den není nová zpráva');
    $gone = allstat_notify_alerts_select([1 => []], $sel['state'], $today->modify('+1 day')->format('Y-m-d'), [1]);
    check(allstat_notify_alerts_select([1 => array_values($alerts())], $gone['state'], $today->modify('+2 days')->format('Y-m-d'), [1])['send'] === [], 'problém, který na den zmizel, se neohlásí znovu');

    echo "Stránka zdroje, Přehled, cíle\n";
    $pv = allstat_get_provider_view($pdo, 1, 51, $day(6), $day(0), 'day', 'google_merchant');
    $m = array_column($pv['metrics'], null, 'key');
    check(array_keys($m) === ['clicks', 'product_clicks', 'store_clicks', 'impressions', 'ctr', 'conversions', 'conversion_value', 'feed_eligible', 'feed_disapproved'], 'dlaždice v pořadí');
    check($m['clicks']['total'] === 48.0 && $m['clicks']['series'] === [38.0, 0.0, 0.0, 10.0, null, null] && count($pv['labels']) === 6, 'graf kliknutí nekončí nulou za dny, které Google ještě nedodal');
    check($m['feed_eligible']['series'] === [null, null, null, null, null, 2.0] && $m['ctr']['series'] === [5.0, 0.0, 0.0, 5.0, null, null], 'stav feedu před prvním snímkem je prázdný, ne nula');
    check($m['ctr']['total'] === round(22 / 440 * 100, 2) && $m['feed_eligible']['total'] === 2.0 && $m['conversion_value']['displaySuffix'] === 'CZK', 'CTR ze součtů, stav feedu je poslední hodnota, měna');
    $top = allstat_get_gmc_top_products($pdo, 51, $day(6), $day(0));
    check($top[0]['offer_id'] === '69' && $top[0]['title'] === 'Hadice nová' && $top[0]['clicks'] === 19.0 && $top[0]['ads_clicks'] === 5.0 && $top[0]['conversion_value'] === 2000.0 && $top[0]['status'] === 'limited', 'nejlepší produkt: poslední název, součty, nejhorší stav z trhů');
    $growth = allstat_get_channel_growth($pdo, 1, 3);
    $c = array_column($growth['channels'], null, 'provider')['google_merchant'];
    check($c['metric'] === 'Kliknutí z Merchant Center' && str_contains((string) $c['overlapNote'], 'nesčítat'), 'karta v Přehledu s poznámkou o překryvu');
    check(allstat_goal_metric_providers('merchant_clicks') === ['google_merchant'], 'metrika cíle');

    require_once __DIR__ . '/../views/_ui.php';
    $data = ['domain' => ['id' => 1]]; // šablona ho má z index.php
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool { throw new ErrorException($msg, 0, $no, $file, $line); });
    foreach (['cs' => 'Zdraví feedu', 'en' => 'Feed health', 'sk' => 'Zdravie feedu'] as $locale => $heading) {
        allstat_locale($locale);
        $gmc = [
            'methods' => allstat_get_gmc_split($pdo, 51, $day(6), $day(0), 'method'), 'countries' => allstat_get_gmc_split($pdo, 51, $day(6), $day(0), 'country', 6),
            'values' => allstat_get_gmc_values($pdo, 51, $day(6), $day(0)), 'products' => allstat_get_gmc_top_products($pdo, 51, $day(6), $day(0), 20),
            'feed' => allstat_get_gmc_feed($pdo, 51, $day(0)), 'expiring' => allstat_get_gmc_expiring($pdo, 51, 20), 'prices' => allstat_get_gmc_price_comparison($pdo, 51, 10), 'pricesBelow' => false,
            'issueTexts' => allstat_gmc_issue_texts($pdo, 51), 'issueDetails' => allstat_get_gmc_issue_details($pdo, 51, $day(0)),
        ];
        ob_start();
        try { require __DIR__ . '/../views/provider/google_merchant.php'; } finally { $html = str_replace("\u{00A0}", ' ', (string) ob_get_clean()); }
        check(str_contains($html, $heading) && str_contains($html, 'Hadice nová') && str_contains($html, 'Missing shipping (shipping)') && str_contains($html, '40 EUR') && str_contains($html, '25,0') === ($locale !== 'en'), "stránka zdroje se vykreslí ($locale)");
    }
    $gmc = ['methods' => [], 'countries' => [], 'values' => [], 'products' => [], 'feed' => null, 'expiring' => [], 'prices' => null, 'pricesBelow' => false, 'issueTexts' => [], 'issueDetails' => []];
    ob_start();
    try { require __DIR__ . '/../views/provider/google_merchant.php'; } finally { $html = (string) ob_get_clean(); }
    check(!str_contains($html, '<table'), 'stránka zdroje bez dat');
    restore_error_handler();
    allstat_locale('cs');

    echo "MCP a report\n";
    $mcp = static fn (string $tool, array $args): array => json_decode((string) json_encode(('allstat_mcp_tool_' . $tool)($pdo, [], $args)), true);
    $data = static fn (array $r): array => $r['structuredContent'] ?? json_decode($r['content'][0]['text'], true);
    $base = ['website_id' => 1, 'source_id' => 51, 'start' => $day(6), 'end' => $day(0)];
    $d = $data($mcp('get_source_metrics', $base));
    check($d['has_data'] && $d['top_products'][0]['offer_id'] === '69' && $d['feed']['own']['disapproved'] === 1 && $d['feed']['found_by_google']['total'] === 2 && str_contains($d['note'], 'nikdy je nesčítejte'), 'get_source_metrics');
    check($d['price_vs_market']['above_market'] === 1 && $d['conversion_value_by_currency'][1] === ['currency' => 'EUR', 'value' => 40], 'ceny a měny v MCP');
    $d = $data(allstat_mcp_tool_query_data($pdo, [], $base + ['dataset' => 'merchant_products']));
    check($d['rows_total'] === 3 && $d['rows'][0]['title'] === 'Hadice nová' && $d['rows'][0]['feed_status'] === ['CZ' => 'eligible', 'SK' => 'limited'] && (float) $d['totals']['conversion_value'] === 2000.0 && $d['currency'] === 'CZK', 'merchant_products');
    $d = $data(allstat_mcp_tool_query_data($pdo, [], $base + ['dataset' => 'merchant_products', 'filter' => 'SEKERA', 'group_by' => ['marketing_method'], 'series' => 'day', 'compare' => 'previous']));
    check($d['rows'][0]['marketing_method'] === 'ORGANIC' && (int) $d['rows'][0]['clicks'] === 3, 'merchant_products: filtr bez ohledu na velikost písmen, řada a srovnání');
    $d = $data(allstat_mcp_tool_query_data($pdo, [], $base + ['dataset' => 'merchant_issues']));
    check($d['rows_total'] === 2 && $d['rows'][0]['offer_id'] === 'AB-1' && $d['rows'][0]['issues'][0]['action_needed'] === true && $d['checked_on'] === $day(0), 'merchant_issues: jen vlastní produkty');
    $d = $data(allstat_mcp_tool_query_data($pdo, [], $base + ['dataset' => 'merchant_issues', 'filters' => ['source' => 'all', 'severity' => 'disapproved'], 'limit' => 1]));
    check($d['rows_total'] === 2 && $d['next_offset'] === 1, 'merchant_issues: filtry a stránkování');
    $r = allstat_mcp_tool_query_data($pdo, [], $base + ['dataset' => 'merchant_issues', 'filters' => ['source' => "x' OR 1=1"]]);
    check(!empty($r['isError']), 'merchant_issues: neplatný filtr je chyba');
    $d = $data(allstat_mcp_tool_query_data($pdo, [], $base + ['dataset' => 'source_metrics']));
    $agg = array_column($d['rows'], 'aggregation', 'metric_key');
    check($agg['feed_total'] === 'last' && $agg['found_total'] === 'last' && $agg['clicks'] === 'sum', 'source_metrics: stav feedu se nesčítá');
    $payload = allstat_share_build($pdo, [], ['domain_id' => 1, 'view_source_id' => 51, 'start_date' => $day(6), 'end_date' => $day(0), 'granularity' => 'day']);
    $titles = implode('|', array_column($payload['sections'], 'title'));
    check(str_contains($titles, 'Nejlepší produkty') && str_contains($titles, 'Stav feedu') && str_contains($titles, 'Problémy ve feedu') && str_contains($payload['instructions'], 'nikdy je nesčítej'), 'report pro AI: ' . $titles);

    $sec = static function (string $needle) use (&$payload): ?array {
        foreach ($payload['sections'] as $s) { if (str_contains($s['title'], $needle)) { return $s; } }
        return null;
    };
    foreach ($payload['sections'] as $s) {
        foreach ($s['rows'] as $row) { if (count($row) !== count($s['cols'])) { check(false, 'sloupce a hodnoty nesedí: ' . $s['title']); } }
    }
    check(true, 'každý řádek reportu má tolik hodnot, kolik je sloupců');
    $totals = allstat_get_gmc_period_totals($pdo, 51, $day(6), $day(0));
    $cmp = array_column($sec('Srovnání s předchozím')['rows'], null, 0);
    check($totals['end'] === $day(2) && $totals['previous'] === null && $cmp['Kliknutí celkem'][1] === '48' && $cmp['Kliknutí celkem'][2] === '–' && $cmp['Zobrazení odkazů na e-shop'][1] === '490', 'srovnání končí posledním dnem od Googlu, bez historie nic nevymýšlí');
    $st = allstat_pm_statement($pdo);
    for ($d = new DateTimeImmutable('2025-10-01'); $d->format('Y-m-d') <= '2025-11-28'; $d = $d->modify('+1 day')) { allstat_pm_put($st, 1, (int) $source['id'], 51, $d->format('Y-m-d'), 'clicks', 1.0); }
    $t = allstat_get_gmc_period_totals($pdo, 51, '2025-11-01', '2025-11-30');
    check([$t['end'], $t['prevStart'], $t['prevEnd'], $t['current']['clicks'], $t['previous']['clicks']] === ['2025-11-28', '2025-10-01', '2025-10-28', 28.0, 28.0], 'měsíc proti měsíci, nedodané dny chybí v obou');
    $t = allstat_get_gmc_period_totals($pdo, 51, '2025-11-17', '2025-11-30');
    check([$t['end'], $t['prevStart'], $t['prevEnd'], $t['previous']['clicks']] === ['2025-11-28', '2025-11-03', '2025-11-14', 12.0], 'u 14 dní sedí dny v týdnu');
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE metric_date < '2025-12-01'");
    check(count($sec('Výkon po dnech')['rows']) === 4, 'po dnech jen dny, které Google dodal');
    $problem = array_column($sec('Konkrétní produkty s problémem')['rows'], null, 1);
    check(str_contains($problem['AB-1'][5], 'missing shipping (shipping)') && $problem['AB-1'][6] === 'potřeba' && !isset($problem['WEB-1']), 'konkrétní produkty s důvodem, nalezené Googlem ne: ' . $problem['AB-1'][5]);
    check($sec('našel Google sám (řešit jen když') !== null && $sec('podle trhu, jazyka') !== null && $sec('brzy vyprší (všech 1')['rows'][0][1] === 'EXP', 'problémy nalezených, trhy a vypršení');
    check(str_contains($sec('Cena proti trhu')['title'], 'porovnatelných 1') && $sec('Cena proti trhu')['rows'][0][5] === '+25,0 %', 'cena proti trhu celá');
    check(str_contains($payload['instructions'], 'skrývá zobrazení pod 20'), 'AI ví, proč u zemí a produktů zobrazení nejsou');
    $pdo->exec("INSERT INTO gmc_products (domain_id, connection_id, product_key, offer_id, title, status, source_kind, price, currency, benchmark_price, checked_on)
        WITH RECURSIVE s (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM s WHERE i < 250) SELECT 1, 51, CONCAT('C', i), CONCAT('C', i), CONCAT('Cena ', i), 'eligible', 'own', 100 + (i - 125) / 2, 'CZK', 100, CURDATE() FROM s");
    $payload = allstat_share_build($pdo, [], ['domain_id' => 1, 'view_source_id' => 51, 'start_date' => $day(6), 'end_date' => $day(0), 'granularity' => 'day']);
    check(count($sec('100 nejdražších')['rows']) === 100 && $sec('100 nejlevnějších')['rows'][0][1] === 'C1', 'nad 200 produktů oba konce srovnání cen');
    $pdo->exec("UPDATE gmc_products SET status = 'disapproved', issues_json = '[{\"code\":\"missing_shipping\",\"attribute\":\"shipping\",\"severity\":\"disapproved\",\"resolution\":\"MERCHANT_ACTION\",\"countries\":[\"CZ\",\"SK\"]}]' WHERE title LIKE 'Cena %'");
    $mcp = json_encode(allstat_mcp_tool_get_report($pdo, [], ['website_id' => 1, 'source_id' => 51, 'start_date' => $day(6), 'end_date' => $day(0)]), JSON_UNESCAPED_UNICODE);
    check(str_contains($mcp, 'prvních 50 z 252') && str_contains($mcp, 'Jsi specialista na produktové feedy') && !str_contains($mcp, 'Report byl zkrácen') && str_contains($mcp, 'merchant_issues'), 'MCP: 250 problémových produktů se vejde i s pokyny a nadpis řekne, kolik chybí (' . mb_strlen($mcp) . ' znaků)');
    $pdo->exec("DELETE FROM gmc_products WHERE product_key LIKE 'C%' AND title LIKE 'Cena %'");
    $pdo->exec("INSERT INTO gmc_product_daily (domain_id, connection_id, metric_date, offer_id, title, marketing_method, currency, conversions, conversion_value) VALUES (1, 51, '" . $day(4) . "', 'KONV', 'Jen konverze', 'ORGANIC', 'CZK', 0.5, 900)");
    $payload = allstat_share_build($pdo, [], ['domain_id' => 1, 'view_source_id' => 51, 'start_date' => $day(6), 'end_date' => $day(0), 'granularity' => 'day']);
    $best = array_column($sec('Nejlepší produkty')['rows'], null, 1);
    check($best['KONV'][4] === '0,50' && str_contains($best['69'][8], '100,00 CZK') && $best['69'][7] === 'skladem', 'produkt jen s konverzí nechybí, zlomek konverze se nezaokrouhlí, cena a dostupnost');
    $pdo->exec("DELETE FROM gmc_product_daily WHERE offer_id = 'KONV'");

    echo "Smazání napojení\n";
    $pdo->exec('DELETE FROM domain_sources WHERE id = 51');
    $pdo->exec("DELETE FROM allstat_settings WHERE setting_key = 'storage.last_maintenance_date'");
    allstat_run_light_maintenance($pdo);
    check((int) $pdo->query('SELECT COUNT(*) FROM gmc_products')->fetchColumn() === 0, 'stav produktů po smazaném napojení zmizí');
    $pdo->exec('DELETE FROM domains WHERE id = 1');
    check((int) $pdo->query('SELECT COUNT(*) FROM gmc_product_daily')->fetchColumn() === 0, 'výkon produktů zmizí s webem');

    $writes = array_filter($calls, static fn (array $c): bool => $c[0] !== 'GET' && !str_ends_with($c[1], '/reports:search'));
    check($writes === [] && count($calls) > 50, 'za celý test ani jedno zapisovací volání (' . count($calls) . ' volání)');
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}

echo "\nHotovo: všechny kontroly prošly.\n";
