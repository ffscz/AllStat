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
 * objednávek je nejvýš 30 dní, takže kampaně mladší než ALLSTAT_LEADHUB_RECENT_DAYS se obnovují při každém
 * běhu, starší jednou za ALLSTAT_LEADHUB_REFRESH_DAYS (zrušená objednávka zmizí z atribuce i zpětně).
 * Automatizace (incremental-*) a pop-upy mají celoživotní čísla, obnovují se při každém běhu; denní vývoj
 * odeslaných e-mailů automatizací vzniká ze snímku automation_sent_total. Ukládání a přepočet: lib/email.php.
 */

require_once __DIR__ . '/email.php';

const ALLSTAT_LEADHUB_BASE = 'https://api.leadhub.co';
/** Odstup mezi voláními v mikrosekundách (limit 1 dotaz za sekundu na endpoint). */
const ALLSTAT_LEADHUB_SPACING_US = 1100000;
const ALLSTAT_LEADHUB_RECENT_DAYS = 45;
const ALLSTAT_LEADHUB_REFRESH_DAYS = 7;
const ALLSTAT_LEADHUB_SEGMENTS_MAX = 50;
/** Nejdelší čekání na jeden job v sekundách. */
const ALLSTAT_LEADHUB_JOB_WAIT = 90;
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
function allstat_leadhub_request(string $base, string $token, string $path, array $query = [], ?int $maxBytes = null): array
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
        $resp = allstat_http_request('GET', $url, ['Authorization' => $token, 'Accept' => 'application/json'], null, 60, true, $maxBytes);
        $last = microtime(true);
        if ((int) $resp['status'] !== 429 || $attempt >= 3) {
            return $resp;
        }
        if (!$mocked) {
            $retry = (int) ($resp['headers']['retry-after'] ?? 0);
            usleep(max(2, min(60, $retry ?: 2 ** ($attempt + 1))) * 1000000);
        }
    }
}

/** GET s odpovědí JSON, jinak výjimka se srozumitelnou hláškou. */
function allstat_leadhub_get(string $base, string $token, string $path, array $query = []): array
{
    $resp = allstat_leadhub_request($base, $token, $path, $query);
    if ((int) $resp['status'] !== 200 || !is_array($resp['json'])) {
        throw new RuntimeException(allstat_leadhub_error($resp));
    }

    return $resp['json'];
}

/** Spustí job, počká na dokončení a vrátí řádky výsledku (gzip JSONL). */
function allstat_leadhub_job(string $base, string $token, string $path, array $query = []): array
{
    $resp = allstat_leadhub_request($base, $token, $path, $query);
    $jobId = (string) ($resp['json']['job_id'] ?? '');
    if ((int) $resp['status'] !== 202 || $jobId === '' || !preg_match('/^[A-Za-z0-9_-]{1,100}$/', $jobId)) {
        throw new RuntimeException(allstat_leadhub_error($resp));
    }
    $startedAt = microtime(true);
    do {
        $info = allstat_leadhub_get($base, $token, '/jobs/' . $jobId);
        $state = (string) ($info['state'] ?? '');
        if ($state === 'failed') {
            $err = $info['errors'][0] ?? [];
            throw new RuntimeException('Leadhub job selhal: ' . mb_substr(trim(((string) ($err['error_code'] ?? '')) . ' ' . ((string) ($err['error_message'] ?? ''))), 0, 160));
        }
        if ($state !== 'done' && microtime(true) - $startedAt > ALLSTAT_LEADHUB_JOB_WAIT) {
            throw new RuntimeException('Leadhub job nedoběhl do ' . ALLSTAT_LEADHUB_JOB_WAIT . ' s, zkusí se při dalším běhu.');
        }
    } while ($state !== 'done');

    $result = allstat_leadhub_request($base, $token, '/jobs/' . $jobId . '/result', [], 50 * 1024 * 1024);
    if ((int) $result['status'] !== 200) {
        throw new RuntimeException(allstat_leadhub_error($result));
    }
    $body = (string) $result['body'];
    if (str_starts_with($body, "\x1f\x8b")) {
        $body = (string) @gzdecode($body);
    }
    $rows = [];
    foreach (preg_split('/\r?\n/', $body) as $line) {
        $row = $line !== '' ? json_decode($line, true) : null;
        if (is_array($row)) {
            $rows[] = $row;
        }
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
    $isSend = in_array($kind, ALLSTAT_EMAIL_SEND_KINDS, true);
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
        'attribution_model' => mb_substr((string) ($s['attribution_model'] ?? ''), 0, 20) ?: null,
        'stats_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * Pořadí práce: nejdřív kampaně bez statistik, pak mladé kampaně a automatizace, nakonec starší kampaně
 * s prošlou obnovou. Vrací seznam [campaign_id, kind, stats?, orders?].
 */
function allstat_leadhub_plan(array $eligible, array $known, string $today): array
{
    $recentFrom = (new DateTimeImmutable($today))->modify('-' . ALLSTAT_LEADHUB_RECENT_DAYS . ' days')->format('Y-m-d');
    $staleBefore = (new DateTimeImmutable($today))->modify('-' . ALLSTAT_LEADHUB_REFRESH_DAYS . ' days')->format('Y-m-d H:i:s');
    $tiers = [[], [], []];
    foreach ($eligible as $id => [$kind, $date]) {
        $k = $known[$id] ?? [];
        $statsAt = (string) ($k['stats_at'] ?? '');
        $ordersAt = (string) ($k['orders_at'] ?? '');
        $isSend = in_array($kind, ALLSTAT_EMAIL_SEND_KINDS, true);
        $live = !$isSend || $date >= $recentFrom;
        $needStats = $statsAt === '' || $live || $statsAt < $staleBefore;
        $needOrders = $kind !== 'popup' && ($ordersAt === '' || $live || $ordersAt < $staleBefore);
        if (!$needStats && !$needOrders) {
            continue;
        }
        $tier = $statsAt === '' ? 0 : ($live ? 1 : 2);
        $tiers[$tier][] = ['id' => $id, 'kind' => $kind, 'date' => $date, 'stats' => $needStats, 'orders' => $needOrders];
    }
    foreach ($tiers as &$tier) {
        usort($tier, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));
    }
    unset($tier);

    return array_merge(...$tiers);
}

function allstat_engine_leadhub(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $token = trim($token);
    if ($token === '') {
        throw new RuntimeException('Leadhub: vyplň API token.');
    }
    $base = (string) ($connection['api_base_url'] ?: ALLSTAT_LEADHUB_BASE);
    $connectionId = (int) $connection['id'];
    $deadline = microtime(true) + allstat_email_time_budget();
    $model = allstat_leadhub_model($connection);
    $today = date('Y-m-d');

    // 1) Seznam kampaní a jejich základní údaje.
    $eligible = [];
    foreach (allstat_leadhub_campaigns($base, $token) as $c) {
        $kind = allstat_leadhub_kind((string) ($c['campaign_type'] ?? ''));
        $state = (string) ($c['state'] ?? '');
        if ($kind === null || in_array($state, ALLSTAT_LEADHUB_SKIP_STATES, true)) {
            continue;
        }
        $fields = allstat_leadhub_campaign_fields($c, $kind);
        if (!isset($fields['metric_date'])) {
            continue;
        }
        $id = (string) $c['campaign_id'];
        allstat_email_campaign_upsert($pdo, $connection, $id, $fields);
        $eligible[$id] = [$kind, $fields['metric_date']];
    }

    // 2) Statistiky a připsané objednávky podle priority, dokud stačí čas.
    $plan = allstat_leadhub_plan($eligible, allstat_email_campaigns_known($pdo, $connectionId), $today);
    $statsDone = 0;
    $ordersDone = 0;
    $pending = 0;
    foreach ($plan as $item) {
        if (microtime(true) > $deadline) {
            $pending++;
            continue;
        }
        $path = '/campaigns/' . rawurlencode($item['id']);
        if ($item['stats']) {
            $rows = allstat_leadhub_job($base, $token, $path . '/statistics', ['attribution_model' => $model]);
            if (isset($rows[0]) && is_array($rows[0])) {
                allstat_email_campaign_upsert($pdo, $connection, $item['id'], allstat_leadhub_stats_fields($rows[0], $item['kind']));
                $statsDone++;
            }
        }
        if ($item['orders']) {
            // Tržby kampaně ze statistik jsou v hlavní měně podniku, připsané objednávky v měně objednávky.
            $orders = [];
            foreach (allstat_leadhub_job($base, $token, $path . '/attributed-orders', ['attribution_model' => $model]) as $o) {
                $date = allstat_leadhub_time($o['date'] ?? null);
                $orders[] = ['order_id' => (string) ($o['order_id'] ?? ''), 'date' => $date?->format('Y-m-d') ?? '',
                    'value' => ((int) ($o['value_cents'] ?? 0)) / 100, 'currency' => (string) ($o['currency'] ?? '')];
            }
            allstat_email_replace_orders($pdo, $connection, $item['id'], $orders);
            $ordersDone++;
        }
    }

    // 3) Listy a segmenty: jednou denně (seznamy mají limit 1 dotaz za minutu), jen když zbývá čas.
    $lists = 0;
    $segments = 0;
    $snapNote = '';
    $hasToday = (bool) allstat_fetch_one($pdo, "SELECT 1 FROM provider_metrics_daily WHERE connection_id = ? AND metric_date = ? AND metric_key = 'subscribers' LIMIT 1", [$connectionId, $today]);
    if (!$hasToday && microtime(true) < $deadline) {
        try {
            [$lists, $segments] = allstat_leadhub_snapshots($pdo, $connection, $base, $token, $today, $deadline);
        } catch (Throwable $e) {
            $snapNote = ', listy a segmenty: ' . mb_substr($e->getMessage(), 0, 80);
        }
    }
    $autoTotal = allstat_fetch_one($pdo, "SELECT COUNT(*) AS n, COALESCE(SUM(recipients), 0) AS sent FROM email_campaigns WHERE connection_id = ? AND kind IN ('automation', 'sms_automation') AND stats_at IS NOT NULL", [$connectionId]);
    if ((int) ($autoTotal['n'] ?? 0) > 0) {
        allstat_email_snapshot($pdo, $connection, $today, 'automation_sent_total', (float) $autoTotal['sent']);
    }

    // 4) Denní metriky z kampaní a objednávek.
    $daily = allstat_email_rebuild_daily($pdo, $connection, true);

    return [
        'rows' => $statsDone + $ordersDone + $daily,
        'pending' => $pending,
        'progress' => $statsDone + $ordersDone,
        'summary' => sprintf('%d kampaní a automatizací, statistiky %d, objednávky %d, listy %d, segmenty %d%s%s',
            count($eligible), $statsDone, $ordersDone, $lists, $segments,
            $pending > 0 ? sprintf(', %d nestihnuto (doplní další běh)', $pending) : '', $snapNote),
    ];
}

/** Denní snímek listů (e-mailových) a segmentů. Vrací [počet listů, počet segmentů]. */
function allstat_leadhub_snapshots(PDO $pdo, array $connection, string $base, string $token, string $today, float $deadline): array
{
    $lists = 0;
    $maxSubscribed = null;
    foreach (allstat_leadhub_get($base, $token, '/interest-lists') as $list) {
        $code = (string) ($list['interest_list_code'] ?? '');
        if ($code === '' || ($list['interest_list_type'] ?? 'email') !== 'email' || microtime(true) > $deadline) {
            continue;
        }
        $stats = allstat_leadhub_job($base, $token, '/interest-lists/' . rawurlencode($code) . '/statistics')[0] ?? null;
        if (!is_array($stats)) {
            continue;
        }
        $name = mb_substr(trim((string) ($list['name'] ?? '')) ?: $code, 0, 120);
        $subscribed = (float) ($stats['subscribed_cnt'] ?? 0);
        allstat_email_snapshot($pdo, $connection, $today, 'list_subscribed', $subscribed, $name);
        allstat_email_snapshot($pdo, $connection, $today, 'list_unsubscribed', (float) ($stats['unsubscribed_cnt'] ?? 0), $name);
        allstat_email_snapshot($pdo, $connection, $today, 'list_total', (float) ($stats['total_entities_cnt'] ?? 0), $name);
        $maxSubscribed = max($maxSubscribed ?? 0, $subscribed);
        $lists++;
    }
    if ($maxSubscribed !== null) {
        allstat_email_snapshot($pdo, $connection, $today, 'subscribers', $maxSubscribed);
    }

    $segments = 0;
    foreach (array_slice(allstat_leadhub_get($base, $token, '/segments'), 0, ALLSTAT_LEADHUB_SEGMENTS_MAX) as $segment) {
        $id = (string) ($segment['id'] ?? '');
        if ($id === '' || microtime(true) > $deadline) {
            continue;
        }
        $stats = allstat_leadhub_job($base, $token, '/segments/' . rawurlencode($id) . '/statistics')[0] ?? null;
        if (is_array($stats)) {
            allstat_email_snapshot($pdo, $connection, $today, 'segment_users', (float) ($stats['total_user_count'] ?? 0), mb_substr(trim((string) ($segment['name'] ?? '')) ?: $id, 0, 120));
            $segments++;
        }
    }

    return [$lists, $segments];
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

    return ['ok' => true, 'http' => 200, 'message' => t('Leadhub odpovídá, token čte kampaně ({count} na první stránce). Statistiky, listy a segmenty potřebují i oprávnění jobs:read, orders:read, interest_lists:read, subscriptions:read a segments:read.', ['count' => count($resp['json'])])];
}
