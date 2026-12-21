<?php

/**
 * Google Merchant Center (Merchant API v1), jen čtení.
 *
 * - Výkon po dnech: kliknutí a zobrazení produktů (product_performance_view) a odkazů na e-shop
 *   (non_product_performance_view). clicks = obojí dohromady, stejně jako „Kliknutí“ v Merchant Center.
 * - Zdraví feedu: denní snímek počtů produktů podle stavu a problému. Zpětně ho Google nedává, proto se ukládá
 *   jen při synchronizaci, která zasahuje do dneška. Produkty z vlastních zdrojů (feed_*, issue_*) a produkty,
 *   které Google našel na webu sám (found_*), se počítají zvlášť.
 * - Cena proti trhu jen u účtů, kterým ji Google dává.
 *
 * Scope https://www.googleapis.com/auth/content variantu jen pro čtení nemá, proto všechna volání jdou přes
 * allstat_gmc_request() s pevným seznamem čtecích adres. Registraci projektu Google Cloud v Merchant Center
 * (zápis do účtu) AllStat nedělá, jen pozná, že chybí.
 *
 * Kliknutí odsud se nesčítají se Search Console ani s GA4: stejnou návštěvu vidí všechny tři zdroje.
 */

const ALLSTAT_GMC_BASE = 'https://merchantapi.googleapis.com';
/** Google pluginy pro WooCommerce posílají produkt znovu asi 4 dny před vypršením: méně dní znamená, že odeslání selhává. */
const ALLSTAT_GMC_EXPIRING_DAYS = 3;
/** Pojistka proti nekonečnému stránkování, ne limit velikosti e-shopu (řádky se zpracovávají po stránkách). */
const ALLSTAT_GMC_MAX_PAGES = 2000;
/** Stav produktu v API => klíč denního snímku (s předponou feed_ nebo found_). */
const ALLSTAT_GMC_STATUSES = [
    'ELIGIBLE' => 'eligible',
    'ELIGIBLE_LIMITED' => 'limited',
    'PENDING' => 'pending',
    'NOT_ELIGIBLE_OR_DISAPPROVED' => 'disapproved',
];
const ALLSTAT_GMC_SEVERITIES = ['DISAPPROVED' => 'disapproved', 'DEMOTED' => 'demoted', 'PENDING' => 'pending'];
const ALLSTAT_GMC_METHODS = ['ORGANIC', 'ADS', 'AFFILIATE'];

final class AllstatGmcHttp extends RuntimeException {}

/** Smí AllStat tohle volání udělat? Jen čtecí metody Merchant API, které synchronizace a test potřebují. */
function allstat_gmc_call_allowed(string $method, string $path): bool
{
    $allowed = [
        'POST' => ['#^/reports/v1/accounts/\d+/reports:search$#D'],
        'GET' => [
            '#^/accounts/v1/accounts/\d+$#D',
            '#^/accounts/v1/accounts:getAccountForGcpRegistration$#D',
            '#^/products/v1/accounts/\d+/products$#D',
            '#^/datasources/v1/accounts/\d+/dataSources$#D',
        ],
    ];
    foreach ($allowed[$method] ?? [] as $pattern) {
        if (preg_match($pattern, $path)) {
            return true;
        }
    }

    return false;
}

/** Jediné místo, odkud se volá Merchant API. Volání mimo seznam odmítne dřív, než odejde ze serveru. */
function allstat_gmc_request(string $method, string $path, string $token, array $query = [], ?array $body = null): array
{
    if (!allstat_gmc_call_allowed($method, $path)) {
        throw new LogicException('Merchant API: volání ' . $method . ' ' . $path . ' není povolené, AllStat z Merchant Center jen čte.');
    }
    $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    if ($body !== null) {
        $headers['Content-Type'] = 'application/json';
    }
    $url = ALLSTAT_GMC_BASE . $path . ($query ? '?' . http_build_query($query) : '');
    $json = $body !== null ? (string) json_encode($body, JSON_UNESCAPED_UNICODE) : null;
    $resp = allstat_http_request($method, $url, $headers, $json, 60, false);
    if ((int) $resp['status'] === 0 || (int) $resp['status'] >= 500) {
        usleep(1500000);
        $resp = allstat_http_request($method, $url, $headers, $json, 60, false);
    }

    return $resp;
}

/** Je projekt Google Cloud, kterým se AllStat přihlašuje, zaregistrovaný v Merchant Center? null = nejde zjistit. */
function allstat_gmc_is_registered(string $token): ?bool
{
    $resp = allstat_gmc_request('GET', '/accounts/v1/accounts:getAccountForGcpRegistration', $token);
    $status = (int) $resp['status'];

    return match (true) {
        $status === 200 => preg_match('#^accounts/\d+$#', (string) ($resp['json']['name'] ?? '')) === 1,
        in_array($status, [400, 401, 404], true) => false,
        default => null,
    };
}

function allstat_gmc_error(array $resp, string $token): string
{
    $status = (int) ($resp['status'] ?? 0);
    $message = trim((string) ($resp['json']['error']['message'] ?? mb_substr((string) ($resp['body'] ?? ''), 0, 160)));
    $lower = strtolower($message . ' ' . json_encode($resp['json']['error']['details'] ?? null));

    if ($status === 0) {
        return 'Google Merchant Center: Google neodpověděl. ' . (string) ($resp['error'] ?? '');
    }
    if (str_contains($lower, 'has not been used') || str_contains($lower, 'service_disabled') || str_contains($lower, 'accessnotconfigured')) {
        return 'Google Merchant Center: v projektu Google Cloud není povolené „Merchant API“. Povol ho a zkus to znovu.';
    }
    if (str_contains($lower, 'invalid authentication credentials')) {
        return 'Google Merchant Center: přihlášení vypršelo, spusť OAuth znovu.';
    }
    if (str_contains($lower, 'insufficient authentication scopes')) {
        return 'Google Merchant Center: přihlášení nemá oprávnění k Merchant Center. Spusť OAuth znovu a přístup potvrď.';
    }
    if ($status === 429 || str_contains($lower, 'quota/')) {
        return 'Google Merchant Center: vyčerpaný limit volání Merchant API, zkus to později.';
    }
    if (in_array($status, [401, 403], true)) {
        if (allstat_gmc_is_registered($token) === false) {
            return 'Google Merchant Center: projekt Google Cloud není zaregistrovaný v Merchant Center (HTTP ' . $status . '). Registraci dělá jednou správce účtu, postup je v návodu u napojení.';
        }

        return 'Google Merchant Center: přihlášený Google účet nemá k účtu Merchant Center přístup, nebo mu chybí role „Přehled výkonu“ (HTTP ' . $status . '). Když role sedí, ověř registraci projektu podle návodu.' . ($message !== '' ? ' ' . $message : '');
    }
    if ($status === 404) {
        return 'Google Merchant Center: účet s tímto ID neexistuje nebo k němu přihlášený Google účet nemá přístup.';
    }

    return 'Merchant API HTTP ' . $status . ($message !== '' ? ': ' . $message : '');
}

/** „accounts/123“, „123-456“ i „123“ → „123“; jinak ''. */
function allstat_gmc_account_id(string $raw): string
{
    $id = preg_replace('#^accounts/|[\s-]#', '', trim($raw)) ?? '';

    return ctype_digit($id) ? $id : '';
}

function allstat_gmc_require_account(array $connection): string
{
    $id = allstat_gmc_account_id((string) ($connection['property_id'] ?? ''));
    if ($id === '') {
        throw new RuntimeException('Google Merchant Center: chybí Merchant Center ID (číslo vpravo nahoře v Merchant Center). Doplň ho do napojení.');
    }

    return $id;
}

/**
 * Všechny řádky dotazu MCQL z jednoho pohledu. Neúplný výsledek se nevrací, vyhodí výjimku. S $onRow se řádky
 * předávají po jednom a nedrží se v paměti (produkty velkého e-shopu by se do ní nevešly), vrací se [].
 */
function allstat_gmc_report(string $token, string $accountId, string $view, string $query, int $pageSize = 5000, ?callable $onRow = null): array
{
    $rows = [];
    $onRow ??= static function (array $row) use (&$rows): void { $rows[] = $row; };
    $pageToken = '';
    for ($page = 0; $page < ALLSTAT_GMC_MAX_PAGES; $page++) {
        $body = ['query' => $query, 'pageSize' => $pageSize] + ($pageToken !== '' ? ['pageToken' => $pageToken] : []);
        $resp = allstat_gmc_request('POST', '/reports/v1/accounts/' . $accountId . '/reports:search', $token, [], $body);
        if ((int) $resp['status'] !== 200 || !is_array($resp['json'] ?? null)) {
            throw new AllstatGmcHttp(allstat_gmc_error($resp, $token), (int) $resp['status']);
        }
        foreach ($resp['json']['results'] ?? [] as $result) {
            if (is_array($result[$view] ?? null)) {
                $onRow($result[$view]);
            }
        }
        $pageToken = (string) ($resp['json']['nextPageToken'] ?? '');
        if ($pageToken === '') {
            return $rows;
        }
    }
    throw new RuntimeException('Merchant API: výsledek má víc než ' . ALLSTAT_GMC_MAX_PAGES . ' stránek, data by byla neúplná.');
}

/** Datum z API ({year, month, day}) jako Y-m-d, jinak ''. */
function allstat_gmc_date(mixed $date): string
{
    if (!is_array($date) || !checkdate((int) ($date['month'] ?? 0), (int) ($date['day'] ?? 0), (int) ($date['year'] ?? 0))) {
        return '';
    }

    return sprintf('%04d-%02d-%02d', $date['year'], $date['month'], $date['day']);
}

/** @return array{0: float, 1: string}|null částka a měna; bez měny (řádek, který cenu nenese) null */
function allstat_gmc_price(mixed $price): ?array
{
    $currency = is_array($price) ? strtoupper((string) ($price['currencyCode'] ?? '')) : '';
    if (!preg_match('/^[A-Z]{3}$/', $currency) || !is_numeric($price['amountMicros'] ?? null)) {
        return null;
    }

    return [(float) $price['amountMicros'] / 1000000, $currency];
}

/**
 * Stáhne celou sestavu do dočasného úložiště (nad 8 MB na disk). Transakce se otevírá až potom, aby čekání na Google
 * nedrželo zámky v databázi.
 *
 * @return array{0: resource, 1: int} úložiště a počet řádků
 */
function allstat_gmc_spool(string $token, string $accountId, string $view, string $query, int $pageSize = 5000): array
{
    $file = fopen('php://temp/maxmemory:8388608', 'w+b');
    if ($file === false) {
        throw new RuntimeException('Merchant API: nejde otevřít dočasné úložiště.');
    }
    $count = 0;
    allstat_gmc_report($token, $accountId, $view, $query, $pageSize, static function (array $row) use ($file, &$count): void {
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($file, $line) !== strlen($line)) {
            throw new RuntimeException('Merchant API: nejde zapsat do dočasného úložiště.');
        }
        $count++;
    });

    return [$file, $count];
}

/** @param resource $file úložiště z allstat_gmc_spool(); $close = false ho nechá otevřené k dalšímu čtení */
function allstat_gmc_replay($file, callable $onRow, bool $close = true): void
{
    rewind($file);
    while (($line = fgets($file)) !== false) {
        $onRow(json_decode($line, true, 512, JSON_THROW_ON_ERROR));
    }
    if ($close) { fclose($file); }
}

/** Řádek srovnání cen: ID produktu, země, vlastní cena a cena trhu ve stejné měně. null = porovnat nejde. */
function allstat_gmc_benchmark(array $r): ?array
{
    $price = allstat_gmc_price($r['price'] ?? null);
    $benchmark = allstat_gmc_price($r['benchmarkPrice'] ?? null);
    $country = strtoupper((string) ($r['reportCountryCode'] ?? ''));
    if ($price === null || $benchmark === null || $price[1] !== $benchmark[1] || $benchmark[0] <= 0 || !preg_match('/^[A-Z]{2}$/D', $country)) {
        return null;
    }

    return ['id' => (string) ($r['id'] ?? ''), 'country' => $country, 'price' => $price[0], 'benchmark' => $benchmark[0], 'currency' => $price[1]];
}

function allstat_engine_google_merchant(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $accountId = allstat_gmc_require_account($connection);
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    try {
        // Mezi dotazy do databáze se čeká na Google; hosting s krátkým limitem by spojení mezitím zavřel.
        $pdo->exec('SET SESSION wait_timeout = 900');
    } catch (Throwable) {
    }
    try {
        $perf = allstat_gmc_sync_performance($pdo, $connection, $token, $accountId, $startDate, $endDate);
    } catch (AllstatGmcHttp $e) {
        // Starší měsíc, než jaký Google drží, nesmí zastavit „Stáhnout historii“ hned na prvním kroku.
        if ($e->getCode() !== 400 || $endDate >= (new DateTimeImmutable($today))->modify('-90 days')->format('Y-m-d')) {
            throw $e;
        }

        return ['rows' => 0, 'summary' => sprintf('%s → %s přeskočeno, Google data za období nevrátil (%s)', $startDate, $endDate, mb_substr($e->getMessage(), 0, 90))];
    }
    $summary = $perf['rows'] > 0
        ? sprintf('%d kliknutí, %d dní, %d řádků produktů%s', $perf['clicks'], $perf['days'], $perf['products'], $perf['note'])
        : 'žádná data výkonu';
    $rows = $perf['rows'];

    // Stav feedu platí pro teď, do minulých měsíců nepatří. Poslední krok „Stáhnout historii“ končí včerejškem.
    if ($endDate >= (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d')) {
        try {
            $feed = allstat_gmc_sync_feed($pdo, $connection, $token, $accountId, $today);
            $rows += $feed['products'];
            $summary .= sprintf('; feed %d produktů, %d neschválených%s', $feed['products'], $feed['disapproved'], $feed['note']);
        } catch (Throwable $e) {
            if ($perf['rows'] === 0) {
                throw $e;
            }
            $summary .= '; stav feedu se nestáhl: ' . mb_substr($e->getMessage(), 0, 110);
        }
    }

    return ['rows' => $rows, 'summary' => $summary . sprintf(' (%s → %s)', $startDate, $endDate)];
}

/**
 * Výkon po dnech. Google vrací jen dny a kombinace s nenulovým číslem, proto se den bez řádku doplní nulou,
 * ale jen mezi prvním a posledním dnem, kde data jsou: novější dny Google ještě nemusel dopočítat.
 *
 * Denní součty a výkon produktů se ukládají zvlášť: když se nestáhnou produkty, součty platí a poznámka to řekne.
 *
 * @return array{rows: int, clicks: int, days: int, products: int, note: string}
 */
function allstat_gmc_sync_performance(PDO $pdo, array $connection, string $token, string $accountId, string $startDate, string $endDate): array
{
    foreach ([$startDate, $endDate] as $d) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d)) {
            throw new InvalidArgumentException('Merchant API: neplatné datum období.');
        }
    }
    $where = " WHERE date BETWEEN '" . $startDate . "' AND '" . $endDate . "'";
    $metrics = 'clicks, impressions, conversions, conversion_value';
    $totals = allstat_gmc_report($token, $accountId, 'productPerformanceView', 'SELECT date, marketing_method, customer_country_code, ' . $metrics . ' FROM product_performance_view' . $where);
    // Zobrazení pod 20 Google v každém řádku vynuluje (v Merchant Center „<20“), kliknutí ne. Součet jemného rozpadu je
    // proto nižší než skutečnost: denní součet a způsob mají vlastní dotazy, země a produkty zobrazení neukazují.
    $byDay = allstat_gmc_report($token, $accountId, 'productPerformanceView', 'SELECT date, clicks, impressions FROM product_performance_view' . $where);
    $byMethod = allstat_gmc_report($token, $accountId, 'productPerformanceView', 'SELECT date, marketing_method, clicks, impressions FROM product_performance_view' . $where);
    $store = allstat_gmc_report($token, $accountId, 'nonProductPerformanceView', 'SELECT date, clicks, impressions FROM non_product_performance_view' . $where);

    $days = [];
    $split = [];
    $num = static fn (mixed $v): float => is_numeric($v) ? (float) $v : 0.0;
    $inRange = static fn (string $d): bool => $d >= $startDate && $d <= $endDate;
    $add = static function (string $date, string $key, float $value, string $dimension = '') use (&$days, &$split): void {
        if ($dimension === '') {
            $days[$date][$key] = ($days[$date][$key] ?? 0.0) + $value;
        } elseif ($value != 0.0) {
            $split[$date][$key][$dimension] = ($split[$date][$key][$dimension] ?? 0.0) + $value;
        }
    };
    foreach ($totals as $r) {
        $date = allstat_gmc_date($r['date'] ?? null);
        if (!$inRange($date)) { continue; }
        $method = (string) ($r['marketingMethod'] ?? '') ?: 'UNKNOWN';
        $country = strtoupper((string) ($r['customerCountryCode'] ?? '')) ?: 'ZZ';
        $clicks = $num($r['clicks'] ?? 0);
        $add($date, 'product_clicks', $clicks);
        $add($date, 'clicks', $clicks);
        $add($date, 'conversions', $num($r['conversions'] ?? 0));
        foreach (['method' => $method, 'country' => $country] as $suffix => $dimension) {
            $add($date, 'clicks_' . $suffix, $clicks, $dimension);
        }
        $price = allstat_gmc_price($r['conversionValue'] ?? null);
        if ($price !== null) {
            $add($date, 'conversion_value_currency', $price[0], $price[1]);
        }
    }
    foreach ($store as $r) {
        $date = allstat_gmc_date($r['date'] ?? null);
        if (!$inRange($date)) { continue; }
        $add($date, 'store_clicks', $num($r['clicks'] ?? 0));
        $add($date, 'clicks', $num($r['clicks'] ?? 0));
        $add($date, 'store_impressions', $num($r['impressions'] ?? 0));
    }

    if ($days === []) {
        // Prázdná odpověď nerozliší „nic se nestalo“ od „Google data za období nemá“: uložené dny se nemění.
        return ['rows' => 0, 'clicks' => 0, 'days' => 0, 'products' => 0, 'note' => ''];
    }

    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    // Když jedna ze sestav přijde prázdná, ačkoli za období už čísla máme, platí dál ta uložená.
    $keep = static function (array $keys) use ($pdo, $domainId, $connectionId, $startDate, $endDate, $add): bool {
        $rows = allstat_fetch_all($pdo, "SELECT metric_date, metric_key, metric_value FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND dimension = ''
            AND metric_date BETWEEN ? AND ? AND metric_value <> 0 AND metric_key IN (" . implode(', ', array_fill(0, count($keys), '?')) . ')', [$domainId, $connectionId, $startDate, $endDate, ...$keys]);
        foreach ($rows as $r) {
            $add((string) $r['metric_date'], (string) $r['metric_key'], (float) $r['metric_value']);
            if (in_array($r['metric_key'], ['product_clicks', 'store_clicks'], true)) { $add((string) $r['metric_date'], 'clicks', (float) $r['metric_value']); }
        }

        return $rows !== [];
    };
    $keepProducts = $totals === [] && $keep(['product_clicks', 'impressions', 'conversions']);
    foreach ($keepProducts ? [] : [[$byDay, 'impressions'], [$byMethod, 'impressions_method']] as [$rows, $key]) {
        foreach ($rows as $r) {
            $date = allstat_gmc_date($r['date'] ?? null);
            if (!$inRange($date)) { continue; }
            $add($date, $key, $num($r['impressions'] ?? 0), $key === 'impressions' ? '' : ((string) ($r['marketingMethod'] ?? '') ?: 'UNKNOWN'));
        }
    }
    if ($byDay === [] && !$keepProducts) { $keep(['impressions']); }
    if ($store === []) { $keep(['store_clicks', 'store_impressions']); }
    // U starých měsíců může Google držet jen konec období: dny před prvním vráceným dnem se nepřepisují nulou.
    $recent = $endDate >= (new DateTimeImmutable('today'))->modify('-90 days')->format('Y-m-d');
    $earlier = $recent ? allstat_fetch_one($pdo, "SELECT 1 AS x FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_key = 'clicks' AND dimension = '' AND metric_date < ? LIMIT 1", [$domainId, $connectionId, $startDate]) : null;
    $from = $earlier ? $startDate : min(array_keys($days));
    $to = max(array_keys($days));
    $written = 0;
    $dayCount = 0;
    $clicksTotal = 0.0;
    $pdo->beginTransaction();
    try {
        $splitKeys = $keepProducts ? [] : ['clicks_method', 'clicks_country', 'conversion_value_currency', ...($byMethod !== [] ? ['impressions_method'] : [])];
        $replaceDay = allstat_day_replacer($pdo, $domainId, $connectionId, $splitKeys, $from, $to);
        if ($split) {
            // Zobrazení podle země se už neukládají, Google v nich malé řádky skrývá a součet by byl neúplný.
            $pdo->prepare("DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_key = 'impressions_country' AND metric_date IN (" . implode(',', array_fill(0, count($split), '?')) . ')')
                ->execute([$domainId, $connectionId, ...array_map('strval', array_keys($split))]);
        }
        $stmt = allstat_pm_statement($pdo);
        for ($day = new DateTimeImmutable($from); ($date = $day->format('Y-m-d')) <= $to; $day = $day->modify('+1 day')) {
            $dayCount++;
            $clicksTotal += $days[$date]['clicks'] ?? 0.0;
            foreach (['clicks', 'product_clicks', 'store_clicks', 'impressions', 'store_impressions', 'conversions'] as $key) {
                allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $key, $days[$date][$key] ?? 0.0);
                $written++;
            }
            foreach ($split[$date] ?? [] as $key => $values) {
                foreach ($values as $dimension => $value) {
                    if ($splitKeys !== [] && !$replaceDay($date, (string) $key, (float) $value)) { continue; }
                    allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $key, $value, (string) $dimension);
                    $written++;
                }
            }
        }
        $replaceDay(null);
        allstat_gmc_rebuild_main_value($pdo, $domainId, $sourceId, $connectionId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    $note = '';
    $productRows = 0;
    try {
        $productRows = $keepProducts ? 0 : allstat_gmc_sync_product_days($pdo, $domainId, $connectionId, $token, $accountId, $from, $to);
    } catch (Throwable $e) {
        $note = '; výkon produktů se nestáhl: ' . mb_substr($e->getMessage(), 0, 90);
    }

    return ['rows' => $written + $productRows, 'clicks' => (int) $clicksTotal, 'days' => $dayCount, 'products' => $productRows, 'note' => $note];
}

/**
 * Výkon produktů po dnech. Řádky chodí seřazené podle dne, v paměti je vždy jen jeden den. Nové řádky nahradí
 * staré najednou; když se něco nestáhne, zůstanou ty původní.
 */
function allstat_gmc_sync_product_days(PDO $pdo, int $domainId, int $connectionId, string $token, string $accountId, string $from, string $to): int
{
    $num = static fn (mixed $v): float => is_numeric($v) ? (float) $v : 0.0;
    $written = 0;
    $current = '';
    $products = [];
    $deleted = 0;
    $done = [];
    $clear = static function (string $first, string $last) use ($pdo, $connectionId, &$deleted): void {
        $delete = $pdo->prepare('DELETE FROM gmc_product_daily WHERE connection_id = ? AND metric_date BETWEEN ? AND ?');
        $delete->execute([$connectionId, $first, $last]);
        $deleted += $delete->rowCount();
    };
    $stored = $pdo->prepare('SELECT SUM(clicks), SUM(impressions), SUM(conversions), SUM(ABS(conversion_value)) FROM gmc_product_daily WHERE connection_id = ? AND metric_date = ?');
    $flush = static function () use ($pdo, $domainId, $connectionId, $clear, $stored, &$done, &$products, &$current, &$written): void {
        $rows = [];
        foreach ($products as [$offer, $title, $method, $currency, $clicks, $impressions, $conversions, $value]) {
            if ($clicks + $impressions + $conversions + abs($value) <= 0) { continue; }
            $rows[] = [$domainId, $connectionId, $current, $offer, $title, $method, $currency, (int) $clicks, (int) $impressions, round($conversions, 2), round($value, 2)];
        }
        $products = [];
        // Ustálený den se nahradí, jen když nové řádky nepřijdou o celý sloupec, který uložené mají (chybějící hodnota
        // konverzí). Radši o pár prodejů starší den než smazaná čísla, souhrn po dnech se opravuje zvlášť.
        if ($rows && $current <= allstat_settled_day() && !isset($done[$current])) {
            $stored->execute([$connectionId, $current]);
            foreach ($stored->fetch(PDO::FETCH_NUM) as $i => $sum) {
                if ((float) $sum > 0 && array_sum(array_map('abs', array_column($rows, 7 + $i))) == 0) { return; }
            }
            $done[$current] = true;
            $clear($current, $current);
        }
        $written += count($rows);
        // Kdyby Google den rozdělil (řazení se nedodrží), druhá část se k první přičte.
        allstat_gmc_insert_rows($pdo, 'INSERT INTO gmc_product_daily (domain_id, connection_id, metric_date, offer_id, title, marketing_method, currency, clicks, impressions, conversions, conversion_value) VALUES ', $rows,
            ' ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks), impressions = impressions + VALUES(impressions), conversions = conversions + VALUES(conversions), conversion_value = conversion_value + VALUES(conversion_value)');
    };
    [$file] = allstat_gmc_spool($token, $accountId, 'productPerformanceView', 'SELECT date, marketing_method, offer_id, title, clicks, impressions, conversions, conversion_value FROM product_performance_view'
        . " WHERE date BETWEEN '" . $from . "' AND '" . $to . "' ORDER BY date");
    $pdo->beginTransaction();
    try {
        $clear(max($from, (new DateTimeImmutable(allstat_settled_day()))->modify('+1 day')->format('Y-m-d')), $to);
        allstat_gmc_replay($file, static function (array $r) use (&$products, &$current, $flush, $num, $from, $to): void {
                $date = allstat_gmc_date($r['date'] ?? null);
                $offer = mb_substr(trim((string) ($r['offerId'] ?? '')), 0, 100);
                if ($date < $from || $date > $to || $offer === '') { return; }
                if ($date !== $current) {
                    $flush();
                    $current = $date;
                }
                $method = mb_substr((string) ($r['marketingMethod'] ?? ''), 0, 20) ?: 'UNKNOWN';
                $price = allstat_gmc_price($r['conversionValue'] ?? null);
                // Hodnota konverzí chodí v samostatném řádku za každou měnu; řádek bez měny nese ostatní čísla.
                $currency = $price[1] ?? '';
                $key = $offer . "\0" . $method . "\0" . $currency;
                $row = $products[$key] ?? [$offer, '', $method, $currency, 0.0, 0.0, 0.0, 0.0];
                $row[1] = trim((string) ($r['title'] ?? '')) !== '' ? mb_substr(trim((string) $r['title']), 0, 255) : $row[1];
                $row[4] += $num($r['clicks'] ?? 0);
                $row[5] += $num($r['impressions'] ?? 0);
                $row[6] += $num($r['conversions'] ?? 0);
                $row[7] += $price[0] ?? 0.0;
                $products[$key] = $row;
            });
        $flush();
        if ($written === 0 && $deleted > 0) {
            throw new RuntimeException('Google vrátil prázdný seznam, zůstávají uložené řádky.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    return $written;
}

/** Vloží řádky po dávkách jedním příkazem. $head končí „VALUES “, $tail je případné ON DUPLICATE KEY. */
function allstat_gmc_insert_rows(PDO $pdo, string $head, array $rows, string $tail = ''): void
{
    foreach (array_chunk($rows, 500) as $chunk) {
        $one = '(' . implode(', ', array_fill(0, count($chunk[0]), '?')) . ')';
        $pdo->prepare($head . implode(', ', array_fill(0, count($chunk), $one)) . $tail)->execute(array_merge(...$chunk));
    }
}

/**
 * Hlavní měna účtu: ta, ve které přišla hodnota konverzí v nejvíc dnech. Částky v různých měnách se nesčítají,
 * dlaždice a graf ukazují hlavní měnu, ostatní jsou v rozpadu. '' = zatím žádná hodnota konverzí.
 */
function allstat_gmc_main_currency(PDO $pdo, int $connectionId): string
{
    try {
        $row = allstat_fetch_one($pdo, "SELECT dimension FROM provider_metrics_daily WHERE connection_id = ? AND metric_key = 'conversion_value_currency' AND dimension <> ''
            GROUP BY dimension ORDER BY COUNT(*) DESC, dimension ASC LIMIT 1", [$connectionId]);
    } catch (Throwable) {
        return '';
    }

    return (string) ($row['dimension'] ?? '');
}

/** conversion_value bez dimenze = hodnota v hlavní měně. Počítá se celá znovu, hlavní měna se s přibývajícími daty může změnit. */
function allstat_gmc_rebuild_main_value(PDO $pdo, int $domainId, int $sourceId, int $connectionId): void
{
    $pdo->prepare("DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_key = 'conversion_value' AND dimension = ''")->execute([$domainId, $connectionId]);
    $currency = allstat_gmc_main_currency($pdo, $connectionId);
    if ($currency === '') {
        return;
    }
    $rows = allstat_fetch_all($pdo, "SELECT c.metric_date, COALESCE(v.metric_value, 0) AS metric_value
        FROM provider_metrics_daily c
        LEFT JOIN provider_metrics_daily v ON v.domain_id = c.domain_id AND v.connection_id = c.connection_id AND v.metric_date = c.metric_date
            AND v.metric_key = 'conversion_value_currency' AND v.dimension = ?
        WHERE c.domain_id = ? AND c.connection_id = ? AND c.metric_key = 'clicks' AND c.dimension = ''", [$currency, $domainId, $connectionId]);
    $stmt = allstat_pm_statement($pdo);
    foreach ($rows as $r) {
        // Přímo, ne přes allstat_pm_put: přepočet z uložených řádků není číslo od zdroje (lib/sync-guard.php).
        $stmt->execute([$domainId, $sourceId, $connectionId, (string) $r['metric_date'], 'conversion_value', '', (float) $r['metric_value']]);
    }
}

/** Klíč produktu stejný pro sestavu i seznam produktů: jazyk~trh~ID produktu. */
function allstat_gmc_product_key(string $language, string $feedLabel, string $offerId): string
{
    return mb_substr(strtolower($language) . '~' . strtoupper($feedLabel) . '~' . $offerId, 0, 190);
}

/**
 * Odkud produkty jsou: [klíč produktu => 'own' | 'found' | ''] (found = Google je našel na webu sám, zdroj AUTOFEED, '' = neznámý zdroj).
 * Sestava product_view to neříká, proto se čte seznam produktů a zdrojů dat. Ze stejného seznamu se do $texts uloží
 * popisy problémů od Googlu (sestava dává jen kód): [kód|pole => název, popis, odkaz].
 */
function allstat_gmc_source_kinds(string $token, string $accountId, ?array &$texts = null): array
{
    $texts = [];
    $list = static function (string $path, string $field, string $fields, int $pageSize, callable $onItem) use ($token): void {
        $pageToken = '';
        for ($page = 0; $page < ALLSTAT_GMC_MAX_PAGES; $page++) {
            $query = ['pageSize' => $pageSize, 'fields' => $fields . ',nextPageToken'] + ($pageToken !== '' ? ['pageToken' => $pageToken] : []);
            $resp = allstat_gmc_request('GET', $path, $token, $query);
            if ((int) $resp['status'] !== 200 || !is_array($resp['json'] ?? null)) {
                throw new AllstatGmcHttp(allstat_gmc_error($resp, $token), (int) $resp['status']);
            }
            foreach ($resp['json'][$field] ?? [] as $item) {
                $onItem($item);
            }
            $pageToken = (string) ($resp['json']['nextPageToken'] ?? '');
            if ($pageToken === '') {
                return;
            }
        }
        throw new RuntimeException('Merchant API: seznam ' . $field . ' je příliš dlouhý.');
    };

    $inputs = [];
    $list('/datasources/v1/accounts/' . $accountId . '/dataSources', 'dataSources', 'dataSources(name,input)', 100, static function (array $source) use (&$inputs): void {
        $inputs[(string) ($source['name'] ?? '')] = (string) ($source['input'] ?? '');
    });
    $kinds = [];
    $list('/products/v1/accounts/' . $accountId . '/products', 'products', 'products(offerId,contentLanguage,feedLabel,dataSource,productStatus/itemLevelIssues(code,attribute,description,detail,documentation))', 1000, static function (array $product) use (&$kinds, &$texts, $inputs): void {
        foreach ($product['productStatus']['itemLevelIssues'] ?? [] as $issue) {
            $code = trim((string) ($issue['code'] ?? ''));
            $textKey = allstat_gmc_issue_text_key($code, (string) ($issue['attribute'] ?? ''));
            if ($code !== '' && !isset($texts[$textKey])) { $texts[$textKey] = allstat_gmc_issue_text($issue); }
        }
        $key = allstat_gmc_product_key((string) ($product['contentLanguage'] ?? ''), (string) ($product['feedLabel'] ?? ''), (string) ($product['offerId'] ?? ''));
        $input = $inputs[(string) ($product['dataSource'] ?? '')] ?? '';
        if ($input === '') {
            $kinds[$key] ??= ''; // v seznamu je, jen nejde poznat zdroj: za nalezený Googlem se nepovažuje
            return;
        }
        // Stejný produkt z vlastního zdroje i nalezený Googlem patří k vlastním.
        if (($kinds[$key] ?? '') !== 'own') {
            $kinds[$key] = $input === 'AUTOFEED' ? 'found' : 'own';
        }
    });

    return $kinds;
}

/** Problémy produktu: [['code', 'attribute', 'severity', 'resolution', 'countries']], stejný problém jen jednou. */
function allstat_gmc_issues(mixed $raw): array
{
    $rank = ['pending' => 1, 'demoted' => 2, 'disapproved' => 3];
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $issue) {
        $code = trim((string) ($issue['type']['code'] ?? ''));
        $severity = ALLSTAT_GMC_SEVERITIES[(string) ($issue['severity']['aggregatedSeverity'] ?? '')] ?? '';
        if ($code === '' || $severity === '') { continue; }
        $attribute = preg_replace('/^n:/', '', (string) ($issue['type']['canonicalAttribute'] ?? '')) ?? '';
        $countries = [];
        foreach ($issue['severity']['severityPerReportingContext'] ?? [] as $context) {
            array_push($countries, ...array_map('strval', $context['disapprovedCountries'] ?? []), ...array_map('strval', $context['demotedCountries'] ?? []));
        }
        $key = allstat_gmc_issue_key($code, $attribute);
        if (isset($out[$key]) && $rank[$out[$key]['severity']] >= $rank[$severity]) { continue; }
        $out[$key] = [
            'code' => mb_substr($code, 0, 80),
            'attribute' => mb_substr($attribute, 0, 38),
            'severity' => $severity,
            'resolution' => (string) ($issue['resolution'] ?? ''),
            'countries' => array_slice(array_values(array_unique($countries)), 0, 20),
        ];
    }

    return array_slice($out, 0, 30, true);
}

/** Země podle štítku feedu (obvykle „CZ“), null = štítek zemi neurčuje. */
function allstat_gmc_label_country(string $label): ?string
{
    $label = strtoupper(trim($label));

    return preg_match('/^[A-Z]{2}$/D', $label) && $label !== 'EU' ? ($label === 'UK' ? 'GB' : $label) : null;
}

function allstat_gmc_issue_key(string $code, string $attribute): string
{
    return mb_substr($code, 0, 80) . ($attribute !== '' ? '|' . mb_substr($attribute, 0, 38) : '');
}

/** Čitelný název problému z kódu Googlu („missing_shipping|shipping“ → „missing shipping (shipping)“). Google překlad přes API sestav nedává. */
function allstat_gmc_issue_label(string $key): string
{
    [$code, $attribute] = array_pad(explode('|', $key, 2), 2, '');
    $code = str_replace('_', ' ', $code);

    return $code . ($attribute !== '' ? ' (' . str_replace('_', ' ', $attribute) . ')' : '');
}

/**
 * Vysvětlení problému: co je špatně, proč a jak to opravit, s nápovědou Googlu. Platí pro jakýkoli e-shop a feed.
 * Časté kódy mají vlastní text v jazyce rozhraní, ostatní popis od Googlu (anglicky, allstat_gmc_issue_texts()).
 *
 * @param array<string, array{title: string, detail: string, url: string}> $texts
 * @return array{title: string, why: string, fix: string, url: string}
 */
function allstat_gmc_issue_guide(string $key, array $texts = []): array
{
    [$code, $attribute] = array_pad(explode('|', $key, 2), 2, '');
    // Stejný kód může mít víc polí („chybí barva“, „chybí velikost“): bez shody pole platí popis, jen když je pro kód jediný.
    $sameCode = array_filter($texts, static fn (string $k): bool => str_starts_with($k, $code . '|'), ARRAY_FILTER_USE_KEY);
    $google = $texts[allstat_gmc_issue_text_key($code, $attribute)] ?? (count($sameCode) === 1 ? reset($sameCode) : ['title' => '', 'detail' => '', 'url' => '']);
    $help = 'https://support.google.com/merchants/answer/';

    return match ($code) {
        'missing_shipping_mismatch_of_shipping_method_and_offer_currency' => [
            'title' => t('Doprava je v jiné měně než cena produktu'),
            'why' => t('Google chce cenu dopravy ve stejné měně, jakou má cena produktu. Pro tyto země je doprava jen v jiné měně.'),
            'fix' => t('Přidej pro tyto země dopravu v měně produktu, v Merchant Center nebo ve feedu.'),
            'url' => $help . '12157544',
        ],
        'missing_shipping_no_shipping_service_defined_for_country' => [
            'title' => t('Pro některé země není nastavená doprava'),
            'why' => t('Produkt se má zobrazovat i v zemích, pro které žádná doprava není.'),
            'fix' => t('Posíláš tam? Přidej pro ně dopravu v Merchant Center nebo ve feedu. Neposíláš? Odeber je ze zemí, kde se produkty mají zobrazovat.'),
            'url' => $help . '12157544',
        ],
        'missing_shipping_weight' => [
            'title' => t('Chybí hmotnost produktu'),
            'why' => t('Doprava se počítá podle hmotnosti a Google ji u produktu nemá.'),
            'fix' => t('Doplň produktu hmotnost v e-shopu. U produktů z feedu zkontroluj, že se posílá do Merchant Center.'),
            'url' => $help . '12468179',
        ],
        'missing_potentially_required_attribute' => [
            'title' => t('Možná chybí povinný údaj: {attribute}', ['attribute' => str_replace('_', ' ', $attribute)]),
            'why' => t('Google může u tohoto zboží údaj v některých zemích vyžadovat.'),
            'fix' => t('Doplň údaj u produktu v e-shopu nebo ve feedu.'),
            'url' => $google['url'],
        ],
        'image_too_small_for_high_resolution' => [
            'title' => t('Obrázek je moc malý'),
            'why' => t('Google chce obrázek aspoň 500 × 500 px.'),
            'fix' => t('Nahraj k produktu větší obrázek.'),
            'url' => $help . '12159030',
        ],
        'low_image_quality' => [
            'title' => t('Nekvalitní obrázek'),
            'why' => t('Některý z obrázků produktu má podle Googlu nízkou kvalitu.'),
            'fix' => t('Nahraj k produktu kvalitnější obrázek.'),
            'url' => $help . '15068449',
        ],
        default => [
            'title' => $google['title'] !== '' ? $google['title'] : ucfirst(allstat_gmc_issue_label($key)),
            'why' => $google['detail'] !== '' ? $google['detail'] : t('Google k tomuto problému vysvětlení neposlal.'),
            'fix' => $google['url'] !== '' ? t('Postup je v nápovědě Googlu a v Merchant Center v detailu produktu.') : ($attribute !== ''
                ? t('Zkontroluj u produktu pole {attribute}. Přesný popis je v Merchant Center v detailu produktu.', ['attribute' => str_replace('_', ' ', $attribute)])
                : t('Přesný popis a postup je v Merchant Center v detailu produktu.')),
            'url' => $google['url'],
        ],
    };
}

/**
 * Popisy problémů, které poslal Google při poslední synchronizaci: [kód|pole => název, popis a odkaz na nápovědu].
 *
 * @return array<string, array{title: string, detail: string, url: string}>
 */
function allstat_gmc_issue_texts(PDO $pdo, int $connectionId): array
{
    try {
        $row = allstat_fetch_one($pdo, 'SELECT setting_value FROM allstat_settings WHERE setting_key = ?', ['gmc.issue_texts.' . $connectionId]);
    } catch (Throwable) {
        return [];
    }
    $texts = json_decode((string) ($row['setting_value'] ?? ''), true);

    return is_array($texts) ? $texts : [];
}

/** Klíč popisu. Pole píše Google někde „shipping_weight“, jinde „shipping weight“. */
function allstat_gmc_issue_text_key(string $code, string $attribute): string
{
    return mb_substr($code, 0, 80) . '|' . mb_substr(str_replace('_', ' ', mb_strtolower(preg_replace('/^n:/', '', $attribute) ?? '')), 0, 38);
}

/** Popis jednoho problému ze seznamu produktů. Odkaz jen na nápovědu Googlu, jiný se zahodí. @return array{title: string, detail: string, url: string} */
function allstat_gmc_issue_text(array $issue): array
{
    $url = (string) ($issue['documentation'] ?? '');

    return [
        'title' => mb_substr(trim((string) ($issue['description'] ?? '')), 0, 150),
        'detail' => mb_substr(trim((string) ($issue['detail'] ?? '')), 0, 400),
        'url' => preg_match('#^https://support\.google\.com/[A-Za-z0-9/_-]{1,150}$#D', $url) ? $url : '',
    ];
}

/** Uloží popisy k napojení. Sloupec pojme 64 kB, proto se přebytečné vynechají. */
function allstat_gmc_store_issue_texts(PDO $pdo, int $connectionId, array $texts): void
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    while ($texts && strlen((string) json_encode($texts, $flags)) > 60000) { array_pop($texts); }
    if ($texts) {
        $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute(['gmc.issue_texts.' . $connectionId, (string) json_encode($texts, $flags)]);
    }
}

/** Přičte produkt k souhrnu problémů: jazyky, měny a země (kód => počet produktů) a prvních 10 produktů. */
function allstat_gmc_add_issue_detail(array &$out, array $product, array $issues): void
{
    foreach ($issues as $i) {
        $key = allstat_gmc_issue_key((string) $i['code'], (string) $i['attribute']);
        $out[$key] ??= ['count' => 0, 'languages' => [], 'currencies' => [], 'countries' => [], 'products' => []];
        $out[$key]['count']++;
        foreach (['languages' => [$product['language']], 'currencies' => [$product['currency']], 'countries' => $i['countries'] ?? []] as $group => $values) {
            foreach ($values as $value) {
                if ((string) $value !== '') { $out[$key][$group][(string) $value] = ($out[$key][$group][(string) $value] ?? 0) + 1; }
            }
        }
        if (count($out[$key]['products']) < 10) {
            $out[$key]['products'][] = ['title' => (string) $product['title'] !== '' ? (string) $product['title'] : (string) $product['offer_id'], 'offer_id' => (string) $product['offer_id'], 'language' => (string) $product['language']];
        }
    }
}

/** Uloží souhrn problémů ze synchronizace, aby ho stránka nepočítala. Sloupec pojme 64 kB: ubírají se příklady, pak nejméně časté problémy. */
function allstat_gmc_store_issue_details(PDO $pdo, int $connectionId, string $date, array $details): void
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    foreach ($details as &$group) {
        uasort($group, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        foreach ($group as &$detail) { arsort($detail['languages']); arsort($detail['currencies']); arsort($detail['countries']); }
        unset($detail);
    }
    unset($group);
    $json = static fn (array $data): string => (string) json_encode(['date' => $date] + $data, $flags);
    // Příklady u nalezených produktů se ubírají dřív než u vlastních.
    foreach ([['found', 5], ['found', 2], ['own', 5], ['found', 1], ['own', 2], ['found', 0], ['own', 1], ['own', 0]] as [$name, $max]) {
        if (strlen($json($details)) <= 60000) { break; }
        foreach ($details[$name] as &$detail) { $detail['products'] = array_slice($detail['products'], 0, $max); }
        unset($detail);
    }
    while (($details['own'] || $details['found']) && strlen($json($details)) > 60000) { array_pop($details[count($details['own']) >= count($details['found']) ? 'own' : 'found']); }
    $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute(['gmc.issue_details.' . $connectionId, $json($details)]);
}

/**
 * Koho se problémy týkají: vlastní a nalezené produkty, [klíč problému => jazyky, měny, země a první produkty].
 * Souhrn připraví synchronizace. Platí jen ke dni $date, ke staršímu snímku se nic neukáže. Než po aktualizaci
 * proběhne první synchronizace, spočítá se z nejvýš 1000 produktů.
 *
 * @return array{own: array<string, array>, found: array<string, array>}
 */
function allstat_get_gmc_issue_details(PDO $pdo, int $connectionId, string $date): array
{
    $out = ['own' => [], 'found' => []];
    try {
        $row = allstat_fetch_one($pdo, 'SELECT setting_value FROM allstat_settings WHERE setting_key = ?', ['gmc.issue_details.' . $connectionId]);
        $stored = json_decode((string) ($row['setting_value'] ?? ''), true);
        if (is_array($stored)) {
            return ($stored['date'] ?? '') === $date ? ['own' => (array) ($stored['own'] ?? []), 'found' => (array) ($stored['found'] ?? [])] : $out;
        }
        foreach (['own' => '<>', 'found' => '='] as $group => $operator) {
            foreach (allstat_fetch_all($pdo, "SELECT offer_id, title, language, currency, issues_json FROM gmc_products WHERE connection_id = ? AND source_kind $operator 'found'
                AND issues_json IS NOT NULL AND checked_on = ? LIMIT 1000", [$connectionId, $date]) as $r) {
                allstat_gmc_add_issue_detail($out[$group], $r, json_decode((string) $r['issues_json'], true) ?: []);
            }
        }
    } catch (Throwable) {
        return ['own' => [], 'found' => []];
    }

    return $out;
}

/** Produkty, které Google našel sám, s vysvětlením problémů jako XLSX. @return array{0: resource, 1: int, 2: int} soubor, velikost, počet produktů */
function allstat_gmc_export_found(PDO $pdo, int $connectionId): array
{
    require_once __DIR__ . '/xlsx.php';
    $texts = allstat_gmc_issue_texts($pdo, $connectionId);
    $rows = static function () use ($pdo, $connectionId, $texts): Generator {
        $statement = $pdo->prepare("SELECT title, offer_id, language, feed_label, price, currency, status, issues_json, checked_on FROM gmc_products
            WHERE connection_id = ? AND source_kind = 'found' ORDER BY FIELD(status, 'disapproved', 'pending', 'limited', 'eligible'), title ASC, product_key ASC");
        $statement->execute([$connectionId]);
        while (($r = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $issues = json_decode((string) ($r['issues_json'] ?? ''), true) ?: [];
            $guides = array_map(static fn (array $i): array => allstat_gmc_issue_guide(allstat_gmc_issue_key((string) $i['code'], (string) $i['attribute']), $texts), $issues);
            yield [
                (string) $r['title'] !== '' ? $r['title'] : $r['offer_id'], $r['offer_id'], $r['language'], $r['feed_label'], $r['price'] !== null ? (float) $r['price'] : null, $r['currency'],
                allstat_gmc_status_label((string) $r['status']), implode('; ', array_column($guides, 'title')), implode(' ', array_unique(array_column($guides, 'fix'))),
                implode(' ', array_unique(array_merge(...array_map(static fn (array $i): array => $i['countries'] ?? [], array_values($issues))))), implode(' ', array_unique(array_filter(array_column($guides, 'url')))), $r['checked_on'],
            ];
        }
    };
    [$file, $size, $counts] = allstat_xlsx_build([['name' => t('Našel Google sám'), 'columns' => [
        ['label' => t('Produkt'), 'width' => 55, 'type' => 'text'],
        ['label' => t('ID produktu'), 'width' => 24, 'type' => 'text'],
        ['label' => t('Jazyk'), 'width' => 8, 'type' => 'text'],
        ['label' => t('Trh'), 'width' => 8, 'type' => 'text'],
        ['label' => t('Cena'), 'width' => 12, 'type' => 'money'],
        ['label' => t('Měna'), 'width' => 8, 'type' => 'text'],
        ['label' => t('Stav'), 'width' => 16, 'type' => 'text'],
        ['label' => t('Problém'), 'width' => 70, 'type' => 'text'],
        ['label' => t('Jak to opravit'), 'width' => 90, 'type' => 'text'],
        ['label' => t('Země s problémem'), 'width' => 40, 'type' => 'text'],
        ['label' => t('Nápověda Googlu'), 'width' => 52, 'type' => 'text'],
        ['label' => t('Stav ke dni'), 'width' => 12, 'type' => 'date'],
    ], 'rows' => $rows()]]);

    return [$file, $size, $counts[0]];
}

/**
 * Stav feedu: přepíše gmc_products a uloží denní snímek počtů. Když sestava nedojde celá nebo přijde prázdná,
 * ačkoli produkty dřív byly, nezmění se nic.
 *
 * @return array{products: int, disapproved: int, note: string}
 */
function allstat_gmc_sync_feed(PDO $pdo, array $connection, string $token, string $accountId, string $today): array
{
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $note = '';

    $sourceKnown = true;
    try {
        $kinds = allstat_gmc_source_kinds($token, $accountId, $issueTexts);
    } catch (Throwable $e) {
        $issueTexts = [];
        $sourceKnown = false;
        $note .= '; zdroj produktů nezjištěn (' . mb_substr($e->getMessage(), 0, 70) . ')';
        $kinds = [];
        foreach (allstat_fetch_all($pdo, "SELECT product_key, source_kind FROM gmc_products WHERE connection_id = ? AND source_kind <> ''", [$connectionId]) as $r) {
            $kinds[(string) $r['product_key']] = (string) $r['source_kind'];
        }
    }
    // Ceny trhu za všechny země jdou do dočasného úložiště: v paměti se drží jen ta z domácí země produktu.
    $benchmarks = [];
    $priceFile = null;
    try {
        [$priceFile] = allstat_gmc_spool($token, $accountId, 'priceCompetitivenessProductView', 'SELECT id, report_country_code, price, benchmark_price FROM price_competitiveness_product_view');
        allstat_gmc_replay($priceFile, static function (array $r) use (&$benchmarks): void {
            $row = allstat_gmc_benchmark($r);
            if ($row === null) { return; }
            $own = allstat_gmc_label_country(explode('~', $row['id'])[1] ?? '');
            if ($own === null || $own === $row['country']) { $benchmarks[$row['id']][$row['country']] ??= [$row['benchmark'], $row['currency']]; }
        }, false);
    } catch (Throwable $e) {
        // Ceny proti trhu Google dává jen některým účtům; bez nich (i z neúplné odpovědi) se sekce neukáže.
        if (allstat_fetch_one($pdo, 'SELECT 1 AS x FROM gmc_products WHERE connection_id = ? AND benchmark_price > 0 LIMIT 1', [$connectionId])) {
            $note .= '; ceny trhu se nestáhly: ' . mb_substr($e->getMessage(), 0, 70);
        }
        $benchmarks = [];
        $priceFile = null;
    }

    // Google vrací cenu trhu zvlášť za každou zemi. Platí jen ta ze země, pro kterou je produkt ve feedu; když štítek feedu
    // není kód země, země s nejvíc porovnatelnými produkty. Bez ceny z té země se produkt neporovnává.
    $byCountry = array_count_values(array_merge([], ...array_map('array_keys', array_values($benchmarks))));
    ksort($byCountry);
    arsort($byCountry);
    $mainCountry = (string) (array_key_first($byCountry) ?? '');

    // Produkt, který v seznamu produktů ještě není a jeho jazyk a štítek tam má nanejvýš nalezené, našel Google sám.
    $ownFeeds = [];
    foreach ($kinds as $kindKey => $kind) {
        if ($kind !== 'found') { $ownFeeds[implode('~', array_slice(explode('~', (string) $kindKey, 3), 0, 2))] = true; }
    }

    $counts = [];
    $issueCounts = [];
    $issueDetails = ['own' => [], 'found' => []];
    foreach (['feed_', 'found_'] as $prefix) {
        $counts[$prefix . 'total'] = 0;
        foreach (ALLSTAT_GMC_STATUSES as $status) { $counts[$prefix . $status] = 0; }
    }
    $counts['feed_expiring'] = 0;
    $expiringUntil = (new DateTimeImmutable($today))->modify('+' . ALLSTAT_GMC_EXPIRING_DAYS . ' days')->format('Y-m-d');
    $seen = [];
    $buffer = [];
    $flush = static function () use ($pdo, &$buffer): void {
        allstat_gmc_insert_rows($pdo, 'INSERT INTO gmc_products (domain_id, connection_id, product_key, offer_id, language, feed_label, title, status, source_kind, issues_json, availability, expires_on, price, currency, benchmark_price, benchmark_country, checked_on) VALUES ', $buffer);
        $buffer = [];
    };
    $onProduct = static function (array $r) use (&$seen, &$buffer, &$counts, &$issueCounts, &$issueDetails, $flush, $kinds, $ownFeeds, $benchmarks, $mainCountry, $expiringUntil, $domainId, $connectionId, $today): void {
        $offer = mb_substr(trim((string) ($r['offerId'] ?? '')), 0, 100);
        if ($offer === '') { return; }
        $key = allstat_gmc_product_key((string) ($r['languageCode'] ?? ''), (string) ($r['feedLabel'] ?? ''), $offer);
        $status = ALLSTAT_GMC_STATUSES[(string) ($r['aggregatedReportingContextStatus'] ?? '')] ?? 'pending';
        $kind = $kinds[$key] ?? ($ownFeeds && !isset($ownFeeds[implode('~', array_slice(explode('~', $key, 3), 0, 2))]) ? 'found' : '');
        $issues = allstat_gmc_issues($r['itemIssues'] ?? null);
        $expires = allstat_gmc_date($r['expirationDate'] ?? null);
        $price = allstat_gmc_price($r['price'] ?? null);
        $country = allstat_gmc_label_country((string) ($r['feedLabel'] ?? '')) ?? $mainCountry;
        $benchmark = $benchmarks[(string) ($r['id'] ?? '')][$country] ?? null;
        if ($price === null || ($benchmark[1] ?? '') !== $price[1]) { $benchmark = null; }
        if (isset($seen[$key])) { return; }
        $seen[$key] = $kind === 'found' ? '' : $country; // domácí země vlastního produktu
        $buffer[] = [$domainId, $connectionId, $key, $offer, mb_substr(strtolower((string) ($r['languageCode'] ?? '')), 0, 10), mb_substr(strtoupper((string) ($r['feedLabel'] ?? '')), 0, 20),
            mb_substr(trim((string) ($r['title'] ?? '')), 0, 255), $status, $kind, $issues ? (string) json_encode(array_values($issues), JSON_UNESCAPED_UNICODE) : null,
            mb_substr(strtoupper((string) ($r['availability'] ?? '')), 0, 30), $expires !== '' ? $expires : null, $price[0] ?? null, $price[1] ?? null, $benchmark[0] ?? null, $benchmark !== null ? $country : null, $today];
        if (count($buffer) >= 500) { $flush(); }

        allstat_gmc_add_issue_detail($issueDetails[$kind === 'found' ? 'found' : 'own'], ['title' => mb_substr(trim((string) ($r['title'] ?? '')), 0, 255), 'offer_id' => $offer, 'language' => mb_substr(strtolower((string) ($r['languageCode'] ?? '')), 0, 10), 'currency' => $price[1] ?? ''], $issues);
        $prefix = $kind === 'found' ? 'found_' : 'feed_';
        $counts[$prefix . 'total']++;
        $counts[$prefix . $status]++;
        if ($prefix === 'feed_' && $expires !== '' && $expires <= $expiringUntil) { $counts['feed_expiring']++; }
        foreach ($issues as $issueKey => $issue) {
            $metric = ($prefix === 'found_' ? 'found_' : '') . 'issue_' . $issue['severity'];
            $issueCounts[$metric][$issueKey] = ($issueCounts[$metric][$issueKey] ?? 0) + 1;
        }
    };
    $counts['feed_source_known'] = $sourceKnown ? 1 : 0;

    [$file] = allstat_gmc_spool($token, $accountId, 'productView', 'SELECT id, offer_id, feed_label, language_code, title, price, availability, expiration_date, aggregated_reporting_context_status, item_issues FROM product_view', 2000);
    $pdo->beginTransaction();
    try {
        $delete = $pdo->prepare('DELETE FROM gmc_products WHERE connection_id = ?');
        $delete->execute([$connectionId]);
        $hadProducts = $delete->rowCount() > 0;
        allstat_gmc_replay($file, $onProduct);
        $flush();
        if ($seen === [] && $hadProducts) {
            throw new RuntimeException('Google vrátil prázdný seznam produktů, zůstává poslední známý stav.');
        }
        allstat_gmc_store_prices($pdo, $domainId, $connectionId, $priceFile, $seen);
        $pdo->prepare("DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ?
            AND (metric_key LIKE 'feed\\_%' OR metric_key LIKE 'found\\_%' OR metric_key LIKE 'issue\\_%')")->execute([$domainId, $connectionId, $today]);
        $stmt = allstat_pm_statement($pdo);
        foreach ($counts as $key => $value) {
            allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $today, $key, (float) $value);
        }
        foreach ($issueCounts as $metric => $byIssue) {
            foreach ($byIssue as $issueKey => $value) {
                allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $today, $metric, (float) $value, (string) $issueKey);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    // Vysvětlivky k problémům jsou doplněk: když se neuloží, stav feedu platí dál.
    try {
        allstat_gmc_store_issue_texts($pdo, $connectionId, $issueTexts);
        allstat_gmc_store_issue_details($pdo, $connectionId, $today, $issueDetails);
    } catch (Throwable $e) {
        $note .= '; vysvětlení problémů se neuložila: ' . mb_substr($e->getMessage(), 0, 70);
    }

    return ['products' => $counts['feed_total'], 'disapproved' => $counts['feed_disapproved'], 'note' => ($counts['found_total'] > 0 ? sprintf(', %d našel Google', $counts['found_total']) : '') . $note];
}

/**
 * Ceny trhu vlastních produktů v dalších zemích, než je domácí země jejich feedu (gmc_product_prices). Volá se uvnitř
 * transakce, která přepisuje produkty.
 *
 * @param resource|null $file srovnání cen z allstat_gmc_spool(), null = Google ho nedal
 * @param array<string, string> $home klíč produktu => domácí země, '' = produkt našel Google sám
 */
function allstat_gmc_store_prices(PDO $pdo, int $domainId, int $connectionId, $file, array $home): void
{
    // Cron po nahrání nové verze může běžet dřív než migrace, kterou spouští až první otevřená stránka.
    if (!allstat_table_exists($pdo, 'gmc_product_prices')) {
        return;
    }
    $pdo->prepare('DELETE FROM gmc_product_prices WHERE connection_id = ?')->execute([$connectionId]);
    if ($file === null) {
        return;
    }
    $buffer = [];
    $flush = static function () use ($pdo, &$buffer): void {
        allstat_gmc_insert_rows($pdo, 'INSERT IGNORE INTO gmc_product_prices (connection_id, country, product_key, domain_id, price, benchmark_price, currency) VALUES ', $buffer);
        $buffer = [];
    };
    allstat_gmc_replay($file, static function (array $r) use (&$buffer, $flush, $home, $domainId, $connectionId): void {
        $row = allstat_gmc_benchmark($r);
        $parts = explode('~', $row['id'] ?? '', 3);
        if ($row === null || count($parts) !== 3 || $row['price'] <= 0) { return; }
        $key = allstat_gmc_product_key($parts[0], $parts[1], mb_substr(trim($parts[2]), 0, 100));
        if (in_array($home[$key] ?? '', ['', $row['country']], true)) { return; }
        $buffer[] = [$connectionId, $row['country'], $key, $domainId, $row['price'], $row['benchmark'], $row['currency']];
        if (count($buffer) >= 500) { $flush(); }
    });
    $flush();
}

/** Test napojení: účet existuje, projekt je zaregistrovaný a sestavy jdou číst. */
function allstat_gmc_test(array $connection, string $token): array
{
    try {
        $accountId = allstat_gmc_require_account($connection);
        $resp = allstat_gmc_request('GET', '/accounts/v1/accounts/' . $accountId, $token);
        if ((int) $resp['status'] !== 200) {
            throw new RuntimeException(allstat_gmc_error($resp, $token));
        }
        $day = (new DateTimeImmutable('-3 days'))->format('Y-m-d');
        allstat_gmc_report($token, $accountId, 'nonProductPerformanceView', "SELECT date, clicks FROM non_product_performance_view WHERE date BETWEEN '" . $day . "' AND '" . $day . "'");
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }

    return ['ok' => true, 'http' => 200, 'message' => t('Google Merchant Center odpovídá: účet „{name}“ ({id}), sestavy jdou číst.', [
        'name' => (string) ($resp['json']['accountName'] ?? '') ?: $accountId,
        'id' => $accountId,
    ])];
}

/* ===================== Čtení pro obrazovky, report, MCP a upozornění ===================== */

/** Podíl kliknutí za období podle způsobu (method) nebo země (country). Zobrazení a CTR jen u způsobu, u zemí je Google nedává celá (null). */
function allstat_get_gmc_split(PDO $pdo, int $connectionId, string $start, string $end, string $by, int $limit = 10): array
{
    $by = $by === 'country' ? 'country' : 'method';
    try {
        $rows = allstat_fetch_all($pdo, "
            SELECT dimension, SUM(CASE WHEN metric_key = ? THEN metric_value ELSE 0 END) AS clicks,
                   SUM(CASE WHEN metric_key = ? THEN metric_value ELSE 0 END) AS impressions
            FROM provider_metrics_daily
            WHERE connection_id = ? AND metric_date BETWEEN ? AND ? AND metric_key IN (?, ?) AND dimension <> ''
            GROUP BY dimension ORDER BY clicks DESC, impressions DESC, dimension ASC LIMIT " . max(1, min(250, $limit)),
            ['clicks_' . $by, 'impressions_' . $by, $connectionId, $start, $end, 'clicks_' . $by, 'impressions_' . $by]);
    } catch (Throwable) {
        return [];
    }

    return array_map(static fn (array $r): array => [
        'key' => (string) $r['dimension'],
        'clicks' => (float) $r['clicks'],
        'impressions' => $by === 'method' ? (float) $r['impressions'] : null,
        'ctr' => $by === 'method' && (float) $r['impressions'] > 0 ? (float) $r['clicks'] / (float) $r['impressions'] * 100 : null,
    ], $rows);
}

function allstat_gmc_method_label(string $method): string
{
    return match ($method) {
        'ORGANIC' => t('Neplacené záznamy'),
        'ADS' => t('Reklamy v Nákupech'),
        'AFFILIATE' => t('Partneři (YouTube)'),
        default => t('Neurčeno'),
    };
}

function allstat_gmc_language_label(string $code): string
{
    $name = class_exists('Locale') ? Locale::getDisplayLanguage($code, allstat_locale()) : '';

    return is_string($name) && $name !== '' ? $name : $code;
}

function allstat_gmc_country_label(string $code): string
{
    if ($code === 'ZZ' || $code === '') {
        return t('Neznámá země');
    }
    if (class_exists('Locale')) {
        $name = Locale::getDisplayRegion('-' . $code, allstat_locale());
        if (is_string($name) && $name !== '') {
            return $name;
        }
    }

    return $code;
}

/** Hodnota konverzí za období po měnách, hlavní měna první: ['CZK' => 1234.0, 'EUR' => 56.0]. */
function allstat_get_gmc_values(PDO $pdo, int $connectionId, string $start, string $end): array
{
    try {
        $rows = allstat_fetch_all($pdo, "SELECT dimension, SUM(metric_value) AS v FROM provider_metrics_daily
            WHERE connection_id = ? AND metric_key = 'conversion_value_currency' AND dimension <> '' AND metric_date BETWEEN ? AND ? GROUP BY dimension ORDER BY dimension ASC", [$connectionId, $start, $end]);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) { $out[(string) $r['dimension']] = (float) $r['v']; }
    $main = allstat_gmc_main_currency($pdo, $connectionId);

    return isset($out[$main]) ? [$main => $out[$main]] + $out : $out;
}

/** Produkty podle kliknutí za období ($withResult = jen s kliknutím nebo konverzí); stav z posledního snímku feedu (nejhorší ze všech trhů, kde produkt je). */
function allstat_get_gmc_top_products(PDO $pdo, int $connectionId, string $start, string $end, int $limit = 20, bool $withResult = false): array
{
    $currency = allstat_gmc_main_currency($pdo, $connectionId);
    try {
        $rows = allstat_fetch_all($pdo, "
            SELECT offer_id, SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(title, '') ORDER BY metric_date DESC SEPARATOR '\n'), '\n', 1) AS title,
                   SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(conversions) AS conversions,
                   SUM(CASE WHEN marketing_method = 'ADS' THEN clicks ELSE 0 END) AS ads_clicks,
                   SUM(CASE WHEN currency = ? THEN conversion_value ELSE 0 END) AS conversion_value
            FROM gmc_product_daily
            WHERE connection_id = ? AND metric_date BETWEEN ? AND ?
            GROUP BY offer_id" . ($withResult ? ' HAVING SUM(clicks) > 0 OR SUM(conversions) > 0 OR SUM(conversion_value) > 0' : '') . "
            ORDER BY SUM(clicks) DESC, SUM(conversions) DESC, SUM(impressions) DESC, offer_id ASC LIMIT " . max(1, min(200, $limit)), [$currency, $connectionId, $start, $end]);
        $status = [];
        $offer = [];
        $found = [];
        $known = false;
        if ($rows) {
            // Bez staženého stavu feedu nejde říct, že produkt v Merchant Center není.
            $known = allstat_fetch_one($pdo, 'SELECT 1 AS x FROM gmc_products WHERE connection_id = ? LIMIT 1', [$connectionId]) !== null;
            $offers = array_map(static fn (array $r): string => (string) $r['offer_id'], $rows);
            $rank = array_flip(['eligible', 'limited', 'pending', 'disapproved']);
            foreach (allstat_fetch_all($pdo, "SELECT offer_id, source_kind, status, availability, price, currency FROM gmc_products WHERE connection_id = ? AND offer_id IN (" . implode(',', array_fill(0, count($offers), '?')) . ') ORDER BY feed_label ASC, product_key ASC', [$connectionId, ...$offers]) as $s) {
                $id = (string) $s['offer_id'];
                if ($s['source_kind'] === 'found') { $found[$id] = true; continue; }
                if (!isset($status[$id]) || ($rank[(string) $s['status']] ?? 0) > ($rank[$status[$id]] ?? 0)) { $status[$id] = (string) $s['status']; }
                $offer[$id]['availability'][(string) $s['availability']] = true;
                if ($s['price'] !== null) { $offer[$id]['prices'][(float) $s['price'] . ' ' . $s['currency']] = [(float) $s['price'], (string) $s['currency']]; }
            }
        }
    } catch (Throwable) {
        return [];
    }

    return array_map(static fn (array $r): array => [
        'offer_id' => (string) $r['offer_id'],
        'title' => (string) ($r['title'] ?? '') !== '' ? (string) $r['title'] : (string) $r['offer_id'],
        'clicks' => (float) $r['clicks'],
        'ads_clicks' => (float) $r['ads_clicks'],
        'conversions' => (float) $r['conversions'],
        'conversion_value' => (float) $r['conversion_value'],
        'currency' => $currency,
        'status' => $status[(string) $r['offer_id']] ?? '',
        'found' => !isset($status[(string) $r['offer_id']]) && isset($found[(string) $r['offer_id']]), // jen nalezený Googlem, ne z feedu
        'missing' => $known && !isset($status[(string) $r['offer_id']]) && !isset($found[(string) $r['offer_id']]), // v posledním stavu feedu není
        'availability' => array_keys($offer[(string) $r['offer_id']]['availability'] ?? []),
        'prices' => array_values($offer[(string) $r['offer_id']]['prices'] ?? []),
    ], $rows);
}

/**
 * Poslední snímek feedu (nejvýš k $end): počty podle stavu a problémy, zvlášť vlastní zdroje a produkty nalezené
 * Googlem. null = snímek ještě není.
 *
 * @return array{date: string, sourceKnown: bool, own: array<string, int>, found: array<string, int>, expiring: int, issues: list<array>, foundIssues: list<array>}|null
 */
function allstat_get_gmc_feed(PDO $pdo, int $connectionId, ?string $end = null): ?array
{
    try {
        $last = allstat_fetch_one($pdo, "SELECT MAX(metric_date) AS d FROM provider_metrics_daily WHERE connection_id = ? AND metric_key = 'feed_total' AND dimension = ''" . ($end !== null ? ' AND metric_date <= ?' : ''),
            $end !== null ? [$connectionId, $end] : [$connectionId]);
        if (empty($last['d'])) {
            return null;
        }
        $rows = allstat_fetch_all($pdo, "SELECT metric_key, dimension, metric_value FROM provider_metrics_daily WHERE connection_id = ? AND metric_date = ?
            AND (metric_key LIKE 'feed\\_%' OR metric_key LIKE 'found\\_%' OR metric_key LIKE 'issue\\_%')", [$connectionId, $last['d']]);
    } catch (Throwable) {
        return null;
    }
    $feed = ['date' => (string) $last['d'], 'sourceKnown' => true, 'own' => [], 'found' => [], 'expiring' => 0, 'issues' => [], 'foundIssues' => []];
    foreach ($rows as $r) {
        $key = (string) $r['metric_key'];
        $value = (int) $r['metric_value'];
        if ($key === 'feed_source_known') {
            $feed['sourceKnown'] = $value === 1;
        } elseif ($key === 'feed_expiring') {
            $feed['expiring'] = $value;
        } elseif (preg_match('/^(found_)?issue_(disapproved|demoted|pending)$/', $key, $m)) {
            $feed[$m[1] === '' ? 'issues' : 'foundIssues'][] = ['key' => (string) $r['dimension'], 'label' => allstat_gmc_issue_label((string) $r['dimension']), 'severity' => $m[2], 'products' => $value];
        } elseif ($r['dimension'] === '') {
            $feed[str_starts_with($key, 'found_') ? 'found' : 'own'][(string) preg_replace('/^(feed|found)_/', '', $key)] = $value;
        }
    }
    $rank = ['disapproved' => 0, 'demoted' => 1, 'pending' => 2];
    foreach (['issues', 'foundIssues'] as $list) {
        usort($feed[$list], static fn (array $a, array $b): int => [$rank[$a['severity']], -$a['products'], $a['key']] <=> [$rank[$b['severity']], -$b['products'], $b['key']]);
    }

    return $feed;
}

function allstat_gmc_status_label(string $status): string
{
    return match ($status) {
        'eligible' => t('Schválené'),
        'limited' => t('Omezené'),
        'pending' => t('Čeká na kontrolu'),
        'disapproved' => t('Neschválené'),
        default => '',
    };
}

function allstat_gmc_severity_label(string $severity): string
{
    return match ($severity) {
        'disapproved' => t('Brání zobrazení'),
        'demoted' => t('Omezuje zobrazení'),
        default => t('Čeká na zpracování'),
    };
}

/** Vlastní produkty, které podle posledního snímku vyprší do ALLSTAT_GMC_EXPIRING_DAYS dnů. */
function allstat_get_gmc_expiring(PDO $pdo, int $connectionId, int $limit = 20): array
{
    try {
        return allstat_fetch_all($pdo, "SELECT offer_id, title, feed_label, expires_on FROM gmc_products
            WHERE connection_id = ? AND source_kind <> 'found' AND expires_on IS NOT NULL AND expires_on <= DATE_ADD(checked_on, INTERVAL " . ALLSTAT_GMC_EXPIRING_DAYS . ' DAY)
            ORDER BY expires_on ASC, title ASC LIMIT ' . max(1, min(200, $limit)), [$connectionId]);
    } catch (Throwable) {
        return [];
    }
}

/**
 * Listy exportu: nejdřív feedy (štítek, jazyk a měna) se všemi produkty, pak další země, pro které Google u produktů
 * z těchto feedů zná cenu trhu. Feed s jednou měnou a jazykem se jmenuje jen štítkem, jinak „CH de CHF“.
 *
 * @return list<array<string, mixed>>
 */
function allstat_gmc_export_groups(PDO $pdo, int $connectionId): array
{
    $sums = "COUNT(*) AS products, COALESCE(SUM(p.status = 'eligible'), 0) AS eligible, MAX(p.checked_on) AS checked_on";
    $compare = static fn (string $t): string => "COALESCE(SUM($t.benchmark_price > 0 AND $t.price > 0), 0) AS comparable,
        COALESCE(SUM($t.price > $t.benchmark_price * 1.01 AND $t.benchmark_price > 0), 0) AS above, COALESCE(SUM($t.price > 0 AND $t.price < $t.benchmark_price * 0.99), 0) AS below";
    $feeds = [];
    foreach (allstat_fetch_all($pdo, "SELECT p.feed_label, p.language, COALESCE(p.currency, '') AS currency, MAX(p.benchmark_country) AS benchmark_country, $sums, {$compare('p')}
        FROM gmc_products p WHERE p.connection_id = ? AND p.source_kind <> 'found' GROUP BY p.feed_label, p.language, COALESCE(p.currency, '')
        ORDER BY products DESC, p.feed_label ASC, p.language ASC, currency ASC", [$connectionId]) as $r) {
        // Produkty bez ceny nemají měnu: patří na list feedu, do kterého jinak spadají.
        $feed = $r['feed_label'] . '~' . $r['language'];
        $feeds[$feed][(string) $r['currency']] = $r;
    }
    $groups = [];
    $languages = [];
    foreach ($feeds as $byCurrency) {
        if (count($byCurrency) > 1 && isset($byCurrency[''])) {
            $empty = $byCurrency[''];
            unset($byCurrency['']);
            $first = (string) array_key_first($byCurrency);
            foreach (['products', 'eligible'] as $k) { $byCurrency[$first][$k] += $empty[$k]; }
            $byCurrency[$first]['with_empty'] = true;
        }
        foreach ($byCurrency as $r) {
            $languages[$r['feed_label']][$r['language']] = true;
            $groups[] = $r + ['currencies' => count($byCurrency), 'country' => allstat_gmc_label_country((string) $r['feed_label']) ?? (string) $r['benchmark_country'], 'extra' => false];
        }
    }
    foreach ($groups as &$g) {
        $name = (string) $g['feed_label'] !== '' ? (string) $g['feed_label'] : t('Bez štítku');
        if (count($languages[$g['feed_label']]) > 1 || $g['currencies'] > 1) { $name .= ' ' . $g['language']; }
        if ($g['currencies'] > 1) { $name .= ' ' . $g['currency']; }
        $g['name'] = $name;
    }
    unset($g);
    foreach (allstat_fetch_all($pdo, "SELECT x.country, GROUP_CONCAT(DISTINCT p.language ORDER BY p.language SEPARATOR ', ') AS language, GROUP_CONCAT(DISTINCT x.currency ORDER BY x.currency SEPARATOR ', ') AS currency, $sums, {$compare('x')}
        FROM gmc_product_prices x JOIN gmc_products p ON p.connection_id = x.connection_id AND p.product_key = x.product_key
        WHERE x.connection_id = ? AND p.source_kind <> 'found' GROUP BY x.country ORDER BY products DESC, x.country ASC", [$connectionId]) as $r) {
        $groups[] = $r + ['name' => allstat_gmc_country_label((string) $r['country']), 'extra' => true];
    }

    return $groups;
}

/**
 * Vlastní produkty z posledního snímku jako XLSX (lib/xlsx.php): vpředu souhrn s vysvětlivkami, pak list pro každý feed
 * a pro každou další zemi s cenou trhu. Ceny pod trhem jsou zelené, nad ním červené. Nahoře jsou produkty s cenou trhu od nejdražších proti ní, pod nimi ostatní podle
 * názvu. Google se na nic neptá, čte se jen uložený stav.
 *
 * @return array{0: resource, 1: int, 2: int} úložiště, velikost v bajtech, počet produktů (každý jen jednou)
 */
function allstat_gmc_export_products(PDO $pdo, int $connectionId): array
{
    require_once __DIR__ . '/xlsx.php';
    $columns = [
        ['label' => t('Produkt'), 'width' => 60, 'type' => 'text'],
        ['label' => t('ID produktu'), 'width' => 18, 'type' => 'text'],
        ['label' => t('Trh'), 'width' => 8, 'type' => 'text'],
        ['label' => t('Jazyk'), 'width' => 8, 'type' => 'text'],
        ['label' => t('Stav'), 'width' => 18, 'type' => 'text'],
        ['label' => t('Dostupnost'), 'width' => 16, 'type' => 'text'],
        ['label' => t('Tvoje cena'), 'width' => 14, 'type' => 'money'],
        ['label' => t('Cena trhu'), 'width' => 14, 'type' => 'money'],
        ['label' => t('Rozdíl'), 'width' => 14, 'type' => 'diff'],
        ['label' => t('Rozdíl v %'), 'width' => 12, 'type' => 'percent'],
        ['label' => t('Měna'), 'width' => 8, 'type' => 'text'],
        ['label' => t('Vyprší'), 'width' => 12, 'type' => 'date'],
        ['label' => t('Stav ke dni'), 'width' => 12, 'type' => 'date'],
    ];
    $rows = static function (array $g) use ($pdo, $connectionId): Generator {
        $t = $g['extra'] ? 'x' : 'p';
        $where = $g['extra'] ? 'x.country = ?' : 'p.feed_label = ? AND p.language = ? AND ' . (isset($g['with_empty']) ? "COALESCE(p.currency, '') IN (?, '')" : "COALESCE(p.currency, '') = ?");
        $statement = $pdo->prepare("SELECT p.title, p.offer_id, p.feed_label, p.language, p.status, p.availability, $t.price, $t.benchmark_price, $t.currency, p.expires_on, p.checked_on
            FROM gmc_products p " . ($g['extra'] ? 'JOIN gmc_product_prices x ON x.connection_id = p.connection_id AND x.product_key = p.product_key ' : '') . "WHERE p.connection_id = ? AND p.source_kind <> 'found' AND $where
            ORDER BY ($t.benchmark_price > 0 AND $t.price > 0) DESC, IF($t.benchmark_price > 0 AND $t.price > 0, $t.price / $t.benchmark_price, 0) DESC, p.title ASC, p.product_key ASC");
        $statement->execute($g['extra'] ? [$connectionId, $g['country']] : [$connectionId, $g['feed_label'], $g['language'], $g['currency']]);
        while (($r = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $price = $r['price'] !== null ? (float) $r['price'] : null;
            $market = (float) $r['benchmark_price'] > 0 ? (float) $r['benchmark_price'] : null;
            $comparable = $market !== null && $price > 0;
            yield [
                (string) $r['title'] !== '' ? $r['title'] : $r['offer_id'], $r['offer_id'], $r['feed_label'], $r['language'],
                allstat_gmc_status_label((string) $r['status']), t(allstat_gmc_availability_label((string) $r['availability'])),
                $price, $market, $comparable ? round($price - $market, 2) : null, $comparable ? round($price / $market - 1, 4) : null,
                $r['currency'], $r['expires_on'], $r['checked_on'],
            ];
        }
    };

    // Souhrn a listy musí ukazovat stejný stav, i kdyby je mezitím přepsala synchronizace.
    $transaction = !$pdo->inTransaction();
    if ($transaction) {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
    }
    try {
        $groups = allstat_gmc_export_groups($pdo, $connectionId);
        $sheets = $groups === [] ? [['name' => t('Produkty'), 'columns' => $columns, 'rows' => []]] : [];
        foreach ($groups as $g) {
            // Stejná hranice 1 % jako v souhrnu a na kartě Cena proti trhu.
            $sheets[] = ['name' => $g['name'], 'columns' => $columns, 'rows' => $rows($g), 'colors' => [
                'columns' => ['G', 'I:J'],
                'good' => 'AND($G2>0,$H2>0,$G2<$H2*0.99)',
                'bad' => 'AND($G2>0,$H2>0,$G2>$H2*1.01)',
            ]];
        }
        if ($groups !== []) {
            $extra = in_array(true, array_column($groups, 'extra'), true);
            $notes = array_values(array_filter([
                ['title', t('Jak to číst')],
                ['text', t('Zeleně: tvoje cena je nižší než cena trhu, někdo ale může být ještě levnější. Červeně: je vyšší. Rozdíl do 1 % a produkty bez ceny trhu jsou bez barvy.')],
                ['text', t('Cena trhu je průměrná cena stejného produktu v obchodech na Googlu v dané zemi. Počítá ji Google a má ji jen u části produktů.')],
                ['text', t('Google občas srovná jiný produkt nebo balení. Velký rozdíl si před změnou ceny ověř u konkurence.')],
                $extra ? ['text', t('Listy, které mají ve sloupci Obsah „jen produkty s cenou trhu“, ukazují tvoje produkty v dalších zemích. Země, pro kterou Google cenu trhu ve stejné měně nemá, list nedostane.')] : null,
                ['text', t('Názvy a měna jsou stejné jako ve feedu v Merchant Center. Místní název a měnu ukáže až samostatný feed pro danou zemi.')],
                ['text', t('Data jsou z posledního stažení z Googlu (Stav ke dni). Počty se můžou den ode dne lišit, protože Google ceny trhu přepočítává.')],
                ['head', t('Proč u produktu chybí cena trhu')],
                ['text', t('Prázdné pole znamená, že Google k produktu neposlal cenu trhu pro danou zemi ve stejné měně. Nejčastější důvody:')],
                ['text', t('1. Stejný produkt na Googlu nikdo jiný neprodává, nebo jen málo obchodů. Typicky vlastní značka nebo zboží, které máš v zemi jen ty.')],
                ['text', t('2. Ve feedu chybí EAN (GTIN), nebo je v něm chyba. Google podle něj pozná stejný produkt v jiných obchodech.')],
                ['text', t('3. Google má o produktu málo dat. Přesná pravidla nezveřejňuje.')],
            ]));
            $names = allstat_xlsx_sheet_names([t('Souhrn'), ...array_column($groups, 'name')]);
            array_unshift($sheets, ['name' => $names[0], 'columns' => [
                ['label' => t('List'), 'width' => 24, 'type' => 'text'],
                ['label' => t('Země'), 'width' => 20, 'type' => 'text'],
                ['label' => t('Obsah'), 'width' => 34, 'type' => 'text'],
                ['label' => t('Jazyk'), 'width' => 10, 'type' => 'text'],
                ['label' => t('Měna'), 'width' => 10, 'type' => 'text'],
                ['label' => t('Produkty'), 'width' => 11, 'type' => 'count'],
                ['label' => t('Schválené'), 'width' => 12, 'type' => 'count'],
                ['label' => t('S cenou trhu'), 'width' => 14, 'type' => 'count'],
                ['label' => t('Dražší než trh'), 'width' => 16, 'type' => 'count'],
                ['label' => t('Levnější než trh'), 'width' => 17, 'type' => 'count'],
                ['label' => t('Stav ke dni'), 'width' => 12, 'type' => 'date'],
            ], 'rows' => array_map(static fn (array $g, string $name): array => [
                $name, (string) $g['country'] !== '' ? allstat_gmc_country_label((string) $g['country']) : null, $g['extra'] ? t('jen produkty s cenou trhu') : t('všechny produkty feedu'), $g['language'], $g['currency'],
                (int) $g['products'], (int) $g['eligible'], (int) $g['comparable'], (int) $g['above'], (int) $g['below'], $g['checked_on'],
            ], $groups, array_slice($names, 1)), 'notes' => $notes]);
        }
        [$file, $size] = allstat_xlsx_build($sheets);
    } finally {
        if ($transaction) { $pdo->rollBack(); }
    }

    return [$file, $size, (int) array_sum(array_map(static fn (array $g): int => $g['extra'] ? 0 : (int) $g['products'], $groups))];
}

/** Vlastní produkty, které nejsou čistě schválené nebo mají problém, s celým seznamem problémů. Neschválené první. */
function allstat_get_gmc_problem_products(PDO $pdo, int $connectionId, int $limit = 200): array
{
    $where = " FROM gmc_products WHERE connection_id = ? AND source_kind <> 'found' AND (status <> 'eligible' OR issues_json IS NOT NULL)";
    try {
        $total = (int) (allstat_fetch_one($pdo, 'SELECT COUNT(*) AS n' . $where, [$connectionId])['n'] ?? 0);
        $rows = allstat_fetch_all($pdo, 'SELECT offer_id, title, language, feed_label, status, issues_json' . $where
            . " ORDER BY FIELD(status, 'disapproved', 'pending', 'limited', 'eligible'), title ASC, product_key ASC LIMIT " . max(1, min(500, $limit)), [$connectionId]);
    } catch (Throwable) {
        return ['total' => 0, 'rows' => []];
    }
    foreach ($rows as &$r) { $r['issues'] = array_values(json_decode((string) ($r['issues_json'] ?? ''), true) ?: []); unset($r['issues_json']); }
    unset($r);

    return ['total' => $total, 'rows' => $rows];
}

/** Vlastní produkty podle trhu, jazyka a dostupnosti (poslední snímek): počty celkem a podle stavu. */
function allstat_get_gmc_markets(PDO $pdo, int $connectionId): array
{
    try {
        return allstat_fetch_all($pdo, "SELECT feed_label, language, availability, COUNT(*) AS total, SUM(status = 'eligible') AS eligible, SUM(status = 'limited') AS limited,
                SUM(status = 'pending') AS pending, SUM(status = 'disapproved') AS disapproved, MAX(checked_on) AS checked_on
            FROM gmc_products WHERE connection_id = ? AND source_kind <> 'found' GROUP BY feed_label, language, availability ORDER BY total DESC, feed_label ASC, language ASC, availability ASC LIMIT 200", [$connectionId]);
    } catch (Throwable) {
        return [];
    }
}

/**
 * Součty výkonu za období a za srovnávací období (allstat_previous_range jako všude v AllStatu). Dny, které Google na konci
 * období ještě nedodal, se vynechají i ve srovnávacím, aby nevypadaly jako pokles a seděly dny v týdnu. null = za období data nejsou, previous = null, když historie předchozí období nepokrývá.
 *
 * @return array{start: string, end: string, prevStart: string, prevEnd: string, current: array<string, float>, previous: array<string, float>|null}|null
 */
function allstat_get_gmc_period_totals(PDO $pdo, int $connectionId, string $start, string $end): ?array
{
    $keys = ['clicks', 'product_clicks', 'store_clicks', 'impressions', 'store_impressions', 'conversions', 'conversion_value'];
    $sums = static function (string $from, string $to) use ($pdo, $connectionId, $keys): array {
        $rows = allstat_fetch_all($pdo, 'SELECT metric_key, SUM(metric_value) AS v FROM provider_metrics_daily WHERE connection_id = ? AND dimension = \'\' AND metric_date BETWEEN ? AND ? AND metric_key IN ('
            . implode(', ', array_fill(0, count($keys), '?')) . ') GROUP BY metric_key', [$connectionId, $from, $to, ...$keys]);

        return array_map('floatval', array_column($rows, 'v', 'metric_key')) + array_fill_keys($keys, 0.0);
    };
    try {
        $range = allstat_fetch_one($pdo, "SELECT MIN(metric_date) AS first_day, MAX(CASE WHEN metric_date BETWEEN ? AND ? THEN metric_date END) AS last_day
            FROM provider_metrics_daily WHERE connection_id = ? AND metric_key = 'clicks' AND dimension = ''", [$start, $end, $connectionId]);
        if (empty($range['last_day'])) { return null; }
        $last = (string) $range['last_day'];
        $days = (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($last))->days + 1;
        [$prevStart, $prevEnd] = allstat_previous_range($start, $end);
        if ($last < $end) {
            $prevEnd = min($prevEnd, (new DateTimeImmutable($prevStart))->modify('+' . ($days - 1) . ' days')->format('Y-m-d'));
        }

        return ['start' => $start, 'end' => $last, 'prevStart' => $prevStart, 'prevEnd' => $prevEnd, 'current' => $sums($start, $last),
            'previous' => (string) $range['first_day'] <= $prevStart ? $sums($prevStart, $prevEnd) : null];
    } catch (Throwable) {
        return null;
    }
}

/** Výkon po dnech, jen dny, které Google dodal: [['date', 'clicks', 'product_clicks', …]]. */
function allstat_get_gmc_days(PDO $pdo, int $connectionId, string $start, string $end): array
{
    try {
        $rows = allstat_fetch_all($pdo, "SELECT metric_date, metric_key, metric_value FROM provider_metrics_daily WHERE connection_id = ? AND dimension = '' AND metric_date BETWEEN ? AND ?
            AND metric_key IN ('clicks', 'product_clicks', 'store_clicks', 'impressions', 'store_impressions', 'conversions') ORDER BY metric_date ASC", [$connectionId, $start, $end]);
    } catch (Throwable) {
        return [];
    }
    $days = [];
    foreach ($rows as $r) { $days[(string) $r['metric_date']][(string) $r['metric_key']] = (float) $r['metric_value']; }

    return array_filter($days, static fn (array $d): bool => isset($d['clicks']));
}

function allstat_gmc_availability_label(string $availability): string
{
    return match (strtoupper($availability)) {
        'IN_STOCK' => 'skladem',
        'OUT_OF_STOCK' => 'není skladem',
        'PREORDER' => 'předobjednávka',
        'BACKORDER' => 'na objednávku',
        default => 'neuvedeno',
    };
}

/** Cena proti trhu: souhrn a produkty nejvíc nad cenou trhu ($cheapest = nejvíc pod ní). null = Google účtu srovnání nedává. */
function allstat_get_gmc_price_comparison(PDO $pdo, int $connectionId, int $limit = 10, bool $cheapest = false): ?array
{
    try {
        $where = " FROM gmc_products WHERE connection_id = ? AND source_kind <> 'found' AND benchmark_price > 0 AND price > 0";
        $sum = allstat_fetch_one($pdo, 'SELECT COUNT(*) AS n, SUM(price > benchmark_price * 1.01) AS above, SUM(price < benchmark_price * 0.99) AS below' . $where, [$connectionId]);
        if ((int) ($sum['n'] ?? 0) === 0) {
            return null;
        }
        $rows = allstat_fetch_all($pdo, 'SELECT offer_id, title, price, currency, benchmark_price, benchmark_country, (price / benchmark_price - 1) * 100 AS diff_pct' . $where . ' ORDER BY diff_pct ' . ($cheapest ? 'ASC' : 'DESC') . ', title ASC LIMIT ' . max(1, min(200, $limit)), [$connectionId]);
    } catch (Throwable) {
        return null;
    }

    return ['products' => (int) $sum['n'], 'above' => (int) $sum['above'], 'below' => (int) $sum['below'], 'rows' => $rows];
}

/**
 * Upozornění na feed webu: přibylo neschválených produktů, produkty brzy vyprší, stav feedu se přestal stahovat.
 * Jen vlastní zdroje a jen čerstvý snímek; snímky, které zdroj produktů poznaly a nepoznaly, se neporovnávají.
 * Základ je nejvyšší počet neschválených za předchozích 7 dní, aby kolísání a přechodný výpadek feedu nehlásily
 * totéž znovu. Vypršení se hlásí, až když trvá ve dvou snímcích po sobě.
 *
 * @return list<array>
 */
function allstat_gmc_feed_alerts(PDO $pdo, int $domainId, DateTimeImmutable $today): array
{
    $out = [];
    foreach (allstat_fetch_all($pdo, "SELECT ds.id, ds.account_label, ds.status, ds.last_sync_at FROM domain_sources ds INNER JOIN data_sources s ON s.id = ds.source_id
        WHERE ds.domain_id = ? AND ds.is_enabled = 1 AND s.provider_key = 'google_merchant' ORDER BY ds.id ASC", [$domainId]) as $c) {
        $id = (int) $c['id'];
        $now = allstat_get_gmc_feed($pdo, $id, $today->format('Y-m-d'));
        $yesterday = $today->modify('-1 day')->format('Y-m-d');
        $source = 'Google Merchant Center' . (trim((string) $c['account_label']) !== '' ? ' (' . trim((string) $c['account_label']) . ')' : '');
        if ($now === null || $now['date'] < $yesterday) {
            // Výkon se stahuje, stav feedu ne: napojení je „ok“, proto to musí říct upozornění na feed.
            if ($c['status'] === 'ok' && (string) $c['last_sync_at'] >= $yesterday && ($now === null || $now['date'] < $today->modify('-2 days')->format('Y-m-d'))) {
                $out[] = ['kind' => 'feed_stale', 'key' => 'feed:' . $id . ':stale', 'source' => $source, 'since' => $now['date'] ?? null];
            }
            continue;
        }
        $previous = allstat_fetch_all($pdo, "SELECT k.metric_date, d.metric_value AS disapproved, COALESCE(e.metric_value, 0) AS expiring
            FROM provider_metrics_daily k
            INNER JOIN provider_metrics_daily d ON d.domain_id = k.domain_id AND d.connection_id = k.connection_id AND d.metric_date = k.metric_date AND d.metric_key = 'feed_disapproved' AND d.dimension = ''
            LEFT JOIN provider_metrics_daily e ON e.domain_id = k.domain_id AND e.connection_id = k.connection_id AND e.metric_date = k.metric_date AND e.metric_key = 'feed_expiring' AND e.dimension = ''
            WHERE k.domain_id = ? AND k.connection_id = ? AND k.metric_key = 'feed_source_known' AND k.dimension = '' AND k.metric_value = ? AND k.metric_date BETWEEN ? AND ?
            ORDER BY k.metric_date DESC", [$domainId, $id, $now['sourceKnown'] ? 1 : 0, (new DateTimeImmutable($now['date']))->modify('-7 days')->format('Y-m-d'), (new DateTimeImmutable($now['date']))->modify('-1 day')->format('Y-m-d')]);
        $base = null;
        foreach ($previous as $p) {
            if ($base === null || (float) $p['disapproved'] > (float) $base['disapproved']) { $base = $p; }
        }
        $before = $base !== null ? allstat_get_gmc_feed($pdo, $id, (string) $base['metric_date']) : null;
        $added = $before === null ? 0 : ($now['own']['disapproved'] ?? 0) - ($before['own']['disapproved'] ?? 0);
        if ($added > 0) {
            $old = [];
            foreach ($before['issues'] as $i) {
                if ($i['severity'] === 'disapproved') { $old[$i['key']] = $i['products']; }
            }
            $reasons = [];
            foreach ($now['issues'] as $i) {
                $more = $i['products'] - ($old[$i['key']] ?? 0);
                if ($i['severity'] === 'disapproved' && $more > 0) { $reasons[$i['label']] = $more; }
            }
            arsort($reasons);
            $out[] = ['kind' => 'feed_disapproved', 'key' => 'feed:' . $id . ':disapproved:' . $now['date'], 'once' => true, 'source' => $source,
                'count' => $added, 'total' => $now['own']['disapproved'], 'since' => $before['date'], 'reasons' => array_slice($reasons, 0, 3, true)];
        }
        if ($now['expiring'] > 0 && $now['sourceKnown'] && (float) ($previous[0]['expiring'] ?? 0) > 0) {
            $first = allstat_get_gmc_expiring($pdo, $id, 1)[0]['expires_on'] ?? null;
            $out[] = ['kind' => 'feed_expiring', 'key' => 'feed:' . $id . ':expiring', 'source' => $source, 'count' => $now['expiring'], 'first' => $first !== null ? (string) $first : null];
        }
    }

    return $out;
}
