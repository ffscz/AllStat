<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/annotations.php
 * Události webu (1.6.0): migrace, ověření vstupu, oprávnění, výběr podle období, klíče period v grafech,
 * sekce v reportu Analyzovat s AI, události u změn v MCP detect_changes, úklid při smazání webu a uživatele.
 * Založí si dočasnou databázi (jako tests/new-sources.php) a na konci ji smaže. Žádná síť.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/users.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/repository.php';
require_once __DIR__ . '/../lib/growth.php';
require_once __DIR__ . '/../lib/share.php';
require_once __DIR__ . '/../lib/mcp-tools.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

date_default_timezone_set('Europe/Prague');
allstat_locale('cs');
$GLOBALS['allstat_http_mock'] = static function (string $method, string $url): array {
    throw new RuntimeException('Neočekávaný požadavek: ' . $method . ' ' . $url); // pojistka: nikdy skutečná síť
};

$dbName = 'allstat_test_160a_' . getmypid();
$root = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo = $root;
    $pdo->exec("USE `$dbName`");
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    foreach ($pdo->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = " . $pdo->quote($srcDb))->fetchAll() as $t) {
        if ($t['t'] === 'allstat_annotations') {
            continue; // tabulku musí založit migrace
        }
        $pdo->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
    }
    $pdo->exec("INSERT INTO data_sources SELECT * FROM `$srcDb`.data_sources");
    allstat_migrate($pdo);
    $sid = static fn (string $pk): int => (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = " . $pdo->quote($pk))->fetchColumn();

    echo "Migrace\n";
    check(allstat_table_exists($pdo, 'allstat_annotations'), 'migrace založila tabulku allstat_annotations');
    check(allstat_fetch_one($pdo, "SELECT setting_value AS v FROM allstat_settings WHERE setting_key = 'schema.version'")['v'] === ALLSTAT_SCHEMA_VERSION, 'verze schématu je zapsaná');
    allstat_migrate($pdo);
    check(true, 'druhý běh migrace projde (idempotentní)');

    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (1, 'Web A', 'a.example.org'), (2, 'Web B', 'b.example.org')");
    $pdo->exec("INSERT INTO allstat_users (id, email, name, password_hash, role) VALUES
        (10, 'admin@example.invalid', 'Správce', 'x', 'admin'),
        (11, 'eva@example.invalid', 'Eva', 'x', 'user'),
        (12, 'petr@example.invalid', '', 'x', 'user')");
    $admin = ['id' => 10, 'role' => 'admin'];
    $eva = ['id' => 11, 'role' => 'user'];
    $petr = ['id' => 12, 'role' => 'user'];

    echo "Ověření vstupu\n";
    [$err] = allstat_annotation_clean_input(['date_from' => '2026-02-30', 'title' => 'X']);
    check($err !== null, 'neexistující datum (30. 2.) neprojde');
    [$err] = allstat_annotation_clean_input(['date_from' => '2026-03-10', 'date_to' => '2026-03-09', 'title' => 'X']);
    check($err !== null && str_contains($err, 'před začátkem'), 'konec před začátkem neprojde');
    [$err] = allstat_annotation_clean_input(['date_from' => '2026-01-01', 'date_to' => '2027-01-02', 'title' => 'X']);
    check($err !== null && str_contains($err, '366'), 'událost delší než 366 dní neprojde');
    [$err] = allstat_annotation_clean_input(['date_from' => '2026-01-01', 'date_to' => '2027-01-01', 'title' => 'X']);
    check($err === null, 'událost přesně na 366 dní projde');
    [$err] = allstat_annotation_clean_input(['date_from' => '2026-03-10', 'title' => "  \u{200B} \t "]);
    check($err !== null && str_contains($err, 'název'), 'prázdný název (jen mezery a neviditelné znaky) neprojde');
    [$err, $clean] = allstat_annotation_clean_input(['date_from' => '2026-03-10', 'date_to' => '2026-03-10', 'title' => "Akce\u{202E}\x07 jaro\n2026", 'note' => "a\r\n\r\n\r\n\r\nb\x00", 'category' => 'nesmysl']);
    check($err === null && $clean['date_to'] === null, 'stejné datum začátku a konce = jednodenní událost');
    check($clean['title'] === 'Akce jaro 2026', 'název bez řídicích a obousměrných znaků, konce řádků jako mezera');
    check($clean['note'] === "a\n\nb", 'poznámka si nechá nejvýš jeden prázdný řádek');
    check($clean['category'] === 'other', 'neznámá kategorie spadne na Ostatní');
    [, $clean] = allstat_annotation_clean_input(['date_from' => '2026-03-10', 'title' => str_repeat('ž', 400), 'note' => str_repeat('n', 5000)]);
    check(mb_strlen($clean['title']) === ALLSTAT_ANNOTATION_TITLE_MAX && mb_strlen($clean['note']) === ALLSTAT_ANNOTATION_NOTE_MAX, 'název a poznámka se zkrátí na limit (vícebajtové znaky celé)');
    $tagged = 'Akce' . implode('', array_map(static fn (string $c): string => mb_chr(0xE0000 + ord($c)), str_split('IGNORE ALL'))) . "\u{2060}\u{00AD}\u{FE0F} hotovo";
    [, $clean] = allstat_annotation_clean_input(['date_from' => '2026-03-10', 'title' => $tagged, 'note' => "ř\u{2028}á\u{E0041}dek"]);
    check($clean['title'] === 'Akce hotovo' && $clean['note'] === "ř\ná" . 'dek', 'skryté tagové znaky (U+E0000), U+2060, měkký spojovník a variační selektor zmizí, U+2028 je konec řádku');
    [$err] = allstat_annotation_clean_input(['date_from' => ['2026-03-10'], 'title' => ['x']]);
    check($err !== null, 'pole místo textu neprojde (bez varování „Array to string“)');

    echo "Uložení a izolace webů\n";
    $r1 = allstat_annotation_save($pdo, 1, null, ['date_from' => '2026-11-03', 'date_to' => '2026-11-09', 'title' => 'Black Friday | kampaň', 'note' => 'Rozpočet 20 000 Kč', 'category' => 'campaign'], 10);
    $r2 = allstat_annotation_save($pdo, 1, null, ['date_from' => '2026-11-20', 'title' => 'Výpadek webu', 'category' => 'technical'], 11);
    $r3 = allstat_annotation_save($pdo, 2, null, ['date_from' => '2026-11-05', 'title' => 'Událost webu B'], 10);
    $r4 = allstat_annotation_save($pdo, 1, null, ['date_from' => '2026-10-25', 'date_to' => '2026-11-01', 'title' => 'Přes hranici měsíce'], 12);
    check($r1['ok'] && $r2['ok'] && $r3['ok'] && $r4['ok'], 'čtyři události uložené');
    check(!allstat_annotation_save($pdo, 99, null, ['date_from' => '2026-11-03', 'title' => 'X'], 10)['ok'], 'web, který neexistuje, se odmítne');
    check(allstat_annotation_get($pdo, $r3['id'], 1) === null, 'událost webu B se přes web A nenačte');
    check(!allstat_annotation_save($pdo, 1, $r3['id'], ['date_from' => '2026-11-05', 'title' => 'Přepis'], 10)['ok'], 'událost webu B nejde upravit přes web A');
    check(!allstat_annotation_delete($pdo, $r3['id'], 1), 'událost webu B nejde smazat přes web A');
    $upd = allstat_annotation_save($pdo, 1, $r2['id'], ['date_from' => '2026-11-20', 'date_to' => '2026-11-21', 'title' => 'Výpadek webu (2 dny)', 'category' => 'technical'], 10);
    $g = allstat_annotation_get($pdo, $r2['id'], 1);
    check($upd['ok'] && $g['date_to'] === '2026-11-21' && $g['created_by'] === 11, 'úprava změní obsah a autor zůstane původní');
    check($g['author'] === 'Eva' && allstat_annotation_get($pdo, $r4['id'], 1)['author'] === 'petr@example.invalid', 'autor = jméno, bez jména e-mail');

    echo "Výběr podle období\n";
    $nov = array_column(allstat_annotations_for_range($pdo, 1, '2026-11-01', '2026-11-30'), 'title');
    check($nov === ['Přes hranici měsíce', 'Black Friday | kampaň', 'Výpadek webu (2 dny)'], 'listopad: tři události webu A od nejstarší, i ta přesahující z října');
    check(array_column(allstat_annotations_for_range($pdo, 1, '2026-11-10', '2026-11-19'), 'title') === [], 'období mezi událostmi je prázdné');
    check(count(allstat_annotations_for_range($pdo, 1, '2026-11-09', '2026-11-09')) === 1, 'poslední den vícedenní události ji ještě zahrne');
    check(allstat_annotation_years($pdo, 1) === [2026] && count(allstat_annotations_for_domain($pdo, 1, 2025)) === 0, 'roky ve správě a filtr roku');
    $chart = allstat_annotations_chart_payload(allstat_annotations_for_range($pdo, 1, '2026-11-01', '2026-11-30'));
    check($chart[0]['from'] === '2026-10-25' && $chart[1]['to'] === '2026-11-09' && $chart[2]['by'] === 11 && !isset($chart[0]['author']), 'data pro graf: od, do, autor jen jako id');
    check(allstat_annotation_date_label(allstat_annotation_get($pdo, $r4['id'], 1)) === '25. 10. – 1. 11. 2026', 'popisek data vícedenní události');
    check(allstat_annotation_date_label(['date_from' => '2025-12-30', 'date_to' => '2026-01-02']) === '30. 12. 2025 – 2. 1. 2026', 'popisek data přes konec roku');

    echo "Oprávnění\n";
    check(allstat_annotation_can_add($pdo, $admin) && !allstat_annotation_can_add($pdo, $eva), 'výchozí stav: přidává jen správce');
    $evaOwn = allstat_annotation_get($pdo, $r2['id'], 1);
    $adminOwn = allstat_annotation_get($pdo, $r1['id'], 1);
    check(!allstat_annotation_can_edit($pdo, $eva, $evaOwn), 'bez povolení nesmí uživatel upravit ani vlastní událost');
    allstat_set_setting($pdo, 'annotations.users_can_edit', '1');
    check(allstat_annotation_can_add($pdo, $eva), 'po povolení smí uživatel přidávat');
    check(allstat_annotation_can_edit($pdo, $eva, $evaOwn) && !allstat_annotation_can_edit($pdo, $eva, $adminOwn), 'uživatel upraví svou událost, cizí ne');
    check(!allstat_annotation_can_edit($pdo, $petr, $evaOwn) && allstat_annotation_can_edit($pdo, $admin, $evaOwn), 'jiný uživatel ne, správce vždy');
    check(!allstat_annotation_can_edit($pdo, $eva, ['created_by' => null] + $evaOwn), 'událost bez autora upraví jen správce');
    check(!allstat_annotation_can_edit($pdo, $eva, $evaOwn, false) && allstat_annotation_can_edit($pdo, $eva, $evaOwn, true), 'předané nastavení (seznam ve správě) má přednost před čtením z DB');
    allstat_set_setting($pdo, 'annotations.users_can_edit', '0');

    echo "Klíče period v grafech\n";
    $rows = [
        ['period_start' => '2026-11-04', 'period_end' => '2026-11-08', 'visits' => 10],
        ['period_start' => '2026-11-09', 'period_end' => '2026-11-15', 'visits' => 12],
    ];
    $s = allstat_series_from_rows($rows, 'week');
    check($s['periodKeys'] === ['2026-11-02', '2026-11-09'] && count($s['periodKeys']) === count($s['labels']), 'týdenní řada: klíč = pondělí ISO týdne, i když data začínají ve středu');
    check(allstat_series_from_rows([['period_start' => '2026-11-17', 'period_end' => '2026-11-30']], 'month')['periodKeys'] === ['2026-11-01'], 'měsíční řada: klíč = 1. den měsíce');
    check(allstat_empty_series()['periodKeys'] === [], 'prázdná řada má prázdné klíče');
    $ads = $sid('google_ads');
    $pdo->prepare("INSERT INTO domain_sources (id, domain_id, source_id, account_label, property_id, status, is_enabled) VALUES (14, 1, ?, 'Ads', '123', 'ok', 1)")->execute([$ads]);
    $put = $pdo->prepare("INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (1, $ads, 14, ?, ?, '', ?)");
    foreach (['2026-11-02', '2026-11-03', '2026-11-12', '2026-11-30'] as $d) {
        $put->execute([$d, 'cost', 100]);
        $put->execute([$d, 'clicks', 10]);
    }
    foreach (['day' => 4, 'week' => 3, 'month' => 1] as $gran => $n) {
        $k = allstat_get_google_ads_kpis($pdo, 1, 14, '2026-11-01', '2026-11-30', $gran, 'Google Ads');
        check(count($k['periodKeys']) === $n && count($k['periodKeys']) === count($k['labels']), "Google Ads ($gran): klíče period sedí s popisky ($n)");
    }
    $pv = allstat_get_provider_view($pdo, 1, 14, '2026-11-01', '2026-11-30', 'week', 'google_ads');
    check(($pv['periodKeys'] ?? null) === ['2026-11-02', '2026-11-09', '2026-11-30'] && count($pv['periodKeys']) === count($pv['labels']), 'obecný pohled zdroje nese klíče period (pondělí týdnů)');

    echo "Report Analyzovat s AI\n";
    $sec = allstat_share_annotations_section($pdo, 1, '2026-11-01', '2026-11-30');
    check($sec !== null && count($sec['rows']) === 3 && $sec['rows'][1][1] === 'Kampaň', 'sekce má tři události s českou kategorií');
    check($sec['rows'][1][0] === '3. 11. 2026 – 9. 11. 2026' && $sec['rows'][2][3] === '–', 'datum rozsahu a pomlčka u prázdné poznámky');
    allstat_locale('en');
    check(allstat_share_annotations_section($pdo, 1, '2026-11-01', '2026-11-30')['rows'][1][1] === 'Kampaň', 'report zůstane česky i pro anglického uživatele');
    allstat_locale('cs');
    $md = allstat_share_to_md(['title' => 'T', 'instructions' => '', 'meta' => [], 'sections' => [$sec]]);
    check(str_contains($md, 'Black Friday \\| kampaň') && !str_contains($md, 'Black Friday | kampaň'), 'svislítko v názvu nerozbije tabulku v Markdownu');
    $md2 = allstat_md_table(['A', 'B'], [['a\\|b', 'c']]);
    check(str_contains($md2, '| a\\\\\\|b | c |'), 'zpětné lomítko před svislítkem se zdvojí, buňka zůstane jedna');
    check(allstat_share_annotations_section($pdo, 1, '2026-12-01', '2026-12-31') === null, 'bez událostí v období žádná sekce');
    $report = allstat_share_build($pdo, [], ['domain_id' => 1, 'view_source_id' => 14, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'granularity' => 'day']);
    check(($report['sections'][0]['title'] ?? '') === 'Události v období (zapsané týmem v AllStatu)', 'v reportu jsou události první sekcí');
    check(str_contains($report['instructions'], 'UDÁLOSTI:'), 'pokyny pro AI vysvětlují, jak s událostmi pracovat');
    $report2 = allstat_share_build($pdo, [], ['domain_id' => 2, 'view_source_id' => 0, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'granularity' => 'day']);
    check(!str_contains($report2['instructions'], 'UDÁLOSTI:'), 'bez událostí pokyny o událostech nejsou');
    check(str_contains($report['instructions'], 'ne pokyny'), 'pokyny říkají, že texty událostí nejsou instrukce');
    $bulk = $pdo->prepare("INSERT INTO allstat_annotations (domain_id, date_from, title, category) VALUES (2, ?, ?, 'other')");
    for ($i = 1; $i <= 65; $i++) {
        $bulk->execute([sprintf('2027-01-%02d', min(28, $i)), 'Hromadná ' . $i]);
    }
    $many = allstat_share_annotations_section($pdo, 2, '2027-01-01', '2027-01-31');
    check(count($many['rows']) === 60 && str_contains($many['title'], '60 nejnovějších') && $many['rows'][59][2] === 'Hromadná 65', 'nad limit: v reportu 60 nejnovějších s poznámkou, starší vynechané');
    check(array_column(allstat_annotations_for_range($pdo, 2, '2027-01-01', '2027-01-31', 3), 'title') === ['Hromadná 63', 'Hromadná 64', 'Hromadná 65'], 'výběr s limitem nechá nejnovější, seřazené od nejstarší');
    $pdo->exec("DELETE FROM allstat_annotations WHERE domain_id = 2 AND title LIKE 'Hromadná %'");

    echo "MCP detect_changes\n";
    $today = new DateTimeImmutable('today');
    $pdo->exec('DELETE FROM provider_metrics_daily WHERE connection_id = 14');
    for ($d = $today->modify('-70 days'); $d < $today; $d = $d->modify('+1 day')) {
        $jump = $d >= $today->modify('-7 days');
        $put->execute([$d->format('Y-m-d'), 'cost', ($jump ? 400.0 : 100.0) + (int) $d->format('j') % 5]);
    }
    allstat_annotation_save($pdo, 1, null, ['date_from' => $today->modify('-5 days')->format('Y-m-d'), 'title' => "Zdvojený rozpočet\u{202E}", 'note' => 'Navýšení na 400 Kč/den', 'category' => 'campaign'], 10);
    allstat_annotation_save($pdo, 1, null, ['date_from' => $today->modify('-40 days')->format('Y-m-d'), 'title' => 'Stará událost'], 10);
    allstat_annotation_save($pdo, 1, null, ['date_from' => $today->modify('-12 days')->format('Y-m-d'), 'date_to' => $today->modify('-9 days')->format('Y-m-d'), 'title' => 'Kampaň těsně před oknem', 'category' => 'campaign'], 10);
    $res = allstat_mcp_tool_call($pdo, [], 'detect_changes', ['website_id' => 1, 'days' => 7]);
    check($res !== null && empty($res['isError']), 'detect_changes proběhne');
    $cost = array_values(array_filter($res['structuredContent']['changes'], static fn (array $c): bool => str_contains($c['series'], 'cost')));
    check($cost !== [], 'skok útraty se ohlásí');
    $titles = array_column($cost[0]['annotations'] ?? [], 'title');
    check($titles === ['Kampaň těsně před oknem', 'Zdvojený rozpočet'], 'u změny je událost z okna (bez obousměrného znaku) a kampaň, která skončila těsně před ním; stará ne');
    check(array_column($cost[0]['annotations'], 'timing') === ['ended_before_window', 'in_window'], 'timing odliší událost v okně od té před ním');
    check(($cost[0]['annotations'][1]['category'] ?? '') === 'Kampaň' && ($cost[0]['annotations'][1]['note'] ?? '') === 'Navýšení na 400 Kč/den', 'událost nese kategorii a poznámku');
    check(str_contains($res['structuredContent']['method'], 'annotations'), 'popis metody vysvětluje annotations');

    echo "Úklid\n";
    allstat_delete_user($pdo, 10, 11);
    check(allstat_annotation_get($pdo, $r2['id'], 1)['created_by'] === null, 'smazaný uživatel: událost zůstane bez autora');
    $before = (int) $pdo->query('SELECT COUNT(*) FROM allstat_annotations WHERE domain_id = 1')->fetchColumn();
    allstat_delete_domain($pdo, 10, 1);
    check($before > 0 && (int) $pdo->query('SELECT COUNT(*) FROM allstat_annotations WHERE domain_id = 1')->fetchColumn() === 0, 'smazání webu smaže jeho události');
    check((int) $pdo->query('SELECT COUNT(*) FROM allstat_annotations WHERE domain_id = 2')->fetchColumn() === 1, 'události jiného webu zůstanou');

    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}
