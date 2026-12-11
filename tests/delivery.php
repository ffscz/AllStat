<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: ALLSTAT_TEST_SOURCE_DB=allstat php tests/delivery.php
 * Doručování zpráv bez sítě: migrace a schema.sql, šifrování tajemství a rotace klíče, uložení profilů, výchozí profil,
 * přiřazení k webům, odběry, zařazení zpráv (výběr profilu podle webu, slučování jen se stejným profilem, webhooky po
 * typech, jazyk příjemce, ochrana proti dvojímu zařazení), otisk instalace, fronta (opakování, odstupy, limity,
 * propadnutí, zaseknuté zprávy, ztráta přístupu), podoba zpráv pro služby, SSRF včetně přesměrování, třídění chyb SMTP
 * a mazání webu a uživatele. Odeslání převezme $GLOBALS['allstat_delivery_mock'], DNS a HTTP simulují
 * $GLOBALS['allstat_dns_mock'] a $GLOBALS['allstat_webhook_http_mock'] (nic nejde do sítě).
 * Založí dočasné databáze a na konci je smaže.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/users.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/delivery.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

date_default_timezone_set('Europe/Prague');

$config = ['app' => ['name' => 'AllStat', 'base_path' => '/'], 'security' => ['encryption_key' => 'test-key-only-for-tests-0123456789']];
$localConfig = $config + ['delivery' => ['allow_local_webhooks' => true]];

// Pojistka: žádný překlad názvu ani HTTP požadavek mimo to, co test výslovně čeká.
$dnsTable = [];
$GLOBALS['allstat_dns_mock'] = static function (string $host) use (&$dnsTable): array {
    if (!array_key_exists($host, $dnsTable)) {
        throw new RuntimeException('Neočekávaný překlad DNS: ' . $host);
    }

    return $dnsTable[$host];
};
$httpCalls = [];
$httpQueue = [];
$GLOBALS['allstat_webhook_http_mock'] = static function (array $target, string $body) use (&$httpCalls, &$httpQueue): array {
    $httpCalls[] = ['target' => $target, 'body' => $body];
    if (!$httpQueue) {
        throw new RuntimeException('Neočekávaný HTTP požadavek na ' . $target['host']);
    }

    return array_shift($httpQueue) + ['status' => 200, 'headers' => [], 'body' => '', 'error' => ''];
};
$sent = [];
$mockResult = static fn (array $profile, array $envelope): array => ['ok' => true, 'error' => '', 'retry' => false];
$GLOBALS['allstat_delivery_mock'] = static function (array $profile, array $envelope) use (&$sent, &$mockResult): array {
    $sent[] = ['profile' => (int) $profile['id'], 'kind' => $profile['kind']] + $envelope;

    return $mockResult($profile, $envelope);
};

$dsn = getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4';
$root = new PDO($dsn, getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$dbName = 'allstat_test_delivery_' . getmypid();
$migName = $dbName . '_mig';
$tables = ['allstat_delivery_profiles', 'allstat_domain_delivery', 'allstat_domain_webhooks', 'allstat_notify_subscriptions', 'allstat_outbox'];

try {
    echo "Migrace a schema.sql\n";
    $srcDb = getenv('ALLSTAT_TEST_SOURCE_DB') ?: 'allstat';
    $root->exec("CREATE DATABASE `$migName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
    $root->exec("USE `$migName`");
    foreach ($root->query('SELECT table_name AS t FROM information_schema.tables WHERE table_type = \'BASE TABLE\' AND table_schema = ' . $root->quote($srcDb))->fetchAll() as $t) {
        if (!in_array($t['t'], $tables, true)) {
            $root->exec("CREATE TABLE `{$t['t']}` LIKE `$srcDb`.`{$t['t']}`");
        }
    }
    $root->exec("INSERT INTO allstat_settings (setting_key, setting_value) VALUES ('schema.version', '2026-12-10.2') ON DUPLICATE KEY UPDATE setting_value = '2026-12-10.2'");
    allstat_migrate($root);
    allstat_migrate($root);
    check(array_filter($tables, static fn (string $t): bool => !allstat_table_exists($root, $t)) === [], 'migrace z 1.5.10 založí tabulky doručování (i při druhém běhu)');
    check(allstat_setting($root, 'schema.version') === ALLSTAT_SCHEMA_VERSION && strcmp(ALLSTAT_SCHEMA_VERSION, '2026-12-10.3') >= 0, 'migrace uloží aktuální verzi schématu (od 2026-12-10.3)');

    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
    $root->exec("USE `$dbName`");
    $pdo = $root;
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    allstat_migrate($pdo);
    $columns = static fn (string $db, string $table): array => $root->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = '$table' ORDER BY ORDINAL_POSITION")->fetchAll();
    $fks = static fn (string $db): array => $root->query("SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = '$db' AND TABLE_NAME IN ('" . implode("','", $tables) . "') ORDER BY TABLE_NAME, CONSTRAINT_NAME")->fetchAll();
    $indexes = static fn (string $db): array => $root->query("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME IN ('" . implode("','", $tables) . "') GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY TABLE_NAME, INDEX_NAME")->fetchAll();
    $same = true;
    foreach ($tables as $table) {
        $same = $same && $columns($migName, $table) === $columns($dbName, $table) && $columns($dbName, $table) !== [];
    }
    check($same && $indexes($migName) === $indexes($dbName), 'schema.sql (nová instalace) a migrace dávají stejné tabulky, sloupce a indexy');
    $fkRules = array_map(static fn (array $r): string => $r['TABLE_NAME'] . '>' . $r['REFERENCED_TABLE_NAME'] . ':' . $r['DELETE_RULE'], $fks($dbName));
    check($fks($migName) === $fks($dbName) && count($fkRules) === 9
        && in_array('allstat_outbox>allstat_users:CASCADE', $fkRules, true) && in_array('allstat_outbox>domains:CASCADE', $fkRules, true)
        && in_array('allstat_notify_subscriptions>domains:CASCADE', $fkRules, true) && in_array('allstat_domain_delivery>allstat_delivery_profiles:SET NULL', $fkRules, true),
        'cizí klíče: smazání webu a uživatele maže navázané řádky, smazání profilu vrátí web na výchozí');

    // Data: weby a účty
    $pdo->exec("INSERT INTO domains (id, name, url, is_active) VALUES (1, 'Alfa', 'alfa.example.org', 1), (2, 'Beta', 'beta.example.org', 1), (3, 'Gama', 'gama.example.org', 1), (4, 'Delta', 'delta.example.org', 0)");
    $insertUser = $pdo->prepare('INSERT INTO allstat_users (email, name, role, domain_access, locale, password_hash) VALUES (?, ?, ?, ?, ?, ?)');
    $insertUser->execute(['anna@example.invalid', 'Anna Správcová', 'admin', 'all', 'cs', 'x']);
    $annaId = (int) $pdo->lastInsertId();
    $insertUser->execute(['bert@example.invalid', 'Bert Všechny', 'user', 'all', 'sk', 'x']);
    $bertId = (int) $pdo->lastInsertId();
    $insertUser->execute(['cyril@example.invalid', 'Cyril Vybrané', 'user', 'selected', 'en', 'x']);
    $cyrilId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO allstat_user_domains (user_id, domain_id) VALUES ($cyrilId, 1), ($cyrilId, 2)");
    $user = static fn (int $id): array => allstat_fetch_one($pdo, 'SELECT * FROM allstat_users WHERE id = ?', [$id]);

    echo "Profily, šifrování a výchozí profil\n";
    $smtp = ['kind' => 'smtp', 'name' => 'SMTP hostingu', 'smtp_host' => 'smtp.example.org', 'smtp_security' => 'starttls', 'smtp_port' => '',
        'smtp_user' => 'info@example.org', 'smtp_password' => 'Tajne-Heslo-123', 'from_email' => 'info@example.org', 'from_name' => "Firma\r\nBcc: x@example.org"];
    $bad = static fn (array $data): string => (string) allstat_delivery_save_profile($pdo, $config, $annaId, $data)['message'];
    check(!allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'smtp', 'name' => ''] + $smtp)['ok'], 'profil bez názvu se neuloží');
    check(str_contains($bad(['from_email' => 'neplatna'] + $smtp), 'odesílatele'), 'neplatná adresa odesílatele');
    check(str_contains($bad(['smtp_host' => 'https://smtp.example.org'] + $smtp), 'server SMTP'), 'server SMTP se schématem se odmítne');
    check(str_contains($bad(['smtp_password' => "a\r\nb"] + $smtp), 'nepovolené'), 'heslo se zalomením řádku se odmítne');
    check(str_contains($bad(['smtp_password' => ' mezera'] + $smtp), 'mezerou'), 'heslo s mezerou na kraji se odmítne (šifrování by ji ořízlo)');
    check(str_contains($bad(['smtp_password' => ''] + $smtp), 'heslo'), 'nový profil s uživatelem chce heslo');
    $a = allstat_delivery_save_profile($pdo, $config, $annaId, $smtp);
    check($a['ok'] && $a['id'] > 0, 'profil SMTP uložen');
    $aId = (int) $a['id'];
    $row = allstat_delivery_profile($pdo, $aId);
    check(str_starts_with((string) $row['smtp_password_enc'], 'enc:v1:') && !str_contains((string) $row['smtp_password_enc'], 'Tajne')
        && allstat_decrypt_secret($row['smtp_password_enc'], $config) === 'Tajne-Heslo-123', 'heslo SMTP je v DB šifrované a jde dešifrovat');
    check((int) $row['smtp_port'] === 587 && $row['from_name'] === 'Firma Bcc: x@example.org', 'port podle šifrování, jméno odesílatele bez zalomení (žádné vložené hlavičky)');
    check((int) $row['is_default'] === 1, 'první e-mailový profil je výchozí sám');
    check(allstat_delivery_profile_confirmed($row), 'nový profil má otisk této instalace');

    $edit = allstat_delivery_save_profile($pdo, $config, $annaId, ['id' => $aId, 'kind' => 'teams', 'smtp_password' => ''] + $smtp);
    $row2 = allstat_delivery_profile($pdo, $aId);
    check($edit['ok'] && $row2['kind'] === 'smtp' && $row2['smtp_password_enc'] === $row['smtp_password_enc'], 'úprava s prázdným heslem heslo nechá, typ profilu nejde změnit');

    $b = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'mail', 'name' => 'Klient Beta', 'from_email' => 'noreply@beta.example.org', 'hourly_limit' => '1']);
    $bId = (int) $b['id'];
    check($b['ok'] && (int) allstat_delivery_default_profile($pdo)['id'] === $aId, 'druhý e-mailový profil výchozí nepřebere');

    $teamsUrl = 'https://prod-11.westeurope.logic.azure.com/workflows/abc/triggers/manual/paths/invoke?api-version=2016-06-01&sig=TAJNY-PODPIS';
    check(str_contains($bad(['kind' => 'teams', 'name' => 'Teams', 'webhook_url' => 'http://hooks.example.org/x']), 'https'), 'webhook přes http se odmítne');
    check(str_contains($bad(['kind' => 'teams', 'name' => 'Teams', 'webhook_url' => 'https://firma.webhook.office.com/webhookb2/x']), 'Workflows'), 'starý konektor Office 365 se odmítne s návodem');
    check(str_contains($bad(['kind' => 'slack', 'name' => 'Slack', 'webhook_url' => 'https://10.1.2.3/hook']), 'soukromé'), 'webhook na soukromou IP se odmítne');
    $c = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'teams', 'name' => 'Teams marketing', 'webhook_url' => $teamsUrl, 'make_default' => '1']);
    $cId = (int) $c['id'];
    $row = allstat_delivery_profile($pdo, $cId);
    check($c['ok'] && str_starts_with((string) $row['webhook_url_enc'], 'enc:v1:') && !str_contains((string) $row['webhook_url_enc'], 'TAJNY')
        && $row['webhook_host'] === 'prod-11.westeurope.logic.azure.com' && $row['is_default'] === null, 'adresa webhooku šifrovaná, uložený jen hostitel, webhook nemůže být výchozí');
    $d = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'slack', 'name' => 'Slack', 'webhook_url' => 'https://hooks.slack.com/services/T000/B000/SLACKTOKEN']);
    $dId = (int) $d['id'];
    check(!allstat_delivery_set_default($pdo, $annaId, $cId)['ok'], 'webhook nejde nastavit jako výchozí');
    check(allstat_delivery_set_default($pdo, $annaId, $bId)['ok'] && (int) allstat_delivery_default_profile($pdo)['id'] === $bId
        && (int) $pdo->query('SELECT COUNT(*) FROM allstat_delivery_profiles WHERE is_default = 1')->fetchColumn() === 1, 'výchozí profil jde přepnout a je vždy jen jeden');
    allstat_delivery_set_default($pdo, $annaId, $aId);

    // Rotace klíče: admin/security.php musí nové sloupce znát, jinak by po zahození starého klíče tajemství nešla přečíst.
    $securitySource = (string) file_get_contents(__DIR__ . '/../admin/security.php');
    check(preg_match("/'allstat_delivery_profiles'\s*=>\s*\['smtp_password_enc',\s*'webhook_url_enc'\]/", $securitySource) === 1, 'rotace klíče (admin/security.php) zahrnuje heslo SMTP i adresu webhooku');
    if (is_file(allstat_crypto_keystore_path())) {
        echo "  --  config-keys.php existuje, simulace rotace přeskočena\n";
    } else {
        $newKey = 'novy-klic-jen-pro-testy-abcdefghijklmnop';
        $dual = ['security' => ['encryption_keys' => [$newKey, $config['security']['encryption_key']]]];
        $only = ['security' => ['encryption_keys' => [$newKey]]];
        $before = [];
        foreach (['smtp_password_enc', 'webhook_url_enc'] as $column) {
            foreach ($pdo->query("SELECT id, $column FROM allstat_delivery_profiles WHERE $column IS NOT NULL AND $column LIKE 'enc:%'")->fetchAll() as $r) {
                $plain = allstat_decrypt_secret($r[$column], $config);
                $before[$column . $r['id']] = $plain;
                $pdo->prepare("UPDATE allstat_delivery_profiles SET $column = ? WHERE id = ?")->execute([allstat_encrypt_secret($plain, $dual), $r['id']]);
            }
        }
        $after = [];
        foreach (['smtp_password_enc', 'webhook_url_enc'] as $column) {
            foreach ($pdo->query("SELECT id, $column FROM allstat_delivery_profiles WHERE $column IS NOT NULL")->fetchAll() as $r) {
                $after[$column . $r['id']] = allstat_decrypt_secret($r[$column], $only);
            }
        }
        check(count($before) === 3 && $before === $after && allstat_decrypt_secret(allstat_delivery_profile($pdo, $aId)['smtp_password_enc'], $config) === null,
            'po rotaci jdou tajemství přečíst novým klíčem, starý klíč samotný už ne');
        $config = $only + $config;
        $localConfig = $only + $localConfig;
    }

    echo "Přiřazení k webům a odběry\n";
    check(!allstat_delivery_assign_email($pdo, $annaId, [999], $bId)['ok'], 'neexistující web se nepřiřadí');
    check(!allstat_delivery_assign_email($pdo, $annaId, [1], $cId)['ok'], 'webhook nejde nastavit jako e-mailový profil webu');
    check(allstat_delivery_assign_email($pdo, $annaId, [1], $bId)['ok'], 'web Alfa posílá e-maily přes profil Klient Beta');
    check(allstat_delivery_assign_webhook($pdo, $annaId, [1, 2], $cId, ['alerts'], false)['ok'], 'Teams dostává upozornění webů Alfa a Beta');
    check(!allstat_delivery_assign_webhook($pdo, $annaId, [1], $dId, [], false)['ok'], 'webhook bez typu zpráv se nepřidá');
    allstat_delivery_assign_webhook($pdo, $annaId, [1, 2, 3], $dId, ['weekly'], false);
    allstat_delivery_assign_webhook($pdo, $annaId, [3], $dId, ['weekly'], true);
    $routes = allstat_delivery_routes($pdo);
    check($routes[1]['email'] === $bId && !isset($routes[2]['email']) && $routes[1]['webhooks'][$cId] === ['alerts'] && $routes[2]['webhooks'][$dId] === ['weekly'] && !isset($routes[3]),
        'přehled přiřazení: vlastní profil, výchozí, webhooky po typech, odebrání');

    allstat_notify_save_subscriptions($pdo, $user($cyrilId), [1 => ['alerts' => '1', 'weekly' => '1'], 2 => ['alerts' => '1'], 3 => ['alerts' => '1'], 'x' => ['alerts' => '1']], true);
    $subs = allstat_notify_user_subscriptions($pdo, $cyrilId);
    check(array_keys($subs['domains']) === [1, 2] && $subs['system'] === false, 'odběry jen u webů, které uživatel vidí; systémové zprávy jen správce');
    allstat_notify_save_subscriptions($pdo, $user($annaId), [1 => ['alerts' => '1'], 2 => ['alerts' => '1', 'weekly' => '1'], 3 => ['alerts' => '1'], 4 => ['alerts' => '1']], true);
    $subs = allstat_notify_user_subscriptions($pdo, $annaId);
    check($subs['system'] === true && array_keys($subs['domains']) === [1, 2, 3], 'správce: systémové zprávy a aktivní weby (neaktivní se neuloží)');
    allstat_notify_save_subscriptions($pdo, $user($bertId), [2 => ['weekly' => '1']], false);

    echo "Zařazení zpráv (API pro generátory)\n";
    $renderCalls = [];
    $render = static function (array $ctx) use (&$renderCalls): ?array {
        $renderCalls[] = $ctx;
        if (($ctx['user']['id'] ?? 0) === -1) {
            return null;
        }

        return [
            'subject' => tc('typ zprávy', 'Upozornění') . ': ' . implode(', ', array_column($ctx['domains'], 'name')) . "\r\nBcc: x@example.org",
            'intro' => 'Úvod <b>tučně</b> @everyone <!channel>',
            'sections' => [['heading' => 'Web', 'lines' => array_map(static fn (array $d): string => $d['name'] . ' *hvězda* <script>', $ctx['domains'])]],
            'link' => ['url' => 'javascript:alert(1)', 'label' => 'Zlo'],
        ];
    };
    $r = allstat_notify_enqueue($pdo, $config, ['type' => 'alerts', 'domain_ids' => [1, 2, 3, 4, 999], 'render' => $render, 'key' => 'alerts:2026-12-10']);
    $rows = $pdo->query("SELECT * FROM allstat_outbox WHERE message_type = 'alerts' ORDER BY channel, user_id, profile_id")->fetchAll();
    $plan = array_map(static fn (array $o): string => $o['channel'] . ':' . ($o['user_id'] ?? '-') . ':' . $o['profile_id'] . ':' . $o['domain_ids'], $rows);
    check($r['queued'] === 5 && $r['duplicates'] === 0, 'upozornění za 3 weby: 5 zpráv ve frontě');
    check($plan === ["email:$annaId:$aId:2,3", "email:$annaId:$bId:1", "email:$cyrilId:$aId:2", "email:$cyrilId:$bId:1", "webhook:-:$cId:1,2"],
        'e-maily se slučují jen u webů se stejným profilem (vlastní profil webu, jinak výchozí), webhook jednou za své weby, Slack bez upozornění nic');
    $cyrilRow = $rows[2];
    $msg = json_decode($cyrilRow['message_json'], true);
    check($cyrilRow['locale'] === 'en' && str_starts_with($cyrilRow['subject'], 'Alerts: Beta') && str_starts_with($rows[0]['subject'], 'Upozornění: Beta, Gama'),
        'zpráva je v jazyce příjemce (Cyril: angličtina)');
    check(!str_contains($cyrilRow['subject'], "\n") && !str_contains($cyrilRow['subject'], "\r") && $msg['link'] === null && $msg['domains'][0]['name'] === 'Beta',
        'předmět na jeden řádek, odkaz jen http(s), weby zprávy uložené');
    $webhookCtx = array_values(array_filter($renderCalls, static fn (array $c): bool => $c['channel'] === 'webhook'))[0];
    check($webhookCtx['user'] === null && $webhookCtx['locale'] === 'cs' && count($webhookCtx['domains']) === 2, 'webhook: bez příjemce, jazyk instalace');
    $again = allstat_notify_enqueue($pdo, $config, ['type' => 'alerts', 'domain_ids' => [1, 2, 3], 'render' => $render, 'key' => 'alerts:2026-12-10']);
    check($again['queued'] === 0 && $again['duplicates'] === 5, 'stejný klíč se nezařadí dvakrát (opakovaný běh generátoru)');
    $weekly = allstat_notify_enqueue($pdo, $config, ['type' => 'weekly', 'domain_ids' => [1, 2], 'render' => static fn (array $ctx): ?array => $ctx['channel'] === 'email' && $ctx['user']['id'] === $bertId ? null : ['subject' => 'Týden'], 'key' => 'weekly:2026-W50']);
    check($weekly['queued'] === 3 && $weekly['skipped'] === 1, 'týdenní souhrn: Cyril, Anna a Slack; Bert bez obsahu se přeskočí');
    $sys = allstat_notify_enqueue($pdo, $config, ['type' => 'system', 'render' => static fn (array $ctx): array => ['subject' => 'Cron selhává'], 'key' => 'system:cron:1']);
    $sysRow = allstat_fetch_one($pdo, "SELECT * FROM allstat_outbox WHERE message_type = 'system'");
    check($sys['queued'] === 1 && (int) $sysRow['user_id'] === $annaId && (int) $sysRow['profile_id'] === $aId && $sysRow['domain_ids'] === null, 'systémová zpráva jde jen správci s odběrem přes výchozí profil');
    $threw = false;
    try {
        allstat_notify_enqueue($pdo, $config, ['type' => 'neznamy', 'render' => $render]);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'neznámý typ zprávy je chyba generátoru');

    echo "Odeslání fronty\n";
    $pdo->exec("UPDATE allstat_outbox SET status = 'cancelled' WHERE message_type IN ('weekly', 'system')");
    $sent = [];
    $mockResult = static fn (array $profile, array $env): array => $env['channel'] === 'webhook'
        ? ['ok' => false, 'error' => 'Služba má potíže (HTTP 503).', 'retry' => true]
        : ['ok' => true, 'error' => '', 'retry' => false];
    $stats = allstat_outbox_process($pdo, $config);
    $status = static fn (): array => array_column($pdo->query("SELECT CONCAT(channel, ':', IFNULL(user_id, '-'), ':', profile_id) AS k, status FROM allstat_outbox WHERE message_type = 'alerts' ORDER BY id")->fetchAll(), 'status', 'k');
    check($stats['sent'] === 3 && $stats['retry'] === 1 && $stats['limited'] === 1, 'dávka: 3 e-maily odešly, webhook čeká na další pokus, profil s limitem 1 za hodinu poslal jen jeden');
    $hook = allstat_fetch_one($pdo, "SELECT * FROM allstat_outbox WHERE channel = 'webhook' AND message_type = 'alerts'");
    $delay = strtotime($hook['next_attempt_at']) - time();
    check($hook['status'] === 'pending' && (int) $hook['attempts'] === 1 && $delay > 540 && $delay <= 600 && str_contains((string) $hook['last_error'], '503'), 'po 1. neúspěchu další pokus za 10 minut s chybou');
    $email = array_values(array_filter($sent, static fn (array $s): bool => $s['channel'] === 'email' && $s['to'] === 'cyril@example.invalid'))[0];
    check(str_contains($email['text'], 'You are receiving') || str_contains($email['text'], 'AllStat'), 'e-mail má patičku');
    check(!str_contains($email['html'], '<script>') && str_contains($email['html'], '&lt;script&gt;') && str_contains($email['text'], '– '), 'HTML e-mailu escapované, text s odrážkami');

    $pdo->exec("UPDATE allstat_outbox SET next_attempt_at = NOW() - INTERVAL 1 MINUTE WHERE channel = 'webhook'");
    allstat_outbox_process($pdo, $config);
    $hook = allstat_fetch_one($pdo, 'SELECT * FROM allstat_outbox WHERE id = ?', [$hook['id']]);
    $delay = strtotime($hook['next_attempt_at']) - time();
    check((int) $hook['attempts'] === 2 && $delay > 3500 && $delay <= 3600, 'po 2. neúspěchu další pokus za hodinu');
    $pdo->exec("UPDATE allstat_outbox SET next_attempt_at = NOW() - INTERVAL 1 MINUTE WHERE channel = 'webhook'");
    $stats = allstat_outbox_process($pdo, $config);
    $hook = allstat_fetch_one($pdo, 'SELECT * FROM allstat_outbox WHERE id = ?', [$hook['id']]);
    check($hook['status'] === 'failed' && (int) $hook['attempts'] === 3 && $stats['failed'] === 1, 'po 3. pokusu neodesláno natrvalo');
    check(allstat_outbox_admin_action($pdo, $annaId, (int) $hook['id'], 'retry')['ok'] && allstat_fetch_one($pdo, 'SELECT status, attempts FROM allstat_outbox WHERE id = ?', [$hook['id']]) === ['status' => 'pending', 'attempts' => 0],
        'správce může neodeslanou zprávu poslat znovu');
    check(allstat_outbox_admin_action($pdo, $annaId, (int) $hook['id'], 'cancel')['ok'] && !allstat_outbox_admin_action($pdo, $annaId, (int) $hook['id'], 'cancel')['ok'], 'čekající zprávu jde zrušit jen jednou');

    $mockResult = static fn (array $profile, array $env): array => ['ok' => false, 'error' => 'Server odmítl přihlášení.', 'retry' => false, 'code' => 'auth'];
    $pdo->exec("UPDATE allstat_outbox SET last_attempt_at = NOW() - INTERVAL 2 HOUR WHERE profile_id = $bId");
    $stats = allstat_outbox_process($pdo, $config);
    check($stats['failed'] === 1 && $status()["email:$cyrilId:$bId"] === 'failed', 'chyba bez šance na opravu (přihlášení) se neopakuje');

    // Propadnutí, zaseknuté zprávy, ztráta přístupu a odhlášení
    $mockResult = static fn (array $profile, array $env): array => ['ok' => true, 'error' => '', 'retry' => false];
    $mk = static function (string $key, int $userId, string $domains, int $profileId, string $type = 'alerts') use ($pdo): int {
        $pdo->prepare("INSERT INTO allstat_outbox (message_type, channel, profile_id, user_id, domain_id, domain_ids, locale, subject, message_json, dedupe_hash, status, attempts, next_attempt_at, created_at)
            VALUES (?, 'email', ?, ?, ?, ?, 'cs', 'Test', ?, ?, 'pending', 0, NOW(), NOW())")
            ->execute([$type, $profileId, $userId, (int) explode(',', $domains)[0], $domains, json_encode(allstat_notify_normalize_message(['subject' => 'Test'])), hash('sha256', $key)]);

        return (int) $pdo->lastInsertId();
    };
    $old = $mk('old', $annaId, '1', $aId);
    $pdo->exec("UPDATE allstat_outbox SET created_at = NOW() - INTERVAL 73 HOUR WHERE id = $old");
    $stuck = $mk('stuck', $annaId, '1', $aId);
    $pdo->exec("UPDATE allstat_outbox SET status = 'sending', attempts = 1, claimed_at = NOW() - INTERVAL 20 MINUTE WHERE id = $stuck");
    $lost = $mk('lost', $cyrilId, '1,2', $aId);
    $unsub = $mk('unsub', $bertId, '3', $aId);
    $pdo->exec("DELETE FROM allstat_user_domains WHERE user_id = $cyrilId AND domain_id = 2");
    $sent = [];
    $stats = allstat_outbox_process($pdo, $config);
    $st = static fn (int $id): array => allstat_fetch_one($pdo, 'SELECT status, attempts, last_error FROM allstat_outbox WHERE id = ?', [$id]);
    check($st($old)['status'] === 'cancelled' && str_contains((string) $st($old)['last_error'], '72'), 'zpráva starší než 72 hodin propadne');
    check($st($stuck)['status'] === 'sent' && (int) $st($stuck)['attempts'] === 2, 'zaseknutá zpráva (pád skriptu) se vrátí do fronty a odejde');
    check($st($lost)['status'] === 'cancelled' && str_contains((string) $st($lost)['last_error'], 'přístup'), 'příjemce bez přístupu k webu zprávy ji nedostane');
    check($st($unsub)['status'] === 'cancelled' && str_contains((string) $st($unsub)['last_error'], 'odběr'), 'příjemce, který odběr vypnul, ji nedostane');
    check(count($sent) === 1, 'odešla jen jedna zpráva');

    echo "Otisk instalace (kopie databáze)\n";
    $fp = allstat_delivery_fingerprint();
    check(preg_match('/^[a-f0-9]{64}$/', $fp) === 1 && $fp === allstat_delivery_fingerprint(), 'otisk je stálý hash');
    $foreign = str_repeat('a', 64);
    $pdo->prepare('UPDATE allstat_delivery_profiles SET fingerprints = ?')->execute([json_encode([$foreign])]);
    $copy1 = $mk('copy1', $annaId, '2', $aId);
    $copy2 = $mk('copy2', $annaId, '1', $bId);
    $pdo->exec("UPDATE allstat_outbox SET last_attempt_at = NOW() - INTERVAL 2 HOUR WHERE profile_id = $bId");
    $sent = [];
    $stats = allstat_outbox_process($pdo, $config);
    check($sent === [] && $stats['paused'] === 2 && $st($copy1)['status'] === 'pending', 'na jiném otisku se nic neodešle, zprávy čekají');
    $unconfirmed = allstat_delivery_unconfirmed($pdo);
    check(count($unconfirmed) === 1 && $unconfirmed[0]['fp'] === $fp && $unconfirmed[0]['sapi'] === 'cli', 'cron si zapamatuje otisk, na kterém čeká');
    $state = allstat_delivery_pause_state($pdo, allstat_delivery_profiles($pdo));
    check($state['web'] === true && count($state['profiles']) === 4 && count($state['seen']) === 1, 'správa ukáže pozastavení a otisk cronu');
    check(allstat_delivery_test_profile($pdo, $config, allstat_delivery_profile($pdo, $aId), $user($annaId))['ok'], 'zkušební zpráva jde i na pozastavené instalaci (jen správci)');
    $sent = [];
    check(allstat_delivery_confirm_install($pdo, $annaId, false) === 4, 'správce potvrdí odesílání pro všechny profily');
    $fps = allstat_delivery_profile_fingerprints(allstat_delivery_profile($pdo, $aId));
    check(in_array($fp, $fps, true) && in_array($foreign, $fps, true) && allstat_delivery_unconfirmed($pdo) === [], 'otisk přidán, původní zůstal (víc serverů)');
    $stats = allstat_outbox_process($pdo, $config);
    check($stats['sent'] === 2 && $stats['paused'] === 0, 'po potvrzení zprávy odejdou');
    $merged = json_decode(allstat_delivery_merge_fingerprints([], array_map(static fn (int $i): string => str_repeat((string) $i, 64), range(1, 7))), true);
    check(count($merged) === 5 && $merged[4] === str_repeat('7', 64), 'profil si pamatuje nejvýš 5 posledních otisků');
    $pdo->prepare('UPDATE allstat_delivery_profiles SET fingerprints = ?')->execute([json_encode([$foreign])]);
    $mk('discard', $annaId, '2', $aId);
    allstat_delivery_confirm_install($pdo, $annaId, true);
    check((int) $pdo->query("SELECT COUNT(*) FROM allstat_outbox WHERE status = 'pending'")->fetchColumn() === 0, 'potvrzení může čekající zprávy zahodit');

    echo "Limity a zkušební zpráva\n";
    $pdo->exec("UPDATE allstat_outbox SET last_attempt_at = NOW() - INTERVAL 2 HOUR");
    for ($i = 0; $i < 4; $i++) {
        $mk('lim' . $i, $annaId, '1', $bId);
    }
    $other = $mk('other', $annaId, '2', $aId);
    $pdo->exec("UPDATE allstat_outbox SET next_attempt_at = NOW() - INTERVAL 1 HOUR WHERE dedupe_hash IN ('" . implode("','", array_map(static fn (string $k): string => hash('sha256', $k), ['lim0', 'lim1', 'lim2', 'lim3'])) . "')");
    $sent = [];
    $stats = allstat_outbox_process($pdo, $config);
    check($stats['sent'] === 2 && $stats['limited'] === 3 && $st($other)['status'] === 'sent', 'limit profilu nezablokuje zprávy jiného profilu');
    $windows = allstat_delivery_rate_windows(['kind' => 'teams']);
    check($windows === [[300, 20], [3600, 90]] && allstat_delivery_rate_windows(['kind' => 'smtp', 'hourly_limit' => 0]) === [], 'Teams nejvýš 20 za 5 minut a 90 za hodinu, e-mail podle hodinového limitu');
    $profileA = allstat_delivery_profile($pdo, $aId);
    $test = allstat_delivery_test_profile($pdo, $config, $profileA, $user($annaId));
    check(!$test['ok'] && str_contains($test['message'], '10 sekund'), 'zkušební zprávu jde poslat nejvýš jednou za 10 sekund');
    $pdo->exec('UPDATE allstat_delivery_profiles SET last_test_at = NOW() - INTERVAL 1 MINUTE');
    $sent = [];
    $test = allstat_delivery_test_profile($pdo, $config, allstat_delivery_profile($pdo, $cId), $user($annaId));
    $testRow = allstat_fetch_one($pdo, "SELECT * FROM allstat_outbox WHERE message_type = 'test' ORDER BY id DESC LIMIT 1");
    check($test['ok'] && $sent[0]['channel'] === 'webhook' && $testRow['status'] === 'sent' && (int) allstat_delivery_profile($pdo, $cId)['last_test_ok'] === 1, 'test webhooku: odešle hned, zapíše výsledek a řádek do fronty');
    check(str_contains($sent[0]['url'], 'TAJNY-PODPIS') && !str_contains((string) $testRow['message_json'], 'TAJNY') && !str_contains((string) $testRow['last_error'], 'TAJNY'), 'adresa webhooku jde jen do transportu, ne do fronty');
    $warnings = allstat_delivery_sender_warnings(['kind' => 'smtp', 'from_email' => 'info@klient.cz', 'smtp_user' => 'ucet@hosting.cz', 'smtp_host' => 'smtp.gmail.com', 'smtp_security' => 'none']);
    check(count($warnings) === 3 && str_contains($warnings[0], '@klient.cz') && str_contains($warnings[1], 'Gmail'), 'varování: doména odesílatele jiná než účet SMTP, Gmail, nešifrované heslo');
    check(allstat_delivery_sender_warnings(['kind' => 'smtp', 'from_email' => 'info@mail.firma.cz', 'smtp_user' => 'info@firma.cz', 'smtp_host' => 'smtp.firma.cz', 'smtp_security' => 'ssl']) === [], 'subdoména odesílatele je v pořádku');

    echo "Podoba zpráv pro služby\n";
    $long = allstat_notify_normalize_message(['subject' => 'Dlouhá', 'intro' => 'Úvod', 'sections' => [['heading' => 'Řádky', 'lines' => array_map(static fn (int $i): string => "Řádek $i " . str_repeat('ž', 150), range(1, 200))]], 'link' => ['url' => 'https://stat.example.org/admin/', 'label' => 'Otevřít']]);
    $teams = json_decode(allstat_delivery_webhook_payload('teams', $long, 'Patička', 'alerts'), true);
    $teamsRaw = allstat_delivery_webhook_payload('teams', $long, 'Patička', 'alerts');
    check($teams['type'] === 'message' && $teams['attachments'][0]['contentType'] === 'application/vnd.microsoft.card.adaptive' && $teams['attachments'][0]['content']['version'] === '1.2'
        && $teams['attachments'][0]['content']['actions'][0]['url'] === 'https://stat.example.org/admin/', 'Teams: obálka Workflows s Adaptive Card a tlačítkem');
    check(strlen($teamsRaw) <= ALLSTAT_TEAMS_MAX_BYTES && strlen($teamsRaw) > ALLSTAT_TEAMS_MAX_BYTES - 1500 && str_contains($teamsRaw, 'zkrácená'), 'Teams: dlouhá zpráva zkrácená pod limit 28 KB s poznámkou');
    $evil = allstat_notify_normalize_message(['subject' => 'Zlo', 'intro' => '<!channel> @everyone <@123> & *tučně* [odkaz](https://zlo.example)', 'sections' => [['heading' => '', 'lines' => ['<https://zlo.example|klikni>']]]]);
    $slack = json_decode(allstat_delivery_webhook_payload('slack', $evil, 'Patička', 'alerts'), true);
    check(!str_contains($slack['text'], '<!channel>') && str_contains($slack['text'], '&lt;!channel&gt;') && !str_contains($slack['text'], '<https://zlo') && $slack['unfurl_links'] === false,
        'Slack: text escapovaný, žádné zmínky ani vložené odkazy');
    $discord = json_decode(allstat_delivery_webhook_payload('discord', $evil, 'Patička', 'alerts'), true);
    check($discord['allowed_mentions'] === ['parse' => []] && str_contains($discord['embeds'][0]['description'], '\\*tučně\\*') && str_contains($discord['embeds'][0]['description'], '\\[odkaz\\]'),
        'Discord: zmínky vypnuté, markdown escapovaný');
    $discordLong = json_decode(allstat_delivery_webhook_payload('discord', $long, 'Patička', 'alerts'), true);
    check(mb_strlen($discordLong['embeds'][0]['description']) <= ALLSTAT_DISCORD_MAX_DESCRIPTION && str_contains($discordLong['embeds'][0]['description'], 'zkrácená'), 'Discord: popis pod 4000 znaků');
    $generic = json_decode(allstat_delivery_webhook_payload('webhook', $long + ['domains' => [['id' => 1, 'name' => 'Alfa', 'url' => 'alfa.example.org']]], 'Patička', 'weekly'), true);
    check($generic['source'] === 'AllStat' && $generic['type'] === 'weekly' && $generic['domains'][0]['name'] === 'Alfa' && str_contains($generic['text'], 'Řádek 200'), 'obecný webhook: JSON s typem, weby a textem');
    $html = allstat_delivery_email_html($evil, 'Patička <b>');
    check(!str_contains($html, '<b>') && str_contains($html, '&lt;!channel&gt;'), 'e-mail: všechen text escapovaný');

    echo "SSRF\n";
    foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111', '2a00:1450:4001:82a::200e'] as $ip) {
        check(allstat_delivery_ip_is_public($ip), "veřejná adresa $ip projde");
    }
    foreach (['10.0.0.1', '127.0.0.1', '169.254.169.254', '172.16.5.4', '192.168.1.1', '100.64.0.1', '0.0.0.0', '198.18.0.1', '224.0.0.1', '255.255.255.255',
        '::1', '::', 'fe80::1', 'fc00::1', 'fd12:3456::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', '2001:db8::1', 'ff02::1', 'nesmysl'] as $ip) {
        check(!allstat_delivery_ip_is_public($ip), "soukromá nebo rezervovaná adresa $ip se odmítne");
    }
    $urlErr = static fn (string $url, array $cfg = []): ?string => allstat_webhook_url_error($url, 'webhook', $cfg ?: $config);
    check($urlErr('https://hooks.slack.com/services/T/B/X') === null, 'běžná adresa webhooku projde');
    foreach (['http://hooks.slack.com/x', 'https://localhost/x', 'https://intranet/x', 'https://router.lan/x', 'https://[::1]/x', 'https://127.0.0.1:8080/x',
        'https://169.254.169.254/latest/meta-data', 'https://user:heslo@hooks.slack.com/x', 'ftp://hooks.slack.com/x', "https://hooks.slack.com/x\nHost: evil", 'https:///x', 'file:///etc/passwd'] as $url) {
        check($urlErr($url) !== null, 'odmítnuto: ' . str_replace("\n", '\\n', $url));
    }
    check($urlErr('http://127.0.0.1:8080/hook', $localConfig) === null, 'místní adresa jen s výslovnou volbou allow_local_webhooks');

    $dnsTable = ['hooks.example.org' => ['93.184.216.34'], 'internal.example.org' => ['10.0.0.5'], 'mixed.example.org' => ['93.184.216.34', '192.168.0.10'], 'nxdomain.example.org' => [], 'v6.example.org' => ['2606:2800:220:1:248:1893:25c8:1946']];
    $target = allstat_webhook_target('https://hooks.example.org/hook?sig=TOKEN', $config);
    check($target['ok'] && $target['ip'] === '93.184.216.34' && $target['host'] === 'hooks.example.org' && $target['path'] === '/hook?sig=TOKEN' && $target['port'] === 443, 'cíl: IP zafixovaná pro spojení, hostitel pro certifikát');
    check(!allstat_webhook_target('https://internal.example.org/hook', $config)['ok'] && !allstat_webhook_target('https://mixed.example.org/hook', $config)['ok'], 'název, který se přeloží na soukromou IP (i jen jednu z více), se odmítne (DNS rebinding)');
    $nx = allstat_webhook_target('https://nxdomain.example.org/hook', $config);
    check(!$nx['ok'] && $nx['retry'] === true && str_contains($nx['error'], 'DNS'), 'nepřeložitelný název: chyba DNS, zkusí se znovu');
    check(allstat_webhook_target('https://v6.example.org/hook', $config)['ip'] === '2606:2800:220:1:248:1893:25c8:1946', 'jen IPv6 adresa projde');

    $httpCalls = [];
    $httpQueue = [['status' => 307, 'headers' => ['location' => 'https://internal.example.org/steal']]];
    $res = allstat_webhook_post('https://hooks.example.org/hook?sig=TOKEN', '{}', $config);
    check(!$res['ok'] && !$res['retry'] && count($httpCalls) === 1 && str_contains($res['error'], 'soukromé'), 'přesměrování na soukromou adresu se nenásleduje');
    $httpCalls = [];
    $httpQueue = [['status' => 302, 'headers' => ['location' => 'https://hooks.example.org/other']]];
    $res = allstat_webhook_post('https://hooks.example.org/hook', '{}', $config);
    check(!$res['ok'] && !$res['retry'] && count($httpCalls) === 1 && str_contains($res['error'], '302'), 'přesměrování 302 (změnilo by POST na GET) se nenásleduje');
    $httpCalls = [];
    $httpQueue = [['status' => 308, 'headers' => ['location' => '/v2/hook']], ['status' => 202]];
    $res = allstat_webhook_post('https://hooks.example.org/hook', '{"a":1}', $config);
    check($res['ok'] && count($httpCalls) === 2 && $httpCalls[1]['target']['path'] === '/v2/hook' && $httpCalls[1]['body'] === '{"a":1}', 'přesměrování 308 na veřejnou adresu se následuje se stejným tělem');
    $httpQueue = array_fill(0, 4, ['status' => 307, 'headers' => ['location' => 'https://hooks.example.org/loop']]);
    $res = allstat_webhook_post('https://hooks.example.org/hook', '{}', $config);
    check(!$res['ok'] && str_contains($res['error'], 'mnohokrát') && $httpQueue === [], 'nejvýš 3 přesměrování');
    $classify = static function (array $response) use (&$httpQueue, $config): array {
        $httpQueue = [$response];

        return allstat_webhook_post('https://hooks.example.org/hook?sig=TOKEN', '{}', $config);
    };
    $r429 = $classify(['status' => 429, 'headers' => ['retry-after' => '120']]);
    check(!$r429['ok'] && $r429['retry'] && $r429['retry_after'] === 120, 'HTTP 429: zkusí se znovu podle Retry-After');
    check($classify(['status' => 503, 'body' => 'down'])['retry'] === true && $classify(['status' => 0, 'error' => 'Connection refused'])['retry'] === true, 'HTTP 5xx a nenavázané spojení se zkusí znovu');
    $r404 = $classify(['status' => 404, 'body' => 'Not found https://hooks.example.org/hook?sig=TOKEN']);
    check(!$r404['ok'] && !$r404['retry'] && str_contains($r404['error'], 'smazán') && !str_contains($r404['error'], 'TOKEN'), 'HTTP 404: webhook zrušený, bez opakování a bez adresy v hlášce');
    $rTeams = $classify(['status' => 200, 'body' => 'Webhook message delivery failed with error: Microsoft Teams endpoint returned HTTP error 429']);
    check(!$rTeams['ok'] && $rTeams['retry'], 'Teams: limit hlášený v těle odpovědi 200 se pozná');
    check(allstat_delivery_safe_error('chyba https://x.example.org/a?sig=TOKEN token=abc password=heslo') === 'chyba [adresa] token=… password=…', 'hlášky bez adres a tokenů');
    $httpQueue = [['status' => 200]];
    $httpCalls = [];
    $GLOBALS['allstat_delivery_mock_backup'] = $GLOBALS['allstat_delivery_mock'];
    unset($GLOBALS['allstat_delivery_mock']);
    $dnsTable['prod-11.westeurope.logic.azure.com'] = ['20.50.2.1'];
    $realTest = allstat_delivery_send_webhook($config, allstat_delivery_profile($pdo, $cId), $long, 'Patička', 'alerts');
    $GLOBALS['allstat_delivery_mock'] = $GLOBALS['allstat_delivery_mock_backup'];
    check($realTest['ok'] && count($httpCalls) === 1 && $httpCalls[0]['target']['ip'] === '20.50.2.1' && str_contains($httpCalls[0]['target']['path'], 'sig=TAJNY-PODPIS')
        && strlen($httpCalls[0]['body']) <= ALLSTAT_TEAMS_MAX_BYTES, 'webhook z profilu: dešifrovaná adresa jde jen do spojení na ověřenou IP');

    echo "E-mail a chyby SMTP\n";
    allstat_delivery_load_phpmailer();
    check(\PHPMailer\PHPMailer\PHPMailer::VERSION === '7.5.0' && trim((string) file_get_contents(__DIR__ . '/../lib/vendor/phpmailer/VERSION')) === '7.5.0', 'přibalený PHPMailer 7.5.0');
    $p = ['kind' => 'smtp', 'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 587, 'from_email' => 'info@example.org'];
    $cls = static fn (array $err, string $ex = '', array $profile = []): array => allstat_delivery_smtp_classify(($profile ?: $p), $err, $ex);
    check($cls(['error' => 'Failed to connect to server', 'detail' => 'php_network_getaddresses: getaddrinfo for smtp.x failed: No such host is known.'])['code'] === 'dns', 'SMTP: neznámý server = DNS');
    check($cls(['error' => 'Failed to connect to server', 'detail' => 'Connection timed out (110)'])['code'] === 'connect', 'SMTP: blokovaný port = spojení');
    check($cls(['error' => 'STARTTLS command failed', 'smtp_code' => 454])['code'] === 'tls' && $cls(['error' => 'Failed to connect to server', 'detail' => 'SSL operation failed with code 1. OpenSSL Error messages: certificate verify failed'])['code'] === 'tls', 'SMTP: TLS a certifikát');
    $auth = $cls(['error' => 'Password command failed', 'detail' => 'Username and Password not accepted', 'smtp_code' => 535, 'smtp_code_ex' => '5.7.8']);
    check($auth['code'] === 'auth' && $auth['retry'] === false && str_contains($auth['error'], 'heslo aplikace') && str_contains($auth['error'], '535 5.7.8'), 'SMTP: odmítnuté přihlášení s radou pro Gmail, bez opakování');
    check($cls(['error' => 'MAIL FROM command failed', 'detail' => 'Sender address rejected', 'smtp_code' => 553])['code'] === 'sender', 'SMTP: odmítnutý odesílatel');
    check($cls(['error' => 'RCPT TO command failed', 'smtp_code' => 550])['code'] === 'recipient' && $cls(['error' => 'DATA END command failed', 'smtp_code' => 554])['code'] === 'data', 'SMTP: odmítnutý příjemce a zpráva');
    check($cls([], 'Could not instantiate mail function.', ['kind' => 'mail'])['code'] === 'mail', 'PHP mail(): srozumitelná chyba');
    // Skutečný PHPMailer proti zavřenému portu na tomto počítači (bez sítě ven): chyba spojení, heslo není v hlášce.
    unset($GLOBALS['allstat_delivery_mock']);
    $closed = ['id' => 0, 'kind' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => 9, 'smtp_security' => 'none', 'smtp_user' => 'u@example.org',
        'smtp_password_enc' => allstat_encrypt_secret('Heslo-Ktere-Nesmi-Ven', $config), 'from_email' => 'u@example.org', 'from_name' => 'Test', 'reply_to' => null];
    $res = allstat_delivery_send_email($config, $closed, 'anna@example.invalid', 'Anna', $long, 'Patička');
    $GLOBALS['allstat_delivery_mock'] = $GLOBALS['allstat_delivery_mock_backup'];
    check(!$res['ok'] && in_array($res['code'], ['connect', 'tls'], true) && !str_contains($res['error'], 'Heslo-Ktere'), 'skutečné SMTP na zavřený port: chyba spojení bez hesla v hlášce');
    check(!allstat_delivery_send_email($config, $closed, 'neplatny', 'X', $long, '')['ok'], 'neplatný příjemce se neposílá');

    echo "Opravy z revize\n";
    $reset = static fn () => $pdo->exec("UPDATE allstat_outbox SET status = 'cancelled' WHERE status = 'pending'") + $pdo->exec('UPDATE allstat_outbox SET last_attempt_at = NOW() - INTERVAL 2 HOUR');
    $reset();
    $dead1 = $mk('dead1', $annaId, '2', $aId);
    $dead2 = $mk('dead2', $annaId, '1', $aId);
    $alive = $mk('alive', $annaId, '1', $bId);
    $sent = [];
    $mockResult = static fn (array $profile, array $env): array => (int) $profile['id'] === $aId
        ? ['ok' => false, 'error' => 'Spojení se nenavázalo.', 'retry' => true, 'code' => 'connect']
        : ['ok' => true, 'error' => '', 'retry' => false];
    $stats = allstat_outbox_process($pdo, $config);
    check(count(array_filter($sent, static fn (array $s): bool => $s['profile'] === $aId)) === 1 && $st($alive)['status'] === 'sent' && $stats['deferred'] === 1
        && (int) $st($dead1)['attempts'] + (int) $st($dead2)['attempts'] === 1, 'profil bez spojení zkusí jen jednu zprávu, ostatní jeho zprávy počkají bez pokusu, jiný profil odešle');
    $untried = (int) $st($dead1)['attempts'] === 0 ? $dead1 : $dead2;
    $untriedWait = strtotime((string) allstat_fetch_one($pdo, 'SELECT next_attempt_at FROM allstat_outbox WHERE id = ?', [$untried])['next_attempt_at']) - time();
    check($untriedWait > 540 && $untriedWait <= 600, 'nezkoušené zprávy profilu počkají do dalšího pokusu zkoušené (další běh zkusí zase jen jednu)');
    $reset();
    $rcpt1 = $mk('rcpt1', $annaId, '2', $aId);
    $rcpt2 = $mk('rcpt2', $annaId, '1', $aId);
    $mockResult = static fn (array $profile, array $env): array => ['ok' => false, 'error' => 'Server odmítl příjemce.', 'retry' => false, 'code' => 'recipient'];
    $stats = allstat_outbox_process($pdo, $config);
    check($stats['failed'] === 2 && $stats['deferred'] === 0, 'odmítnutý příjemce profil nezastaví, další zpráva se zkusí');
    check(allstat_outbox_profile_blocked(['kind' => 'smtp'], ['ok' => false, 'code' => 'auth']) && !allstat_outbox_profile_blocked(['kind' => 'smtp'], ['ok' => false, 'code' => 'data', 'retry' => false])
        && allstat_outbox_profile_blocked(['kind' => 'smtp'], ['ok' => false, 'code' => 'data', 'retry' => true]) && !allstat_outbox_profile_blocked(['kind' => 'teams'], ['ok' => false, 'status' => 413])
        && allstat_outbox_profile_blocked(['kind' => 'slack'], ['ok' => false, 'status' => 404]) && !allstat_outbox_profile_blocked(['kind' => 'slack'], ['ok' => false, 'code' => 'message']),
        'co zastaví profil: přihlášení, limit, zrušený webhook; co ne: trvale odmítnutá zpráva, příliš velká zpráva, poškozený řádek');
    $reset();
    $h1 = $mk('h429a', $annaId, '1', $cId);
    $h2 = $mk('h429b', $annaId, '2', $cId);
    $pdo->exec("UPDATE allstat_outbox SET channel = 'webhook', user_id = NULL WHERE id IN ($h1, $h2)");
    $mockResult = static fn (array $profile, array $env): array => ['ok' => false, 'error' => 'HTTP 429', 'retry' => true, 'retry_after' => 900, 'status' => 429];
    $sent = [];
    allstat_outbox_process($pdo, $config);
    $wait = strtotime((string) allstat_fetch_one($pdo, 'SELECT next_attempt_at FROM allstat_outbox WHERE id = ?', [$h2])['next_attempt_at']) - time();
    check(count($sent) === 1 && (int) $st($h2)['attempts'] === 0 && $wait > 840 && $wait <= 900, 'limit služby (HTTP 429): ostatní zprávy webhooku počkají stejně dlouho bez spotřebování pokusu');
    $reset();
    $unrouted = $mk('unrouted', $annaId, '2', $dId);
    $pdo->exec("UPDATE allstat_outbox SET channel = 'webhook', user_id = NULL WHERE id = $unrouted");
    $mockResult = static fn (array $profile, array $env): array => ['ok' => true, 'error' => '', 'retry' => false];
    $sent = [];
    allstat_outbox_process($pdo, $config);
    check($sent === [] && $st($unrouted)['status'] === 'cancelled' && str_contains((string) $st($unrouted)['last_error'], 'přiřazený'), 'webhook, který už web zprávy nemá přiřazený, ji nepošle');
    $reset();
    allstat_delivery_assign_webhook($pdo, $annaId, [2], $cId, ['alerts'], true);
    $partial = $mk('partial', $annaId, '1,2', $cId);
    $pdo->exec("UPDATE allstat_outbox SET channel = 'webhook', user_id = NULL WHERE id = $partial");
    $sent = [];
    allstat_outbox_process($pdo, $config);
    check($sent === [] && $st($partial)['status'] === 'cancelled', 'webhook odpojený od jednoho z webů sloučené zprávy ji nepošle (data odpojeného webu do kanálu nesmí)');
    allstat_delivery_assign_webhook($pdo, $annaId, [2], $cId, ['alerts'], false);
    $root->query("SELECT GET_LOCK('allstat_outbox', 0)");
    $stats = allstat_outbox_process($pdo, $config);
    $root->query("SELECT RELEASE_LOCK('allstat_outbox')");
    check(empty($stats['locked']), 'zámek fronty patří jen této databázi (jiná instalace na stejném MySQL ji neblokuje)');

    $weeklyRender = static fn (array $ctx): array => ['subject' => 'Týden'];
    $one = allstat_notify_enqueue($pdo, $config, ['type' => 'weekly', 'domain_ids' => [1], 'render' => $weeklyRender, 'key' => 'weekly:davky']);
    $two = allstat_notify_enqueue($pdo, $config, ['type' => 'weekly', 'domain_ids' => [2], 'render' => $weeklyRender, 'key' => 'weekly:davky']);
    $three = allstat_notify_enqueue($pdo, $config, ['type' => 'weekly', 'domain_ids' => [1], 'render' => $weeklyRender, 'key' => 'weekly:davky']);
    check($one['queued'] > 0 && $two['queued'] > 0 && $three['queued'] === 0 && $three['duplicates'] === $one['queued'], 'stejný klíč s jinou sadou webů je nová zpráva, se stejnou sadou duplicita');
    $many = allstat_notify_enqueue($pdo, $config, ['type' => 'alerts', 'domain_ids' => range(1, ALLSTAT_OUTBOX_MAX_DOMAINS + 1), 'render' => $weeklyRender, 'key' => 'many']);
    check(in_array('too_many_domains', $many['warnings'], true), 'víc webů, než se vejde do jedné zprávy: varování too_many_domains');
    $pdo->prepare("INSERT INTO allstat_notify_subscriptions (user_id, domain_id, message_type) VALUES (?, NULL, 'system')")->execute([$annaId]);
    $sysTwice = allstat_notify_enqueue($pdo, $config, ['type' => 'system', 'render' => static fn (array $ctx): array => ['subject' => 'Jednou']]);
    check($sysTwice['queued'] === 1, 'zdvojený systémový odběr pošle jednu zprávu');
    $reset();

    $e = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'discord', 'name' => 'Discord', 'webhook_url' => 'https://discord.com/api/webhooks/1/TOKEN']);
    $efps = allstat_delivery_profile_fingerprints(allstat_delivery_profile($pdo, (int) $e['id']));
    check($e['ok'] && in_array($fp, $efps, true) && in_array($foreign, $efps, true), 'nový profil převezme otisky, které instalace už potvrdila (cron s jiným otiskem než web)');
    $pdo->prepare('UPDATE allstat_delivery_profiles SET fingerprints = ?')->execute([json_encode([$foreign])]);
    $e2 = allstat_delivery_save_profile($pdo, $config, $annaId, ['kind' => 'discord', 'name' => 'Discord 2', 'webhook_url' => 'https://discord.com/api/webhooks/2/TOKEN']);
    check(allstat_delivery_profile_fingerprints(allstat_delivery_profile($pdo, (int) $e2['id'])) === [$fp], 'na kopii DB nový profil cizí otisky nepřevezme');
    $staging = $mk('staging', $annaId, '2', (int) $e2['id']);
    $sent = [];
    $httpCalls = [];
    $stats = allstat_outbox_process($pdo, $config);
    check($sent === [] && $httpCalls === [] && $st($staging)['status'] === 'pending' && $stats['paused'] >= 1 && str_contains((string) ($stats['notice'] ?? ''), 'Potvrď odesílání'),
        'kopie DB nepošle nic ani přes profil založený až na ní (odběry skutečných lidí), cron to vypíše');
    check(allstat_delivery_install_paused($pdo) && count(allstat_delivery_pause_state($pdo, allstat_delivery_profiles($pdo))['profiles']) === count(allstat_delivery_profiles($pdo)),
        'výstraha pro správce na každé stránce administrace, pozastavené jsou všechny profily');
    $pdo->exec("DELETE FROM allstat_outbox WHERE id = $staging");
    $pdo->prepare('UPDATE allstat_delivery_profiles SET fingerprints = ?')->execute([json_encode([$foreign, $fp])]);
    check(!allstat_delivery_install_paused($pdo), 'po potvrzení výstraha zmizí');
    allstat_delivery_delete_profile($pdo, $annaId, (int) $e['id']);
    allstat_delivery_delete_profile($pdo, $annaId, (int) $e2['id']);

    $rowA = allstat_delivery_profile($pdo, $aId);
    $baseA = ['id' => $aId, 'name' => $rowA['name'], 'smtp_host' => $rowA['smtp_host'], 'smtp_port' => $rowA['smtp_port'], 'smtp_security' => $rowA['smtp_security'],
        'smtp_user' => $rowA['smtp_user'], 'from_email' => $rowA['from_email'], 'hourly_limit' => $rowA['hourly_limit']];
    check(allstat_delivery_save_profile($pdo, $config, $annaId, $baseA)['ok'], 'úprava profilu bez změny serveru heslo nechce');
    $moved = allstat_delivery_save_profile($pdo, $config, $annaId, ['smtp_host' => 'smtp.utocnik.example'] + $baseA);
    check(!$moved['ok'] && str_contains($moved['message'], 'heslo znovu') && allstat_delivery_profile($pdo, $aId)['smtp_host'] === $rowA['smtp_host'], 'změna serveru bez nového hesla se odmítne (uložené heslo neodejde jinam)');
    check(allstat_delivery_save_profile($pdo, $config, $annaId, ['smtp_host' => 'smtp2.example.org', 'smtp_password' => 'Nove-Heslo-1'] + $baseA)['ok'], 'se zadaným heslem změna serveru projde');
    $refuse = allstat_delivery_delete_profile($pdo, $annaId, $aId);
    check(!$refuse['ok'] && str_contains($refuse['message'], 'výchozí') && allstat_delivery_profile($pdo, $aId) !== null, 'výchozí profil nejde smazat, dokud existuje jiný e-mailový');

    $inv = allstat_delivery_send_email($config, $closed, 'jan..novak@example.org', 'Jan', $long, '');
    check(!$inv['ok'] && $inv['code'] === 'recipient' && $inv['retry'] === false, 'adresa, kterou PHPMailer odmítne, je chyba příjemce (nezastaví profil)');
    $teamsEvil = json_decode(allstat_delivery_webhook_payload('teams', $evil, 'Patička', 'alerts'), true);
    $teamsText = implode(' ', array_column($teamsEvil['attachments'][0]['content']['body'], 'text'));
    check(!str_contains($teamsText, '](') && str_contains($teamsText, "]\u{200B}("), 'Teams: text nemůže vložit markdown odkaz');
    check(!allstat_delivery_ip_is_public('::ffff:0:127.0.0.1') && !allstat_delivery_ip_is_public('::ffff:0:10.1.2.3'), 'IPv6 přeložená adresa (::ffff:0:0:0/96) se odmítne');
    check(allstat_webhook_resolve_location('https://a.example.org/x/hook?sig=1', '?sig=2') === 'https://a.example.org/x/hook?sig=2', 'relativní přesměrování jen s dotazem zachová cestu');
    check(str_contains(allstat_delivery_safe_error("\xff\xfe chyba spojení"), 'chyba spojení'), 'neplatné UTF-8 hlášku nevyprázdní');
    check($cls(['error' => 'Password command failed', 'detail' => 'Too many login attempts', 'smtp_code' => 454])['retry'] === true
        && $cls(['error' => 'RCPT TO command failed', 'smtp_code' => 452])['retry'] === true && $cls(['error' => 'DATA END command failed', 'smtp_code' => 552])['retry'] === false
        && $cls(['error' => 'DATA END command failed', 'smtp_code' => 451])['retry'] === true, 'SMTP: dočasné odmítnutí (4xx) se zkusí znovu, trvalé (5xx) ne');

    echo "Mazání webu, uživatele a profilu, údržba\n";
    $mk('del-web', $annaId, '2,3', $aId);
    $mk('del-web2', $annaId, '3', $aId);
    allstat_delete_domain($pdo, $annaId, 3);
    $left = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
    check($left('SELECT COUNT(*) FROM allstat_outbox WHERE FIND_IN_SET(3, domain_ids) > 0 OR domain_id = 3') === 0 && $left('SELECT COUNT(*) FROM allstat_notify_subscriptions WHERE domain_id = 3') === 0
        && $left('SELECT COUNT(*) FROM allstat_domain_webhooks WHERE domain_id = 3') === 0, 'smazání webu smaže jeho odběry, webhooky a zprávy (i sloučené)');
    allstat_delete_user($pdo, $annaId, $cyrilId);
    check($left("SELECT COUNT(*) FROM allstat_outbox WHERE user_id = $cyrilId") === 0 && $left("SELECT COUNT(*) FROM allstat_notify_subscriptions WHERE user_id = $cyrilId") === 0, 'smazání uživatele smaže jeho odběry a zprávy');
    $mk('del-profile', $annaId, '1', $bId);
    check(allstat_delivery_delete_profile($pdo, $annaId, $bId)['ok'] && $left("SELECT COUNT(*) FROM allstat_outbox WHERE profile_id = $bId AND status = 'pending'") === 0
        && allstat_delivery_routes($pdo)[1]['email'] === null, 'smazání profilu zruší jeho čekající zprávy, web přejde na výchozí');
    allstat_delivery_delete_profile($pdo, $annaId, $aId);
    $none = allstat_notify_enqueue($pdo, $config, ['type' => 'alerts', 'domain_ids' => [1], 'render' => $render, 'key' => 'bez-vychoziho']);
    check(in_array('no_default_profile', $none['warnings'], true) && $none['skipped'] > 0, 'bez výchozího profilu: e-maily se nezařadí a generátor dostane varování');
    $pdo->exec("UPDATE allstat_outbox SET created_at = NOW() - INTERVAL 40 DAY WHERE status IN ('sent', 'cancelled')");
    $failedOld = $mk('failed-old', $annaId, '1', $cId);
    $pdo->exec("UPDATE allstat_outbox SET status = 'failed', created_at = NOW() - INTERVAL 40 DAY WHERE id = $failedOld");
    $pdo->exec("DELETE FROM allstat_settings WHERE setting_key = 'storage.last_maintenance_date'");
    allstat_run_light_maintenance($pdo);
    check($left("SELECT COUNT(*) FROM allstat_outbox WHERE status IN ('sent', 'cancelled')") === 0 && $left("SELECT COUNT(*) FROM allstat_outbox WHERE id = $failedOld") === 1, 'údržba maže odeslané a zrušené zprávy po 30 dnech, neodeslané drží 90');

    echo "Texty\n";
    $source = '';
    foreach (['lib/delivery.php', 'lib/delivery-transport.php', 'admin/delivery.php', 'admin/notifications.php', 'assets/js/delivery.js'] as $file) {
        $source .= (string) file_get_contents(__DIR__ . '/../' . $file);
    }
    check(!preg_match('/[\x{2014}\x{2022}\x{00B7}]/u', $source), 'nové soubory bez dlouhé pomlčky a puntíků');

    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
    $root->exec("DROP DATABASE IF EXISTS `$migName`");
}
