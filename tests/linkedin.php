<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/linkedin.php
 * LinkedIn proti podvrženému API (žádná síť, žádný token). API vrací denní čísla jen 12 měsíců zpět, starší dny jako nuly
 * a nejstarší dny neúplné: stažení historie nesmí přepsat čísla, která už jsou uložená. Příspěvek, ke kterému nepřišla
 * statistika, si nechá uložená čísla.
 * Potřebuje lokální MySQL, založí si vlastní dočasnou databázi (ALLSTAT_TEST_DSN / _USER / _PASS, výchozí
 * root@127.0.0.1 bez hesla) a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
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

$recipe = allstat_sync_recipe('linkedin_company');
$ago = static fn (string $shift): string => (new DateTimeImmutable('today'))->modify($shift)->format('Y-m-d');
check(allstat_backfill_start_date($recipe['history_months']) === (new DateTimeImmutable('yesterday'))->modify('-12 months')->format('Y-m-d'), 'historie LinkedInu začíná 12 měsíců zpět');
check(allstat_backfill_start_date() === (new DateTimeImmutable('yesterday'))->modify('-16 months')->format('Y-m-d') && !isset(allstat_sync_recipe('meta_ads')['history_months']), 'ostatní zdroje mají dál 16 měsíců');

$dbName = 'allstat_test_linkedin_' . getmypid();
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
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Test', 'example.org')");
    $sid = (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = 'linkedin_company'")->fetchColumn();
    $pdo->exec("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, status, is_enabled) VALUES (1, 1, $sid, 't', '123', 'ok', 1), (2, 1, $sid, 'jiná', '456', 'ok', 1)");
    $connection = $pdo->query('SELECT * FROM domain_sources WHERE id = 1')->fetch();

    // --- podvržený LinkedIn: každý den dotazu, mimo okno nuly ---------------------------------------------------
    $window = $ago('-12 months');
    $value = 5;
    $posts = [];
    $postStats = [];
    $postStatus = 200;
    $GLOBALS['allstat_http_mock'] = static function (string $method, string $url) use (&$value, &$posts, &$postStats, &$postStatus, $window): array {
        $ok = static fn (array $elements): array => ['status' => 200, 'json' => ['elements' => $elements], 'body' => (string) json_encode(['elements' => $elements]), 'headers' => []];
        if (str_contains($url, '/rest/posts?')) { return $ok(str_contains($url, '&start=0&') ? $posts : []); }
        if (preg_match('/&(shares|ugcPosts)=List/', $url)) { return $postStatus === 200 ? $ok($postStats) : ['status' => $postStatus, 'json' => null, 'body' => 'limit', 'headers' => []]; }
        if (!preg_match('/start:(\d+),end:(\d+)/', $url, $m)) { return ['status' => 403, 'json' => null, 'body' => '', 'headers' => []]; }
        $out = [];
        // LinkedIn počítá dny v UTC, takže půlnoc v Praze spadne ještě do předchozího dne.
        for ($t = intdiv((int) $m[1], 86400000) * 86400; $t < (int) $m[2] / 1000; $t += 86400) {
            $v = gmdate('Y-m-d', $t) < $window ? 0 : $value;
            $out[] = ['timeRange' => ['start' => $t * 1000]] + match (true) {
                str_contains($url, 'FollowerStatistics') => ['followerGains' => ['organicFollowerGain' => $v, 'paidFollowerGain' => 0]],
                str_contains($url, 'PageStatistics') => ['totalPageStatistics' => ['views' => ['allPageViews' => ['pageViews' => $v]]]],
                default => ['totalShareStatistics' => ['impressionCount' => $v, 'clickCount' => $v, 'likeCount' => $v, 'shareCount' => $v, 'commentCount' => $v, 'engagement' => $v / 100]],
            };
        }
        return $ok($out);
    };
    $sync = static fn (string $from, string $to): array => allstat_engine_linkedin($pdo, [], $connection, 'TOKEN', $from, $to, $recipe);
    $get = static function (string $date, string $key) use ($pdo): ?float {
        $s = $pdo->prepare('SELECT metric_value FROM provider_metrics_daily WHERE connection_id = 1 AND dimension = "" AND metric_date = ? AND metric_key = ?');
        $s->execute([$date, $key]);
        $v = $s->fetchColumn();
        return $v === false ? null : (float) $v;
    };
    $put = static function (string $date, string $key, float $value, int $connectionId = 1) use ($pdo, $sid): void {
        $pdo->prepare('INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (1, ?, ?, ?, ?, "", ?)')->execute([$sid, $connectionId, $date, $key, $value]);
    };
    $keys = ['impressions', 'clicks', 'likes', 'shares', 'comments', 'engagement_rate', 'page_views', 'new_follows'];

    // --- celá historie jako v 1.7.3: 16 měsíců po měsíčních dávkách ----------------------------------------------
    $old = [$ago('-15 months'), $ago('-13 months'), $ago('-12 months -1 day')];
    $edge = $ago('-11 months');
    $recent = $ago('-9 months');
    foreach ([...$old, $edge, $recent] as $d) { foreach ($keys as $k) { $put($d, $k, 100); } }
    $gap = $ago('-11 months -3 days');
    $put($gap, 'impressions', 70, 2);
    $sinceStart = allstat_backfill_start_date();
    $put((new DateTimeImmutable($sinceStart))->modify('-1 day')->format('Y-m-d'), 'impressions', 100);
    for ($start = $sinceStart; $start !== null; $start = $chunk['next']) { $chunk = allstat_backfill_chunk($start); $sync($chunk['start'], $chunk['end']); }

    foreach ($old as $d) { foreach ($keys as $k) { if ($get($d, $k) !== 100.0) { throw new RuntimeException("den $d mimo okno přepsaný: $k = " . var_export($get($d, $k), true)); } } }
    check(true, 'dny starší než 12 měsíců zůstaly beze změny ve všech osmi metrikách');
    check($get((new DateTimeImmutable($sinceStart))->modify('-1 day')->format('Y-m-d'), 'impressions') === 100.0, 'nepřepsal se ani den před začátkem období (dny LinkedInu jsou v UTC)');
    check($get($ago('-14 months'), 'impressions') === null && $get($ago('-14 months'), 'page_views') === null && $get($ago('-14 months'), 'new_follows') === null, 'den mimo okno, který uložený není, se jako nula nezaloží');
    foreach ($keys as $k) { if ($get($edge, $k) !== 100.0) { throw new RuntimeException('uložený den na kraji okna přepsaný: ' . $k); } }
    check(true, 'uložený den starší než 10 měsíců se nepřepíše');
    check($get($gap, 'impressions') === 5.0 && $get($gap, 'new_follows') === 5.0, 'chybějící den starší než 10 měsíců se doplní, uložený den jiného napojení nevadí');
    check($get($recent, 'impressions') === 5.0 && $get($recent, 'page_views') === 5.0 && $get($recent, 'new_follows') === 5.0, 'novější den se přepíše tím, co LinkedIn vrací dnes');
    $value = 3;
    $sync($ago('-6 days'), $ago('today'));
    check($get($ago('-3 days'), 'impressions') === 3.0 && $get($ago('today'), 'clicks') === 3.0, 'denní synchronizace opravuje posledních 7 dní i směrem dolů');

    // --- příspěvky bez statistiky ---------------------------------------------------------------------------------
    $post = static fn (int $id, string $text): array => ['id' => 'urn:li:share:' . $id, 'commentary' => $text, 'createdAt' => (time() - 86400) * 1000];
    $stat = static fn (int $id, int $v): array => ['share' => 'urn:li:share:' . $id, 'totalShareStatistics' => ['impressionCount' => $v, 'uniqueImpressionsCount' => $v, 'clickCount' => $v, 'likeCount' => $v, 'commentCount' => $v, 'shareCount' => $v]];
    $read = static fn (int $id): array => $pdo->query("SELECT message, impressions, reactions, comments, shares, post_clicks, reach, engagement FROM social_posts WHERE post_id = 'urn:li:share:$id'")->fetch(PDO::FETCH_NUM) ?: [];
    $posts = [$post(1, 'První'), $post(2, 'Druhý')];
    $postStats = [$stat(1, 40), $stat(2, 20)];
    $sync($ago('-6 days'), $ago('today'));
    check(array_map('strval', $read(1)) === ['První', '40', '40', '40', '40', '40', '40', '120'], 'statistika příspěvku se uloží');
    $postStatus = 429;
    $posts = [$post(1, 'První, upravený'), $post(2, 'Druhý'), $post(3, 'Nový')];
    $sync($ago('-6 days'), $ago('today'));
    check(array_map('strval', $read(1)) === ['První, upravený', '40', '40', '40', '40', '40', '40', '120'], 'při vyčerpaném limitu zůstanou čísla příspěvku, text se aktualizuje');
    check((string) $read(3)[1] === '0', 'nový příspěvek bez statistiky se uloží s nulou');
    $postStatus = 200;
    $postStats = [$stat(1, 30), $stat(3, 8)];
    $sync($ago('-6 days'), $ago('today'));
    check((string) $read(1)[1] === '30' && (string) $read(2)[1] === '20' && (string) $read(3)[1] === '8', 'další stažení opraví, co přišlo, a zbytek nechá');
    echo "Hotovo.\n";
} finally {
    unset($GLOBALS['allstat_http_mock']);
    $pdo->exec("DROP DATABASE `$dbName`");
}
