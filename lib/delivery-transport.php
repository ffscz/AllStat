<?php

/**
 * Odeslání jedné zprávy: e-mail přes PHPMailer (lib/vendor/phpmailer, SMTP nebo PHP mail()) a webhook (Teams, Slack,
 * Discord, obecný JSON) přes HTTPS s ochranou proti SSRF. Podobu zprávy pro e-mail (text + jednoduché HTML) a pro
 * jednotlivé služby sestavuje tento soubor ze strukturované zprávy (allstat_notify_normalize_message v lib/delivery.php).
 *
 * Tajemství (heslo SMTP, adresa webhooku) se dešifrují až tady a nikdy nejdou do hlášky ani do logu: chyby se skládají
 * z kroku spojení a odpovědi serveru, adresy se z nich mažou (allstat_delivery_safe_error).
 *
 * Testy (jen příkazová řádka): $GLOBALS['allstat_delivery_mock'] převezme odeslání celé zprávy,
 * $GLOBALS['allstat_dns_mock'] překlad názvu na IP a $GLOBALS['allstat_webhook_http_mock'] samotný HTTP požadavek.
 */

require_once __DIR__ . '/version.php';

/** Limity služeb: Teams 28 KB na zprávu, Discord 4096 znaků popisu (6000 celé embed), Slack 40 000 znaků textu. */
const ALLSTAT_TEAMS_MAX_BYTES = 26000;
const ALLSTAT_DISCORD_MAX_DESCRIPTION = 4000;
const ALLSTAT_SLACK_MAX_CHARS = 35000;
const ALLSTAT_WEBHOOK_MAX_BYTES = 256000;
const ALLSTAT_WEBHOOK_TIMEOUT = 10;
const ALLSTAT_SMTP_TIMEOUT = 15;

/** Hláška bez adres, tokenů a zalomení (do UI, fronty i logu). */
function allstat_delivery_safe_error(string $message): string
{
    $message = mb_scrub($message, 'UTF-8');
    $message = (string) preg_replace('#https?://\S+#i', '[adresa]', $message);
    $message = (string) preg_replace('/(access_token|token|key|secret|sig|code|password|passwd|pwd)=[^&\s]+/i', '$1=…', $message);
    $message = (string) preg_replace('/\s+/u', ' ', $message);

    return mb_substr(trim($message), 0, 300);
}

/* ===================== Text zprávy ===================== */

/** Řádky zprávy jako prostý text (e-mail, obecný JSON). */
function allstat_delivery_plain_text(array $message, string $footer): string
{
    $out = [$message['title'], str_repeat('=', min(60, max(3, mb_strlen($message['title']))))];
    if ($message['intro'] !== '') {
        $out[] = '';
        $out[] = $message['intro'];
    }
    foreach ($message['sections'] as $section) {
        $out[] = '';
        if ($section['heading'] !== '') {
            $out[] = $section['heading'];
        }
        foreach ($section['lines'] as $line) {
            $out[] = '– ' . $line;
        }
    }
    if ($message['link']) {
        $out[] = '';
        $out[] = $message['link']['label'] . ': ' . $message['link']['url'];
    }
    $out[] = '';
    $out[] = '-- ';
    $out[] = $footer;

    return implode("\n", $out) . "\n";
}

/** Jednoduché HTML e-mailu: tabulky a inline styly (poštovní klienti), všechen text escapovaný. */
function allstat_delivery_email_html(array $message, string $footer): string
{
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    $font = 'font-family:Arial,Helvetica,sans-serif;';
    $html = '<h1 style="margin:0 0 12px;' . $font . 'font-size:20px;line-height:28px;color:#18181b;">' . $e($message['title']) . '</h1>';
    if ($message['intro'] !== '') {
        $html .= '<p style="margin:0 0 16px;">' . nl2br($e($message['intro']), false) . '</p>';
    }
    foreach ($message['sections'] as $section) {
        if ($section['heading'] !== '') {
            $html .= '<h2 style="margin:20px 0 8px;' . $font . 'font-size:16px;line-height:22px;color:#18181b;">' . $e($section['heading']) . '</h2>';
        }
        foreach ($section['lines'] as $line) {
            $html .= '<p style="margin:0 0 6px;padding-left:14px;text-indent:-14px;">– ' . nl2br($e($line), false) . '</p>';
        }
    }
    if ($message['link']) {
        $html .= '<p style="margin:24px 0 0;"><a href="' . $e($message['link']['url']) . '" style="display:inline-block;padding:10px 16px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold;">' . $e($message['link']['label']) . '</a></p>';
    }

    return '<!doctype html><html lang="' . $e(allstat_locale()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="light"><title>' . $e($message['subject']) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f4f5;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f5;"><tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border:1px solid #e4e4e7;border-radius:8px;">'
        . '<tr><td style="padding:24px;' . $font . 'font-size:15px;line-height:22px;color:#18181b;">' . $html . '</td></tr>'
        . '<tr><td style="padding:16px 24px;border-top:1px solid #e4e4e7;' . $font . 'font-size:12px;line-height:18px;color:#71717a;">' . $e($footer) . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/**
 * Zkrátí zprávu na prvních $keep řádků (napříč oddíly) s poznámkou, že celá je v AllStatu.
 */
function allstat_delivery_truncate(array $message, int $keep): array
{
    $left = $keep;
    $sections = [];
    foreach ($message['sections'] as $section) {
        if ($left <= 0) {
            break;
        }
        $lines = array_slice($section['lines'], 0, $left);
        $left -= count($lines);
        $sections[] = ['heading' => $section['heading'], 'lines' => $lines];
    }
    $sections[] = ['heading' => '', 'lines' => [t('Zpráva je zkrácená, celá je v AllStatu.')]];
    $message['sections'] = $sections;
    if ($keep === 0) {
        $message['intro'] = mb_substr($message['intro'], 0, 500);
    }

    return $message;
}

/**
 * Sestaví payload a zkrátí zprávu tak, aby se vešla do limitu služby (binární hledání počtu řádků).
 *
 * @param callable(array): string $build
 * @param callable(string, array): bool $fits
 */
function allstat_delivery_fit(array $message, callable $build, callable $fits): string
{
    $payload = $build($message);
    if ($fits($payload, $message)) {
        return $payload;
    }
    $total = array_sum(array_map(static fn (array $s): int => count($s['lines']), $message['sections']));
    $best = null;
    for ($lo = 0, $hi = $total; $lo <= $hi;) {
        $mid = intdiv($lo + $hi, 2);
        $candidate = allstat_delivery_truncate($message, $mid);
        $built = $build($candidate);
        if ($fits($built, $candidate)) {
            $best = $built;
            $lo = $mid + 1;
        } else {
            $hi = $mid - 1;
        }
    }

    return $best ?? $build(allstat_delivery_truncate($message, 0));
}

/* ===================== Podoba pro služby ===================== */

/**
 * JSON pro webhook podle typu profilu.
 */
function allstat_delivery_webhook_payload(string $kind, array $message, string $footer, string $type): string
{
    $json = static fn (array $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

    return match ($kind) {
        'teams' => allstat_delivery_fit($message, static fn (array $m): string => $json(allstat_delivery_teams_card($m, $footer)), static fn (string $p): bool => strlen($p) <= ALLSTAT_TEAMS_MAX_BYTES),
        'slack' => allstat_delivery_fit($message, static fn (array $m): string => $json(['text' => allstat_delivery_slack_text($m, $footer), 'unfurl_links' => false, 'unfurl_media' => false]),
            static fn (string $p, array $m): bool => mb_strlen(allstat_delivery_slack_text($m, $footer)) <= ALLSTAT_SLACK_MAX_CHARS),
        'discord' => allstat_delivery_fit($message, static fn (array $m): string => $json(allstat_delivery_discord_body($m, $footer)),
            static fn (string $p, array $m): bool => mb_strlen(allstat_delivery_discord_description($m)) <= ALLSTAT_DISCORD_MAX_DESCRIPTION),
        default => allstat_delivery_fit($message, static fn (array $m): string => $json([
            'source' => 'AllStat',
            'type' => $type,
            'subject' => $m['subject'],
            'title' => $m['title'],
            'intro' => $m['intro'],
            'sections' => $m['sections'],
            'link' => $m['link'],
            'domains' => array_map(static fn (array $d): array => ['id' => (int) $d['id'], 'name' => (string) $d['name'], 'url' => (string) $d['url']], $m['domains'] ?? []),
            'text' => allstat_delivery_plain_text($m, $footer),
            'sent_at' => (new DateTimeImmutable('now'))->format(DATE_ATOM),
        ]), static fn (string $p): bool => strlen($p) <= ALLSTAT_WEBHOOK_MAX_BYTES),
    };
}

/**
 * Microsoft Teams přes Workflows (Power Automate, šablona „Send webhook alerts to a channel“): obálka type=message
 * s Adaptive Card. Konektory Office 365 Microsoft vypnul v květnu 2026.
 */
function allstat_delivery_teams_card(array $message, string $footer): array
{
    // TextBlock vykresluje markdown: "](" rozdělí neviditelná mezera, aby text od třetích stran nevložil odkaz.
    $md = static fn (string $v): string => str_replace('](', "]\u{200B}(", $v);
    $body = [['type' => 'TextBlock', 'text' => $md($message['title']), 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true]];
    if ($message['intro'] !== '') {
        $body[] = ['type' => 'TextBlock', 'text' => $md($message['intro']), 'wrap' => true];
    }
    foreach ($message['sections'] as $section) {
        if ($section['heading'] !== '') {
            $body[] = ['type' => 'TextBlock', 'text' => $md($section['heading']), 'weight' => 'Bolder', 'wrap' => true, 'spacing' => 'Medium'];
        }
        foreach ($section['lines'] as $line) {
            $body[] = ['type' => 'TextBlock', 'text' => '– ' . $md($line), 'wrap' => true, 'spacing' => 'Small'];
        }
    }
    $body[] = ['type' => 'TextBlock', 'text' => $footer, 'wrap' => true, 'size' => 'Small', 'isSubtle' => true, 'spacing' => 'Large'];
    $card = [
        '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
        'type' => 'AdaptiveCard',
        'version' => '1.2',
        'msteams' => ['width' => 'Full'],
        'body' => $body,
    ];
    if ($message['link']) {
        $card['actions'] = [['type' => 'Action.OpenUrl', 'title' => $message['link']['label'], 'url' => $message['link']['url']]];
    }

    return ['type' => 'message', 'attachments' => [['contentType' => 'application/vnd.microsoft.card.adaptive', 'contentUrl' => null, 'content' => $card]]];
}

/** Slack (mrkdwn): &, < a > escapované, takže text nemůže vložit odkaz ani zmínku (@channel). */
function allstat_delivery_slack_text(array $message, string $footer): string
{
    $e = static fn (string $v): string => strtr($v, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    $out = ['*' . $e($message['title']) . '*'];
    if ($message['intro'] !== '') {
        $out[] = $e($message['intro']);
    }
    foreach ($message['sections'] as $section) {
        $out[] = '';
        if ($section['heading'] !== '') {
            $out[] = '*' . $e($section['heading']) . '*';
        }
        foreach ($section['lines'] as $line) {
            $out[] = '– ' . $e($line);
        }
    }
    if ($message['link']) {
        $out[] = '';
        $out[] = '<' . $e($message['link']['url']) . '|' . strtr($e($message['link']['label']), ['|' => '/']) . '>';
    }
    $out[] = '';
    $out[] = '_' . $e($footer) . '_';

    return implode("\n", $out);
}

/** Discord: markdown znaky v textu escapované, zmínky vypnuté (allowed_mentions), embed s nadpisem a odkazem. */
function allstat_delivery_discord_escape(string $value): string
{
    return (string) preg_replace('/([\\\\*_~`|>#\[\]()-])/', '\\\\$1', $value);
}

function allstat_delivery_discord_description(array $message): string
{
    $out = [];
    if ($message['intro'] !== '') {
        $out[] = allstat_delivery_discord_escape($message['intro']);
    }
    foreach ($message['sections'] as $section) {
        $out[] = '';
        if ($section['heading'] !== '') {
            $out[] = '**' . allstat_delivery_discord_escape($section['heading']) . '**';
        }
        foreach ($section['lines'] as $line) {
            $out[] = '– ' . allstat_delivery_discord_escape($line);
        }
    }

    return trim(implode("\n", $out));
}

function allstat_delivery_discord_body(array $message, string $footer): array
{
    $embed = ['title' => mb_substr($message['title'], 0, 250), 'description' => allstat_delivery_discord_description($message), 'footer' => ['text' => mb_substr($footer, 0, 2000)]];
    if ($message['link']) {
        $embed['url'] = $message['link']['url'];
    }

    return ['username' => 'AllStat', 'allowed_mentions' => ['parse' => []], 'embeds' => [$embed]];
}

/* ===================== Webhook: adresa a SSRF ===================== */

/** Lokální adresy webhooků jen pro testy: config.php ['delivery']['allow_local_webhooks'] = true (výchozí vypnuto). */
function allstat_webhook_allow_local(array $config): bool
{
    return ($config['delivery']['allow_local_webhooks'] ?? false) === true;
}

/** Je adresa veřejná (ne soukromá, místní, rezervovaná, dokumentační ani přemapovaná)? IPv4 i IPv6. */
function allstat_delivery_ip_is_public(string $ip): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    $blocked = strlen($bin) === 4
        ? ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
            '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4']
        : ['::/128', '::1/128', '::ffff:0:0/96', '::ffff:0:0:0/96', '::/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16',
            '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8'];
    foreach ($blocked as $cidr) {
        [$net, $bits] = explode('/', $cidr);
        $netBin = inet_pton($net);
        if (strlen($netBin) !== strlen($bin)) {
            continue;
        }
        $bytes = intdiv((int) $bits, 8);
        $rest = (int) $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            continue;
        }
        if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
            return false;
        }
    }

    return true;
}

/** Porty, na které AllStat posílá e-maily přes SMTP (25, 465 SSL, 587 STARTTLS, 2525 náhradní). */
const ALLSTAT_SMTP_PORTS = [25, 465, 587, 2525];

/**
 * Smí AllStat na tento server SMTP? Mailserver na stejném stroji (localhost, 127.0.0.1, ::1) ano, jinak jen veřejné
 * adresy: profil SMTP nesmí sloužit k sondování vnitřní sítě hostingu. S $resolve se kontrolují i adresy z DNS
 * (při odeslání); při uložení jen literál IP a místní názvy. Vrací chybovou hlášku, nebo null.
 */
function allstat_delivery_smtp_host_error(string $host, bool $resolve = false): ?string
{
    $host = strtolower(trim($host, '[] '));
    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return null;
    }
    $error = t('Server SMTP vede do soukromé nebo místní sítě. AllStat se k němu z bezpečnostních důvodů nepřipojí (výjimka je jen localhost).');
    $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (($isIp && !allstat_delivery_ip_is_public($host)) || (!$isIp && allstat_delivery_local_name($host))) {
        return $error;
    }
    if ($resolve && !$isIp) {
        $ips = allstat_delivery_resolve($host);
        $loopback = static fn (string $ip): bool => str_starts_with($ip, '127.') || $ip === '::1';
        // Název, který server překládá jen na sebe (mail.domena.cz v /etc/hosts), je totéž co localhost.
        if ($ips !== [] && count(array_filter($ips, $loopback)) === count($ips)) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!allstat_delivery_ip_is_public($ip)) {
                return $error;
            }
        }
    }

    return null;
}

/** IP adresy názvu (A i AAAA). Literál IP vrátí sám sebe. */
function allstat_delivery_resolve(string $host): array
{
    $host = trim($host, '[]');
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return [$host];
    }
    if (PHP_SAPI === 'cli' && isset($GLOBALS['allstat_dns_mock']) && is_callable($GLOBALS['allstat_dns_mock'])) {
        return array_values(($GLOBALS['allstat_dns_mock'])($host));
    }
    $ips = [];
    $records = function_exists('dns_get_record') ? @dns_get_record($host, DNS_A | DNS_AAAA) : false;
    foreach (is_array($records) ? $records : [] as $record) {
        $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip !== '') {
            $ips[] = $ip;
        }
    }
    foreach (@gethostbynamel($host) ?: [] as $ip) {
        $ips[] = $ip;
    }

    return array_values(array_unique($ips));
}

/** Název, který je místní sám od sebe (bez DNS). */
function allstat_delivery_local_name(string $host): bool
{
    return $host === 'localhost' || preg_match('/\.(localhost|local|internal|lan|home\.arpa|intranet|corp)$/', $host) === 1 || !str_contains($host, '.');
}

/**
 * Kontrola adresy webhooku při uložení profilu (bez sítě): jen https, bez jména a hesla v adrese, ne místní adresa
 * ani literál soukromé IP. Překlad názvu a kontrola IP proběhne znovu při každém odeslání (allstat_webhook_target).
 */
function allstat_webhook_url_error(string $url, string $kind, array $config): ?string
{
    if (strlen($url) > 2000 || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1) {
        return t('Adresa webhooku není platná.');
    }
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
    $allowLocal = allstat_webhook_allow_local($config);
    if (!is_array($parts) || $host === '') {
        return t('Adresa webhooku není platná.');
    }
    if ($scheme !== 'https' && !($allowLocal && $scheme === 'http')) {
        return t('Adresa webhooku musí začínat https://.');
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return t('Adresa webhooku nesmí obsahovat jméno ani heslo.');
    }
    if (!$allowLocal) {
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (($isIp && !allstat_delivery_ip_is_public($host)) || (!$isIp && allstat_delivery_local_name($host))) {
            return t('Adresa webhooku vede do soukromé nebo místní sítě. AllStat ji z bezpečnostních důvodů nevolá.');
        }
    }
    if ($kind === 'teams' && preg_match('/(^|\.)(webhook\.office\.com|outlook\.office\.com|outlook\.office365\.com)$/', $host) === 1) {
        return t('To je adresa starého konektoru Office 365, který Microsoft v květnu 2026 vypnul. V Teams vytvoř webhook v aplikaci Workflows (šablona „Send webhook alerts to a channel“) a vlož jeho adresu.');
    }

    return null;
}

/**
 * Cíl požadavku: adresa zkontrolovaná jako při uložení, název přeložený na IP a všechny IP veřejné (jinak odmítnout).
 * Spojení pak jde přímo na zvolenou IP (allstat_webhook_raw_post), takže DNS nejde mezi kontrolou a spojením podvrhnout.
 *
 * @return array{ok: bool, error?: string, retry?: bool, scheme?: string, host?: string, port?: int, path?: string, ip?: string}
 */
function allstat_webhook_target(string $url, array $config): array
{
    $error = allstat_webhook_url_error($url, 'webhook', $config);
    if ($error !== null) {
        return ['ok' => false, 'error' => $error, 'retry' => false];
    }
    $parts = parse_url($url);
    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower(trim((string) $parts['host'], '[]'));
    $ips = allstat_delivery_resolve($host);
    if (!$ips) {
        return ['ok' => false, 'error' => t('Název serveru webhooku {host} se nepodařilo přeložit (DNS).', ['host' => $host]), 'retry' => true];
    }
    if (!allstat_webhook_allow_local($config)) {
        foreach ($ips as $ip) {
            if (!allstat_delivery_ip_is_public($ip)) {
                return ['ok' => false, 'error' => t('Adresa webhooku vede do soukromé nebo místní sítě. AllStat ji z bezpečnostních důvodů nevolá.'), 'retry' => false];
            }
        }
    }
    $v4 = array_values(array_filter($ips, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
    $path = (string) ($parts['path'] ?? '/');
    $path = ($path === '' ? '/' : $path) . (isset($parts['query']) ? '?' . $parts['query'] : '');

    return [
        'ok' => true,
        'scheme' => $scheme,
        'host' => $host,
        'port' => (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)),
        'path' => $path,
        'ip' => $v4[0] ?? $ips[0],
    ];
}

/**
 * HTTP POST na zvolenou IP s ověřením certifikátu pro původní název (SNI, peer_name). Bez automatického přesměrování,
 * odpověď nejvýš 64 KB.
 *
 * @return array{status: int, headers: array<string, string>, body: string, error: string}
 */
function allstat_webhook_raw_post(array $target, string $body, int $timeout): array
{
    if (PHP_SAPI === 'cli' && isset($GLOBALS['allstat_webhook_http_mock']) && is_callable($GLOBALS['allstat_webhook_http_mock'])) {
        return ($GLOBALS['allstat_webhook_http_mock'])($target, $body);
    }

    return allstat_delivery_raw_request('POST', $target, ['Content-Type' => 'application/json; charset=utf-8', 'Accept' => 'application/json, text/plain, */*'], $body, $timeout, 65536);
}

/**
 * HTTP požadavek na IP z $target (scheme, host, port, path, ip) bez přesměrování; odpověď nejvýš $maxBytes, delší se
 * ořízne. $headers = [název => hodnota] navíc k Host a User-Agent.
 *
 * @return array{status: int, headers: array<string, string>, body: string, error: string}
 */
function allstat_delivery_raw_request(string $method, array $target, array $headers, ?string $body, int $timeout, int $maxBytes): array
{
    $ip = (string) $target['ip'];
    $ipHost = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    $defaultPort = $target['scheme'] === 'https' ? 443 : 80;
    $hostHeader = $target['host'] . ((int) $target['port'] !== $defaultPort ? ':' . (int) $target['port'] : '');
    $version = function_exists('allstat_app_version') ? (string) allstat_app_version() : '';
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", ['Host: ' . $hostHeader, ...array_map(static fn (string $k, string $v): string => $k . ': ' . $v, array_keys($headers), $headers), 'User-Agent: AllStat' . ($version !== '' ? '/' . $version : ''), 'Connection: close']),
            'content' => (string) $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'protocol_version' => 1.1,
        ],
        'ssl' => [
            'peer_name' => $target['host'],
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
            'disable_compression' => true,
        ],
    ]);
    error_clear_last();
    $handle = @fopen($target['scheme'] . '://' . $ipHost . ':' . (int) $target['port'] . $target['path'], 'rb', false, $context);
    if ($handle === false) {
        $last = error_get_last();

        return ['status' => 0, 'headers' => [], 'body' => '', 'error' => allstat_delivery_safe_error((string) preg_replace('/^fopen\(.*?\):\s*/s', '', (string) ($last['message'] ?? '')))];
    }
    $meta = stream_get_meta_data($handle);
    // Celková lhůta na tělo odpovědi: server, který odpověď pomalu kape, nesmí držet cron a zámek fronty.
    $deadline = microtime(true) + $timeout;
    $response = '';
    while (!feof($handle) && strlen($response) < $maxBytes && ($left = $deadline - microtime(true)) > 0) {
        stream_set_timeout($handle, max(1, (int) ceil($left)));
        $chunk = fread($handle, 8192);
        if ($chunk === false || ($chunk === '' && !empty(stream_get_meta_data($handle)['timed_out']))) {
            break;
        }
        if ($chunk === '') {
            usleep(50000); // TLS záznam bez dat: netočit se naprázdno
        }
        $response .= $chunk;
    }
    $response = substr($response, 0, $maxBytes);
    fclose($handle);
    $status = 0;
    $headers = [];
    foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m)) {
            $status = (int) $m[1];
            $headers = [];
        } elseif (str_contains((string) $line, ':')) {
            [$name, $value] = explode(':', (string) $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    return ['status' => $status, 'headers' => $headers, 'body' => $response, 'error' => ''];
}

/**
 * POST JSON na webhook: kontrola SSRF před každým spojením, přesměrování jen 307 a 308 (zachovají POST) a nejvýš 3,
 * každé znovu zkontrolované. Hlášky nikdy neobsahují adresu (je to tajemství).
 *
 * @return array{ok: bool, error: string, retry: bool, retry_after?: int, status?: int}
 */
function allstat_webhook_post(string $url, string $body, array $config): array
{
    for ($hop = 0; $hop <= 3; $hop++) {
        $target = allstat_webhook_target($url, $config);
        if (!$target['ok']) {
            return ['ok' => false, 'error' => (string) $target['error'], 'retry' => (bool) ($target['retry'] ?? false)];
        }
        $response = allstat_webhook_raw_post($target, $body, ALLSTAT_WEBHOOK_TIMEOUT);
        $status = (int) $response['status'];
        if (in_array($status, [307, 308], true) && ($location = trim((string) ($response['headers']['location'] ?? ''))) !== '') {
            if ($hop === 3) {
                break;
            }
            $url = allstat_webhook_resolve_location($url, $location);
            continue;
        }

        return allstat_webhook_classify($status, $response, (string) $target['host']);
    }

    return ['ok' => false, 'error' => t('Webhook přesměrovává příliš mnohokrát.'), 'retry' => false];
}

/** Absolutní adresa z hlavičky Location (i relativní). */
function allstat_webhook_resolve_location(string $base, string $location): string
{
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
        return $location;
    }
    $parts = parse_url($base);
    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (str_starts_with($location, '//')) {
        return $parts['scheme'] . ':' . $location;
    }
    if (str_starts_with($location, '/')) {
        return $origin . $location;
    }
    if (str_starts_with($location, '?')) {
        return $origin . (string) ($parts['path'] ?? '/') . $location;
    }
    $dir = (string) preg_replace('#/[^/]*$#', '/', (string) ($parts['path'] ?? '/'));

    return $origin . ($dir === '' ? '/' : $dir) . $location;
}

/** Výsledek odpovědi webhooku: co zkusit znovu (429, 5xx, bez spojení) a co ne (špatná nebo zrušená adresa). */
function allstat_webhook_classify(int $status, array $response, string $host): array
{
    $snippet = allstat_delivery_safe_error(strip_tags(mb_substr((string) $response['body'], 0, 400)));
    $snippet = mb_substr($snippet, 0, 160);
    if ($status >= 200 && $status < 300) {
        // Starší brány Teams vracely 200 s textem chyby v těle.
        if (str_contains((string) $response['body'], 'returned HTTP error 429')) {
            return ['ok' => false, 'error' => t('Služba zprávu odmítla kvůli limitu (HTTP 429), zkusí se znovu později.'), 'retry' => true, 'retry_after' => 600, 'status' => 429];
        }

        return ['ok' => true, 'error' => '', 'retry' => false, 'status' => $status];
    }
    if ($status === 0) {
        $reason = trim((string) $response['error']);

        return ['ok' => false, 'error' => t('Spojení s {host} se nenavázalo: {reason}', ['host' => $host, 'reason' => $reason !== '' ? $reason : t('server neodpověděl včas')]), 'retry' => true, 'status' => 0];
    }
    if ($status === 429) {
        $after = (int) ($response['headers']['retry-after'] ?? 0);

        return ['ok' => false, 'error' => t('Služba zprávu odmítla kvůli limitu (HTTP 429), zkusí se znovu později.'), 'retry' => true, 'retry_after' => max(60, min(86400, $after)), 'status' => 429];
    }
    if ($status >= 500) {
        return ['ok' => false, 'error' => t('Služba {host} má potíže (HTTP {status}), zkusí se znovu později.', ['host' => $host, 'status' => $status]) . ($snippet !== '' ? ' ' . $snippet : ''), 'retry' => true, 'status' => $status];
    }
    if ($status >= 300 && $status < 400) {
        return ['ok' => false, 'error' => t('Webhook přesměrovává jinam (HTTP {status}). Zkontroluj adresu webhooku.', ['status' => $status]), 'retry' => false, 'status' => $status];
    }
    $text = match (true) {
        in_array($status, [404, 410], true) => t('Webhook neexistuje (HTTP {status}), nejspíš byl smazán nebo vypnutý. Vytvoř nový a vlož jeho adresu.', ['status' => $status]),
        in_array($status, [401, 403], true) => t('Služba odmítla přístup (HTTP {status}): adresa webhooku je neplatná nebo zrušená.', ['status' => $status]),
        $status === 413 => t('Zpráva je pro službu příliš velká (HTTP 413).'),
        default => t('Služba zprávu odmítla (HTTP {status}).', ['status' => $status]),
    };

    return ['ok' => false, 'error' => $text . ($snippet !== '' ? ' ' . $snippet : ''), 'retry' => false, 'status' => $status];
}

/**
 * Odešle zprávu do webhooku profilu.
 *
 * @return array{ok: bool, error: string, retry: bool, retry_after?: int}
 */
function allstat_delivery_send_webhook(array $config, array $profile, array $message, string $footer, string $type): array
{
    $url = allstat_decrypt_secret($profile['webhook_url_enc'] ?? null, $config);
    if ($url === null || $url === '') {
        return ['ok' => false, 'error' => t('Adresu webhooku nejde dešifrovat (změnil se šifrovací klíč?). Vlož ji v profilu znovu.'), 'retry' => false];
    }
    $payload = allstat_delivery_webhook_payload((string) $profile['kind'], $message, $footer, $type);
    if (PHP_SAPI === 'cli' && isset($GLOBALS['allstat_delivery_mock']) && is_callable($GLOBALS['allstat_delivery_mock'])) {
        return ($GLOBALS['allstat_delivery_mock'])($profile, ['channel' => 'webhook', 'url' => $url, 'body' => $payload]);
    }

    return allstat_webhook_post($url, $payload, $config);
}

/* ===================== E-mail ===================== */

function allstat_delivery_load_phpmailer(): void
{
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false)) {
        $dir = __DIR__ . '/vendor/phpmailer/src/';
        require_once $dir . 'Exception.php';
        require_once $dir . 'PHPMailer.php';
        require_once $dir . 'SMTP.php';
    }
}

/**
 * Odešle e-mail přes profil (SMTP nebo PHP mail()). Text + jednoduché HTML, hlavičky automatické zprávy
 * (žádné automatické odpovědi) a $headers (List-Unsubscribe u zpráv s odběrem).
 *
 * @return array{ok: bool, error: string, retry: bool, code?: string}
 */
function allstat_delivery_send_email(array $config, array $profile, string $to, string $toName, array $message, string $footer, array $headers = []): array
{
    allstat_delivery_load_phpmailer();
    // PHPMailer je přísnější než allstat_is_valid_email (jan..novak@): jeho výjimka by vypadala jako chyba celého profilu.
    if (!allstat_is_valid_email($to) || !\PHPMailer\PHPMailer\PHPMailer::validateAddress($to)) {
        return ['ok' => false, 'error' => t('Příjemce nemá platnou e-mailovou adresu.'), 'retry' => false, 'code' => 'recipient'];
    }
    $text = allstat_delivery_plain_text($message, $footer);
    $html = allstat_delivery_email_html($message, $footer);
    if (PHP_SAPI === 'cli' && isset($GLOBALS['allstat_delivery_mock']) && is_callable($GLOBALS['allstat_delivery_mock'])) {
        return ($GLOBALS['allstat_delivery_mock'])($profile, ['channel' => 'email', 'to' => $to, 'subject' => $message['subject'], 'text' => $text, 'html' => $html, 'headers' => $headers]);
    }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->CharSet = \PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
        $mail->Encoding = \PHPMailer\PHPMailer\PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $mail->XMailer = 'AllStat';
        $mail->SMTPDebug = 0; // ladicí výstup by obsahoval přihlašovací údaje
        if ($profile['kind'] === 'smtp') {
            $password = '';
            if (!empty($profile['smtp_user'])) {
                $password = (string) allstat_decrypt_secret($profile['smtp_password_enc'] ?? null, $config);
                if ($password === '') {
                    return ['ok' => false, 'error' => t('Heslo SMTP nejde dešifrovat (změnil se šifrovací klíč?). Zadej ho v profilu znovu.'), 'retry' => false, 'code' => 'auth'];
                }
            }
            $hostError = allstat_delivery_smtp_host_error((string) $profile['smtp_host'], true);
            if ($hostError !== null) {
                return ['ok' => false, 'error' => $hostError, 'retry' => false, 'code' => 'connect'];
            }
            $mail->isSMTP();
            $mail->Host = str_contains((string) $profile['smtp_host'], ':') ? '[' . $profile['smtp_host'] . ']' : (string) $profile['smtp_host'];
            $mail->Port = (int) $profile['smtp_port'];
            $mail->Timeout = ALLSTAT_SMTP_TIMEOUT;
            $mail->SMTPKeepAlive = false;
            $security = (string) $profile['smtp_security'];
            $mail->SMTPSecure = $security === 'ssl' ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : ($security === 'starttls' ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS : '');
            $mail->SMTPAutoTLS = $security !== 'none';
            $mail->SMTPAuth = !empty($profile['smtp_user']);
            $mail->Username = (string) ($profile['smtp_user'] ?? '');
            $mail->Password = $password;
        } else {
            $mail->isMail();
        }
        // Message-ID z domény odesílatele. EHLO plným názvem serveru, a když ho stroj nemá (cron z příkazové řádky
        // na stroji "web5"), doménou odesílatele: servery s reject_non_fqdn_helo_hostname krátký název odmítnou.
        $fromDomain = allstat_delivery_clean_host((string) substr((string) strrchr((string) $profile['from_email'], '@'), 1));
        if ($fromDomain !== '' && str_contains($fromDomain, '.')) {
            $mail->Hostname = $fromDomain;
            $serverName = allstat_delivery_clean_host((string) ($_SERVER['SERVER_NAME'] ?? '') ?: (string) gethostname());
            $mail->Helo = $serverName !== '' && str_contains($serverName, '.') && filter_var($serverName, FILTER_VALIDATE_IP) === false ? $serverName : $fromDomain;
        }
        $mail->setFrom((string) $profile['from_email'], (string) ($profile['from_name'] ?? ''), true);
        if (!empty($profile['reply_to'])) {
            $mail->addReplyTo((string) $profile['reply_to']);
        }
        $mail->addAddress($to, allstat_delivery_one_line($toName, 120));
        $mail->Subject = $message['subject'];
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = $text;
        $mail->addCustomHeader('Auto-Submitted', 'auto-generated');
        $mail->addCustomHeader('X-Auto-Response-Suppress', 'All');
        foreach ($headers as $name => $value) {
            $mail->addCustomHeader((string) $name, (string) $value);
        }
        $mail->send();

        return ['ok' => true, 'error' => '', 'retry' => false];
    } catch (\Throwable $exception) {
        $smtpError = $profile['kind'] === 'smtp' && $mail->getSMTPInstance() ? (array) $mail->getSMTPInstance()->getError() : [];

        return allstat_delivery_smtp_classify($profile, $smtpError, $exception->getMessage());
    } finally {
        $mail->Password = '';
    }
}

/**
 * Přesná příčina selhání e-mailu podle kroku spojení: DNS, spojení (porty blokované hostingem), TLS, přihlášení,
 * odmítnutý odesílatel nebo příjemce, odmítnutá zpráva, PHP mail().
 *
 * @param array{error?: string, detail?: string, smtp_code?: string|int, smtp_code_ex?: string} $smtpError
 * @return array{ok: false, error: string, retry: bool, code: string}
 */
function allstat_delivery_smtp_classify(array $profile, array $smtpError, string $exceptionMessage): array
{
    $step = (string) ($smtpError['error'] ?? '');
    $code = trim((string) ($smtpError['smtp_code'] ?? '') . ' ' . (string) ($smtpError['smtp_code_ex'] ?? ''));
    $detail = allstat_delivery_safe_error(trim($code . ' ' . (string) ($smtpError['detail'] ?? '')));
    $detail = $detail !== '' ? $detail : allstat_delivery_safe_error((string) preg_replace('#\s*https://github\.com/PHPMailer\S*#', '', $exceptionMessage));
    $host = (string) ($profile['smtp_host'] ?? '');
    $port = (string) ($profile['smtp_port'] ?? '');
    $tlsText = preg_match('/ssl|tls|certificate|crypto|handshake/i', $detail) === 1;
    // 4xx = dočasné odmítnutí (limit, příliš mnoho přihlášení), zkusí se znovu; 5xx = trvalé.
    $smtpCode = trim((string) ($smtpError['smtp_code'] ?? ''));
    $temporary = str_starts_with($smtpCode, '4');

    if ($profile['kind'] === 'mail') {
        return ['ok' => false, 'code' => 'mail', 'retry' => true, 'error' => t('PHP mail() zprávu nepřevzalo: hosting má funkci mail() vypnutou nebo nenastavenou. Použij profil SMTP.') . ($detail !== '' ? ' (' . $detail . ')' : '')];
    }
    if ($step === 'Failed to connect to server' && preg_match('/getaddrinfo|getaddresses|name or service not known|no such host|nodename nor servname|name resolution/i', $detail) === 1) {
        return ['ok' => false, 'code' => 'dns', 'retry' => true, 'error' => t('Server {host} se nepodařilo najít (DNS). Zkontroluj název serveru SMTP. Detail: {detail}', ['host' => $host, 'detail' => $detail])];
    }
    if ($step === 'STARTTLS command failed' || (($step === 'Failed to connect to server' || $step === 'Connection failed.' || $step === '') && $tlsText)) {
        return ['ok' => false, 'code' => 'tls', 'retry' => true, 'error' => t('Šifrované spojení (TLS) se serverem {host}:{port} selhalo. Zkontroluj šifrování (port 465 = SSL/TLS, 587 = STARTTLS) a platnost certifikátu serveru. Detail: {detail}', ['host' => $host, 'port' => $port, 'detail' => $detail])];
    }
    if ($step === 'Failed to connect to server' || ($step === '' && str_contains($exceptionMessage, 'Could not connect to SMTP host'))) {
        return ['ok' => false, 'code' => 'connect', 'retry' => true, 'error' => t('Spojení se serverem {host}:{port} se nenavázalo. Hosting často blokuje odchozí porty 25, 465 a 587 k cizím serverům: zkus jiný port, SMTP server hostingu nebo profil PHP mail(). Detail: {detail}', ['host' => $host, 'port' => $port, 'detail' => $detail])];
    }
    if (preg_match('/^(AUTH|Username|Password|AUTH CRAM-MD5|OAuth TOKEN|AUTH End) command failed$|authentication/i', $step) === 1 || str_contains($exceptionMessage, 'Could not authenticate')) {
        $hint = '';
        if (preg_match('/gmail|googlemail/i', $host) === 1) {
            $hint = ' ' . t('Gmail chce heslo aplikace, ne heslo k účtu.');
        } elseif (preg_match('/office365|outlook/i', $host) === 1) {
            $hint = ' ' . t('Microsoft 365 přihlášení heslem přes SMTP často vypíná (základní ověření).');
        }

        return ['ok' => false, 'code' => 'auth', 'retry' => $temporary, 'error' => t('Server {host} odmítl přihlášení. Zkontroluj uživatele a heslo.', ['host' => $host]) . $hint . ' ' . t('Detail: {detail}', ['detail' => $detail])];
    }
    if ($step === 'MAIL FROM command failed' || str_starts_with($exceptionMessage, 'The following From address failed')) {
        return ['ok' => false, 'code' => 'sender', 'retry' => $temporary, 'error' => t('Server odmítl adresu odesílatele {from}: SMTP účet za ni nesmí posílat. Použij adresu, která k účtu patří. Detail: {detail}', ['from' => (string) $profile['from_email'], 'detail' => $detail])];
    }
    if ($step === 'RCPT TO command failed' || str_contains($exceptionMessage, 'recipients failed')) {
        return ['ok' => false, 'code' => 'recipient', 'retry' => $temporary, 'error' => t('Server odmítl příjemce. Detail: {detail}', ['detail' => $detail])];
    }
    if ($step === 'DATA command failed' || $step === 'DATA END command failed' || str_contains($exceptionMessage, 'data not accepted')) {
        return ['ok' => false, 'code' => 'data', 'retry' => !str_starts_with($smtpCode, '5'), 'error' => t('Server zprávu nepřijal (limit odeslaných zpráv, spam filtr nebo velikost). Detail: {detail}', ['detail' => $detail])];
    }

    return ['ok' => false, 'code' => 'other', 'retry' => true, 'error' => t('Odeslání selhalo. Detail: {detail}', ['detail' => $detail])];
}
