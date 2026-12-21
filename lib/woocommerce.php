<?php

/**
 * WooCommerce: objednávky e-shopu, noví a vracející se zákazníci, jejich útrata za celou dobu.
 *
 * Čte jen GET {obchod}/wp-json/wc/v3/orders klíčem s oprávněním Číst. Z objednávky se ukládá otisk čísla a e-mailu
 * (HMAC, klíč mimo databázi), čas, stav, částky, měna, země a způsob, jak objednávka vznikla. Jméno, e-mail, adresa
 * ani telefon se neukládají.
 *
 * shop_orders: jedna řada na objednávku, celá historie. Retence denních metrik se na ni nevztahuje: bez první
 *   objednávky by se z vracejícího zákazníka stal nový. purchase_no = kolikátý nákup zákazníka to je (NULL = objednávka
 *   se nepočítá nebo zákazník není známý).
 * Zákazník = e-mail v objednávce (malá písmena), ne účet: nakupuje se i bez registrace. Vymazaný zákazník má
 *   zástupný e-mail @site.invalid a zůstává bez otisku, jinak by se všichni vymazaní slili do jednoho.
 * Počítají se objednávky ve stavech z nastavení napojení (výchozí processing a completed). Vrácené peníze se odečítají
 *   ode dne původní objednávky. Měny se nesčítají ani nepřepočítávají.
 *
 * provider_metrics_daily (přepočítává allstat_woo_rebuild): orders, revenue (hlavní měna, dimension '' = po odečtení
 *   vrácení, s DPH a dopravou; jiná měna = dimension), revenue_net (hlavní měna, bez DPH a dopravy), refunds (hlavní měna),
 *   new_customers, returning_orders, new_revenue, returning_revenue (hlavní měna), cancelled_orders, failed_orders,
 *   orders_currency (dimension = měna), orders_source (dimension = typ zdroje návštěvy).
 *   Den bez objednávky řádek nemá, do grafu ho jako nulu doplní allstat_woo_covered_days.
 */

require_once __DIR__ . '/email.php';
require_once __DIR__ . '/delivery-transport.php';

const ALLSTAT_WOO_PER_PAGE = 100;
const ALLSTAT_WOO_TIMEOUT = 60;
const ALLSTAT_WOO_MAX_BYTES = 16777216;
/** Celá kontrola historie jednou za tolik dní: najde smazané objednávky a vymazané zákazníky. */
const ALLSTAT_WOO_FULL_DAYS = 7;
/** Změněné objednávky se čtou s přesahem, aby nevadily rozdílné hodiny serverů. */
const ALLSTAT_WOO_OVERLAP = 86400;
/** O kolik objednávek se stránky překrývají, viz allstat_woo_walk. */
const ALLSTAT_WOO_PAGE_OVERLAP = 5;
/** Zvednout, když se z objednávky začne ukládat víc: první běh po aktualizaci pak přečte znovu celou historii. */
const ALLSTAT_WOO_FORMAT = 2;
/** Objednávky, které nevznikly nebo ještě nejsou nákupem, se neukládají. */
const ALLSTAT_WOO_SKIP_STATUSES = ['checkout-draft', 'auto-draft', 'trash', 'draft'];
const ALLSTAT_WOO_DEFAULT_STATUSES = ['processing', 'completed'];
/** Známé zdroje návštěv: uložený název => [popisek, podle čeho se pozná, je to vyhledávač]. */
const ALLSTAT_WOO_SOURCES = [
    'google' => ['Google', '/^(google|google\.(com|[a-z]{2}|com?\.[a-z]{2})|com\.google\.android\.googlequicksearchbox)$/', true],
    'seznam' => ['Seznam', '/^(seznam|seznam\.cz|search\.seznam\.cz)$/', true],
    'bing' => ['Bing', '/^([a-z]{2}\.)?bing(\.com)?$/', true],
    'duckduckgo' => ['DuckDuckGo', '/^duckduckgo(\.com)?$/', true],
    'yahoo' => ['Yahoo', '/^(yahoo|([a-z]{1,2}\.)*search\.yahoo\.com)$/', true],
    'ecosia' => ['Ecosia', '/^ecosia(\.org)?$/', true],
    'brave' => ['Brave Search', '/^(brave|search\.brave\.com)$/', true],
    'centrum' => ['Centrum', '/^(centrum|search\.centrum\.cz)$/', true],
    'facebook' => ['Facebook', '/^(fb|facebook|([a-z]{1,3}\.)?facebook\.com)$/', false],
    'instagram' => ['Instagram', '/^(ig|instagram|(l\.)?instagram\.com)$/', false],
    'youtube' => ['YouTube', '/^(youtube|(m\.)?youtube\.com)$/', false],
    'chatgpt' => ['ChatGPT', '/^chatgpt(\.com)?$/', false],
    'leadhub' => ['Leadhub', '/^leadhub$/', false],
    'ecomail' => ['Ecomail', '/^ecomail$/', false],
];
/** Objednávky, které nevznikly v pokladně v prohlížeči, takže je Google Analytics změřit nemůže. */
const ALLSTAT_WOO_OFFLINE_VIA = ['admin', 'subscription'];
const ALLSTAT_WOO_DAILY_KEYS = ['orders', 'revenue', 'revenue_net', 'refunds', 'new_customers', 'returning_orders', 'new_revenue', 'returning_revenue',
    'cancelled_orders', 'failed_orders', 'orders_currency', 'orders_source'];
/** Skupina s méně zákazníky se neukazuje: útrata by šla přiřadit konkrétnímu člověku. */
const ALLSTAT_WOO_MIN_GROUP = 5;
/** Hranice „přestal nakupovat“, dokud není dost opakovaných nákupů na výpočet z dat. */
const ALLSTAT_WOO_LAPSED_DEFAULT = 365;
const ALLSTAT_WOO_LAPSED_MIN_SAMPLE = 30;

/* ------------------------------------------------------------------------------------------------
 * Napojení a volání API
 * ---------------------------------------------------------------------------------------------- */

/** Adresa obchodu bez koncového lomítka a bez /wp-json…, nebo '' když není platná. */
function allstat_woo_shop_url(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) !== 1) {
        $value = 'https://' . $value;
    }
    $parts = parse_url($value);
    if (!is_array($parts) || empty($parts['host'])) {
        return '';
    }
    $path = rtrim((string) preg_replace('#/(wp-json|wp-admin)(/.*)?$#i', '', (string) ($parts['path'] ?? '')), '/');

    return strtolower((string) ($parts['scheme'] ?? 'https')) . '://' . (isset($parts['user']) ? $parts['user'] . '@' : '') . strtolower((string) $parts['host'])
        . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
}

/** Kontrola adresy obchodu bez sítě (uložení napojení). Vrací hlášku, nebo null. */
function allstat_woo_url_error(string $value, array $config = []): ?string
{
    $url = allstat_woo_shop_url($value);
    if ($url === '' || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1) {
        return t('WooCommerce: vyplň adresu e-shopu, třeba https://www.example.cz.');
    }
    if (parse_url($url, PHP_URL_USER) !== null) {
        return t('WooCommerce: adresa e-shopu nesmí obsahovat jméno ani heslo.');
    }
    $local = allstat_webhook_allow_local($config);
    if (!str_starts_with($url, 'https://') && !$local) {
        return t('WooCommerce: adresa e-shopu musí začínat https://. Bez šifrování by klíč šel cestou přečíst.');
    }
    $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
    $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (!$local && (($isIp && !allstat_delivery_ip_is_public($host)) || (!$isIp && allstat_delivery_local_name($host)))) {
        return t('WooCommerce: adresa e-shopu vede do soukromé nebo místní sítě. AllStat se k ní z bezpečnostních důvodů nepřipojí.');
    }

    return null;
}

/** Stejný obchod i po přechodu z www na bez www (a naopak). */
function allstat_woo_same_shop(string $a, string $b): bool
{
    $key = static function (string $value): string {
        $url = allstat_woo_shop_url($value);
        $host = (string) preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));

        return $host . ':' . (string) parse_url($url, PHP_URL_PORT) . (string) parse_url($url, PHP_URL_PATH);
    };

    return $key($a) === $key($b);
}

/** Stavy, které se počítají jako nákup. Neplatné položky se vynechají, prázdné nastavení = výchozí. */
function allstat_woo_paid_statuses(array $connection): array
{
    $settings = json_decode((string) ($connection['config_json'] ?? ''), true);
    $raw = strtolower((string) (is_array($settings) ? ($settings['paid_statuses'] ?? '') : ''));
    $out = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $status) {
        $status = (string) preg_replace('/^wc-/', '', $status);
        if (preg_match('/^[a-z0-9_-]{1,30}$/', $status) === 1 && !in_array($status, ALLSTAT_WOO_SKIP_STATUSES, true)) {
            $out[$status] = $status;
        }
    }

    return $out ? array_values($out) : ALLSTAT_WOO_DEFAULT_STATUSES;
}

/**
 * Připravený klient: funkce (cesta, parametry) → odpověď. Adresa se přeloží a zkontroluje jednou za běh
 * a spojení jde přímo na ověřenou veřejnou IP, takže ji DNS nemůže mezitím podvrhnout. Bez přesměrování: klíč
 * by odešel jinému serveru.
 */
function allstat_woo_client(array $connection, string $secret, array $config): callable
{
    $error = allstat_woo_url_error((string) ($connection['property_id'] ?? ''), $config);
    if ($error !== null) {
        throw new RuntimeException($error);
    }
    $key = trim((string) ($connection['client_id'] ?? ''));
    if ($key === '' || $secret === '') {
        throw new RuntimeException(t('WooCommerce: vyplň Consumer key i Consumer secret a ulož napojení.'));
    }
    $shop = allstat_woo_shop_url((string) $connection['property_id']);
    $parts = parse_url($shop);
    $host = trim((string) $parts['host'], '[]');
    $ips = allstat_delivery_resolve($host);
    if (!$ips) {
        throw new RuntimeException(t('WooCommerce: adresu {host} se nepodařilo najít (DNS). Zkontroluj ji v napojení.', ['host' => $host]));
    }
    if (!allstat_webhook_allow_local($config) && array_filter($ips, static fn (string $ip): bool => !allstat_delivery_ip_is_public($ip))) {
        throw new RuntimeException(t('WooCommerce: adresa e-shopu vede do soukromé nebo místní sítě. AllStat se k ní z bezpečnostních důvodů nepřipojí.'));
    }
    $v4 = array_values(array_filter($ips, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
    $target = ['scheme' => (string) $parts['scheme'], 'host' => $host, 'port' => (int) ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)), 'ip' => $v4[0] ?? $ips[0]];
    $base = (string) ($parts['path'] ?? '');
    $headers = ['Authorization' => 'Basic ' . base64_encode($key . ':' . $secret), 'Accept' => 'application/json'];
    $plain = false; // web bez hezkých odkazů: místo /wp-json/ parametr rest_route

    return static function (string $route, array $query = []) use ($target, $base, $headers, $shop, &$plain): array {
        $call = static function (bool $plain) use ($route, $query, $target, $base, $headers, $shop): array {
            $path = $plain ? '/?' . http_build_query(['rest_route' => '/wc/v3/' . $route] + $query) : '/wp-json/wc/v3/' . $route . ($query ? '?' . http_build_query($query) : '');
            if (PHP_SAPI === 'cli' && isset($GLOBALS['allstat_http_mock']) && is_callable($GLOBALS['allstat_http_mock'])) {
                return ($GLOBALS['allstat_http_mock'])('GET', $shop . $path, $headers, null);
            }
            $response = allstat_delivery_raw_request('GET', ['path' => $base . $path] + $target, $headers, null, ALLSTAT_WOO_TIMEOUT, ALLSTAT_WOO_MAX_BYTES);

            return $response + ['json' => json_decode((string) $response['body'], true)];
        };
        $response = $call($plain);
        if (!$plain && (int) $response['status'] === 404 && !is_array($response['json'] ?? null)) {
            $retry = $call(true);
            if ((int) $retry['status'] !== 404) {
                $plain = true;
                $response = $retry;
            }
        }

        return $response;
    };
}

/** Srozumitelná příčina neúspěšné odpovědi. Text ze serveru se ukazuje jen krátký a bez značek. */
function allstat_woo_error(array $response): string
{
    $status = (int) ($response['status'] ?? 0);
    $code = is_array($response['json'] ?? null) ? (string) ($response['json']['code'] ?? '') : '';
    $server = is_array($response['json'] ?? null) && is_string($response['json']['message'] ?? null) ? mb_substr(trim(strip_tags($response['json']['message'])), 0, 120) : '';

    return match (true) {
        $status === 0 => t('WooCommerce: {detail}', ['detail' => allstat_http_transport_detail($response)]),
        $status >= 300 && $status < 400 => t('WooCommerce: adresa e-shopu přesměrovává jinam (HTTP {status}). Do napojení dej konečnou adresu, třeba s www.', ['status' => $status]),
        $code === 'woocommerce_rest_cannot_view' => t('WooCommerce: klíč nemá právo číst objednávky, nebo server hlavičku Authorization nepředal dál. Klíč musí mít oprávnění Číst a patřit správci obchodu. Když to sedí, požádej hosting o povolení hlavičky Authorization.'),
        $code === 'woocommerce_rest_authentication_error' || $status === 401 => t('WooCommerce: e-shop klíč nepřijal (HTTP {status}). Zkontroluj Consumer key a Consumer secret, případně vytvoř nový klíč.', ['status' => $status]) . ($server !== '' ? ' ' . $server : ''),
        $status === 403 => t('WooCommerce: web požadavek odmítl (HTTP 403). Nejspíš ho zastavila ochrana webu nebo bezpečnostní plugin, povol v něm adresu /wp-json/wc/v3/ pro server AllStatu.'),
        $status === 404 => t('WooCommerce: na téhle adrese není API obchodu (HTTP 404). Zkontroluj adresu, že je WooCommerce zapnutý a že web nemá REST API vypnuté.'),
        $status === 429 || $status === 503 => t('WooCommerce: e-shop je teď přetížený (HTTP {status}), zkusí se to při dalším běhu.', ['status' => $status]),
        $status === 200 => t('WooCommerce: e-shop vrátil něco jiného než objednávky. Obvykle to dělá mezipaměť, ochrana webu nebo výpis chyb PHP v odpovědi.'),
        default => t('WooCommerce: e-shop odpověděl chybou HTTP {status}.', ['status' => $status]) . ($server !== '' ? ' ' . $server : ''),
    };
}

function allstat_woo_test(array $connection, string $secret, array $config): array
{
    try {
        $response = allstat_woo_client($connection, $secret, $config)('orders', ['per_page' => 1, 'status' => 'any', '_fields' => 'id,status']);
    } catch (RuntimeException $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }
    if ((int) $response['status'] !== 200 || !is_array($response['json'] ?? null) || !array_is_list($response['json'])) {
        return ['ok' => false, 'http' => (int) $response['status'], 'message' => allstat_woo_error($response)];
    }
    $total = $response['headers']['x-wp-total'] ?? null;

    return ['ok' => true, 'http' => 200, 'message' => is_numeric($total)
        ? t('WooCommerce odpovídá, klíč platí. Objednávek v obchodě: {count}.', ['count' => allstat_number((int) $total)])
        : t('WooCommerce odpovídá, klíč platí.')];
}

/* ------------------------------------------------------------------------------------------------
 * Stahování
 * ---------------------------------------------------------------------------------------------- */

/** Otisk zákazníka, nebo null: bez e-mailu a po vymazání osobních údajů zákazníka neznáme. */
function allstat_woo_customer_ref(string $salt, int $connectionId, string $email): ?string
{
    $email = mb_strtolower(trim($email), 'UTF-8');
    if (!str_contains($email, '@') || str_ends_with($email, '@site.invalid') || str_ends_with($email, '.invalid')) {
        return null;
    }

    return substr(hash_hmac('sha256', 'shop-customer|' . $connectionId . '|' . $email, $salt), 0, 32);
}

/** Objednávka z API → řada shop_orders. Null = neukládá se. */
function allstat_woo_order_row(array $order, int $connectionId, string $salt): ?array
{
    $id = (int) ($order['id'] ?? 0);
    $status = mb_substr((string) preg_replace('/^wc-/', '', strtolower((string) ($order['status'] ?? ''))), 0, 30);
    $created = (string) ($order['date_created'] ?? '');
    if ($id <= 0 || $status === '' || in_array($status, ALLSTAT_WOO_SKIP_STATUSES, true) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $created) !== 1) {
        return null;
    }
    $money = static fn (mixed $v): float => is_numeric($v) ? max(-99999999999.0, min(99999999999.0, round((float) $v, 2))) : 0.0;
    $total = $money($order['total'] ?? 0);
    $refunded = 0.0;
    foreach (is_array($order['refunds'] ?? null) ? $order['refunds'] : [] as $refund) {
        $refunded += abs($money($refund['total'] ?? 0));
    }
    // Stav „vráceno“ může obchod nastavit i bez záznamu o vrácení peněz.
    $refunded = $status === 'refunded' ? $total : min($refunded, max(0.0, $total));
    $visit = [];
    foreach (is_array($order['meta_data'] ?? null) ? $order['meta_data'] : [] as $meta) {
        if (is_string($meta['key'] ?? null) && is_string($meta['value'] ?? null)) {
            $visit[$meta['key']] = $meta['value'];
        }
    }
    $slug = static fn (string $v, int $len): string => substr((string) preg_replace('/[^a-z0-9_-]/', '', strtolower($v)), 0, $len);
    $currency = strtoupper((string) ($order['currency'] ?? ''));
    $country = strtoupper((string) ($order['billing']['country'] ?? ''));
    [$sourceType, $sourceName] = allstat_woo_visit_source($slug($visit['_wc_order_attribution_source_type'] ?? '', 20), $visit['_wc_order_attribution_utm_source'] ?? '');

    return [
        'order_ref' => allstat_email_order_ref($salt, $connectionId, 'shop|' . $id),
        'customer_ref' => allstat_woo_customer_ref($salt, $connectionId, (string) ($order['billing']['email'] ?? '')),
        'ordered_at' => str_replace('T', ' ', substr($created, 0, 19)),
        'status' => $status,
        'currency' => preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : '',
        'total' => $total,
        'tax' => $money($order['total_tax'] ?? 0),
        'shipping' => $money($order['shipping_total'] ?? 0),
        'refunded' => $refunded,
        'country' => preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : '',
        'source_type' => $sourceType,
        'source_name' => $sourceName,
        'created_via' => $slug((string) ($order['created_via'] ?? ''), 20),
    ];
}

/**
 * Typ a název zdroje návštěvy. WooCommerce pozná jako vyhledávač hlavně Google, ostatní vede jako odkaz z jiného webu,
 * a stejnou síť pod více adresami (l.facebook.com, m.facebook.com).
 *
 * utm_source si do adresy může napsat kdokoli a některé nástroje do ní dávají i údaje o příjemci. Ukládá se proto jen
 * doména nebo krátký kód bez mezer, nikdy e-mail, delší číslo (telefon) ani token. Viz i allstat_get_woo_period.
 *
 * @return array{0: string, 1: string}
 */
function allstat_woo_visit_source(string $type, string $source): array
{
    $name = (string) preg_replace('/^www\./', '', mb_strtolower(trim($source), 'UTF-8'));
    if ($type === 'typein' || $type === 'admin' || preg_match('/^[a-z0-9][a-z0-9._-]{0,59}$/D', $name) !== 1) {
        return [$type, ''];
    }
    foreach (ALLSTAT_WOO_SOURCES as $key => [, $pattern, $search]) {
        if (preg_match($pattern, $name) === 1) {
            // Z titulní stránky Seznamu se chodí i přes reklamu a zprávy, hledání to není.
            return [$search && $type === 'referral' && $name !== 'seznam.cz' ? 'organic' : $type, $key];
        }
    }
    $isDomain = preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/', $name) === 1;
    if (strlen((string) preg_replace('/\D/', '', $name)) >= 6 || (!$isDomain && (strlen($name) > 30 || preg_match('/(?=[a-z]*\d)[a-z0-9]{16}/', $name) === 1))) {
        return [$type, ''];
    }

    return [$type, $name];
}

/** Uloží stránku objednávek. seen_at dostane každá, i nezměněná: celá kontrola podle něj pozná smazané. */
function allstat_woo_store(PDO $pdo, array $connection, array $rows): int
{
    if (!$rows) {
        return 0;
    }
    $cols = array_keys($rows[0]);
    $params = [];
    foreach ($rows as $row) {
        array_push($params, (int) $connection['domain_id'], (int) $connection['id'], ...array_values($row));
    }
    $update = implode(', ', array_map(static fn (string $c): string => "$c = VALUES($c)", array_diff($cols, ['order_ref'])));
    $statement = $pdo->prepare('INSERT INTO shop_orders (domain_id, connection_id, ' . implode(', ', $cols) . ', seen_at) VALUES '
        . implode(', ', array_fill(0, count($rows), '(' . implode(', ', array_fill(0, count($cols) + 2, '?')) . ', UTC_TIMESTAMP())'))
        . " ON DUPLICATE KEY UPDATE domain_id = VALUES(domain_id), $update, seen_at = UTC_TIMESTAMP()");
    $statement->execute($params);

    return count($rows);
}

function allstat_woo_state_get(PDO $pdo, int $connectionId): array
{
    $state = json_decode((string) allstat_email_setting_get($pdo, 'woocommerce.state.' . $connectionId), true);

    return is_array($state) ? $state : [];
}

function allstat_woo_state_put(PDO $pdo, int $connectionId, array $state): void
{
    allstat_email_setting_put($pdo, 'woocommerce.state.' . $connectionId, (string) json_encode($state));
}

/** Je stažená celá historie? Do té doby nejde poznat nové od stálých a dny bez objednávek nejsou skutečné nuly. */
function allstat_woo_history_ready(PDO $pdo, int $connectionId): bool
{
    return !empty(allstat_woo_state_get($pdo, $connectionId)['synced']);
}

/**
 * Část období, za kterou jsou objednávky stažené celé, takže den bez řádku je skutečná nula: od první objednávky
 * (nejdřív od začátku retence denních metrik) do dne před poslední synchronizací. Null = nic takového.
 *
 * @return ?array{0: string, 1: string}
 */
function allstat_woo_covered_days(PDO $pdo, int $connectionId, string $start, string $end): ?array
{
    $synced = (int) (allstat_woo_state_get($pdo, $connectionId)['synced'] ?? 0);
    $first = (string) (allstat_fetch_one($pdo, 'SELECT DATE(MIN(ordered_at)) AS d FROM shop_orders WHERE connection_id = ?', [$connectionId])['d'] ?? '');
    if ($synced <= 0 || $first === '') {
        return null;
    }
    $from = max($start, $first, allstat_email_retention_start($pdo));
    $to = min($end, (new DateTimeImmutable(date('Y-m-d', $synced)))->modify('-1 day')->format('Y-m-d'));

    return $from <= $to ? [$from, $to] : null;
}

/**
 * Projde objednávky podle čísla od nejstarší a po každé stránce uloží, kde je. Objednávka smazaná během čtení posune
 * ostatní dopředu, proto se stránky o pár kusů překrývají: když stránka začíná až za poslední přečtenou, něco
 * se mohlo přeskočit a čtení se vrátí. Přeskočená by se jinak při celé kontrole smazala jako neexistující.
 * $walk = [offset, first_id, last_id, modified_after?], $seen sbírá otisky přečtených objednávek. Vrací true, když je hotovo, false po vyčerpání času.
 */
function allstat_woo_walk(PDO $pdo, array $connection, callable $client, string $salt, array &$walk, float $deadline, callable $save, array &$seen): bool
{
    $fields = 'id,status,currency,total,total_tax,shipping_total,refunds,date_created,date_created_gmt,created_via,billing.email,billing.country,meta_data';
    for ($first = true; ; $first = false) {
        if (!$first) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            if (!isset($GLOBALS['allstat_http_mock'])) {
                usleep(500000); // e-shop bývá na sdíleném hostingu
            }
        }
        $offset = max(0, (int) $walk['offset']);
        $query = ['per_page' => ALLSTAT_WOO_PER_PAGE, 'offset' => $offset, 'status' => 'any', 'orderby' => 'id', 'order' => 'asc',
            '_fields' => $fields, 'include_meta' => '_wc_order_attribution_source_type,_wc_order_attribution_utm_source'];
        if (!empty($walk['modified_after'])) {
            $query += ['modified_after' => $walk['modified_after'], 'dates_are_gmt' => 'true'];
        }
        $response = $client('orders', $query);
        if ((int) $response['status'] !== 200 || !is_array($response['json'] ?? null) || !array_is_list($response['json'])) {
            throw new RuntimeException(allstat_woo_error($response));
        }
        $orders = array_values(array_filter($response['json'], 'is_array'));
        $ids = array_map(static fn (array $o): int => (int) ($o['id'] ?? 0), $orders);
        $lastId = (int) $walk['last_id'];
        if ($offset > 0 && (!$ids || $ids[0] > $lastId)) {
            $walk['offset'] = max(0, $offset - ALLSTAT_WOO_PER_PAGE);
            $walk['first_id'] = 0;
            $save();
            continue;
        }
        // Posunutá stránka nemůže začínat stejnou objednávkou. Web, který posun ignoruje, by jinak vypadal jako dočtený.
        if ($offset > 0 && $ids[0] === (int) ($walk['first_id'] ?? 0)) {
            throw new RuntimeException(t('WooCommerce: e-shop vrací pořád stejné objednávky. Obvykle to dělá mezipaměť nebo plugin, který upravuje API. Vyřaď z mezipaměti adresu /wp-json/wc/v3/.'));
        }
        $rows = [];
        foreach ($orders as $order) {
            $row = allstat_woo_order_row($order, (int) $connection['id'], $salt);
            if ($row !== null) {
                $rows[$row['order_ref']] = $row;
                $seen[$row['order_ref']] = true;
            }
        }
        allstat_woo_store($pdo, $connection, array_values($rows));
        $total = $response['headers']['x-wp-total'] ?? null;
        if (!$ids || (is_numeric($total) ? $offset + count($ids) >= (int) $total : count($ids) < ALLSTAT_WOO_PER_PAGE)) {
            return true;
        }
        $walk['first_id'] = $ids[0];
        $walk['last_id'] = max($lastId, ...$ids);
        $walk['offset'] = $offset + max(1, count($ids) - ALLSTAT_WOO_PAGE_OVERLAP);
        $save();
    }
}

/**
 * Synchronizace: poprvé celá historie (po částech, pokračuje další běh), pak jen změněné objednávky a jednou
 * za ALLSTAT_WOO_FULL_DAYS znovu všechno. Běží pod zámkem napojení (allstat_email_locked).
 */
function allstat_engine_woocommerce(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $connectionId = (int) $connection['id'];
    $client = allstat_woo_client($connection, $token, $config);
    $salt = allstat_email_order_salt($config);
    $state = allstat_woo_state_get($pdo, $connectionId);
    $deadline = microtime(true) + allstat_email_time_budget();
    $save = static function () use ($pdo, $connectionId, &$state): void { allstat_woo_state_put($pdo, $connectionId, $state); };
    $dbNow = static fn (): string => (string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
    $seen = [];
    $removed = 0;
    $note = '';
    $done = true;
    $begin = static fn (string $modified = ''): array => ['offset' => 0, 'last_id' => 0, 'started' => time(), 'started_db' => $dbNow(), 'format' => ALLSTAT_WOO_FORMAT] + ($modified !== '' ? ['modified_after' => $modified] : []);

    if (!empty($state['synced'])) {
        // Nedokončené čtení změn pokračuje tam, kde skončilo, se stejným začátkem.
        $state['changes'] ??= $begin(gmdate('Y-m-d\TH:i:s', (int) $state['synced'] - ALLSTAT_WOO_OVERLAP));
        $done = allstat_woo_walk($pdo, $connection, $client, $salt, $state['changes'], $deadline, $save, $seen);
        if ($done) {
            $state['synced'] = (int) $state['changes']['started'];
            unset($state['changes']);
            $save();
        }
    }
    if ($done && (empty($state['synced']) || isset($state['full']) || (int) ($state['format'] ?? 1) < ALLSTAT_WOO_FORMAT || (int) ($state['full_at'] ?? 0) < time() - ALLSTAT_WOO_FULL_DAYS * 86400)) {
        $state['full'] ??= $begin();
        $done = allstat_woo_walk($pdo, $connection, $client, $salt, $state['full'], $deadline, $save, $seen);
        if ($done) {
            [$removed, $note] = allstat_woo_remove_missing($pdo, $connectionId, (string) $state['full']['started_db']);
            $state['full_at'] = time();
            $state['format'] = (int) ($state['full']['format'] ?? 1);
            $state['synced'] = max((int) ($state['synced'] ?? 0), (int) $state['full']['started']);
            unset($state['full']);
            $save();
        }
    }
    // Dokud chybí část historie, nic se nepočítá: nový zákazník by mohl být stálý a nestažené dny by vypadaly jako nulové.
    $written = empty($state['synced']) ? 0 : allstat_woo_rebuild($pdo, $connection);
    $stored = (int) (allstat_fetch_one($pdo, 'SELECT COUNT(*) AS n FROM shop_orders WHERE connection_id = ?', [$connectionId])['n'] ?? 0);

    return [
        'rows' => $written,
        'pending' => $done ? 0 : 1,
        'progress' => count($seen),
        'summary' => sprintf('přečteno %d objednávek, uloženo celkem %d', count($seen), $stored)
            . ($removed > 0 ? sprintf(', %d smazaných v e-shopu odebráno', $removed) : '') . $note
            . ($done ? '' : ', historie se ještě stahuje (doplní další běh)'),
    ];
}

/**
 * Objednávky, které celá kontrola v e-shopu nenašla, tam už nejsou. Když nenašla žádnou nebo jich chybí víc než
 * polovina, jde spíš o chybu (klíč s užším právem, plugin filtrující výpis): nic se nesmaže a poznámka to řekne.
 *
 * @return array{0: int, 1: string}
 */
function allstat_woo_remove_missing(PDO $pdo, int $connectionId, string $startedDb): array
{
    $row = allstat_fetch_one($pdo, 'SELECT COUNT(*) AS n, SUM(seen_at < ?) AS missing FROM shop_orders WHERE connection_id = ?', [$startedDb, $connectionId]);
    $missing = (int) ($row['missing'] ?? 0);
    if ($missing === 0) {
        return [0, ''];
    }
    if ($missing === (int) $row['n'] || ($missing > 20 && $missing * 2 > (int) $row['n'])) {
        return [0, sprintf(', POZOR: e-shop nevrátil %d dřív uložených objednávek, AllStat je nechal', $missing)];
    }
    $statement = $pdo->prepare('DELETE FROM shop_orders WHERE connection_id = ? AND seen_at < ?');
    $statement->execute([$connectionId, $startedDb]);

    return [$statement->rowCount(), ''];
}

/* ------------------------------------------------------------------------------------------------
 * Výpočty po synchronizaci
 * ---------------------------------------------------------------------------------------------- */

/** Hlavní měna obchodu: nejvíc počítaných objednávek. Ukládá se, aby ji znaly cíle a přehledy (allstat_ads_currency). */
function allstat_woo_currency(PDO $pdo, int $connectionId): string
{
    $currency = (string) allstat_email_setting_get($pdo, 'woocommerce.currency.' . $connectionId);

    return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : '';
}

/** Přečísluje nákupy zákazníků, přepíše denní metriky a souhrn zákazníků. Vrací počet zapsaných řad metrik. */
function allstat_woo_rebuild(PDO $pdo, array $connection): int
{
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $paid = allstat_woo_paid_statuses($connection);
    $in = implode(',', array_fill(0, count($paid), '?'));

    $main = allstat_fetch_one($pdo, "SELECT currency, COUNT(*) AS n FROM shop_orders WHERE connection_id = ? AND currency <> '' AND status IN ($in) GROUP BY currency ORDER BY n DESC, currency ASC LIMIT 1", [$connectionId, ...$paid]);
    $currency = (string) ($main['currency'] ?? '');

    $stats = allstat_woo_number_purchases($pdo, $connectionId, $paid, $currency);

    $days = allstat_fetch_all($pdo, "SELECT DATE(ordered_at) AS d, currency, is_paid, purchase_no IS NOT NULL AS known, purchase_no = 1 AS is_new, source_type, status,
            COUNT(*) AS n, SUM(total - refunded) AS revenue, SUM(refunded) AS refunded,
            SUM(CASE WHEN total > 0 THEN (total - tax - shipping) * (total - refunded) / total ELSE 0 END) AS net
        FROM shop_orders WHERE connection_id = ? AND ordered_at >= ? AND (is_paid = 1 OR refunded > 0 OR status IN ('cancelled', 'failed'))
        GROUP BY d, currency, is_paid, known, is_new, source_type, status", [$connectionId, allstat_email_retention_start($pdo)]);
    $metrics = [];
    $add = static function (string $day, string $key, float $value, string $dimension = '') use (&$metrics): void {
        $metrics[$day][$key][$dimension] = ($metrics[$day][$key][$dimension] ?? 0.0) + $value;
    };
    foreach ($days as $r) {
        $day = (string) $r['d'];
        $n = (float) $r['n'];
        $isMain = (string) $r['currency'] === $currency;
        if ($isMain && (float) $r['refunded'] > 0) {
            $add($day, 'refunds', (float) $r['refunded']);
        }
        if ((int) $r['is_paid'] !== 1) {
            if (in_array((string) $r['status'], ['cancelled', 'failed'], true)) {
                $add($day, (string) $r['status'] . '_orders', $n);
            }
            continue;
        }
        $add($day, 'orders', $n);
        $add($day, 'orders_currency', $n, (string) $r['currency'] !== '' ? (string) $r['currency'] : '?');
        $add($day, 'orders_source', $n, (string) $r['source_type'] !== '' ? (string) $r['source_type'] : 'unknown');
        $add($day, 'revenue', (float) $r['revenue'], $isMain ? '' : ((string) $r['currency'] !== '' ? (string) $r['currency'] : '?'));
        if ($isMain) {
            $add($day, 'revenue_net', (float) $r['net']);
        }
        if ((int) $r['known'] === 1) {
            $new = (int) $r['is_new'] === 1;
            $add($day, $new ? 'new_customers' : 'returning_orders', $n);
            if ($isMain) {
                $add($day, $new ? 'new_revenue' : 'returning_revenue', (float) $r['revenue']);
            }
        }
    }

    $stmt = allstat_pm_statement($pdo);
    $written = 0;
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM provider_metrics_daily WHERE connection_id = ? AND metric_key IN ('" . implode("','", ALLSTAT_WOO_DAILY_KEYS) . "')")->execute([$connectionId]);
        foreach ($metrics as $day => $keys) {
            foreach ($keys as $key => $values) {
                foreach ($values as $dimension => $value) {
                    $written += allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, (string) $day, $key, round($value, 2), (string) $dimension) ? 1 : 0;
                }
            }
        }
        allstat_email_setting_put($pdo, 'woocommerce.currency.' . $connectionId, $currency);
        allstat_email_setting_put($pdo, 'woocommerce.customers.' . $connectionId, (string) json_encode($stats));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return $written;
}

/**
 * Pořadí nákupů podle zákazníka (is_paid, purchase_no) a souhrn zákazníků za celou dobu. Objednávky jdou z databáze
 * seřazené po zákaznících, skládají se po jednom do průběžných součtů.
 */
function allstat_woo_number_purchases(PDO $pdo, int $connectionId, array $paid, string $currency): array
{
    $in = implode(',', array_fill(0, count($paid), '?'));
    // Plně vrácená objednávka není nákup, ani když obchod nechal stav „dokončeno“.
    $pdo->prepare("UPDATE shop_orders SET is_paid = (status IN ($in) AND (total <= 0 OR refunded < total)) WHERE connection_id = ?")->execute([...$paid, $connectionId]);

    $stats = allstat_woo_stats_begin($currency);
    $updates = [];
    $flush = static function () use ($pdo, &$updates): void {
        foreach ($updates as $no => $ids) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                $pdo->exec('UPDATE shop_orders SET purchase_no = ' . ((int) $no ?: 'NULL') . ' WHERE id IN (' . implode(',', $chunk) . ')');
            }
        }
        $updates = [];
    };
    $statement = $pdo->prepare('SELECT id, customer_ref, is_paid, purchase_no, ordered_at, currency, total - refunded AS value FROM shop_orders WHERE connection_id = ? ORDER BY customer_ref, ordered_at, id');
    $statement->execute([$connectionId]);
    $ref = null;
    $purchases = [];
    while ($r = $statement->fetch(PDO::FETCH_ASSOC)) {
        if ($r['customer_ref'] !== $ref) {
            allstat_woo_stats_customer($stats, $purchases);
            $purchases = [];
            $ref = $r['customer_ref'];
        }
        $no = null;
        if ((int) $r['is_paid'] === 1) {
            if ($ref !== null) {
                $purchases[] = [substr((string) $r['ordered_at'], 0, 10), (string) $r['currency'], (float) $r['value']];
                $no = count($purchases);
            } else {
                $stats['unknown_orders']++;
            }
        }
        if (($r['purchase_no'] === null ? null : (int) $r['purchase_no']) !== $no) {
            $updates[$no ?? 0][] = (int) $r['id'];
        }
    }
    allstat_woo_stats_customer($stats, $purchases);
    $flush();

    return allstat_woo_stats_finish($stats);
}

function allstat_woo_stats_begin(string $currency): array
{
    return ['currency' => $currency, 'as_of' => date('Y-m-d'), 'unknown_orders' => 0, 'customers' => 0, 'repeat' => 0, 'orders' => 0, 'revenue' => 0.0, 'repeat_revenue' => 0.0,
        'frequency' => [], 'gaps' => [], 'all_gaps' => [], 'last' => [], 'spend' => [], 'cohorts' => []];
}

/** Přičte jednoho zákazníka. $purchases = [[den, měna, částka]] od nejstaršího. Peníze jen v hlavní měně. */
function allstat_woo_stats_customer(array &$stats, array $purchases): void
{
    if (!$purchases) {
        return;
    }
    $count = count($purchases);
    $days = array_map(static fn (array $p): int => intdiv((int) strtotime($p[0] . ' UTC'), 86400), $purchases);
    $today = intdiv((int) strtotime($stats['as_of'] . ' UTC'), 86400);
    $own = array_filter($purchases, static fn (array $p): bool => $p[1] === $stats['currency']);
    $spend = array_sum(array_column($own, 2));
    $stats['customers']++;
    $stats['orders'] += $count;
    $stats['revenue'] += $spend;
    $bucket = $count >= 5 ? '5+' : ($count >= 3 ? '3-4' : (string) $count);
    $stats['frequency'][$bucket]['customers'] = ($stats['frequency'][$bucket]['customers'] ?? 0) + 1;
    $stats['frequency'][$bucket]['orders'] = ($stats['frequency'][$bucket]['orders'] ?? 0) + $count;
    $stats['frequency'][$bucket]['revenue'] = ($stats['frequency'][$bucket]['revenue'] ?? 0.0) + $spend;
    if ($count > 1) {
        $stats['repeat']++;
        $stats['repeat_revenue'] += $spend;
        $stats['gaps'][] = $days[1] - $days[0];
        for ($i = 1; $i < $count; $i++) {
            $stats['all_gaps'][] = $days[$i] - $days[$i - 1];
        }
    }
    $stats['last'][] = $today - $days[$count - 1];
    if ($own) {
        $stats['spend'][] = $spend;
    }
    // Skupina podle měsíce prvního nákupu. Útrata jen u zákazníků, kteří začali v hlavní měně.
    $month = substr($purchases[0][0], 0, 7);
    $cohort = $stats['cohorts'][$month] ?? ['customers' => 0, 'repeat' => 0, 'paying' => 0, 'd90' => 0.0, 'd180' => 0.0, 'd365' => 0.0, 'total' => 0.0];
    $cohort['customers']++;
    $cohort['repeat'] += $count > 1 ? 1 : 0;
    if ($purchases[0][1] === $stats['currency']) {
        $cohort['paying']++;
        foreach ($own as $i => $p) {
            foreach ([90, 180, 365] as $limit) {
                if ($days[$i] - $days[0] <= $limit) {
                    $cohort['d' . $limit] += $p[2];
                }
            }
            $cohort['total'] += $p[2];
        }
    }
    $stats['cohorts'][$month] = $cohort;
}

/** Z průběžných součtů souhrn k uložení: podíly, mediány, hranice odchodu a skupiny za poslední tři roky. */
function allstat_woo_stats_finish(array $stats): array
{
    $threshold = count($stats['all_gaps']) >= ALLSTAT_WOO_LAPSED_MIN_SAMPLE ? max(30, (int) round((float) allstat_woo_percentile($stats['all_gaps'], 0.9))) : ALLSTAT_WOO_LAPSED_DEFAULT;
    $safe = static fn (int $customers, ?float $value): ?float => $customers >= ALLSTAT_WOO_MIN_GROUP ? $value : null;
    $frequency = [];
    foreach (['1', '2', '3-4', '5+'] as $bucket) {
        if (isset($stats['frequency'][$bucket])) {
            $frequency[] = ['orders' => $bucket, 'customers' => $stats['frequency'][$bucket]['customers'], 'order_count' => $stats['frequency'][$bucket]['orders'], 'revenue' => $safe($stats['frequency'][$bucket]['customers'], round($stats['frequency'][$bucket]['revenue'], 2))];
        }
    }
    $today = new DateTimeImmutable($stats['as_of']);
    krsort($stats['cohorts']);
    $cohorts = [];
    foreach (array_slice($stats['cohorts'], 0, 36, true) as $month => $c) {
        $row = ['month' => (string) $month, 'customers' => $c['customers'], 'repeat' => $c['repeat'], 'paying' => $c['paying']];
        // Skupina je hotová, až dané dny uplynuly i zákazníkovi z posledního dne měsíce.
        $end = new DateTimeImmutable($month . '-01');
        $age = (int) $end->modify('last day of this month')->diff($today)->format('%r%a');
        foreach ([90, 180, 365] as $limit) {
            $row['d' . $limit] = $age >= $limit && $c['paying'] >= ALLSTAT_WOO_MIN_GROUP ? round($c['d' . $limit] / $c['paying'], 2) : null;
        }
        $row['total'] = $c['paying'] >= ALLSTAT_WOO_MIN_GROUP ? round($c['total'] / $c['paying'], 2) : null;
        $cohorts[] = $row;
    }

    return [
        'as_of' => $stats['as_of'],
        'currency' => $stats['currency'],
        'customers' => $stats['customers'],
        'orders' => $stats['orders'],
        'unknown_orders' => $stats['unknown_orders'],
        'repeat' => $stats['repeat'],
        'revenue' => round($stats['revenue'], 2),
        'repeat_revenue' => $safe($stats['repeat'], round($stats['repeat_revenue'], 2)),
        'spend_avg' => count($stats['spend']) >= ALLSTAT_WOO_MIN_GROUP ? round(array_sum($stats['spend']) / count($stats['spend']), 2) : null,
        'spend_median' => $safe(count($stats['spend']), allstat_woo_percentile($stats['spend'], 0.5)),
        'second_median' => allstat_woo_percentile($stats['gaps'], 0.5),
        'second_p75' => allstat_woo_percentile($stats['gaps'], 0.75),
        'lapsed_after' => $threshold,
        'lapsed_from_data' => count($stats['all_gaps']) >= ALLSTAT_WOO_LAPSED_MIN_SAMPLE,
        'lapsed' => count(array_filter($stats['last'], static fn (int $d): bool => $d > $threshold)),
        'frequency' => $frequency,
        'cohorts' => $cohorts,
    ];
}

/** Percentil s lineární interpolací (0,5 = medián), prázdná řada null. */
function allstat_woo_percentile(array $values, float $p): ?float
{
    if (!$values) {
        return null;
    }
    sort($values);
    $pos = (count($values) - 1) * $p;
    $low = (int) floor($pos);
    $high = (int) ceil($pos);

    return round((float) $values[$low] + ((float) $values[$high] - (float) $values[$low]) * ($pos - $low), 2);
}

/* ------------------------------------------------------------------------------------------------
 * Čtení pro stránku, AI report a konektor
 * ---------------------------------------------------------------------------------------------- */

/** Souhrn zákazníků za celou dobu k poslední synchronizaci, nebo null. */
function allstat_get_woo_customers(PDO $pdo, int $connectionId): ?array
{
    $stats = json_decode((string) allstat_email_setting_get($pdo, 'woocommerce.customers.' . $connectionId), true);

    return is_array($stats) && (int) ($stats['customers'] ?? 0) > 0 ? $stats : null;
}

/**
 * Období v číslech: po měnách objednávky, tržby, vrácení, průměrný a mediánový košík; noví a vracející se.
 * Hlavní měna je první. Prázdné pole měn = žádná počítaná objednávka.
 */
function allstat_get_woo_period(PDO $pdo, int $connectionId, string $start, string $end): array
{
    $main = allstat_woo_currency($pdo, $connectionId);
    $range = [$connectionId, $start . ' 00:00:00', $end . ' 23:59:59'];
    $currencies = [];
    foreach (allstat_fetch_all($pdo, "SELECT currency, CASE WHEN purchase_no IS NULL THEN 'unknown' WHEN purchase_no = 1 THEN 'new' ELSE 'returning' END AS kind, COUNT(*) AS n, SUM(total - refunded) AS revenue,
            SUM(CASE WHEN total > 0 THEN (total - tax - shipping) * (total - refunded) / total ELSE 0 END) AS net
        FROM shop_orders WHERE connection_id = ? AND ordered_at BETWEEN ? AND ? AND is_paid = 1 GROUP BY currency, kind", $range) as $r) {
        $c = &$currencies[(string) $r['currency']];
        $c ??= ['orders' => 0, 'revenue' => 0.0, 'net' => 0.0, 'refunded' => 0.0, 'values' => [], 'new' => 0, 'returning' => 0, 'unknown' => 0, 'new_revenue' => 0.0, 'returning_revenue' => 0.0];
        $c['orders'] += (int) $r['n'];
        $c['revenue'] += (float) $r['revenue'];
        $c['net'] += (float) $r['net'];
        $c[(string) $r['kind']] = (int) $r['n'];
        if ($r['kind'] !== 'unknown') {
            $c[$r['kind'] . '_revenue'] = (float) $r['revenue'];
        }
        unset($c);
    }
    $values = $pdo->prepare('SELECT currency, total - refunded FROM shop_orders WHERE connection_id = ? AND ordered_at BETWEEN ? AND ? AND is_paid = 1');
    $values->execute($range);
    while ($r = $values->fetch(PDO::FETCH_NUM)) {
        $currencies[(string) $r[0]]['values'][] = (float) $r[1];
    }
    // Vrácené peníze i z objednávek vrácených celé, ty se mezi nákupy nepočítají.
    $refunds = [];
    foreach (allstat_fetch_all($pdo, 'SELECT currency, SUM(refunded) AS v FROM shop_orders WHERE connection_id = ? AND ordered_at BETWEEN ? AND ? AND refunded > 0 GROUP BY currency', $range) as $r) {
        $refunds[(string) $r['currency']] = (float) $r['v'];
        if (isset($currencies[(string) $r['currency']])) {
            $currencies[(string) $r['currency']]['refunded'] = (float) $r['v'];
        }
    }
    uksort($currencies, static fn (string $a, string $b): int => [$b === $main, $currencies[$b]['orders']] <=> [$a === $main, $currencies[$a]['orders']]);
    foreach ($currencies as &$c) {
        $c['average'] = $c['revenue'] / $c['orders'];
        $c['median'] = (float) allstat_woo_percentile($c['values'], 0.5);
        $c['baskets'] = allstat_woo_baskets($c['values']);
        unset($c['values']);
    }
    unset($c);
    $statuses = [];
    foreach (allstat_fetch_all($pdo, 'SELECT status, is_paid, COUNT(*) AS n FROM shop_orders WHERE connection_id = ? AND ordered_at BETWEEN ? AND ? GROUP BY status, is_paid ORDER BY is_paid DESC, n DESC, status ASC', $range) as $r) {
        $statuses[] = ['status' => (string) $r['status'], 'paid' => (int) $r['is_paid'] === 1, 'orders' => (int) $r['n']];
    }
    $group = static fn (string $column): array => array_map(static fn (array $r): array => ['key' => (string) $r['k'], 'orders' => (int) $r['n']],
        allstat_fetch_all($pdo, "SELECT $column AS k, COUNT(*) AS n FROM shop_orders WHERE connection_id = ? AND ordered_at BETWEEN ? AND ? AND is_paid = 1 GROUP BY k ORDER BY n DESC, k ASC", $range));

    // Neznámý název se ukáže, až když ho má za celou dobu dost objednávek: ojedinělý může být čísi jméno nebo vzkaz pro AI.
    $shown = array_column(allstat_fetch_all($pdo, "SELECT source_name FROM shop_orders WHERE connection_id = ? AND is_paid = 1 AND source_name <> '' GROUP BY source_name HAVING COUNT(*) >= " . ALLSTAT_WOO_MIN_GROUP, [$connectionId]), 'source_name');
    $names = [];
    foreach (allstat_fetch_all($pdo, 'SELECT source_type, source_name, COUNT(*) AS n FROM shop_orders WHERE connection_id = ? AND ordered_at BETWEEN ? AND ? AND is_paid = 1 GROUP BY source_type, source_name ORDER BY n DESC, source_name ASC, source_type ASC', $range) as $r) {
        $name = (string) $r['source_name'];
        $name = isset(ALLSTAT_WOO_SOURCES[$name]) || in_array($name, $shown, true) ? $name : '';
        $key = $r['source_type'] . '|' . $name;
        $names[$key] ??= ['type' => (string) $r['source_type'], 'name' => $name, 'orders' => 0];
        $names[$key]['orders'] += (int) $r['n'];
    }
    $names = array_values($names);
    usort($names, static fn (array $a, array $b): int => [$b['orders'], $a['name'], $a['type']] <=> [$a['orders'], $b['name'], $b['type']]);

    return [
        'currency' => $main,
        'orders' => array_sum(array_column($currencies, 'orders')),
        'new' => array_sum(array_column($currencies, 'new')),
        'returning' => array_sum(array_column($currencies, 'returning')),
        'unknown' => array_sum(array_column($currencies, 'unknown')),
        'currencies' => $currencies,
        'refunds' => $refunds,
        'statuses' => $statuses,
        'sources' => $group('source_type'),
        'source_names' => $names,
        'countries' => $group('country'),
    ];
}

/**
 * Rozložení košíků: nejvýš šest pásem s kulatými hranicemi podle mediánu obchodu, takže sedí na koruny i na eura.
 * [['from' => float, 'to' => ?float, 'orders' => int, 'revenue' => float]]
 */
function allstat_woo_baskets(array $values): array
{
    $median = (float) allstat_woo_percentile($values, 0.5);
    if ($median <= 0) {
        return [];
    }
    $edges = [0.0];
    foreach ([0.5, 1, 2, 4, 8] as $multiple) {
        $raw = $median * $multiple;
        $unit = 10 ** floor(log10($raw));
        $edge = 0.0;
        foreach ([1, 2, 5, 10] as $step) {
            if (abs($step * $unit - $raw) < abs($edge - $raw)) {
                $edge = $step * $unit;
            }
        }
        if ($edge > end($edges)) {
            $edges[] = (float) $edge;
        }
    }
    $out = [];
    foreach ($edges as $i => $from) {
        $to = $edges[$i + 1] ?? null;
        $in = array_filter($values, static fn (float $v): bool => $v >= $from && ($to === null || $v < $to));
        $out[] = ['from' => $from, 'to' => $to, 'orders' => count($in), 'revenue' => round(array_sum($in), 2)];
    }

    return $out;
}

/** Noví a vracející se po měsících období (nejvýš posledních 24), nejstarší první. Tržby v hlavní měně. */
function allstat_get_woo_months(PDO $pdo, int $connectionId, string $start, string $end): array
{
    $rows = allstat_fetch_all($pdo, "SELECT DATE_FORMAT(ordered_at, '%Y-%m') AS month, COUNT(*) AS orders, SUM(purchase_no = 1) AS new_customers, SUM(purchase_no > 1) AS returning_orders,
            SUM(CASE WHEN currency = ? THEN total - refunded ELSE 0 END) AS revenue,
            SUM(CASE WHEN currency = ? AND purchase_no = 1 THEN total - refunded ELSE 0 END) AS new_revenue,
            SUM(CASE WHEN currency = ? AND purchase_no > 1 THEN total - refunded ELSE 0 END) AS returning_revenue
        FROM shop_orders WHERE connection_id = ? AND ordered_at BETWEEN ? AND ? AND is_paid = 1 GROUP BY month ORDER BY month DESC LIMIT 24",
        [...array_fill(0, 3, allstat_woo_currency($pdo, $connectionId)), $connectionId, $start . ' 00:00:00', $end . ' 23:59:59']);

    $months = [];
    foreach ($rows as $r) {
        $months[(string) $r['month']] = ['month' => (string) $r['month']] + array_map('floatval', $r);
    }
    // Měsíc bez objednávky do tabulky patří, jako nula.
    $covered = allstat_woo_covered_days($pdo, $connectionId, $start, $end);
    for ($month = $covered !== null ? substr($covered[0], 0, 7) : ''; $covered !== null && $month <= substr($covered[1], 0, 7); $month = (new DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m')) {
        $months[$month] ??= ['month' => $month, 'orders' => 0.0, 'new_customers' => 0.0, 'returning_orders' => 0.0, 'revenue' => 0.0, 'new_revenue' => 0.0, 'returning_revenue' => 0.0];
    }
    ksort($months);

    return array_slice(array_values($months), -24);
}

/**
 * Kontrola měření: objednávky z pokladny proti nákupům, které zachytil Google Analytics. Objednávky založené ručně
 * v administraci a obnovená předplatná měření vidět nemůže, proto se počítají zvlášť. Jen měsíce období, ve kterých GA4 pro web měřil.
 * Null = web GA4 nemá, nebo za období není co srovnat.
 */
function allstat_get_woo_measurement(PDO $pdo, int $domainId, int $connectionId, string $start, string $end): ?array
{
    $first = allstat_fetch_one($pdo, 'SELECT MIN(metric_date) AS a, MAX(metric_date) AS b FROM metrics_daily WHERE domain_id = ? AND visits > 0 AND metric_date BETWEEN ? AND ?', [$domainId, $start, $end]);
    if (empty($first['a'])) {
        return null;
    }
    $from = (string) $first['a'];
    $to = min((string) $first['b'], (new DateTimeImmutable('yesterday'))->format('Y-m-d'));
    if ($from > $to) {
        return null;
    }
    // Jen dny, kdy GA4 opravdu měřil: výpadek měření uprostřed období by jinak vypadal jako nezachycené nákupy.
    $measured = 'IN (SELECT metric_date FROM metrics_daily WHERE domain_id = ? AND visits > 0 AND metric_date BETWEEN ? AND ?)';
    $months = [];
    $offline = "created_via IN ('" . implode("','", ALLSTAT_WOO_OFFLINE_VIA) . "')";
    foreach (allstat_fetch_all($pdo, "SELECT DATE_FORMAT(ordered_at, '%Y-%m') AS month, SUM(NOT $offline) AS shop, SUM($offline) AS manual
        FROM shop_orders WHERE connection_id = ? AND is_paid = 1 AND ordered_at BETWEEN ? AND ? AND DATE(ordered_at) $measured GROUP BY month", [$connectionId, $from . ' 00:00:00', $to . ' 23:59:59', $domainId, $from, $to]) as $r) {
        $months[(string) $r['month']] = ['shop' => (int) $r['shop'], 'manual' => (int) $r['manual'], 'ga4' => 0];
    }
    foreach (allstat_fetch_all($pdo, "SELECT DATE_FORMAT(metric_date, '%Y-%m') AS month, SUM(event_count) AS n FROM events_daily WHERE domain_id = ? AND event_name = 'purchase' AND metric_date $measured GROUP BY month", [$domainId, $domainId, $from, $to]) as $r) {
        $months[(string) $r['month']] = ['ga4' => (int) $r['n']] + ($months[(string) $r['month']] ?? ['shop' => 0, 'manual' => 0]);
    }
    if (!$months) {
        return null;
    }
    ksort($months);
    $shop = array_sum(array_column($months, 'shop'));
    $ga4 = array_sum(array_column($months, 'ga4'));

    return ['start' => $from, 'end' => $to, 'shop' => $shop, 'manual' => array_sum(array_column($months, 'manual')), 'ga4' => $ga4,
        'share' => $shop > 0 ? $ga4 / $shop * 100 : null, 'months' => array_map(static fn (string $m, array $r): array => ['month' => $m] + $r, array_keys($months), $months)];
}

/** Název typu zdroje návštěvy, jak ho ukládá WooCommerce k objednávce. */
function allstat_woo_source_label(string $type): string
{
    return match ($type) {
        'organic' => t('Vyhledávače'),
        'referral' => t('Odkazy z jiných webů'),
        'utm' => t('Označené kampaně (UTM)'),
        'typein' => t('Přímý vstup'),
        'admin' => t('Ručně v administraci'),
        'mobile_app' => t('Mobilní aplikace'),
        '' , 'unknown' => t('Nezjištěno'),
        default => $type,
    };
}

function allstat_woo_source_name_label(string $name): string
{
    return ALLSTAT_WOO_SOURCES[$name][0] ?? $name;
}

function allstat_woo_status_label(string $status): string
{
    return match ($status) {
        'pending' => t('Čeká na platbu'),
        'processing' => t('Zpracovává se'),
        'on-hold' => t('Pozastaveno (čeká na převod)'),
        'completed' => t('Dokončeno'),
        'cancelled' => t('Zrušeno'),
        'refunded' => t('Vráceno'),
        'failed' => t('Neúspěšná platba'),
        default => $status,
    };
}

/**
 * Průměrná objednávka a podíl stálých zákazníků za období i po periodách grafu. Průměr dělí tržby hlavní měny jen
 * objednávkami v hlavní měně. $metrics viz allstat_get_provider_view().
 */
function allstat_woo_derived_metrics(PDO $pdo, int $connectionId, string $start, string $end, string $granularity, array $periodKeys, array $metrics): array
{
    $byKey = array_column($metrics, null, 'key');
    if (!isset($byKey['orders'])) {
        return $metrics;
    }
    $orders = [];
    foreach (allstat_fetch_all($pdo, 'SELECT ' . allstat_period_key_sql('metric_date', $granularity) . " AS period_key, SUM(metric_value) AS v FROM provider_metrics_daily
        WHERE connection_id = ? AND metric_date BETWEEN ? AND ? AND metric_key = 'orders_currency' AND dimension = ? GROUP BY period_key", [$connectionId, $start, $end, allstat_woo_currency($pdo, $connectionId)]) as $r) {
        $orders[(string) $r['period_key']] = (float) $r['v'];
    }
    $zero = array_fill(0, count($periodKeys), 0.0);
    $add = static function (string $key, float $total, string $label, array $series) use (&$metrics, $byKey): void {
        $metrics[] = ['key' => $key, 'total' => $total, 'totalLabel' => $label, 'series' => $series] + $byKey['orders'];
    };
    if (array_sum($orders) > 0) {
        $average = (float) ($byKey['revenue']['total'] ?? 0) / array_sum($orders);
        $add('average_order', round($average, 2), allstat_number($average), array_map(static fn (string $pk, ?float $v): ?float => ($orders[$pk] ?? 0) > 0 ? round((float) $v / $orders[$pk], 2) : null, $periodKeys, $byKey['revenue']['series'] ?? $zero));
    }
    $share = static fn (?float $returning, ?float $all): ?float => $all > 0 ? round((float) $returning / $all * 100, 1) : null;
    $total = $share((float) ($byKey['returning_orders']['total'] ?? 0), (float) $byKey['orders']['total']);
    if ($total !== null) {
        $add('returning_share', $total, allstat_percent($total, 0), array_map($share, $byKey['returning_orders']['series'] ?? $zero, $byKey['orders']['series']));
    }

    return $metrics;
}
