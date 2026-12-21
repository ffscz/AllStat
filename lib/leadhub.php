<?php

/**
 * Leadhub (https://api.leadhub.co/docs): e-mailové a SMS kampaně, automatizace, pop-upy, objednávky připsané
 * kampaním, listy a segmenty. Token jde v hlavičce Authorization bez „Bearer“. Potřebná oprávnění tokenu:
 * campaigns:read, jobs:read, orders:read, interest_lists:read, subscriptions:read, segments:read.
 *
 * Statistiky, objednávky kampaní, stav listů a velikost segmentů dává API jen jako asynchronní job
 * (202 + job_id, pak /jobs/{id} a /jobs/{id}/result = gzip JSONL). Na token smí čekat jen jeden job,
 * endpointy mají limit 1 dotaz za sekundu, seznam listů a segmentů 1 za minutu. Volání proto jdou za sebou
 * s odstupem a sync má časový rozpočet: co nestihne, doplní další běh (kampaně bez statistik mají přednost).
 *
 * Jednorázové kampaně (targeted-*) vrací vždy celoživotní čísla (období API u nich ignoruje). Atribuce
 * objednávek je nejvýš 30 dní, takže kampaně mladší než ALLSTAT_EMAIL_RECENT_DAYS se obnovují při každém
 * běhu, starší jednou za ALLSTAT_EMAIL_REFRESH_DAYS (zrušená objednávka zmizí z atribuce i zpětně).
 * Automatizace (incremental-*) a pop-upy mají celoživotní čísla, obnovují se při každém běhu; denní vývoj
 * odeslaných e-mailů automatizací vzniká ze snímku automation_sent_total. Ukládání a přepočet: lib/email.php.
 */

require_once __DIR__ . '/email.php';

const ALLSTAT_LEADHUB_BASE = 'https://api.leadhub.co';
/** Odstup mezi voláními v mikrosekundách (limit 1 dotaz za sekundu na endpoint). */
const ALLSTAT_LEADHUB_SPACING_US = 1100000;
const ALLSTAT_LEADHUB_SEGMENTS_MAX = 50;
/** Nejdelší čekání na jeden job v sekundách. */
const ALLSTAT_LEADHUB_JOB_WAIT = 90;
/** Kampaň (2 joby), list nebo segment se začne, jen když do konce časového rozpočtu zbývá aspoň tolik sekund. */
const ALLSTAT_LEADHUB_ITEM_RESERVE = 15;
/** Čekání na rozjetý job smí rozpočet přetáhnout nejvýš o tolik sekund (web utíná požadavky kolem 100 s). */
const ALLSTAT_LEADHUB_GRACE = 10;
/** Po tolika chybách za sebou běh skončí (výpadek API), zbytek doplní další běh. */
const ALLSTAT_LEADHUB_MAX_FAILURES = 3;
/** Největší rozbalený výsledek jobu v bajtech (paměť sdíleného hostingu). */
const ALLSTAT_LEADHUB_RESULT_MAX = 64 * 1024 * 1024;
/** Stavy, ve kterých kampaň ještě nic neodeslala nebo zmizela. */
const ALLSTAT_LEADHUB_SKIP_STATES = ['draft', 'scheduled', 'deleted'];

/** Druh kampaně v AllStatu podle campaign_type Leadhubu. */
function allstat_leadhub_kind(string $type): ?string
{
    return match ($type) {
        'targeted-emailing' => 'campaign',
        'targeted-emailing-ab' => 'ab',
        'targeted-sms' => 'sms',
        'incremental-emailing' => 'automation',
        'incremental-sms' => 'sms_automation',
        'popup' => 'popup',
        default => null,
    };
}

/** Atribuční model z nastavení napojení, jen z povolených hodnot. */
function allstat_leadhub_model(array $connection): string
{
    $cfg = json_decode((string) ($connection['config_json'] ?? ''), true);
    $model = is_array($cfg) ? (string) ($cfg['attribution_model'] ?? '') : '';

    return array_key_exists($model, allstat_leadhub_attribution_models()) ? $model : 'v24h7d';
}

/** Datum a čas z API (ISO, UTC) v časové zóně aplikace. */
function allstat_leadhub_time(mixed $value): ?DateTimeImmutable
{
    if (!is_string($value) || $value === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    } catch (Throwable) {
        return null;
    }
}

function allstat_leadhub_error(array $resp): string
{
    $status = (int) ($resp['status'] ?? 0);
    $json = is_array($resp['json'] ?? null) ? $resp['json'] : [];
    $parts = [];
    foreach (['error', 'code', 'error_code', 'message', 'error_message', 'detail'] as $k) {
        if (isset($json[$k]) && is_scalar($json[$k]) && (string) $json[$k] !== '') {
            $parts[] = (string) $json[$k];
        }
    }
    $detail = $parts ? implode(': ', array_unique($parts)) : mb_substr(trim(strip_tags((string) ($resp['body'] ?? ''))), 0, 160);
    if ($status === 0) {
        return 'Leadhub API: ' . allstat_http_transport_detail($resp);
    }
    if ($status === 401 || $status === 403) {
        return 'Leadhub API HTTP ' . $status . ': token neplatí nebo nemá potřebná oprávnění (campaigns:read, jobs:read, orders:read, interest_lists:read, subscriptions:read, segments:read). ' . $detail;
    }

    return 'Leadhub API HTTP ' . $status . ($detail !== '' ? ': ' . $detail : '');
}

/**
 * Jedno volání API s odstupem od předchozího a opakováním při překročení limitu (429).
 * V testech (CLI s podstrčenými odpověďmi) se nečeká.
 */
function allstat_leadhub_request(string $base, string $token, string $path, array $query = [], ?int $maxBytes = null, ?float $stopAt = null): array
{
    static $last = 0.0;
    $mocked = PHP_SAPI === 'cli' && isset($GLOBALS['allstat_http_mock']);
    $url = rtrim($base, '/') . $path . ($query ? '?' . http_build_query($query) : '');
    for ($attempt = 0; ; $attempt++) {
        if (!$mocked) {
            $wait = (int) (ALLSTAT_LEADHUB_SPACING_US - (microtime(true) - $last) * 1000000);
            if ($wait > 0) {
                usleep($wait);
            }
        }
        // Bez přesměrování: hlavička s tokenem nesmí odejít jinému hostiteli.
        $resp = allstat_http_request('GET', $url, ['Authorization' => $token, 'Accept' => 'application/json'], null, 60, false, $maxBytes);
        $last = microtime(true);
        if ((int) $resp['status'] !== 429 || $attempt >= 3) {
            return $resp;
        }
        if (!$mocked) {
            $retry = max(2, min(60, (int) ($resp['headers']['retry-after'] ?? 0) ?: 2 ** ($attempt + 1)));
            if ($stopAt !== null && microtime(true) + $retry > $stopAt) {
                return $resp;
            }
            usleep($retry * 1000000);
        }
    }
}

/** GET s odpovědí JSON, jinak výjimka se srozumitelnou hláškou a kódem HTTP. */
function allstat_leadhub_get(string $base, string $token, string $path, array $query = [], ?float $stopAt = null): array
{
    $resp = allstat_leadhub_request($base, $token, $path, $query, null, $stopAt);
    if ((int) $resp['status'] !== 200 || !is_array($resp['json'])) {
        throw new RuntimeException(allstat_leadhub_error($resp), (int) $resp['status']);
    }

    return $resp['json'];
}

/**
 * Spustí job, počká na dokončení a vrátí řádky výsledku (gzip JSONL). Výjimka nese kód: HTTP stav, 422 job
 * selhal, 408 job nedoběhl včas, 502 nečitelný výsledek (prázdné pole by objednávky kampaně smazalo).
 */
function allstat_leadhub_job(string $base, string $token, string $path, array $query = [], ?float $stopAt = null): array
{
    $resp = allstat_leadhub_request($base, $token, $path, $query, null, $stopAt);
    $jobId = (string) ($resp['json']['job_id'] ?? '');
    if ((int) $resp['status'] !== 202 || $jobId === '' || !preg_match('/^[A-Za-z0-9_-]{1,100}$/', $jobId)) {
        throw new RuntimeException(allstat_leadhub_error($resp), (int) $resp['status']);
    }
    $waitUntil = min(microtime(true) + ALLSTAT_LEADHUB_JOB_WAIT, $stopAt ?? INF);
    do {
        $info = allstat_leadhub_get($base, $token, '/jobs/' . $jobId, [], $stopAt);
        $state = (string) ($info['state'] ?? '');
        if ($state === 'failed') {
            $err = $info['errors'][0] ?? [];
            throw new RuntimeException('Leadhub job selhal: ' . mb_substr(trim(((string) ($err['error_code'] ?? '')) . ' ' . ((string) ($err['error_message'] ?? ''))), 0, 160), 422);
        }
        if ($state !== 'done' && microtime(true) > $waitUntil) {
            throw new RuntimeException('Leadhub job nedoběhl včas, zkusí se při dalším běhu.', 408);
        }
    } while ($state !== 'done');

    $result = allstat_leadhub_request($base, $token, '/jobs/' . $jobId . '/result', [], 50 * 1024 * 1024, $stopAt);
    if ((int) $result['status'] !== 200) {
        throw new RuntimeException(allstat_leadhub_error($result), (int) $result['status']);
    }
    $body = (string) $result['body'];
    if (str_starts_with($body, "\x1f\x8b")) {
        $body = @gzdecode($body, ALLSTAT_LEADHUB_RESULT_MAX);
        if (!is_string($body)) {
            throw new RuntimeException('Leadhub: výsledek jobu nejde rozbalit.', 502);
        }
    }
    $rows = [];
    foreach (preg_split('/\r?\n/', $body) as $line) {
        if (trim($line) === '') {
            continue;
        }
        $row = json_decode($line, true);
        if (!is_array($row)) {
            throw new RuntimeException('Leadhub: výsledek jobu není čitelný (JSONL).', 502);
        }
        $rows[] = $row;
    }

    return $rows;
}

/** Všechny kampaně podniku (stránky po 20 od 0, konec = prázdná nebo neúplná stránka). */
function allstat_leadhub_campaigns(string $base, string $token): array
{
    $all = [];
    for ($page = 0; $page < 500; $page++) {
        $rows = allstat_leadhub_get($base, $token, '/campaigns', ['page' => $page]);
        foreach ($rows as $row) {
            if (is_array($row) && (string) ($row['campaign_id'] ?? '') !== '') {
                $all[] = $row;
            }
        }
        if (count($rows) < 20) {
            break;
        }
    }

    return $all;
}

/** Základní údaje kampaně ze seznamu → sloupce email_campaigns (bez statistik). */
function allstat_leadhub_campaign_fields(array $c, string $kind): array
{
    $isSend = in_array($kind, ALLSTAT_EMAIL_ONE_OFF_KINDS, true);
    $when = allstat_leadhub_time($isSend ? ($c['scheduled_date'] ?? $c['created_date'] ?? null) : ($c['created_date'] ?? null));
    $utm = is_array($c['utm'] ?? null) ? $c['utm'] : [];

    return array_filter([
        'kind' => $kind,
        'name' => trim((string) ($c['name'] ?? '')),
        'subject' => isset($c['subject_preview']) ? trim((string) $c['subject_preview']) : null,
        'state' => (string) ($c['state'] ?? ''),
        'metric_date' => $when?->format('Y-m-d'),
        'sent_at' => $isSend ? $when?->format('Y-m-d H:i:s') : null,
        'utm_campaign' => !empty($c['utm_enabled']) && isset($utm['utm_campaign']) ? (string) $utm['utm_campaign'] : null,
    ], static fn ($v): bool => $v !== null);
}

/** Statistiky kampaně (řádek jobu) → sloupce email_campaigns. Tržby chodí v haléřích (centech). */
function allstat_leadhub_stats_fields(array $s, string $kind): array
{
    $n = static fn (string $k): int => max(0, (int) ($s[$k] ?? 0));
    if ($kind === 'popup') {
        return [
            'recipients' => $n('reach_count'),
            'extra_json' => json_encode(['impressions_teaser' => $n('impressions_teaser_count'), 'impressions_content' => $n('impressions_content_count'),
                'reach' => $n('reach_count'), 'leads' => $n('leads_count')]),
            'stats_at' => date('Y-m-d H:i:s'),
        ];
    }

    return [
        'recipients' => $n('recipients_count'),
        'delivered' => $n('delivered_count'),
        'opens' => $n('opens_count'),
        'unique_opens' => $n('unique_opens_count'),
        'clicks' => $n('clicks_count'),
        'unique_clicks' => $n('unique_clicks_count'),
        'bounces' => $n('bounces_count'),
        'spam_complaints' => $n('spam_complaints_count'),
        'unsubscribes' => $n('unsubscribes_count'),
        'orders' => $n('orders_count'),
        'revenue' => round($n('orders_revenue_cents') / 100, 2),
        'new_orders' => $n('new_orders_count'),
        'new_revenue' => round($n('new_orders_revenue_cents') / 100, 2),
        'stats_at' => date('Y-m-d H:i:s'),
    ];
}

function allstat_engine_leadhub(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $connection['order_salt'] = allstat_email_order_salt($config);
    $token = trim($token);
    if ($token === '') {
        throw new RuntimeException('Leadhub: vyplň API token.');
    }
    $base = (string) ($connection['api_base_url'] ?: ALLSTAT_LEADHUB_BASE);
    $connectionId = (int) $connection['id'];
    $deadline = microtime(true) + allstat_email_time_budget();
    $stopAt = $deadline + ALLSTAT_LEADHUB_GRACE;
    $model = allstat_leadhub_model($connection);
    $today = date('Y-m-d');
    $retentionStart = allstat_email_retention_start($pdo);
    $floor = (new DateTimeImmutable($retentionStart))->modify('+30 days')->format('Y-m-d');

    // Změněný atribuční model: čísla i objednávky stáhnout znovu, jinak by se míchala ze dvou modelů. Stará značka
    // místo NULL nechá kampaně do obnovy v reportech a v plánu je zařadí dopředu.
    $pdo->prepare("UPDATE email_campaigns SET stats_at = '2000-01-01 00:00:00', orders_at = '2000-01-01 00:00:00'
        WHERE connection_id = ? AND attribution_model IS NOT NULL AND attribution_model <> ?")
        ->execute([$connectionId, $model]);
    $known = allstat_email_campaigns_known($pdo, $connectionId);

    // 1) Seznam kampaní a jejich základní údaje. Jednorázové kampaně starší než retence se neukládají (údržba
    // by je smazala a sync znovu stahoval), automatizace a pop-upy dostanou datum nejvýš na hranici retence.
    $eligible = [];
    $seen = [];
    foreach (allstat_leadhub_campaigns($base, $token) as $c) {
        $kind = allstat_leadhub_kind((string) ($c['campaign_type'] ?? ''));
        $id = (string) $c['campaign_id'];
        if ($kind === null) {
            continue;
        }
        $seen[$id] = true;
        $state = (string) ($c['state'] ?? '');
        if (in_array($state, ALLSTAT_LEADHUB_SKIP_STATES, true)) {
            if (isset($known[$id]) && (string) $known[$id]['state'] !== $state) {
                allstat_email_campaign_upsert($pdo, $connection, $id, ['state' => $state]);
            }
            continue;
        }
        $fields = allstat_leadhub_campaign_fields($c, $kind);
        if (!isset($fields['metric_date'])) {
            continue;
        }
        if (!in_array($kind, ALLSTAT_EMAIL_ONE_OFF_KINDS, true)) {
            $fields['metric_date'] = max($floor, $fields['metric_date']);
        } elseif ($fields['metric_date'] < $retentionStart) {
            continue;
        }
        allstat_email_campaign_upsert($pdo, $connection, $id, $fields);
        $eligible[$id] = [$kind, $fields['metric_date']];
    }
    // Automatizace a pop-upy, které z Leadhubu zmizely, jsou smazané (odeslané kampaně zůstávají v součtech).
    foreach ($known as $id => $row) {
        if (!isset($seen[(string) $id]) && !in_array((string) $row['kind'], ALLSTAT_EMAIL_ONE_OFF_KINDS, true) && (string) $row['state'] !== 'deleted') {
            allstat_email_campaign_upsert($pdo, $connection, (string) $id, ['state' => 'deleted']);
        }
    }

    // 2) Listy a segmenty jednou denně, před kampaněmi: stav k datu později doplnit nejde, statistiky kampaní ano.
    // Nedokončený den je zbývající práce, takže „Stáhnout historii“ pokračuje další dávkou.
    $snap = ['lists' => 0, 'segments' => 0, 'fetched' => 0, 'missing' => 0, 'blocked' => false, 'note' => ''];
    $dayKey = 'email.snapshot_day.' . $connectionId;
    $snapshotDay = (string) (allstat_fetch_one($pdo, 'SELECT setting_value FROM allstat_settings WHERE setting_key = ?', [$dayKey])['setting_value'] ?? '');
    if ($snapshotDay !== $today) {
        try {
            $snap = allstat_leadhub_snapshots($pdo, $connection, $base, $token, $today, $deadline);
            if ($snap['note'] === '') {
                $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                    ->execute([$dayKey, $today]);
            }
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e;
            }
            // Seznam listů a segmentů Leadhub dovolí jednou za minutu: běh hned po předchozím je jen odložený.
            $limited = (int) $e->getCode() === 429;
            $snap['missing'] = (int) $limited;
            $snap['note'] = $limited ? ', listy a segmenty doplní další běh (Leadhub dovolí jejich seznam jednou za minutu)' : ', listy a segmenty: ' . mb_substr($e->getMessage(), 0, 80);
        }
    } else {
        // Den už je hotový: souhrn ukáže dnes uložené, ne nulu.
        foreach (allstat_fetch_all($pdo, "SELECT metric_key, COUNT(*) AS n FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ?
            AND metric_key IN ('list_subscribed', 'segment_users') GROUP BY metric_key", [(int) $connection['domain_id'], $connectionId, $today]) as $r) {
            $snap[$r['metric_key'] === 'list_subscribed' ? 'lists' : 'segments'] = (int) $r['n'];
        }
    }

    // 3) Statistiky a připsané objednávky podle priority, dokud stačí čas. Kampaň, která selže, se odloží
    // (allstat_email_defer), takže neblokuje ostatní a běh pokračuje.
    $run = ['stats' => 0, 'orders' => 0, 'pending' => 0, 'refused' => 0, 'failed' => 0, 'deferred' => 0, 'error' => '', 'note' => '', 'fatal' => null, 'orders_blocked' => ''];
    $failedInRow = 0;
    // Nedoběhlý job ze snímků drží token (jeden čekající job), kampaně by jen čekaly.
    $stopped = $snap['blocked'];
    allstat_email_retry_prune($pdo, $connectionId, $eligible);
    $known = allstat_email_campaigns_known($pdo, $connectionId);
    $deferred = count(array_filter(array_intersect_key($known, $eligible), static fn (array $r): bool => (int) ($r['retry_until'] ?? 0) > time()));
    foreach (allstat_email_plan($eligible, $known, $today) as $item) {
        if ($stopped || microtime(true) + ALLSTAT_LEADHUB_ITEM_RESERVE > $deadline) {
            $run['pending']++;
            continue;
        }
        try {
            allstat_leadhub_sync_item($pdo, $connection, $base, $token, $item, $model, $stopAt, $run);
            allstat_email_undefer($pdo, $connectionId, $item['id']);
            $failedInRow = 0;
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e;
            }
            $code = (int) $e->getCode();
            if ($code === 401 || $code === 403) {
                $run['fatal'] = $e->getMessage();
                $stopped = true;
                $run['pending']++;
            } elseif (in_array($code, [400, 404, 410, 422], true)) {
                // Kampaň zmizela nebo ji Leadhub odmítl. Dřív stažená čísla zůstanou do další obnovy; kampaň bez čísel
                // se odloží, aby se neukazovala s nulami.
                if ($item['new']) {
                    allstat_email_defer($pdo, $connectionId, $item['id']);
                    $run['deferred']++;
                } else {
                    // I s modelem, jinak by ji změna modelu vracela v každém běhu na začátek fronty.
                    $now = date('Y-m-d H:i:s');
                    allstat_email_campaign_upsert($pdo, $connection, $item['id'], ['stats_at' => $now]
                        + ($item['kind'] !== 'popup' ? ['orders_at' => $now, 'attribution_model' => $model] : []));
                }
                $run['refused']++;
            } elseif ($code === 429) {
                // Limit dotazů nebo čekající job předchozího běhu: kampaň za to nemůže, zbytek vezme další běh.
                $stopped = true;
                $run['pending']++;
                $run['note'] = ', Leadhub omezil počet dotazů';
            } elseif ($code === 408) {
                // Job nedoběhl a drží token. Kampaň se odloží (velký job by jinak blokoval každý běh), zbytek vezme další běh.
                allstat_email_defer($pdo, $connectionId, $item['id']);
                $run['deferred']++;
                $stopped = true;
                $run['note'] = ', job Leadhubu nedoběhl včas';
            } else {
                allstat_email_defer($pdo, $connectionId, $item['id']);
                $run['deferred']++;
                $run['failed']++;
                $run['error'] = $e->getMessage();
                $stopped = ++$failedInRow >= ALLSTAT_LEADHUB_MAX_FAILURES;
            }
        }
    }

    // Smazané automatizace zůstávají v součtu, jinak by celoživotní počet klesl a přírůstek vyšel záporný.
    $autoTotal = allstat_fetch_one($pdo, "SELECT COUNT(*) AS n, COALESCE(SUM(recipients), 0) AS sent FROM email_campaigns
        WHERE connection_id = ? AND kind = 'automation' AND stats_at IS NOT NULL", [$connectionId]);
    if ((int) ($autoTotal['n'] ?? 0) > 0) {
        allstat_email_snapshot($pdo, $connection, $today, 'automation_sent_total', (float) $autoTotal['sent']);
    }

    // 4) Denní metriky z kampaní a objednávek, i když část kampaní selhala.
    $daily = allstat_email_rebuild_daily($pdo, $connection, true);
    if ($run['fatal'] !== null) {
        throw new RuntimeException($run['fatal']);
    }
    if ($run['failed'] > 0 && $run['stats'] + $run['orders'] + $snap['fetched'] === 0) {
        throw new RuntimeException($run['error']);
    }

    return [
        'rows' => $run['stats'] + $run['orders'] + $snap['fetched'] + $daily,
        'pending' => $run['pending'] + $snap['missing'],
        'progress' => $run['stats'] + $run['orders'] + $snap['fetched'],
        'summary' => sprintf('%d kampaní a automatizací, statistiky %d, objednávky %d, listy %d, segmenty %d', count($eligible), $run['stats'], $run['orders'], $snap['lists'], $snap['segments'])
            . ($run['pending'] > 0 ? sprintf(', %d nestihnuto (doplní další běh)', $run['pending']) : '')
            . ($snap['missing'] > 0 && $snap['note'] === '' ? ', listy a segmenty doplní další běh' : '')
            . ($run['refused'] > 0 ? sprintf(', %d bez statistik (Leadhub je odmítl)', $run['refused']) : '')
            . ($deferred + $run['deferred'] > 0 ? sprintf(', %d odloženo po chybě', $deferred + $run['deferred']) : '')
            . $run['note']
            . ($run['failed'] > 0 ? sprintf(', %d selhalo: %s', $run['failed'], mb_substr($run['error'], 0, 80)) : '')
            . ($run['orders_blocked'] !== '' ? ', objednávky: ' . mb_substr($run['orders_blocked'], 0, 120) : '')
            . $snap['note'],
    ];
}

/**
 * Statistiky a připsané objednávky jedné kampaně, počty zapíše do $run. Prázdný výsledek statistik se bere jako
 * stažený. Token bez orders:read objednávky vypne, statistiky jedou dál. Na job objednávek bez času nezačne.
 */
function allstat_leadhub_sync_item(PDO $pdo, array $connection, string $base, string $token, array $item, string $model, float $stopAt, array &$run): void
{
    $path = '/campaigns/' . rawurlencode($item['id']);
    $emptyStats = false;
    $stored = allstat_fetch_one($pdo, 'SELECT recipients FROM email_campaigns WHERE connection_id = ? AND campaign_id = ?', [(int) $connection['id'], $item['id']]);
    if ($item['stats']) {
        $rows = allstat_leadhub_job($base, $token, $path . '/statistics', ['attribution_model' => $model], $stopAt);
        $fields = isset($rows[0]) ? allstat_leadhub_stats_fields($rows[0], $item['kind']) : ['stats_at' => date('Y-m-d H:i:s')];
        if ($item['kind'] !== 'popup') {
            // Požadovaný model, ne tvar z odpovědi: podle něj engine pozná změnu modelu.
            $fields['attribution_model'] = $model;
        }
        if (($fields['recipients'] ?? 1) === 0 && (int) ($stored['recipients'] ?? 0) > 0) {
            // Prázdné statistiky dřív odeslané kampaně nepřepíšou uložená čísla.
            $emptyStats = true;
            $fields = array_intersect_key($fields, ['stats_at' => 1, 'attribution_model' => 1]);
        }
        allstat_email_campaign_upsert($pdo, $connection, $item['id'], $fields);
        $run['stats']++;
    }
    if (!$item['orders'] || $run['orders_blocked'] !== '') {
        return;
    }
    if (microtime(true) + ALLSTAT_LEADHUB_ITEM_RESERVE > $stopAt) {
        // Job by nestihl doběhnout a zůstal by na Leadhubu čekat (blokuje token), objednávky vezme další běh.
        $run['pending']++;

        return;
    }
    try {
        $result = allstat_leadhub_job($base, $token, $path . '/attributed-orders', ['attribution_model' => $model], $stopAt);
    } catch (RuntimeException $e) {
        if ((int) $e->getCode() !== 403) {
            throw $e;
        }
        $run['orders_blocked'] = $e->getMessage();

        return;
    }
    if (!$result && ($emptyStats || allstat_fetch_one($pdo, 'SELECT 1 AS x FROM email_campaigns WHERE connection_id = ? AND campaign_id = ? AND orders > 0', [(int) $connection['id'], $item['id']]))) {
        // Statistiky objednávky hlásí (nebo přišly taky prázdné), prázdný seznam je tedy chybějící odpověď: uložené zůstanou.
        allstat_email_campaign_upsert($pdo, $connection, $item['id'], ['orders_at' => date('Y-m-d H:i:s')]);
        $run['orders']++;

        return;
    }
    // Tržby kampaně ze statistik jsou v hlavní měně podniku, připsané objednávky v měně objednávky.
    $orders = [];
    foreach ($result as $o) {
        $date = allstat_leadhub_time($o['date'] ?? null);
        $orders[] = ['order_id' => (string) ($o['order_id'] ?? ''), 'date' => $date?->format('Y-m-d') ?? '',
            'value' => ((int) ($o['value_cents'] ?? 0)) / 100, 'currency' => (string) ($o['currency'] ?? '')];
    }
    allstat_email_replace_orders($pdo, $connection, $item['id'], $orders);
    $run['orders']++;
}

/**
 * Denní snímek e-mailových listů a segmentů po částech: co už je dnes uložené, se přeskočí, takže běh přerušený
 * časem nebo chybou dokončí další běh. Odběratelé (největší list) se zapíšou až po všech listech, jinak by den
 * ukázal neúplné číslo. Vrací počty dnes uložených listů a segmentů, kolik jich stáhl tento běh (fetched), kolik
 * nestihl (missing), zda token drží nedoběhlý job (blocked) a poznámku do souhrnu; prázdná poznámka = den hotový.
 */
function allstat_leadhub_snapshots(PDO $pdo, array $connection, string $base, string $token, string $today, float $deadline): array
{
    $stopAt = $deadline + ALLSTAT_LEADHUB_GRACE;
    $have = [];
    foreach (allstat_fetch_all($pdo, "SELECT metric_key, dimension, metric_value FROM provider_metrics_daily
        WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key IN ('list_subscribed', 'segment_users')",
        [(int) $connection['domain_id'], (int) $connection['id'], $today]) as $r) {
        $have[(string) $r['metric_key']][(string) $r['dimension']] = (float) $r['metric_value'];
    }
    $missing = 0;
    $failed = 0;
    $fetched = 0;
    $blocked = false;
    $take = static function (string $what, string $key, string $name, callable $store) use (&$have, &$missing, &$failed, &$fetched, &$blocked, $base, $token, $deadline, $stopAt): void {
        if (isset($have[$key][$name])) {
            return;
        }
        if ($blocked || microtime(true) + ALLSTAT_LEADHUB_ITEM_RESERVE > $deadline) {
            $missing++;

            return;
        }
        try {
            $stats = allstat_leadhub_job($base, $token, $what, [], $stopAt)[0] ?? null;
        } catch (RuntimeException $e) {
            $code = (int) $e->getCode();
            if ($code === 401 || $code === 403) {
                throw $e;
            }
            // Nedoběhlý job drží token, limit dotazů je vyčerpaný: další joby by jen čekaly.
            $blocked = $code === 408 || $code === 429;
            $blocked ? $missing++ : $failed++;

            return;
        }
        $fetched++;
        // Prázdný výsledek = prázdný list nebo segment, jinak by se stahoval v každém běhu znovu.
        $have[$key][$name] = $store(is_array($stats) ? $stats : []);
    };

    $names = [];
    foreach (allstat_leadhub_get($base, $token, '/interest-lists', [], $stopAt) as $list) {
        $code = (string) ($list['interest_list_code'] ?? '');
        if ($code === '' || ($list['interest_list_type'] ?? 'email') !== 'email') {
            continue;
        }
        // Název je dimenze snímku: dva listy se stejným názvem by si jinak přepisovaly čísla.
        $name = mb_substr(trim((string) ($list['name'] ?? '')) ?: $code, 0, 120);
        $name = isset($names[$name]) ? mb_substr($name, 0, 100) . ' (' . mb_substr($code, 0, 16) . ')' : $name;
        $names[$name] = true;
        $take('/interest-lists/' . rawurlencode($code) . '/statistics', 'list_subscribed', $name, static function (array $stats) use ($pdo, $connection, $today, $name): float {
            allstat_email_snapshot($pdo, $connection, $today, 'list_unsubscribed', (float) ($stats['unsubscribed_cnt'] ?? 0), $name);
            allstat_email_snapshot($pdo, $connection, $today, 'list_total', (float) ($stats['total_entities_cnt'] ?? 0), $name);
            allstat_email_snapshot($pdo, $connection, $today, 'list_subscribed', (float) ($stats['subscribed_cnt'] ?? 0), $name);

            return (float) ($stats['subscribed_cnt'] ?? 0);
        });
    }
    $listsComplete = $missing === 0 && $failed === 0;
    if ($listsComplete && !empty($have['list_subscribed'])) {
        allstat_email_snapshot($pdo, $connection, $today, 'subscribers', max($have['list_subscribed']));
    }

    $segments = [];
    if (!$blocked && microtime(true) + ALLSTAT_LEADHUB_ITEM_RESERVE < $deadline) {
        try {
            $segments = allstat_leadhub_get($base, $token, '/segments', [], $stopAt);
        } catch (RuntimeException $e) {
            // Chyba seznamu segmentů nezahodí listy stažené v tomto běhu; 429 = limit 1 dotaz za minutu.
            if ((int) $e->getCode() === 401) {
                throw $e;
            }
            (int) $e->getCode() === 429 ? $missing++ : $failed++;
        }
    } else {
        $missing++;
    }
    if ($segments) {
        foreach (array_slice($segments, 0, ALLSTAT_LEADHUB_SEGMENTS_MAX) as $segment) {
            $id = (string) ($segment['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $name = mb_substr(trim((string) ($segment['name'] ?? '')) ?: $id, 0, 120);
            $take('/segments/' . rawurlencode($id) . '/statistics', 'segment_users', $name, static function (array $stats) use ($pdo, $connection, $today, $name): float {
                allstat_email_snapshot($pdo, $connection, $today, 'segment_users', (float) ($stats['total_user_count'] ?? 0), $name);

                return (float) ($stats['total_user_count'] ?? 0);
            });
        }
    }

    return [
        'lists' => count($have['list_subscribed'] ?? []),
        'segments' => count($have['segment_users'] ?? []),
        'fetched' => $fetched,
        'missing' => $missing,
        'blocked' => $blocked,
        'note' => ($failed > 0 ? sprintf(', %d listů nebo segmentů selhalo', $failed) : '') . ($missing > 0 ? ', listy a segmenty nedokončené (doplní další běh)' : ''),
    ];
}

/** Test napojení: první stránka kampaní (ověří token a oprávnění campaigns:read). */
function allstat_leadhub_test(array $connection, string $token): array
{
    if (trim($token) === '') {
        return ['ok' => false, 'message' => t('Vyplň API token z Leadhubu (Nastavení → Leadhub API) a ulož napojení.')];
    }
    $resp = allstat_leadhub_request((string) ($connection['api_base_url'] ?: ALLSTAT_LEADHUB_BASE), trim($token), '/campaigns', ['page' => 0]);
    if ((int) $resp['status'] !== 200 || !is_array($resp['json'])) {
        return ['ok' => false, 'http' => (int) $resp['status'], 'message' => allstat_leadhub_error($resp)];
    }

    return ['ok' => true, 'http' => 200, 'message' => t('Leadhub odpovídá a token čte kampaně. Když stahování nahlásí chybějící oprávnění, doplň u tokenu jobs:read, orders:read, interest_lists:read, subscriptions:read a segments:read.')];
}
