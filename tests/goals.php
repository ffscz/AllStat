<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/goals.php
 * Cíle a tempo plnění (lib/goals.php): rovnoměrné a sezónní tempo, zpoždění dat (Search Console), dny bez dat,
 * stavové metriky, „méně je lépe“, poměry, uzavřené období, izolace webů, ukládání, kopírování na další měsíc,
 * report pro AI (lib/share.php) a MCP get_goals. Dnešek je pevně 10. 12. 2026.
 * Založí si dočasné databáze (struktura podle ALLSTAT_TEST_SOURCE_DB a podle schema.sql) a na konci je smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/repository.php';
require_once __DIR__ . '/../lib/growth.php';
require_once __DIR__ . '/../lib/share.php';
require_once __DIR__ . '/../lib/mcp-tools.php';
require_once __DIR__ . '/../lib/goals.php';
require_once __DIR__ . '/../lib/admin-repository.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

function near(?float $a, float $b, float $eps = 0.01): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

$dbName = 'allstat_test_goals_' . getmypid();
$schemaDb = 'allstat_test_goals_schema_' . getmypid();
$root = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
$root->exec("CREATE DATABASE `$schemaDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo = $root;

    echo "Migrace a schema.sql\n";
    $pdo->exec("USE `$schemaDb`");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND table_schema = " . $pdo->quote($srcDb))->fetchAll() as $t) {
        if ($t['t'] !== 'allstat_goals') {
            $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
        }
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");
    $pdo->exec("INSERT INTO allstat_settings (setting_key, setting_value) VALUES ('schema.version', '2026-12-10.1') ON DUPLICATE KEY UPDATE setting_value = '2026-12-10.1'");
    allstat_migrate($pdo);
    allstat_migrate($pdo);
    check(allstat_table_exists($pdo, 'allstat_goals'), 'migrace z 1.5.10 založí tabulku allstat_goals (i při druhém běhu)');
    $cols = static fn (string $db): array => $root->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'allstat_goals' ORDER BY ORDINAL_POSITION")->fetchAll();
    $keys = static fn (string $db): array => $root->query("SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'allstat_goals' ORDER BY INDEX_NAME, SEQ_IN_INDEX")->fetchAll();
    check($cols($dbName) === $cols($schemaDb) && count($cols($dbName)) === 13 && $keys($dbName) === $keys($schemaDb), 'schema.sql (nová instalace) a migrace dávají stejnou tabulku allstat_goals');
    $fk = $root->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = '$dbName' AND TABLE_NAME = 'allstat_goals' AND REFERENCED_TABLE_NAME = 'domains'")->fetchColumn();
    check($fk === 'CASCADE', 'cíle se smažou se smazaným webem (FK ON DELETE CASCADE)');

    $sid = static fn (string $pk): int => (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = " . $pdo->quote($pk))->fetchColumn();
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Web A', 'a.example.org'), (2, 'Web B', 'b.example.org')");
    $addConn = static function (int $id, int $domainId, string $pk, string $label, ?string $lastSync = null) use ($pdo, $sid): void {
        $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, status, is_enabled, last_sync_at) VALUES (?, ?, ?, ?, ?, 'ok', 1, ?)")
            ->execute([$id, $domainId, $sid($pk), $label, 'p' . $id, $lastSync]);
    };
    $addConn(21, 1, 'google_ads', 'Kampaně A', '2026-12-10 06:00:00');
    $addConn(31, 1, 'facebook_pages', 'Stránka A', '2026-12-10 06:00:00');
    $addConn(41, 2, 'google_ads', 'Kampaně B', '2026-12-10 06:00:00');
    $pdo->prepare("INSERT INTO allstat_settings (setting_key, setting_value) VALUES ('google_ads.currency.21', 'CZK')")->execute();

    $md = $pdo->prepare('INSERT INTO metrics_daily (domain_id, metric_date, visits, new_users, clicks, impressions, conversions, revenue) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE visits = VALUES(visits), new_users = VALUES(new_users), clicks = VALUES(clicks), impressions = VALUES(impressions), conversions = VALUES(conversions), revenue = VALUES(revenue)');
    $pm = $pdo->prepare('INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE metric_value = VALUES(metric_value)');
    $today = new DateTimeImmutable('2026-12-10');
    // Web A: prosinec do 9. 12. (včera) 100 návštěv a 5 klíčových událostí denně. Search Console jen do 7. 12.
    // (zpoždění 2 až 3 dny) a 3. 12. chybí úplně (výpadek): 10 kliknutí a 200 zobrazení denně.
    for ($d = 1; $d <= 9; $d++) {
        $day = sprintf('2026-12-%02d', $d);
        $gsc = $d <= 7 && $d !== 3;
        $md->execute([1, $day, 100, 40, $gsc ? 10 : 0, $gsc ? 200 : 0, 5, 1000]);
    }
    // Web B: desetkrát víc, nesmí se míchat do webu A.
    for ($d = 1; $d <= 9; $d++) {
        $md->execute([2, sprintf('2026-12-%02d', $d), 1000, 400, 100, 2000, 50, 10000]);
    }
    $connections = allstat_goal_connections($pdo, 1);

    $userId = (int) $pdo->query("SELECT id FROM allstat_users ORDER BY id LIMIT 1")->fetchColumn() ?: null;
    $save = static function (int $domainId, string $metric, int $connectionId, string $period, string $target, string $direction = 'auto', string $note = '') use ($pdo, $userId): array {
        return allstat_goal_save($pdo, $domainId, null, ['metric' => $metric, 'connection_id' => $connectionId, 'period' => $period, 'target' => $target, 'direction' => $direction, 'note' => $note], $userId);
    };
    $eval = static function (int $goalId, int $domainId = 1) use ($pdo, $today): array {
        $goal = allstat_goal_get($pdo, $goalId, $domainId);
        if ($goal === null) { throw new RuntimeException('cíl ' . $goalId . ' nenalezen'); }

        return allstat_goal_evaluate($pdo, $goal, allstat_goal_connections($pdo, $domainId), $today);
    };

    echo "Ukládání a vstup\n";
    $visits = $save(1, 'visits', 0, 'month:2026-12', '3 100');
    check($visits['ok'] && $visits['id'] > 0, 'cíl návštěv na prosinec se uloží (číslo s mezerou v tisících)');
    check(!$save(1, 'visits', 0, 'month:2026-12', '5000')['ok'], 'druhý cíl stejné metriky, zdroje a období se odmítne');
    check(!$save(1, 'visits', 0, 'month:2026-13', '5000')['ok'] && !$save(1, 'visits', 0, 'quarter:2026', '5000')['ok'], 'neplatné období se odmítne');
    check(!$save(1, 'visits', 0, 'month:2027-01', '0')['ok'] && !$save(1, 'visits', 0, 'month:2027-01', '-5')['ok'] && !$save(1, 'visits', 0, 'month:2027-01', 'hodně')['ok'], 'nulový, záporný i nečíselný cíl se odmítne');
    check(!$save(1, 'visits', 0, 'month:2027-01', '0,00001')['ok'], 'cíl, který po zaokrouhlení na 4 desetinná místa vyjde 0, se odmítne');
    check(!$save(1, 'ad_spend', 41, 'month:2026-12', '1000')['ok'], 'napojení jiného webu se k cíli nepřipojí');
    check(!$save(1, 'followers', 21, 'month:2026-12', '1000')['ok'], 'metrika, kterou zdroj nemá (sledující u Google Ads), se odmítne');
    check(!$save(1, 'unknown_metric', 0, 'month:2026-12', '1')['ok'], 'neznámá metrika se odmítne');
    $long = $save(1, 'new_users', 0, 'month:2026-12', '1240', 'auto', "Plán\x01  na\tprosinec " . str_repeat('x', 400));
    $g = allstat_goal_get($pdo, $long['id'], 1);
    check($long['ok'] && mb_strlen($g['note']) === ALLSTAT_GOALS_NOTE_LENGTH && str_starts_with($g['note'], 'Plán na prosinec x'), 'poznámka bez řídicích znaků, mezery sloučené, nejvýš 255 znaků');
    check(allstat_goal_get($pdo, $visits['id'], 1)['direction'] === 'up' && allstat_goal_get($pdo, $save(1, 'ad_spend', 21, 'month:2026-12', '10000')['id'], 1)['direction'] === 'down',
        'směr „podle metriky“: návštěvy víc je lépe, útrata za reklamu strop');

    echo "Čísla z formuláře\n";
    check(allstat_goal_format(2.5, 'money', 'EUR') === '2,50 EUR' && allstat_goal_format(1062.4, 'money', 'CZK') === '1 062 Kč' && allstat_goal_format(45.0, 'money', 'CZK') === '45 Kč',
        'částky pod 100 s haléři (2,50 EUR), větší a celé bez desetin');
    check(allstat_goal_parse_number('12 500', 'cs') === 12500.0 && allstat_goal_parse_number("12\u{00A0}500,5", 'cs') === 12500.5, 'mezera i pevná mezera jako oddělovač tisíců');
    check(allstat_goal_parse_number('12,5', 'cs') === 12.5 && allstat_goal_parse_number('12.5', 'cs') === 12.5 && allstat_goal_parse_number('12.500', 'cs') === 12500.0, 'čeština: desetinná čárka i tečka, tečka po trojicích = tisíce');
    check(allstat_goal_parse_number('12,500', 'en') === 12500.0 && allstat_goal_parse_number('2.5', 'en') === 2.5 && allstat_goal_parse_number('2,5', 'en') === 2.5, 'angličtina: čárka po trojicích = tisíce');
    check(allstat_goal_parse_number('1.234,5', 'cs') === 1234.5 && allstat_goal_parse_number('1,234.5', 'cs') === 1234.5 && allstat_goal_parse_number('15 %', 'cs') === 15.0, 'čárka i tečka: desetinná je ta poslední; znak % se ignoruje');
    check(allstat_goal_parse_number('abc') === null && allstat_goal_parse_number('1e5') === null && allstat_goal_parse_number('') === null, 'text není číslo');

    echo "Rovnoměrné tempo\n";
    $ev = $eval($visits['id']);
    check($ev['actual'] === 900.0 && $ev['dataThrough'] === '2026-12-09' && $ev['daysWithData'] === 9, 'skutečnost 900 návštěv za 1. až 9. 12. (dnešek se nepočítá)');
    check($ev['method'] === 'linear' && near($ev['expected'], 900.0) && near($ev['forecast'], 3100.0), 'bez loňských dat rovnoměrně: očekáváno 900, prognóza 3 100');
    check($ev['status'] === 'on_track' && near($ev['progress'], 900 / 3100), 'stav „plní se“, plnění 29 %');
    $evNew = $eval($long['id']);
    check(near($evNew['forecast'], 1240.0) && $evNew['status'] === 'on_track', 'noví uživatelé: prognóza 1 240 = cíl');

    echo "Zpoždění dat a dny bez dat\n";
    $clicks = $save(1, 'search_clicks', 0, 'month:2026-12', '310');
    $ev = $eval($clicks['id']);
    check($ev['dataThrough'] === '2026-12-07' && $ev['daysWithData'] === 6 && $ev['missingDays'] === 1, 'Search Console: data do 7. 12., 6 dní s daty, 1 den výpadek');
    check($ev['actual'] === 60.0 && near($ev['forecast'], 60 / (6 / 31)) && near($ev['expected'], 310 * 6 / 31), 'dny bez dat nejsou nula: prognóza 310 z 6 dní, ne z 9');
    check($ev['status'] === 'on_track', 'zpoždění Search Console nedělá falešné „zaostává“');

    echo "Sezónní tempo\n";
    // Loňský prosinec: první polovina 50 návštěv denně, druhá 150 (Vánoce). Celkem 3 150.
    for ($d = 1; $d <= 31; $d++) {
        $md->execute([1, sprintf('2025-12-%02d', $d), $d <= 15 ? 50 : 150, 10, 5, 100, 1, 100]);
    }
    $ev = $eval($visits['id']);
    $share = 9 * 50 / 3150;
    check($ev['method'] === 'seasonal' && near($ev['expected'], 3100 * $share) && near($ev['forecast'], 900 / $share), 'tvar loňského prosince: očekáváno 443, prognóza 6 300');
    check(near($ev['forecastLinear'], 3100.0) && near($ev['forecastSeasonal'], 6300.0), 'rovnoměrná i sezónní prognóza jsou ve výsledku obě');
    $md->execute([1, '2025-12-20', 0, 0, 0, 0, 0, 0]);
    $ev = $eval($visits['id']);
    check($ev['method'] === 'linear' && $ev['forecastSeasonal'] === null, 'loni chybí den: sezónnost se nepoužije (jen celé loňské období)');
    $md->execute([1, '2025-12-20', 150, 10, 5, 100, 1, 100]);
    // Řídká loňská data (jediný den s hodnotou, zbytek nuly): tvar nic neříká, počítá se rovnoměrně.
    for ($d = 1; $d <= 31; $d++) {
        $md->execute([1, sprintf('2025-12-%02d', $d), $d === 3 ? 5 : 0, 10, 5, 100, 1, 100]);
    }
    $ev = $eval($visits['id']);
    check($ev['method'] === 'linear' && $ev['forecastSeasonal'] === null && near($ev['forecast'], 3100.0), 'loni nenulový jediný den: sezónnost se nepoužije, prognóza rovnoměrně 3 100');
    for ($d = 1; $d <= 31; $d++) {
        $md->execute([1, sprintf('2025-12-%02d', $d), $d <= 15 ? 50 : 150, 10, 5, 100, 1, 100]);
    }

    echo "Poměry\n";
    $cr = $save(1, 'conversion_rate', 0, 'month:2026-12', '4');
    $ev = $eval($cr['id']);
    check($ev['method'] === 'ratio' && near($ev['actual'], 5.0) && $ev['status'] === 'on_track', 'konverzní poměr 45 ÷ 900 = 5 % proti cíli 4 % plní se');
    check($ev['expected'] === 4.0 && $ev['forecast'] === $ev['actual'], 'u poměru je očekávaný stav cíl a prognóza skutečnost');

    echo "Reklama: méně je lépe a dny bez kampaně\n";
    $ads = $sid('google_ads');
    $pm->execute([1, $ads, 21, '2026-12-02', 'cost', '', 1000]);
    $pm->execute([1, $ads, 21, '2026-12-05', 'cost', '', 1000]);
    $pm->execute([1, $ads, 21, '2026-12-02', 'conversion_value', '', 10000]);
    $pm->execute([1, $ads, 21, '2026-12-02', 'conversions', '', 4]);
    $pm->execute([1, $ads, 21, '2026-12-02', 'cost', 'campaign:X', 999999]); // rozpad: nesmí se přičíst
    $pm->execute([2, $sid('google_ads'), 41, '2026-12-02', 'cost', '', 50000]); // jiný web
    $spendId = (int) $pdo->query("SELECT id FROM allstat_goals WHERE domain_id = 1 AND metric = 'ad_spend'")->fetchColumn();
    $ev = $eval($spendId);
    check($ev['actual'] === 2000.0 && $ev['currency'] === 'CZK', 'útrata 2 000 Kč: jen souhrnné řádky napojení, bez rozpadu a bez cizího webu');
    check($ev['dataThrough'] === '2026-12-09' && $ev['daysWithData'] === 9, 'dny bez kampaně jsou nuly do dne poslední synchronizace (ne výpadek)');
    check($ev['direction'] === 'down' && $ev['status'] === 'on_track' && near($ev['forecast'], 2000 * 31 / 9), 'strop 10 000 Kč: prognóza 6 889 Kč, stav „v limitu“');
    check(allstat_goal_status_label($ev['status'], 'down') === 'V' . "\u{00A0}" . 'limitu' && allstat_goal_status_tone($ev['status']) === 'tone-up', 'u stropu jiná slova stavu, zelená');
    $pdo->prepare('UPDATE allstat_goals SET target_value = 6000 WHERE id = ?')->execute([$spendId]);
    check($eval($spendId)['status'] === 'behind', 'strop 6 000 Kč: prognóza nad stropem, „hrozí překročení“');
    $pdo->prepare('UPDATE allstat_goals SET target_value = 1500 WHERE id = ?')->execute([$spendId]);
    check($eval($spendId)['status'] === 'missed', 'strop 1 500 Kč: překročený už teď, ne až po konci měsíce');
    $pno = $save(1, 'ad_pno', 21, 'month:2026-12', '25');
    $ev = $eval($pno['id']);
    check(near($ev['actual'], 20.0) && $ev['direction'] === 'down' && $ev['status'] === 'on_track', 'PNO 2 000 ÷ 10 000 = 20 % pod stropem 25 %');
    $cpa = $save(1, 'ad_cpa', 21, 'month:2026-12', '400');
    check($eval($cpa['id'])['status'] === 'behind' && near($eval($cpa['id'])['actual'], 500.0), 'cena za konverzi 500 Kč nad stropem 400 Kč');
    $pm->execute([1, $ads, 21, '2026-11-10', 'cost', '', 800]); // listopad: útrata bez jediné konverze
    $cpaNov = $save(1, 'ad_cpa', 21, 'month:2026-11', '400');
    $ev = $eval($cpaNov['id']);
    check($ev['zeroBase'] && $ev['actual'] === null && $ev['status'] === 'missed', 'cena za konverzi s útratou a bez konverzí: „překročeno“, ne „bez dat“');
    $ev = allstat_goal_evaluate($pdo, allstat_goal_get($pdo, $cpaNov['id'], 1), $connections, new DateTimeImmutable('2026-11-20'));
    check($ev['zeroBase'] && $ev['status'] === 'behind', 'v běžícím měsíci útrata bez konverzí: „hrozí překročení“');
    // Sezónnost reklamy: loňské pokrytí se posuzuje podle klíče metriky, ne podle jiných klíčů napojení.
    $pm->execute([1, $ads, 21, '2025-11-01', 'cost', '', 100]);
    $pm->execute([1, $ads, 21, '2026-01-05', 'cost', '', 100]);
    for ($d = 5; $d <= 31; $d++) {
        $pm->execute([1, $ads, 21, sprintf('2025-12-%02d', $d), 'clicks', '', 10]);
    }
    $adClicks = $save(1, 'ad_clicks', 21, 'month:2026-12', '500');
    check($eval($adClicks['id'])['method'] === 'linear', 'kliknutí na reklamy loni až od 5. 12.: sezónnost se nepoužije, i když útrata loni byla celý měsíc');
    $roas = $save(1, 'ad_roas', 21, 'month:2026-12', '4');
    check(near($eval($roas['id'])['actual'], 5.0) && $eval($roas['id'])['status'] === 'on_track', 'ROAS 5× nad cílem 4×');
    // Bez poslední synchronizace se poslední den bere z dat (5. 12.).
    $pdo->exec('UPDATE domain_sources SET last_sync_at = NULL WHERE id = 21');
    check($eval($spendId)['dataThrough'] === '2026-12-05', 'bez synchronizace platí poslední den s řádkem');
    $pdo->exec("UPDATE domain_sources SET last_sync_at = '2026-12-10 06:00:00' WHERE id = 21");

    echo "Stavové metriky\n";
    $fb = $sid('facebook_pages');
    foreach (['2026-11-20' => 990, '2026-11-30' => 1000, '2026-12-05' => 1050, '2026-12-09' => 1080] as $day => $v) {
        $pm->execute([1, $fb, 31, $day, 'followers_total', '', $v]);
    }
    $fol = $save(1, 'followers', 31, 'month:2026-12', '1310');
    $ev = $eval($fol['id']);
    check($ev['actual'] === 1080.0 && $ev['base'] === 1000.0 && $ev['baseDate'] === '2026-11-30', 'sledující: poslední stav 1 080, nesčítá se; základ 1 000 z 30. 11.');
    check(near($ev['expected'], 1000 + 310 * 9 / 31) && near($ev['forecast'], 1000 + 80 / (9 / 31)) && $ev['method'] === 'state', 'přímka od základu: očekáváno 1 090, prognóza 1 276');
    check($ev['status'] === 'behind', 'tempo nestačí: „zaostává“');
    $pdo->prepare('UPDATE allstat_goals SET target_value = 1050 WHERE id = ?')->execute([$fol['id']]);
    check($eval($fol['id'])['status'] === 'achieved', 'stav nad cílem: „splněno“ hned');
    $pdo->exec("DELETE FROM provider_metrics_daily WHERE connection_id = 31 AND metric_date = '2026-11-30'");
    $ev = $eval($fol['id']);
    check($ev['base'] === 990.0 && $ev['baseDate'] === '2026-11-20', 'základ z posledního snímku před obdobím se skutečným datem snímku (20. 11.)');
    $pm->execute([1, $fb, 31, '2026-11-30', 'followers_total', '', 1000]);

    echo "Uzavřené a budoucí období, smazané napojení\n";
    for ($d = 1; $d <= 30; $d++) {
        $md->execute([1, sprintf('2026-11-%02d', $d), 100, 40, 10, 200, 5, 1000]);
    }
    $nov = $save(1, 'visits', 0, 'month:2026-11', '2500');
    $ev = $eval($nov['id']);
    check($ev['final'] && $ev['status'] === 'achieved' && $ev['actual'] === 3000.0, 'listopad uzavřený: 3 000 ≥ 2 500, „splněno“');
    $pdo->prepare('UPDATE allstat_goals SET target_value = 4000 WHERE id = ?')->execute([$nov['id']]);
    check($eval($nov['id'])['status'] === 'missed', 'listopad pod cílem: „nesplněno“');
    // Search Console za 29. a 30. 11. nedorazila: do 7. 12. listopad ještě běží, pak se uzavře podle skutečnosti.
    $md->execute([1, '2026-11-29', 100, 40, 0, 0, 5, 1000]);
    $md->execute([1, '2026-11-30', 100, 40, 0, 0, 5, 1000]);
    $novClicks = $save(1, 'search_clicks', 0, 'month:2026-11', '290');
    $ev = allstat_goal_evaluate($pdo, allstat_goal_get($pdo, $novClicks['id'], 1), $connections, new DateTimeImmutable('2026-12-05'));
    check(!$ev['final'] && $ev['status'] === 'on_track' && $ev['dataThrough'] === '2026-11-28', '5. 12.: listopad čeká na data, prognóza 300 ≥ 290');
    $ev = $eval($novClicks['id']);
    check($ev['final'] && $ev['status'] === 'missed' && $ev['actual'] === 280.0 && $ev['forecast'] === 280.0, '10. 12.: listopad uzavřený bez posledních dvou dní, rozhoduje skutečnost 280 < 290');
    $jan = $save(1, 'visits', 0, 'month:2027-01', '3000');
    check($eval($jan['id'])['status'] === 'upcoming', 'leden 2027: „ještě nezačalo“');
    $pdo->exec("INSERT INTO allstat_goals (domain_id, metric, connection_id, period_type, period_start, target_value, direction) VALUES (1, 'ad_clicks', 999, 'month', '2026-12-01', 100, 'up')");
    $orphan = (int) $pdo->lastInsertId();
    check($eval($orphan)['status'] === 'no_source', 'cíl smazaného napojení: „chybí napojení“');
    $year = $save(1, 'visits', 0, 'year:2026', '36500');
    $ev = $eval($year['id']);
    check($ev['periodDays'] === 365 && $ev['actual'] === 3900.0 && $ev['status'] !== 'no_data', 'roční cíl sčítá všechny dny roku s daty');
    // Roční cíl řídké metriky: loni objednávky jen každý pátý den (20 % dní), ale v každém měsíci, na jaře víc.
    // Tvar po měsících: sezónní tempo se použije, uvnitř měsíce rovnoměrně.
    $conv = $pdo->prepare('INSERT INTO metrics_daily (domain_id, metric_date, visits, new_users, clicks, impressions, conversions, revenue) VALUES (1, ?, 100, 0, 0, 0, ?, 0)
        ON DUPLICATE KEY UPDATE conversions = VALUES(conversions)');
    for ($d = new DateTimeImmutable('2025-01-01'); $d <= new DateTimeImmutable('2025-12-31'); $d = $d->modify('+1 day')) {
        $m = (int) $d->format('n');
        $conv->execute([$d->format('Y-m-d'), ((int) $d->format('z')) % 5 === 0 ? ($m >= 3 && $m <= 6 ? 10 : 2) : 0]);
    }
    $yearConv = $save(1, 'key_events', 0, 'year:2026', '500');
    $ev = $eval($yearConv['id']);
    check($ev['method'] === 'seasonal', 'roční cíl řídké metriky (loni 20 % dní s objednávkou): sezónní tempo po měsících, ne rovnoměrně');
    $w = allstat_goal_seasonal_weights($pdo, 1, allstat_goal_source_ctx(allstat_goal_metrics()['key_events'], null), 'key_events', new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));
    check($w !== null && (abs($w['2026-04-01'] - $w['2026-04-30']) < 1e-12 && $w['2026-04-01'] > $w['2026-01-01']), 'uvnitř měsíce stejná váha, jaro víc než leden');
    $pdo->prepare('DELETE FROM allstat_goals WHERE id = ?')->execute([$yearConv['id']]);

    echo "Přehled (karta Plnění cílů)\n";
    $dash = allstat_goals_dashboard($pdo, 1, $today);
    $ids = array_map(static fn (array $e): int => $e['goal']['id'], $dash['items']);
    check(!in_array($orphan, $ids, true) && !in_array($nov['id'], $ids, true) && !in_array($jan['id'], $ids, true), 'jen prosinec a rok 2026, bez cíle smazaného napojení');
    check(in_array($year['id'], $ids, true) && $dash['items'][count($dash['items']) - 1]['goal']['period_type'] === 'year', 'roční cíl je až za měsíčními');
    check(allstat_goals_dashboard($pdo, 2, $today)['items'] === [], 'web B bez cílů: karta prázdná');
    $conns = static fn (array $d): array => array_values(array_unique(array_map(static fn (array $e): int => $e['goal']['connection_id'], $d['items'])));
    check(allstat_goal_ads_connection_ids($pdo, 1) === [21] && allstat_goal_ads_connection_ids($pdo, 2) === [41], 'reklamní napojení webu (Google Ads), Facebook ne, cizí web ne');
    check($conns(allstat_goals_dashboard($pdo, 1, $today, [21])) === [21], 'Reklamy a detail Google Ads: jen cíle reklamního účtu, bez cílů webu a Facebooku');
    check($conns(allstat_goals_dashboard($pdo, 1, $today, [31])) === [31], 'detail Facebooku: jen cíle té stránky');
    check(allstat_goals_dashboard($pdo, 1, $today, [41])['items'] === [] && allstat_goals_dashboard($pdo, 1, $today, [])['items'] === [], 'napojení cizího webu ani prázdný seznam nic neukážou');

    echo "Izolace webů\n";
    $b = $save(2, 'visits', 0, 'month:2026-12', '31000');
    check($b['ok'] && $eval($b['id'], 2)['actual'] === 9000.0, 'web B počítá jen svoje návštěvy');
    check(allstat_goal_get($pdo, $b['id'], 1) === null && !allstat_goal_delete($pdo, $b['id'], 1), 'cíl webu B nejde načíst ani smazat přes web A');
    $upd = allstat_goal_save($pdo, 1, $b['id'], ['metric' => 'visits', 'connection_id' => 0, 'period' => 'month:2026-10', 'target' => '1', 'direction' => 'auto'], $userId);
    check(!$upd['ok'] && allstat_goal_get($pdo, $b['id'], 2)['target'] === 31000.0, 'cíl webu B nejde upravit přes web A');
    check(!array_filter(allstat_goals_for_domain($pdo, 1), static fn (array $g): bool => $g['domain_id'] !== 1), 'seznam cílů webu A neobsahuje cíle webu B');

    echo "Kopírování na další měsíc\n";
    $decCount = (int) $pdo->query("SELECT COUNT(*) FROM allstat_goals WHERE domain_id = 1 AND period_type = 'month' AND period_start = '2026-12-01'")->fetchColumn();
    $copy = allstat_goals_copy_month($pdo, 1, '2026-12-01', $userId);
    check($copy['target'] === '2027-01-01' && $copy['copied'] === $decCount - 2 && $copy['skipped'] === 1 && $copy['orphaned'] === 1 && $copy['limited'] === 0,
        'na leden se zkopíruje ' . ($decCount - 2) . ' cílů, návštěvy tam už byly, cíl smazaného napojení se nekopíruje');
    check((float) $pdo->query("SELECT target_value FROM allstat_goals WHERE domain_id = 1 AND metric = 'visits' AND period_start = '2027-01-01'")->fetchColumn() === 3000.0, 'existující lednový cíl zůstal beze změny');
    $again = allstat_goals_copy_month($pdo, 1, '2026-12-01', $userId);
    check($again['copied'] === 0 && $again['skipped'] === $decCount - 1 && $again['orphaned'] === 1, 'druhé kopírování nic nezdvojí');
    check((int) $pdo->query("SELECT COUNT(*) FROM allstat_goals WHERE domain_id = 2 AND period_start = '2027-01-01'")->fetchColumn() === 0, 'kopírování webu A nesahá na web B');

    echo "Report pro AI\n";
    $payload = ['meta' => [], 'sections' => [], 'recommendations' => []];
    allstat_share_section_goals($pdo, 1, 0, 'overview', '2026-12-01', '2026-12-09', $payload);
    $sec = array_values(array_filter($payload['sections'], static fn (array $s): bool => str_starts_with($s['title'], 'Plnění cílů')))[0] ?? null;
    check($sec !== null && count($sec['rows']) >= $decCount && isset($payload['meta']['poznamka_cile']), 'přehled: sekce Plnění cílů se všemi cíli období a poznámkou k metodice');
    $flat = json_encode($sec, JSON_UNESCAPED_UNICODE);
    check(!str_contains($flat, 'Chybí napojení') && str_contains($flat, 'podle tvaru stejného období loni'), 'bez cíle smazaného napojení, s metodou prognózy');
    $recs = $payload['recommendations'];
    check((bool) array_filter($recs, static fn (array $r): bool => $r['level'] === 'warn' && str_contains($r['title'], 'Cena za konverzi'))
        && (bool) array_filter($recs, static fn (array $r): bool => $r['level'] === 'bad' && str_contains($r['title'], 'Útrata za reklamu')), 'strop v ohrožení a překročený strop jsou v doporučeních');
    $limited = allstat_goals_overlapping($pdo, 1, '2026-12-01', '2026-12-09', null, $today, true, 3);
    check(count($limited) === 3 && !array_filter($limited, static fn (array $e): bool => $e['status'] === 'no_source'), 'report: limit a vynechání cílů smazaného napojení ještě před vyhodnocením');
    $payload = ['meta' => [], 'sections' => [], 'recommendations' => []];
    allstat_share_section_goals($pdo, 1, 21, 'google_ads', '2026-12-01', '2026-12-09', $payload);
    $rows = $payload['sections'][0]['rows'] ?? [];
    check($rows && !array_filter($rows, static fn (array $r): bool => !str_contains($r[0], 'Kampaně A')), 'detail zdroje: jen cíle toho napojení');
    $payload = ['meta' => [], 'sections' => [], 'recommendations' => []];
    allstat_share_section_goals($pdo, 2, 0, 'growth', '2025-12-01', '2026-11-30', $payload);
    check(count($payload['sections']) === 1 && str_contains(json_encode($payload['sections'][0], JSON_UNESCAPED_UNICODE), 'prosinec 2026'), 'růst kanálů: i rozběhnutý měsíc za oknem uzavřených měsíců');
    check(str_contains(allstat_share_to_md(['title' => 'T', 'instructions' => '', 'meta' => ['poznamka_cile' => 'x'], 'sections' => [], 'recommendations' => []]), 'Poznámka k cílům'), 'poznámka k cílům má v Markdownu český popisek');

    echo "MCP get_goals\n";
    $r = allstat_mcp_tool_call($pdo, [], 'get_goals', ['website_id' => 1, 'period' => '2026-12']);
    check($r !== null && empty($r['isError']) && $r['structuredContent']['goals_total'] === $decCount + 1, 'period=2026-12: prosincové cíle a roční cíl 2026');
    $first = $r['structuredContent']['goals'][0];
    check(isset($first['status'], $first['expected'], $first['forecast'], $first['data_through'], $first['method']) && str_contains($r['content'][0]['text'], '| Metrika |'), 'výsledek má stav, očekávaný stav, prognózu a tabulku');
    check(!empty(allstat_mcp_tool_call($pdo, [], 'get_goals', ['website_id' => 1, 'period' => '2026-13'])['isError'])
        && !empty(allstat_mcp_tool_call($pdo, [], 'get_goals', ['website_id' => 999])['isError']), 'neplatné období a neznámý web vrátí chybu');
    $rb = allstat_mcp_tool_call($pdo, [], 'get_goals', ['website_id' => 2, 'period' => 'all']);
    check($rb['structuredContent']['goals_total'] === 1, 'web B vidí jen svůj cíl');
    check(str_contains((string) json_encode(allstat_mcp_tool_definitions(), JSON_UNESCAPED_UNICODE), 'get_goals'), 'get_goals je v seznamu nástrojů');

    echo "Smazání webu\n";
    allstat_delete_domain($pdo, null, 2);
    check((int) $pdo->query('SELECT COUNT(*) FROM allstat_goals WHERE domain_id = 2')->fetchColumn() === 0, 'se smazaným webem zmizí i jeho cíle');

    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
    $root->exec("DROP DATABASE IF EXISTS `$schemaDb`");
}
