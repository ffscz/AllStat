<?php

/**
 * Cíle a tempo plnění (1.6.0): měsíční a roční cíle webu nad metrikami, které AllStat už ukládá.
 *
 * Soubor načítá index.php, admin/goals.php, lib/share.php (report pro AI, tedy i MCP get_report) a MCP get_goals;
 * při načtení nic nedělá, jen definuje funkce. Závisí jen na lib/database.php, lib/helpers.php a lib/growth.php
 * (měna reklamního účtu a e-mailu), takže ho smí volat i POST handler správy (admin/_bootstrap.php bez repository.php).
 *
 * Popisky metrik a stavů jsou české originály: report pro AI a MCP jsou jen česky, rozhraní je překládá až při
 * výpisu (t($label), překlady v lang/<jazyk>/extra.php).
 *
 * Výpočet (deterministicky, bez AI):
 * - Součtové metriky: skutečnost = součet za dny období do posledního dne s daty (nejpozději včera). Dny bez dat
 *   (zpoždění Search Console, výpadek synchronizace) se nepočítají jako nula: očekávaný stav i prognóza se počítají
 *   jen z dnů, za které data jsou. U reklamy a e-mailu, které zapisují řádek jen ve dnech s provozem, je chybějící
 *   den do poslední synchronizace skutečná nula.
 * - Tempo lineárně: očekávaný stav = cíl × podíl dnů s daty; prognóza = skutečnost ÷ tento podíl. Sezónně: místo
 *   rovnoměrného rozložení se použije tvar stejného období loni (podíl loňských hodnot ve stejných dnech), jen když
 *   loňská data za celé období jsou. Sezónní tempo má přednost.
 * - Stavové metriky (sledující, odběratelé): hodnota k poslednímu dni s daty, nesčítá se. Očekávaný stav = přímka
 *   od stavu na začátku období k cíli na jeho konci, prognóza prodlouží dosavadní změnu do konce období.
 * - Poměry (konverzní poměr, PNO, ROAS, cena za konverzi) z poměru součtů období; očekávaný stav je cíl sám.
 * - Směr „méně je lépe“ (útrata, PNO): cíl je strop. Překročení je definitivní, splněno až po konci období.
 */

// Měna reklamního účtu (allstat_ads_currency) a e-mailu (allstat_email_currency přes email.php).
require_once __DIR__ . '/growth.php';

const ALLSTAT_GOALS_MAX_PER_DOMAIN = 300;
const ALLSTAT_GOALS_NOTE_LENGTH = 255;
const ALLSTAT_GOALS_TARGET_MAX = 1000000000000.0;
/** Reklama a e-mail zapisují řádek jen ve dnech s provozem: chybějící den do poslední synchronizace je skutečná nula. */
const ALLSTAT_GOALS_ZERO_FILL = ['meta_ads', 'google_ads', 'microsoft_ads', 'openai_ads', 'tiktok_ads', 'leadhub', 'ecomail', 'woocommerce'];
/** Reklamní služby: jejich cíle ukazuje pohled Reklamy a report pro AI z Reklam. */
const ALLSTAT_GOALS_ADS_PROVIDERS = ['meta_ads', 'google_ads', 'microsoft_ads', 'openai_ads', 'tiktok_ads'];
/** Stavová hodnota na začátku období: poslední snímek nejvýš tolik dní před začátkem. */
const ALLSTAT_GOALS_STATE_LOOKBACK = 31;
/** Období se bere jako uzavřené nejpozději tolik dní po svém konci, i když poslední dny nemají data (zpoždění GSC je 2 až 3 dny). */
const ALLSTAT_GOALS_CLOSE_AFTER = 7;

/**
 * Pevný katalog metrik cílů. Klíč = metrika v allstat_goals.metric.
 * - group: web (metrics_daily, connection_id = 0) | source (provider_metrics_daily jednoho napojení)
 * - kind: sum (součet za období) | state (stav ke konci období) | ratio (poměr součtů, ratio = [čitatel, jmenovatel, násobek])
 * - source: ga4 | gsc u webu; providers = [provider_key => metric_key v provider_metrics_daily] u zdroje
 * - unit: count | money | percent | multiple; direction = výchozí směr (up = víc je lépe, down = méně je lépe)
 * - labels: jiný popisek pro konkrétní zdroj (YouTube má odběratele, ne sledující)
 */
function allstat_goal_metrics(): array
{
    static $metrics = null;
    if ($metrics !== null) {
        return $metrics;
    }

    $ads = static fn (string $metaKey, string $otherKey): array => [
        'meta_ads' => $metaKey, 'google_ads' => $otherKey, 'microsoft_ads' => $otherKey, 'openai_ads' => $otherKey, 'tiktok_ads' => $otherKey,
    ];
    $social = ['facebook_pages' => 'new_follows', 'instagram_business' => 'new_follows', 'linkedin_company' => 'new_follows', 'youtube' => 'new_follows'];
    $email = static fn (string $key): array => ['leadhub' => $key, 'ecomail' => $key];

    $metrics = [
        // Web: denní součty GA4 a Search Console.
        'visits' => ['label' => 'Návštěvy webu', 'group' => 'web', 'kind' => 'sum', 'source' => 'ga4', 'column' => 'visits', 'unit' => 'count', 'direction' => 'up'],
        'new_users' => ['label' => 'Noví uživatelé', 'group' => 'web', 'kind' => 'sum', 'source' => 'ga4', 'column' => 'new_users', 'unit' => 'count', 'direction' => 'up'],
        'key_events' => ['label' => 'Klíčové události (konverze)', 'group' => 'web', 'kind' => 'sum', 'source' => 'ga4', 'column' => 'conversions', 'unit' => 'count', 'direction' => 'up'],
        'revenue' => ['label' => 'Tržby z GA4', 'group' => 'web', 'kind' => 'sum', 'source' => 'ga4', 'column' => 'revenue', 'unit' => 'money', 'direction' => 'up',
            'help' => 'Tržby, které měří Google Analytics, v měně GA4 property.'],
        'conversion_rate' => ['label' => 'Konverzní poměr', 'group' => 'web', 'kind' => 'ratio', 'source' => 'ga4', 'ratio' => ['key_events', 'visits', 100.0], 'unit' => 'percent', 'direction' => 'up',
            'help' => 'Klíčové události ÷ návštěvy za období, v procentech.'],
        'search_clicks' => ['label' => 'Kliknutí z Google hledání', 'group' => 'web', 'kind' => 'sum', 'source' => 'gsc', 'column' => 'clicks', 'unit' => 'count', 'direction' => 'up'],
        'search_impressions' => ['label' => 'Zobrazení v Google hledání', 'group' => 'web', 'kind' => 'sum', 'source' => 'gsc', 'column' => 'impressions', 'unit' => 'count', 'direction' => 'up'],

        // Reklama: vždy jeden reklamní účet, částky v jeho měně (napříč měnami se nic nesčítá).
        'ad_spend' => ['label' => 'Útrata za reklamu', 'group' => 'source', 'kind' => 'sum', 'providers' => $ads('spend', 'cost'), 'unit' => 'money', 'direction' => 'down',
            'help' => 'Útrata reklamního účtu v jeho měně. Výchozí směr je strop rozpočtu.'],
        'ad_clicks' => ['label' => 'Kliknutí na reklamy', 'group' => 'source', 'kind' => 'sum', 'providers' => $ads('clicks', 'clicks'), 'unit' => 'count', 'direction' => 'up'],
        'ad_conversions' => ['label' => 'Konverze z reklamy', 'group' => 'source', 'kind' => 'sum', 'providers' => $ads('conversions', 'conversions'), 'unit' => 'count', 'direction' => 'up'],
        'ad_conversion_value' => ['label' => 'Hodnota konverzí z reklamy', 'group' => 'source', 'kind' => 'sum', 'providers' => $ads('conversion_value', 'conversion_value'), 'unit' => 'money', 'direction' => 'up'],
        'ad_pno' => ['label' => 'PNO reklamy', 'group' => 'source', 'kind' => 'ratio', 'ratio' => ['ad_spend', 'ad_conversion_value', 100.0], 'unit' => 'percent', 'direction' => 'down',
            'help' => 'Podíl nákladů na obratu = útrata ÷ hodnota konverzí, v procentech. Nižší je lepší.'],
        'ad_roas' => ['label' => 'ROAS reklamy', 'group' => 'source', 'kind' => 'ratio', 'ratio' => ['ad_conversion_value', 'ad_spend', 1.0], 'unit' => 'multiple', 'direction' => 'up',
            'help' => 'Hodnota konverzí ÷ útrata, jako násobek (3 = z 1 Kč útraty 3 Kč hodnoty).'],
        'ad_cpa' => ['label' => 'Cena za konverzi', 'group' => 'source', 'kind' => 'ratio', 'ratio' => ['ad_spend', 'ad_conversions', 1.0], 'unit' => 'money', 'direction' => 'down',
            'help' => 'Útrata ÷ konverze za období. Nižší je lepší.'],

        // Sociální sítě a YouTube.
        'reach' => ['label' => 'Dosah (součet dní)', 'group' => 'source', 'kind' => 'sum', 'providers' => ['facebook_pages' => 'reach', 'instagram_business' => 'reach'], 'unit' => 'count', 'direction' => 'up',
            'help' => 'Součet denního dosahu: kdo obsah viděl víc dní, počítá se vícekrát.'],
        'content_views' => ['label' => 'Zobrazení obsahu', 'group' => 'source', 'kind' => 'sum', 'providers' => ['facebook_pages' => 'page_impressions', 'instagram_business' => 'views', 'linkedin_company' => 'impressions'], 'unit' => 'count', 'direction' => 'up'],
        'interactions' => ['label' => 'Interakce s obsahem', 'group' => 'source', 'kind' => 'sum', 'providers' => ['facebook_pages' => 'engagements', 'instagram_business' => 'interactions'], 'unit' => 'count', 'direction' => 'up'],
        'new_followers' => ['label' => 'Noví sledující', 'group' => 'source', 'kind' => 'sum', 'providers' => $social, 'unit' => 'count', 'direction' => 'up',
            'labels' => ['youtube' => 'Noví odběratelé kanálu']],
        'followers' => ['label' => 'Sledující (stav)', 'group' => 'source', 'kind' => 'state', 'providers' => array_fill_keys(array_keys($social), 'followers_total'), 'unit' => 'count', 'direction' => 'up',
            'labels' => ['youtube' => 'Odběratelé kanálu (stav)'], 'help' => 'Počet ke konci období, nesčítá se. AllStat ho ukládá při každé synchronizaci.'],
        'video_views' => ['label' => 'Zhlédnutí videí', 'group' => 'source', 'kind' => 'sum', 'providers' => ['youtube' => 'views'], 'unit' => 'count', 'direction' => 'up'],

        // E-mailový marketing (Leadhub, Ecomail).
        'emails_sent' => ['label' => 'Odeslané e-maily', 'group' => 'source', 'kind' => 'sum', 'providers' => $email('emails_sent'), 'unit' => 'count', 'direction' => 'up'],
        'email_orders' => ['label' => 'Objednávky z e-mailů', 'group' => 'source', 'kind' => 'sum', 'providers' => $email('orders'), 'unit' => 'count', 'direction' => 'up'],
        'email_revenue' => ['label' => 'Tržby z e-mailů', 'group' => 'source', 'kind' => 'sum', 'providers' => $email('revenue'), 'unit' => 'money', 'direction' => 'up'],
        'new_subscribers' => ['label' => 'Noví odběratelé e-mailu', 'group' => 'source', 'kind' => 'sum', 'providers' => ['ecomail' => 'new_contacts'], 'unit' => 'count', 'direction' => 'up'],
        'subscribers' => ['label' => 'Odběratelé seznamu (stav)', 'group' => 'source', 'kind' => 'state', 'providers' => $email('subscribers'), 'unit' => 'count', 'direction' => 'up',
            'help' => 'Přihlášení odběratelé největšího seznamu ke konci období, nesčítá se.'],

        // E-shop (WooCommerce).
        'shop_revenue' => ['label' => 'Tržby e-shopu', 'group' => 'source', 'kind' => 'sum', 'providers' => ['woocommerce' => 'revenue'], 'unit' => 'money', 'direction' => 'up',
            'help' => 'Tržby z objednávek v hlavní měně e-shopu včetně DPH a dopravy, po odečtení vrácených peněz.'],
        'shop_orders' => ['label' => 'Objednávky v e-shopu', 'group' => 'source', 'kind' => 'sum', 'providers' => ['woocommerce' => 'orders'], 'unit' => 'count', 'direction' => 'up'],
        'shop_new_customers' => ['label' => 'Noví zákazníci e-shopu', 'group' => 'source', 'kind' => 'sum', 'providers' => ['woocommerce' => 'new_customers'], 'unit' => 'count', 'direction' => 'up',
            'help' => 'Zákazníci, kteří nakoupili poprvé, podle e-mailu v objednávce.'],
        'shop_returning_orders' => ['label' => 'Objednávky stálých zákazníků', 'group' => 'source', 'kind' => 'sum', 'providers' => ['woocommerce' => 'returning_orders'], 'unit' => 'count', 'direction' => 'up'],
        'shop_returning_share' => ['label' => 'Podíl objednávek stálých zákazníků', 'group' => 'source', 'kind' => 'ratio', 'ratio' => ['shop_returning_orders', 'shop_orders', 100.0], 'unit' => 'percent', 'direction' => 'up',
            'help' => 'Kolik procent objednávek udělali zákazníci, kteří už dřív nakoupili.'],

        // Vyhledávače a firemní profil mimo Google Search Console, Clarity.
        'bing_clicks' => ['label' => 'Kliknutí z Bing hledání', 'group' => 'source', 'kind' => 'sum', 'providers' => ['bing_wmt' => 'clicks'], 'unit' => 'count', 'direction' => 'up'],
        'profile_views' => ['label' => 'Zobrazení firemního profilu', 'group' => 'source', 'kind' => 'sum', 'providers' => ['google_business' => 'impressions'], 'unit' => 'count', 'direction' => 'up'],
        'profile_website_clicks' => ['label' => 'Kliknutí na web z profilu', 'group' => 'source', 'kind' => 'sum', 'providers' => ['google_business' => 'website_clicks'], 'unit' => 'count', 'direction' => 'up'],
        'merchant_clicks' => ['label' => 'Kliknutí z Merchant Center', 'group' => 'source', 'kind' => 'sum', 'providers' => ['google_merchant' => 'clicks'], 'unit' => 'count', 'direction' => 'up',
            'help' => 'Kliknutí na produkty a odkazy na e-shop na Googlu. Překrývají se se Search Console a GA4, nesčítat.'],
        'clarity_sessions' => ['label' => 'Relace v Clarity', 'group' => 'source', 'kind' => 'sum', 'providers' => ['clarity' => 'sessions'], 'unit' => 'count', 'direction' => 'up'],
    ];

    // Poměry zdrojů platí pro zdroje, které mají čitatel i jmenovatel.
    foreach ($metrics as $key => $meta) {
        if ($meta['kind'] === 'ratio' && $meta['group'] === 'source') {
            [$num, $den] = $meta['ratio'];
            $metrics[$key]['providers'] = array_intersect_key($metrics[$num]['providers'], $metrics[$den]['providers']);
        }
    }

    return $metrics;
}

/** Zdroje (provider_key), pro které metrika cíle existuje; u metrik webu prázdné. */
function allstat_goal_metric_providers(string $metric): array
{
    return array_keys(allstat_goal_metrics()[$metric]['providers'] ?? []);
}

/** Český popisek metriky, u zdroje případně jeho vlastní (YouTube: odběratelé). */
function allstat_goal_metric_label(string $metric, string $providerKey = ''): string
{
    $meta = allstat_goal_metrics()[$metric] ?? null;
    if ($meta === null) {
        return $metric;
    }

    return (string) ($meta['labels'][$providerKey] ?? $meta['label']);
}

/** Popisky stavů plnění (česky). U směru „méně je lépe“ je cíl strop, proto jiná slova. */
function allstat_goal_status_label(string $status, string $direction = 'up'): string
{
    if ($direction === 'down') {
        return match ($status) {
            'achieved' => 'Dodrženo',
            'on_track' => 'V limitu',
            'behind' => 'Hrozí překročení',
            'missed' => 'Překročeno',
            'upcoming' => 'Ještě nezačalo',
            'no_source' => 'Chybí napojení',
            default => 'Bez dat',
        };
    }

    return match ($status) {
        'achieved' => 'Splněno',
        'on_track' => 'Plní se',
        'behind' => 'Zaostává',
        'missed' => 'Nesplněno',
        'upcoming' => 'Ještě nezačalo',
        'no_source' => 'Chybí napojení',
        default => 'Bez dat',
    };
}

/** Tón štítku stavu (třídy .tone-* v components.css). */
function allstat_goal_status_tone(string $status): string
{
    return match ($status) {
        'achieved', 'on_track' => 'tone-up',
        'behind' => 'tone-warn',
        'missed', 'no_source' => 'tone-down',
        default => 'tone-flat',
    };
}

/**
 * Hranice období cíle: [začátek, konec, počet dní] jako DateTimeImmutable. Neplatné datum = měsíc z dnešního dne.
 *
 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable, 2: int}
 */
function allstat_goal_period_bounds(string $type, string $start): array
{
    try {
        $ps = new DateTimeImmutable($start);
    } catch (Throwable) {
        $ps = new DateTimeImmutable('first day of this month');
    }
    $ps = $type === 'year' ? $ps->setDate((int) $ps->format('Y'), 1, 1) : $ps->modify('first day of this month');
    $ps = $ps->setTime(0, 0);
    $pe = $type === 'year' ? $ps->setDate((int) $ps->format('Y'), 12, 31) : $ps->modify('last day of this month');

    return [$ps, $pe, (int) $ps->diff($pe)->days + 1];
}

/** Popisek období česky (report pro AI): „prosinec 2026“, „rok 2026“. */
function allstat_goal_period_label_cs(string $type, string $start): string
{
    static $months = ['leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];
    [$ps] = allstat_goal_period_bounds($type, $start);

    return $type === 'year' ? 'rok ' . $ps->format('Y') : $months[(int) $ps->format('n') - 1] . ' ' . $ps->format('Y');
}

/** Popisek období v jazyce uživatele (rozhraní): „prosinec 2026“, „rok 2026“; měsíc a rok spojuje pevná mezera. */
function allstat_goal_period_label(string $type, string $start): string
{
    [$ps] = allstat_goal_period_bounds($type, $start);
    if ($type === 'year') {
        return str_replace(' ', "\u{00A0}", t('rok {year}', ['year' => $ps->format('Y')]));
    }

    return allstat_month_names()[(int) $ps->format('n') - 1] . "\u{00A0}" . $ps->format('Y');
}

/** Řádek z allstat_goals → pole s typy. */
function allstat_goal_hydrate(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'domain_id' => (int) $row['domain_id'],
        'metric' => (string) $row['metric'],
        'connection_id' => (int) $row['connection_id'],
        'period_type' => (string) $row['period_type'] === 'year' ? 'year' : 'month',
        'period_start' => substr((string) $row['period_start'], 0, 10),
        'target' => (float) $row['target_value'],
        'direction' => (string) $row['direction'] === 'down' ? 'down' : 'up',
        'note' => (string) ($row['note'] ?? ''),
        'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
        'created_by_name' => (string) ($row['created_by_name'] ?? ''),
        'updated_by_name' => (string) ($row['updated_by_name'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

/**
 * Cíle webu (volitelně jen období, která začínají v rozsahu [$from, $to]), seřazené od nejnovějšího období, roky před
 * měsíci, pak podle pořadí metrik v katalogu.
 */
function allstat_goals_for_domain(PDO $pdo, int $domainId, ?string $from = null, ?string $to = null): array
{
    $where = 'g.domain_id = ?';
    $params = [$domainId];
    if ($from !== null) {
        $where .= ' AND g.period_start >= ?';
        $params[] = $from;
    }
    if ($to !== null) {
        $where .= ' AND g.period_start <= ?';
        $params[] = $to;
    }
    $rows = allstat_fetch_all($pdo, "
        SELECT g.*, cu.name AS created_by_name, uu.name AS updated_by_name
        FROM allstat_goals g
        LEFT JOIN allstat_users cu ON cu.id = g.created_by
        LEFT JOIN allstat_users uu ON uu.id = g.updated_by
        WHERE $where
        ORDER BY g.period_start DESC, g.period_type DESC, g.id ASC
        LIMIT " . (ALLSTAT_GOALS_MAX_PER_DOMAIN + 50), $params);
    $goals = array_map('allstat_goal_hydrate', $rows);
    $order = array_flip(array_keys(allstat_goal_metrics()));
    usort($goals, static fn (array $a, array $b): int => [$b['period_start'], $b['period_type'], $order[$a['metric']] ?? 999, $a['connection_id'], $a['id']]
        <=> [$a['period_start'], $a['period_type'], $order[$b['metric']] ?? 999, $b['connection_id'], $b['id']]);

    return $goals;
}

/** Jeden cíl; null když neexistuje NEBO patří jinému webu (izolace webů). */
function allstat_goal_get(PDO $pdo, int $goalId, int $domainId): ?array
{
    $row = allstat_fetch_one($pdo, '
        SELECT g.*, cu.name AS created_by_name, uu.name AS updated_by_name
        FROM allstat_goals g
        LEFT JOIN allstat_users cu ON cu.id = g.created_by
        LEFT JOIN allstat_users uu ON uu.id = g.updated_by
        WHERE g.id = ? AND g.domain_id = ?
    ', [$goalId, $domainId]);

    return $row ? allstat_goal_hydrate($row) : null;
}

/**
 * Napojení webu pro cíle (jen nesoukromé sloupce): [id => id, provider_key, name, label, is_enabled, last_sync_at].
 * Vypnutá napojení jsou v seznamu taky, data se z nich počítají, dokud jsou uložená.
 */
function allstat_goal_connections(PDO $pdo, int $domainId): array
{
    $rows = allstat_fetch_all($pdo, '
        SELECT ds.id, ds.account_label, ds.is_enabled, ds.last_sync_at, s.provider_key, s.name
        FROM domain_sources ds
        INNER JOIN data_sources s ON s.id = ds.source_id
        WHERE ds.domain_id = ?
        ORDER BY s.name ASC, ds.id ASC
    ', [$domainId]);
    $out = [];
    foreach ($rows as $row) {
        $label = trim((string) ($row['account_label'] ?? ''));
        $out[(int) $row['id']] = [
            'id' => (int) $row['id'],
            'provider_key' => (string) $row['provider_key'],
            'name' => (string) $row['name'],
            'label' => $label,
            'is_enabled' => (int) $row['is_enabled'] === 1,
            'last_sync_at' => (string) ($row['last_sync_at'] ?? ''),
        ];
    }

    return $out;
}

/** Název zdroje cíle: „Meta Ads (Firma s.r.o.)“; u metrik webu „Google Analytics“ nebo „Search Console“. */
function allstat_goal_source_name(array $goal, array $connections): string
{
    $meta = allstat_goal_metrics()[$goal['metric']] ?? null;
    if ($meta !== null && $meta['group'] === 'web') {
        return ($meta['source'] ?? 'ga4') === 'gsc' ? 'Search Console' : 'Google Analytics';
    }
    $conn = $connections[$goal['connection_id']] ?? null;
    if ($conn === null) {
        return '';
    }

    return $conn['name'] . ($conn['label'] !== '' && $conn['label'] !== $conn['name'] ? ' (' . $conn['label'] . ')' : '');
}

/**
 * Číslo z formuláře: „12 500“, „12500,5“, „12,500.5“, „12.500,5“ → float; null když to číslo není. Když jsou v čísle
 * čárka i tečka, desetinná je ta poslední. Jen jeden z nich: tisíce, když tvoří skupiny po třech a jde o oddělovač
 * tisíců jazyka rozhraní (angličtina čárka, čeština a slovenština tečka), jinak desetinná čárka nebo tečka.
 */
function allstat_goal_parse_number(mixed $value, ?string $locale = null): ?float
{
    if (is_int($value) || is_float($value)) {
        return is_finite((float) $value) ? (float) $value : null;
    }
    if (!is_string($value)) {
        return null;
    }
    $s = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', trim($value)) ?? '';
    $s = rtrim($s, '%×xX');
    if ($s === '' || !preg_match('/^-?[\d.,]+$/', $s)) {
        return null;
    }
    $locale ??= allstat_locale();
    $comma = strrpos($s, ',');
    $dot = strrpos($s, '.');
    if ($comma !== false && $dot !== false) {
        $decimal = $comma > $dot ? ',' : '.';
        $s = str_replace($decimal === ',' ? '.' : ',', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif ($comma !== false || $dot !== false) {
        $sep = $comma !== false ? ',' : '.';
        $thousands = $locale === 'en' ? ',' : '.';
        if ($sep === $thousands && preg_match('/^-?\d{1,3}(' . preg_quote($sep, '/') . '\d{3})+$/', $s)) {
            $s = str_replace($sep, '', $s);
        } else {
            $s = str_replace(',', '.', $s);
        }
    }
    if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
        return null;
    }

    return (float) $s;
}

/** Číslo do pole formuláře v jazyce rozhraní, bez oddělovače tisíců (12500 nebo 2,5). */
function allstat_goal_input_number(float $value): string
{
    $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');

    return allstat_locale() === 'en' ? $text : str_replace('.', ',', $text);
}

/**
 * Ověří a vyčistí vstup formuláře. Vrací [chyba|null, data].
 * $input = ['metric', 'connection_id', 'period' ('month:YYYY-MM' | 'year:YYYY'), 'target', 'direction' (up|down|auto), 'note'].
 */
function allstat_goal_clean_input(PDO $pdo, int $domainId, array $input): array
{
    $metrics = allstat_goal_metrics();
    $metric = (string) ($input['metric'] ?? '');
    if (!isset($metrics[$metric])) {
        return [t('Vyber metriku cíle.'), []];
    }
    $meta = $metrics[$metric];

    $connectionId = (int) ($input['connection_id'] ?? 0);
    if ($meta['group'] === 'web') {
        $connectionId = 0;
    } else {
        $conn = $connectionId > 0 ? allstat_fetch_one($pdo, '
            SELECT ds.id, s.provider_key FROM domain_sources ds INNER JOIN data_sources s ON s.id = ds.source_id
            WHERE ds.id = ? AND ds.domain_id = ?
        ', [$connectionId, $domainId]) : null;
        if (!$conn) {
            return [t('Vybrané napojení zdroje neexistuje nebo patří jinému webu.'), []];
        }
        if (!in_array((string) $conn['provider_key'], allstat_goal_metric_providers($metric), true)) {
            return [t('Tahle metrika pro vybraný zdroj neexistuje.'), []];
        }
    }

    $period = (string) ($input['period'] ?? '');
    if (preg_match('/^month:(\d{4})-(\d{2})$/', $period, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
        $periodType = 'month';
        $periodStart = sprintf('%04d-%02d-01', (int) $m[1], (int) $m[2]);
    } elseif (preg_match('/^year:(\d{4})$/', $period, $m)) {
        $periodType = 'year';
        $periodStart = sprintf('%04d-01-01', (int) $m[1]);
    } else {
        return [t('Vyber období cíle (měsíc nebo rok).'), []];
    }
    $year = (int) substr($periodStart, 0, 4);
    if ($year < 2000 || $year > 2100) {
        return [t('Vyber období cíle (měsíc nebo rok).'), []];
    }

    $target = allstat_goal_parse_number($input['target'] ?? null);
    $target = $target === null ? null : round($target, 4);
    if ($target === null || $target <= 0 || $target > ALLSTAT_GOALS_TARGET_MAX) {
        return [t('Zadej cílovou hodnotu jako kladné číslo, například 12 500 nebo 2,5.'), []];
    }

    $direction = (string) ($input['direction'] ?? 'auto');
    if (!in_array($direction, ['up', 'down'], true)) {
        $direction = $meta['direction'];
    }

    $note = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim((string) ($input['note'] ?? ''))) ?? '';
    $note = preg_replace('/\s+/u', ' ', $note) ?? $note;
    $note = mb_substr(trim($note), 0, ALLSTAT_GOALS_NOTE_LENGTH);

    return [null, [
        'metric' => $metric,
        'connection_id' => $connectionId,
        'period_type' => $periodType,
        'period_start' => $periodStart,
        'target' => $target,
        'direction' => $direction,
        'note' => $note,
    ]];
}

/**
 * Založí ($goalId = null) nebo upraví cíl webu. Vrací ['ok' => bool, 'id' => int, 'message' => string].
 * Hlášky jsou už v jazyce uživatele (t()).
 */
function allstat_goal_save(PDO $pdo, int $domainId, ?int $goalId, array $input, ?int $userId = null): array
{
    $fail = static fn (string $message): array => ['ok' => false, 'id' => (int) $goalId, 'message' => $message];

    if (!allstat_fetch_one($pdo, 'SELECT id FROM domains WHERE id = ?', [$domainId])) {
        return $fail(t('Web neexistuje.'));
    }
    if ($goalId !== null && !allstat_goal_get($pdo, $goalId, $domainId)) {
        return $fail(t('Cíl neexistuje nebo patří jinému webu.'));
    }

    [$error, $clean] = allstat_goal_clean_input($pdo, $domainId, $input);
    if ($error !== null) {
        return $fail($error);
    }

    $duplicate = allstat_fetch_one($pdo, '
        SELECT id FROM allstat_goals
        WHERE domain_id = ? AND metric = ? AND connection_id = ? AND period_type = ? AND period_start = ?' . ($goalId !== null ? ' AND id <> ?' : ''),
        array_merge([$domainId, $clean['metric'], $clean['connection_id'], $clean['period_type'], $clean['period_start']], $goalId !== null ? [$goalId] : []));
    if ($duplicate) {
        return $fail(t('Pro tuto metriku, zdroj a období už cíl existuje. Uprav ten stávající.'));
    }

    try {
        if ($goalId !== null) {
            $pdo->prepare('
                UPDATE allstat_goals
                SET metric = ?, connection_id = ?, period_type = ?, period_start = ?, target_value = ?, direction = ?, note = ?, updated_by = ?
                WHERE id = ? AND domain_id = ?
            ')->execute([$clean['metric'], $clean['connection_id'], $clean['period_type'], $clean['period_start'], $clean['target'], $clean['direction'],
                $clean['note'] !== '' ? $clean['note'] : null, $userId, $goalId, $domainId]);

            return ['ok' => true, 'id' => $goalId, 'message' => t('Cíl byl uložen.')];
        }

        $count = (int) (allstat_fetch_one($pdo, 'SELECT COUNT(*) AS c FROM allstat_goals WHERE domain_id = ?', [$domainId])['c'] ?? 0);
        if ($count >= ALLSTAT_GOALS_MAX_PER_DOMAIN) {
            return $fail(t('Web může mít nejvýše {max} cílů. Smaž staré cíle, které už nepotřebuješ.', ['max' => ALLSTAT_GOALS_MAX_PER_DOMAIN]));
        }
        $pdo->prepare('
            INSERT INTO allstat_goals (domain_id, metric, connection_id, period_type, period_start, target_value, direction, note, created_by, updated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([$domainId, $clean['metric'], $clean['connection_id'], $clean['period_type'], $clean['period_start'], $clean['target'], $clean['direction'],
            $clean['note'] !== '' ? $clean['note'] : null, $userId, $userId]);

        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'message' => t('Cíl byl vytvořen.')];
    } catch (Throwable $exception) {
        error_log('AllStat goal save: ' . $exception->getMessage());

        return $fail(t('Cíl se nepodařilo uložit.'));
    }
}

/** Smaže cíl webu; false když neexistuje nebo patří jinému webu. */
function allstat_goal_delete(PDO $pdo, int $goalId, int $domainId): bool
{
    $statement = $pdo->prepare('DELETE FROM allstat_goals WHERE id = ? AND domain_id = ?');
    $statement->execute([$goalId, $domainId]);

    return $statement->rowCount() > 0;
}

/**
 * Zkopíruje měsíční cíle webu z měsíce $monthStart (YYYY-MM-01) na následující měsíc. Cíle, které tam už jsou
 * (stejná metrika, zdroj a období), se přeskočí (skipped), cíle odebraného napojení se nekopírují (orphaned) a co se
 * nevejde do limitu cílů webu, taky ne (limited). Vrací ['copied', 'skipped', 'orphaned', 'limited' => int, 'target' => 'YYYY-MM-01'].
 */
function allstat_goals_copy_month(PDO $pdo, int $domainId, string $monthStart, ?int $userId = null): array
{
    [$ps] = allstat_goal_period_bounds('month', $monthStart);
    $next = $ps->modify('first day of next month')->format('Y-m-d');
    $source = allstat_fetch_all($pdo, "SELECT metric, connection_id, target_value, direction, note FROM allstat_goals WHERE domain_id = ? AND period_type = 'month' AND period_start = ?", [$domainId, $ps->format('Y-m-d')]);
    $count = (int) (allstat_fetch_one($pdo, 'SELECT COUNT(*) AS c FROM allstat_goals WHERE domain_id = ?', [$domainId])['c'] ?? 0);
    $insert = $pdo->prepare("INSERT IGNORE INTO allstat_goals (domain_id, metric, connection_id, period_type, period_start, target_value, direction, note, created_by, updated_by)
        VALUES (?, ?, ?, 'month', ?, ?, ?, ?, ?, ?)");
    $connections = allstat_goal_connections($pdo, $domainId);
    $copied = $skipped = $orphaned = $limited = 0;
    foreach ($source as $row) {
        if (allstat_goal_is_orphan(['metric' => (string) $row['metric'], 'connection_id' => (int) $row['connection_id']], $connections)) {
            $orphaned++;
            continue;
        }
        if ($count + $copied >= ALLSTAT_GOALS_MAX_PER_DOMAIN) {
            $limited++;
            continue;
        }
        $insert->execute([$domainId, (string) $row['metric'], (int) $row['connection_id'], $next, (float) $row['target_value'], (string) $row['direction'], $row['note'], $userId, $userId]);
        if ($insert->rowCount() > 0) {
            $copied++;
        } else {
            $skipped++;
        }
    }

    return ['copied' => $copied, 'skipped' => $skipped, 'orphaned' => $orphaned, 'limited' => $limited, 'target' => $next];
}

/* ------------------------------------------------------------------------------------------------
 * Výpočet plnění
 * ---------------------------------------------------------------------------------------------- */

/** Denní toky zdroje, podle kterých se pozná den s daty (snímky stavu se ukládají v den synchronizace). */
function allstat_goal_flow_keys(string $providerKey): array
{
    return match ($providerKey) {
        'facebook_pages' => ['page_impressions', 'reach', 'engagements'],
        'instagram_business' => ['reach', 'views'],
        'linkedin_company' => ['impressions', 'clicks'],
        'meta_ads' => ['spend', 'impressions'],
        'google_ads', 'microsoft_ads', 'openai_ads', 'tiktok_ads' => ['cost', 'impressions'],
        'bing_wmt' => ['clicks', 'impressions'],
        'google_business' => ['impressions'],
        'google_merchant' => ['clicks', 'impressions'],
        'youtube' => ['views'],
        'clarity' => ['sessions'],
        'leadhub', 'ecomail' => ['emails_sent', 'orders', 'new_contacts'],
        'woocommerce' => ['orders'],
        default => [],
    };
}

/** Kontext zdroje cíle pro dotazy: web (sloupec, podle kterého se pozná den s daty) nebo napojení. */
function allstat_goal_source_ctx(array $meta, ?array $conn): array
{
    if ($meta['group'] === 'web') {
        return ['web' => true, 'provider' => (string) ($meta['source'] ?? 'ga4'), 'probe' => ($meta['source'] ?? 'ga4') === 'gsc' ? 'impressions' : 'visits', 'zeroFill' => false];
    }
    $pk = (string) ($conn['provider_key'] ?? '');

    return [
        'web' => false,
        'provider' => $pk,
        'connectionId' => (int) ($conn['id'] ?? 0),
        'zeroFill' => in_array($pk, ALLSTAT_GOALS_ZERO_FILL, true),
        'flowKeys' => allstat_goal_flow_keys($pk),
        // YouTube ukládá nuly i do dnů, kam analytika ještě nedorazila.
        'positiveOnly' => $pk === 'youtube',
        'lastSync' => (string) ($conn['last_sync_at'] ?? ''),
    ];
}

/** Dny z rozsahu [$from, $to] jako seznam Y-m-d. */
function allstat_goal_days(string $from, string $to): array
{
    $out = [];
    for ($d = new DateTimeImmutable($from), $end = new DateTimeImmutable($to); $d <= $end; $d = $d->modify('+1 day')) {
        $out[] = $d->format('Y-m-d');
    }

    return $out;
}

/** Poslední den s daty toku zdroje nejvýš do $cap (Y-m-d), nebo null. */
function allstat_goal_latest_flow(PDO $pdo, int $domainId, array $ctx, string $cap): ?string
{
    if ($ctx['web']) {
        $row = allstat_fetch_one($pdo, 'SELECT MAX(metric_date) AS d FROM metrics_daily WHERE domain_id = ? AND ' . $ctx['probe'] . ' > 0 AND metric_date <= ?', [$domainId, $cap]);
        $latest = !empty($row['d']) ? (string) $row['d'] : null;
    } else {
        $latest = null;
        if ($ctx['flowKeys']) {
            $ph = implode(',', array_fill(0, count($ctx['flowKeys']), '?'));
            $row = allstat_fetch_one($pdo, "SELECT MAX(metric_date) AS d FROM provider_metrics_daily
                WHERE domain_id = ? AND connection_id = ? AND COALESCE(dimension, '') = '' AND metric_key IN ($ph)"
                . ($ctx['positiveOnly'] ? ' AND metric_value > 0' : '') . ' AND metric_date <= ?',
                array_merge([$domainId, $ctx['connectionId']], $ctx['flowKeys'], [$cap]));
            $latest = !empty($row['d']) ? (string) $row['d'] : null;
        }
        if ($ctx['zeroFill'] && $ctx['lastSync'] !== '' && !($ctx['provider'] === 'woocommerce' && !allstat_woo_history_ready($pdo, (int) $ctx['connectionId']))) {
            // Reklama a e-mail: důkazem, že se stahovalo, je den poslední synchronizace (den bez kampaně nemá řádek).
            $syncDay = substr($ctx['lastSync'], 0, 10);
            $syncDay = $syncDay < $cap ? $syncDay : $cap;
            if ($latest === null || $syncDay > $latest) {
                $latest = $syncDay;
            }
        }
    }

    return $latest;
}

/** Dny s daty v rozsahu (klíče Y-m-d). U reklamy a e-mailu všechny dny rozsahu (chybějící den = nula). */
function allstat_goal_covered_days(PDO $pdo, int $domainId, array $ctx, string $from, string $to): array
{
    if ($to < $from) {
        return [];
    }
    if (!$ctx['web'] && $ctx['zeroFill']) {
        return array_fill_keys(allstat_goal_days($from, $to), true);
    }
    if ($ctx['web']) {
        $rows = allstat_fetch_all($pdo, 'SELECT metric_date AS d FROM metrics_daily WHERE domain_id = ? AND ' . $ctx['probe'] . ' > 0 AND metric_date BETWEEN ? AND ?', [$domainId, $from, $to]);
    } else {
        if (!$ctx['flowKeys']) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ctx['flowKeys']), '?'));
        $rows = allstat_fetch_all($pdo, "SELECT DISTINCT metric_date AS d FROM provider_metrics_daily
            WHERE domain_id = ? AND connection_id = ? AND COALESCE(dimension, '') = '' AND metric_key IN ($ph)"
            . ($ctx['positiveOnly'] ? ' AND metric_value > 0' : '') . ' AND metric_date BETWEEN ? AND ?',
            array_merge([$domainId, $ctx['connectionId']], $ctx['flowKeys'], [$from, $to]));
    }
    $out = [];
    foreach ($rows as $row) {
        $out[substr((string) $row['d'], 0, 10)] = true;
    }

    return $out;
}

/** Denní hodnoty součtové metriky v rozsahu: [Y-m-d => float]. */
function allstat_goal_daily_values(PDO $pdo, int $domainId, array $ctx, string $metric, string $from, string $to): array
{
    $meta = allstat_goal_metrics()[$metric] ?? null;
    if ($meta === null || $to < $from) {
        return [];
    }
    if ($ctx['web']) {
        $column = (string) ($meta['column'] ?? '');
        if (!in_array($column, ['visits', 'new_users', 'conversions', 'revenue', 'clicks', 'impressions'], true)) {
            return [];
        }
        $rows = allstat_fetch_all($pdo, "SELECT metric_date AS d, $column AS v FROM metrics_daily WHERE domain_id = ? AND metric_date BETWEEN ? AND ?", [$domainId, $from, $to]);
    } else {
        $key = $meta['providers'][$ctx['provider']] ?? null;
        if ($key === null) {
            return [];
        }
        $rows = allstat_fetch_all($pdo, "SELECT metric_date AS d, SUM(metric_value) AS v FROM provider_metrics_daily
            WHERE domain_id = ? AND connection_id = ? AND metric_key = ? AND COALESCE(dimension, '') = '' AND metric_date BETWEEN ? AND ?
            GROUP BY metric_date", [$domainId, $ctx['connectionId'], $key, $from, $to]);
    }
    $out = [];
    foreach ($rows as $row) {
        $out[substr((string) $row['d'], 0, 10)] = (float) $row['v'];
    }

    return $out;
}

/**
 * Dny s nenulovou hodnotou ([Y-m-d => true]). Nula den s daty nedokazuje: GA4 a Search Console sdílí řádek
 * metrics_daily (den s návštěvami a bez dat Search Console má kliknutí 0) a YouTube ukládá nuly předem.
 */
function allstat_goal_nonzero_days(array $values): array
{
    return array_fill_keys(array_keys(array_filter($values, static fn (float $v): bool => $v != 0.0)), true);
}

/** Cíl bez metriky z katalogu, nebo cíl zdroje, jehož napojení už neexistuje či je jiného typu (stav no_source). */
function allstat_goal_is_orphan(array $goal, array $connections): bool
{
    $meta = allstat_goal_metrics()[$goal['metric']] ?? null;
    if ($meta === null) {
        return true;
    }
    if ($meta['group'] !== 'source') {
        return false;
    }
    $conn = $connections[(int) $goal['connection_id']] ?? null;

    return $conn === null || !in_array((string) $conn['provider_key'], allstat_goal_metric_providers($goal['metric']), true);
}

/** Stejný den loni (29. 2. → 28. 2.). */
function allstat_goal_last_year_day(string $day): string
{
    [$y, $m, $d] = array_map('intval', explode('-', $day));
    $y--;
    if ($m === 2 && $d === 29) {
        $d = 28;
    }

    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

/**
 * Váhy dnů období podle tvaru stejného období loni: [Y-m-d => podíl], součet 1. Null, když loňská data za celé
 * období nejsou (zdroj tehdy nesbíral každý den, nebo součet je nulový či obsahuje záporné dny), nebo jsou tak řídká,
 * že tvar nic neříká: nenulová musí být aspoň polovina dní (jediný loňský klik 3. 12. by jinak čekal splnění
 * celého cíle už 3. 12.), u roku aspoň polovina měsíců (tvar po měsících), jinak se počítá rovnoměrně.
 */
function allstat_goal_seasonal_weights(PDO $pdo, int $domainId, array $ctx, string $metric, DateTimeImmutable $ps, DateTimeImmutable $pe): ?array
{
    $lyFrom = allstat_goal_last_year_day($ps->format('Y-m-d'));
    $lyTo = allstat_goal_last_year_day($pe->format('Y-m-d'));
    $lyDays = allstat_goal_days($lyFrom, $lyTo);

    if (!$ctx['web'] && $ctx['zeroFill']) {
        // Reklama a e-mail: loni se sbíralo, když tahle metrika napojení má data před začátkem loňského období a po jeho
        // konci. Jen klíč metriky: Ecomail přepočítává nové kontakty z celé historie, takže jiné klíče sahají dál do minulosti.
        $key = allstat_goal_metrics()[$metric]['providers'][$ctx['provider']] ?? null;
        $span = $key === null ? null : allstat_fetch_one($pdo, "SELECT MIN(metric_date) AS f, MAX(metric_date) AS l FROM provider_metrics_daily
            WHERE domain_id = ? AND connection_id = ? AND metric_key = ? AND COALESCE(dimension, '') = ''", [$domainId, $ctx['connectionId'], $key]);
        if (empty($span['f']) || (string) $span['f'] > $lyFrom || (string) $span['l'] < $lyTo) {
            return null;
        }
    } elseif (count(allstat_goal_covered_days($pdo, $domainId, $ctx, $lyFrom, $lyTo)) < count($lyDays)) {
        return null;
    }

    $ly = allstat_goal_daily_values($pdo, $domainId, $ctx, $metric, $lyFrom, $lyTo);
    $weights = [];
    $total = 0.0;
    foreach (allstat_goal_days($ps->format('Y-m-d'), $pe->format('Y-m-d')) as $day) {
        $v = $ly[allstat_goal_last_year_day($day)] ?? 0.0;
        if ($v < 0) {
            return null;
        }
        $weights[$day] = $v;
        $total += $v;
    }
    if ($total <= 0) {
        return null;
    }
    // Delší období (rok) bere tvar po měsících: loňský součet měsíce se rozloží rovnoměrně na jeho dny, takže i řídká
    // metrika (objednávky jen v některých dnech) dá použitelný sezónní tvar. Hustota se pak posuzuje po měsících.
    $buckets = [];
    foreach ($weights as $day => $v) {
        $buckets[count($weights) > 31 ? substr($day, 0, 7) : $day][$day] = $v;
    }
    $nonZero = 0;
    foreach ($buckets as $bucket) {
        $sum = array_sum($bucket);
        $nonZero += $sum > 0 ? 1 : 0;
        foreach ($bucket as $day => $_) {
            $weights[$day] = $sum / count($bucket);
        }
    }
    if ($nonZero * 2 < count($buckets)) {
        return null;
    }
    foreach ($weights as $day => $v) {
        $weights[$day] = $v / $total;
    }

    return $weights;
}

/**
 * Plnění jednoho cíle k dnešku (nebo k $today). Vrací:
 * status (achieved | on_track | behind | missed | no_data | upcoming | no_source), actual, target, progress (skutečnost ÷ cíl),
 * expected (očekávaný stav k poslednímu dni s daty), forecast (prognóza konce období) a forecastLinear / forecastSeasonal,
 * method (seasonal | linear | state | ratio), dataThrough (poslední den s daty), daysWithData, daysElapsed, periodDays,
 * missingDays (dny bez dat do dataThrough), final (data za celé období, nebo od jeho konce uběhlo víc než ALLSTAT_GOALS_CLOSE_AFTER
 * dní; stav uzavřeného období se rozhoduje ze skutečnosti), zeroBase (poměr „méně je lépe“ s nulovým jmenovatelem: útrata bez
 * konverzí), currency (ISO kód nebo '').
 */
function allstat_goal_evaluate(PDO $pdo, array $goal, array $connections, ?DateTimeImmutable $today = null): array
{
    $today = ($today ?? new DateTimeImmutable('today'))->setTime(0, 0);
    $metrics = allstat_goal_metrics();
    $meta = $metrics[$goal['metric']] ?? null;
    [$ps, $pe, $n] = allstat_goal_period_bounds($goal['period_type'], $goal['period_start']);
    $conn = $meta !== null && $meta['group'] === 'source' ? ($connections[$goal['connection_id']] ?? null) : null;
    $providerKey = (string) ($conn['provider_key'] ?? ($meta['source'] ?? ''));

    $out = [
        'goal' => $goal,
        'label' => allstat_goal_metric_label($goal['metric'], $providerKey),
        'source' => allstat_goal_source_name($goal, $connections),
        'provider' => $providerKey,
        'kind' => (string) ($meta['kind'] ?? 'sum'),
        'unit' => (string) ($meta['unit'] ?? 'count'),
        'direction' => $goal['direction'],
        'periodStart' => $ps->format('Y-m-d'),
        'periodEnd' => $pe->format('Y-m-d'),
        'periodDays' => $n,
        'status' => 'no_data',
        'target' => (float) $goal['target'],
        'actual' => null,
        'progress' => null,
        'expected' => null,
        'forecast' => null,
        'forecastLinear' => null,
        'forecastSeasonal' => null,
        'method' => null,
        'dataThrough' => null,
        'daysWithData' => 0,
        'daysElapsed' => 0,
        'missingDays' => 0,
        'final' => false,
        'zeroBase' => false,
        'currency' => '',
        'base' => null,
        'baseDate' => null,
    ];
    if (allstat_goal_is_orphan($goal, $connections)) {
        $out['status'] = 'no_source';

        return $out;
    }
    if ($meta['unit'] === 'money' && $conn !== null) {
        $out['currency'] = in_array($providerKey, ['leadhub', 'ecomail'], true)
            ? allstat_email_currency($pdo, $conn['id'])
            : allstat_ads_currency($pdo, $providerKey, $conn['id'], $conn['label']);
    }
    if ($ps > $today) {
        $out['status'] = 'upcoming';

        return $out;
    }

    $domainId = (int) $goal['domain_id'];
    $ctx = allstat_goal_source_ctx($meta, $conn);
    $target = (float) $goal['target'];
    $up = $goal['direction'] !== 'down';
    $meets = static fn (float $value): bool => $up ? $value >= $target : $value <= $target;

    try {
        if ($meta['kind'] === 'state') {
            return allstat_goal_evaluate_state($pdo, $out, $meta, $ctx, $ps, $pe, $today, $meets);
        }

        // Součty a poměry: data nejvýš do včerejška (dnešek je neúplný) a do konce období.
        $yesterday = $today->modify('-1 day')->format('Y-m-d');
        $cap = min($pe->format('Y-m-d'), $yesterday);
        $latest = $cap >= $ps->format('Y-m-d') ? allstat_goal_latest_flow($pdo, $domainId, $ctx, $cap) : null;
        if ($latest === null || $latest < $ps->format('Y-m-d')) {
            return $out;
        }
        $from = $ps->format('Y-m-d');
        $covered = allstat_goal_covered_days($pdo, $domainId, $ctx, $from, $latest);
        $out['dataThrough'] = $latest;
        $out['daysElapsed'] = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($latest))->days + 1;
        $out['final'] = $latest >= $pe->format('Y-m-d') || $today > $pe->modify('+' . ALLSTAT_GOALS_CLOSE_AFTER . ' days');

        if ($meta['kind'] === 'ratio') {
            [$numKey, $denKey, $scale] = $meta['ratio'];
            $num = allstat_goal_daily_values($pdo, $domainId, $ctx, $numKey, $from, $latest);
            $den = allstat_goal_daily_values($pdo, $domainId, $ctx, $denKey, $from, $latest);
            $covered += allstat_goal_nonzero_days($num) + allstat_goal_nonzero_days($den);
            $out['daysWithData'] = count($covered);
            $out['missingDays'] = max(0, $out['daysElapsed'] - $out['daysWithData']);
            $denSum = array_sum($den);
            if ($denSum <= 0) {
                // Méně je lépe (PNO, cena za konverzi): útrata bez konverzí je nejhorší stav, ne „bez dat“.
                if (!$up && array_sum($num) > 0) {
                    $out['zeroBase'] = true;
                    $out['method'] = 'ratio';
                    $out['expected'] = $target;
                    $out['status'] = $out['final'] ? 'missed' : 'behind';
                }

                return $out;
            }
            $actual = array_sum($num) / $denSum * $scale;
            $out['actual'] = $actual;
            $out['progress'] = $actual / $target;
            $out['expected'] = $target;
            $out['forecast'] = $actual;
            $out['method'] = 'ratio';
            $out['status'] = $out['final'] ? ($meets($actual) ? 'achieved' : 'missed') : ($meets($actual) ? 'on_track' : 'behind');

            return $out;
        }

        $values = allstat_goal_daily_values($pdo, $domainId, $ctx, $goal['metric'], $from, $latest);
        $covered += allstat_goal_nonzero_days($values);
        $actual = array_sum($values);
        $out['daysWithData'] = count($covered);
        $out['missingDays'] = max(0, $out['daysElapsed'] - $out['daysWithData']);
        $out['actual'] = $actual;
        $out['progress'] = $actual / $target;

        $shareLinear = count($covered) / $n;
        $out['forecastLinear'] = $shareLinear > 0 ? $actual / $shareLinear : null;
        $share = $shareLinear;
        $out['method'] = 'linear';
        $weights = allstat_goal_seasonal_weights($pdo, $domainId, $ctx, $goal['metric'], $ps, $pe);
        if ($weights !== null) {
            $shareSeasonal = 0.0;
            foreach ($covered as $day => $_) {
                $shareSeasonal += $weights[$day] ?? 0.0;
            }
            if ($shareSeasonal > 0) {
                $out['forecastSeasonal'] = $actual / $shareSeasonal;
                $share = $shareSeasonal;
                $out['method'] = 'seasonal';
            }
        }
        $out['expected'] = $target * $share;
        $out['forecast'] = $share > 0 ? $actual / $share : null;
        // Běžící období podle prognózy; uzavřené ze skutečnosti (dny bez dat ukazuje missingDays, nedopočítávají se,
        // dopočet tempem zůstává ve forecastLinear a forecastSeasonal).
        $estimate = $out['forecast'] ?? $actual;
        if ($out['final']) {
            $out['forecast'] = $actual;
        }

        if ($up) {
            $out['status'] = $actual >= $target ? 'achieved' : ($out['final'] ? 'missed' : ($estimate >= $target ? 'on_track' : 'behind'));
        } else {
            $out['status'] = $actual > $target ? 'missed' : ($out['final'] ? 'achieved' : ($estimate <= $target ? 'on_track' : 'behind'));
        }
    } catch (Throwable $exception) {
        error_log('AllStat goal evaluate: ' . $exception->getMessage());
        $out['status'] = 'no_data';
    }

    return $out;
}

/** Stavová metrika (sledující, odběratelé): hodnota k poslednímu snímku, přímka od stavu na začátku období k cíli. */
function allstat_goal_evaluate_state(PDO $pdo, array $out, array $meta, array $ctx, DateTimeImmutable $ps, DateTimeImmutable $pe, DateTimeImmutable $today, callable $meets): array
{
    $key = $meta['providers'][$ctx['provider']] ?? null;
    if ($key === null) {
        return $out;
    }
    $cap = min($pe->format('Y-m-d'), $today->format('Y-m-d'));
    $rows = allstat_fetch_all($pdo, "SELECT metric_date AS d, metric_value AS v FROM provider_metrics_daily
        WHERE domain_id = ? AND connection_id = ? AND metric_key = ? AND COALESCE(dimension, '') = '' AND metric_date BETWEEN ? AND ?
        ORDER BY metric_date ASC", [(int) $out['goal']['domain_id'], $ctx['connectionId'], $key, $ps->modify('-' . ALLSTAT_GOALS_STATE_LOOKBACK . ' days')->format('Y-m-d'), $cap]);
    $before = null;
    $beforeDay = null;
    $inPeriod = [];
    foreach ($rows as $row) {
        $day = substr((string) $row['d'], 0, 10);
        if ($day < $ps->format('Y-m-d')) {
            $before = (float) $row['v'];
            $beforeDay = $day;
        } else {
            $inPeriod[$day] = (float) $row['v'];
        }
    }
    if (!$inPeriod) {
        return $out;
    }
    $latestDay = (string) array_key_last($inPeriod);
    $actual = $inPeriod[$latestDay];
    if ($before !== null) {
        $baseDate = new DateTimeImmutable((string) $beforeDay);
        $base = $before;
    } else {
        $baseDate = new DateTimeImmutable((string) array_key_first($inPeriod));
        $base = $inPeriod[array_key_first($inPeriod)];
    }
    $span = (int) $baseDate->diff($pe)->days;
    $elapsed = (int) $baseDate->diff(new DateTimeImmutable($latestDay))->days;
    $f = $span > 0 ? min(1.0, $elapsed / $span) : 1.0;
    $target = (float) $out['target'];

    $out['actual'] = $actual;
    $out['progress'] = $actual / $target;
    $out['base'] = $base;
    $out['baseDate'] = $baseDate->format('Y-m-d');
    $out['dataThrough'] = $latestDay;
    $out['daysWithData'] = count($inPeriod);
    $out['daysElapsed'] = (int) $ps->diff(new DateTimeImmutable($latestDay))->days + 1;
    $out['expected'] = $base + ($target - $base) * $f;
    $out['forecast'] = $f > 0 ? $base + ($actual - $base) / $f : $actual;
    $out['forecastLinear'] = $out['forecast'];
    $out['method'] = 'state';
    // Snímky se zpětně nedoplňují: po konci období je poslední snímek konečný stav.
    $out['final'] = $today > $pe;
    $out['status'] = $meets($actual) ? 'achieved' : ($out['final'] ? 'missed' : ($meets((float) $out['forecast']) ? 'on_track' : 'behind'));

    return $out;
}

/**
 * Hodnota cíle s jednotkou: 12 500 Kč, 2,35 %, 3,20×. $currency = ISO kód (CZK se píše „Kč“), '' = bez měny.
 * Čísla podle jazyka rozhraní (allstat_number); report pro AI běží česky.
 */
function allstat_goal_format(?float $value, string $unit, string $currency = ''): string
{
    if ($value === null) {
        return '–';
    }

    return match ($unit) {
        // Malé částky (cena za konverzi 2,50 €) s desetinami, jinak celé jednotky.
        'money' => trim(allstat_number($value, abs($value) < 100 && abs($value - round($value)) >= 0.005 ? 2 : 0) . ' ' . allstat_currency_label($currency)),
        'percent' => allstat_number($value, abs($value) >= 10 ? 1 : 2) . ' %',
        'multiple' => allstat_number($value, 2) . '×',
        default => allstat_number($value, (abs($value) < 100 && abs($value - round($value)) > 0.001) ? 1 : 0),
    };
}

/** Skutečnost poměru „méně je lépe“ s nulovým jmenovatelem (zeroBase). Česky, v rozhraní přes t(). */
function allstat_goal_zero_base_label(string $metric): string
{
    return $metric === 'ad_pno' ? 'Útrata bez hodnoty konverzí' : 'Útrata bez konverzí';
}

/** Plnění v procentech („70 %“) nebo „–“. */
function allstat_goal_progress_label(?float $progress): string
{
    return $progress === null ? '–' : allstat_percent($progress * 100, abs($progress) < 0.1 ? 1 : 0);
}

/**
 * Cíle aktuálního měsíce a roku pro kartu Plnění cílů: vyhodnocené, bez cílů se smazaným napojením, měsíční první.
 * $connectionIds = jen cíle těchto napojení (detail zdroje: jedno napojení, Reklamy: reklamní účty webu), null = všechny
 * cíle webu (Přehled, Přehled GA4 + GSC).
 *
 * @param list<int>|null $connectionIds
 * @return array{items: list<array>, month: string, year: string}
 */
function allstat_goals_dashboard(PDO $pdo, int $domainId, ?DateTimeImmutable $today = null, ?array $connectionIds = null): array
{
    $today ??= new DateTimeImmutable('today');
    $month = $today->modify('first day of this month')->format('Y-m-d');
    $year = $today->format('Y') . '-01-01';
    $goals = array_filter(allstat_goals_for_domain($pdo, $domainId, $year, $month), static fn (array $g): bool =>
        (($g['period_type'] === 'month' && $g['period_start'] === $month) || ($g['period_type'] === 'year' && $g['period_start'] === $year))
        && ($connectionIds === null || in_array($g['connection_id'], $connectionIds, true)));
    if (!$goals) {
        return ['items' => [], 'month' => $month, 'year' => $year];
    }
    $connections = allstat_goal_connections($pdo, $domainId);
    $items = [];
    foreach ($goals as $goal) {
        $ev = allstat_goal_evaluate($pdo, $goal, $connections, $today);
        if ($ev['status'] !== 'no_source') {
            $items[] = $ev;
        }
    }
    usort($items, static fn (array $a, array $b): int => ($a['goal']['period_type'] === 'year') <=> ($b['goal']['period_type'] === 'year'));

    return ['items' => $items, 'month' => $month, 'year' => $year];
}

/**
 * Cíle webu, jejichž období se překrývá s [$start, $end] (report pro AI), vyhodnocené k dnešku, nejnovější období první.
 * $connectionIds = jen cíle těchto napojení (detail zdroje), null = všechny. $skipOrphans vynechá cíle odebraných napojení
 * a $limit > 0 ořízne počet ještě před vyhodnocením (každý cíl stojí několik dotazů).
 */
function allstat_goals_overlapping(PDO $pdo, int $domainId, string $start, string $end, ?array $connectionIds = null, ?DateTimeImmutable $today = null, bool $skipOrphans = false, int $limit = 0): array
{
    $from = (new DateTimeImmutable($start))->modify('-1 year')->format('Y-m-d');
    $goals = array_filter(allstat_goals_for_domain($pdo, $domainId, $from, $end), static function (array $g) use ($start, $end, $connectionIds): bool {
        [$ps, $pe] = allstat_goal_period_bounds($g['period_type'], $g['period_start']);
        if ($ps->format('Y-m-d') > $end || $pe->format('Y-m-d') < $start) {
            return false;
        }

        return $connectionIds === null || in_array($g['connection_id'], $connectionIds, true);
    });
    if (!$goals) {
        return [];
    }
    $connections = allstat_goal_connections($pdo, $domainId);
    if ($skipOrphans) {
        $goals = array_filter($goals, static fn (array $g): bool => !allstat_goal_is_orphan($g, $connections));
    }
    if ($limit > 0) {
        $goals = array_slice($goals, 0, $limit);
    }
    $out = [];
    foreach ($goals as $goal) {
        $out[] = allstat_goal_evaluate($pdo, $goal, $connections, $today);
    }

    return $out;
}

/**
 * Reklamní napojení webu (pohled Reklamy a report pro AI z Reklam).
 *
 * @return list<int>
 */
function allstat_goal_ads_connection_ids(PDO $pdo, int $domainId): array
{
    return array_values(array_map('intval', array_keys(array_filter(allstat_goal_connections($pdo, $domainId),
        static fn (array $c): bool => in_array($c['provider_key'], ALLSTAT_GOALS_ADS_PROVIDERS, true)))));
}

/** Metoda tempa česky (report pro AI, MCP). */
function allstat_goal_method_label_cs(?string $method): string
{
    return match ($method) {
        'seasonal' => 'podle tvaru stejného období loni',
        'linear' => 'rovnoměrně',
        'state' => 'přímka od stavu na začátku období',
        'ratio' => 'poměr součtů za období',
        default => '–',
    };
}
