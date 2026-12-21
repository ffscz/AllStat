<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Souhrn napojených služeb v Reportech: stav (sledující) je poslední známý, průměr se váží, poměr se dělá ze součtů
 * a jen počty se sčítají přes dny. Čísla musí být stejná jako na přehledu. Potřebuje lokální MySQL, založí si vlastní
 * dočasnou databázi (ALLSTAT_TEST_DSN / _USER / _PASS, výchozí root@127.0.0.1 bez hesla) a na konci ji smaže.
 */
// Jen soubory, které načítá admin/reports.php (přes _bootstrap.php): širší sada by zakryla chybějící require.
foreach (['helpers', 'database', 'migrations', 'auth', 'users', 'admin-repository', 'annotations', 'repository'] as $lib) {
    require_once __DIR__ . '/../lib/' . $lib . '.php';
}

function check(bool $ok, string $what): void
{
    if (!$ok) { throw new RuntimeException('FAILED: ' . $what); }
    echo "  ok  $what\n";
}

$dbName = 'allstat_test_' . bin2hex(random_bytes(4));
$pdo = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($srcDb))->fetchAll() as $t) {
        $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");
    allstat_migrate($pdo);
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Test', 'example.org')");

    $sources = array_column($pdo->query('SELECT provider_key, id FROM data_sources')->fetchAll(), 'id', 'provider_key');
    $insert = $pdo->prepare('INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (1, ?, ?, ?, ?, ?, ?)');
    $put = static fn (string $provider, int $id, string $date, string $key, float $value, string $dimension = ''): bool => $insert->execute([$sources[$provider], $id, $date, $key, $dimension, $value]);
    $seed = static function (int $id, string $provider, string $label, array $days) use ($pdo, $sources, $put): void {
        $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, status, is_enabled) VALUES (?, 1, ?, ?, ?, 'ok', 1)")
            ->execute([$id, $sources[$provider], $label, 'p' . $id]);
        foreach ($days as $date => $metrics) {
            foreach ($metrics as $key => $value) { $put($provider, $id, $date, $key, $value); }
        }
    };
    $seed(1, 'clarity', 'Web', [
        '2026-10-05' => ['sessions' => 100, 'scroll_depth' => 40, 'active_time' => 30, 'pages_per_session' => 1.5],
        '2026-10-06' => ['sessions' => 300, 'scroll_depth' => 80, 'active_time' => 90, 'pages_per_session' => 2.5],
    ]);
    $seed(2, 'linkedin_company', 'Profil', [
        '2026-10-05' => ['followers_total' => 860, 'impressions' => 100, 'likes' => 4, 'engagement_rate' => 4],
        '2026-10-06' => ['followers_total' => 866, 'impressions' => 300, 'likes' => 4, 'engagement_rate' => 1.33],
    ]);
    $seed(3, 'youtube', 'Profil', [
        '2026-10-05' => ['followers_total' => 50, 'views_total' => 13000, 'views' => 10, 'watch_time_min' => 10, 'avg_view_duration' => 60],
        '2026-10-06' => ['followers_total' => 51, 'views_total' => 13227, 'views' => 30, 'watch_time_min' => 90, 'avg_view_duration' => 180],
    ]);
    $seed(4, 'meta_ads', 'Reklamy', [
        '2026-10-05' => ['spend' => 100, 'impressions' => 1000, 'clicks' => 10, 'conversions' => 1, 'conversion_value' => 500],
        '2026-10-06' => ['spend' => 300, 'impressions' => 1000, 'clicks' => 30, 'conversions' => 3, 'conversion_value' => 700],
    ]);
    $seed(5, 'facebook_pages', '', ['2026-10-06' => ['followers_total' => 1200, 'video_view_time' => 7500000]]);
    $seed(6, 'seznam_wmt', 'Seznam', ['2026-10-05' => ['indexed' => 200], '2026-10-06' => ['indexed' => 210]]);
    $seed(7, 'leadhub', 'E-maily', ['2026-10-05' => ['emails_sent' => 1000, 'delivered' => 900, 'subscribers' => 5000], '2026-10-06' => ['emails_sent' => 500, 'delivered' => 500, 'subscribers' => 5010]]);
    $seed(8, 'google_ads', 'Google', ['2026-10-05' => ['cost' => 100, 'impressions' => 1000, 'clicks' => 10], '2026-10-06' => ['cost' => 100, 'impressions' => 3000, 'clicks' => 30]]);
    // Mimo období a rozpad podle kampaně: do souhrnu nepatří.
    $put('clarity', 1, '2026-10-07', 'sessions', 9999);
    $put('meta_ads', 4, '2026-10-05', 'campaign_spend', 100, 'Podzim');
    // Každý další zdroj aspoň s jedním číslem, které opravdu ukládá: stránka nesmí spadnout u žádného. GA4 a Search Console mají vlastní tabulky.
    $rest = array_diff(array_keys($sources), ['clarity', 'linkedin_company', 'youtube', 'meta_ads', 'facebook_pages', 'seznam_wmt', 'leadhub', 'google_ads', 'ga4', 'gsc']);
    foreach (array_values($rest) as $i => $provider) {
        $seed(20 + $i, $provider, $provider, ['2026-10-05' => match ($provider) {
            'woocommerce' => ['orders' => 2, 'revenue' => 1000],
            'google_merchant' => ['clicks' => 5, 'product_clicks' => 5, 'impressions' => 200, 'feed_eligible' => 30],
            'ecomail' => ['emails_sent' => 10, 'delivered' => 10],
            'microsoft_ads', 'openai_ads', 'tiktok_ads' => ['cost' => 10, 'impressions' => 100, 'clicks' => 1],
            'instagram_business' => ['reach' => 7, 'views' => 9],
            default => ['impressions' => 7],
        }]);
    }

    $services = array_column(allstat_get_service_totals($pdo, 1, '2026-10-05', '2026-10-06'), null, 'connection_id');
    $shown = static fn (int $id): array => array_map(static fn (string $v): string => str_replace("\u{a0}", ' ', $v), array_column($services[$id]['rows'], 'value', 'key'));
    check(count($services) === 8 + count($rest), 'každé napojení má vlastní dlaždici, i když se dvě jmenují stejně (zdrojů: ' . count($services) . ')');
    check($services[2]['provider_key'] === 'linkedin_company' && $services[3]['provider_key'] === 'youtube', 'stejně pojmenovaný LinkedIn a YouTube se nespojí');

    $clarity = $shown(1);
    check($clarity['sessions'] === '400', 'Clarity: návštěvy se sčítají, den mimo období ne');
    check($clarity['scroll_depth'] === '70,0 %' && $clarity['pages_per_session'] === '2,25', 'Clarity: hloubka posunu a stránky na relaci jsou průměr vážený návštěvami');
    check($clarity['active_time'] === allstat_duration_label(75), 'Clarity: aktivní čas je vážený průměr, ne součet');
    check($shown(2)['followers_total'] === '866', 'LinkedIn: sledující jsou poslední stav, ne součet dní');
    check($shown(2)['impressions'] === '400' && !isset($shown(2)['engagement_rate']), 'LinkedIn: zobrazení se sčítají a denní míra zapojení se nesčítá');
    check($shown(3)['views_total'] === '13 227' && $shown(3)['followers_total'] === '51', 'YouTube: zhlédnutí celkem a odběratelé jsou poslední stav');
    check($shown(3)['views'] === '40' && $shown(3)['avg_view_duration_derived'] === allstat_duration_label(150), 'YouTube: průměrná doba je sledovaný čas dělený zhlédnutími');
    check($shown(4)['spend'] === '400' && $shown(4)['conversions'] === '4' && $shown(4)['roas'] === '3,00×', 'Meta Ads: součty a návratnost ze součtů');
    check($shown(5)['followers_total'] === '1 200' && $shown(5)['video_view_time'] === '2 h 5 min', 'Facebook: doba sledování v hodinách, ne v milisekundách');
    check($services[5]['source_name'] === $services[5]['provider_name'], 'napojení bez názvu se jmenuje podle služby');
    check($shown(6)['indexed'] === '210', 'Seznam: počet stránek v indexu je poslední stav');
    check($shown(7)['emails_sent'] === '1 500' && $shown(7)['subscribers'] === '5 010', 'e-maily: odeslané se sčítají, odběratelé jsou poslední stav');
    check($shown(8)['cost'] === '200' && $shown(8)['clicks'] === '40', 'Google Ads: útrata a kliknutí se sčítají');
    $byProvider = array_column($services, 'connection_id', 'provider_key');
    check($shown($byProvider['woocommerce'])['orders'] === '2' && $shown($byProvider['google_merchant'])['ctr'] === '2,50 %', 'e-shop a Merchant Center: objednávky a míra prokliku ze součtů');
    check(allstat_get_service_totals($pdo, 1, '2025-01-01', '2025-01-31') === [], 'bez dat v období není žádná dlaždice');

    echo "Reports tests passed.\n";
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
}
