<?php

/**
 * Ecomail (https://docs.ecomail.cz): e-mailové a SMS kampaně, automatizace (pipelines) a seznamy kontaktů.
 * Klíč jde v hlavičce „key“, limit API je 1 000 dotazů za minutu (429 + Retry-After).
 *
 * Kampaně: GET /campaigns vrací holé pole po nejvýš 50 (page od 1, konec = neúplná nebo prázdná stránka).
 * Statistiky GET /campaigns/{id}/stats a /pipelines/{id}/stats jsou celoživotní, takže období syncu se nepoužívá.
 * Konverze a jejich hodnota (conversions, conversions_value) chodí se statistikami, objednávky po jedné Ecomail
 * nedává: denní orders a revenue jsou podle dne odeslání kampaně. Měnu konverzí API neuvádí.
 * Časy v API jsou v UTC, jen sent_at byl u kampaní do poloviny 2026 v místním čase. Den odeslání proto bere
 * changed_at (vždy UTC, sedí na první odeslaný e-mail v logu kampaně), sent_at jen když changed_at chybí.
 * Seznamy: GET /lists/{id} dává jen dnešní počty, vývoj odběratelů vzniká denními snímky od napojení.
 * Velikost segmentů API nedává. Ukládají se jen počty, žádné e-maily ani jména kontaktů. Ukládání: lib/email.php.
 */

require_once __DIR__ . '/email.php';

const ALLSTAT_ECOMAIL_BASE = 'https://api2.ecomailapp.cz';
const ALLSTAT_ECOMAIL_PER_PAGE = 50;
/** Odstup mezi voláními v mikrosekundách, aby sync zůstal pod 1 000 dotazy za minutu. */
const ALLSTAT_ECOMAIL_SPACING_US = 65000;
/** Stavy kampaní, které už e-maily odeslaly (0 koncept, 1 příprava, 4 chyba a 7 naplánovaná ne). */
const ALLSTAT_ECOMAIL_SENT_STATUSES = [2 => 'sending', 3 => 'sent'];
/** Automatizace mají vlastní číselnou řadu id, předpona je odliší od kampaní v email_campaigns. */
const ALLSTAT_ECOMAIL_PIPELINE_PREFIX = 'pipeline-';
const ALLSTAT_ECOMAIL_TOP = 10;
/** Po tolika selháních za sebou (5xx, timeout) API nejspíš nejede, zbytek kampaní dostane další běh. */
const ALLSTAT_ECOMAIL_MAX_FAILURES = 3;

/**
 * Jedno volání API s odstupem od předchozího a opakováním při překročení limitu (429), nejdéle do $deadline
 * (pak vrátí odpověď 429 a zbytek nechá dalšímu běhu). V testech (CLI s podstrčenými odpověďmi) se nečeká.
 */
function allstat_ecomail_request(string $base, string $key, string $path, array $query = [], ?float $deadline = null): array
{
    static $last = 0.0;
    $mocked = PHP_SAPI === 'cli' && isset($GLOBALS['allstat_http_mock']);
    $url = rtrim($base, '/') . $path . ($query ? '?' . http_build_query($query) : '');
    for ($attempt = 0; ; $attempt++) {
        if (!$mocked) {
            $wait = (int) (ALLSTAT_ECOMAIL_SPACING_US - (microtime(true) - $last) * 1000000);
            if ($wait > 0) {
                usleep($wait);
            }
        }
        // Bez přesměrování: hlavička s klíčem nesmí odejít jinému hostiteli.
        $resp = allstat_http_request('GET', $url, ['key' => $key, 'Accept' => 'application/json'], null, 30, false);
        $last = microtime(true);
        if ((int) $resp['status'] !== 429 || $attempt >= 3) {
            return $resp;
        }
        $pause = max(1, min(60, (int) ($resp['headers']['retry-after'] ?? 0) ?: 2 ** ($attempt + 2)));
        if ($deadline !== null && microtime(true) + $pause > $deadline) {
            return $resp;
        }
        if (!$mocked) {
            sleep($pause);
        }
    }
}

function allstat_ecomail_error(array $resp): string
{
    $status = (int) ($resp['status'] ?? 0);
    if ($status === 0) {
        return t('Ecomail API: {detail}', ['detail' => allstat_http_transport_detail($resp)]);
    }
    if ($status === 401) {
        return t('Ecomail API HTTP 401: API klíč neplatí. Zkopíruj aktuální klíč v Ecomailu (Správa účtu → Pro vývojáře) a ulož ho do napojení.');
    }
    if ($status === 429) {
        return t('Ecomail API HTTP 429: překročený limit 1 000 dotazů za minutu, zbytek doplní další běh.');
    }
    $json = is_array($resp['json'] ?? null) ? $resp['json'] : [];
    $parts = isset($json['message']) && is_scalar($json['message']) ? [(string) $json['message']] : [];
    foreach (is_array($json['errors'] ?? null) ? $json['errors'] : [] as $field => $messages) {
        $parts[] = $field . ': ' . implode(', ', array_filter((array) $messages, 'is_scalar'));
    }
    $detail = $parts ? implode('; ', $parts) : trim(strip_tags((string) ($resp['body'] ?? '')));

    return 'Ecomail API HTTP ' . $status . ($detail !== '' ? ': ' . mb_substr($detail, 0, 160) : '');
}

/** GET s odpovědí JSON, jinak výjimka se srozumitelnou hláškou. */
function allstat_ecomail_get(string $base, string $key, string $path, array $query = [], ?float $deadline = null): array
{
    $resp = allstat_ecomail_request($base, $key, $path, $query, $deadline);
    if ((int) $resp['status'] !== 200 || !is_array($resp['json'])) {
        throw new RuntimeException(allstat_ecomail_error($resp));
    }

    return $resp['json'];
}

/** Položky seznamu z odpovědi: holé pole, případně stránkovaný objekt s data. */
function allstat_ecomail_items(array $json): array
{
    $rows = isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;

    return array_values(array_filter($rows, 'is_array'));
}

/** Datum a čas z API (UTC, „Y-m-d H:i:s“ i ISO) v časové zóně aplikace. */
function allstat_ecomail_time(mixed $value): ?DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^[12]\d{3}-\d{2}-\d{2}/', $value)) {
        return null;
    }
    try {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    } catch (Throwable) {
        return null;
    }
}

/** Všechny kampaně účtu (i koncepty, ty vyřadí volající), klíčem je id. */
function allstat_ecomail_campaigns(string $base, string $key, float $deadline): array
{
    $all = [];
    for ($page = 1; $page <= 200; $page++) {
        $rows = allstat_ecomail_items(allstat_ecomail_get($base, $key, '/campaigns', ['per_page' => ALLSTAT_ECOMAIL_PER_PAGE, 'page' => $page], $deadline));
        $before = count($all);
        foreach ($rows as $row) {
            if ((int) ($row['id'] ?? 0) > 0) {
                $all[(int) $row['id']] = $row;
            }
        }
        // Konec: neúplná stránka, nebo API stránkování nezná a vrací pořád totéž.
        if (count($rows) < ALLSTAT_ECOMAIL_PER_PAGE || count($all) === $before) {
            break;
        }
    }

    return $all;
}

/** Druh kampaně v AllStatu. A/B test: varianta má parent_id, rodič je kampaň, na kterou nějaká varianta ukazuje. */
function allstat_ecomail_kind(array $c, array $abParents): ?string
{
    return match ((string) ($c['campaign_type'] ?? '') ?: 'email') {
        'email' => !empty($c['parent_id']) || isset($abParents[(int) $c['id']]) ? 'ab' : 'campaign',
        'sms' => 'sms',
        default => null, // WhatsApp a push notifikace nejsou e-mail ani SMS
    };
}

/** Základní údaje odeslané kampaně ze seznamu → sloupce email_campaigns (bez statistik), null bez data odeslání. */
function allstat_ecomail_campaign_fields(array $c, string $kind): ?array
{
    $when = allstat_ecomail_time($c['changed_at'] ?? null) ?? allstat_ecomail_time($c['sent_at'] ?? null) ?? allstat_ecomail_time($c['scheduled_at'] ?? null);
    if ($when === null) {
        return null;
    }
    $utm = trim((string) ($c['ga'] ?? ''));

    return array_filter([
        'kind' => $kind,
        'name' => trim((string) ($c['title'] ?? '')) ?: '#' . (int) $c['id'],
        'subject' => isset($c['subject']) ? trim((string) $c['subject']) : null,
        'state' => ALLSTAT_ECOMAIL_SENT_STATUSES[(int) ($c['status'] ?? -1)] ?? null,
        'metric_date' => $when->format('Y-m-d'),
        'sent_at' => $when->format('Y-m-d H:i:s'),
        'utm_campaign' => $utm !== '' ? $utm : null,
    ], static fn ($v): bool => $v !== null);
}

/**
 * Statistiky kampaně nebo automatizace → sloupce email_campaigns. Doručené: kampaň má delivery (= inject - bounce),
 * automatizace jen míru, proto inject - bounce. Konverze přicházejí se statistikami, proto i orders_at.
 */
function allstat_ecomail_stats_fields(array $s): array
{
    $n = static fn (string $k): int => max(0, (int) ($s[$k] ?? 0));
    $recipients = $n('inject') ?: $n('send');
    $now = date('Y-m-d H:i:s');

    return [
        'recipients' => $recipients,
        'delivered' => isset($s['delivery']) ? $n('delivery') : max(0, $recipients - $n('bounce')),
        'opens' => $n('total_open'),
        'unique_opens' => $n('open'),
        'clicks' => $n('total_click'),
        'unique_clicks' => $n('click'),
        'bounces' => $n('bounce'),
        'spam_complaints' => $n('spam'),
        'unsubscribes' => $n('unsub'),
        'orders' => $n('conversions'),
        'revenue' => round(max(0.0, (float) ($s['conversions_value'] ?? 0)), 2),
        'extra_json' => allstat_ecomail_extra($s),
        'stats_at' => $now,
        'orders_at' => $now,
    ];
}

/**
 * Doplňky statistik do extra_json: strojová otevření (Ecomail za strojová nepočítá Gmail proxy), odrazy,
 * u automatizací spuštění a dokončení, nejklikanější odkazy, poštovní klienti, systémy a země (jen počty).
 */
function allstat_ecomail_extra(array $s): ?string
{
    $extra = [];
    foreach (['total_user_open' => 'human_opens', 'machine_open' => 'machine_opens', 'prefetched' => 'prefetched_opens', 'proxy' => 'proxy_opens',
        'soft_bounce' => 'soft_bounces', 'hard_bounce' => 'hard_bounces', 'triggered' => 'triggered', 'ended' => 'ended'] as $from => $to) {
        if (isset($s[$from]) && is_numeric($s[$from])) {
            $extra[$to] = max(0, (int) $s[$from]);
        }
    }
    $extra['links'] = allstat_ecomail_top_links(is_array($s['links'] ?? null) ? $s['links'] : []);
    foreach (['ua' => 'clients', 'os' => 'os', 'location' => 'countries'] as $from => $to) {
        $extra[$to] = allstat_ecomail_top_counts(is_array($s[$from] ?? null) ? $s[$from] : []);
    }
    $extra = array_filter($extra, static fn ($v): bool => $v !== []);

    return $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
}

/** Nejklikanější odkazy bez query a kotvy (mohou nést údaje kontaktu), bez systémových odkazů Ecomailu (odhlášení, web verze). */
function allstat_ecomail_top_links(array $links): array
{
    $clicks = [];
    foreach ($links as $link) {
        $url = strtok(trim((string) ($link['url'] ?? '')), '?#');
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        if (!is_string($url) || !preg_match('#^https?://#i', $url) || $host === '' || str_contains($url, '@') || stripos($url, '%40') !== false
            || $host === 'ecomailapp.cz' || str_ends_with($host, '.ecomailapp.cz')) {
            continue;
        }
        $url = mb_substr($url, 0, 300);
        $clicks[$url] = ($clicks[$url] ?? 0) + max(0, (int) ($link['count'] ?? 0));
    }
    arsort($clicks);
    $top = array_slice($clicks, 0, ALLSTAT_ECOMAIL_TOP, true);

    return array_map(static fn ($url, int $count): array => ['url' => (string) $url, 'clicks' => $count], array_keys($top), $top);
}

/** Rozpad podle názvu (klient, systém, země) → [název => počet], největší první. */
function allstat_ecomail_top_counts(array $groups): array
{
    $out = [];
    foreach ($groups as $name => $group) {
        $count = is_array($group) ? (int) ($group['count'] ?? 0) : (int) $group;
        $label = mb_substr(trim((string) $name), 0, 60) ?: 'unknown';
        if ($count > 0) {
            $out[$label] = ($out[$label] ?? 0) + $count;
        }
    }
    arsort($out);

    return array_slice($out, 0, ALLSTAT_ECOMAIL_TOP, true);
}

function allstat_engine_ecomail(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $key = trim($token);
    if ($key === '') {
        throw new RuntimeException(t('Vyplň API klíč z Ecomailu (Správa účtu → Pro vývojáře) a ulož napojení.'));
    }
    $base = (string) (($connection['api_base_url'] ?? '') ?: ALLSTAT_ECOMAIL_BASE);
    $connectionId = (int) $connection['id'];
    $deadline = microtime(true) + allstat_email_time_budget();
    $today = date('Y-m-d');
    $retentionStart = allstat_email_retention_start($pdo);
    $known = allstat_email_campaigns_known($pdo, $connectionId);

    // 1) Odeslané kampaně a jejich základní údaje. Den odeslání uložené kampaně se už nemění: celoživotní
    // čísla by se jinak při posunu changed_at přestěhovala na jiný den.
    $campaigns = allstat_ecomail_campaigns($base, $key, $deadline);
    $abParents = [];
    foreach ($campaigns as $c) {
        if (!empty($c['parent_id'])) {
            $abParents[(int) $c['parent_id']] = true;
        }
    }
    $eligible = [];
    foreach ($campaigns as $id => $c) {
        $id = (string) $id;
        $kind = isset(ALLSTAT_ECOMAIL_SENT_STATUSES[(int) ($c['status'] ?? -1)]) ? allstat_ecomail_kind($c, $abParents) : null;
        $fields = $kind !== null ? allstat_ecomail_campaign_fields($c, $kind) : null;
        if ($fields === null) {
            continue;
        }
        if (isset($known[$id]['metric_date'])) {
            unset($fields['metric_date'], $fields['sent_at']);
        }
        $date = (string) ($known[$id]['metric_date'] ?? $fields['metric_date']);
        if ($date < $retentionStart) {
            continue;
        }
        allstat_email_campaign_upsert($pdo, $connection, $id, $fields);
        $eligible[$id] = [$kind, $date];
    }
    $campaignCount = count($eligible);

    // 2) Automatizace. Smazané v Ecomailu zmizí ze seznamu, u nás dostanou stav deleted (výpis je skryje).
    // Datum je den založení, u starších než retence posunuté dovnitř, jinak by je údržba denně mazala.
    $pipelines = null;
    $automations = [];
    $notes = '';
    try {
        $pipelines = allstat_ecomail_items(allstat_ecomail_get($base, $key, '/pipelines', [], $deadline));
    } catch (RuntimeException $e) {
        $notes .= ', automatizace: ' . mb_substr($e->getMessage(), 0, 80);
    }
    $automationFloor = (new DateTimeImmutable($retentionStart))->modify('+30 days')->format('Y-m-d');
    foreach ($pipelines ?? [] as $p) {
        $pipelineId = (int) ($p['id'] ?? 0);
        if ($pipelineId <= 0) {
            continue;
        }
        $id = ALLSTAT_ECOMAIL_PIPELINE_PREFIX . $pipelineId;
        $date = max($automationFloor, (allstat_ecomail_time($p['created_at'] ?? null) ?? allstat_ecomail_time($p['updated_at'] ?? null) ?? new DateTimeImmutable())->format('Y-m-d'));
        // Stav (aktivní, pozastavená) API nedává; prázdný stav zároveň vrací automatizaci, která se znovu objevila.
        allstat_email_campaign_upsert($pdo, $connection, $id, ['kind' => 'automation', 'name' => trim((string) ($p['name'] ?? '')) ?: '#' . $pipelineId,
            'state' => '', 'metric_date' => $date]);
        $eligible[$id] = ['automation', $date];
        $automations[] = $id;
    }
    if ($pipelines !== null) {
        $pdo->prepare("UPDATE email_campaigns SET state = 'deleted' WHERE connection_id = ? AND kind = 'automation'"
            . ($automations ? ' AND campaign_id NOT IN (' . implode(', ', array_fill(0, count($automations), '?')) . ')' : ''))
            ->execute(array_merge([$connectionId], $automations));
    }

    // 3) Statistiky podle priority (bez statistik, pak od nejdéle neobnovené, viz allstat_email_plan), dokud stačí čas.
    // Položka, která selže, se odloží (allstat_email_defer), takže neblokuje ostatní.
    allstat_email_retry_prune($pdo, $connectionId, $eligible);
    $deferred = count(array_filter(array_intersect_key($known, $eligible), static fn (array $r): bool => (int) ($r['retry_until'] ?? 0) > time()));
    $statsDone = 0;
    $pending = 0;
    $refused = 0;
    $failed = 0;
    $failedInRow = 0;
    $stopped = false;
    $lastError = '';
    foreach (allstat_email_plan($eligible, $known, $today) as $item) {
        $id = $item['id'];
        if ($stopped || microtime(true) > $deadline) {
            $pending++;
            continue;
        }
        $path = str_starts_with($id, ALLSTAT_ECOMAIL_PIPELINE_PREFIX)
            ? '/pipelines/' . rawurlencode(substr($id, strlen(ALLSTAT_ECOMAIL_PIPELINE_PREFIX))) . '/stats'
            : '/campaigns/' . rawurlencode($id) . '/stats';
        $resp = allstat_ecomail_request($base, $key, $path, [], $deadline);
        $status = (int) $resp['status'];
        $now = date('Y-m-d H:i:s');
        if ($status === 401) {
            throw new RuntimeException(allstat_ecomail_error($resp));
        }
        if ($status === 429) {
            $stopped = true;
            $pending++;
            $lastError = allstat_ecomail_error($resp);
            continue;
        }
        // Odmítnutá kampaň (smazaná, nepodporovaný kanál): dřív stažená čísla zůstanou do další obnovy, kampaň bez
        // čísel se odloží, aby se neukazovala s nulami a nešla v každém běhu první.
        if (in_array($status, [400, 403, 404, 422], true)) {
            if ($item['new']) {
                allstat_email_defer($pdo, $connectionId, $id);
                $deferred++;
            } else {
                allstat_email_campaign_upsert($pdo, $connection, $id, ['stats_at' => $now, 'orders_at' => $now]);
            }
            $refused++;
            continue;
        }
        if ($status !== 200 || !is_array($resp['json']['stats'] ?? null)) {
            allstat_email_defer($pdo, $connectionId, $id);
            $deferred++;
            $failed++;
            $lastError = allstat_ecomail_error($resp);
            $stopped = ++$failedInRow >= ALLSTAT_ECOMAIL_MAX_FAILURES;
            continue;
        }
        $failedInRow = 0;
        allstat_email_undefer($pdo, $connectionId, $id);
        $fields = allstat_ecomail_stats_fields($resp['json']['stats']);
        if ($fields['recipients'] === 0 && (int) ($known[$id]['recipients'] ?? 0) > 0) {
            // Prázdné statistiky dřív odeslané kampaně nepřepíšou uložená čísla.
            $fields = ['stats_at' => $now, 'orders_at' => $now];
        }
        allstat_email_campaign_upsert($pdo, $connection, $id, $fields);
        $statsDone++;
    }
    if ($failed > 0) {
        $notes .= sprintf(', %d selhalo: %s', $failed, mb_substr($lastError, 0, 80));
    } elseif ($stopped) {
        $notes .= ', ' . mb_substr($lastError, 0, 100);
    }

    // 4) Seznamy kontaktů: jednou denně, jen když zbývá čas.
    $lists = 0;
    $hasToday = (bool) allstat_fetch_one($pdo, "SELECT 1 FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key = 'subscribers' AND dimension = '' LIMIT 1", [(int) $connection['domain_id'], $connectionId, $today]);
    if (!$hasToday && microtime(true) < $deadline) {
        try {
            [$lists, $listNote] = allstat_ecomail_snapshots($pdo, $connection, $base, $key, $today, $deadline);
            $notes .= $listNote;
        } catch (RuntimeException $e) {
            $notes .= ', seznamy: ' . mb_substr($e->getMessage(), 0, 80);
        }
    }
    // Smazané automatizace zůstávají v součtu, jinak by celoživotní počet klesl a přírůstek vyšel záporný.
    $autoTotal = allstat_fetch_one($pdo, "SELECT COUNT(*) AS n, COALESCE(SUM(recipients), 0) AS sent FROM email_campaigns
        WHERE connection_id = ? AND kind = 'automation' AND stats_at IS NOT NULL", [$connectionId]);
    if ((int) ($autoTotal['n'] ?? 0) > 0) {
        allstat_email_snapshot($pdo, $connection, $today, 'automation_sent_total', (float) $autoTotal['sent']);
    }

    // 5) Denní metriky z kampaní, konverze podle dne odeslání.
    $daily = allstat_email_rebuild_daily($pdo, $connection, false);
    if ($failed > 0 && $statsDone === 0) {
        throw new RuntimeException($lastError);
    }

    return [
        'rows' => $statsDone + $lists * 3 + $daily,
        'pending' => $pending,
        'progress' => $statsDone,
        'summary' => sprintf('kampaně %d, automatizace %d, statistiky %d, seznamy %d%s%s%s%s', $campaignCount, count($automations), $statsDone, $lists,
            $pending > 0 ? sprintf(', %d nestihnuto (doplní další běh)', $pending) : '',
            $refused > 0 ? sprintf(', %d bez statistik (Ecomail je odmítl)', $refused) : '',
            $deferred > 0 ? sprintf(', %d odloženo po chybě', $deferred) : '', $notes),
    ];
}

/**
 * Denní snímek seznamů kontaktů. Vrací [počet seznamů, poznámka do souhrnu]. Seznam, který selže, se přeskočí;
 * odběratelé (největší seznam) se zapíšou jen po projití všech, jinak by den vypadal hotový s neúplným číslem.
 */
function allstat_ecomail_snapshots(PDO $pdo, array $connection, string $base, string $key, string $today, float $deadline): array
{
    $all = allstat_ecomail_items(allstat_ecomail_get($base, $key, '/lists', [], $deadline));
    // Podle id, aby rozlišení stejných názvů nezáviselo na pořadí odpovědi.
    usort($all, static fn (array $a, array $b): int => (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
    $lists = 0;
    $failed = 0;
    $complete = true;
    $maxSubscribed = null;
    $names = [];
    foreach ($all as $list) {
        $id = (int) ($list['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        if (microtime(true) > $deadline) {
            $complete = false;
            break;
        }
        // Název je dimenze snímku: dva seznamy se stejným názvem by si jinak přepisovaly čísla.
        $name = mb_substr(trim((string) ($list['name'] ?? '')) ?: '#' . $id, 0, 100);
        if (isset($names[$name])) {
            $name .= ' (#' . $id . ')';
        }
        $names[$name] = true;
        try {
            $counts = allstat_ecomail_get($base, $key, '/lists/' . $id, [], $deadline)['subscribers'] ?? null;
        } catch (RuntimeException $e) {
            // Seznam smazaný mezi výpisem a dotazem (404) neblokuje odběratele, jiná chyba ano.
            if (!str_contains($e->getMessage(), 'HTTP 404')) {
                $failed++;
            }
            continue;
        }
        if (!is_array($counts)) {
            $failed++;
            continue;
        }
        $subscribed = (float) ($counts['subscribed'] ?? 0);
        allstat_email_snapshot($pdo, $connection, $today, 'list_subscribed', $subscribed, $name);
        allstat_email_snapshot($pdo, $connection, $today, 'list_unsubscribed', (float) ($counts['unsubscribed'] ?? 0), $name);
        allstat_email_snapshot($pdo, $connection, $today, 'list_total', (float) array_sum(array_filter($counts, 'is_numeric')), $name);
        $maxSubscribed = max($maxSubscribed ?? 0, $subscribed);
        $lists++;
    }
    if ($complete && $failed === 0 && $maxSubscribed !== null) {
        allstat_email_snapshot($pdo, $connection, $today, 'subscribers', $maxSubscribed);
    }

    return [$lists, ($failed > 0 ? sprintf(', %d seznamů selhalo', $failed) : '') . ($complete ? '' : ', seznamy nedokončené (doplní další běh)')];
}

/** Test napojení: seznam kontaktních seznamů (jedno lehké GET, ověří klíč). */
function allstat_ecomail_test(array $connection, string $key): array
{
    $key = trim($key);
    if ($key === '') {
        return ['ok' => false, 'http' => 0, 'message' => t('Vyplň API klíč z Ecomailu (Správa účtu → Pro vývojáře) a ulož napojení.')];
    }
    $resp = allstat_ecomail_request((string) (($connection['api_base_url'] ?? '') ?: ALLSTAT_ECOMAIL_BASE), $key, '/lists');
    $status = (int) $resp['status'];
    if ($status !== 200 || !is_array($resp['json'])) {
        return ['ok' => false, 'http' => $status, 'message' => allstat_ecomail_error($resp)];
    }

    return ['ok' => true, 'http' => 200, 'message' => t('Ecomail odpovídá, API klíč platí (seznamy kontaktů: {count}).', ['count' => count(allstat_ecomail_items($resp['json']))])];
}
