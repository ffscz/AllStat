<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/growth-state.php
 * Přehled (Růst kanálů): Seznam Webmaster jako stavový kanál (stránky v indexu ke konci měsíce, ne součet)
 * a karta kanálu napojeného až v rozběhnutém měsíci (ukáže měsíc „zatím“ místo „–“). Stavový kanál se nesmí
 * dostat do souhrnů po dnech a týdnech (detect_changes, týdenní souhrn). Založí dočasnou databázi a na konci ji smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/repository.php';
require_once __DIR__ . '/../lib/growth.php';
require_once __DIR__ . '/../lib/insights.php';
require_once __DIR__ . '/../lib/share.php';
require_once __DIR__ . '/../lib/mcp-tools.php';
require_once __DIR__ . '/../lib/layout.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

date_default_timezone_set('Europe/Prague');
allstat_locale('cs');

$dbName = 'allstat_test_growth_state_' . getmypid();
$root = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo = $root;
    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = " . $pdo->quote($srcDb))->fetchAll() as $t) {
        $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");
    allstat_migrate($pdo);
    $sid = static fn (string $pk): int => (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = " . $pdo->quote($pk))->fetchColumn();
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'E-shop', 'example.org')");
    foreach ([[31, 'seznam_wmt', 'example.org'], [32, 'clarity', 'example.org'], [33, 'bing_wmt', 'example.org']] as [$id, $pk, $label]) {
        $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, property_id, account_label, status, is_enabled, last_sync_at) VALUES (?, 1, ?, 'Test', ?, 'ok', 1, NOW())")
            ->execute([$id, $sid($pk), $label]);
    }
    $put = $pdo->prepare("INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (1, (SELECT source_id FROM domain_sources WHERE id = ?), ?, ?, ?, '', ?)");
    // Seznam: stav indexace jen v některé dny (sync ne každý den). Říjen končí na 350, listopad na 480, prosinec zatím 505.
    foreach (['2026-10-01' => 300, '2026-10-15' => 320, '2026-10-31' => 350, '2026-11-02' => 360, '2026-11-17' => 400, '2026-11-28' => 480, '2026-11-30' => 0, '2026-12-03' => 500, '2026-12-11' => 505] as $d => $v) {
        $put->execute([31, 31, $d, 'indexed', $v]);
        $put->execute([31, 31, $d, 'downloaded', 3900]);
    }
    // Clarity napojená 9. 12.: jen dny rozběhnutého měsíce.
    foreach (['2026-12-09' => 9, '2026-12-10' => 42, '2026-12-11' => 22, '2026-12-12' => 19] as $d => $v) {
        $put->execute([32, 32, $d, 'sessions', $v]);
    }
    // Bing: data v říjnu, celý listopad výpadek, v prosinci zase. Není „nově napojený“, karta nesmí ukázat prosinec.
    for ($i = 1; $i <= 31; $i++) {
        $put->execute([33, 33, sprintf('2026-10-%02d', $i), 'clicks', 2]);
    }
    foreach (['2026-12-10' => 3, '2026-12-11' => 4] as $d => $v) {
        $put->execute([33, 33, $d, 'clicks', $v]);
    }
    $today = new DateTimeImmutable('2026-12-13');

    echo "allstat_get_channel_growth\n";
    $g = allstat_get_channel_growth($pdo, 1, 12, $today);
    $by = [];
    foreach ($g['channels'] as $c) { $by[$c['provider']] = $c; }
    check(isset($by['seznam_wmt']), 'Seznam Webmaster je mezi kanály Přehledu');
    $sz = $by['seznam_wmt'];
    $m = [];
    foreach ($sz['months'] as $e) { $m[$e['ym']] = $e; }
    check($sz['state'] === true && $sz['metric'] === 'Stránky v indexu Seznamu', 'stavový kanál s metrikou stránek v indexu');
    check($m['2026-10']['value'] === 350.0 && $m['2026-11']['value'] === 480.0, 'měsíc = stav k poslednímu dni s daty (350, 480), ne součet');
    check($m['2026-11']['days'] === 4 && $m['2026-11']['partial'] === false, 'stav s daty jen za 4 dny není „neúplný měsíc“; nula 30. 11. (API údaj nevrátilo) stav 480 nepřepíše');
    check(abs($m['2026-11']['mom'] - (480 / 350 - 1)) < 1e-9, 'měsíc/měsíc porovnává stavy (480 proti 350)');
    check($m['2026-09']['value'] === null && $m['2026-09']['rate'] === null, 'měsíc bez dat zůstává prázdný');
    check($sz['current']['value'] === 505.0, 'rozběhnutý prosinec = poslední stav 505');
    check(in_array($sz['growthState'], ['none', 'new', 'up'], true) && ($sz['growth'] === null || $sz['growth'] > 0), 'růst ze stavů nevychází záporný ani nesmyslný');
    $cl = $by['clarity'];
    check($cl['last']['value'] === null && $cl['current']['value'] === 92.0 && $cl['current']['days'] === 4, 'Clarity: listopad bez dat, prosinec zatím 92 relací za 4 dny');
    check($cl['growthState'] === 'none', 'Clarity bez uzavřeného měsíce má „málo dat“');
    check(!array_filter($g['ranked'], static fn (array $c): bool => $c['state']), 'stavový Seznam do žebříčku nejrychleji rostoucích nevstupuje');

    echo "karta Přehledu (views/growth.php)\n";
    $growth = $g;
    $growthChart = allstat_growth_chart_payload($g);
    $data = ['domain' => ['id' => 1, 'url' => 'https://example.org']];
    ob_start();
    include __DIR__ . '/../views/growth.php';
    $html = ob_get_clean();
    check(str_contains($html, 'Relace na webu za prosinec zatím'), 'karta Clarity: popisek rozběhnutého měsíce');
    check((bool) preg_match('~Relace na webu za prosinec zatím</span>.*?<span class="metric-value">92</span>~s', $html), 'karta Clarity ukazuje 92 místo „–“');
    check(str_contains($html, 'Dny s daty za prosinec') && str_contains($html, '4 z 12'), 'karta Clarity: dny s daty za rozběhnutý měsíc');
    check(str_contains($html, 'Kliknutí z Bing hledání za listopad') && !str_contains($html, 'Kliknutí z Bing hledání za prosinec zatím'), 'karta Bingu s výpadkem v listopadu zůstává na listopadu (není nově napojený)');
    check(str_contains($html, 'Seznam Webmaster dává jen stav indexace'), 'Jak se počítá růst: vysvětlení stavového kanálu');
    check((bool) preg_match('~Stránky v indexu Seznamu za listopad</span>.*?<span class="metric-value">480</span>~s', $html), 'karta Seznamu ukazuje stav ke konci listopadu');
    check(str_contains($html, 'U Seznam Webmaster je to počet stránek v indexu ke konci měsíce'), 'tabulka Měsíc po měsíci vysvětluje stavovou hodnotu');
    // Graf Vývoj v čase kreslí jen kanály s daty na začátku období (index 100); Seznam od října tam ještě není.
    check(!array_filter($growthChart['series'], static fn (array $s): bool => $s['color'] === 'seznam'), 'graf: Seznam bez dat na začátku období v grafu není');
    check(str_contains((string) file_get_contents(__DIR__ . '/../views/growth.php'), "'seznam' => 'sz'"), 'graf: Seznam má barvu služby (--src-sz-fg), až v grafu bude');

    echo "souhrny po dnech a týdnech\n";
    $series = allstat_changes_series($pdo, 1, '2026-10-01', '2026-12-12');
    check(!array_filter($series, static fn (array $s): bool => str_starts_with((string) $s['id'], 'c31.')), 'detect_changes: Seznam (stav) mezi řadami není');
    check((bool) array_filter($series, static fn (array $s): bool => str_starts_with((string) $s['id'], 'c32.')), 'detect_changes: Clarity mezi řadami je');

    echo "MCP get_channel_growth a report pro AI\n";
    $r = allstat_mcp_tool_call($pdo, [], 'get_channel_growth', ['website_id' => 1, 'months' => 12]);
    $mc = array_values(array_filter($r['structuredContent']['channels'], static fn (array $c): bool => $c['provider'] === 'seznam_wmt'))[0] ?? null;
    check($mc !== null && $mc['value_kind'] === 'state', 'MCP: Seznam má value_kind state');
    check(str_contains($r['structuredContent']['method'], 'Seznam Webmaster'), 'MCP: metodika vysvětluje Seznam');
    $payload = ['sections' => [], 'recommendations' => []];
    allstat_share_section_growth($pdo, 1, '2026-01-01', '2026-11-30', $payload);
    check((bool) array_filter($payload['sections'], static fn (array $s): bool => str_contains($s['title'], 'u Seznam Webmaster stav ke konci měsíce')), 'report pro AI: tabulka Měsíc po měsíci vysvětluje stav');

    echo "\nVše prošlo.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}
