<?php

require_once __DIR__ . '/oauth.php';
require_once __DIR__ . '/sync-engines.php';
require_once __DIR__ . '/ai-sources.php';
require_once __DIR__ . '/funnels.php';

const ALLSTAT_BACKFILL_MONTHS = 16;
const ALLSTAT_INCREMENTAL_DAYS = 7;

/**
 * Rolling backfill start date = yesterday minus N months ('history_months' in the recipe for providers with a shorter history).
 */
function allstat_backfill_start_date(?int $months = null): string
{
    return (new DateTimeImmutable('yesterday'))
        ->modify('-' . ($months ?? ALLSTAT_BACKFILL_MONTHS) . ' months')
        ->format('Y-m-d');
}

function allstat_sync_end_date(): string
{
    // Backfill uses completed days only (yesterday).
    return (new DateTimeImmutable('yesterday'))->format('Y-m-d');
}

function allstat_incremental_end_date(): string
{
    // Incremental + cron include TODAY (intraday/partial) so the dashboard can show "dnes".
    return (new DateTimeImmutable('today'))->format('Y-m-d');
}

function allstat_incremental_start_date(): string
{
    return (new DateTimeImmutable('today'))
        ->modify('-' . (ALLSTAT_INCREMENTAL_DAYS - 1) . ' days')
        ->format('Y-m-d');
}

/**
 * Compute one monthly chunk [start, end] starting at $chunkStart, clamped to yesterday.
 * Returns ['start','end','next' => next chunk start or null if done].
 */
function allstat_backfill_chunk(string $chunkStart): array
{
    $end = allstat_sync_end_date();
    $start = $chunkStart;

    try {
        $startDt = new DateTimeImmutable($start);
    } catch (Throwable) {
        $startDt = new DateTimeImmutable(allstat_backfill_start_date());
        $start = $startDt->format('Y-m-d');
    }

    $endDt = new DateTimeImmutable($end);
    if ($startDt > $endDt) {
        return ['start' => $end, 'end' => $end, 'next' => null];
    }

    $chunkEndDt = $startDt->modify('+1 month -1 day');
    if ($chunkEndDt >= $endDt) {
        return ['start' => $start, 'end' => $end, 'next' => null];
    }

    $next = $chunkEndDt->modify('+1 day')->format('Y-m-d');
    return ['start' => $start, 'end' => $chunkEndDt->format('Y-m-d'), 'next' => $next];
}

/**
 * Provider-agnostic sync dispatcher. Pulls [startDate, endDate] for one connection.
 * Updates status, note, last_sync_at, quota, and writes a sync log.
 * Returns ['ok'=>bool, 'message'=>string, 'stats'=>array|null].
 */
function allstat_sync_connection(PDO $pdo, array $config, array $connection, string $startDate, string $endDate, string $label = 'sync'): array
{
    $id = (int) $connection['id'];
    $providerKey = (string) ($connection['provider_key'] ?? '');

    // Native (verified) engines + any provider_key that has a declarative recipe.
    $recipe = allstat_sync_recipe($providerKey);
    if (!in_array($providerKey, ['ga4', 'gsc'], true) && $recipe === null) {
        return [
            'ok' => false,
            'message' => 'Sync pro providera "' . $providerKey . '" zatím není implementovaný (žádný engine ani recept).',
            'stats' => null,
        ];
    }

    $urlError = allstat_connection_urls_error($connection);
    if ($urlError !== null) {
        allstat_sync_mark($pdo, $connection, 'error', $label . ': ' . $urlError, false);
        return ['ok' => false, 'message' => $urlError, 'stats' => null];
    }

    // OAuth providers use a refreshable access token; API-key providers (Clarity) use the stored token directly.
    if ((int) ($connection['supports_oauth'] ?? 1) === 1) {
        $tokenResult = allstat_get_valid_access_token($pdo, $config, $connection);
        if (!$tokenResult['ok']) {
            allstat_sync_mark($pdo, $connection, 'error', $label . ': ' . $tokenResult['message'], false);
            return ['ok' => false, 'message' => $tokenResult['message'], 'stats' => null];
        }
        $token = $tokenResult['access_token'];
    } else {
        $token = allstat_decrypt_secret($connection['access_token_enc'] ?? null, $config);
        if (!$token) {
            $msg = 'Není uložen API token. Vyplň ho do pole API token.';
            allstat_sync_mark($pdo, $connection, 'error', $label . ': ' . $msg, false);
            return ['ok' => false, 'message' => $msg, 'stats' => null];
        }
    }

    // Dvě stahování téhož napojení najednou (cron a ruční historie) by si navzájem mazala rozpady: druhé počká.
    $lock = 'allstat_sync_' . md5($pdo->query('SELECT DATABASE()')->fetchColumn() . ':' . $id);
    $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 20)');
    $lockStmt->execute([$lock]);
    $locked = $lockStmt->fetchColumn();
    $lockStmt->closeCursor();
    if ($locked !== null && (int) $locked !== 1) {
        return ['ok' => false, 'busy' => true, 'message' => 'Tohle napojení se právě stahuje, zkus to za chvíli.', 'stats' => null];
    }

    try {
        AllstatSyncSeen::reset();
        $stats = match (true) {
            $providerKey === 'ga4' => allstat_ga4_sync($pdo, $config, $connection, $token, $startDate, $endDate),
            $providerKey === 'gsc' => allstat_gsc_sync($pdo, $config, $connection, $token, $startDate, $endDate),
            default => allstat_run_engine($recipe['engine'], $pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        };
        [$kept, $fixed] = allstat_apply_zero_fixes($pdo, (int) $connection['domain_id'], $id);
        if ($kept > 0) {
            $stats['summary'] .= '; ' . $kept . ' starších dnů ponecháno (zdroj vrátil nuly)';
            allstat_add_sync_log($pdo, (int) $connection['domain_id'], (int) $connection['source_id'], 'warning', strtoupper($providerKey) . ' ' . $label
                . ': zdroj vrátil u ' . $kept . ' starších dnů nuly, uložená čísla zůstala.');
        }
        if ($fixed) {
            // Původní hodnota zůstane v záznamu, ať se dá oprava dohledat a případně vrátit.
            $stats['summary'] .= '; opraveno na nulu: ' . implode(', ', $fixed);
            foreach (array_chunk($fixed, 3) as $part) {
                allstat_add_sync_log($pdo, (int) $connection['domain_id'], (int) $connection['source_id'], 'warning', strtoupper($providerKey) . ' ' . $label . ': opraveno na nulu podle zdroje: ' . implode(', ', $part));
            }
        }
        allstat_sync_mark($pdo, $connection, 'ok', $label . ': ' . $stats['summary'], true);
        allstat_add_sync_log($pdo, (int) $connection['domain_id'], (int) $connection['source_id'], 'info', ucfirst($label) . ' ' . strtoupper($providerKey) . ': ' . $stats['summary']);
        return ['ok' => true, 'message' => $stats['summary'], 'stats' => $stats];
    } catch (Throwable $exception) {
        $msg = mb_substr($exception->getMessage(), 0, 220);
        allstat_sync_mark($pdo, $connection, 'error', $label . ' chyba: ' . $msg, false);
        allstat_add_sync_log($pdo, (int) $connection['domain_id'], (int) $connection['source_id'], 'error', strtoupper($providerKey) . ' ' . $label . ': ' . $msg);
        return ['ok' => false, 'message' => $msg, 'stats' => null];
    } finally {
        try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); } catch (Throwable) { /* spadlé spojení zámek uvolní samo */ }
    }
}

function allstat_sync_mark(PDO $pdo, array $connection, string $status, string $note, bool $touchSync): void
{
    $sql = $touchSync
        ? 'UPDATE domain_sources SET status = ?, note = ?, last_sync_at = NOW(), updated_at = NOW() WHERE id = ?'
        : 'UPDATE domain_sources SET status = ?, note = ?, updated_at = NOW() WHERE id = ?';
    $pdo->prepare($sql)->execute([$status, mb_substr($note, 0, 220), (int) $connection['id']]);
}

/**
 * Nahradí denní rozpad (kanály, stránky, dotazy…) čerstvě staženými řádky.
 *
 * $download($add) stáhne všechny stránky odpovědi a každý řádek předá přes $add(den, [hodnoty $keys a pak $values],
 * původní klíč). Null místo hodnot = API den vrátilo, ale tenhle řádek se neukládá. Do databáze se sáhne, až když
 * stahování doběhne celé, takže chyba uprostřed nechá uložená data, jak byla. Pak se v jedné transakci smažou dny,
 * které API vrátilo (a dny z $days), a řádky se zapíšou se sčítáním:
 * - bez mazání zůstávaly řádky, které zdroj mezitím zařadil jinam (GA4 zpětně přesouvá návštěvy z „Unassigned“
 *   do správného kanálu), a součet rozpadu pak byl vyšší než počet návštěv,
 * - bez sčítání se přepsaly hodnoty, které databáze bere jako stejné (diakritika, velikost písmen, oříznutá délka).
 * Den, ve kterém by rozpad přišel o celý uložený sloupec (nebo o všechny řádky), zůstane, jak byl. Výjimkou je dnešek
 * a opravy na nulu podle allstat_zero_fix_days(): jinak nejde o změnu ve zdroji, ale o chybějící odpověď.
 * Vrátí-li $download false (výsledek narazil na strop a není úplný), nic se nemaže a řádky se jen přepíšou.
 */
function allstat_daily_replace(PDO $pdo, string $table, int $domainId, array $keys, array $values, callable $download, array $days = []): int
{
    $buffer = fopen('php://temp/maxmemory:8388608', 'w+b');
    $sums = array_fill_keys($days, []);
    $days = [];
    $seen = [];
    $count = 0;
    try {
        $complete = $download(static function (string $date, ?array $row, string $id) use ($buffer, $keys, $values, &$days, &$sums, &$seen, &$count): void {
            $days[$date] = true;
            $sums[$date] ??= [];
            if ($row === null) { return; }
            // Data za dnešek se mění i mezi stránkami odpovědi, stejný řádek pak přijde dvakrát a sečetl by se.
            $hash = unpack('q', hash('xxh3', $date . "\0" . $id, true))[1];
            if (isset($seen[$hash])) { return; }
            $seen[$hash] = true;
            $line = json_encode([$date, ...$row], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            if (fwrite($buffer, $line) !== strlen($line)) {
                throw new RuntimeException('Stažená data se nepodařilo odložit do dočasného souboru.');
            }
            foreach ($values as $i => $column) { $sums[$date][$column] = ($sums[$date][$column] ?? 0) + abs((float) $row[count($keys) + $i]); }
            $count++;
        }) !== false;
        unset($seen);
        $hold = $complete ? allstat_daily_hold($pdo, $table, $domainId, array_values(array_diff($values, ['position'])), $sums) : [];
        $days = $complete ? array_diff_key($sums, $hold) : $days;
        if (!$days) { return 0; }

        $columns = [...$keys, ...$values];
        $update = [];
        foreach ($values as $column) {
            if (!$complete) {
                $update[] = "$column = " . allstat_keep_sql($column);
            } elseif ($column === 'position') {
                // Průměrná pozice se váží zobrazeními. Databáze přiřazuje zleva, proto se musí spočítat dřív, než se zobrazení přičtou.
                array_unshift($update, 'position = CASE WHEN impressions + VALUES(impressions) > 0 THEN (position * impressions + VALUES(position) * VALUES(impressions)) / (impressions + VALUES(impressions)) ELSE VALUES(position) END');
            } else {
                $update[] = "$column = $column + VALUES($column)";
            }
        }
        $insert = static function (array $params, int $rows) use ($pdo, $table, $columns, $update): void {
            $pdo->prepare('INSERT INTO ' . $table . ' (domain_id, metric_date, ' . implode(', ', $columns) . ') VALUES '
                . implode(',', array_fill(0, $rows, '(' . implode(', ', array_fill(0, count($columns) + 2, '?')) . ')'))
                . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $update))->execute($params);
        };

        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) { $pdo->beginTransaction(); }
        try {
            if ($complete) {
                $pdo->prepare('DELETE FROM ' . $table . ' WHERE domain_id = ? AND metric_date IN (' . implode(',', array_fill(0, count($days), '?')) . ')')
                    ->execute([$domainId, ...array_map('strval', array_keys($days))]);
            }
            rewind($buffer);
            $params = [];
            $rows = 0;
            while (($line = fgets($buffer)) !== false) {
                $row = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                if (isset($hold[$row[0]])) { continue; }
                array_push($params, $domainId, ...$row);
                if (++$rows === 200) {
                    $insert($params, $rows);
                    $params = [];
                    $rows = 0;
                }
            }
            if ($rows > 0) { $insert($params, $rows); }
            if ($ownTransaction) { $pdo->commit(); }
        } catch (Throwable $exception) {
            if ($ownTransaction && $pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    } finally {
        fclose($buffer);
    }

    return $count;
}

/**
 * Dny, které má denní rozpad nechat, jak byly: nový by v nich vynuloval sloupec, který uložený má.
 *
 * @param array<string, array<string, float>> $sums den => sloupec => součet v novém rozpadu
 * @return array<string, true>
 */
function allstat_daily_hold(PDO $pdo, string $table, int $domainId, array $columns, array $sums): array
{
    $check = array_map('strval', array_keys(array_filter($sums, static fn (array $sum, string $date): bool => $date <= allstat_settled_day()
        && count(array_filter(array_intersect_key($sum, array_flip($columns)))) < count($columns), ARRAY_FILTER_USE_BOTH)));
    if (!$check) { return []; }
    $rows = $pdo->prepare('SELECT metric_date, ' . implode(', ', array_map(static fn (string $c): string => "SUM(ABS($c))", $columns)) . ' FROM ' . $table
        . ' WHERE domain_id = ? AND metric_date IN (' . implode(',', array_fill(0, count($check), '?')) . ') GROUP BY metric_date');
    $rows->execute([$domainId, ...$check]);
    $lost = [];
    $gone = [];
    foreach ($rows->fetchAll(PDO::FETCH_NUM) as $row) {
        // Den úplně bez řádků: GA4 návštěvy přeřadil jinam (odkazující web, který jím být přestal), nebo odpověď chybí.
        if (!array_filter($sums[$row[0]])) { $gone[$row[0]] = 1.0; continue; }
        foreach ($columns as $i => $column) {
            if ((float) $row[$i + 1] > 0 && empty($sums[$row[0]][$column])) { $lost[$column][$row[0]] = $row[$i + 1]; }
        }
    }
    $hold = array_diff_key($gone, array_flip(allstat_zero_fix_days('', $gone, array_map(static fn (array $sum): bool => (bool) array_filter($sum), $sums), true)));
    foreach ($lost as $column => $days) {
        $sent = array_map(static fn (array $sum): bool => !empty($sum[$column]), $sums);
        $hold += array_diff_key($days, array_flip(allstat_zero_fix_days($column, $days, $sent)));
    }

    return array_fill_keys(array_keys($hold), true);
}

function allstat_gsc_sync(PDO $pdo, array $config, array $connection, string $accessToken, string $startDate, string $endDate): array
{
    $siteUrl = trim((string) ($connection['property_id'] ?? ''));
    if ($siteUrl === '') {
        throw new RuntimeException('Pro GSC vyplň Property ID = přesný siteUrl (sc-domain:... nebo https://...).');
    }

    $domainId = (int) $connection['domain_id'];
    $base = 'https://searchconsole.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/searchAnalytics/query';
    $authHeader = [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
    ];

    // Projde stránky výsledků a řádky předává $handler po jednom (v paměti nikdy není celá odpověď).
    // Vrací false, když výsledek narazil na strop a není úplný.
    $stream = function (array $dimensions, callable $handler) use ($base, $authHeader, $startDate, $endDate): bool {
        $rowLimit = 25000;
        for ($startRow = 0; $startRow < 200000; $startRow += $rowLimit) {
            $body = json_encode([
                'startDate' => $startDate,
                'endDate' => $endDate,
                'dimensions' => $dimensions,
                'rowLimit' => $rowLimit,
                'startRow' => $startRow,
            ]);
            $response = allstat_http_request('POST', $base, $authHeader, $body, 60);
            if ($response['status'] !== 200) {
                $err = $response['json']['error']['message'] ?? (substr($response['body'], 0, 200) ?: allstat_http_transport_detail($response));
                throw new RuntimeException('GSC API HTTP ' . $response['status'] . ': ' . $err);
            }
            $rows = $response['json']['rows'] ?? [];
            foreach ($rows as $row) {
                $handler($row);
            }
            if (count($rows) < $rowLimit) { return true; }
        }
        return false;
    };

    // 1) Daily totals → metrics_daily (only clicks/impressions; preserves GA4 columns)
    $metricStatement = $pdo->prepare('
        INSERT INTO metrics_daily (domain_id, metric_date, clicks, impressions)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE clicks = ' . allstat_keep_sql('clicks') . ', impressions = ' . allstat_keep_sql('impressions') . ', updated_at = NOW()
    ');
    $dailyCount = 0;
    $stream(['date'], function (array $row) use ($metricStatement, $domainId, &$dailyCount): void {
        $date = (string) ($row['keys'][0] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return; }
        $day = ['clicks' => (int) round((float) ($row['clicks'] ?? 0)), 'impressions' => (int) round((float) ($row['impressions'] ?? 0))];
        $metricStatement->execute([$domainId, $date, ...array_values($day)]);
        foreach ($day as $key => $value) { AllstatSyncSeen::note('site', $date, $key, $value); }
        $dailyCount++;
    });

    // 2) Dotazy → search_queries_daily a 3) stránky → gsc_pages_daily
    $breakdown = static fn (string $table, string $dimension, string $column, int $length): int => allstat_daily_replace(
        $pdo, $table, $domainId, [$column], ['clicks', 'impressions', 'position'],
        static fn (callable $add): bool => $stream(['date', $dimension], static function (array $row) use ($add, $length): void {
            $date = (string) ($row['keys'][0] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return; }
            $value = (string) ($row['keys'][1] ?? '');
            $add($date, $value === '' ? null : [
                mb_substr($value, 0, $length),
                (int) round((float) ($row['clicks'] ?? 0)),
                (int) round((float) ($row['impressions'] ?? 0)),
                round((float) ($row['position'] ?? 0), 2),
            ], $value);
        })
    );
    $queryCount = $breakdown('search_queries_daily', 'query', 'query_text', 220);
    $pageCount = $breakdown('gsc_pages_daily', 'page', 'page', 255);

    return [
        'range' => $startDate . ' → ' . $endDate,
        'metrics_daily_rows' => $dailyCount,
        'queries_rows' => $queryCount,
        'pages_rows' => $pageCount,
        'summary' => sprintf('%d dní, %d dotazů, %d stránek (%s → %s)', $dailyCount, $queryCount, $pageCount, $startDate, $endDate),
    ];
}

function allstat_ga4_sync(PDO $pdo, array $config, array $connection, string $accessToken, string $startDate, string $endDate): array
{
    $property = allstat_normalize_ga4_property((string) ($connection['property_id'] ?? ''));
    if (!str_starts_with($property, 'properties/')) {
        throw new RuntimeException('Property ID musí být ve formátu "properties/123456789".');
    }

    $domainId = (int) $connection['domain_id'];
    $authHeader = [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
    ];
    $baseUrl = 'https://analyticsdata.googleapis.com/v1beta/' . $property . ':runReport';

    $latestQuota = null;
    $restricted = [];
    $report = function (array $body) use ($baseUrl, $authHeader, &$latestQuota, &$restricted): array {
        $body['returnPropertyQuota'] = true;
        $response = allstat_http_request('POST', $baseUrl, $authHeader, json_encode($body), 60);
        if ($response['status'] !== 200) {
            $err = $response['json']['error']['message'] ?? (substr($response['body'], 0, 200) ?: allstat_http_transport_detail($response));
            throw new RuntimeException('GA4 API HTTP ' . $response['status'] . ': ' . $err);
        }
        if (isset($response['json']['propertyQuota'])) {
            $latestQuota = $response['json']['propertyQuota'];
        }
        // Metriky, na které účet v GA4 nemá právo (tržby, náklady), vrací Google jako samé nuly bez chyby.
        foreach ($response['json']['metadata']['schemaRestrictionResponse']['activeMetricRestrictions'] ?? [] as $r) { $restricted[(string) ($r['metricName'] ?? '')] = true; }
        return $response['json'] ?? [];
    };

    $toDate = static function (string $raw): ?string {
        if (!preg_match('/^\d{8}$/', $raw)) { return null; }
        return substr($raw, 0, 4) . '-' . substr($raw, 4, 2) . '-' . substr($raw, 6, 2);
    };

    // 1) Daily core metrics (single report; engagement + new users add no extra request)
    $daily = $report([
        'dateRanges' => [['startDate' => $startDate, 'endDate' => $endDate]],
        'dimensions' => [['name' => 'date']],
        'metrics' => [
            ['name' => 'sessions'],
            ['name' => 'engagedSessions'],
            ['name' => 'userEngagementDuration'],
            ['name' => 'activeUsers'],
            ['name' => 'newUsers'],
            // keyEvents = klíčové události (dřív „conversions“, Google metriku přejmenoval 6. 5. 2024 a starý název
            // vede jako zastaralý). Stejná data; v DB i v aplikaci zůstává sloupec conversions.
            ['name' => 'keyEvents'],
            // totalRevenue = GA4 headline revenue (purchase + ad + subscription). For ecommerce-only
            // sales swap to purchaseRevenue. Universal metric → returns 0 on properties without revenue,
            // so it's safe in the core (unwrapped) report.
            ['name' => 'totalRevenue'],
        ],
    ]);
    $siteColumns = ['visits', 'engaged_sessions', 'engagement_time_sec', 'users_count', 'new_users', 'conversions', 'revenue'];
    $metricStatement = $pdo->prepare('
        INSERT INTO metrics_daily (domain_id, metric_date, ' . implode(', ', $siteColumns) . ')
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ' . allstat_keep_sql($c), $siteColumns)) . ',
            updated_at = NOW()
    ');
    $dailyCount = 0;
    $dailyDates = [];
    foreach ($daily['rows'] ?? [] as $row) {
        $date = $toDate($row['dimensionValues'][0]['value'] ?? '');
        if (!$date) { continue; }
        $day = [
            (int) ($row['metricValues'][0]['value'] ?? 0),
            (int) ($row['metricValues'][1]['value'] ?? 0),
            (int) round((float) ($row['metricValues'][2]['value'] ?? 0)),
            (int) ($row['metricValues'][3]['value'] ?? 0),
            (int) ($row['metricValues'][4]['value'] ?? 0),
            (int) ($row['metricValues'][5]['value'] ?? 0),
            round((float) ($row['metricValues'][6]['value'] ?? 0), 2),
        ];
        $metricStatement->execute([$domainId, $date, ...$day]);
        foreach ($siteColumns as $i => $column) { AllstatSyncSeen::note('site', $date, $column, $day[$i]); }
        $dailyCount++;
        $dailyDates[] = $date;
    }

    // Rozpad GA4 podle dne a dalších dimenzí: stáhne všechny stránky a nahradí jimi uložené dny (allstat_daily_replace).
    // $map(dimenze bez data, metriky) vrací hodnoty sloupců $keys a $values, nebo null, když se řádek neukládá.
    // $days = dny, které se mají vyčistit, i když v nich rozpad žádný řádek nemá (jinak jen dny z odpovědi).
    $breakdown = static function (string $table, array $keys, array $values, array $dimensions, array $metrics, callable $map, array $days = [], ?array $filter = null) use ($pdo, $domainId, $report, $toDate, $startDate, $endDate): int {
        return allstat_daily_replace($pdo, $table, $domainId, $keys, $values, static function (callable $add) use ($dimensions, $metrics, $map, $filter, $report, $toDate, $startDate, $endDate): bool {
            $dimensions = ['date', ...$dimensions];
            $limit = 10000;
            for ($offset = 0; ; $offset += $limit) {
                $page = $report([
                    'dateRanges' => [['startDate' => $startDate, 'endDate' => $endDate]],
                    'dimensions' => array_map(static fn (string $name): array => ['name' => $name], $dimensions),
                    'metrics' => array_map(static fn (string $name): array => ['name' => $name], $metrics),
                    // Pevné pořadí: bez něj GA4 řádky se stejnou hodnotou mezi stránkami přehazuje a některé by chyběly.
                    'orderBys' => array_map(static fn (string $name): array => ['dimension' => ['dimensionName' => $name]], $dimensions),
                    'limit' => $limit,
                    'offset' => $offset,
                ] + ($filter !== null ? ['dimensionFilter' => ['filter' => $filter]] : []));
                $rows = $page['rows'] ?? [];
                foreach ($rows as $row) {
                    $dims = array_pad(array_map(static fn (array $v): string => (string) ($v['value'] ?? ''), $row['dimensionValues'] ?? []), count($dimensions), '');
                    $date = $toDate((string) array_shift($dims));
                    if (!$date) { continue; }
                    $numbers = array_pad(array_map(static fn (array $v): float => (float) ($v['value'] ?? 0), $row['metricValues'] ?? []), count($metrics), 0.0);
                    $add($date, $map($dims, $numbers), implode("\0", $dims));
                }
                if (count($rows) < $limit || $offset + $limit >= (int) ($page['rowCount'] ?? 0)) {
                    return true;
                }
            }
        }, $days);
    };
    // Rozpad, který některé služby GA4 nemají (metriky e-shopu, Google Signals, filtr): chyba nesmí shodit zbytek.
    $optional = static function (callable $run): int {
        try {
            return $run();
        } catch (Throwable) {
            return 0;
        }
    };
    $text = static fn (string $value, int $length, string $empty = ''): string => mb_substr($value, 0, $length) ?: $empty;

    // 2) Kanály. totalRevenue po kanálech (1.5.5): tržby podle zdroje vedle konverzí reklamních platforem.
    $sourceCount = $breakdown('traffic_sources_daily', ['source'], ['sessions', 'conversions', 'revenue'],
        ['sessionDefaultChannelGroup'], ['sessions', 'keyEvents', 'totalRevenue'],
        static fn (array $d, array $m): array => [$text($d[0], 80, '(other)'), (int) $m[0], (int) $m[1], round($m[2], 2)]);

    // 3) Vstupní stránky
    $landingCount = $breakdown('landing_pages_daily', ['path'], ['sessions', 'conversions'],
        ['landingPage'], ['sessions', 'keyEvents'],
        static fn (array $d, array $m): ?array => in_array(trim($d[0]), ['', '(not set)'], true) ? null : [mb_substr(trim($d[0]), 0, 220), (int) $m[0], (int) $m[1]]);

    // 4) Země a kraje
    $geoCount = $breakdown('geo_daily', ['country', 'region'], ['sessions', 'users', 'conversions'],
        ['country', 'region'], ['sessions', 'activeUsers', 'keyEvents'],
        static fn (array $d, array $m): array => [$text($d[0], 80, '(not set)'), $text($d[1], 120, '(not set)'), (int) $m[0], (int) $m[1], (int) $m[2]]);

    // 5) Události (den × název)
    $eventCount = $optional(static fn (): int => $breakdown('events_daily', ['event_name'], ['event_count', 'key_events'],
        ['eventName'], ['eventCount', 'keyEvents'],
        static fn (array $d, array $m): ?array => $d[0] === '' ? null : [mb_substr($d[0], 0, 120), (int) $m[0], (int) round($m[1])]));

    // 5b) Trychtýře: eventy z AKTIVNÍCH trychtýřů webu rozpadlé podle kanálu / zdroje / média / kampaně
    //     (date × eventName × session dimenze) → events_source_daily. Stránkuje se přes offset (max. 20 stran),
    //     zapisuje se až po stažení všeho (DELETE okna + INSERT v transakci). Chyba nesmí shodit zbytek syncu.
    $funnelCount = 0;
    try {
        $funnelEvents = allstat_funnel_events_for_domain($pdo, $domainId);
        if ($funnelEvents) {
            $funnelRows = [];
            $offset = 0;
            $pageLimit = 10000;
            for ($funnelPage = 0; $funnelPage < 20; $funnelPage++) {
                $funnelReport = $report([
                    'dateRanges' => [['startDate' => $startDate, 'endDate' => $endDate]],
                    'dimensions' => [['name' => 'date'], ['name' => 'eventName'], ['name' => 'sessionDefaultChannelGroup'], ['name' => 'sessionSource'], ['name' => 'sessionMedium'], ['name' => 'sessionCampaignName']],
                    'metrics' => [['name' => 'eventCount'], ['name' => 'totalUsers']],
                    'dimensionFilter' => ['filter' => ['fieldName' => 'eventName', 'inListFilter' => ['values' => $funnelEvents]]],
                    'limit' => $pageLimit,
                    'offset' => $offset,
                ]);
                $funnelPageRows = $funnelReport['rows'] ?? [];
                array_push($funnelRows, ...allstat_funnel_parse_source_rows($funnelReport));
                $rowCount = (int) ($funnelReport['rowCount'] ?? 0);
                $offset += $pageLimit;
                if (count($funnelPageRows) < $pageLimit || $offset >= $rowCount) {
                    break;
                }
                if ($funnelPage === 19) { throw new RuntimeException('víc než 200 000 řádků, zkrať období'); } // oříznutá data nesmí nahradit uložená
            }
            $funnelCount = allstat_funnel_store_source_rows($pdo, $domainId, $startDate, $endDate, $funnelEvents, $funnelRows);
        }
    } catch (Throwable $exception) {
        error_log('AllStat GA4 trychtýře (domain ' . $domainId . '): ' . $exception->getMessage());
    }

    // 6) Návštěvy z AI nástrojů (den × sessionSource, filtr na známé nástroje). Víc adres patří jednomu nástroji,
    //    sečtou se při zápisu.
    $aiCount = $optional(static fn (): int => $breakdown('ai_sources_daily', ['source'], ['sessions', 'conversions'],
        ['sessionSource'], ['sessions', 'keyEvents'],
        static function (array $d, array $m): ?array {
            $label = allstat_classify_ai_source($d[0]);
            return $label === null ? null : [mb_substr($label, 0, 80), (int) $m[0], (int) $m[1]];
        }, $dailyDates,
        ['fieldName' => 'sessionSource', 'stringFilter' => ['matchType' => 'PARTIAL_REGEXP', 'value' => allstat_ai_source_regexp(), 'caseSensitive' => false]]));

    // 7) Odkazující weby (den × sessionSource, médium referral)
    $referrerCount = $optional(static fn (): int => $breakdown('referrers_daily', ['source'], ['sessions', 'conversions'],
        ['sessionSource'], ['sessions', 'keyEvents'],
        static fn (array $d, array $m): ?array => in_array(trim($d[0]), ['', '(not set)'], true) ? null : [mb_substr(trim($d[0]), 0, 190), (int) $m[0], (int) $m[1]],
        $dailyDates,
        ['fieldName' => 'sessionMedium', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'referral', 'caseSensitive' => false]]));

    // 8) Zařízení
    $deviceCount = $optional(static fn (): int => $breakdown('device_daily', ['device'], ['sessions', 'users', 'conversions'],
        ['deviceCategory'], ['sessions', 'totalUsers', 'keyEvents'],
        static fn (array $d, array $m): array => [$text($d[0], 40, '(other)'), (int) $m[0], (int) $m[1], (int) $m[2]]));

    // 9) Všechny stránky
    $pageCount = $optional(static fn (): int => $breakdown('pages_daily', ['path'], ['views', 'sessions', 'conversions'],
        ['pagePath'], ['screenPageViews', 'sessions', 'keyEvents'],
        static fn (array $d, array $m): ?array => in_array(trim($d[0]), ['', '(not set)'], true) ? null : [mb_substr(trim($d[0]), 0, 220), (int) $m[0], (int) $m[1], (int) $m[2]]));

    // 10) UTM kampaně (den × kampaň × zdroj × médium × obsah × vstupní stránka): kdo přišel z utm_campaign=X na stránku Y
    //     a konvertoval. Ukládá se jen označená návštěvnost, řádky bez kampaně z organického, přímého a odkazujícího
    //     provozu se přeskočí.
    $utmCount = $optional(static fn (): int => $breakdown('utm_daily', ['campaign', 'source', 'medium', 'content', 'landing_page'], ['sessions', 'conversions', 'engaged_sessions', 'revenue'],
        ['sessionCampaignName', 'sessionSource', 'sessionMedium', 'sessionManualAdContent', 'landingPage'], ['sessions', 'keyEvents', 'engagedSessions', 'totalRevenue'],
        static function (array $d, array $m) use ($text): ?array {
            $campaign = $text($d[0], 150, '(not set)');
            $medium = $text($d[2], 60, '(none)');
            if (in_array($campaign, ['(not set)', '(organic)', '(direct)', '(referral)'], true) && in_array($medium, ['(none)', 'organic', 'referral', '(not set)'], true)) {
                return null;
            }
            return [$campaign, $text($d[1], 120, '(not set)'), $medium, $text($d[3], 120, '(not set)'), mb_substr(trim($d[4]), 0, 190),
                (int) $m[0], (int) $m[1], (int) $m[2], round($m[3], 2)];
        }, $dailyDates));

    // 11) Produkty e-shopu
    $itemCount = $optional(static fn (): int => $breakdown('items_daily', ['item_name'], ['items_viewed', 'items_added_to_cart', 'items_purchased', 'item_revenue'],
        ['itemName'], ['itemsViewed', 'itemsAddedToCart', 'itemsPurchased', 'itemRevenue'],
        static fn (array $d, array $m): ?array => in_array(trim($d[0]), ['', '(not set)'], true) ? null : [mb_substr(trim($d[0]), 0, 200), (int) $m[0], (int) $m[1], (int) $m[2], round($m[3], 2)],
        $dailyDates));

    // 12) Demografie (den × věk × pohlaví). Potřebuje Google Signals; malé segmenty GA4 kvůli soukromí vynechává,
    //     proto se nahrazují jen dny, které vrátí.
    $demoCount = $optional(static fn (): int => $breakdown('demographics_daily', ['age_bracket', 'gender'], ['users'],
        ['userAgeBracket', 'userGender'], ['activeUsers'],
        static fn (array $d, array $m): array => [$text($d[0], 20, 'unknown'), $text($d[1], 20, 'unknown'), (int) $m[0]]));

    // 13) Počet různých uživatelů za běžná období → period_users. Denní activeUsers se sčítat nedají (vícedenní
    //     návštěvník by byl započten vícekrát), proto se GA4 zeptá za každé období zvlášť. Jen u čerstvé
    //     synchronizace (cron, ruční sync), stahování historie to nepotřebuje. Chyba nesmí shodit zbytek.
    $periodUsersCount = 0;
    if ($endDate >= (new DateTimeImmutable('yesterday'))->format('Y-m-d')) {
        try {
            $periodUsersCount = allstat_ga4_sync_period_users($pdo, $domainId, $report);
        } catch (Throwable) {
            $periodUsersCount = -1;
        }
    }

    if ($latestQuota) {
        $pdo->prepare('UPDATE domain_sources SET quota_json = ?, quota_updated_at = NOW() WHERE id = ?')
            ->execute([json_encode($latestQuota, JSON_UNESCAPED_UNICODE), (int) $connection['id']]);
    }

    return [
        'range' => $startDate . ' → ' . $endDate,
        'metrics_daily_rows' => $dailyCount,
        'traffic_sources_rows' => $sourceCount,
        'landing_pages_rows' => $landingCount,
        'pages_rows' => $pageCount,
        'device_rows' => $deviceCount,
        'geo_rows' => $geoCount,
        'events_rows' => $eventCount,
        'ai_sources_rows' => $aiCount,
        'referrers_rows' => $referrerCount,
        'utm_rows' => $utmCount,
        'items_rows' => $itemCount,
        'demographics_rows' => $demoCount,
        'funnel_rows' => $funnelCount,
        'period_users_rows' => $periodUsersCount,
        'quota' => $latestQuota,
        'summary' => sprintf('%d dní, %d channel, %d landing, %d pages, %d device, %d geo, %d events, %d AI, %d ref, %d utm, %d items, %d demo%s%s (%s → %s)', $dailyCount, $sourceCount, $landingCount, $pageCount, $deviceCount, $geoCount, $eventCount, $aiCount, $referrerCount, $utmCount, $itemCount, $demoCount, $funnelCount > 0 ? sprintf(', %d trychtýř', $funnelCount) : '',
            $periodUsersCount > 0 ? sprintf(', %d období uživatelů', $periodUsersCount) : ($periodUsersCount < 0 ? ', uživatelé za období: chyba' : ''), $startDate, $endDate)
            . ($restricted ? '; účet Google nemá v GA4 právo na ' . implode(', ', array_keys($restricted)) : ''),
    ];
}

/**
 * Období, pro která se ukládá počet různých uživatelů: relativní období MCP (končí včerejškem), rychlé volby
 * dashboardu (7/30/90 dní včetně dneška), běžící i minulý měsíc a rok a uzavřené měsíce za poslední rok, vždy
 * i se srovnávacím obdobím (allstat_previous_range), aby šla spočítat změna. Vrací [klíč => [start, end, closed]].
 *
 * @return array<string, array{0: string, 1: string, 2: bool}>
 */
function allstat_ga4_period_windows(DateTimeImmutable $today): array
{
    $today = $today->setTime(0, 0);
    $yesterday = $today->modify('-1 day');
    $windows = [];
    $add = static function (DateTimeImmutable $s, DateTimeImmutable $e, bool $closed = false) use (&$windows): void {
        if ($s > $e) {
            return;
        }
        foreach ([[$s->format('Y-m-d'), $e->format('Y-m-d')], allstat_previous_range($s->format('Y-m-d'), $e->format('Y-m-d'))] as $i => [$ws, $we]) {
            $windows[$ws . '|' . $we] ??= [$ws, $we, $closed || $i === 1 && $closed];
        }
    };
    foreach ([7, 30, 90, 365] as $n) {
        $add($yesterday->modify('-' . ($n - 1) . ' days'), $yesterday);
    }
    foreach ([7, 30, 90] as $n) {
        $add($today->modify('-' . ($n - 1) . ' days'), $today);
    }
    $year = (int) $today->format('Y');
    $add($today->modify('first day of this month'), $yesterday);
    $add($today->setDate($year, 1, 1), $yesterday);
    $add($today->modify('first day of last month'), $today->modify('last day of last month'));
    $add($today->setDate($year - 1, 1, 1), $today->setDate($year - 1, 12, 31), true);
    // Uzavřené měsíce za poslední rok (otázky typu „kolik lidí přišlo v červnu"). Měsíc starší než 3 dny po
    // svém konci se už nemění, ty se stahují jen jednou (viz allstat_ga4_sync_period_users).
    for ($i = 2; $i <= 13; $i++) {
        $m = $today->modify('first day of this month')->modify('-' . $i . ' months');
        $add($m, $m->modify('last day of this month'), true);
    }

    return $windows;
}

/**
 * Stáhne z GA4 activeUsers a newUsers za období z allstat_ga4_period_windows (po 4 obdobích na dotaz) a uloží je
 * do period_users. Uzavřená období, která už jsou uložená po svém konci + 3 dny, se znovu nestahují.
 * $report je dotaz na runReport (vyhazuje výjimku při chybě). Vrací počet uložených období.
 */
function allstat_ga4_sync_period_users(PDO $pdo, int $domainId, callable $report, ?DateTimeImmutable $today = null): int
{
    $windows = allstat_ga4_period_windows($today ?? new DateTimeImmutable('today'));
    $stored = [];
    foreach (allstat_fetch_all($pdo, 'SELECT start_date, end_date, updated_at FROM period_users WHERE domain_id = ?', [$domainId]) as $r) {
        $stored[$r['start_date'] . '|' . $r['end_date']] = (string) $r['updated_at'];
    }
    $todo = [];
    foreach ($windows as $key => [$s, $e, $closed]) {
        $final = (new DateTimeImmutable($e))->modify('+3 days')->format('Y-m-d 23:59:59');
        if ($closed && isset($stored[$key]) && $stored[$key] > $final) {
            continue; // uzavřené období s definitivními čísly už je uložené
        }
        $todo[] = [$s, $e];
    }

    $stmt = $pdo->prepare('INSERT INTO period_users (domain_id, start_date, end_date, active_users, new_users) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE active_users = IF(VALUES(active_users) = 0, active_users, VALUES(active_users)), new_users = IF(VALUES(active_users) = 0, new_users, VALUES(new_users)), updated_at = CURRENT_TIMESTAMP');
    $saved = 0;
    foreach (array_chunk($todo, 4) as $chunk) {
        $ranges = [];
        foreach ($chunk as $i => [$s, $e]) {
            $ranges[] = ['startDate' => $s, 'endDate' => $e, 'name' => 'r' . $i];
        }
        $resp = $report(['dateRanges' => $ranges, 'metrics' => [['name' => 'activeUsers'], ['name' => 'newUsers']]]);
        foreach (allstat_ga4_parse_range_totals($resp, count($ranges)) as $i => [$active, $new]) {
            [$s, $e] = $chunk[$i];
            $stmt->execute([$domainId, $s, $e, $active, $new]);
            $saved++;
        }
    }

    return $saved;
}

/**
 * Součty metrik po obdobích z odpovědi runReport s více dateRanges a bez dalších dimenzí. GA4 přidá řádkům
 * dimenzi dateRange (hodnota = name z dotazu, tady r0…r3, případně date_range_N). Období bez řádku = 0.
 *
 * @return array<int, array{0: int, 1: int}> index období => [activeUsers, newUsers]
 */
function allstat_ga4_parse_range_totals(array $resp, int $count): array
{
    $headers = array_column($resp['dimensionHeaders'] ?? [], 'name');
    $rangeIdx = array_search('dateRange', $headers, true);
    $out = array_fill(0, $count, [0, 0]);
    foreach ($resp['rows'] ?? [] as $row) {
        $label = $rangeIdx !== false ? (string) ($row['dimensionValues'][$rangeIdx]['value'] ?? '') : ($count === 1 ? 'r0' : '');
        if (!preg_match('/^(?:r|date_range_)(\d+)$/', $label, $m) || (int) $m[1] >= $count) {
            continue;
        }
        $out[(int) $m[1]] = [(int) ($row['metricValues'][0]['value'] ?? 0), (int) ($row['metricValues'][1]['value'] ?? 0)];
    }

    return $out;
}
