<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/meta-ads.php
 * Meta Ads proti podvržené Metě (žádná síť, žádný token): jeden nákup se počítá jednou, měsíc se stáhne celý,
 * kampaně a sestavy se stejným názvem se sčítají a chybějící reklama v odpovědi nesmaže uložená čísla.
 * Potřebuje lokální MySQL, založí si vlastní dočasnou databázi (ALLSTAT_TEST_DSN / _USER / _PASS, výchozí
 * root@127.0.0.1 bez hesla) a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/migrations.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

/** [typ => hodnota] → tvar, ve kterém Meta vrací actions a action_values. */
function actions(array $values): array
{
    return array_map(static fn (string $type, $value): array => ['action_type' => $type, 'value' => (string) $value], array_keys($values), $values);
}

// --- konverze: každá událost jednou -------------------------------------------------------------------
$recipe = allstat_sync_recipe('meta_ads');
$parse = static fn (array $actions, array $values = []): array => allstat_meta_parse_actions(['actions' => actions($actions), 'action_values' => actions($values)], $recipe['conversion_actions'], $recipe['value_actions']);
$one = ['purchase' => 1, 'omni_purchase' => 1, 'offsite_conversion.fb_pixel_purchase' => 1, 'onsite_web_purchase' => 1, 'web_in_store_purchase' => 1];
$p = $parse($one, array_map(static fn (): float => 500.0, $one));
check($p['conversions'] === 1.0 && $p['conversion_value'] === 500.0, 'jeden nákup uvedený pod pěti typy je jedna konverze s hodnotou 500, ne násobek');
$p = $parse(['omni_purchase' => 5, 'offsite_conversion.fb_pixel_purchase' => 3, 'onsite_conversion.purchase' => 2], ['omni_purchase' => 100, 'offsite_conversion.fb_pixel_purchase' => 60]);
check($p['conversions'] === 5.0 && $p['conversion_value'] === 100.0, 'má přednost souhrnný typ omni_purchase');
$p = $parse(['offsite_conversion.fb_pixel_purchase' => 3, 'onsite_conversion.purchase' => 2], ['offsite_conversion.fb_pixel_purchase' => 60, 'onsite_conversion.purchase' => 40]);
check($p['conversions'] === 5.0 && $p['conversion_value'] === 100.0, 'bez souhrnného typu se sečtou nákupy na webu a na Facebooku');
$p = $parse(['lead' => 4, 'offsite_conversion.fb_pixel_lead' => 3, 'onsite_conversion.lead_grouped' => 1, 'purchase' => 2, 'link_click' => 90, 'video_view' => 7]);
check($p['conversions'] === 6.0 && $p['aware']['link_click'] === 90.0 && $p['aware']['video_view'] === 7.0, 'různé události se sčítají, kliknutí a přehrání mezi konverze nepatří');
check($parse(['submit_application_total' => 2, 'subscribe' => 1, 'start_trial_total' => 1, 'complete_registration' => 3, 'omni_complete_registration' => 3])['conversions'] === 7.0, 'žádost, odběr, zkušební verze a registrace se počítají každá jednou');
check($parse([])['conversions'] === 0.0 && allstat_meta_parse_actions(['actions' => 'x'], $recipe['conversion_actions'], $recipe['value_actions'])['conversions'] === 0.0, 'chybějící a nečitelné pole je nula');

$dbName = 'allstat_test_meta_ads_' . getmypid();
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
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Test', 'example.org')");
    $sid = (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = 'meta_ads'")->fetchColumn();
    $pdo->exec("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, api_base_url, status, is_enabled) VALUES (1, 1, $sid, 't', 'act_1', 'https://graph.example.test/v25.0', 'ok', 1), (2, 1, $sid, 'jiný účet', 'act_2', 'https://graph.example.test/v25.0', 'ok', 1)");
    $connection = $pdo->query('SELECT * FROM domain_sources WHERE id = 1')->fetch();

    // --- podvržená Meta: stránkuje jako skutečná, bez limitu 25 řádků ------------------------------------------
    $data = [];     // úroveň nebo rozpad => řádky
    $broken = [];   // úroveň => od kterého řádku vrací chybu
    $usage = 0;
    $GLOBALS['allstat_http_mock'] = static function (string $method, string $url) use (&$data, &$broken, &$usage): array {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $ok = static fn (array $json): array => ['status' => 200, 'json' => $json, 'body' => (string) json_encode($json), 'headers' => ['x-app-usage' => json_encode(['call_count' => $usage])]];
        if (!str_ends_with((string) parse_url($url, PHP_URL_PATH), '/insights')) { return $ok(['currency' => 'CZK']); }
        $key = $q['breakdowns'] ?? $q['level'];
        $after = (int) ($q['after'] ?? 0);
        if (isset($broken[$key]) && $after >= $broken[$key]) { return ['status' => 500, 'json' => null, 'body' => 'chyba', 'headers' => []]; }
        $limit = (int) ($q['limit'] ?? 25);
        $json = ['data' => array_slice($data[$key] ?? [], $after, $limit)];
        if ($after + $limit < count($data[$key] ?? [])) {
            $json['paging'] = ['next' => preg_replace('/&after=\d+/', '', $url) . '&after=' . ($after + $limit)];
        }

        return $ok($json);
    };
    $sync = static fn (string $from, string $to): array => allstat_engine_meta_graph($pdo, [], $connection, 'TOKEN', $from, $to, $recipe);
    $sum = static fn (string $key, string $where = '1'): float => (float) $pdo->query('SELECT COALESCE(SUM(metric_value), 0) FROM provider_metrics_daily WHERE connection_id = 1 AND metric_key = ' . $pdo->quote($key) . ' AND ' . $where)->fetchColumn();
    $dims = static fn (string $key, string $date): array => array_map('floatval', $pdo->query('SELECT dimension, metric_value FROM provider_metrics_daily WHERE connection_id = 1 AND metric_key = ' . $pdo->quote($key) . ' AND metric_date = ' . $pdo->quote($date) . ' ORDER BY dimension')->fetchAll(PDO::FETCH_KEY_PAIR));
    $row = static fn (string $date, int $impressions, float $spend, array $more = []): array => ['date_start' => $date, 'impressions' => (string) $impressions, 'spend' => (string) $spend, 'clicks' => '2', 'reach' => (string) $impressions] + $more;

    // --- celý měsíc a víc než 500 řádků -----------------------------------------------------------------
    $days = array_map(static fn (int $i): string => sprintf('2026-07-%02d', $i), range(1, 31));
    $data['account'] = array_map(static fn (string $d): array => $row($d, 200, 20.0, ['actions' => actions($one), 'action_values' => actions(array_map(static fn (): int => 500, $one))]), $days);
    $data['ad'] = [];
    foreach ($days as $d) {
        foreach (range(1, 20) as $i) { $data['ad'][] = $row($d, 10, 1.0, ['ad_name' => 'Reklama ' . $i, 'inline_link_clicks' => '1', 'video_thruplay_watched_actions' => actions(['video_view' => 3])]); }
    }
    $stats = $sync('2026-07-01', '2026-07-31');
    check($sum('spend') === 620.0 && (int) $pdo->query("SELECT COUNT(DISTINCT metric_date) FROM provider_metrics_daily WHERE metric_key = 'spend'")->fetchColumn() === 31, 'účet má všech 31 dní, ne jen prvních 25');
    check($sum('conversions') === 31.0 && $sum('conversion_value') === 15500.0, 'jeden nákup denně = 31 konverzí po 500');
    check($sum('ad_spend') === 620.0 && $sum('ad_link_clicks') === 620.0 && $sum('ad_thruplays') === 1860.0, 'reklamy se stáhnou i z druhé stránky (620 řádků)');
    check(!str_contains($stats['summary'], 'nestažené'), 'souhrn nehlásí chybu');
    $usage = 95;
    $error = '';
    try { $sync('2026-07-01', '2026-07-31'); } catch (RuntimeException $e) { $error = $e->getMessage(); }
    check(str_contains($error, 'rate limit'), 'ochrana limitu Mety platí dál');
    $usage = 0;

    // --- stejné názvy ----------------------------------------------------------------------------------
    $pdo->exec("INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (1, $sid, 2, '2026-10-19', 'adset_spend', 'Povědomí', 1), (1, $sid, 1, '2026-10-18', 'adset_spend', 'Povědomí', 5)");
    $data = [
        'account' => [$row('2026-10-19', 300, 193.62)],
        'campaign' => [$row('2026-10-19', 200, 100, ['campaign_name' => 'Běžná']), $row('2026-10-19', 100, 93.62, ['campaign_name' => 'Druhá'])],
        'adset' => [$row('2026-10-19', 100, 77.49, ['adset_name' => 'Povědomí', 'actions' => actions(['lead' => 1])]), $row('2026-10-19', 120, 80.13, ['adset_name' => 'Povědomí', 'actions' => actions(['lead' => 2])]), $row('2026-10-19', 80, 36, ['adset_name' => 'povedomí'])],
        'age' => [['date_start' => '2026-10-19', 'age' => '25-34', 'impressions' => '300']],
    ];
    $sync('2026-10-19', '2026-10-19');
    check(round($sum('adset_spend', "metric_date = '2026-10-19'"), 2) === round(77.49 + 80.13 + 36, 2), 'útrata sestav se stejným názvem se sečte');
    check($sum('adset_conversions', "metric_date = '2026-10-19'") === 3.0, 'jejich konverze také');
    $sync('2026-10-19', '2026-10-19');
    check(round($sum('adset_spend', "metric_date = '2026-10-19'"), 2) === round($sum('spend', "metric_date = '2026-10-19'"), 2), 'opakovaná synchronizace čísla nezdvojí, sestavy sedí s účtem');
    check($dims('adset_spend', '2026-10-18') === ['Povědomí' => 5.0] && (float) $pdo->query('SELECT metric_value FROM provider_metrics_daily WHERE connection_id = 2')->fetchColumn() === 1.0, 'jiné dny a jiný účet se nemění');
    check($dims('ads_age', '2026-10-19') === ['25-34' => 300.0], 'věkové skupiny se uloží');

    // --- přejmenování a reklama, kterou Meta přestala vracet -------------------------------------------------
    $data['campaign'][1]['campaign_name'] = 'Druhá, nový název';
    $sync('2026-10-19', '2026-10-19');
    check($dims('campaign_spend', '2026-10-19') === ['Běžná' => 100.0, 'Druhá, nový název' => 93.62], 'přejmenovaná kampaň nezůstane podruhé pod starým názvem');
    $data['campaign'] = [$row('2026-10-19', 210, 101, ['campaign_name' => 'Běžná'])];
    $sync('2026-10-19', '2026-10-19');
    check($dims('campaign_spend', '2026-10-19') === ['Běžná' => 101.0, 'Druhá, nový název' => 93.62], 'kampaň, která v odpovědi chybí (archivovaná), si uloženou útratu nechá');
    $data['campaign'] = [];
    $sync('2026-10-19', '2026-10-19');
    check($sum('campaign_spend') === 194.62, 'prázdná odpověď úrovně nic nesmaže');

    // --- chyba na druhé stránce ---------------------------------------------------------------------------
    $data['ad'] = array_map(static fn (int $i): array => $row('2026-07-01', 1, 9.0, ['ad_name' => 'Nová ' . $i]), range(1, 600));
    $broken = ['ad' => 500];
    $stats = $sync('2026-07-01', '2026-10-19');
    check($sum('ad_spend') === 620.0 && !array_filter(array_keys($dims('ad_spend', '2026-07-01')), static fn (string $n): bool => str_starts_with($n, 'Nová')), 'chyba uprostřed stránkování nezapíše půlku reklam');
    check(str_contains($stats['summary'], 'nestažené') && str_contains($stats['summary'], 'ad'), 'souhrn řekne, která úroveň chybí');
    $broken = ['account' => 0];
    $error = '';
    try { $sync('2026-10-19', '2026-10-19'); } catch (RuntimeException $e) { $error = $e->getMessage(); }
    check(str_contains($error, 'HTTP 500'), 'chyba účtu zastaví synchronizaci');

    echo "Meta Ads tests passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    $exit = 1;
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
}
exit($exit ?? 0);
