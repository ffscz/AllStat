<?php

/**
 * Adresa návštěvníka a HTTPS za reverzní proxy (Cloudflare, nginx před Apachem).
 *
 * Hlavičkám CF-Connecting-IP, X-Forwarded-For a X-Forwarded-Proto se věří jen tehdy, když požadavek přišel přímo
 * z adresy uvedené v config.php: 'security' => ['trusted_proxies' => ['cloudflare', '10.0.0.0/8']]. Bez nastavení
 * platí REMOTE_ADDR a $_SERVER['HTTPS'], takže hlavičku nejde podvrhnout. 'cloudflare' znamená veřejné rozsahy
 * Cloudflare (https://www.cloudflare.com/ips/, stav 12/2026), nestahují se za běhu.
 */

const ALLSTAT_CLOUDFLARE_RANGES = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
    '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
    '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
];

/** Patří adresa do rozsahu (CIDR nebo jedna adresa)? IPv4 i IPv6, IPv4 mapovaná do IPv6 se převede. */
function allstat_ip_in_cidr(string $ip, string $cidr): bool
{
    [$net, $bits] = array_pad(explode('/', trim($cidr), 2), 2, null);
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton((string) $net);
    if ($ipBin === false || $netBin === false) {
        return false;
    }
    if (strlen($ipBin) === 16 && strlen($netBin) === 4 && str_starts_with($ipBin, str_repeat("\0", 10) . "\xff\xff")) {
        $ipBin = substr($ipBin, 12);
    }
    if (strlen($ipBin) !== strlen($netBin)) {
        return false;
    }
    $max = strlen($netBin) * 8;
    if ($bits !== null && !ctype_digit((string) $bits)) {
        return false; // překlep v masce nesmí udělat z rozsahu /0 (každá adresa)
    }
    $bits = $bits === null ? $max : (int) $bits;
    if ($bits > $max) {
        return false;
    }
    $bytes = intdiv($bits, 8);
    if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
        return false;
    }
    $rest = $bits % 8;
    if ($rest === 0) {
        return true;
    }
    $mask = (0xff << (8 - $rest)) & 0xff;

    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
}

/**
 * Rozsahy důvěryhodných proxy z config.php (security.trusted_proxies). Config se načte jen jednou; testy mohou
 * seznam nastavit parametrem.
 *
 * @param list<string>|null $set
 * @return list<string>
 */
function allstat_trusted_proxies(?array $set = null): array
{
    static $ranges = null;

    if ($set !== null) {
        $raw = $set;
    } elseif ($ranges !== null) {
        return $ranges;
    } else {
        $file = dirname(__DIR__) . '/config.php';
        $config = is_file($file) ? (include $file) : [];
        $raw = is_array($config) ? ($config['security']['trusted_proxies'] ?? []) : [];
    }

    $raw = is_string($raw) ? preg_split('/[\s,]+/', $raw) : (is_array($raw) ? $raw : []);
    $ranges = [];
    $GLOBALS['allstat_trust_cloudflare'] = false;
    foreach ($raw as $item) {
        $item = strtolower(trim((string) $item));
        if ($item === 'cloudflare') {
            $GLOBALS['allstat_trust_cloudflare'] = true;
            array_push($ranges, ...ALLSTAT_CLOUDFLARE_RANGES);
        } elseif ($item !== '') {
            $ranges[] = $item;
        }
    }

    return $ranges;
}

function allstat_ip_is_trusted_proxy(string $ip): bool
{
    foreach (allstat_trusted_proxies() as $range) {
        if (allstat_ip_in_cidr($ip, $range)) {
            return true;
        }
    }

    return false;
}

/** Požadavek přišel přímo od Cloudflare a 'cloudflare' je v trusted_proxies: jen pak platí CF-Connecting-IP a CF-Visitor. */
function allstat_request_via_cloudflare(): bool
{
    allstat_trusted_proxies();
    if (empty($GLOBALS['allstat_trust_cloudflare'])) {
        return false;
    }
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    foreach (ALLSTAT_CLOUDFLARE_RANGES as $range) {
        if (allstat_ip_in_cidr($remote, $range)) {
            return true;
        }
    }

    return false;
}

/** Adresa z hlavičky bez portu a hranatých závorek ("198.51.100.30:51234", "[2001:db8::1]:443"); '' když není platná. */
function allstat_forwarded_ip(string $hop): string
{
    $hop = trim($hop);
    if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $hop, $m) === 1) {
        $hop = $m[1];
    } elseif (substr_count($hop, ':') === 1) {
        $hop = explode(':', $hop)[0];
    }

    return filter_var($hop, FILTER_VALIDATE_IP) !== false ? $hop : '';
}

/** Požadavek přišel přímo od důvěryhodné proxy (REMOTE_ADDR je v seznamu). */
function allstat_request_via_trusted_proxy(): bool
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

    return $remote !== '' && allstat_ip_is_trusted_proxy($remote);
}

/**
 * Adresa návštěvníka pro limity pokusů a audit. Za důvěryhodnou proxy CF-Connecting-IP, jinak X-Forwarded-For
 * zprava: první adresa, která sama není důvěryhodná proxy (levější položky si klient může napsat sám).
 */
function allstat_request_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

    if (!allstat_request_via_trusted_proxy()) {
        return $remote;
    }

    // CF-Connecting-IP jen od Cloudflare: jiná proxy (nginx) by hlavičku od klienta předala beze změny.
    if (allstat_request_via_cloudflare()) {
        $cf = allstat_forwarded_ip((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cf !== '') {
            return $cf;
        }
    }

    $chain = array_reverse(array_filter(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))), 'strlen'));
    foreach ($chain as $hop) {
        $hop = allstat_forwarded_ip($hop);
        if ($hop === '') {
            break;
        }
        if (!allstat_ip_is_trusted_proxy($hop)) {
            return $hop;
        }
    }

    return $remote;
}

/** Běží požadavek přes HTTPS? Za důvěryhodnou proxy, která TLS ukončuje, rozhoduje X-Forwarded-Proto nebo CF-Visitor. */
function allstat_is_https(): bool
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off') {
        return true;
    }

    if (!allstat_request_via_trusted_proxy()) {
        return false;
    }

    if (strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https') {
        return true;
    }

    return allstat_request_via_cloudflare() && str_contains(strtolower((string) ($_SERVER['HTTP_CF_VISITOR'] ?? '')), '"scheme":"https"');
}

function allstat_request_scheme(): string
{
    return allstat_is_https() ? 'https' : 'http';
}
