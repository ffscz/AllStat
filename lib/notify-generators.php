<?php

/**
 * Generátory zpráv (1.6.0): upozornění a týdenní souhrn nad frontou doručování (lib/delivery.php). Bez AI,
 * deterministicky. Volá je cron (cron/sync.php) po dokončeném syncu, před odesláním fronty.
 *
 * Upozornění (typ alerts): problémy s napojením (sync selhává, zdroj bez nových dat, přihlášení brzy vyprší)
 * a neobvyklé změny z lib/insights.php s událostmi, které je mohou vysvětlit. Stejný problém se znovu pošle až za
 * ALLSTAT_NOTIFY_REMIND_DAYS dní jako připomenutí (stav v nastavení notify.alerts_state). Vyřešený problém napojení
 * se zapomene, takže když se vrátí, přijde hned.
 *
 * Týdenní souhrn (typ weekly): za minulý týden (pondělí až neděle) hlavní čísla proti předchozímu týdnu a loňsku,
 * hlavní metriky napojených zdrojů, neobvyklé změny, plnění cílů a události. Zařadí se jednou za týden (klíč
 * weekly:ROK-Wtt), v pondělí od 6:00 (GA4 dopočítává neděli) do konce středy, pak už souhrn ztrácí smysl.
 *
 * Data se počítají jen pro weby, které mají pro daný typ odběratele nebo webhook. Čísla se spočítají jednou,
 * texty skládá render (lib/delivery.php) zvlášť pro každého příjemce v jeho jazyce.
 *
 * Systémové zprávy (typ system, jen správcům přes výchozí profil): nová verze AllStatu, výpadek cronu, nedoběhlé
 * dávky, stahování selhávající u všech napojení, zprávy, které se nepodařilo odeslat, a bezpečnostní události
 * z audit logu (nový správce, připojení AI, výměna šifrovacího klíče, opakovaná neúspěšná přihlášení). Počítají se
 * v každém běhu cronu (allstat_notify_generate_system), stav v nastavení notify.system_state.
 */

require_once __DIR__ . '/repository.php';
require_once __DIR__ . '/growth.php';
require_once __DIR__ . '/insights.php';
require_once __DIR__ . '/goals.php';
require_once __DIR__ . '/delivery.php';

/** Za kolik dní se trvající problém připomene. */
const ALLSTAT_NOTIFY_REMIND_DAYS = 7;
/**
 * Sync, který selhává aspoň tolik hodin od posledního úspěchu, je problém. U denního cronu je po jednom selhání stáří
 * zhruba 24 h, ohlásí se až druhé po sobě (48 h), u cronu dvakrát denně třetí. Ojedinělý výpadek API dorovná další
 * sync, protože stahuje několik dní zpět.
 */
const ALLSTAT_NOTIFY_FAILING_HOURS = 36;
/** Zdroj bez úspěšného syncu tak dlouho je „bez nových dat“ (cron běží jednou až dvakrát denně). */
const ALLSTAT_NOTIFY_STALE_HOURS = 48;
/** Přihlášení bez obnovovacího tokenu, které vyprší do tolika dní, se ohlásí (s obnovovacím se obnoví samo). */
const ALLSTAT_NOTIFY_EXPIRY_DAYS = 7;
/** Nejvýš tolik neobvyklých změn na web v upozornění a 3 v týdenním souhrnu. */
const ALLSTAT_NOTIFY_MAX_CHANGES = 5;
/** Stav upozornění je v allstat_settings (TEXT, 64 KB): nad tento limit se zapomenou nejstarší změny. */
const ALLSTAT_NOTIFY_STATE_MAX_BYTES = 60000;
/** Hlavní řady webu: u nich se hlásí i středně velký pokles, u ostatních jen velké změny. */
const ALLSTAT_NOTIFY_MAIN_SERIES = ['web.visits', 'web.conversions', 'web.revenue', 'web.clicks'];
/** Cíl, který zaostává, se ohlásí až po tolika dnech období s daty (první dny měsíce prognózu rozkolíšou). */
const ALLSTAT_NOTIFY_GOAL_MIN_DAYS = 7;

/* ===================== Společné ===================== */

/**
 * Aktivní weby, které mají pro typ zprávy aspoň jeden webhook nebo odběratele s přístupem k webu (stejné pravidlo
 * jako allstat_user_domain_ids a fronta). Pro ostatní se nic nepočítá.
 *
 * @return list<int>
 */
function allstat_notify_target_domains(PDO $pdo, string $type): array
{
    if (!allstat_table_exists($pdo, 'allstat_notify_subscriptions') || !allstat_table_exists($pdo, 'allstat_domain_webhooks')) {
        return [];
    }

    return array_map('intval', array_column(allstat_fetch_all($pdo, "SELECT d.id FROM domains d WHERE d.is_active = 1 AND (
            EXISTS (SELECT 1 FROM allstat_notify_subscriptions s INNER JOIN allstat_users u ON u.id = s.user_id
                WHERE s.domain_id = d.id AND s.message_type = ? AND u.is_active = 1
                    AND (u.role = 'admin' OR COALESCE(u.domain_access, 'all') <> 'selected'
                        OR EXISTS (SELECT 1 FROM allstat_user_domains ud WHERE ud.user_id = u.id AND ud.domain_id = d.id)))
            OR EXISTS (SELECT 1 FROM allstat_domain_webhooks w WHERE w.domain_id = d.id AND w.message_type = ?))
        ORDER BY d.id", [$type, $type]), 'id'));
}

/** Změna v procentech se znaménkem („+12 %“, „−5 %“), null = srovnání nemá smysl (předtím nula). */
function allstat_notify_pct(?float $pct): string
{
    if ($pct === null) {
        return '';
    }
    $digits = abs($pct) < 10 && round($pct, 1) != round($pct) ? 1 : 0;
    if (round($pct, $digits) == 0) {
        return allstat_percent(0, 0);
    }

    return ($pct > 0 ? '+' : "\u{2212}") . allstat_percent(abs($pct), $digits);
}

/** Číslo pro zprávu: celé, u malých hodnot s desetinou. */
function allstat_notify_num(float $value): string
{
    return allstat_number($value, abs($value) < 100 && round($value) != round($value, 1) ? 1 : 0);
}

function allstat_notify_day(string $ymd): string
{
    return allstat_short_date_label(new DateTimeImmutable($ymd));
}

function allstat_notify_range(string $from, string $to): string
{
    return $from === $to ? allstat_notify_day($from) : allstat_notify_day($from) . ' – ' . allstat_notify_day($to);
}

/**
 * Text zprávy s pevnými mezerami (česká typografie konců řádků): po předložkách, v datu, v tisících, před % a za
 * číslem, krátké poslední slovo odstavce („ze 7.“) nezůstane na řádku samo. Datum na konci věty („naposledy
 * 11. 12.“) nemá dvě tečky.
 */
function allstat_notify_text(string $text): string
{
    $text = (string) preg_replace('/(?<=\d\.)\.(?=[\s)]|$)/u', '', $text);
    $text = (string) preg_replace('/(?<=\d) (?=\d{3}(?!\d)|%)/u', "\u{00A0}", $text);
    $text = (string) preg_replace('/ (?=[^ \x{00A0}]{1,4}$)/u', "\u{00A0}", $text);

    return allstat_nbsp($text);
}

/**
 * Spustí výpočet v češtině. Popisky z lib/insights.php a lib/goals.php jsou české klíče, které render teprve
 * přeloží; vznikly-li by v jazyce prvního příjemce, dostali by ho všichni.
 */
function allstat_notify_in_cs(callable $fn): mixed
{
    $locale = allstat_locale();
    allstat_locale('cs');
    try {
        return $fn();
    } finally {
        allstat_locale($locale);
    }
}

/** Malé první písmeno uprostřed věty („Kliknutí z Bing hledání“ → „kliknutí z Bing hledání“), zkratky nechá. */
function allstat_notify_lcfirst(string $text): string
{
    return preg_match('/^\p{Lu}\p{Ll}/u', $text) === 1 ? mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1) : $text;
}

/**
 * Hláška chyby napojení pro správce: bez předpony běhu z lib/sync.php („cron chyba: “), bez adres a tokenů
 * (allstat_delivery_safe_error), na jednom řádku.
 */
function allstat_notify_clean_note(?string $note): string
{
    $note = trim((string) preg_replace('/\s+/u', ' ', (string) $note));

    return allstat_delivery_safe_error((string) preg_replace('/^(?:cron|sync|backfill)(?: chyba)?: /u', '', $note));
}

/** Popisek řady neobvyklé změny v jazyce příjemce (lib/insights.php vrací české popisky). */
function allstat_notify_change_label(array $change): string
{
    $series = (string) $change['series'];
    if (str_starts_with($series, 'channel.')) {
        return t('Návštěvy z kanálu {channel}', ['channel' => allstat_ga4_channel_label(substr($series, 8))]);
    }

    return match (true) {
        $series === 'web.visits' => t('Návštěvy webu'),
        $series === 'web.conversions' => t('Klíčové události'),
        $series === 'web.revenue' => t('Tržby'),
        $series === 'web.clicks' => t('Kliknutí z Google hledání'),
        $series === 'web.impressions' => t('Zobrazení v Google hledání'),
        str_ends_with($series, '.conversions') => t('Konverze podle platformy'),
        $change['label'] === 'Útrata za reklamu' => t('Útrata za reklamu'),
        $change['label'] === 'Tržby z e-mailů' => t('Tržby z e-mailů'),
        // Ostatní jsou hlavní metriky z allstat_growth_defs(), jejich české popisky mají překlad.
        default => t((string) $change['label']),
    };
}

/** Zdroj do závorky v šabloně: „Meta Ads (Firma)“ jako „Meta Ads, Firma“, aby nevznikly dvojité závorky. */
function allstat_notify_source_inline(string $source): string
{
    return (string) preg_replace('/^(.+?) \((.+)\)$/u', '$1, $2', $source);
}

/** Jedna neobvyklá změna jako věta: metrika, zdroj, hodnota za okno, obvyklá hodnota a změna. */
function allstat_notify_change_line(array $change): string
{
    $pct = allstat_notify_pct($change['change_pct'] === null ? null : (float) $change['change_pct']);
    $vars = [
        'metric' => allstat_notify_change_label($change),
        'source' => allstat_notify_source_inline((string) $change['source']),
        'value' => allstat_notify_num((float) $change['value']),
        'typical' => allstat_notify_num((float) $change['typical']),
        'range' => allstat_notify_range($change['window']['start'], $change['window']['end']),
        'change' => $pct,
    ];
    $text = $pct === ''
        ? t('{metric} ({source}): {value} za {range}, předtím obvykle téměř nic.', $vars)
        : ($change['direction'] === 'up'
            ? t('{metric} ({source}): {value} za {range}, obvykle {typical} ({change}), neobvyklý nárůst.', $vars)
            : t('{metric} ({source}): {value} za {range}, obvykle {typical} ({change}), neobvyklý pokles.', $vars));
    // Nejvýš tři události, přednost mají ty z období změny (řazení je stabilní, jinak podle data).
    $annotations = $change['annotations'] ?? [];
    usort($annotations, static fn (array $a, array $b): int => ($a['timing'] !== 'in_window') <=> ($b['timing'] !== 'in_window'));
    foreach (array_slice($annotations, 0, 3) as $ann) {
        $vars = ['title' => $ann['title'], 'date' => allstat_notify_range($ann['date_from'], $ann['date_to'])];
        $text .= ' ' . ($ann['timing'] === 'in_window'
            ? t('Událost v tom období: {title} ({date}).', $vars)
            : t('Těsně předtím skončilo: {title} ({date}).', $vars));
    }

    return $text;
}

/* ===================== Upozornění ===================== */

/**
 * Problémy napojení u webů: sync selhává (status error a bez úspěchu aspoň ALLSTAT_NOTIFY_FAILING_HOURS), zdroj bez
 * nových dat (bez úspěšného syncu ALLSTAT_NOTIFY_STALE_HOURS) a přihlášení bez obnovovacího tokenu (dlouhodobý token
 * Meta, ručně zadaný token), které vyprší do 7 dní. Token s obnovovacím tokenem obnoví AllStat sám (lib/oauth.php);
 * když obnova selže, sync spadne a ohlásí se jako selhávající. Klíč problému je stabilní (napojení a druh), aby šel
 * poznat v příštím běhu.
 *
 * @param list<int> $domainIds
 * @return array<int, list<array>> id webu => problémy
 */
function allstat_notify_health_issues(PDO $pdo, array $domainIds, ?DateTimeImmutable $now = null): array
{
    if (!$domainIds) {
        return [];
    }
    // Stáří syncu počítá databáze: last_sync_at a created_at zapisuje MySQL (NOW()) ve svém časovém pásmu, které se
    // od pásma PHP může lišit. Vypršení tokenu (token_expires_at) zapisuje PHP, porovnává se proto s časem PHP.
    $dbNow = $now?->format('Y-m-d H:i:s');
    $ts = ($now ?? new DateTimeImmutable('now'))->getTimestamp();
    $rows = allstat_fetch_all($pdo, "SELECT ds.id, ds.domain_id, ds.account_label, ds.status, ds.note, ds.last_sync_at, ds.token_expires_at, ds.oauth_account_id,
            TIMESTAMPDIFF(SECOND, ds.last_sync_at, COALESCE(?, NOW())) AS sync_age, TIMESTAMPDIFF(SECOND, ds.created_at, COALESCE(?, NOW())) AS created_age,
            (ds.refresh_token_enc IS NOT NULL AND ds.refresh_token_enc <> '') AS has_refresh, s.name
        FROM domain_sources ds INNER JOIN data_sources s ON s.id = ds.source_id
        WHERE ds.is_enabled = 1 AND ds.domain_id IN (" . implode(',', array_fill(0, count($domainIds), '?')) . ')
        ORDER BY s.name, ds.id', array_merge([$dbNow, $dbNow], array_values($domainIds)));

    $out = [];
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $label = trim((string) ($r['account_label'] ?? ''));
        // Bez úspěšného syncu se stáří počítá od založení napojení: první chyba hned po připojení ještě není problém.
        $age = $r['sync_age'] !== null ? (int) $r['sync_age'] : ($r['created_age'] !== null ? (int) $r['created_age'] : null);
        $base = [
            'connection_id' => $id,
            'source' => (string) $r['name'] . ($label !== '' ? ' (' . $label . ')' : ''),
            'last_sync' => !empty($r['last_sync_at']) ? substr((string) $r['last_sync_at'], 0, 10) : null,
        ];
        if ($r['status'] === 'error' && $age !== null && $age >= ALLSTAT_NOTIFY_FAILING_HOURS * 3600) {
            $out[(int) $r['domain_id']][] = $base + ['key' => 'conn:' . $id . ':failing', 'kind' => 'failing', 'note' => allstat_notify_clean_note($r['note'] ?? null)];
            continue;
        }
        if ($r['status'] !== 'error' && $age !== null && $age >= ALLSTAT_NOTIFY_STALE_HOURS * 3600) {
            $out[(int) $r['domain_id']][] = $base + ['key' => 'conn:' . $id . ':stale', 'kind' => 'stale', 'days' => intdiv($age, 86400)];
            continue;
        }
        // Napojení přes Google účet bere token z allstat_oauth_accounts (obnovuje se sám), údaj v domain_sources je starý.
        $expires = !empty($r['token_expires_at']) && $r['oauth_account_id'] === null ? strtotime((string) $r['token_expires_at']) : false;
        if ($expires !== false && (int) $r['has_refresh'] === 0 && $expires > $ts && $expires - $ts <= ALLSTAT_NOTIFY_EXPIRY_DAYS * 86400) {
            $out[(int) $r['domain_id']][] = $base + ['key' => 'conn:' . $id . ':expiring', 'kind' => 'expiring', 'expires' => date('Y-m-d', $expires)];
        }
    }

    return $out;
}

/**
 * Neobvyklé změny webu za posledních 7 dní pro upozornění: velké změny všech řad a středně velké poklesy hlavních
 * řad webu, nejvýš $max. Ke každé události, které ji mohou vysvětlit.
 *
 * @return list<array>
 */
function allstat_notify_change_issues(PDO $pdo, int $domainId, DateTimeImmutable $today, int $max = ALLSTAT_NOTIFY_MAX_CHANGES, bool $all = false): array
{
    $r = allstat_detect_changes($pdo, $domainId, 7, $today);
    $picked = [];
    foreach ($r['changes'] as $c) {
        if ($all || $c['severity'] === 'high' || (!$c['good'] && in_array($c['series'], ALLSTAT_NOTIFY_MAIN_SERIES, true))) {
            $picked[] = $c;
        }
        if (count($picked) >= $max) {
            break;
        }
    }
    if (!$picked) {
        return [];
    }
    $span = (int) $r['window_days'];
    $from = (new DateTimeImmutable(min(array_map(static fn (array $c): string => $c['window']['start'], $picked))))->modify('-' . $span . ' days')->format('Y-m-d');
    $to = max(array_map(static fn (array $c): string => $c['window']['end'], $picked));
    $annotations = allstat_annotations_for_range($pdo, $domainId, $from, $to, 100);
    foreach ($picked as &$c) {
        $c['key'] = 'change:' . $c['series'] . ':' . $c['direction'];
        $c['kind'] = 'change';
        $c['annotations'] = allstat_annotations_near_window($annotations, $c['window']['start'], $c['window']['end'], $span);
    }
    unset($c);

    return $picked;
}

/**
 * Cíle, které se zhoršily: zaostávají (u „méně je lépe“ hrozí překročení), nejdřív po ALLSTAT_NOTIFY_GOAL_MIN_DAYS
 * dnech období s daty, nebo jsou nesplněné (překročené). Běžící období a období skončená nejvýš před
 * ALLSTAT_GOALS_CLOSE_AFTER + 1 dny (uzavírají se se zpožděním dat). Klíč obsahuje stav, takže přechod ze
 * „zaostává“ do „nesplněno“ je nové upozornění; nesplněný cíl se už nezlepší, proto bez připomínek (once).
 *
 * @return list<array>
 */
function allstat_notify_goal_issues(PDO $pdo, int $domainId, DateTimeImmutable $today): array
{
    $from = $today->modify('-' . (ALLSTAT_GOALS_CLOSE_AFTER + 1) . ' days')->format('Y-m-d');
    $issues = [];
    foreach (allstat_goals_overlapping($pdo, $domainId, $from, $today->format('Y-m-d'), null, $today, true, 30) as $g) {
        $status = (string) $g['status'];
        if ($status !== 'missed' && ($status !== 'behind' || (int) $g['daysElapsed'] < ALLSTAT_NOTIFY_GOAL_MIN_DAYS)) {
            continue;
        }
        $issues[] = [
            'kind' => 'goal',
            'key' => 'goal:' . (int) $g['goal']['id'] . ':' . $status,
            'once' => $status === 'missed',
            'status' => $status,
            'direction' => (string) $g['direction'],
            'label' => (string) $g['label'],
            'source' => (string) $g['source'],
            'period_type' => (string) $g['goal']['period_type'],
            'period_start' => (string) $g['goal']['period_start'],
            'actual' => $g['actual'] === null ? null : (float) $g['actual'],
            'zero_base' => !empty($g['zeroBase']) ? allstat_goal_zero_base_label((string) $g['goal']['metric']) : '',
            // U poměrů (ROAS, PNO, cena za konverzi) je prognóza jen skutečnost, report ani MCP ji neukazují.
            'forecast' => $g['forecast'] === null || !empty($g['final']) || $g['kind'] === 'ratio' ? null : (float) $g['forecast'],
            'target' => (float) $g['target'],
            'unit' => (string) $g['unit'],
            'currency' => (string) ($g['currency'] ?? ''),
        ];
    }

    return $issues;
}

/** Cíl, který se zhoršil, jako věta (skutečnost, cíl nebo strop, prognóza na konec období). */
function allstat_notify_goal_line(array $issue): string
{
    $format = static fn (?float $value): string => $value === null ? '–' : allstat_goal_format($value, $issue['unit'], $issue['currency']);
    $vars = [
        'metric' => t($issue['label']),
        'source' => allstat_notify_source_inline($issue['source']),
        'period' => allstat_goal_period_label($issue['period_type'], $issue['period_start']),
        // Útrata bez konverzí u PNO a ceny za konverzi: poměr nejde spočítat, skutečnost je slovy.
        'actual' => $issue['actual'] === null && ($issue['zero_base'] ?? '') !== '' ? allstat_notify_lcfirst(t($issue['zero_base'])) : $format($issue['actual']),
        'target' => $format($issue['target']),
        'forecast' => $format($issue['forecast']),
    ];
    $down = $issue['direction'] === 'down';
    if ($issue['status'] === 'missed') {
        $text = $down
            ? t('Cíl {metric} ({source}, {period}): strop {target} je překročený, skutečnost {actual}.', $vars)
            : t('Cíl {metric} ({source}, {period}) nebyl splněn: {actual} z {target}.', $vars);
    } elseif ($issue['forecast'] !== null) {
        $text = $down
            ? t('Cíl {metric} ({source}, {period}): hrozí překročení stropu {target}, zatím {actual}, prognóza na konec období {forecast}.', $vars)
            : t('Cíl {metric} ({source}, {period}) zaostává: zatím {actual} z {target}, prognóza na konec období {forecast}.', $vars);
    } else {
        $text = $down
            ? t('Cíl {metric} ({source}, {period}): hrozí překročení stropu {target}, zatím {actual}.', $vars)
            : t('Cíl {metric} ({source}, {period}) zaostává: zatím {actual} z {target}.', $vars);
    }
    if (!empty($issue['reminder'])) {
        $text .= ' ' . t('(Připomenutí, poprvé ohlášeno {date}.)', ['date' => allstat_notify_day($issue['first_sent'])]);
    }

    return $text;
}

/** Klíče, které stav drží ještě týden po odeslání, i když zrovna nejsou hlášené (změny v datech a cíle kolísají). */
function allstat_notify_state_remembered(string $key): bool
{
    return str_starts_with($key, 'change:') || str_starts_with($key, 'goal:');
}

/**
 * Které problémy poslat a nový stav (čistá funkce, testovatelná bez DB). Nový problém se pošle hned, trvající
 * jako připomenutí po ALLSTAT_NOTIFY_REMIND_DAYS dnech, problém s příznakem once (nesplněný cíl) jen jednou.
 * Problém napojení, který zmizel, se ze stavu smaže (když se vrátí, přijde hned). Změna a cíl se pamatují ještě
 * týden po odeslání, i když je detekce zrovna nehlásí, aby kolísání kolem prahu neposílalo stejnou zprávu znovu.
 * Weby, které se nekontrolovaly, ze stavu vypadnou.
 *
 * @param array<int, list<array>> $issues id webu => problémy s klíčem key
 * @param array<string|int, array<string, array{first: string, last: string}>> $state
 * @param list<int> $checkedDomains
 * @return array{send: array<int, list<array>>, state: array<int, array<string, array{first: string, last: string}>>}
 */
function allstat_notify_alerts_select(array $issues, array $state, string $today, array $checkedDomains): array
{
    $remindFrom = (new DateTimeImmutable($today))->modify('-' . ALLSTAT_NOTIFY_REMIND_DAYS . ' days')->format('Y-m-d');
    $send = [];
    $next = [];
    foreach ($checkedDomains as $domainId) {
        $known = is_array($state[$domainId] ?? null) ? $state[$domainId] : [];
        foreach ($issues[$domainId] ?? [] as $issue) {
            $prev = is_array($known[$issue['key']] ?? null) ? $known[$issue['key']] : null;
            if ($prev === null || (empty($issue['once']) && (string) ($prev['last'] ?? '') <= $remindFrom)) {
                $first = $prev !== null ? (string) ($prev['first'] ?? $today) : $today;
                $send[$domainId][] = $issue + ['reminder' => $prev !== null, 'first_sent' => $first];
                $next[$domainId][$issue['key']] = ['first' => $first, 'last' => $today];
            } else {
                $next[$domainId][$issue['key']] = $prev;
            }
        }
        foreach ($known as $key => $prev) {
            if (!isset($next[$domainId][$key]) && allstat_notify_state_remembered((string) $key) && is_array($prev) && (string) ($prev['last'] ?? '') > $remindFrom) {
                $next[$domainId][$key] = $prev;
            }
        }
    }

    return ['send' => $send, 'state' => $next];
}

/**
 * Stav upozornění se musí vejít do allstat_settings (TEXT): nad limit zapomene nejdřív změny a cíle s nejstarším
 * odesláním (nejvýš se pošlou znovu), problémy napojení nechá.
 */
function allstat_notify_state_fit(array $state, int $maxBytes = ALLSTAT_NOTIFY_STATE_MAX_BYTES): array
{
    $excess = strlen((string) json_encode($state, JSON_UNESCAPED_UNICODE)) - $maxBytes;
    if ($excess <= 0) {
        return $state;
    }
    $changes = [];
    foreach ($state as $domainId => $keys) {
        foreach ($keys as $key => $value) {
            if (allstat_notify_state_remembered((string) $key)) {
                // {"klíč":hodnota} má o jeden znak víc, než položka ve stavu ušetří (čárka místo závorek).
                $changes[] = [(string) ($value['last'] ?? ''), $domainId, (string) $key, strlen((string) json_encode([$key => $value], JSON_UNESCAPED_UNICODE)) - 1];
            }
        }
    }
    sort($changes);
    foreach ($changes as [, $domainId, $key, $bytes]) {
        if ($excess <= 0 && strlen((string) json_encode($state, JSON_UNESCAPED_UNICODE)) <= $maxBytes) {
            break;
        }
        unset($state[$domainId][$key]);
        $excess -= $bytes;
    }

    return $state;
}

/**
 * Jeden problém napojení jako věta. Hlášku API a výzvu k novému připojení dostane jen správce: ostatní nemají
 * Zdroje dat ani hlášky v aplikaci k dispozici a webhook čte celý kanál.
 */
function allstat_notify_health_line(array $issue, bool $admin = false): string
{
    $source = $issue['source'];
    $text = match ($issue['kind']) {
        'failing' => $issue['last_sync'] !== null
            ? t('{source}: synchronizace selhává, data jsou naposledy z {date}.', ['source' => $source, 'date' => allstat_notify_day($issue['last_sync'])])
            : t('{source}: synchronizace selhává, zatím se nestáhla žádná data.', ['source' => $source]),
        'stale' => $issue['last_sync'] !== null
            ? tn((int) $issue['days'], '{source}: žádná nová data {count} den, naposledy {date}.', '{source}: žádná nová data {count} dny, naposledy {date}.', '{source}: žádná nová data {count} dní, naposledy {date}.', ['source' => $source, 'date' => allstat_notify_day($issue['last_sync'])])
            : tn((int) $issue['days'], '{source}: ani {count} den po napojení nejsou žádná data.', '{source}: ani {count} dny po napojení nejsou žádná data.', '{source}: ani {count} dní po napojení nejsou žádná data.', ['source' => $source]),
        default => $admin
            ? t('{source}: přihlášení vyprší {date}. Připoj účet znovu ve Zdrojích dat, jinak se data přestanou stahovat.', ['source' => $source, 'date' => allstat_notify_day($issue['expires'])])
            : t('{source}: přihlášení vyprší {date}. Správce musí účet znovu připojit ve Zdrojích dat, jinak se data přestanou stahovat.', ['source' => $source, 'date' => allstat_notify_day($issue['expires'])]),
    };
    if ($admin && $issue['kind'] === 'failing' && ($issue['note'] ?? '') !== '') {
        $text .= ' ' . t('Poslední hláška: {note}', ['note' => $issue['note']]);
    }
    if (!empty($issue['reminder'])) {
        $text .= ' ' . t('(Připomenutí, poprvé ohlášeno {date}.)', ['date' => allstat_notify_day($issue['first_sent'])]);
    }

    return $text;
}

/**
 * Render upozornění pro jednoho příjemce: jen jeho weby z $send.
 *
 * @param array<int, list<array>> $send
 */
function allstat_notify_render_alerts(array $ctx, array $send): ?array
{
    $admin = ($ctx['user']['role'] ?? '') === 'admin';
    $sections = [];
    $shown = [];
    foreach ($ctx['domains'] as $domain) {
        $lines = [];
        foreach ($send[(int) $domain['id']] ?? [] as $issue) {
            $lines[] = allstat_notify_text(match ($issue['kind']) {
                'change' => allstat_notify_change_line($issue),
                'goal' => allstat_notify_goal_line($issue),
                default => allstat_notify_health_line($issue, $admin),
            });
        }
        if ($lines) {
            $sections[] = ['heading' => $domain['name'], 'lines' => $lines];
            $shown[] = $domain;
        }
    }
    if (!$sections) {
        return null;
    }
    $single = count($shown) === 1 ? $shown[0] : null;

    return [
        'subject' => $single !== null
            ? t('AllStat: upozornění pro {site}', ['site' => $single['name']])
            : tn(count($sections), 'AllStat: upozornění pro {count} web', 'AllStat: upozornění pro {count} weby', 'AllStat: upozornění pro {count} webů'),
        'intro' => allstat_notify_text(t('Problémy s napojením zdrojů, neobvyklé změny v datech a cíle, které se nedaří plnit, od posledního upozornění. Stejný problém se připomene nejdřív za týden.')),
        'sections' => $sections,
        'link' => $ctx['app_url'] !== ''
            ? ($single !== null
                ? ['url' => $ctx['app_url'] . '/index.php?domain_id=' . (int) $single['id'], 'label' => t('Otevřít web v AllStatu')]
                : ['url' => $ctx['app_url'] . '/admin/sites.php', 'label' => t('Otevřít Všechny weby')])
            : null,
    ];
}

/**
 * Najde problémy u webů s odběrem upozornění, vybere nové a připomínky a zařadí je do fronty jednou zprávou za
 * všechny weby (fronta ji rozdělí podle příjemců a profilů).
 *
 * @return array{domains: int, issues: int, sent_issues: int, queued: int, duplicates: int, warnings: list<string>}
 */
function allstat_notify_generate_alerts(PDO $pdo, array $config, ?DateTimeImmutable $now = null): array
{
    $today = ($now ?? new DateTimeImmutable('now'))->setTime(0, 0);
    $out = ['domains' => 0, 'issues' => 0, 'sent_issues' => 0, 'queued' => 0, 'duplicates' => 0, 'warnings' => []];
    $domainIds = allstat_notify_target_domains($pdo, 'alerts');
    $out['domains'] = count($domainIds);

    $issues = allstat_notify_in_cs(static function () use ($pdo, $domainIds, $now, $today): array {
        $issues = $domainIds ? allstat_notify_health_issues($pdo, $domainIds, $now) : [];
        foreach ($domainIds as $domainId) {
            foreach (['změny' => 'allstat_notify_change_issues', 'cíle' => 'allstat_notify_goal_issues'] as $what => $fn) {
                try {
                    $found = $fn($pdo, $domainId, $today);
                } catch (Throwable $exception) {
                    error_log('AllStat upozornění: ' . $what . ' webu ' . $domainId . ' selhaly: ' . $exception->getMessage());
                    $found = [];
                }
                if ($found) {
                    $issues[$domainId] = array_merge($issues[$domainId] ?? [], $found);
                }
            }
        }

        return $issues;
    });
    $out['issues'] = array_sum(array_map('count', $issues));

    $state = json_decode((string) allstat_setting($pdo, 'notify.alerts_state', '{}'), true);
    $selected = allstat_notify_alerts_select($issues, is_array($state) ? $state : [], $today->format('Y-m-d'), $domainIds);
    $send = $selected['send'];
    if ($send) {
        $keys = [];
        foreach ($send as $domainId => $list) {
            foreach ($list as $issue) {
                $keys[] = $domainId . ':' . $issue['key'];
            }
        }
        $out['sent_issues'] = count($keys);
        $result = allstat_notify_enqueue($pdo, $config, [
            'type' => 'alerts',
            'domain_ids' => array_keys($send),
            'key' => 'alerts:' . $today->format('Y-m-d') . ':' . substr(hash('sha256', implode('|', $keys)), 0, 16),
            'render' => static fn (array $ctx): ?array => allstat_notify_render_alerts($ctx, $send),
        ]);
        $out['queued'] = $result['queued'];
        $out['duplicates'] = $result['duplicates'];
        $out['warnings'] = $result['warnings'];
        if ($result['queued'] + $result['duplicates'] === 0) {
            // Nikomu se nic nezařadilo (chybí profil odesílání, odběratel ztratil přístup): stav se neuloží, aby
            // problémy přišly, jakmile to půjde, a ne až za týden jako připomenutí.
            $out['warnings'][] = 'Upozornění se nezařadila žádnému příjemci, stav se neukládá.';

            return $out;
        }
    }
    // Stav až po zařazení: když zařazení spadne, příští běh to zkusí znovu (proti dvojímu zařazení chrání klíč fronty).
    allstat_set_setting($pdo, 'notify.alerts_state', (string) json_encode(allstat_notify_state_fit($selected['state']), JSON_UNESCAPED_UNICODE));

    return $out;
}

/* ===================== Týdenní souhrn ===================== */

/**
 * Týden, za který souhrn je: vždy minulý ISO týden (pondělí až neděle), ať se posílá kterýkoli den.
 *
 * @return array{start: string, end: string, key: string}
 */
function allstat_notify_weekly_period(DateTimeImmutable $now): array
{
    $start = $now->setTime(0, 0)->modify('monday this week')->modify('-7 days');

    return ['start' => $start->format('Y-m-d'), 'end' => $start->modify('+6 days')->format('Y-m-d'), 'key' => 'weekly:' . $start->format('o-\WW')];
}

/**
 * Je souhrn minulého týdne pro den $day (1 = pondělí až 5 = pátek) na řadě? Ode dne $day v ALLSTAT_NOTIFY_WEEKLY_HOUR
 * do neděle: když cron ve zvolený den neběží, souhrn přijde v nejbližším dalším běhu.
 */
function allstat_notify_weekly_is_due(int $day, DateTimeImmutable $now): bool
{
    $weekday = (int) $now->format('N');

    return $weekday > $day || ($weekday === $day && (int) $now->format('G') >= ALLSTAT_NOTIFY_WEEKLY_HOUR);
}

/**
 * Součty GA4 nebo Search Console z metrics_daily za [$from, $to] s počtem dní, kdy zdroj měl data.
 *
 * @param array<string, array<string, mixed>> $rows řádky metrics_daily podle data
 * @return array{visits: float, conversions: float, revenue: float, clicks: float, gaDays: int, gscDays: int}
 */
function allstat_notify_web_sum(array $rows, string $from, string $to): array
{
    $sum = ['visits' => 0.0, 'conversions' => 0.0, 'revenue' => 0.0, 'clicks' => 0.0, 'gaDays' => 0, 'gscDays' => 0];
    foreach ($rows as $date => $r) {
        if ($date < $from || $date > $to) {
            continue;
        }
        // GA4 a Search Console sdílí řádek: den má data zdroje, jen když jeho hlavní metrika není nula.
        if ((int) $r['visits'] > 0) {
            $sum['visits'] += (float) $r['visits'];
            $sum['conversions'] += (float) $r['conversions'];
            $sum['revenue'] += (float) $r['revenue'];
            $sum['gaDays']++;
        }
        if ((int) $r['impressions'] > 0) {
            $sum['clicks'] += (float) $r['clicks'];
            $sum['gscDays']++;
        }
    }

    return $sum;
}

/**
 * Čísla týdenního souhrnu jednoho webu (bez textů).
 *
 * @return array<string, mixed>
 */
function allstat_notify_weekly_data(PDO $pdo, int $domainId, string $weekStart, DateTimeImmutable $today): array
{
    $ws = new DateTimeImmutable($weekStart);
    $we = $ws->modify('+6 days');
    $d = static fn (DateTimeImmutable $x): string => $x->format('Y-m-d');
    $rows = [];
    foreach (allstat_fetch_all($pdo, 'SELECT metric_date, visits, conversions, revenue, clicks, impressions FROM metrics_daily
        WHERE domain_id = ? AND metric_date BETWEEN ? AND ?', [$domainId, $d($ws->modify('-371 days')), $d($we)]) as $r) {
        $rows[(string) $r['metric_date']] = $r;
    }
    // Stejný týden loni = o 52 týdnů dřív (stejné dny v týdnu).
    $ga = [
        'cur' => allstat_notify_web_sum($rows, $d($ws), $d($we)),
        'prev' => allstat_notify_web_sum($rows, $d($ws->modify('-7 days')), $d($we->modify('-7 days'))),
        'ly' => allstat_notify_web_sum($rows, $d($ws->modify('-364 days')), $d($we->modify('-364 days'))),
    ];

    // Search Console má zpoždění 2 až 3 dny: posledních 7 dní s daty do konce týdne, když nejsou starší než týden.
    $gscLast = null;
    foreach ($rows as $date => $r) {
        if ($date <= $d($we) && (int) $r['impressions'] > 0 && ($gscLast === null || $date > $gscLast)) {
            $gscLast = $date;
        }
    }
    $gsc = null;
    if ($gscLast !== null && $gscLast >= $d($ws)) {
        $ge = new DateTimeImmutable($gscLast);
        $gs = $ge->modify('-6 days');
        $gsc = [
            'start' => $d($gs),
            'end' => $gscLast,
            'cur' => allstat_notify_web_sum($rows, $d($gs), $d($ge)),
            'prev' => allstat_notify_web_sum($rows, $d($gs->modify('-7 days')), $d($ge->modify('-7 days'))),
            'ly' => allstat_notify_web_sum($rows, $d($gs->modify('-364 days')), $d($ge->modify('-364 days'))),
        ];
    }

    // Hlavní metriky napojených zdrojů (kromě GA4 a Search Console). Reklama a e-mail ukládají jen dny s provozem
    // (chybějící den je nula), srovnávají se celé týdny. Ostatní zdroje mívají zpoždění (YouTube, Bing, Google Business
    // Profile): jejich týden končí posledním dnem s daty, jako u Search Console.
    $defs = allstat_growth_defs();
    $sources = [];
    $sum = static function (array $byDate, DateTimeImmutable $from, DateTimeImmutable $to) use ($d): array {
        $out = ['value' => 0.0, 'days' => 0];
        foreach ($byDate as $date => $value) {
            if ($date >= $d($from) && $date <= $d($to)) {
                $out['value'] += $value;
                $out['days']++;
            }
        }

        return $out;
    };
    foreach (allstat_fetch_all($pdo, 'SELECT ds.id, ds.account_label, s.provider_key FROM domain_sources ds INNER JOIN data_sources s ON s.id = ds.source_id
        WHERE ds.domain_id = ? AND ds.is_enabled = 1 ORDER BY s.name, ds.id', [$domainId]) as $c) {
        $pk = (string) $c['provider_key'];
        $def = $defs[$pk] ?? null;
        if ($def === null || empty($def['key']) || count($sources) >= 8) {
            continue;
        }
        $keys = array_values(array_unique(array_filter([(string) $def['key'], (string) ($def['spend'] ?? '')])));
        $byKey = [];
        foreach (allstat_fetch_all($pdo, "SELECT metric_key, metric_date, SUM(metric_value) AS v FROM provider_metrics_daily
            WHERE domain_id = ? AND connection_id = ? AND COALESCE(dimension, '') = '' AND metric_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ')
                AND metric_date BETWEEN ? AND ? GROUP BY metric_key, metric_date', array_merge([$domainId, (int) $c['id']], $keys, [$d($ws->modify('-13 days')), $d($we)])) as $r) {
            $byKey[(string) $r['metric_key']][(string) $r['metric_date']] = (float) $r['v'];
        }
        $mainDays = $byKey[(string) $def['key']] ?? [];
        $zeroFill = !empty($def['zeroFill']);
        $end = $we;
        if (!$zeroFill) {
            $last = $mainDays ? max(array_keys($mainDays)) : '';
            if ($last < $d($ws)) {
                continue;
            }
            $end = new DateTimeImmutable($last);
        }
        $start = $end->modify('-6 days');
        $main = ['cur' => $sum($mainDays, $start, $end), 'prev' => $sum($mainDays, $start->modify('-7 days'), $end->modify('-7 days'))];
        if ($main['cur']['value'] == 0 && $main['prev']['value'] == 0) {
            continue;
        }
        $spendDays = !empty($def['spend']) ? ($byKey[(string) $def['spend']] ?? []) : [];
        $label = trim((string) ($c['account_label'] ?? ''));
        $sources[] = [
            'provider' => $pk,
            'name' => (string) $def['name'] . ($label !== '' ? ' (' . $label . ')' : ''),
            'start' => $d($start),
            'end' => $d($end),
            'zeroFill' => $zeroFill,
            'main' => $main,
            'spend' => $spendDays ? ['cur' => $sum($spendDays, $start, $end), 'prev' => $sum($spendDays, $start->modify('-7 days'), $end->modify('-7 days'))] : null,
            'currency' => $spendDays ? allstat_ads_currency($pdo, $pk, (int) $c['id'], $label) : '',
        ];
    }

    $changes = [];
    try {
        $changes = allstat_notify_change_issues($pdo, $domainId, $today, 3, true);
    } catch (Throwable) {
    }
    $goals = [];
    try {
        $goals = array_values(array_filter(allstat_goals_overlapping($pdo, $domainId, $d($ws), $d($we), null, $today, true, 10),
            static fn (array $g): bool => !in_array($g['status'], ['upcoming', 'no_source'], true)));
    } catch (Throwable) {
    }

    return [
        'start' => $d($ws),
        'end' => $d($we),
        'ga' => $ga,
        'gsc' => $gsc,
        'sources' => $sources,
        'changes' => $changes,
        'goals' => $goals,
        'events' => allstat_annotations_for_range($pdo, $domainId, $d($ws), $d($we), 10),
    ];
}

/**
 * „(−5 % proti předchozímu týdnu, +12 % proti loňsku)“. Procento jen při stejném počtu dní s daty v obou obdobích:
 * neúplný týden proti úplnému by ukázal falešný pokles.
 */
function allstat_notify_compare(array $cur, ?array $prev, ?array $ly, string $metric, string $daysKey): string
{
    $parts = [];
    $days = (int) $cur[$daysKey];
    foreach (['prev' => $prev, 'ly' => $ly] as $kind => $other) {
        if ($other === null || $days === 0 || (int) $other[$daysKey] !== $days) {
            continue;
        }
        $p = allstat_notify_pct(allstat_change((float) $cur[$metric], (float) $other[$metric]));
        if ($p !== '') {
            $parts[] = $kind === 'prev' ? t('{change} proti předchozímu týdnu', ['change' => $p]) : t('{change} proti loňsku', ['change' => $p]);
        }
    }

    return $parts ? ' (' . implode(', ', $parts) . ')' : '';
}

/** Řádky týdenního souhrnu jednoho webu v jazyce příjemce. */
function allstat_notify_weekly_lines(array $w): array
{
    $lines = [];
    $ga = $w['ga'];
    if ($ga['cur']['gaDays'] > 0) {
        $lines[] = t('Návštěvy: {value}', ['value' => allstat_number($ga['cur']['visits'])]) . allstat_notify_compare($ga['cur'], $ga['prev'], $ga['ly'], 'visits', 'gaDays');
        $lines[] = t('Klíčové události: {value}', ['value' => allstat_number($ga['cur']['conversions'])]) . allstat_notify_compare($ga['cur'], $ga['prev'], $ga['ly'], 'conversions', 'gaDays');
        if ($ga['cur']['revenue'] > 0 || $ga['prev']['revenue'] > 0) {
            $lines[] = t('Tržby v GA4: {value}', ['value' => allstat_number($ga['cur']['revenue'])]) . allstat_notify_compare($ga['cur'], $ga['prev'], $ga['ly'], 'revenue', 'gaDays');
        }
        if ($ga['cur']['gaDays'] < 7) {
            $lines[] = tn($ga['cur']['gaDays'], 'Google Analytics má za týden data jen za {count} den ze 7.', 'Google Analytics má za týden data jen za {count} dny ze 7.', 'Google Analytics má za týden data jen za {count} dní ze 7.');
        }
    }
    if ($w['gsc'] !== null) {
        $g = $w['gsc'];
        $lines[] = t('Kliknutí z Google hledání ({range}): {value}', ['range' => allstat_notify_range($g['start'], $g['end']), 'value' => allstat_number($g['cur']['clicks'])])
            . allstat_notify_compare($g['cur'], $g['prev'], $g['ly'], 'clicks', 'gscDays');
    }
    $defs = allstat_growth_defs();
    foreach ($w['sources'] as $s) {
        $vars = ['source' => $s['name'], 'metric' => allstat_notify_lcfirst((string) ($defs[$s['provider']]['metric'] ?? '')), 'value' => allstat_number($s['main']['cur']['value'])];
        $line = $s['end'] === $w['end']
            ? t('{source}: {metric} {value}', $vars)
            : t('{source} ({range}): {metric} {value}', $vars + ['range' => allstat_notify_range($s['start'], $s['end'])]);
        // Reklama a e-mail: chybějící den je nula. Ostatní: procento jen při stejném počtu dní s daty.
        $comparable = $s['zeroFill'] || $s['main']['cur']['days'] === $s['main']['prev']['days'];
        $p = $comparable ? allstat_notify_pct(allstat_change($s['main']['cur']['value'], $s['main']['prev']['value'])) : '';
        $line .= $p !== '' ? ' (' . t('{change} proti předchozímu týdnu', ['change' => $p]) . ')' : '';
        if ($s['spend'] !== null && ($s['spend']['cur']['value'] > 0 || $s['spend']['prev']['value'] > 0)) {
            $sp = allstat_notify_pct(allstat_change($s['spend']['cur']['value'], $s['spend']['prev']['value']));
            $amount = allstat_number($s['spend']['cur']['value']) . ($s['currency'] !== '' ? ' ' . allstat_currency_label($s['currency']) : '');
            $line .= ', ' . t('útrata {value}', ['value' => $amount]) . ($sp !== '' ? ' (' . $sp . ')' : '');
        }
        if (!$s['zeroFill'] && $s['main']['cur']['days'] < 7) {
            $line .= ' ' . t('(data nejsou za celý týden)');
        }
        $lines[] = $line;
    }
    if (!$lines) {
        $lines[] = t('Za tento týden tu nejsou žádná data.');
    }
    foreach ($w['changes'] as $c) {
        $lines[] = t('Neobvyklá změna: {text}', ['text' => allstat_notify_change_line($c)]);
    }
    foreach ($w['goals'] as $g) {
        $vars = [
            'metric' => t((string) $g['label']),
            'source' => allstat_notify_source_inline((string) $g['source']),
            'period' => allstat_goal_period_label($g['goal']['period_type'], $g['goal']['period_start']),
            'actual' => $g['actual'] === null
                ? (!empty($g['zeroBase']) ? allstat_notify_lcfirst(t(allstat_goal_zero_base_label((string) $g['goal']['metric']))) : '–')
                : allstat_goal_format((float) $g['actual'], $g['unit'], (string) ($g['currency'] ?? '')),
            'target' => allstat_goal_format((float) $g['target'], $g['unit'], (string) ($g['currency'] ?? '')),
            'status' => allstat_notify_lcfirst(t(allstat_goal_status_label($g['status'], $g['direction']))),
        ];
        $lines[] = $g['direction'] === 'down'
            ? t('Cíl {metric} ({source}, {period}): {actual} ze stropu {target}, {status}.', $vars)
            : t('Cíl {metric} ({source}, {period}): {actual} z {target}, {status}.', $vars);
    }
    foreach ($w['events'] as $e) {
        $lines[] = t('Událost {date}: {title}', ['date' => allstat_notify_range($e['date_from'], $e['date_to']), 'title' => $e['title']]);
    }

    return array_map('allstat_notify_text', $lines);
}

/**
 * Render týdenního souhrnu pro jednoho příjemce.
 *
 * @param callable(int): ?array $data čísla webu (počítají se jen jednou)
 */
function allstat_notify_render_weekly(array $ctx, array $week, callable $data): ?array
{
    $sections = [];
    $shown = [];
    foreach ($ctx['domains'] as $domain) {
        $w = $data((int) $domain['id']);
        if ($w !== null) {
            $sections[] = ['heading' => $domain['name'], 'lines' => allstat_notify_weekly_lines($w)];
            $shown[] = $domain;
        }
    }
    if (!$sections) {
        return null;
    }
    $range = allstat_notify_range($week['start'], $week['end']);
    $single = count($shown) === 1 ? $shown[0] : null;
    $link = null;
    if ($ctx['app_url'] !== '') {
        $link = $single !== null
            ? ['url' => $ctx['app_url'] . '/index.php?domain_id=' . (int) $single['id'] . '&start=' . $week['start'] . '&end=' . $week['end'], 'label' => t('Otevřít týden v AllStatu')]
            : ['url' => $ctx['app_url'] . '/admin/sites.php', 'label' => t('Otevřít Všechny weby')];
    }

    return [
        'subject' => $single !== null
            ? t('AllStat: {site}, týden {range}', ['site' => $single['name'], 'range' => $range])
            : t('AllStat: týdenní souhrn {range}', ['range' => $range]),
        'intro' => allstat_notify_text(t('Souhrn za týden {range} (pondělí až neděle). Změny jsou proti předchozímu týdnu a stejnému týdnu loni. Search Console má zpoždění, proto má vlastní období.', ['range' => $range])),
        'sections' => $sections,
        'link' => $link,
    ];
}

/**
 * Zařadí týdenní souhrn za minulý týden příjemcům, kterým nastal jejich den (Moje upozornění, jinak výchozí den
 * instalace; webhooky vždy výchozí den). Kdo ho za tento týden dostal (uživatelé a profily webhooků), je v nastavení
 * notify.weekly_sent, takže pozdější běhy v týdnu pošlou jen těm, na které teprve došlo (a změna webů v odběru nepošle
 * souhrn podruhé). Změny a cíle se počítají k pondělí po týdnu pro všechny stejně; zdroje se zpožděním (Search
 * Console, YouTube) mohou mít u pozdějšího dne úplnější data. Web, jehož data selhala, se zkusí znovu nejdřív
 * další den (failed), ne v každém běhu cronu; zpráva ostatních webů příjemce odejde bez něj.
 *
 * @return array{week: string, domains: int, recipients: int, queued: int, duplicates: int, warnings: list<string>}
 */
function allstat_notify_generate_weekly(PDO $pdo, array $config, ?DateTimeImmutable $now = null): array
{
    $now ??= new DateTimeImmutable('now');
    $week = allstat_notify_weekly_period($now);
    $out = ['week' => $week['key'], 'domains' => 0, 'recipients' => 0, 'queued' => 0, 'duplicates' => 0, 'warnings' => []];
    if (!allstat_notify_weekly_is_due(1, $now)) {
        return $out; // v pondělí před 6:00 nemá den nikdo
    }
    $sent = json_decode((string) allstat_setting($pdo, 'notify.weekly_sent', '{}'), true);
    if (!is_array($sent) || ($sent['week'] ?? '') !== $week['key']) {
        $sent = [];
    }
    $sentUsers = array_map('intval', is_array($sent['users'] ?? null) ? $sent['users'] : []);
    $sentHooks = array_map('intval', is_array($sent['hooks'] ?? null) ? $sent['hooks'] : []);
    $today = $now->format('Y-m-d');
    $failed = array_filter(is_array($sent['failed'] ?? null) ? $sent['failed'] : [], static fn ($day): bool => $day === $today);
    $defaultDay = allstat_notify_weekly_default_day($pdo);
    $days = allstat_notify_weekly_user_days($pdo);
    $domainIds = allstat_notify_target_domains($pdo, 'weekly');
    $out['domains'] = count($domainIds);
    if (!$domainIds) {
        return $out;
    }

    $asOf = (new DateTimeImmutable($week['end']))->modify('+1 day');
    $cache = [];
    $data = static function (int $domainId) use (&$cache, &$failed, $pdo, $week, $asOf, $today): ?array {
        if (!array_key_exists($domainId, $cache)) {
            $cache[$domainId] = null;
            if (!isset($failed[$domainId])) {
                try {
                    // Počítá se uvnitř renderu prvního příjemce, tedy v jeho jazyce: popisky musí vzniknout česky.
                    $cache[$domainId] = allstat_notify_in_cs(static fn (): array => allstat_notify_weekly_data($pdo, $domainId, $week['start'], $asOf));
                } catch (Throwable $exception) {
                    error_log('AllStat týdenní souhrn: web ' . $domainId . ' selhal: ' . $exception->getMessage());
                    $failed[$domainId] = $today;
                }
            }
        }

        return $cache[$domainId];
    };
    $failedBefore = $failed;
    $newUsers = [];
    $newHooks = [];
    $render = static function (array $ctx) use ($week, $data, $now, $days, $defaultDay, $sentUsers, $sentHooks, &$newUsers, &$newHooks): ?array {
        $userId = $ctx['user'] !== null ? (int) $ctx['user']['id'] : null;
        $profileId = (int) ($ctx['profile_id'] ?? 0);
        if ($userId === null ? in_array($profileId, $sentHooks, true) : in_array($userId, $sentUsers, true)) {
            return null;
        }
        if (!allstat_notify_weekly_is_due($userId === null ? $defaultDay : ($days[$userId] ?? $defaultDay), $now)) {
            return null;
        }
        $message = allstat_notify_render_weekly($ctx, $week, $data);
        if ($message !== null) {
            if ($userId === null) {
                $newHooks[$profileId] = true;
            } else {
                $newUsers[$userId] = true;
            }
        }

        return $message;
    };
    $result = allstat_notify_enqueue($pdo, $config, ['type' => 'weekly', 'domain_ids' => $domainIds, 'key' => $week['key'], 'render' => $render]);
    $out['recipients'] = count($newUsers) + count($newHooks);
    $out['queued'] = $result['queued'];
    $out['duplicates'] = $result['duplicates'];
    $out['warnings'] = $result['warnings'];
    if ($newUsers || $newHooks || $failed !== $failedBefore) {
        allstat_set_setting($pdo, 'notify.weekly_sent', (string) json_encode([
            'week' => $week['key'],
            'users' => array_values(array_unique(array_merge($sentUsers, array_keys($newUsers)))),
            'hooks' => array_values(array_unique(array_merge($sentHooks, array_keys($newHooks)))),
            'failed' => (object) $failed,
        ]));
    }

    return $out;
}

/**
 * Co má cron po syncu spustit (cron/sync.php nejde v testu načíst, proto zvlášť). null = nic: sync dne ještě běží
 * (jinak by zprávy hlásily zdroje, na které nedošlo). Když dávky za den nedoběhnou (moc napojení na limit dávky),
 * generátory se pustí od poledne i nad neúplnými daty (partial), aby upozornění a souhrn nepřestaly chodit úplně.
 * Upozornění bez dávek po každém běhu, v dávkovém režimu jednou denně ($alertsDay = den posledního výpočtu).
 *
 * @return array{alerts: bool, partial: bool}|null
 */
function allstat_notify_cron_plan(bool $batchMode, bool $syncDone, bool $syncedSomething, int $hour, string $alertsDay, string $today): ?array
{
    if (!$syncDone && $hour < 12) {
        return null;
    }

    return ['alerts' => !$batchMode || ($syncDone && $syncedSomething) || $alertsDay !== $today, 'partial' => !$syncDone];
}

/**
 * Generátory pro cron. Chyba jednoho nesmí shodit druhý ani cron. $alerts = false vynechá upozornění (v dávkovém
 * režimu se počítají jednou denně, viz allstat_cron_notify).
 *
 * @return array<string, array|string>
 */
function allstat_notify_generate_all(PDO $pdo, array $config, ?DateTimeImmutable $now = null, bool $alerts = true): array
{
    $out = [];
    $generators = ['alerts' => 'allstat_notify_generate_alerts', 'weekly' => 'allstat_notify_generate_weekly'];
    if (!$alerts) {
        unset($generators['alerts']);
    }
    foreach ($generators as $name => $fn) {
        try {
            $out[$name] = $fn($pdo, $config, $now);
        } catch (Throwable $exception) {
            error_log('AllStat generátor zpráv ' . $name . ' selhal: ' . $exception->getMessage());
            $out[$name] = 'chyba: ' . mb_substr($exception->getMessage(), 0, 200);
        }
    }

    return $out;
}


/* ===================== Systémové zprávy ===================== */

/** Cron, který neběžel déle, měl výpadek (stejná hranice jako stav „Neběžel přes 26 h“ v Nastavení). */
const ALLSTAT_NOTIFY_CRON_GAP_HOURS = 26;
/** Tolik běhů cronu po sobě, ve kterých selhala všechna stahovaná napojení, je problém celé instalace. */
const ALLSTAT_NOTIFY_SYNC_FAIL_RUNS = 2;
/** Neúspěšná přihlášení (heslo, passkey, heslo při souhlasu s připojením AI) od minulého běhu, od kterých přijde zpráva. */
const ALLSTAT_NOTIFY_FAILED_LOGINS = 20;
/** Chybné kódy 2FA po správném hesle u jednoho účtu od minulého běhu, od kterých přijde zpráva. */
const ALLSTAT_NOTIFY_FAILED_2FA = 3;
/** Nejvýš tolik řádků audit logu za jeden běh, zbytek v dalším. */
const ALLSTAT_NOTIFY_AUDIT_BATCH = 2000;
/** Akce audit logu, ze kterých vznikají bezpečnostní události. */
const ALLSTAT_NOTIFY_AUDIT_ACTIONS = ['login_failed', 'login_passkey_failed', 'mcp_consent_password_failed', 'login_2fa_failed',
    'mcp_consent_granted', 'mcp_code_reuse', 'mcp_refresh_reuse', 'mcp_enabled', 'encryption_key_rotated', 'user_2fa_reset'];

/** Text z audit logu nebo od klienta AI do zprávy: bez řídicích a neviditelných znaků, zkrácený. */
function allstat_notify_clean_value(string $text, int $max = 80): string
{
    $text = (string) preg_replace(allstat_invisible_chars_pattern(), ' ', mb_scrub($text, 'UTF-8'));
    $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

    return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, $max);
}

/**
 * Problémy a události celé instalace pro systémovou zprávu správcům. $run popisuje tento běh cronu:
 *   prev_run, prev_summary = předchozí běh (sync.last_cron_run a sync.last_cron_summary, přečtené před tímto během),
 *   ok, err = úspěšná a neúspěšná napojení tohoto běhu, enabled = zapnutá napojení, batch a remaining = dávkový režim
 *   a napojení, na která dnes ještě nedošlo, failures = list<{domain, source, message}>, update = allstat_update_check|null.
 * $state = notify.system_state. Kurzory (audit log, fronta, správci, počítadlo selhání) se posouvají vždy, takže se
 * historie nikdy neposílá dodatečně. Značky „už ohlášeno“ (verze, den dávek, selhávající sync) vrací v pending a volající
 * je zapíše až po zařazení zprávy, aby přišly, jakmile bude komu a čím je poslat.
 *
 * @return array{issues: list<array>, state: array, pending: array}
 */
function allstat_notify_system_issues(PDO $pdo, array $run, array $state, DateTimeImmutable $now): array
{
    $issues = [];
    $pending = [];
    $today = $now->format('Y-m-d');
    $nowSql = $now->format('Y-m-d H:i:s');

    // Nová verze AllStatu: jednou za verzi (jen instalace z veřejného balíčku, jinak update chybí).
    $update = $run['update'] ?? null;
    if (is_array($update) && !empty($update['available']) && is_array($update['latest'] ?? null)
        && ($state['update'] ?? '') !== (string) $update['latest']['version']) {
        $issues[] = ['group' => 'update', 'kind' => 'update', 'key' => 'update:' . $update['latest']['version'],
            'version' => (string) $update['latest']['version'], 'installed' => (string) ($update['installed'] ?? '')];
        $pending['update'] = (string) $update['latest']['version'];
    }

    // Výpadek cronu: předchozí běh je starší než 26 h. Pozná se, až cron zase běží; dřív ho ukáže stav v Nastavení.
    $prevRun = (string) ($run['prev_run'] ?? '');
    $prevAt = $prevRun !== '' ? strtotime($prevRun) : false;
    $gap = $prevAt !== false && $now->getTimestamp() - $prevAt > ALLSTAT_NOTIFY_CRON_GAP_HOURS * 3600;
    if ($gap) {
        $issues[] = ['group' => 'cron', 'kind' => 'cron_gap', 'key' => 'cron_gap:' . $prevRun, 'since' => $prevRun,
            'hours' => intdiv($now->getTimestamp() - $prevAt, 3600)];
    }

    // Dávky dne nedoběhly: první běh dne zjistí, že poslední včerejší běh nechal napojení nestažená, a běh od poledne,
    // že dnešek pořád není hotový. Každý den nejvýš jednou.
    $yesterday = $now->modify('-1 day')->format('Y-m-d');
    if (!$gap && $prevAt !== false && date('Y-m-d', $prevAt) === $yesterday
        && preg_match('/zbývá=(\d+) hotovo_dnes=(\d+)/u', (string) ($run['prev_summary'] ?? ''), $m) === 1 && (int) $m[1] > 0) {
        if (($state['batch_day'] ?? '') !== $yesterday) {
            $issues[] = ['group' => 'cron', 'kind' => 'batch', 'key' => 'batch:' . $yesterday, 'day' => $yesterday,
                'remaining' => (int) $m[1], 'total' => (int) $m[1] + (int) $m[2]];
            $pending['batch_day'] = $yesterday;
        }
    } elseif (!empty($run['batch']) && (int) ($run['remaining'] ?? 0) > 0 && (int) $now->format('G') >= 12 && ($state['batch_day'] ?? '') !== $today) {
        $issues[] = ['group' => 'cron', 'kind' => 'batch', 'key' => 'batch:' . $today, 'day' => $today,
            'remaining' => (int) $run['remaining'], 'total' => max((int) $run['remaining'], (int) ($run['enabled'] ?? 0))];
        $pending['batch_day'] = $today;
    }

    // Stahování selhává u všech napojení několik běhů po sobě (síť hostingu, databáze, výpadek služby). Selhání
    // jednotlivých napojení hlásí upozornění odběratelům webu.
    $ok = (int) ($run['ok'] ?? 0);
    $err = (int) ($run['err'] ?? 0);
    $runs = (int) ($state['sync_fail_runs'] ?? 0);
    if ($ok > 0) {
        $runs = 0;
        unset($state['sync_fail_sent']);
    } elseif ($err > 0 && $err >= min(2, max(1, (int) ($run['enabled'] ?? 0)))) {
        $runs++;
    }
    $state['sync_fail_runs'] = $runs;
    if ($runs >= ALLSTAT_NOTIFY_SYNC_FAIL_RUNS && empty($state['sync_fail_sent'])) {
        $failures = [];
        foreach (array_slice((array) ($run['failures'] ?? []), 0, 3) as $f) {
            $failures[] = ['domain' => allstat_notify_clean_value((string) ($f['domain'] ?? '')), 'source' => allstat_notify_clean_value((string) ($f['source'] ?? '')),
                'message' => allstat_notify_clean_value(allstat_delivery_safe_error((string) ($f['message'] ?? '')), 200)];
        }
        $issues[] = ['group' => 'cron', 'kind' => 'sync_failing', 'key' => 'sync_failing:' . $today, 'runs' => $runs, 'failures' => $failures];
        $pending['sync_fail_sent'] = true;
    }

    // Zprávy, které se nepodařilo odeslat ani po opakování, po profilech. Systémové a zkušební se nepočítají: systémové
    // jdou stejným výchozím profilem a hlásily by samy sebe, výsledek zkušební vidí správce hned.
    $cursor = (string) ($state['outbox_at'] ?? '');
    if ($cursor !== '') {
        $rows = allstat_fetch_all($pdo, "SELECT o.profile_id, MAX(p.name) AS name, COUNT(*) AS n, MAX(o.id) AS last_id FROM allstat_outbox o
            LEFT JOIN allstat_delivery_profiles p ON p.id = o.profile_id
            WHERE o.status = 'failed' AND o.message_type NOT IN (?, ?) AND o.last_attempt_at > ? AND o.last_attempt_at <= ?
            GROUP BY o.profile_id ORDER BY n DESC, o.profile_id", [ALLSTAT_NOTIFY_SYSTEM, ALLSTAT_NOTIFY_TEST, $cursor, $nowSql]);
        foreach ($rows as $row) {
            $error = (string) $pdo->query('SELECT last_error FROM allstat_outbox WHERE id = ' . (int) $row['last_id'])->fetchColumn();
            $issues[] = ['group' => 'delivery', 'kind' => 'delivery_failed', 'key' => 'delivery:' . (int) $row['profile_id'] . ':' . (int) $row['last_id'],
                'profile' => $row['name'] !== null ? allstat_notify_clean_value((string) $row['name']) : null, 'count' => (int) $row['n'],
                'error' => allstat_notify_clean_value($error, 200)];
        }
    }
    $state['outbox_at'] = $nowSql;

    // Bezpečnost z audit logu od posledního běhu. První běh jen nastaví kurzor, historii neposílá.
    $maxId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM allstat_user_audit_log')->fetchColumn();
    if (isset($state['audit_id'])) {
        $in = implode(',', array_fill(0, count(ALLSTAT_NOTIFY_AUDIT_ACTIONS), '?'));
        $rows = allstat_fetch_all($pdo, "SELECT id, actor_user_id, target_user_id, action, detail, created_at FROM allstat_user_audit_log
            WHERE id > ? AND id <= ? AND action IN ($in) ORDER BY id LIMIT " . ALLSTAT_NOTIFY_AUDIT_BATCH, [(int) $state['audit_id'], $maxId, ...ALLSTAT_NOTIFY_AUDIT_ACTIONS]);
        $userIds = [];
        foreach ($rows as $row) {
            $userIds[] = (int) $row['actor_user_id'];
            $userIds[] = (int) $row['target_user_id'];
        }
        $names = [];
        $userIds = array_values(array_filter(array_unique($userIds)));
        if ($userIds) {
            foreach (allstat_fetch_all($pdo, 'SELECT id, name, email FROM allstat_users WHERE id IN (' . implode(',', $userIds) . ')') as $u) {
                $names[(int) $u['id']] = allstat_notify_clean_value(trim((string) $u['name']) !== '' ? (string) $u['name'] : (string) $u['email']);
            }
        }
        $who = static fn ($id): string => $names[(int) $id] ?? ('#' . (int) $id);
        $failed = 0;
        $failedSince = null;
        $twoFa = [];
        foreach ($rows as $row) {
            $detail = (string) $row['detail'];
            $base = ['group' => 'security', 'key' => 'audit:' . (int) $row['id'], 'at' => (string) $row['created_at']];
            switch ($row['action']) {
                case 'login_failed':
                case 'login_passkey_failed':
                case 'mcp_consent_password_failed':
                    $failed++;
                    $failedSince ??= (string) $row['created_at'];
                    break;
                case 'login_2fa_failed':
                    $twoFa[(int) $row['target_user_id']] = ($twoFa[(int) $row['target_user_id']] ?? 0) + 1;
                    break;
                case 'mcp_consent_granted':
                    preg_match('/^client=(.*) host=(\S*)$/su', $detail, $m);
                    $issues[] = $base + ['kind' => 'ai_connected', 'client' => allstat_notify_clean_value((string) ($m[1] ?? $detail)),
                        'host' => allstat_notify_clean_value((string) ($m[2] ?? '')), 'user' => $who($row['actor_user_id'])];
                    break;
                case 'mcp_code_reuse':
                case 'mcp_refresh_reuse':
                    preg_match('/client=(.*)$/su', $detail, $m);
                    $issues[] = $base + ['kind' => 'ai_token_reuse', 'client' => allstat_notify_clean_value((string) ($m[1] ?? '')), 'user' => $who($row['actor_user_id'])];
                    break;
                case 'mcp_enabled':
                    $issues[] = $base + ['kind' => 'ai_enabled', 'user' => $who($row['actor_user_id'])];
                    break;
                case 'encryption_key_rotated':
                    $issues[] = $base + ['kind' => 'key_rotated', 'user' => $who($row['actor_user_id'])];
                    break;
                case 'user_2fa_reset':
                    $issues[] = $base + ['kind' => 'twofa_reset', 'user' => $who($row['actor_user_id']), 'target' => $who($row['target_user_id'])];
                    break;
            }
        }
        foreach ($twoFa as $userId => $count) {
            if ($count >= ALLSTAT_NOTIFY_FAILED_2FA) {
                $issues[] = ['group' => 'security', 'kind' => 'twofa_failed', 'key' => 'twofa:' . $userId . ':' . $maxId, 'user' => $who($userId), 'count' => $count];
            }
        }
        if ($failed >= ALLSTAT_NOTIFY_FAILED_LOGINS) {
            $issues[] = ['group' => 'security', 'kind' => 'failed_logins', 'key' => 'failed_logins:' . $maxId, 'count' => $failed, 'since' => (string) $failedSince];
        }
        $state['audit_id'] = count($rows) === ALLSTAT_NOTIFY_AUDIT_BATCH ? (int) $rows[count($rows) - 1]['id'] : $maxId;
    } else {
        $state['audit_id'] = $maxId;
    }

    // Nový správce (založený, povýšený nebo znovu zapnutý). První běh si jen zapamatuje dnešní správce.
    $admins = allstat_fetch_all($pdo, "SELECT id, name, email FROM allstat_users WHERE role = 'admin' AND is_active = 1 ORDER BY id");
    if (isset($state['admins'])) {
        $known = array_map('intval', (array) $state['admins']);
        foreach ($admins as $admin) {
            if (!in_array((int) $admin['id'], $known, true)) {
                $issues[] = ['group' => 'security', 'kind' => 'new_admin', 'key' => 'admin:' . (int) $admin['id'] . ':' . $today,
                    'user' => allstat_notify_clean_value(trim((string) $admin['name']) !== '' ? (string) $admin['name'] : (string) $admin['email']),
                    'email' => allstat_notify_clean_value((string) $admin['email'], 190)];
            }
        }
    }
    $state['admins'] = array_map(static fn (array $a): int => (int) $a['id'], $admins);

    return ['issues' => $issues, 'state' => $state, 'pending' => $pending];
}

/** Datum a čas z databáze do zprávy („9. 12. 6:00“). */
function allstat_notify_moment(string $datetime): string
{
    $at = new DateTimeImmutable($datetime);

    return allstat_short_date_label($at) . ' ' . $at->format('G:i');
}

function allstat_notify_system_line(array $issue): string
{
    return match ($issue['kind']) {
        'update' => t('Je k dispozici AllStat {version}, nainstalovaná je verze {installed}. Před aktualizací zazálohuj databázi.', ['version' => $issue['version'], 'installed' => $issue['installed']]),
        'cron_gap' => tn((int) $issue['hours'], 'Automatické stahování dat (cron) neběželo {count} hodinu, naposledy {date}. Teď běží znovu a data za posledních 7 dní stáhne samo, starší mezeru doplníš tlačítkem Stáhnout historii u zdroje.',
            'Automatické stahování dat (cron) neběželo {count} hodiny, naposledy {date}. Teď běží znovu a data za posledních 7 dní stáhne samo, starší mezeru doplníš tlačítkem Stáhnout historii u zdroje.',
            'Automatické stahování dat (cron) neběželo {count} hodin, naposledy {date}. Teď běží znovu a data za posledních 7 dní stáhne samo, starší mezeru doplníš tlačítkem Stáhnout historii u zdroje.',
            ['date' => allstat_notify_moment($issue['since'])]),
        'batch' => t('Stahování dat {date} nedoběhlo: {remaining} z {total} napojení zůstalo nestažených. Spouštěj cron častěji nebo zvyš limit dávky v Nastavení, v bloku Automatický denní sync (cron).',
            ['date' => allstat_notify_day($issue['day']), 'remaining' => $issue['remaining'], 'total' => $issue['total']]),
        'sync_failing' => tn((int) $issue['runs'], 'Stahování dat selhalo u všech napojení {count} běh cronu po sobě. Bývá to zablokovaným odchozím spojením hostingu nebo výpadkem databáze, podrobnosti jsou ve Zdrojích dat.',
            'Stahování dat selhalo u všech napojení {count} běhy cronu po sobě. Bývá to zablokovaným odchozím spojením hostingu nebo výpadkem databáze, podrobnosti jsou ve Zdrojích dat.',
            'Stahování dat selhalo u všech napojení {count} běhů cronu po sobě. Bývá to zablokovaným odchozím spojením hostingu nebo výpadkem databáze, podrobnosti jsou ve Zdrojích dat.'),
        'delivery_failed' => ($issue['error'] !== ''
            ? tn((int) $issue['count'], 'Profil odesílání {profile}: {count} zprávu se nepodařilo odeslat ani po opakování. Poslední chyba: {error}',
                'Profil odesílání {profile}: {count} zprávy se nepodařilo odeslat ani po opakování. Poslední chyba: {error}',
                'Profil odesílání {profile}: {count} zpráv se nepodařilo odeslat ani po opakování. Poslední chyba: {error}',
                ['profile' => $issue['profile'] ?? t('smazaný profil'), 'error' => $issue['error']])
            : tn((int) $issue['count'], 'Profil odesílání {profile}: {count} zprávu se nepodařilo odeslat ani po opakování.',
                'Profil odesílání {profile}: {count} zprávy se nepodařilo odeslat ani po opakování.',
                'Profil odesílání {profile}: {count} zpráv se nepodařilo odeslat ani po opakování.',
                ['profile' => $issue['profile'] ?? t('smazaný profil')])),
        'ai_connected' => t('Nové připojení AI {client} ({host}), souhlas dal účet {user}. Připojené aplikace jsou v AI konektorech.', ['client' => $issue['client'], 'host' => $issue['host'], 'user' => $issue['user']]),
        'ai_token_reuse' => t('Připojení AI {client} u účtu {user} poslalo už jednou použitý kód nebo token. AllStat připojení zrušil, token mohl uniknout.', ['client' => $issue['client'], 'user' => $issue['user']]),
        'ai_enabled' => t('Připojení AI bylo zapnuto (účet {user}).', ['user' => $issue['user']]),
        'key_rotated' => t('Šifrovací klíč byl vyměněn (účet {user}).', ['user' => $issue['user']]),
        'twofa_reset' => t('Dvoufázové ověření účtu {target} bylo zrušeno (účet {user}).', ['target' => $issue['target'], 'user' => $issue['user']]),
        'twofa_failed' => t('Účet {user}: {count}× správné heslo, ale chybný kód dvoufázového ověření. Pokud to nebyl majitel účtu, zná heslo někdo další.', ['user' => $issue['user'], 'count' => $issue['count']]),
        'failed_logins' => t('{count} neúspěšných přihlášení od {date}.', ['count' => $issue['count'], 'date' => allstat_notify_moment($issue['since'])]),
        'new_admin' => t('Nový správce: {user} ({email}).', ['user' => $issue['user'], 'email' => $issue['email']]),
        default => '',
    };
}

/**
 * Text systémové zprávy pro jednoho správce (v jeho jazyce): skupiny Nová verze, Cron a stahování dat, Odesílání zpráv
 * a Zabezpečení. Odkaz vede na stránku první skupiny.
 */
function allstat_notify_render_system(array $ctx, array $issues): ?array
{
    $groups = [
        'update' => [t('Nová verze AllStatu'), 'admin/update.php'],
        'cron' => [t('Cron a stahování dat'), 'admin/settings.php'],
        'delivery' => [t('Odesílání zpráv'), 'admin/delivery.php'],
        'security' => [t('Zabezpečení'), 'admin/users.php'],
    ];
    $sections = [];
    $first = null;
    foreach ($groups as $group => [$heading]) {
        $lines = [];
        foreach ($issues as $issue) {
            if ($issue['group'] !== $group) {
                continue;
            }
            $lines[] = allstat_notify_text(allstat_notify_system_line($issue));
            foreach ($issue['failures'] ?? [] as $f) {
                $lines[] = allstat_notify_text(t('{site}, {source}: {message}', ['site' => $f['domain'], 'source' => $f['source'], 'message' => $f['message']]));
            }
        }
        if ($lines) {
            $sections[] = ['heading' => $heading, 'lines' => $lines];
            $first ??= $group;
        }
    }
    if ($first === null) {
        return null;
    }
    $update = array_values(array_filter($issues, static fn (array $i): bool => $i['kind'] === 'update'))[0] ?? null;
    $subject = count($sections) > 1 ? t('AllStat: systémové zprávy') : match ($first) {
        'update' => t('AllStat: nová verze {version}', ['version' => $update['version'] ?? '']),
        'cron' => t('AllStat: problém se stahováním dat'),
        'delivery' => t('AllStat: zprávy se nedaří odeslat'),
        default => t('AllStat: bezpečnostní události'),
    };

    return [
        'subject' => $subject,
        'intro' => allstat_notify_text(t('Zprávy o celé instalaci AllStatu, jen pro správce.')),
        'sections' => $sections,
        'link' => $ctx['app_url'] !== '' ? ['url' => $ctx['app_url'] . '/' . $groups[$first][1], 'label' => t('Otevřít AllStat')] : null,
    ];
}

/**
 * Systémová zpráva správcům za tento běh cronu (allstat_notify_system_issues). Jedna zpráva za všechny události,
 * jde jen správcům se zapnutými systémovými zprávami a vždy přes výchozí profil odesílání.
 *
 * @return array{issues: int, queued: int, duplicates: int, warnings: list<string>}
 */
function allstat_notify_generate_system(PDO $pdo, array $config, array $run, ?DateTimeImmutable $now = null): array
{
    $now ??= new DateTimeImmutable('now');
    $out = ['issues' => 0, 'queued' => 0, 'duplicates' => 0, 'warnings' => []];
    $state = json_decode((string) allstat_setting($pdo, 'notify.system_state', '{}'), true);
    $found = allstat_notify_system_issues($pdo, $run, is_array($state) ? $state : [], $now);
    $state = $found['state'];
    $out['issues'] = count($found['issues']);
    if ($found['issues']) {
        $issues = $found['issues'];
        $result = allstat_notify_enqueue($pdo, $config, [
            'type' => ALLSTAT_NOTIFY_SYSTEM,
            'domain_ids' => [],
            'key' => 'system:' . $now->format('Y-m-d') . ':' . substr(hash('sha256', implode('|', array_column($issues, 'key'))), 0, 16),
            'render' => static fn (array $ctx): ?array => allstat_notify_render_system($ctx, $issues),
        ]);
        $out['queued'] = $result['queued'];
        $out['duplicates'] = $result['duplicates'];
        $out['warnings'] = $result['warnings'];
        if ($result['queued'] + $result['duplicates'] > 0) {
            $state = array_merge($state, $found['pending']);
        }
    }
    allstat_set_setting($pdo, 'notify.system_state', (string) json_encode($state, JSON_UNESCAPED_UNICODE));

    return $out;
}
