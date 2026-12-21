<?php

/**
 * AllStat denní sync cron.
 *
 * HTTP:  https://example.com/allstat/cron/sync.php?secret=XXX[&force=1][&only=ID]
 *        (secret jde poslat i hlavičkou X-Cron-Secret, ať není v adrese a v logu serveru)
 * CLI:   php cron/sync.php XXX [--force] [--only=ID] [--outbox]
 *
 * only=ID zpracuje jen jedno napojení (ruční opakování po výpadku jednoho zdroje); ostatní zdroje se nevolají,
 * takže se zbytečně nečerpají jejich denní limity (Clarity 10 volání denně).
 *
 * Fronta zpráv (lib/delivery.php): po syncu zařadí generátory (lib/notify-generators.php) upozornění a týdenní
 * souhrn (příjemcům, kterým nastal jejich den) a systémovou zprávu správcům (nová verze, výpadek cronu, nedoběhlé
 * dávky, selhávající sync a odesílání, bezpečnostní události), pak se odešle dávka čekajících zpráv (e-maily, webhooky)
 * s opakováním.
 * outbox=1 (CLI --outbox) zpracuje jen frontu bez syncu, třeba z častějšího cronu kvůli opakovaným pokusům.
 *
 * Secret je v Nastavení (sync.cron_secret). Iteruje všechna zapnutá napojení
 * a stáhne posledních 7 dní (incremental). Backfill historie se dělá ručně.
 *
 * Dávkový režim (Nastavení → cron, sync.cron_max_connections / sync.cron_max_seconds > 0): jedno spuštění
 * zpracuje jen omezený počet napojení (nebo jen po danou dobu) a další spuštění pokračuje napojeními, která
 * dnes ještě nedošla. Cron se pak pouští častěji (např. co 10 minut v noci). Každé napojení dojde nejvýš
 * jednou denně, i když skončí chybou; force=1 vezme znovu všechna. Bez limitů se chová jako dřív.
 */

$isCli = PHP_SAPI === 'cli';
$config = require __DIR__ . '/../config.php';
date_default_timezone_set($config['app']['timezone']);

require_once __DIR__ . '/../lib/helpers.php';
// Data pro AI, feedy a cron jsou vždy česky (jejich podobu čtou jiné programy), bez ohledu na cookie jazyka.
allstat_locale('cs');
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/sync.php';

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
}

$pdo = allstat_db($config);
if (!$pdo || !allstat_tables_ready($pdo)) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'message' => 'Databáze není připravená.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$expectedSecret = (string) allstat_setting($pdo, 'sync.cron_secret', '');
$providedSecret = $isCli ? (string) ($argv[1] ?? '') : (string) ($_GET['secret'] ?? $_SERVER['HTTP_X_CRON_SECRET'] ?? '');

if ($expectedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Neplatný cron secret.'], JSON_UNESCAPED_UNICODE);
    exit;
}

@set_time_limit(0);
ignore_user_abort(true);

// Jen fronta zpráv, bez syncu: nečerpá limity API, hodí se pro častější cron kvůli opakovaným pokusům o odeslání.
if ($isCli ? in_array('--outbox', $argv, true) : (string) ($_GET['outbox'] ?? '') === '1') {
    $outboxBudget = (int) allstat_setting($pdo, 'sync.cron_max_seconds', '0');
    echo json_encode(['ok' => true, 'outbox' => allstat_cron_outbox($pdo, $config, $isCli, $outboxBudget > 0 ? $outboxBudget : null)], JSON_UNESCAPED_UNICODE | ($isCli ? JSON_PRETTY_PRINT : 0));
    exit;
}

// Zámek: běh, který ještě nedoběhl, se nesmí potkat s dalším spuštěním (dávky co pár minut). MySQL ho uvolní
// samo i při pádu skriptu (konec spojení).
if ((int) $pdo->query("SELECT GET_LOCK('allstat_cron_sync', 0)")->fetchColumn() !== 1) {
    echo json_encode(['ok' => true, 'message' => 'Předchozí běh ještě pokračuje, toto spuštění nic nedělá.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Předchozí běh pro systémové zprávy (výpadek cronu, nedoběhlé dávky): přečíst dřív, než ho tento běh přepíše.
$previousRun = ['at' => (string) allstat_setting($pdo, 'sync.last_cron_run', ''), 'summary' => (string) allstat_setting($pdo, 'sync.last_cron_summary', '')];

$force = $isCli ? in_array('--force', $argv, true) : (string) ($_GET['force'] ?? '') === '1';
$only = 0;
if ($isCli) {
    foreach ($argv as $arg) {
        if (preg_match('/^--only=(\d+)$/', (string) $arg, $m)) {
            $only = (int) $m[1];
        }
    }
} else {
    $only = max(0, (int) ($_GET['only'] ?? $_SERVER['HTTP_X_CRON_ONLY'] ?? 0));
}
$maxConnections = max(0, (int) allstat_setting($pdo, 'sync.cron_max_connections', '0'));
$maxSeconds = max(0, (int) allstat_setting($pdo, 'sync.cron_max_seconds', '0'));
$batchMode = $maxConnections > 0 || $maxSeconds > 0;
$todayStart = (new DateTimeImmutable('today'))->format('Y-m-d H:i:s');
$startedAt = microtime(true);

$start = allstat_incremental_start_date();
$end = allstat_incremental_end_date();
// Nejdéle čekající napojení první (nikdy nezpracovaná, pak nejstarší last_cron_at), aby se při dávkách žádné nezasekávalo.
$connections = allstat_source_connections($pdo);
usort($connections, static fn (array $a, array $b): int => [(string) ($a['last_cron_at'] ?? ''), (int) $a['id']] <=> [(string) ($b['last_cron_at'] ?? ''), (int) $b['id']]);
$markCron = $pdo->prepare('UPDATE domain_sources SET last_cron_at = ? WHERE id = ?');
$results = [];
$okCount = 0;
$skipCount = 0;
$errCount = 0;
$failures = [];
$doneToday = 0;
$remaining = 0;

foreach ($connections as $row) {
    if ($only > 0 && (int) $row['id'] !== $only) {
        continue;
    }
    if ((int) ($row['is_enabled'] ?? 0) !== 1) {
        $skipCount++;
        continue;
    }

    if ($batchMode && !$force && $only === 0 && (string) ($row['last_cron_at'] ?? '') >= $todayStart) {
        $doneToday++;
        continue;
    }

    $processed = $okCount + $errCount;
    if (($maxConnections > 0 && $processed >= $maxConnections) || ($maxSeconds > 0 && microtime(true) - $startedAt >= $maxSeconds)) {
        $remaining++;
        continue;
    }

    // Re-load with decrypted config_json + fresh token fields.
    $connection = allstat_get_connection($pdo, (int) $row['id']);
    if (!$connection) {
        continue;
    }

    // Označit už před syncem: když sync jednoho napojení skončí fatální chybou (paměť, časový limit), napojení
    // se tím posune na konec fronty a další běhy cronu na něm neuváznou.
    $markCron->execute([(new DateTimeImmutable('now'))->format('Y-m-d H:i:s'), (int) $connection['id']]);
    $result = allstat_sync_connection($pdo, $config, $connection, $start, $end, 'cron');
    if (!empty($result['busy'])) {
        // Napojení zrovna stahuje někdo ručně: není to chyba a další dávka cronu ho zkusí znovu.
        $markCron->execute([$row['last_cron_at'] ?? null, (int) $connection['id']]);
        if ($batchMode) { $remaining++; } // bez dávek další běh přijde až zítra a upozornění dne na něj nesmí čekat
        continue;
    }
    $results[] = [
        'id' => (int) $connection['id'],
        'domain' => $connection['domain_url'],
        'provider' => $connection['provider_key'],
        'ok' => $result['ok'],
        'message' => $result['message'],
    ];
    $result['ok'] ? $okCount++ : $errCount++;
    if (!$result['ok']) {
        $failures[] = ['domain' => (string) ($connection['domain_name'] ?? $connection['domain_url'] ?? ''), 'source' => (string) ($connection['source_name'] ?? $connection['provider_key'] ?? ''), 'message' => (string) $result['message']];
    }
}

if ($only === 0) {
    allstat_add_sync_log_global($pdo, $okCount, $errCount, $skipCount, $batchMode ? [$remaining, $doneToday + $okCount + $errCount] : null);
}

// Upozornění a týdenní souhrn až po dokončeném syncu dne (v dávkovém režimu běh, po kterém nezbývá žádné napojení),
// ještě pod zámkem, aby se generátory dvou běhů nepotkaly. Podrobnosti v allstat_cron_notify().
$notify = $only === 0 ? allstat_cron_notify($pdo, $config, $batchMode, $remaining === 0, $okCount + $errCount > 0) : null;

// Kontrola nové verze AllStatu (nejvýš jednou za 12 h, jen instalace z veřejného balíčku); chyba sítě cron neshodí.
$updateStatus = null;
try {
    if ($only === 0 && is_file(__DIR__ . '/../lib/updater.php')) {
        require_once __DIR__ . '/../lib/updater.php';
        $updateStatus = allstat_update_check($pdo);
    }
} catch (Throwable) {
}

// Systémová zpráva správcům v každém běhu (jen celé běhy, ne --only), ještě pod zámkem cronu.
$system = $only === 0 ? allstat_cron_system($pdo, $config, [
    'prev_run' => $previousRun['at'],
    'prev_summary' => $previousRun['summary'],
    'ok' => $okCount,
    'err' => $errCount,
    'enabled' => $okCount + $errCount + $doneToday + $remaining,
    'batch' => $batchMode,
    'remaining' => $remaining,
    'failures' => $failures,
    'update' => $updateStatus,
]) : null;
$pdo->query("SELECT RELEASE_LOCK('allstat_cron_sync')");

// Fronta zpráv po syncu (zprávy zařazené generátory odejdou ještě v tomto běhu). Chyba odesílání sync neshodí.
// HTTP cron s limitem dávky dostane jen zbytek času, aby ho hosting neukončil uprostřed odesílání.
$outbox = $only === 0 ? allstat_cron_outbox($pdo, $config, $isCli, $maxSeconds > 0 ? (int) floor($maxSeconds - (microtime(true) - $startedAt)) : null) : null;

if ($only > 0 && $okCount + $errCount === 0) {
    echo json_encode(['ok' => false, 'message' => 'Napojení ' . $only . ' neexistuje nebo je vypnuté.'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'ok' => $errCount === 0,
    'only' => $only > 0 ? $only : null,
    'range' => $start . ' → ' . $end,
    'synced' => $okCount,
    'errors' => $errCount,
    'skipped_disabled' => $skipCount,
    'batch' => $batchMode ? ['max_connections' => $maxConnections, 'max_seconds' => $maxSeconds, 'done_earlier_today' => $doneToday, 'remaining' => $remaining] : null,
    'notify' => $notify,
    'system' => $system,
    'outbox' => $outbox,
    'results' => $results,
], JSON_UNESCAPED_UNICODE | ($isCli ? JSON_PRETTY_PRINT : 0));

/**
 * Generátory zpráv (lib/notify-generators.php): upozornění a týdenní souhrn do fronty. Kdy a co běží, rozhoduje
 * allstat_notify_cron_plan(). Chybějící soubor, tabulky z rozpracované aktualizace nebo chyba generátoru nesmí
 * shodit cron.
 */
function allstat_cron_notify(PDO $pdo, array $config, bool $batchMode, bool $syncDone, bool $syncedSomething): ?array
{
    try {
        if (!is_file(__DIR__ . '/../lib/notify-generators.php') || !is_file(__DIR__ . '/../lib/delivery.php')) {
            return null;
        }
        require_once __DIR__ . '/../lib/notify-generators.php';
        if (!allstat_table_exists($pdo, 'allstat_outbox')) {
            return null;
        }
        $today = date('Y-m-d');
        $plan = allstat_notify_cron_plan($batchMode, $syncDone, $syncedSomething, (int) date('G'), (string) allstat_setting($pdo, 'notify.alerts_day', ''), $today);
        if ($plan === null) {
            return null;
        }
        $out = allstat_notify_generate_all($pdo, $config, null, $plan['alerts']);
        if ($plan['alerts']) {
            allstat_set_setting($pdo, 'notify.alerts_day', $today);
        }
        if ($plan['partial']) {
            $out['warning'] = 'Sync dne nedoběhl, upozornění a souhrn jsou z neúplných dat. Zvyš limit dávky nebo spouštěj cron častěji.';
        }

        return $out;
    } catch (Throwable $exception) {
        error_log('AllStat cron: generátory zpráv selhaly: ' . $exception->getMessage());

        return ['error' => mb_substr($exception->getMessage(), 0, 200)];
    }
}

/**
 * Systémová zpráva správcům (lib/notify-generators.php, allstat_notify_generate_system). Chybějící soubor, tabulky
 * z rozpracované aktualizace nebo chyba generátoru nesmí shodit cron.
 */
function allstat_cron_system(PDO $pdo, array $config, array $run): ?array
{
    try {
        if (!is_file(__DIR__ . '/../lib/notify-generators.php') || !is_file(__DIR__ . '/../lib/delivery.php')) {
            return null;
        }
        require_once __DIR__ . '/../lib/notify-generators.php';
        if (!allstat_table_exists($pdo, 'allstat_outbox')) {
            return null;
        }

        return allstat_notify_generate_system($pdo, $config, $run);
    } catch (Throwable $exception) {
        error_log('AllStat cron: systémové zprávy selhaly: ' . $exception->getMessage());

        return ['error' => mb_substr($exception->getMessage(), 0, 200)];
    }
}

/**
 * Odešle dávku fronty zpráv (lib/delivery.php). Chybějící soubor nebo chyba nesmí shodit cron.
 * Příkazová řádka nemá časový limit webu: víc zpráv a víc času (denní cron musí stihnout týdenní souhrny do 72 h).
 * $secondsLeft = zbytek rozpočtu HTTP cronu (sync.cron_max_seconds; null = bez limitu, 60 s). Vyčerpaný rozpočet
 * (sync se přetáhl) dá frontě jen 15 s.
 */
function allstat_cron_outbox(PDO $pdo, array $config, bool $isCli, ?int $secondsLeft): ?array
{
    try {
        if (!is_file(__DIR__ . '/../lib/delivery.php')) {
            return null;
        }
        require_once __DIR__ . '/../lib/delivery.php';
        if (!allstat_table_exists($pdo, 'allstat_outbox')) {
            return null;
        }

        if ($isCli) {
            return allstat_outbox_process($pdo, $config, 300, 240);
        }

        return allstat_outbox_process($pdo, $config, 100, $secondsLeft === null ? 60 : max(15, min(60, $secondsLeft)));
    } catch (Throwable $exception) {
        error_log('AllStat cron: fronta zpráv selhala: ' . $exception->getMessage());

        return ['error' => mb_substr($exception->getMessage(), 0, 200)];
    }
}

function allstat_add_sync_log_global(PDO $pdo, int $ok, int $err, int $skip, ?array $batch): void
{
    // Audit-style line tied to first domain/source if any; otherwise a settings note.
    allstat_set_setting($pdo, 'sync.last_cron_run', (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'));
    allstat_set_setting($pdo, 'sync.last_cron_summary', sprintf('ok=%d err=%d skip=%d', $ok, $err, $skip) . ($batch !== null ? sprintf(' zbývá=%d hotovo_dnes=%d', $batch[0], $batch[1]) : ''));
}
