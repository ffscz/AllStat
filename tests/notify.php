<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/notify.php
 * Generátory zpráv (lib/notify-generators.php): výběr upozornění a připomínek, problémy napojení, neobvyklé změny
 * s událostmi, termín a obsah týdenního souhrnu v jazyce příjemce, odeslání přes frontu a zapojení do cronu.
 * Nic nejde do sítě: odeslání převezme $GLOBALS['allstat_delivery_mock']. Založí dočasnou databázi a na konci ji smaže
 * (ALLSTAT_TEST_SOURCE_DB tu není potřeba, schéma je ze schema.sql a migrací).
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/notify-generators.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

date_default_timezone_set('Europe/Prague');
allstat_locale('cs');

$config = ['app' => ['name' => 'AllStat', 'base_path' => '/', 'locale' => 'cs'], 'security' => ['encryption_key' => 'test-key-only-for-tests-0123456789']];
$sent = [];
$GLOBALS['allstat_delivery_mock'] = static function (array $profile, array $envelope) use (&$sent): array {
    $sent[] = $envelope;

    return ['ok' => true, 'error' => '', 'retry' => false];
};
$GLOBALS['allstat_dns_mock'] = static fn (string $host): array => throw new RuntimeException('Neočekávaný překlad DNS: ' . $host);

echo "Výběr upozornění a připomínek\n";
$health = ['key' => 'conn:7:failing', 'kind' => 'failing'];
$change = ['key' => 'change:web.visits:down', 'kind' => 'change'];
$r = allstat_notify_alerts_select([1 => [$health, $change]], [], '2026-12-14', [1]);
check(count($r['send'][1]) === 2 && $r['state'][1]['conn:7:failing'] === ['first' => '2026-12-14', 'last' => '2026-12-14'] && !$r['send'][1][0]['reminder'], 'nový problém i změna se pošlou a zapamatují');
$r2 = allstat_notify_alerts_select([1 => [$health, $change]], $r['state'], '2026-12-15', [1]);
check(($r2['send'][1] ?? []) === [] && $r2['state'] === $r['state'], 'druhý den se stejný problém neposílá');
$r3 = allstat_notify_alerts_select([1 => [$health]], $r['state'], '2026-12-21', [1]);
check(count($r3['send'][1]) === 1 && $r3['send'][1][0]['reminder'] && $r3['send'][1][0]['first_sent'] === '2026-12-14'
    && $r3['state'][1]['conn:7:failing'] === ['first' => '2026-12-14', 'last' => '2026-12-21'], 'po týdnu přijde připomenutí s datem prvního ohlášení');
$r4 = allstat_notify_alerts_select([1 => []], $r['state'], '2026-12-16', [1]);
check(!isset($r4['state'][1]['conn:7:failing']) && isset($r4['state'][1]['change:web.visits:down']), 'vyřešený problém napojení se zapomene, změna se pamatuje dál');
$r5 = allstat_notify_alerts_select([1 => [$health]], $r4['state'], '2026-12-17', [1]);
check(count($r5['send'][1]) === 1 && !$r5['send'][1][0]['reminder'], 'když se vyřešený problém vrátí, přijde hned jako nový');
$r6 = allstat_notify_alerts_select([1 => [$change]], $r4['state'], '2026-12-18', [1]);
check(($r6['send'][1] ?? []) === [], 'změna, která kolísá kolem prahu, se do týdne nepošle znovu');
$r7 = allstat_notify_alerts_select([], $r['state'], '2026-12-15', [2]);
check(!isset($r7['state'][1]), 'web bez odběru ze stavu vypadne');
$behind = ['key' => 'goal:5:behind', 'kind' => 'goal'];
$g1 = allstat_notify_alerts_select([1 => [$behind]], [], '2026-12-14', [1]);
$g2 = allstat_notify_alerts_select([1 => []], $g1['state'], '2026-12-15', [1]);
$g3 = allstat_notify_alerts_select([1 => [$behind]], $g2['state'], '2026-12-16', [1]);
check(count($g1['send'][1]) === 1 && isset($g2['state'][1]['goal:5:behind']) && ($g3['send'][1] ?? []) === [], 'cíl, který kolísá kolem prognózy, se do týdne nepošle znovu');
$missed = ['key' => 'goal:6:missed', 'kind' => 'goal', 'once' => true];
$m1 = allstat_notify_alerts_select([1 => [$missed]], [], '2026-12-01', [1]);
$m2 = allstat_notify_alerts_select([1 => [$missed]], $m1['state'], '2026-12-09', [1]);
check(count($m1['send'][1]) === 1 && ($m2['send'][1] ?? []) === [] && isset($m2['state'][1]['goal:6:missed']), 'nesplněný cíl přijde jednou, bez připomínek');

$big = [1 => ['conn:1:failing' => ['first' => '2026-12-01', 'last' => '2026-12-01']]];
for ($i = 0; $i < 300; $i++) {
    $big[2]['change:c' . $i . '.clicks:up'] = ['first' => '2026-12-01', 'last' => sprintf('2026-12-%02d', 1 + $i % 20)];
}
$fit = allstat_notify_state_fit($big, 5000);
check(allstat_notify_state_fit($r['state']) === $r['state'] && strlen((string) json_encode($fit, JSON_UNESCAPED_UNICODE)) <= 5000
    && isset($fit[1]['conn:1:failing']) && count($fit[2]) < 300 && min(array_column($fit[2], 'last')) > '2026-12-01', 'velký stav se zkrátí o nejstarší změny, problémy napojení zůstanou');

echo "Pravidla cronu, srovnání a hlášky\n";
$plan = static fn (bool $batch, bool $done, bool $synced, int $hour, string $day = ''): ?array => allstat_notify_cron_plan($batch, $done, $synced, $hour, $day, '2026-12-14');
check($plan(false, true, true, 3) === ['alerts' => true, 'partial' => false] && $plan(false, true, false, 3, '2026-12-14')['alerts'], 'bez dávek upozornění po každém běhu');
check($plan(true, false, true, 3) === null && $plan(true, true, true, 3, '2026-12-14')['alerts'] && !$plan(true, true, false, 4, '2026-12-14')['alerts'], 'dávky: nic, dokud sync dne běží; upozornění po běhu, který ho dokončil, pak už ne');
check($plan(true, false, true, 12) === ['alerts' => true, 'partial' => true] && !$plan(true, false, true, 13, '2026-12-14')['alerts'], 'dávky, které za den nedoběhnou: od poledne jednou upozornění z neúplných dat');
check(allstat_notify_compare(['visits' => 300, 'gaDays' => 3], ['visits' => 700, 'gaDays' => 7], ['visits' => 280, 'gaDays' => 3], 'visits', 'gaDays') === ' (+7,1 % proti loňsku)','neúplný týden se s úplným nesrovnává, se stejně dlouhým ano');
check(allstat_notify_clean_note("cron chyba: HTTP 500\n  https://graph.example.org/v1/me?access_token=TAJNE") === 'HTTP 500 [adresa]'
    && allstat_notify_clean_note('Limit API: zkus později') === 'Limit API: zkus později', 'hláška bez předpony běhu a bez adres s tokenem');

echo "Termín týdenního souhrnu\n";
$period = static fn (string $at): array => allstat_notify_weekly_period(new DateTimeImmutable($at));
$isDue = static fn (int $day, string $at): bool => allstat_notify_weekly_is_due($day, new DateTimeImmutable($at));
check($period('2026-12-14 06:00') === ['start' => '2026-12-07', 'end' => '2026-12-13', 'key' => 'weekly:2026-W50'] && $period('2026-12-18 09:00')['key'] === 'weekly:2026-W50', 'souhrn je vždy za minulý týden (pondělí až neděle), i když se posílá v pátek');
check($period('2027-01-04 07:00') === ['start' => '2026-12-28', 'end' => '2027-01-03', 'key' => 'weekly:2026-W53'], 'týden přes konec roku má ISO číslo týdne (2026-W53)');
check(!$isDue(1, '2026-12-14 05:59') && $isDue(1, '2026-12-14 06:00'), 'pondělí od 6:00, dřív ne (GA4 dopočítává neděli)');
check(!$isDue(3, '2026-12-15 23:00') && !$isDue(3, '2026-12-16 05:00') && $isDue(3, '2026-12-16 06:00'), 'středa až ve středu od 6:00');
check($isDue(2, '2026-12-17 08:00') && $isDue(5, '2026-12-20 23:59'), 'zmeškaný den (cron neběžel) se dožene později v týdnu, nejpozději v neděli');
check(allstat_notify_weekly_day_clean('3') === 3 && allstat_notify_weekly_day_clean('') === null && allstat_notify_weekly_day_clean(6) === null && allstat_notify_weekly_day_clean('1x') === null, 'den souhrnu jen 1 až 5');

echo "Formát čísel\n";
check(allstat_notify_pct(12.4) === '+12 %' && allstat_notify_pct(-5.04) === "\u{2212}5 %" && allstat_notify_pct(3.25) === '+3,3 %'
    && allstat_notify_pct(0.04) === '0 %' && allstat_notify_pct(null) === '', 'změna se znaménkem a matematickým minusem, malá s desetinou');

$dsn = getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4';
$root = new PDO($dsn, getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$dbName = 'allstat_test_notify_' . getmypid();

try {
    echo "Databáze\n";
    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
    $root->exec("USE `$dbName`");
    $pdo = $root;
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    allstat_migrate($pdo);
    check(allstat_table_exists($pdo, 'allstat_outbox') && allstat_table_exists($pdo, 'allstat_goals') && allstat_table_exists($pdo, 'allstat_annotations'), 'schéma s frontou, cíli a událostmi');

    $pdo->exec("INSERT INTO domains (id, name, url, is_active) VALUES (1, 'Alfa', 'alfa.example.org', 1), (2, 'Beta', 'beta.example.org', 1), (3, 'Gama', 'gama.example.org', 0), (4, 'Delta', 'delta.example.org', 1)");
    $insertUser = $pdo->prepare('INSERT INTO allstat_users (email, name, role, domain_access, locale, password_hash) VALUES (?, ?, ?, ?, ?, ?)');
    // Bert (sk) je první: souhrn se počítá uvnitř renderu prvního příjemce a popisky nesmí zůstat v jeho jazyce.
    $insertUser->execute(['bert@example.invalid', 'Bert Slovák', 'user', 'selected', 'sk', 'x']);
    $bertId = (int) $pdo->lastInsertId();
    $insertUser->execute(['anna@example.invalid', 'Anna Správcová', 'admin', 'all', 'cs', 'x']);
    $annaId = (int) $pdo->lastInsertId();
    $insertUser->execute(['eva@example.invalid', 'Eva Reader', 'user', 'selected', 'en', 'x']);
    $evaId = (int) $pdo->lastInsertId();
    $insertUser->execute(['cyril@example.invalid', 'Cyril Bez Přístupu', 'user', 'selected', 'cs', 'x']);
    $cyrilId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO allstat_user_domains (user_id, domain_id) VALUES ($evaId, 1), ($bertId, 1), ($cyrilId, 1)");
    $profile = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'mail', 'name' => 'Hosting', 'from_email' => 'noreply@example.org']);
    check($profile['ok'], 'výchozí e-mailový profil');
    allstat_set_setting($pdo, 'delivery.app_url', 'https://stat.example.org');
    $sub = $pdo->prepare('INSERT INTO allstat_notify_subscriptions (user_id, domain_id, message_type) VALUES (?, ?, ?)');
    foreach ([[$annaId, 1, 'alerts'], [$annaId, 2, 'alerts'], [$annaId, 1, 'weekly'], [$annaId, 2, 'weekly'], [$evaId, 1, 'alerts'], [$evaId, 1, 'weekly'], [$bertId, 1, 'weekly'], [$annaId, 3, 'alerts'], [$cyrilId, 4, 'weekly']] as $row) {
        $sub->execute($row);
    }
    check(allstat_notify_target_domains($pdo, 'alerts') === [1, 2] && allstat_notify_target_domains($pdo, 'weekly') === [1, 2], 'cílové weby: jen aktivní s odběrem příjemce, který k webu má přístup (neaktivní Gama ani Delta bez přístupu ne)');

    echo "Problémy napojení\n";
    $now = new DateTimeImmutable('2026-12-14 07:00:00');
    $at = static fn (string $modify): string => $now->modify($modify)->format('Y-m-d H:i:s');
    $src = [];
    foreach ($pdo->query('SELECT id, provider_key FROM data_sources')->fetchAll() as $s) {
        $src[$s['provider_key']] = (int) $s['id'];
    }
    $conn = $pdo->prepare('INSERT INTO domain_sources (domain_id, source_id, account_label, property_id, status, note, last_sync_at, token_expires_at, refresh_token_enc, is_enabled, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $add = static function (int $domain, string $provider, string $status, ?string $lastSync, ?string $expires = null, ?string $note = null, ?string $label = null, int $enabled = 1, ?string $refresh = null) use ($conn, $src, $at): int {
        $conn->execute([$domain, $src[$provider], $label, $provider . '-' . $domain . '-' . mt_rand(), $status, $note, $lastSync, $expires, $refresh, $enabled, $at('-60 days')]);

        return (int) $GLOBALS['pdo_last_id']();
    };
    $GLOBALS['pdo_last_id'] = static fn (): string => $pdo->lastInsertId();
    $add(1, 'ga4', 'ok', $at('-2 hours'));
    $meta = $add(1, 'meta_ads', 'error', $at('-3 days'), null, "cron chyba: HTTP 401:\npřihlášení vypršelo https://graph.example.org/me?access_token=TAJNE", 'Firma s.r.o.');
    $fb = $add(1, 'facebook_pages', 'ok', $at('-3 days'));
    $li = $add(1, 'linkedin_company', 'ok', $at('-1 hour'), $at('+3 days'));
    $add(1, 'google_ads', 'ok', $at('-1 hour'), $at('+3 days'), null, null, 1, 'enc:v1:x');
    $add(1, 'tiktok_ads', 'ok', $at('-1 hour'), $at('-2 days'), null, null, 1, 'enc:v1:x');
    $add(1, 'clarity', 'error', $at('-26 hours'), null, 'Limit API');
    $add(1, 'youtube', 'error', $at('-9 days'), null, 'vypnuté', null, 0);
    $add(2, 'gsc', 'ok', $at('-3 hours'));
    $yt = $add(2, 'youtube', 'error', null, null, 'cron: Není uložen API token.');
    $pdo->prepare('UPDATE domain_sources SET created_at = ? WHERE id = ?')->execute([$at('-2 hours'), $yt]);
    $gacc = $add(2, 'ga4', 'ok', $at('-1 hour'), $at('+2 days'));
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec('UPDATE domain_sources SET oauth_account_id = 999 WHERE id = ' . $gacc);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $issues = allstat_notify_health_issues($pdo, [1, 2], $now);
    $kinds = array_map(static fn (array $i): string => $i['kind'] . ':' . $i['connection_id'], $issues[1] ?? []);
    sort($kinds);
    $expected = ['expiring:' . $li, 'failing:' . $meta, 'stale:' . $fb];
    sort($expected);
    check($kinds === $expected && !isset($issues[2]), 'selhávající sync, zdroj bez dat a brzké vypršení; token, který se obnoví sám, jeden nepovedený denní běh, nové napojení, Google účet a vypnuté napojení ne');
    $byKind = array_column($issues[1], null, 'kind');
    check($byKind['failing']['source'] === 'Meta Ads (Firma s.r.o.)' && $byKind['failing']['note'] === 'HTTP 401: přihlášení vypršelo [adresa]' && $byKind['failing']['last_sync'] === '2026-12-11', 'u chyby zdroj s účtem, hláška bez předpony a adresy s tokenem na jednom řádku, datum posledních dat');
    check($byKind['stale']['days'] === 3 && $byKind['expiring']['expires'] === '2026-12-17' , 'počet dní bez dat a datum vypršení');

    echo "Neobvyklé změny a události\n";
    $md = $pdo->prepare('INSERT INTO metrics_daily (domain_id, metric_date, visits, conversions, clicks, impressions) VALUES (?, ?, ?, ?, ?, ?)');
    for ($d = new DateTimeImmutable('2026-09-21'); $d <= new DateTimeImmutable('2026-12-13'); $d = $d->modify('+1 day')) {
        $md->execute([1, $d->format('Y-m-d'), $d >= new DateTimeImmutable('2026-12-07') ? 400 : 1000, 20, 200, 5000]);
        $md->execute([2, $d->format('Y-m-d'), 50, 1, 5, 100]);
    }
    allstat_annotation_save($pdo, 1, null, ['date_from' => '2026-12-09', 'title' => 'Výpadek měření', 'category' => 'technical'], $annaId);
    allstat_annotation_save($pdo, 1, null, ['date_from' => '2026-11-30', 'date_to' => '2026-12-05', 'title' => 'Kampaň Black Friday', 'category' => 'campaign'], $annaId);
    allstat_annotation_save($pdo, 1, null, ['date_from' => '2026-10-01', 'title' => 'Stará událost'], $annaId);
    $changes = allstat_notify_change_issues($pdo, 1, $now->setTime(0, 0));
    check(count($changes) === 1 && $changes[0]['key'] === 'change:web.visits:down' && $changes[0]['window'] === ['start' => '2026-12-07', 'end' => '2026-12-13'], 'pokles návštěv za posledních 7 dní je neobvyklá změna');
    check(array_column($changes[0]['annotations'], 'timing', 'title') === ['Kampaň Black Friday' => 'ended_before_window', 'Výpadek měření' => 'in_window'], 'ke změně události z okna i kampaň, která skončila těsně před ním (stará ne)');
    check(allstat_notify_change_issues($pdo, 2, $now->setTime(0, 0)) === [], 'stálý web bez změn');

    echo "Upozornění do fronty\n";
    $pdo->exec('UPDATE allstat_delivery_profiles SET is_default = NULL');
    $none = allstat_notify_generate_alerts($pdo, $config, $now);
    check($none['sent_issues'] === 4 && $none['queued'] === 0 && allstat_setting($pdo, 'notify.alerts_state') === null, 'bez profilu odesílání se nic nezařadí a stav se neuloží (problémy přijdou, až to půjde)');
    check(allstat_delivery_set_default($pdo, $annaId, (int) $profile['id'])['ok'], 'výchozí profil zpět');
    $r = allstat_notify_generate_alerts($pdo, $config, $now);
    check($r['domains'] === 2 && $r['issues'] === 4 && $r['sent_issues'] === 4 && $r['queued'] === 2, 'čtyři problémy webu Alfa, dvě zprávy (Anna, Eva; Bert upozornění neodebírá)');
    $row = static fn (int $userId, string $type): ?array => allstat_fetch_one($pdo, 'SELECT * FROM allstat_outbox WHERE user_id = ? AND message_type = ? ORDER BY id DESC LIMIT 1', [$userId, $type]);
    $anna = $row($annaId, 'alerts');
    $annaMsg = json_decode($anna['message_json'], true);
    $annaText = implode("\n", array_merge([$annaMsg['intro']], ...array_map(static fn (array $s): array => $s['lines'], $annaMsg['sections'])));
    check($anna['subject'] === 'AllStat: upozornění pro Alfa' && $annaMsg['sections'][0]['heading'] === 'Alfa' && count($annaMsg['sections']) === 1, 'předmět a sekce jen s webem, který má problém (Beta ne)');
    check(str_contains($annaText, "Meta Ads (Firma s.r.o.): synchronizace selhává, data jsou naposledy z\u{00A0}11.\u{00A0}12. Poslední hláška: HTTP 401: přihlášení vypršelo [adresa]"), 'správce: selhávající sync s datem a hláškou');
    check(str_contains($annaText, "Facebook Pages: žádná nová data 3\u{00A0}dny, naposledy 11.\u{00A0}12.\n") && str_contains($annaText, "LinkedIn Company: přihlášení vyprší 17.\u{00A0}12. Připoj účet znovu"), 'zdroj bez dat a vypršení přihlášení, datum na konci věty s jednou tečkou');
    check(str_contains($annaText, 'Návštěvy webu (Google Analytics): 2') && str_contains($annaText, "neobvyklý pokles. Událost v\u{00A0}tom období: Výpadek měření (9.\u{00A0}12.). Těsně předtím skončilo: Kampaň Black Friday"), 'změna s událostmi a pevnými mezerami, události z období první');
    check(str_contains($annaText, "2\u{00A0}800\u{00A0}za") && str_contains($annaText, "obvykle 7\u{00A0}000 (\u{2212}60\u{00A0}%)"), 'pevná mezera v tisících a před procenty');
    check($annaMsg['link']['url'] === 'https://stat.example.org/index.php?domain_id=1', 'odkaz na web');
    $eva = $row($evaId, 'alerts');
    $evaMsg = json_decode($eva['message_json'], true);
    $evaText = implode("\n", array_merge([$evaMsg['intro']], ...array_map(static fn (array $s): array => $s['lines'], $evaMsg['sections'])));
    check($eva['locale'] === 'en' && $eva['subject'] === 'AllStat: alerts for Alfa' && str_contains($evaText, "synchronization is failing, the latest data is from 11\u{00A0}Dec")
        && str_contains($evaText, 'Website visits (Google Analytics)') && str_contains($evaText, 'an unusual drop. Event in that period: Výpadek měření') && str_contains($evaText, "the sign-in expires on 17\u{00A0}Dec. An administrator needs to reconnect"),'Eva dostane upozornění anglicky (data webu zůstávají, jak je tým zapsal)');
    check(!str_contains($evaText, 'Last message') && !str_contains($evaText, 'HTTP 401'), 'hlášku API vidí jen správce');
    check(!preg_match('/\b(selhává|neobvyklý|vyprší|Událost|Připoj)\b/u', $evaText), 'v anglické zprávě nezůstal český text šablony');

    $again = allstat_notify_generate_alerts($pdo, $config, $now->modify('+5 hours'));
    check($again['issues'] === 4 && $again['sent_issues'] === 0 && $again['queued'] === 0, 'další běh téhož dne nic nového nezařadí');
    // Cron mezi běhy: zdravá napojení se sesynchronizují, Facebook Pages dál nic nestahuje.
    $synced = static fn (string $modify) => $pdo->prepare("UPDATE domain_sources SET last_sync_at = ? WHERE status <> 'error' AND id <> ?")->execute([$at($modify . ' -1 hour'), $fb]);
    // Meta a nové napojení YouTube se opraví (YouTube by jinak třetí den po založení oprávněně ohlásilo selhání).
    $pdo->prepare("UPDATE domain_sources SET status = 'ok', note = NULL WHERE id IN (?, ?)")->execute([$meta, $yt]);
    $synced('+1 day');
    allstat_notify_generate_alerts($pdo, $config, $now->modify('+1 day'));
    $state = json_decode((string) allstat_setting($pdo, 'notify.alerts_state'), true);
    check(!isset($state[1]['conn:' . $meta . ':failing']) && isset($state[1]['change:web.visits:down']), 'opravené napojení se ze stavu smaže');
    $synced('+2 days');
    $pdo->prepare("UPDATE domain_sources SET status = 'error', note = 'cron chyba: Znovu chyba' WHERE id = ?")->execute([$meta]);
    $synced('+3 days');
    $back = allstat_notify_generate_alerts($pdo, $config, $now->modify('+3 days'));
    check($back['sent_issues'] === 0, 'jeden nepovedený denní běh (24 h od úspěchu) ještě není problém');
    $synced('+4 days');
    $back = allstat_notify_generate_alerts($pdo, $config, $now->modify('+4 days'));
    $annaBack = json_decode($row($annaId, 'alerts')['message_json'], true);
    check($back['sent_issues'] === 1 && str_contains(implode(' ', $annaBack['sections'][0]['lines']), 'Poslední hláška: Znovu chyba'), 'druhý nepovedený den po sobě: chyba přijde hned znovu (jen ona)');
    $synced('+8 days');
    $remind = allstat_notify_generate_alerts($pdo, $config, $now->modify('+8 days'));
    $annaRemind = implode(' ', json_decode($row($annaId, 'alerts')['message_json'], true)['sections'][0]['lines']);
    check($remind['queued'] > 0 && str_contains($annaRemind, "(Připomenutí, poprvé ohlášeno 14.\u{00A0}12.)"), 'trvající problém se po týdnu připomene s datem prvního ohlášení');

    echo "Týdenní souhrn do fronty\n";
    $pdo->exec("UPDATE domain_sources SET status = 'ok', last_sync_at = NOW(), token_expires_at = NULL");
    $pmd = $pdo->prepare('INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, metric_value) VALUES (?, ?, ?, ?, ?, ?)');
    for ($d = new DateTimeImmutable('2026-09-21'); $d <= new DateTimeImmutable('2026-12-13'); $d = $d->modify('+1 day')) {
        $pmd->execute([1, $src['meta_ads'], $meta, $d->format('Y-m-d'), 'clicks', $d >= new DateTimeImmutable('2026-12-07') ? 60 : 20]);
        $pmd->execute([1, $src['meta_ads'], $meta, $d->format('Y-m-d'), 'spend', 100]);
    }
    // YouTube má zpoždění: data jen do 11. 12. GA4 Bety chybí poslední dva dny týdne.
    for ($d = new DateTimeImmutable('2026-11-23'); $d <= new DateTimeImmutable('2026-12-11'); $d = $d->modify('+1 day')) {
        $pmd->execute([2, $src['youtube'], $yt, $d->format('Y-m-d'), 'views', 100]);
    }
    $pdo->exec("UPDATE metrics_daily SET visits = 0, conversions = 0 WHERE domain_id = 2 AND metric_date IN ('2026-12-12', '2026-12-13')");
    allstat_set_setting($pdo, 'meta_ads.currency.' . $meta, 'CZK');
    $goal = allstat_goal_save($pdo, 1, null, ['metric' => 'visits', 'connection_id' => 0, 'period' => 'month:2026-12', 'target' => '30000', 'direction' => 'auto'], $annaId);
    check($goal['ok'], 'měsíční cíl návštěv');
    allstat_notify_save_weekly_day($pdo, $evaId, 3);
    check(allstat_notify_weekly_user_days($pdo) === [$evaId => 3], 'Eva si vybrala středu, ostatní mají výchozí den');
    $GLOBALS['allstat_dns_mock'] = static fn (string $host): array => $host === 'hooks.slack.com' ? ['93.184.216.34'] : throw new RuntimeException('Neočekávaný překlad DNS: ' . $host);
    $s1 = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'slack', 'name' => 'Slack Alfa', 'webhook_url' => 'https://hooks.slack.com/services/T1/B1/ALFA']);
    check($s1['ok'] && allstat_delivery_assign_webhook($pdo, $annaId, [1], (int) $s1['id'], ['weekly'], false)['ok'], 'webhook Slack s týdenním souhrnem Alfy');
    check(allstat_notify_generate_weekly($pdo, $config, new DateTimeImmutable('2026-12-14 05:00'))['recipients'] === 0, 'v pondělí v 5:00 se souhrn ještě nezařadí');
    allstat_set_setting($pdo, 'notify.weekly_day', '2');
    $w = allstat_notify_generate_weekly($pdo, $config, $now);
    check($w['recipients'] === 0 && $w['queued'] === 0 && allstat_setting($pdo, 'notify.weekly_sent') === null, 'výchozí den instalace úterý: v pondělí nikdo');
    allstat_set_setting($pdo, 'notify.weekly_day', 'x');
    check(allstat_notify_weekly_default_day($pdo) === 1, 'neplatný výchozí den = pondělí');
    $w = allstat_notify_generate_weekly($pdo, $config, $now);
    check($w['week'] === 'weekly:2026-W50' && $w['domains'] === 2 && $w['recipients'] === 3 && $w['queued'] === 3, 'v pondělí v 7:00 souhrn za týden 50: Anna jednou za oba weby, Bert za Alfu, webhook Alfy; Eva až ve středu');
    check(json_decode((string) allstat_setting($pdo, 'notify.weekly_sent'), true) === ['week' => 'weekly:2026-W50', 'users' => [$bertId, $annaId], 'hooks' => [(int) $s1['id']], 'failed' => []], 'stav týdne: kdo souhrn dostal (uživatelé a profily webhooků)');
    $annaW = $row($annaId, 'weekly');
    $annaWMsg = json_decode($annaW['message_json'], true);
    $alfa = implode("\n", $annaWMsg['sections'][0]['lines']);
    check($annaW['subject'] === 'AllStat: týdenní souhrn 7. 12. – 13. 12.', 'předmět souhrnu za dva weby');
    check(array_column($annaWMsg['sections'], 'heading') === ['Alfa', 'Beta'] && $annaWMsg['link']['url'] === 'https://stat.example.org/admin/sites.php', 'sekce po webech, odkaz na Všechny weby');
    check(str_contains($alfa, "Návštěvy: 2\u{00A0}800 (\u{2212}60\u{00A0}% proti předchozímu týdnu)\n"), 'návštěvy proti předchozímu týdnu (loni data nejsou, srovnání chybí)');
    check(str_contains($alfa, "Kliknutí z\u{00A0}Google hledání (7.\u{00A0}12. – 13.\u{00A0}12.): 1\u{00A0}400 (0\u{00A0}% proti předchozímu týdnu)"), 'Search Console s vlastním obdobím');
    check(str_contains($alfa, "Meta Ads (Firma s.r.o.): kliknutí na reklamy 420 (+200\u{00A0}% proti předchozímu týdnu), útrata 700\u{00A0}Kč (0\u{00A0}%)"), 'reklama: hlavní metrika a útrata v měně účtu');
    check(str_contains($alfa, 'Neobvyklá změna: Kliknutí na reklamy ('), 'popisek změny řady napojení česky, i když první příjemce souhrnu je Slovák');
    check(str_contains($alfa, 'Neobvyklá změna: Návštěvy webu (Google Analytics)') && str_contains($alfa, 'Cíl Návštěvy webu (Google Analytics, prosinec') && str_contains($alfa, 'zaostává')
        && str_contains($alfa, "Událost 9.\u{00A0}12.: Výpadek měření"), 'změna, cíl a událost týdne');
    $beta = implode("\n", $annaWMsg['sections'][1]['lines']);
    check(str_contains($beta, "Návštěvy:\u{00A0}250\n") &&str_contains($beta, "Google Analytics má za týden data jen za 5\u{00A0}dní ze\u{00A0}7."), 'neúplný týden GA4: bez procent proti úplnému týdnu, s poznámkou');
    check(str_contains($beta, "YouTube (5.\u{00A0}12. – 11.\u{00A0}12.): zhlédnutí videí 700 (0\u{00A0}% proti předchozímu týdnu)"), 'zdroj se zpožděním: týden končí posledním dnem s daty');
    check(!str_contains($beta, 'Neobvyklá změna'), 'stálý web bez neobvyklých změn');
    check(allstat_notify_generate_weekly($pdo, $config, $now->modify('+5 hours'))['queued'] === 0, 'další běh v pondělí nic nezařadí');
    $pdo->prepare("DELETE FROM allstat_notify_subscriptions WHERE user_id = ? AND domain_id = 2 AND message_type = 'weekly'")->execute([$annaId]);
    check(allstat_notify_generate_weekly($pdo, $config, $now->modify('+1 day'))['queued'] === 0, 'v úterý nic: Anna souhrn má, i když se jí změnily weby v odběru (jiná sada webů by jinak byla nová zpráva)');
    check($row($evaId, 'weekly') === null, 'Eva v pondělí ani v úterý nic');
    // Středa: nový webhook pro Betu a data Alfy dnes selhala (stav jako po výjimce v allstat_notify_weekly_data).
    $s2 = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'slack', 'name' => 'Slack Beta', 'webhook_url' => 'https://hooks.slack.com/services/T2/B2/BETA']);
    allstat_delivery_assign_webhook($pdo, $annaId, [2], (int) $s2['id'], ['weekly'], false);
    $st = json_decode((string) allstat_setting($pdo, 'notify.weekly_sent'), true);
    allstat_set_setting($pdo, 'notify.weekly_sent', (string) json_encode(['failed' => ['1' => '2026-12-16']] + $st));
    $w = allstat_notify_generate_weekly($pdo, $config, $now->modify('+2 days'));
    $st = json_decode((string) allstat_setting($pdo, 'notify.weekly_sent'), true);
    check($w['recipients'] === 1 && $w['queued'] === 1 && $row($evaId, 'weekly') === null && $st['hooks'] === [(int) $s1['id'], (int) $s2['id']],
        've středu: nový webhook Bety souhrn dostane (webhooky se evidují po profilech), Eva čeká, protože data Alfy dnes selhala');
    $w = allstat_notify_generate_weekly($pdo, $config, $now->modify('+3 days'));
    check($w['recipients'] === 1 && $w['queued'] === 1, 've čtvrtek se Alfa zkusí znovu a souhrn přijde Evě');
    $evaW = json_decode($row($evaId, 'weekly')['message_json'], true);
    $evaWText = implode("\n", $evaW['sections'][0]['lines']);
    check($row($evaId, 'weekly')['subject'] === 'AllStat: Alfa, week 7 Dec – 13 Dec' && str_contains($evaWText, 'Visits: 2,800') && str_contains($evaWText, 'vs the previous week')
        && $evaW['link']['url'] === 'https://stat.example.org/index.php?domain_id=1&start=2026-12-07&end=2026-12-13', 'Eva: anglicky, jeden web s odkazem na týden');
    check(str_contains($evaWText, 'Unusual change: Ad clicks ('), 'popisek změny řady napojení anglicky');
    check(!preg_match('/\b(Návštěvy|Kliknutí|proti|útrata|zaostává|Událost)\b/u', $evaWText), 'v anglickém souhrnu nezůstal český text šablony');
    $bertW = $row($bertId, 'weekly');
    check($bertW['locale'] === 'sk' && str_contains($bertW['subject'], 'týždeň') && str_contains(implode(' ', json_decode($bertW['message_json'], true)['sections'][0]['lines']), 'oproti predchádzajúcemu týždňu')
        && str_contains(implode(' ', json_decode($bertW['message_json'], true)['sections'][0]['lines']), 'Nezvyčajná zmena: Kliknutia na reklamy ('), 'Bert slovensky');
    check(allstat_notify_generate_weekly($pdo, $config, $now->modify('+4 days'))['queued'] === 0, 'v pátek už nikdo');
    $next = allstat_notify_generate_weekly($pdo, $config, $now->modify('+7 days'));
    check($next['week'] === 'weekly:2026-W51' && $next['recipients'] === 4, 'další pondělí nový týden: Anna, Bert a oba webhooky znovu, Eva až ve středu');

    echo "Cíle v upozorněních\n";
    $clicksGoal = allstat_goal_save($pdo, 1, null, ['metric' => 'search_clicks', 'connection_id' => 0, 'period' => 'month:2026-12', 'target' => '1000000', 'direction' => 'auto'], $annaId);
    $novGoal = allstat_goal_save($pdo, 1, null, ['metric' => 'visits', 'connection_id' => 0, 'period' => 'month:2026-11', 'target' => '1000000', 'direction' => 'auto'], $annaId);
    $capGoal = allstat_goal_save($pdo, 1, null, ['metric' => 'ad_spend', 'connection_id' => $meta, 'period' => 'month:2026-12', 'target' => '500', 'direction' => 'auto'], $annaId);
    $cpaGoal = allstat_goal_save($pdo, 1, null, ['metric' => 'ad_cpa', 'connection_id' => $meta, 'period' => 'month:2026-12', 'target' => '10', 'direction' => 'auto'], $annaId);
    check($clicksGoal['ok'] && $novGoal['ok'] && $capGoal['ok'] && $cpaGoal['ok'], 'cíle: kliknutí z hledání, listopad, strop útraty a cena za konverzi');
    $early = array_column(allstat_notify_goal_issues($pdo, 1, new DateTimeImmutable('2026-12-05')), 'key');
    check(!in_array('goal:' . $clicksGoal['id'] . ':behind', $early, true) && in_array('goal:' . $novGoal['id'] . ':missed', $early, true), 'první dny měsíce se zaostávání nehlásí, skončený listopad ano (nesplněno)');
    $goalIssues = array_column(allstat_notify_goal_issues($pdo, 1, $now->setTime(0, 0)), null, 'key');
    $visitsKey = 'goal:' . $goal['id'] . ':behind';
    $capKey = 'goal:' . $capGoal['id'] . ':missed';
    check(isset($goalIssues[$visitsKey], $goalIssues['goal:' . $clicksGoal['id'] . ':behind'], $goalIssues[$capKey]) && !isset($goalIssues['goal:' . $novGoal['id'] . ':missed'])
        && $goalIssues[$visitsKey]['actual'] === 8800.0 && $goalIssues[$visitsKey]['forecast'] !== null && $goalIssues[$capKey]['once'] === true, 'k 14. 12.: dva zaostávající cíle a překročený strop (listopad už je mimo okno)');
    $synced('+9 days');
    allstat_notify_generate_alerts($pdo, $config, $now->modify('+9 days'));
    $annaG = implode("\n", json_decode($row($annaId, 'alerts')['message_json'], true)['sections'][0]['lines']);
    check(str_contains($annaG, "Cíl Návštěvy webu (Google Analytics, prosinec\u{00A0}2026) zaostává: zatím 8\u{00A0}800\u{00A0}z\u{00A0}30\u{00A0}000, prognóza na konec období "), 'zaostávající cíl v upozornění s prognózou');
    check(str_contains($annaG, "Cíl Útrata za reklamu (Meta Ads, Firma s.r.o., prosinec\u{00A0}2026): strop 500\u{00A0}Kč je překročený, skutečnost 1\u{00A0}300\u{00A0}Kč."), 'překročený strop útraty');
    check(str_contains($annaG, "Cíl Cena za konverzi (Meta Ads, Firma s.r.o., prosinec\u{00A0}2026): hrozí překročení stropu 10\u{00A0}Kč, zatím útrata bez konverzí."),'poměr bez konverzí: skutečnost slovy, bez prognózy (u poměru je jen skutečnost)');
    $evaG = json_decode($row($evaId, 'alerts')['message_json'], true);
    check(str_contains(implode(' ', $evaG['sections'][0]['lines']), 'Goal Website visits (Google Analytics, December') && str_contains(implode(' ', $evaG['sections'][0]['lines']), 'is behind: 8,800 of 30,000 so far'), 'Eva dostane cíl anglicky');
    $state = json_decode((string) allstat_setting($pdo, 'notify.alerts_state'), true);
    check(isset($state[1][$visitsKey], $state[1][$capKey]), 'cíle jsou ve stavu upozornění');
    $synced('+10 days');
    check(allstat_notify_generate_alerts($pdo, $config, $now->modify('+10 days'))['sent_issues'] === 0, 'druhý den se cíle znovu neposílají');

    echo "Odeslání přes frontu\n";
    $pending = (int) $pdo->query("SELECT COUNT(*) FROM allstat_outbox WHERE status = 'pending'")->fetchColumn();
    $processed = allstat_outbox_process($pdo, $config, 100, 30);
    $weeklyMail = array_values(array_filter($sent, static fn (array $e): bool => ($e['to'] ?? '') === 'eva@example.invalid' && str_contains((string) $e['subject'], 'week')));
    check($pending > 0 && count($sent) === $pending && $weeklyMail && str_contains($weeklyMail[0]['text'], 'Visits: 2,800') && str_contains($weeklyMail[0]['html'], 'Alfa'), 'fronta odešle všechny zprávy, e-mail má text i HTML');
    check($weeklyMail[0]['headers'] === ['List-Unsubscribe' => '<https://stat.example.org/admin/notifications.php>'], 'e-mail s odběrem má hlavičku List-Unsubscribe na Moje upozornění');
    $profileRow = allstat_fetch_one($pdo, 'SELECT * FROM allstat_delivery_profiles WHERE id = ?', [(int) $profile['id']]);
    $userRow = allstat_fetch_one($pdo, 'SELECT * FROM allstat_users WHERE id = ?', [$annaId]);
    $item = ['message_json' => (string) json_encode(['subject' => 'S', 'title' => 'S', 'intro' => 'I', 'sections' => [], 'link' => null]), 'locale' => 'cs', 'channel' => 'email', 'message_type' => 'alerts'];
    $sent = [];
    allstat_outbox_send_item($config, $profileRow, $item, $userRow, 'https://stat.example.org', false);
    allstat_outbox_send_item($config, $profileRow, ['message_type' => 'test'] + $item, $userRow, 'https://stat.example.org', true);
    allstat_outbox_send_item($config, $profileRow, $item, $userRow, '', true);
    check(array_column($sent, 'headers') === [[], [], []], 'bez hlavičky: vypnutá správcem, zkušební zpráva, bez adresy AllStatu');
    allstat_set_setting($pdo, 'delivery.list_unsubscribe', '0');
    check(!allstat_delivery_list_unsubscribe($pdo), 'správce hlavičku vypne v Odesílání');

    echo "Zapojení do cronu\n";
    $cron = (string) file_get_contents(__DIR__ . '/../cron/sync.php');
    $posNotify = strpos($cron, '$notify = $only === 0 ? allstat_cron_notify($pdo, $config, $batchMode, $remaining === 0, $okCount + $errCount > 0)');
    $posRelease = strpos($cron, "SELECT RELEASE_LOCK('allstat_cron_sync')");
    $posOutbox = strpos($cron, '$outbox = $only === 0 ? allstat_cron_outbox(');
    check($posNotify !== false && $posOutbox !== false && $posNotify < $posRelease && $posRelease < $posOutbox, 'cron zařadí zprávy po syncu ještě pod zámkem a před odesláním fronty');
    $all = allstat_notify_generate_all($pdo, $config, $now->modify('+3 days'), false);
    check(array_keys($all) === ['weekly'], 'dávkový běh, který nic nestáhl, upozornění nepočítá');

    $source = (string) file_get_contents(__DIR__ . '/../lib/notify-generators.php');
    check(!preg_match("/[\u{2014}\u{00B7}\u{2022}]/u", $source), 'generátory bez dlouhé pomlčky a puntíků');
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
}

echo "Hotovo: všechny kontroly prošly.\n";
