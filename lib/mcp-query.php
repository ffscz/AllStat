<?php

/**
 * MCP nástroj query_data: obecný dotaz nad daty, která AllStat ukládá (jen čtení, žádné volání API).
 *
 * Doplňuje hotové nástroje o „dlouhý ocas" otázek: konkrétní stránka, kampaň, událost, dotaz, region nebo
 * příspěvek, delší žebříčky (až 500 řádků), vývoj v čase po dnech, týdnech či měsících a srovnání
 * s předchozím obdobím nebo meziročně. Datové sady popisuje registr allstat_mcp_query_datasets().
 *
 * Bezpečnost: názvy tabulek, sloupců a SQL výrazy pocházejí jen z registru; hodnoty filtrů jdou vždy jako
 * parametry a LIKE se escapuje. Texty z dat (cesty, kampaně, dotazy, příspěvky) jdou přes sanitizér MCP.
 */

const ALLSTAT_MCP_QUERY_MAX_ROWS = 500;
const ALLSTAT_MCP_QUERY_SERIES_ROWS = 20;
const ALLSTAT_MCP_QUERY_MAX_POINTS = 4000;

/**
 * Registr datových sad. kind: web (potřebuje Google Analytics), gsc (Search Console), source (napojení
 * podle source_id). dims: alias => sloupec; metrics: alias => SQL agregace; ratio = metriky, které nejsou
 * součtem (bez podílu z celku); text = výraz, ve kterém hledá filter.
 */
function allstat_mcp_query_datasets(): array
{
    static $ds = null;
    if ($ds !== null) {
        return $ds;
    }
    $s = static fn (string $c): string => 'SUM(' . $c . ')';
    $usersNote = 'users je součet denních uživatelů (kdo přišel ve více dnech, je započten vícekrát).';
    $searchMetrics = [
        'clicks' => $s('clicks'),
        'impressions' => $s('impressions'),
        'ctr' => 'CASE WHEN SUM(impressions) > 0 THEN SUM(clicks) * 100 / SUM(impressions) ELSE 0 END',
        'position' => 'CASE WHEN SUM(impressions) > 0 THEN SUM(position * impressions) / SUM(impressions) ELSE AVG(position) END',
    ];
    $searchNote = 'ctr je v procentech, position průměrná pozice vážená zobrazeními (nižší je lepší). Search Console ukládá jen nejčastější položky (anonymizované dotazy chybí), součet řádků proto nemusí sedět s celkem webu.';

    $ds = [
        'pages' => ['kind' => 'web', 'label' => 'Stránky webu (Google Analytics, pagePath)', 'table' => 'pages_daily',
            'dims' => ['path' => 'path'], 'text' => 'path', 'primary' => 'views',
            'metrics' => ['views' => $s('views'), 'sessions' => $s('sessions'), 'conversions' => $s('conversions')],
            'note' => 'views = zobrazení stránky, sessions = návštěvy se zobrazením stránky, conversions = klíčové události v těchto návštěvách (součty dní).'],
        'landing_pages' => ['kind' => 'web', 'label' => 'Vstupní stránky (Google Analytics)', 'table' => 'landing_pages_daily',
            'dims' => ['path' => 'path'], 'text' => 'path', 'primary' => 'sessions',
            'metrics' => ['sessions' => $s('sessions'), 'conversions' => $s('conversions')],
            'note' => 'Stránka, na které návštěva začala.'],
        'channels' => ['kind' => 'web', 'label' => 'Kanály návštěvnosti (Google Analytics)', 'table' => 'traffic_sources_daily',
            'dims' => ['channel' => 'source'], 'text' => 'source', 'primary' => 'sessions',
            'metrics' => ['sessions' => $s('sessions'), 'conversions' => $s('conversions'), 'revenue' => $s('revenue')],
            'note' => 'Výchozí skupiny kanálů GA4 (Organické vyhledávání, Přímá návštěvnost, Odkazující weby…). revenue = GA4 totalRevenue v měně property, ukládá se od verze 1.5.5 (starší dny mají 0, dokud se GA4 znovu nestáhne).'],
        'devices' => ['kind' => 'web', 'label' => 'Zařízení (Google Analytics)', 'table' => 'device_daily',
            'dims' => ['device' => 'device'], 'text' => 'device', 'primary' => 'sessions',
            'metrics' => ['sessions' => $s('sessions'), 'users' => $s('users'), 'conversions' => $s('conversions')],
            'note' => $usersNote],
        'geo' => ['kind' => 'web', 'label' => 'Země a regiony (Google Analytics)', 'table' => 'geo_daily',
            'dims' => ['country' => 'country', 'region' => 'region'], 'text' => "CONCAT_WS(' ', country, region)", 'primary' => 'sessions',
            'metrics' => ['sessions' => $s('sessions'), 'users' => $s('users'), 'conversions' => $s('conversions')],
            'note' => 'Názvy zemí a regionů jsou anglicky (Czechia, Prague, Bavaria). ' . $usersNote],
        'events' => ['kind' => 'web', 'label' => 'Události (Google Analytics)', 'table' => 'events_daily',
            'dims' => ['event_name' => 'event_name'], 'text' => 'event_name', 'primary' => 'event_count',
            'metrics' => ['event_count' => $s('event_count'), 'key_events' => $s('key_events')],
            'note' => 'event_name je surový název z GA4 (generate_lead, form_submit, page_view…), key_events kolik z nich je klíčových (konverze).'],
        'referrers' => ['kind' => 'web', 'label' => 'Odkazující weby (Google Analytics)', 'table' => 'referrers_daily',
            'dims' => ['source' => 'source'], 'text' => 'source', 'primary' => 'sessions',
            'metrics' => ['sessions' => $s('sessions'), 'conversions' => $s('conversions')],
            'note' => 'Domény, ze kterých lidé přišli odkazem (médium referral).'],
        'ai_sources' => ['kind' => 'web', 'label' => 'AI asistenti (Google Analytics)', 'table' => 'ai_sources_daily',
            'dims' => ['source' => 'source'], 'text' => 'source', 'primary' => 'sessions',
            'metrics' => ['sessions' => $s('sessions'), 'conversions' => $s('conversions')],
            'note' => 'Návštěvy z ChatGPT, Perplexity, Gemini, Copilot, Claude… (jen když nástroj předá odkaz).'],
        'utm' => ['kind' => 'web', 'label' => 'Kampaně UTM (Google Analytics)', 'table' => 'utm_daily',
            'dims' => ['campaign' => 'campaign', 'source' => 'source', 'medium' => 'medium', 'content' => 'content', 'landing_page' => 'landing_page'],
            'default_group' => ['campaign', 'source', 'medium'],
            'text' => "CONCAT_WS(' ', campaign, source, medium, content, landing_page)", 'primary' => 'sessions',
            'metrics' => ['sessions' => $s('sessions'), 'conversions' => $s('conversions'), 'engaged_sessions' => $s('engaged_sessions'), 'revenue' => $s('revenue'),
                'engagement_rate' => 'CASE WHEN SUM(sessions) > 0 THEN SUM(engaged_sessions) * 100 / SUM(sessions) ELSE 0 END'],
            'ratio' => ['engagement_rate'],
            'note' => 'Návštěvy s parametry kampaně (UTM). Organická, přímá a odkazující návštěvnost bez kampaně tu není. engagement_rate v procentech. revenue = GA4 totalRevenue (od verze 1.5.5)'],
        'items' => ['kind' => 'web', 'label' => 'Produkty e-shopu (Google Analytics)', 'table' => 'items_daily',
            'dims' => ['item_name' => 'item_name'], 'text' => 'item_name', 'primary' => 'items_viewed',
            'metrics' => ['items_viewed' => $s('items_viewed'), 'items_added_to_cart' => $s('items_added_to_cart'), 'items_purchased' => $s('items_purchased'), 'item_revenue' => $s('item_revenue')],
            'note' => 'Jen weby s měřením e-commerce v GA4.'],
        'demographics' => ['kind' => 'web', 'label' => 'Věk a pohlaví (Google Analytics)', 'table' => 'demographics_daily',
            'dims' => ['age_bracket' => 'age_bracket', 'gender' => 'gender'], 'text' => "CONCAT_WS(' ', age_bracket, gender)", 'primary' => 'users',
            'metrics' => ['users' => $s('users')],
            'note' => 'Modelovaný odhad Google Signals, malé skupiny GA4 skrývá. ' . $usersNote],
        'funnel_events' => ['kind' => 'web', 'label' => 'Eventy trychtýřů podle zdroje (Google Analytics)', 'table' => 'events_source_daily',
            'dims' => ['event_name' => 'event_name', 'channel' => 'channel', 'source' => 'source', 'medium' => 'medium', 'campaign' => 'campaign'],
            'default_group' => ['event_name', 'channel'],
            'text' => "CONCAT_WS(' ', event_name, channel, source, medium, campaign)", 'primary' => 'event_count',
            'metrics' => ['event_count' => $s('event_count')],
            'note' => 'Jen eventy, které jsou kroky aktivních trychtýřů, rozpadlé podle kanálu, zdroje, média a kampaně. Plní se až od vytvoření trychtýře.'],
        'web_daily' => ['kind' => 'web', 'special' => 'web_daily', 'label' => 'Souhrn webu (Google Analytics + Search Console)', 'table' => 'metrics_daily',
            'dims' => [], 'primary' => 'visits',
            'metrics' => [
                'visits' => $s('visits'), 'engaged_sessions' => $s('engaged_sessions'), 'engagement_time_sec' => $s('engagement_time_sec'),
                'users' => $s('users_count'), 'new_users' => $s('new_users'), 'conversions' => $s('conversions'), 'revenue' => $s('revenue'),
                'clicks' => $s('clicks'), 'impressions' => $s('impressions'),
                'engagement_rate' => 'CASE WHEN SUM(visits) > 0 THEN SUM(engaged_sessions) * 100 / SUM(visits) ELSE 0 END',
                'conversion_rate' => 'CASE WHEN SUM(visits) > 0 THEN SUM(conversions) * 100 / SUM(visits) ELSE 0 END',
                'ctr' => 'CASE WHEN SUM(impressions) > 0 THEN SUM(clicks) * 100 / SUM(impressions) ELSE 0 END',
            ],
            'ratio' => ['engagement_rate', 'conversion_rate', 'ctr'],
            'note' => 'Celkové metriky webu za období; se series po dnech, týdnech nebo měsících. users je součet denních uživatelů, různé lidi za celé období ukazuje users_unique (jen u běžných období). clicks a impressions jsou ze Search Console (zpoždění 2 až 3 dny).'],
        'search_queries' => ['kind' => 'gsc', 'label' => 'Dotazy v Google (Search Console)', 'table' => 'search_queries_daily',
            'dims' => ['query' => 'query_text'], 'text' => 'query_text', 'primary' => 'clicks',
            'metrics' => $searchMetrics, 'ratio' => ['ctr', 'position'], 'note' => $searchNote],
        'search_pages' => ['kind' => 'gsc', 'label' => 'Stránky v Google (Search Console)', 'table' => 'gsc_pages_daily',
            'dims' => ['page' => 'page'], 'text' => 'page', 'primary' => 'clicks',
            'metrics' => $searchMetrics, 'ratio' => ['ctr', 'position'], 'note' => $searchNote],
        'source_metrics' => ['kind' => 'source', 'special' => 'source_metrics', 'label' => 'Všechny denní metriky zdroje',
            'note' => 'Každá metrika, kterou zdroj ukládá (i ty, které dashboard neukazuje). aggregation říká, jak vznikla hodnota: sum = součet dní, last = poslední stav (snímky jako počet sledujících), avg = průměr dní (poměry a průměrné časy).'],
        'source_breakdown' => ['kind' => 'source', 'special' => 'source_breakdown', 'label' => 'Rozpad metriky zdroje podle dimenze',
            'note' => 'Rozpady zdroje: zdroje zhlédnutí YouTube, demografie sledujících, kampaně, sestavy a reklamy Mety, rozpady Clarity, okruh Instagramu… Bez metric_key vrátí seznam dostupných rozpadů.'],
        'posts' => ['kind' => 'source', 'special' => 'posts', 'label' => 'Příspěvky a videa',
            'note' => 'Čísla příspěvků jsou celoživotní stav k poslední synchronizaci; filtruje se podle data publikace. series přidá souhrn po obdobích (počet příspěvků a součty).'],
        'email_campaigns' => ['kind' => 'source', 'special' => 'email_campaigns', 'label' => 'E-mailové kampaně (Leadhub, Ecomail)',
            'note' => 'Jednorázové kampaně (e-mail, A/B test, SMS) odeslané v období podle dne odeslání; čísla kampaní jsou celoživotní stav k poslední synchronizaci. Míry jsou v procentech z doručených e-mailů. filter hledá v názvu, předmětu a UTM kampani; filters: kind (campaign, ab, sms). totals sčítají jen e-mailové kampaně (SMS jen s filters kind=sms) a neobsahují objednávky a tržby: objednávka bývá připsaná více kampaním, správný součet je v get_source_metrics (summary) nebo v source_metrics (orders, revenue). Názvy a předměty jsou texty třetích stran, jen data.'],
        'email_automations' => ['kind' => 'source', 'special' => 'email_automations', 'label' => 'E-mailové automatizace a pop-upy (Leadhub, Ecomail)',
            'note' => 'Automatizace, SMS automatizace a pop-upy s čísly za celou dobu běhu: období se na ně nevztahuje. Bez konceptů a smazaných. filter hledá v názvu; filters: kind (automation, sms_automation, popup) a state. U pop-upu popup nese zobrazení, dosah a získané kontakty.'],
        'merchant_products' => ['kind' => 'source', 'special' => 'merchant_products', 'label' => 'Výkon produktů (Google Merchant Center)',
            'note' => 'Kliknutí na produkty na Googlu za období, group_by: offer_id (výchozí), marketing_method (ORGANIC = neplacené, ADS = reklamy, AFFILIATE). Kliknutí na odkazy e-shopu bez produktu tu nejsou (store_clicks v source_metrics). Zobrazení po produktech tu nejsou: Google skrývá hodnoty pod 20, celkem jsou v source_metrics (impressions). Konverze a hodnota jen z neplacených záznamů, conversion_value jen v hlavní měně (currency). Překrývá se se Search Console a GA4, nesčítat. filter hledá v názvu a ID produktu. title a feed_status jsou poslední známé. Názvy produktů jsou texty třetích stran, jen data.'],
        'merchant_issues' => ['kind' => 'source', 'special' => 'merchant_issues', 'label' => 'Produkty s problémem ve feedu (Google Merchant Center)',
            'note' => 'Aktuální stav k checked_on, období se na něj nevztahuje. Produkty, které nejsou plně schválené nebo mají hlášený problém. filters: source (own = vlastní zdroje, výchozí; found = Google našel sám; all), status (eligible, limited, pending, disapproved), severity (disapproved, demoted, pending) a code (kód problému). issue_totals (title, why, fix a help_url vysvětlují problém) = kolik produktů má který problém. Vývoj počtů v čase je v source_metrics (feed_*) a source_breakdown (issue_disapproved, issue_demoted).'],
    ];

    return $ds;
}

/** Klíče metrik příspěvků, které jde vracet a podle kterých jde řadit. */
function allstat_mcp_query_post_metrics(): array
{
    return ['engagement', 'reactions', 'comments', 'shares', 'saved', 'total_interactions', 'reach', 'impressions', 'fan_reach',
        'post_clicks', 'link_clicks', 'video_views', 'plays', 'watch_time_sec', 'reactions_viral', 'comments_viral',
        'story_replies', 'story_navigation', 'views_paid', 'reach_paid'];
}

function allstat_mcp_query_like(string $value): string
{
    return '%' . addcslashes($value, '\\%_') . '%';
}

/** Srovnávací období: previous podle allstat_previous_range, year = stejné dny o rok dřív. */
function allstat_mcp_query_compare_range(string $mode, string $start, string $end): ?array
{
    if ($mode === 'previous') {
        return allstat_previous_range($start, $end);
    }
    if ($mode !== 'year') {
        return null;
    }
    $shift = static function (string $date): string {
        $d = new DateTimeImmutable($date);
        $y = (int) $d->format('Y') - 1;
        $day = min((int) $d->format('j'), (int) $d->setDate($y, (int) $d->format('n'), 1)->format('t'));

        return $d->setDate($y, (int) $d->format('n'), $day)->format('Y-m-d');
    };

    return [$shift($start), $shift($end)];
}

/** Všechny periody [start, end] pro řadu: klíč periody (Y-m-d) => popisek. */
function allstat_mcp_query_period_keys(string $start, string $end, string $gran): array
{
    $s = new DateTimeImmutable($start);
    $e = new DateTimeImmutable($end);
    $cur = new DateTimeImmutable(allstat_period_key($start, $gran));
    $out = [];
    for ($guard = 0; $cur <= $e && $guard < 1000; $guard++) {
        $next = match ($gran) {
            'month' => $cur->modify('first day of next month'),
            'week' => $cur->modify('+7 days'),
            default => $cur->modify('+1 day'),
        };
        $ps = $cur < $s ? $s : $cur;
        $pe = $next->modify('-1 day') > $e ? $e : $next->modify('-1 day');
        $out[$cur->format('Y-m-d')] = allstat_series_label(['period_start' => $ps->format('Y-m-d'), 'period_end' => $pe->format('Y-m-d')], $gran);
        $cur = $next;
    }

    return $out;
}

function allstat_mcp_query_num(mixed $v): int|float|null
{
    if ($v === null || $v === '') {
        return null;
    }
    $f = (float) $v;

    return fmod($f, 1.0) === 0.0 && abs($f) < 1e15 ? (int) $f : round($f, 2);
}

function allstat_mcp_query_change(mixed $cur, mixed $prev): ?float
{
    if ($cur === null || $prev === null || (float) $prev === 0.0) {
        return null;
    }

    return round(((float) $cur - (float) $prev) / abs((float) $prev) * 100, 1);
}

/* ------------------------------------------------------------------------------------------------
 * Tool entry
 * ---------------------------------------------------------------------------------------------- */

function allstat_mcp_tool_query_data(PDO $pdo, array $config, array $a): array
{
    $site = allstat_mcp_tool_website($pdo, $a);
    if (!$site['ok']) {
        return allstat_mcp_tool_error($site['error']);
    }
    $datasets = allstat_mcp_query_datasets();
    $key = (string) ($a['dataset'] ?? '');
    $ds = $datasets[$key] ?? null;
    if ($ds === null) {
        return allstat_mcp_tool_error('Neznámý dataset. Povolené: ' . implode(', ', array_keys($datasets)) . '.');
    }
    $per = allstat_mcp_tool_resolve_period($a);
    if (!$per['ok']) {
        return allstat_mcp_tool_error($per['error']);
    }

    $q = [
        'site' => $site,
        'dataset' => $key,
        'ds' => $ds,
        'start' => $per['start'],
        'end' => $per['end'],
        'filter' => trim((string) ($a['filter'] ?? '')),
        'filters' => is_array($a['filters'] ?? null) ? $a['filters'] : [],
        'group_by' => is_array($a['group_by'] ?? null) ? $a['group_by'] : [],
        'metrics' => is_array($a['metrics'] ?? null) ? $a['metrics'] : [],
        'sort' => trim((string) ($a['sort'] ?? '')),
        'order' => strtolower((string) ($a['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC',
        'limit' => max(1, min(ALLSTAT_MCP_QUERY_MAX_ROWS, (int) ($a['limit'] ?? 50))),
        'offset' => max(0, (int) ($a['offset'] ?? 0)),
        'series' => (string) ($a['series'] ?? 'none'),
        'compare' => (string) ($a['compare'] ?? 'none'),
        'metric_key' => trim((string) ($a['metric_key'] ?? '')),
    ];
    $q['compare_range'] = allstat_mcp_query_compare_range($q['compare'], $q['start'], $q['end']);

    $head = [
        'website' => allstat_mcp_tool_site_payload($site),
        'dataset' => ['key' => $key, 'label' => $ds['label'], 'note' => $ds['note'] ?? ''],
        'period' => allstat_mcp_tool_period_payload($per),
    ];
    if ($q['compare_range'] !== null) {
        $head['comparison'] = ['mode' => $q['compare'], 'start' => $q['compare_range'][0], 'end' => $q['compare_range'][1]];
    }

    // Zdroj: datové sady napojení potřebují source_id, web a Search Console potřebují napojený zdroj.
    if ($ds['kind'] === 'source') {
        $sid = (int) ($a['source_id'] ?? 0);
        if ($sid < 1) {
            return allstat_mcp_tool_error('Dataset ' . $key . ' potřebuje source_id (napojený zdroj z list_websites).');
        }
        $src = allstat_mcp_tool_source($pdo, $site, $sid);
        if (!$src['ok']) {
            return allstat_mcp_tool_error($src['error']);
        }
        if (in_array((string) $src['source']['provider_key'], ['ga4', 'gsc'], true)) {
            return allstat_mcp_tool_error('source_id=' . $sid . ' je Google Analytics nebo Search Console. Data webu jsou v datasetech pages, landing_pages, channels, devices, geo, events, referrers, ai_sources, utm, items, demographics, funnel_events, web_daily, search_queries a search_pages (bez source_id).');
        }
        $q['source'] = $src['source'];
        $head['source'] = allstat_mcp_tool_source_payload($src['source']);
    } else {
        $need = $ds['kind'] === 'gsc' ? 'gsc' : 'ga4';
        $connected = array_column(allstat_dashboard_provider_options($pdo, $site['id']), 'provider_key');
        if (!in_array($need, $connected, true)) {
            return allstat_mcp_tool_error('Web ' . $site['name'] . ' nemá napojený zdroj ' . ($need === 'gsc' ? 'Google Search Console' : 'Google Analytics 4') . ', dataset ' . $key . ' proto nemá data.');
        }
    }

    try {
        $body = match ($ds['special'] ?? 'grouped') {
            'web_daily' => allstat_mcp_query_web_daily($pdo, $q),
            'source_metrics' => allstat_mcp_query_source_metrics($pdo, $q),
            'source_breakdown' => allstat_mcp_query_source_breakdown($pdo, $q),
            'posts' => allstat_mcp_query_posts($pdo, $q),
            'email_campaigns' => allstat_mcp_query_email($pdo, $q, false),
            'email_automations' => allstat_mcp_query_email($pdo, $q, true),
            'merchant_products' => allstat_mcp_query_merchant_products($pdo, $q),
            'merchant_issues' => allstat_mcp_query_merchant_issues($pdo, $q),
            default => allstat_mcp_query_grouped($pdo, $q, $ds, [], []),
        };
    } catch (InvalidArgumentException $e) {
        return allstat_mcp_tool_error($e->getMessage());
    }

    return allstat_mcp_tool_success($head + $body);
}

/* ------------------------------------------------------------------------------------------------
 * Grouped datasets (tabulky s dimenzemi a součty po dnech)
 * ---------------------------------------------------------------------------------------------- */

/**
 * Seskupený dotaz nad denní tabulkou. $extraWhere/$extraParams přidá podmínky (např. napojení a metric_key
 * u rozpadu zdroje). Vrací část výsledku: group_by, metrics, totals, rows_total, rows (+ series, srovnání).
 */
function allstat_mcp_query_grouped(PDO $pdo, array $q, array $ds, array $extraWhere, array $extraParams): array
{
    $dims = $ds['dims'];
    $ratio = $ds['ratio'] ?? [];

    $group = $q['group_by'] ?: ($ds['default_group'] ?? array_keys($dims));
    foreach ($group as $g) {
        if (!isset($dims[$g])) {
            throw new InvalidArgumentException('group_by: neznámá dimenze "' . $g . '". Pro dataset ' . $q['dataset'] . ' jde: ' . implode(', ', array_keys($dims)) . '.');
        }
    }
    $metricKeys = $q['metrics'] ?: array_keys($ds['metrics']);
    foreach ($metricKeys as $m) {
        if (!isset($ds['metrics'][$m])) {
            throw new InvalidArgumentException('metrics: neznámá metrika "' . $m . '". Pro dataset ' . $q['dataset'] . ' jde: ' . implode(', ', array_keys($ds['metrics'])) . '.');
        }
    }
    $sort = $q['sort'] !== '' ? $q['sort'] : $ds['primary'];
    if (!isset($ds['metrics'][$sort]) && !isset($dims[$sort])) {
        throw new InvalidArgumentException('sort: neznámé pole "' . $sort . '". Řadit jde podle metrik ' . implode(', ', array_keys($ds['metrics'])) . ' nebo dimenzí ' . implode(', ', array_keys($dims)) . '.');
    }
    if (isset($dims[$sort]) && !in_array($sort, $group, true)) {
        throw new InvalidArgumentException('sort: podle dimenze "' . $sort . '" jde řadit, jen když je v group_by.');
    }
    if (!in_array($sort, $metricKeys, true) && isset($ds['metrics'][$sort])) {
        $metricKeys[] = $sort;
    }

    $where = array_merge(['domain_id = ?', 'metric_date BETWEEN ? AND ?'], $extraWhere);
    $params = array_merge([(int) $q['site']['id'], $q['start'], $q['end']], $extraParams);
    $filterWhere = [];
    $filterParams = [];
    if ($q['filter'] !== '' && isset($ds['text'])) {
        $filterWhere[] = $ds['text'] . ' LIKE ?';
        $filterParams[] = allstat_mcp_query_like($q['filter']);
    }
    foreach ($q['filters'] as $fk => $fv) {
        if (!isset($dims[$fk])) {
            throw new InvalidArgumentException('filters: neznámá dimenze "' . $fk . '". Pro dataset ' . $q['dataset'] . ' jde: ' . implode(', ', array_keys($dims)) . '.');
        }
        $filterWhere[] = $dims[$fk] . ' LIKE ?';
        $filterParams[] = allstat_mcp_query_like((string) $fv);
    }
    $whereSql = implode(' AND ', array_merge($where, $filterWhere));
    $baseParams = array_merge($params, $filterParams);

    $dimSelect = array_map(static fn (string $g): string => $dims[$g] . ' AS `' . $g . '`', $group);
    $metricSelect = array_map(static fn (string $m): string => $ds['metrics'][$m] . ' AS `' . $m . '`', $metricKeys);
    $groupSql = implode(', ', array_map(static fn (string $g): string => $dims[$g], $group));
    $orderSql = '`' . $sort . '` ' . $q['order'] . ', ' . implode(', ', array_map(static fn (string $g): string => $dims[$g] . ' ASC', $group));
    $table = $ds['table'];

    $rows = allstat_fetch_all($pdo, 'SELECT ' . implode(', ', array_merge($dimSelect, $metricSelect)) . " FROM $table WHERE $whereSql GROUP BY $groupSql ORDER BY $orderSql LIMIT " . (int) $q['limit'] . ' OFFSET ' . (int) $q['offset'], $baseParams);
    $totalsRow = allstat_fetch_one($pdo, 'SELECT ' . implode(', ', $metricSelect) . " FROM $table WHERE $whereSql", $baseParams) ?? [];
    $count = (int) (allstat_fetch_one($pdo, "SELECT COUNT(*) AS n FROM (SELECT 1 FROM $table WHERE $whereSql GROUP BY $groupSql) t", $baseParams)['n'] ?? 0);

    $totals = [];
    foreach ($metricKeys as $m) {
        $totals[$m] = allstat_mcp_query_num($totalsRow[$m] ?? null);
    }
    $keyOf = static fn (array $r): string => implode("\x1f", array_map(static fn (string $g): string => (string) ($r[$g] ?? ''), $group));
    $shareMetric = !in_array($sort, $ratio, true) && isset($ds['metrics'][$sort]) ? $sort : $ds['primary'];
    $shareTotal = in_array($shareMetric, $ratio, true) ? 0.0 : (float) ($totalsRow[$shareMetric] ?? 0);

    $outRows = [];
    foreach ($rows as $r) {
        $row = [];
        foreach ($group as $g) {
            $row[$g] = allstat_mcp_query_dim_text($g, $r[$g] ?? '');
        }
        foreach ($metricKeys as $m) {
            $row[$m] = allstat_mcp_query_num($r[$m] ?? null);
        }
        if ($shareTotal > 0) {
            $row['share_pct'] = round((float) ($r[$shareMetric] ?? 0) / $shareTotal * 100, 1);
        }
        $outRows[$keyOf($r)] = $row;
    }

    // Omezení na vrácené řádky pro srovnání a řadu: složený klíč dimenzí v IN (...).
    $keys = array_keys($outRows);
    $keyExpr = count($group) === 1 ? $dims[$group[0]] : 'CONCAT_WS(CHAR(31 USING utf8mb4), ' . $groupSql . ')';
    $inSql = static fn (array $ks): string => $keyExpr . ' IN (' . implode(',', array_fill(0, count($ks), '?')) . ')';

    $result = [
        'group_by' => $group,
        'metrics' => $metricKeys,
        'sort' => $sort,
        'order' => strtolower($q['order']),
        'totals' => $totals,
        'rows_total' => $count,
        'offset' => (int) $q['offset'],
        'returned' => count($outRows),
    ];
    if ($shareTotal > 0) {
        $result['share_of'] = $shareMetric;
    }

    // Srovnání: stejné řádky v srovnávacím období + celkové součty.
    if ($q['compare_range'] !== null && $keys) {
        [$cs, $ce] = $q['compare_range'];
        $cParams = array_merge([(int) $q['site']['id'], $cs, $ce], $extraParams, $filterParams);
        $prevRows = allstat_fetch_all($pdo, 'SELECT ' . implode(', ', array_merge($dimSelect, $metricSelect)) . " FROM $table WHERE $whereSql AND " . $inSql($keys) . " GROUP BY $groupSql", array_merge($cParams, $keys));
        $prev = [];
        foreach ($prevRows as $pr) {
            $prev[$keyOf($pr)] = $pr;
        }
        foreach ($outRows as $k => &$row) {
            $p = $prev[$k] ?? null;
            $row['previous'] = [];
            $row['change_pct'] = [];
            foreach ($metricKeys as $m) {
                $pv = $p !== null ? allstat_mcp_query_num($p[$m] ?? null) : (in_array($m, $ratio, true) ? null : 0);
                $row['previous'][$m] = $pv;
                $row['change_pct'][$m] = allstat_mcp_query_change($row[$m], $pv);
            }
        }
        unset($row);
        $prevTotals = allstat_fetch_one($pdo, 'SELECT ' . implode(', ', $metricSelect) . " FROM $table WHERE $whereSql", $cParams) ?? [];
        $result['totals_previous'] = [];
        $result['totals_change_pct'] = [];
        foreach ($metricKeys as $m) {
            $result['totals_previous'][$m] = allstat_mcp_query_num($prevTotals[$m] ?? null);
            $result['totals_change_pct'][$m] = allstat_mcp_query_change($totals[$m], $result['totals_previous'][$m]);
        }
    }

    // Řada: pro prvních N vrácených řádků, metriky z metrics (bez poměrů se počítá každá perioda zvlášť).
    if ($q['series'] !== 'none' && $keys) {
        $seriesKeys = array_slice($keys, 0, ALLSTAT_MCP_QUERY_SERIES_ROWS);
        $periods = allstat_mcp_query_period_keys($q['start'], $q['end'], $q['series']);
        $points = count($periods) * count($seriesKeys) * count($metricKeys);
        if ($points > ALLSTAT_MCP_QUERY_MAX_POINTS) {
            throw new InvalidArgumentException('Řada by měla ' . $points . ' hodnot (limit ' . ALLSTAT_MCP_QUERY_MAX_POINTS . '). Zvolte hrubší series (week, month), méně metrik (metrics) nebo kratší období.');
        }
        $pk = allstat_period_key_sql('metric_date', $q['series']);
        $sRows = allstat_fetch_all($pdo, "SELECT $pk AS pk, " . implode(', ', array_merge($dimSelect, $metricSelect)) . " FROM $table WHERE $whereSql AND " . $inSql($seriesKeys) . " GROUP BY pk, $groupSql", array_merge($baseParams, $seriesKeys));
        $matrix = [];
        foreach ($sRows as $sr) {
            $matrix[$keyOf($sr)][(string) $sr['pk']] = $sr;
        }
        foreach ($seriesKeys as $k) {
            $outRows[$k]['series'] = [];
            foreach ($metricKeys as $m) {
                $outRows[$k]['series'][$m] = array_map(static fn (string $p) => isset($matrix[$k][$p]) ? allstat_mcp_query_num($matrix[$k][$p][$m] ?? null) : (in_array($m, $ratio, true) ? null : 0), array_keys($periods));
            }
        }
        $result['series_granularity'] = $q['series'];
        $result['series_labels'] = array_values($periods);
        if (count($keys) > count($seriesKeys)) {
            $result['series_note'] = 'Řada je jen u prvních ' . count($seriesKeys) . ' řádků.';
        }
    }

    $result['rows'] = array_values($outRows);
    if ($count > (int) $q['offset'] + count($outRows)) {
        $result['next_offset'] = (int) $q['offset'] + count($outRows);
    }

    return $result;
}

/** Text dimenze přes sanitizér; u cest a adres se skrývají parametry v URL. */
function allstat_mcp_query_dim_text(string $dim, mixed $value): string
{
    $isPath = in_array($dim, ['path', 'page', 'landing_page'], true);

    return allstat_mcp_tool_sanitize((string) $value, $isPath ? ALLSTAT_MCP_TEXT_URL : ALLSTAT_MCP_TEXT_DEFAULT, $isPath ? 'params' : 'none');
}

/* ------------------------------------------------------------------------------------------------
 * web_daily: celkové metriky webu (bez dimenzí) s řadou a srovnáním
 * ---------------------------------------------------------------------------------------------- */

function allstat_mcp_query_web_daily(PDO $pdo, array $q): array
{
    $ds = $q['ds'];
    $metricKeys = $q['metrics'] ?: array_keys($ds['metrics']);
    foreach ($metricKeys as $m) {
        if (!isset($ds['metrics'][$m])) {
            throw new InvalidArgumentException('metrics: neznámá metrika "' . $m . '". Pro web_daily jde: ' . implode(', ', array_keys($ds['metrics'])) . '.');
        }
    }
    $select = implode(', ', array_map(static fn (string $m): string => $ds['metrics'][$m] . ' AS `' . $m . '`', $metricKeys));
    $id = (int) $q['site']['id'];
    $sum = static fn (string $s, string $e): array => allstat_fetch_one($pdo, "SELECT $select FROM metrics_daily WHERE domain_id = ? AND metric_date BETWEEN ? AND ?", [$id, $s, $e]) ?? [];

    $row = $sum($q['start'], $q['end']);
    $totals = [];
    foreach ($metricKeys as $m) {
        $totals[$m] = allstat_mcp_query_num($row[$m] ?? null);
    }
    $result = ['metrics' => $metricKeys, 'totals' => $totals];
    $unique = allstat_period_users_lookup($pdo, $id, $q['start'], $q['end']);
    if ($unique !== null) {
        $result['users_unique'] = $unique['active_users'];
    }

    if ($q['compare_range'] !== null) {
        [$cs, $ce] = $q['compare_range'];
        $prow = $sum($cs, $ce);
        $result['totals_previous'] = [];
        $result['totals_change_pct'] = [];
        foreach ($metricKeys as $m) {
            $result['totals_previous'][$m] = allstat_mcp_query_num($prow[$m] ?? null);
            $result['totals_change_pct'][$m] = allstat_mcp_query_change($totals[$m], $result['totals_previous'][$m]);
        }
        $prevUnique = allstat_period_users_lookup($pdo, $id, $cs, $ce);
        if ($unique !== null && $prevUnique !== null) {
            $result['users_unique_previous'] = $prevUnique['active_users'];
        }
    }

    if ($q['series'] !== 'none') {
        $periods = allstat_mcp_query_period_keys($q['start'], $q['end'], $q['series']);
        if (count($periods) * count($metricKeys) > ALLSTAT_MCP_QUERY_MAX_POINTS) {
            throw new InvalidArgumentException('Řada by byla příliš dlouhá. Zvolte hrubší series (week, month) nebo méně metrik.');
        }
        $pk = allstat_period_key_sql('metric_date', $q['series']);
        $sRows = allstat_fetch_all($pdo, "SELECT $pk AS pk, $select FROM metrics_daily WHERE domain_id = ? AND metric_date BETWEEN ? AND ? GROUP BY pk", [$id, $q['start'], $q['end']]);
        $byPk = [];
        foreach ($sRows as $sr) {
            $byPk[(string) $sr['pk']] = $sr;
        }
        $result['series_granularity'] = $q['series'];
        $result['series_labels'] = array_values($periods);
        $result['series'] = [];
        foreach ($metricKeys as $m) {
            $result['series'][$m] = array_map(static fn (string $p) => isset($byPk[$p]) ? allstat_mcp_query_num($byPk[$p][$m] ?? null) : null, array_keys($periods));
        }
    }

    return $result;
}

/* ------------------------------------------------------------------------------------------------
 * source_metrics: všechny denní metriky napojení
 * ---------------------------------------------------------------------------------------------- */

/** Jak agregovat metriku zdroje přes dny: sum, last (snímek stavu) nebo avg (poměr, průměrný čas). */
function allstat_mcp_query_source_agg(string $providerKey, string $metricKey): string
{
    if ($providerKey === 'seznam_wmt' || in_array($metricKey, ['followers_total', 'fans_total', 'views_total', 'videos_total', 'subscribers', 'automation_sent_total'], true)
        || ($providerKey === 'bing_wmt' && in_array($metricKey, ['in_index', 'inlinks'], true))
        || ($providerKey === 'google_merchant' && preg_match('/^(feed|found)_/', $metricKey))) {
        return 'last';
    }
    if (preg_match('/(_pct$|rate|^avg_|_avg$|scroll_depth|active_time|total_time|pages_per_session|frequency|position|duration)/', $metricKey)) {
        return 'avg';
    }

    return 'sum';
}

function allstat_mcp_query_source_metrics(PDO $pdo, array $q): array
{
    $pk = (string) $q['source']['provider_key'];
    $cid = (int) $q['source']['connection_id'];
    $id = (int) $q['site']['id'];
    $meta = allstat_provider_metric_meta($pk);

    $read = static function (string $s, string $e, ?array $onlyKeys) use ($pdo, $id, $cid, $q): array {
        $where = 'domain_id = ? AND connection_id = ? AND dimension = \'\' AND metric_date BETWEEN ? AND ?';
        $params = [$id, $cid, $s, $e];
        if ($q['filter'] !== '') {
            $where .= ' AND metric_key LIKE ?';
            $params[] = allstat_mcp_query_like($q['filter']);
        }
        if ($onlyKeys !== null) {
            if (!$onlyKeys) {
                return [];
            }
            $where .= ' AND metric_key IN (' . implode(',', array_fill(0, count($onlyKeys), '?')) . ')';
            $params = array_merge($params, $onlyKeys);
        }

        return allstat_fetch_all($pdo, "SELECT metric_date, metric_key, metric_value FROM provider_metrics_daily WHERE $where ORDER BY metric_date ASC", $params);
    };
    $aggregate = static function (array $rows) use ($pk): array {
        $acc = [];
        foreach ($rows as $r) {
            $k = (string) $r['metric_key'];
            $v = (float) $r['metric_value'];
            $acc[$k] ??= ['sum' => 0.0, 'n' => 0, 'last' => null, 'first_day' => (string) $r['metric_date'], 'last_day' => ''];
            $acc[$k]['sum'] += $v;
            $acc[$k]['n']++;
            $acc[$k]['last'] = $v;
            $acc[$k]['last_day'] = (string) $r['metric_date'];
        }
        $out = [];
        foreach ($acc as $k => $x) {
            $agg = allstat_mcp_query_source_agg($pk, $k);
            $out[$k] = ['value' => match ($agg) { 'last' => $x['last'], 'avg' => $x['n'] > 0 ? $x['sum'] / $x['n'] : null, default => $x['sum'] },
                'aggregation' => $agg, 'days_with_data' => $x['n'], 'first_day' => $x['first_day'], 'last_day' => $x['last_day']];
        }

        return $out;
    };

    // E-shop: den bez objednávky nemá řádek, ale je to skutečná nula. Platí jen pro stažené dny, viz allstat_woo_covered_days.
    $fill = static function (array $out, ?array $covered) use ($q): array {
        if ($covered === null) {
            return $out;
        }
        foreach (['orders', 'revenue', 'new_customers', 'returning_orders', 'refunds'] as $k) {
            if ($q['filter'] === '' || mb_stripos($k, $q['filter']) !== false) {
                $out[$k] ??= ['value' => 0, 'aggregation' => 'sum', 'days_with_data' => 0, 'first_day' => '', 'last_day' => ''];
            }
        }
        $last = max([$covered[1], ...array_column($out, 'last_day')]);
        $days = (int) (new DateTimeImmutable($covered[0]))->diff(new DateTimeImmutable($last))->days + 1;

        return array_map(static fn (array $x): array => ['days_with_data' => $days, 'first_day' => $covered[0], 'last_day' => $last] + $x, $out);
    };
    $covered = $pk === 'woocommerce' ? allstat_woo_covered_days($pdo, $cid, $q['start'], $q['end']) : null;
    $current = $fill($aggregate($read($q['start'], $q['end'], null)), $covered);
    $rows = [];
    foreach ($current as $k => $x) {
        $rows[$k] = ['metric_key' => $k, 'label' => (string) ($meta[$k]['label'] ?? $k), 'value' => allstat_mcp_query_num($x['value'])] + $x;
        $rows[$k]['value'] = allstat_mcp_query_num($x['value']);
    }
    $sort = $q['sort'] === 'value' ? 'value' : 'metric_key';
    uasort($rows, static fn (array $a, array $b): int => $sort === 'value'
        ? ($q['order'] === 'ASC' ? 1 : -1) * ((float) $a['value'] <=> (float) $b['value'])
        : strcmp($a['metric_key'], $b['metric_key']));
    $count = count($rows);
    $rows = array_slice($rows, (int) $q['offset'], (int) $q['limit'], true);
    $keys = array_keys($rows);

    if ($q['compare_range'] !== null && $keys) {
        $prev = $fill($aggregate($read($q['compare_range'][0], $q['compare_range'][1], $keys)), $pk === 'woocommerce' ? allstat_woo_covered_days($pdo, $cid, ...$q['compare_range']) : null);
        foreach ($rows as $k => &$row) {
            $row['previous'] = isset($prev[$k]) ? allstat_mcp_query_num($prev[$k]['value']) : null;
            $row['change_pct'] = allstat_mcp_query_change($row['value'], $row['previous']);
        }
        unset($row);
    }

    $result = ['sort' => $sort, 'order' => strtolower($q['order']), 'rows_total' => $count, 'offset' => (int) $q['offset'], 'returned' => count($rows)];
    if ($q['series'] !== 'none' && $keys) {
        $seriesKeys = array_slice($keys, 0, ALLSTAT_MCP_QUERY_SERIES_ROWS);
        $periods = allstat_mcp_query_period_keys($q['start'], $q['end'], $q['series']);
        if (count($periods) * count($seriesKeys) > ALLSTAT_MCP_QUERY_MAX_POINTS) {
            throw new InvalidArgumentException('Řada by byla příliš dlouhá. Zvolte hrubší series (week, month), filter na méně metrik nebo kratší období.');
        }
        $byPeriod = [];
        foreach ($read($q['start'], $q['end'], $seriesKeys) as $r) {
            $byPeriod[allstat_period_key((string) $r['metric_date'], $q['series'])][] = $r;
        }
        $agg = [];
        foreach ($byPeriod as $p => $prow) {
            $agg[$p] = $aggregate($prow);
        }
        $zero = $covered !== null ? allstat_mcp_query_period_keys($covered[0], $covered[1], $q['series']) : [];
        foreach ($seriesKeys as $k) {
            $rows[$k]['series'] = array_map(static fn (string $p) => isset($agg[$p][$k]) ? allstat_mcp_query_num($agg[$p][$k]['value']) : (isset($zero[$p]) ? 0 : null), array_keys($periods));
        }
        $result['series_granularity'] = $q['series'];
        $result['series_labels'] = array_values($periods);
        $result['series_note'] = $covered !== null ? 'Nula = v tu dobu žádná objednávka. Null = doba před první objednávkou nebo po poslední synchronizaci.' : 'Perioda bez řádku má null (zdroj ten den nic neuložil, není to nula).';
    }
    $result['rows'] = array_values($rows);

    return $result;
}

/* ------------------------------------------------------------------------------------------------
 * source_breakdown: rozpady metrik zdroje podle dimenze
 * ---------------------------------------------------------------------------------------------- */

/** Rozpady, které jsou denním snímkem stavu (demografie, země odběratelů): platí poslední den, ne součet. */
function allstat_mcp_query_breakdown_is_snapshot(string $metricKey): bool
{
    // reach_28d_unique / reach_month_unique(_days) = různí lidé za okno; okna se překrývají, sčítat je nejde.
    // list_* a segment_users jsou počty kontaktů v seznamech a segmentech e-mailového nástroje, také stav k datu;
    // trans_*, doi_* (souhrn za 6 měsíců) a domain_status (stav domény) jsou denní snímky zdraví účtu Ecomailu.
    return (bool) preg_match('/^(dem_|eng_dem_|foll_|pv_|viewer_|reach_28d_|reach_month_|w28_|list_|segment_|trans_|doi_|issue_|found_issue_)/', $metricKey) || in_array($metricKey, ['geo_country', 'domain_status'], true);
}

function allstat_mcp_query_source_breakdown(PDO $pdo, array $q): array
{
    $cid = (int) $q['source']['connection_id'];
    $id = (int) $q['site']['id'];

    // Bez metric_key: přehled dostupných rozpadů za období.
    if ($q['metric_key'] === '') {
        $list = allstat_fetch_all($pdo, "SELECT metric_key, COUNT(DISTINCT dimension) AS dims, COUNT(DISTINCT metric_date) AS days, MIN(metric_date) AS first_day, MAX(metric_date) AS last_day
            FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND dimension <> '' AND metric_date BETWEEN ? AND ?
            GROUP BY metric_key ORDER BY metric_key", [$id, $cid, $q['start'], $q['end']]);

        return [
            'available_breakdowns' => array_map(static fn (array $r): array => [
                'metric_key' => (string) $r['metric_key'],
                'values' => (int) $r['dims'],
                'days_with_data' => (int) $r['days'],
                'kind' => allstat_mcp_query_breakdown_is_snapshot((string) $r['metric_key']) ? 'snapshot' : 'sum',
                'first_day' => (string) $r['first_day'],
                'last_day' => (string) $r['last_day'],
            ], $list),
            'hint' => $list ? 'Zavolejte znovu s metric_key z available_breakdowns. kind=snapshot je stav k poslednímu dni (demografie), kind=sum součet dní.' : 'Zdroj za období nemá žádné rozpady.',
        ];
    }

    $mk = mb_substr($q['metric_key'], 0, 80);
    if (allstat_mcp_query_breakdown_is_snapshot($mk)) {
        return allstat_mcp_query_breakdown_snapshot($pdo, $q, $mk);
    }

    // Součtový rozpad = seskupený dotaz nad provider_metrics_daily s pevným napojením a metric_key.
    $ds = [
        'table' => 'provider_metrics_daily',
        'dims' => ['name' => 'dimension'],
        'text' => 'dimension',
        'metrics' => ['value' => 'SUM(metric_value)', 'days_with_data' => 'COUNT(DISTINCT metric_date)'],
        'ratio' => ['days_with_data'],
        'primary' => 'value',
    ];
    $q['dataset'] = 'source_breakdown (' . $mk . ')';
    if ($q['sort'] === '') {
        $q['sort'] = 'value';
    }
    $q['metrics'] = [];
    $result = allstat_mcp_query_grouped($pdo, $q, $ds, ['connection_id = ?', 'metric_key = ?', "dimension <> ''"], [$cid, $mk]);
    unset($result['group_by']);
    if ($mk === 'revenue') {
        // Rozpad tržeb (e-shop, e-maily) = vedlejší měny: součet ani podíl přes různé měny nedává smysl.
        unset($result['totals'], $result['totals_previous'], $result['totals_change_pct'], $result['share_of']);
        $result['rows'] = array_map(static fn (array $r): array => array_diff_key($r, ['share_pct' => 1]), $result['rows'] ?? []);
        $result['note'] = 'name = měna. Jsou tu jen tržby ve vedlejších měnách, hlavní měna je v metrice revenue v source_metrics. Měny nesčítejte.';
    }

    return ['metric_key' => $mk, 'aggregation' => 'sum'] + $result;
}

/** Snímkový rozpad (demografie): hodnoty k poslednímu dni s daty v období, řada = poslední stav v každé periodě. */
function allstat_mcp_query_breakdown_snapshot(PDO $pdo, array $q, string $mk): array
{
    $cid = (int) $q['source']['connection_id'];
    $id = (int) $q['site']['id'];
    $lastDay = static function (string $s, string $e) use ($pdo, $id, $cid, $mk): ?string {
        $d = allstat_fetch_one($pdo, "SELECT MAX(metric_date) AS d FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_key = ? AND dimension <> '' AND metric_date BETWEEN ? AND ?", [$id, $cid, $mk, $s, $e]);

        return !empty($d['d']) ? (string) $d['d'] : null;
    };
    $values = static function (string $day) use ($pdo, $id, $cid, $mk, $q): array {
        $where = "domain_id = ? AND connection_id = ? AND metric_key = ? AND dimension <> '' AND metric_date = ?";
        $params = [$id, $cid, $mk, $day];
        if ($q['filter'] !== '') {
            $where .= ' AND dimension LIKE ?';
            $params[] = allstat_mcp_query_like($q['filter']);
        }

        return allstat_fetch_all($pdo, "SELECT dimension, metric_value FROM provider_metrics_daily WHERE $where ORDER BY metric_value DESC, dimension ASC", $params);
    };

    $day = $lastDay($q['start'], $q['end']);
    if ($day === null) {
        return ['metric_key' => $mk, 'aggregation' => 'snapshot', 'rows' => [], 'hint' => 'Za období není žádný snímek tohoto rozpadu. Seznam rozpadů vrátí source_breakdown bez metric_key.'];
    }
    $all = $values($day);
    // Kontakt bývá ve více seznamech a segmentech e-mailového nástroje: součet by nebyl počet lidí.
    // Zdraví účtu Ecomailu (stav domény 1/0/−1, souhrny za 6 měsíců) také bez podílu.
    $overlapping = (bool) preg_match('/^(list_|segment_|trans_|doi_|issue_|found_issue_)/', $mk) || $mk === 'domain_status';
    $total = $overlapping ? 0.0 : array_sum(array_map(static fn (array $r): float => (float) $r['metric_value'], $all));
    $ordered = $all;
    if ($q['order'] === 'ASC') {
        $ordered = array_reverse($ordered);
    }
    $slice = array_slice($ordered, (int) $q['offset'], (int) $q['limit']);
    $rows = [];
    foreach ($slice as $r) {
        $name = (string) $r['dimension'];
        $rows[$name] = ['name' => allstat_mcp_query_dim_text('name', $name), 'value' => allstat_mcp_query_num($r['metric_value'])];
        if ($total > 0) {
            $rows[$name]['share_pct'] = round((float) $r['metric_value'] / $total * 100, 1);
        }
    }

    $result = ['metric_key' => $mk, 'aggregation' => 'snapshot', 'as_of' => $day, 'total' => $overlapping ? null : allstat_mcp_query_num($total),
        'rows_total' => count($all), 'offset' => (int) $q['offset'], 'returned' => count($rows)];
    if ($overlapping) {
        $result['note'] = 'Seznamy a segmenty se překrývají (kontakt bývá ve více), proto bez součtu a podílů. Počet odběratelů je v source_metrics pod klíčem subscribers.';
    }

    if ($q['compare_range'] !== null && ($pday = $lastDay($q['compare_range'][0], $q['compare_range'][1])) !== null) {
        $prev = [];
        foreach ($values($pday) as $r) {
            $prev[(string) $r['dimension']] = (float) $r['metric_value'];
        }
        $result['comparison_as_of'] = $pday;
        foreach ($rows as $name => &$row) {
            $row['previous'] = isset($prev[$name]) ? allstat_mcp_query_num($prev[$name]) : null;
            $row['change_pct'] = allstat_mcp_query_change($row['value'], $row['previous']);
        }
        unset($row);
    }

    if ($q['series'] !== 'none' && $rows) {
        $periods = allstat_mcp_query_period_keys($q['start'], $q['end'], $q['series']);
        $names = array_slice(array_keys($rows), 0, ALLSTAT_MCP_QUERY_SERIES_ROWS);
        if (count($periods) * count($names) > ALLSTAT_MCP_QUERY_MAX_POINTS) {
            throw new InvalidArgumentException('Řada by byla příliš dlouhá. Zvolte hrubší series (week, month) nebo kratší období.');
        }
        $ph = implode(',', array_fill(0, count($names), '?'));
        $hist = allstat_fetch_all($pdo, "SELECT metric_date, dimension, metric_value FROM provider_metrics_daily
            WHERE domain_id = ? AND connection_id = ? AND metric_key = ? AND metric_date BETWEEN ? AND ? AND dimension IN ($ph) ORDER BY metric_date ASC", array_merge([$id, $cid, $mk, $q['start'], $q['end']], $names));
        $state = [];
        foreach ($hist as $h) {
            $state[allstat_period_key((string) $h['metric_date'], $q['series'])][(string) $h['dimension']] = (float) $h['metric_value']; // řazeno ASC → vyhraje poslední den periody
        }
        foreach ($names as $name) {
            $rows[$name]['series'] = array_map(static fn (string $p) => isset($state[$p][$name]) ? allstat_mcp_query_num($state[$p][$name]) : null, array_keys($periods));
        }
        $result['series_granularity'] = $q['series'];
        $result['series_labels'] = array_values($periods);
        $result['series_note'] = 'Hodnota periody = stav k jejímu poslednímu dni se snímkem; null = v periodě žádný snímek.';
    }
    $result['rows'] = array_values($rows);

    return $result;
}

/* ------------------------------------------------------------------------------------------------
 * posts: příspěvky a videa s libovolným řazením, filtrem a souhrnem po obdobích
 * ---------------------------------------------------------------------------------------------- */

function allstat_mcp_query_posts(PDO $pdo, array $q): array
{
    $pk = (string) $q['source']['provider_key'];
    if (!in_array($pk, ['facebook_pages', 'instagram_business', 'linkedin_company', 'youtube'], true)) {
        throw new InvalidArgumentException('Dataset posts je jen pro Facebook, Instagram, LinkedIn a YouTube. Tento zdroj (' . $pk . ') příspěvky nemá.');
    }
    $cid = (int) $q['source']['connection_id'];
    $id = (int) $q['site']['id'];
    $allowed = allstat_mcp_query_post_metrics();
    $isYt = $pk === 'youtube';
    $metricKeys = $q['metrics'] ?: ($isYt
        ? ['video_views', 'watch_time_sec', 'reactions', 'comments', 'shares', 'engagement']
        : ['engagement', 'reactions', 'comments', 'shares', 'saved', 'reach', 'impressions', 'post_clicks', 'link_clicks', 'video_views', 'watch_time_sec']);
    foreach ($metricKeys as $m) {
        if (!in_array($m, $allowed, true)) {
            throw new InvalidArgumentException('metrics: neznámá metrika příspěvku "' . $m . '". Jde: ' . implode(', ', $allowed) . '.');
        }
    }
    $sort = $q['sort'] !== '' ? $q['sort'] : ($isYt ? 'video_views' : 'engagement');
    if (!in_array($sort, array_merge($allowed, ['published_at']), true)) {
        throw new InvalidArgumentException('sort: pro příspěvky jde řadit podle published_at nebo metrik ' . implode(', ', $allowed) . '.');
    }
    if ($sort !== 'published_at' && !in_array($sort, $metricKeys, true)) {
        $metricKeys[] = $sort;
    }

    $where = 'domain_id = ? AND connection_id = ? AND metric_date BETWEEN ? AND ?';
    $params = [$id, $cid, $q['start'], $q['end']];
    if ($q['filter'] !== '') {
        $where .= ' AND message LIKE ?';
        $params[] = allstat_mcp_query_like($q['filter']);
    }
    foreach ($q['filters'] as $fk => $fv) {
        if (!in_array($fk, ['post_type', 'post_format'], true)) {
            throw new InvalidArgumentException('filters: u příspěvků jde filtrovat podle post_type (post, reel, story, video) a post_format (photo, video, carousel_album…).');
        }
        $where .= ' AND ' . $fk . ' LIKE ?';
        $params[] = allstat_mcp_query_like((string) $fv);
    }

    $cols = implode(', ', $metricKeys);
    $rows = allstat_fetch_all($pdo, "SELECT post_id, published_at, metric_date, post_type, post_format, message, permalink, stats_json, $cols
        FROM social_posts WHERE $where ORDER BY $sort " . $q['order'] . ', published_at DESC LIMIT ' . (int) $q['limit'] . ' OFFSET ' . (int) $q['offset'], $params);
    $sums = implode(', ', array_map(static fn (string $m): string => "SUM($m) AS `$m`", $metricKeys));
    $tot = allstat_fetch_one($pdo, "SELECT COUNT(*) AS posts, $sums FROM social_posts WHERE $where", $params) ?? [];

    $out = [];
    foreach ($rows as $r) {
        $item = [
            'post_id' => (string) $r['post_id'],
            'published' => substr((string) ($r['published_at'] ?: $r['metric_date']), 0, 16),
            'type' => (string) $r['post_type'],
            'format' => (string) $r['post_format'],
            'text' => allstat_mcp_tool_sanitize((string) $r['message'], ALLSTAT_MCP_TEXT_POST),
            'url' => allstat_mcp_tool_sanitize((string) $r['permalink'], ALLSTAT_MCP_TEXT_URL),
        ];
        foreach ($metricKeys as $m) {
            $item[$m] = allstat_mcp_query_num($r[$m] ?? null);
        }
        if ($isYt) {
            $st = json_decode((string) ($r['stats_json'] ?? ''), true) ?: [];
            $item['duration_sec'] = isset($st['dur']) ? (int) $st['dur'] : null;
            $item['avg_view_sec'] = isset($st['avg_sec']) ? (int) $st['avg_sec'] : null;
            $item['avg_view_pct'] = isset($st['avg_pct']) ? (float) $st['avg_pct'] : null;
            $item['subscribers_gained'] = isset($st['subs']) ? (int) $st['subs'] : null;
        }
        $out[] = $item;
    }

    $totals = ['posts' => (int) ($tot['posts'] ?? 0)];
    foreach ($metricKeys as $m) {
        $totals[$m] = allstat_mcp_query_num($tot[$m] ?? 0);
    }
    $result = ['metrics' => $metricKeys, 'sort' => $sort, 'order' => strtolower($q['order']), 'totals' => $totals,
        'rows_total' => (int) ($tot['posts'] ?? 0), 'offset' => (int) $q['offset'], 'returned' => count($out)];

    if ($q['compare_range'] !== null) {
        $cParams = $params;
        $cParams[2] = $q['compare_range'][0];
        $cParams[3] = $q['compare_range'][1];
        $ptot = allstat_fetch_one($pdo, "SELECT COUNT(*) AS posts, $sums FROM social_posts WHERE $where", $cParams) ?? [];
        $result['totals_previous'] = ['posts' => (int) ($ptot['posts'] ?? 0)];
        foreach ($metricKeys as $m) {
            $result['totals_previous'][$m] = allstat_mcp_query_num($ptot[$m] ?? 0);
        }
        $result['totals_change_pct'] = [];
        foreach ($result['totals'] as $k => $v) {
            $result['totals_change_pct'][$k] = allstat_mcp_query_change($v, $result['totals_previous'][$k] ?? null);
        }
    }

    // Souhrn po obdobích (počet příspěvků a součty) místo listování všech příspěvků.
    if ($q['series'] !== 'none') {
        $periods = allstat_mcp_query_period_keys($q['start'], $q['end'], $q['series']);
        $pkSql = allstat_period_key_sql('metric_date', $q['series']);
        $byP = [];
        foreach (allstat_fetch_all($pdo, "SELECT $pkSql AS pk, COUNT(*) AS posts, $sums FROM social_posts WHERE $where GROUP BY pk", $params) as $r) {
            $byP[(string) $r['pk']] = $r;
        }
        $result['by_period'] = [];
        foreach ($periods as $p => $label) {
            $row = ['period' => $label, 'posts' => (int) ($byP[$p]['posts'] ?? 0)];
            foreach ($metricKeys as $m) {
                $row[$m] = allstat_mcp_query_num($byP[$p][$m] ?? 0);
            }
            $result['by_period'][] = $row;
        }
    }
    $result['rows'] = $out;
    if ((int) ($tot['posts'] ?? 0) > (int) $q['offset'] + count($out)) {
        $result['next_offset'] = (int) $q['offset'] + count($out);
    }

    return $result;
}

/* ------------------------------------------------------------------------------------------------
 * email_campaigns, email_automations: kampaně a automatizace e-mailových zdrojů (lib/email.php)
 * ---------------------------------------------------------------------------------------------- */

/**
 * Metriky kampaně jako SQL: sčítané sloupce a míry v procentech z doručených (bez doručených z odeslaných).
 * $aggregate = součty přes víc kampaní (totals, series), jinak hodnota jedné kampaně.
 */
function allstat_mcp_query_email_metrics(bool $aggregate): array
{
    $c = static fn (string $col): string => $aggregate ? "SUM($col)" : $col;
    $basis = 'NULLIF(CASE WHEN ' . $c('delivered') . ' > 0 THEN ' . $c('delivered') . ' ELSE ' . $c('recipients') . ' END, 0)';
    $out = [];
    foreach (['recipients', 'delivered', 'opens', 'unique_opens', 'clicks', 'unique_clicks', 'unsubscribes', 'bounces', 'spam_complaints', 'orders', 'revenue'] as $col) {
        $out[$col] = $c($col);
    }

    return $out + [
        'delivery_rate' => 'ROUND(' . $c('delivered') . ' * 100 / NULLIF(' . $c('recipients') . ', 0), 1)',
        // SMS otevření neměří (jednotlivá kampaň má NULL, ne 0 %); součty berou jen e-mailové kampaně.
        'open_rate' => ($aggregate ? '' : "CASE WHEN kind IN ('sms', 'sms_automation') THEN NULL ELSE ") . 'ROUND(' . $c('unique_opens') . " * 100 / $basis, 1)" . ($aggregate ? '' : ' END'),
        'click_rate' => 'ROUND(' . $c('unique_clicks') . " * 100 / $basis, 1)",
        'click_to_open' => ($aggregate ? '' : "CASE WHEN kind IN ('sms', 'sms_automation') THEN NULL ELSE ") . 'ROUND(' . $c('unique_clicks') . ' * 100 / NULLIF(' . $c('unique_opens') . ', 0), 1)' . ($aggregate ? '' : ' END'),
        'unsubscribe_rate' => 'ROUND(' . $c('unsubscribes') . " * 100 / $basis, 1)",
        'bounce_rate' => 'ROUND(' . $c('bounces') . ' * 100 / NULLIF(' . $c('recipients') . ', 0), 1)',
        'revenue_per_email' => 'ROUND(' . $c('revenue') . " / $basis, 2)",
    ];
}

/**
 * Kampaně (období podle dne odeslání) nebo automatizace a pop-upy (čísla za celou dobu běhu) s filtrem,
 * řazením a stránkováním. totals jsou bez objednávek a tržeb: objednávka bývá připsaná více kampaním.
 */
function allstat_mcp_query_email(PDO $pdo, array $q, bool $automations): array
{
    $pk = (string) $q['source']['provider_key'];
    if (!in_array($pk, ['leadhub', 'ecomail'], true)) {
        throw new InvalidArgumentException('Dataset ' . $q['dataset'] . ' je jen pro e-mailové zdroje Leadhub a Ecomail. Tento zdroj (' . $pk . ') kampaně nemá.');
    }
    $cid = (int) $q['source']['connection_id'];
    $rowExpr = allstat_mcp_query_email_metrics(false);
    $sumExpr = allstat_mcp_query_email_metrics(true);
    $allowed = array_keys($rowExpr);
    $metricKeys = $q['metrics'] ?: ['recipients', 'delivered', 'unique_opens', 'unique_clicks', 'unsubscribes', 'bounces', 'orders', 'revenue', 'open_rate', 'click_rate', 'click_to_open', 'unsubscribe_rate'];
    foreach ($metricKeys as $m) {
        if (!in_array($m, $allowed, true)) {
            throw new InvalidArgumentException('metrics: neznámá metrika kampaně "' . (is_scalar($m) ? (string) $m : '') . '". Jde: ' . implode(', ', $allowed) . '.');
        }
    }
    $dateSort = $automations ? 'created' : 'sent_at';
    $sort = $q['sort'] !== '' ? $q['sort'] : ($automations ? 'recipients' : 'sent_at');
    if (!in_array($sort, array_merge($allowed, [$dateSort]), true)) {
        throw new InvalidArgumentException('sort: jde řadit podle ' . $dateSort . ' nebo metrik ' . implode(', ', $allowed) . '.');
    }
    if ($sort !== $dateSort && !in_array($sort, $metricKeys, true)) {
        $metricKeys[] = $sort;
    }

    $kinds = $automations ? ['automation', 'sms_automation', 'popup'] : ALLSTAT_EMAIL_ONE_OFF_KINDS;
    $where = 'connection_id = ? AND stats_at IS NOT NULL';
    $params = [$cid];
    $kindFilter = null;
    foreach ($q['filters'] as $fk => $fv) {
        $fv = is_scalar($fv) ? (string) $fv : '';
        if ($fk === 'kind' && in_array($fv, $kinds, true)) {
            $kindFilter = $fv;
        } elseif ($fk === 'state' && $automations && $fv !== '') {
            $where .= ' AND state = ?';
            $params[] = mb_substr($fv, 0, 30);
        } else {
            throw new InvalidArgumentException($automations
                ? 'filters: u automatizací jde filtrovat podle kind (automation, sms_automation, popup) a state (např. active, paused).'
                : 'filters: u kampaní jde filtrovat podle kind (campaign, ab, sms).');
        }
    }
    $useKinds = $kindFilter === null ? $kinds : [$kindFilter];
    $where .= ' AND kind IN (' . implode(',', array_fill(0, count($useKinds), '?')) . ')';
    $params = array_merge($params, $useKinds);
    if ($automations) {
        $where .= " AND COALESCE(state, '') NOT IN ('draft', 'deleted')";
    }
    if ($q['filter'] !== '') {
        $like = allstat_mcp_query_like($q['filter']);
        $where .= $automations ? ' AND name LIKE ?' : ' AND (name LIKE ? OR subject LIKE ? OR utm_campaign LIKE ?)';
        $params = array_merge($params, $automations ? [$like] : [$like, $like, $like]);
    }
    $inPeriod = static fn (string $s, string $e): array => $automations ? [$where, $params] : [$where . ' AND metric_date BETWEEN ? AND ?', array_merge($params, [$s, $e])];
    [$w, $p] = $inPeriod($q['start'], $q['end']);

    $orderSql = $sort === $dateSort
        ? 'metric_date ' . $q['order'] . ', sent_at ' . $q['order'] . ', name ASC'
        : '(' . $rowExpr[$sort] . ') IS NULL, ' . $rowExpr[$sort] . ' ' . $q['order'] . ', metric_date DESC, name ASC';
    $cols = implode(', ', array_map(static fn (string $m): string => $rowExpr[$m] . " AS `$m`", $metricKeys));
    $rows = allstat_fetch_all($pdo, "SELECT kind, name, subject, state, metric_date, sent_at, utm_campaign, currency, extra_json, $cols
        FROM email_campaigns WHERE $w ORDER BY $orderSql LIMIT " . (int) $q['limit'] . ' OFFSET ' . (int) $q['offset'], $p);
    $count = (int) (allstat_fetch_one($pdo, "SELECT COUNT(*) AS n FROM email_campaigns WHERE $w", $p)['n'] ?? 0);

    $out = [];
    foreach ($rows as $r) {
        $item = ['name' => allstat_mcp_tool_sanitize((string) $r['name']), 'kind' => (string) $r['kind'], 'kind_label' => allstat_email_kind_label((string) $r['kind'])];
        if ($automations) {
            $item['state'] = allstat_mcp_tool_sanitize_or_null($r['state'], 40);
            $item['created'] = (string) $r['metric_date'];
        } else {
            $item['subject'] = allstat_mcp_tool_sanitize_or_null($r['subject'], 200);
            $item['sent_date'] = (string) $r['metric_date'];
            $item['sent_at'] = $r['sent_at'] ? substr((string) $r['sent_at'], 0, 16) : null;
            $item['utm_campaign'] = allstat_mcp_tool_sanitize_or_null($r['utm_campaign'], 120, 'params');
        }
        foreach ($metricKeys as $m) {
            $item[$m] = allstat_mcp_query_num($r[$m] ?? null);
        }
        if (in_array('revenue', $metricKeys, true) || in_array('revenue_per_email', $metricKeys, true)) {
            $item['currency'] = allstat_mcp_tool_sanitize_or_null($r['currency'], 3);
        }
        if ((string) $r['kind'] === 'popup') {
            $extra = json_decode((string) ($r['extra_json'] ?? ''), true);
            $item['popup'] = [];
            foreach (['impressions_teaser', 'impressions_content', 'reach', 'leads'] as $k) {
                if (is_array($extra) && isset($extra[$k]) && is_numeric($extra[$k])) {
                    $item['popup'][$k] = (int) $extra[$k];
                }
            }
        }
        $out[] = $item;
    }

    // Součty jen ze stejnorodých položek (e-mailové kampaně, e-mailové automatizace), jinak by SMS a pop-upy zkreslily míry.
    $totalKinds = $kindFilter !== null ? [$kindFilter] : ($automations ? ['automation'] : ALLSTAT_EMAIL_SEND_KINDS);
    $totalMetrics = array_values(array_filter($metricKeys, static fn (string $m): bool => !in_array($m, ['orders', 'revenue', 'revenue_per_email'], true)));
    $countKey = $automations ? 'automations' : 'campaigns';
    $isRate = static fn (string $m): bool => str_ends_with($m, '_rate') || in_array($m, ['click_to_open', 'revenue_per_email'], true);
    // Druhy jsou z pevného seznamu, přesto jdou do SQL escapované (PDO::quote), ne vlepené.
    $kindsSql = implode(', ', array_map(static fn (string $k): string => (string) $pdo->quote($k), $totalKinds));
    $totals = static function (string $tw, array $tp) use ($pdo, $kindsSql, $totalMetrics, $sumExpr, $countKey): array {
        $sel = 'COUNT(*) AS n' . ($totalMetrics ? ', ' . implode(', ', array_map(static fn (string $m): string => $sumExpr[$m] . " AS `$m`", $totalMetrics)) : '');
        $row = allstat_fetch_one($pdo, "SELECT $sel FROM email_campaigns WHERE $tw AND kind IN (" . $kindsSql . ")", $tp) ?? [];
        $t = [$countKey => (int) ($row['n'] ?? 0)];
        foreach ($totalMetrics as $m) {
            $t[$m] = allstat_mcp_query_num($row[$m] ?? null);
        }

        return $t;
    };
    $result = [
        'metrics' => $metricKeys,
        'sort' => $sort,
        'order' => strtolower($q['order']),
        'totals' => $totals($w, $p),
        'totals_note' => 'totals: ' . ($kindFilter !== null ? 'položky druhu ' . $kindFilter : ($automations ? 'jen e-mailové automatizace (bez SMS automatizací a pop-upů)' : 'jen e-mailové kampaně a A/B testy (bez SMS)'))
            . ', míry ze součtů; bez objednávek a tržeb, ty se přes kampaně nesčítají.',
        'rows_total' => $count,
        'offset' => (int) $q['offset'],
        'returned' => count($out),
    ];
    if ($automations) {
        $result['period_note'] = 'Automatizace a pop-upy mají čísla za celou dobu běhu, zvolené období, compare ani series se na ně nepoužijí. Kolik zpráv automatizace odeslaly v období, ukazuje get_source_metrics (automation_sent_in_period).';
    }

    if (!$automations && $q['compare_range'] !== null) {
        [$cw, $cp] = $inPeriod($q['compare_range'][0], $q['compare_range'][1]);
        $result['totals_previous'] = $totals($cw, $cp);
        $result['totals_change'] = [];
        foreach ($result['totals'] as $k => $v) {
            $prev = $result['totals_previous'][$k] ?? null;
            $result['totals_change'][$k . ($isRate($k) ? '_pp' : '_pct')] = $isRate($k)
                ? ($v === null || $prev === null ? null : round((float) $v - (float) $prev, 1))
                : allstat_mcp_query_change($v, $prev);
        }
    }

    if (!$automations && $q['series'] !== 'none') {
        $periods = allstat_mcp_query_period_keys($q['start'], $q['end'], $q['series']);
        $pkSql = allstat_period_key_sql('metric_date', $q['series']);
        $sel = implode(', ', array_map(static fn (string $m): string => $sumExpr[$m] . " AS `$m`", $totalMetrics));
        $byP = [];
        foreach (allstat_fetch_all($pdo, "SELECT $pkSql AS pk, COUNT(*) AS n" . ($sel !== '' ? ', ' . $sel : '') . " FROM email_campaigns
            WHERE $w AND kind IN (" . $kindsSql . ") GROUP BY pk", $p) as $r) {
            $byP[(string) $r['pk']] = $r;
        }
        $result['by_period'] = [];
        foreach ($periods as $pKey => $label) {
            $row = ['period' => $label, 'campaigns' => (int) ($byP[$pKey]['n'] ?? 0)];
            foreach ($totalMetrics as $m) {
                $row[$m] = isset($byP[$pKey]) ? allstat_mcp_query_num($byP[$pKey][$m]) : ($isRate($m) ? null : 0);
            }
            $result['by_period'][] = $row;
        }
    }

    $result['rows'] = $out;
    if ($count > (int) $q['offset'] + count($out)) {
        $result['next_offset'] = (int) $q['offset'] + count($out);
    }

    return $result;
}

/* ------------------------------------------------------------------------------------------------
 * merchant_products, merchant_issues: Google Merchant Center (lib/google-merchant.php)
 * ---------------------------------------------------------------------------------------------- */

function allstat_mcp_query_require_merchant(array $q): int
{
    if ((string) $q['source']['provider_key'] !== 'google_merchant') {
        throw new InvalidArgumentException('Dataset ' . $q['dataset'] . ' je jen pro zdroj Google Merchant Center. Tento zdroj (' . $q['source']['provider_key'] . ') produkty nemá.');
    }

    return (int) $q['source']['connection_id'];
}

function allstat_mcp_query_merchant_products(PDO $pdo, array $q): array
{
    $cid = allstat_mcp_query_require_merchant($q);
    $currency = allstat_gmc_main_currency($pdo, $cid);
    $ds = [
        'table' => 'gmc_product_daily',
        'dims' => ['offer_id' => 'offer_id', 'marketing_method' => 'marketing_method'],
        'default_group' => ['offer_id'],
        'text' => "CONCAT_WS(' ', title, offer_id COLLATE utf8mb4_czech_ci)",
        'metrics' => [
            'clicks' => 'SUM(clicks)', 'conversions' => 'SUM(conversions)',
            // Měna je kód z databáze, do SQL jde escapovaná.
            'conversion_value' => 'SUM(CASE WHEN currency = ' . $pdo->quote($currency) . ' THEN conversion_value ELSE 0 END)',
        ],
        'ratio' => [],
        'primary' => 'clicks',
    ];
    $result = allstat_mcp_query_grouped($pdo, $q, $ds, ['connection_id = ?'], [$cid]);
    $offers = array_values(array_unique(array_filter(array_map(static fn (array $r): string => (string) ($r['offer_id'] ?? ''), $result['rows']), static fn (string $o): bool => $o !== '')));
    if ($offers) {
        $in = implode(',', array_fill(0, count($offers), '?'));
        $titles = [];
        foreach (allstat_fetch_all($pdo, "SELECT offer_id, title FROM gmc_product_daily WHERE connection_id = ? AND title <> '' AND offer_id IN ($in) GROUP BY offer_id, title ORDER BY MAX(metric_date) ASC", [$cid, ...$offers]) as $r) {
            $titles[(string) $r['offer_id']] = (string) $r['title'];
        }
        $status = [];
        foreach (allstat_fetch_all($pdo, "SELECT offer_id, feed_label, status FROM gmc_products WHERE connection_id = ? AND source_kind <> 'found' AND offer_id IN ($in) ORDER BY feed_label ASC", [$cid, ...$offers]) as $r) {
            $status[(string) $r['offer_id']][allstat_mcp_tool_sanitize((string) $r['feed_label'])] = (string) $r['status'];
        }
        foreach ($result['rows'] as &$row) {
            $offer = (string) $row['offer_id'];
            $row['title'] = allstat_mcp_tool_sanitize_or_null($titles[$offer] ?? null, 200);
            $row['feed_status'] = $status[$offer] ?? null;
        }
        unset($row);
    }

    return ['currency' => $currency !== '' ? $currency : null] + $result;
}

/** Produkty, které nejsou plně schválené nebo mají problém; stav k poslední synchronizaci. */
function allstat_mcp_query_merchant_issues(PDO $pdo, array $q): array
{
    $cid = allstat_mcp_query_require_merchant($q);
    $where = "connection_id = ? AND (status <> 'eligible' OR issues_json IS NOT NULL)";
    $params = [$cid];
    $filters = ['source' => 'own'];
    $allowed = ['source' => ['own', 'found', 'all'], 'status' => array_values(ALLSTAT_GMC_STATUSES), 'severity' => array_values(ALLSTAT_GMC_SEVERITIES)];
    foreach ($q['filters'] as $fk => $fv) {
        $fv = is_scalar($fv) ? (string) $fv : '';
        if (isset($allowed[$fk]) ? !in_array($fv, $allowed[$fk], true) : ($fk !== 'code' || $fv === '')) {
            throw new InvalidArgumentException('filters: jde source (own, found, all), status (eligible, limited, pending, disapproved), severity (disapproved, demoted, pending) a code (kód problému).');
        }
        $filters[$fk] = $fv;
    }
    if ($filters['source'] !== 'all') {
        $where .= $filters['source'] === 'found' ? " AND source_kind = 'found'" : " AND source_kind <> 'found'";
    }
    if (isset($filters['status'])) {
        $where .= ' AND status = ?';
        $params[] = $filters['status'];
    }
    if ($q['filter'] !== '') {
        $where .= " AND CONCAT_WS(' ', title, offer_id COLLATE utf8mb4_czech_ci) LIKE ?";
        $params[] = allstat_mcp_query_like($q['filter']);
    }
    if ($q['sort'] !== '' || $q['metrics'] || $q['group_by']) {
        throw new InvalidArgumentException('Dataset merchant_issues nemá sort, metrics ani group_by: řadí se podle stavu (neschválené první) a názvu.');
    }
    $rows = allstat_fetch_all($pdo, "SELECT offer_id, language, feed_label, title, status, source_kind, issues_json, availability, expires_on, checked_on FROM gmc_products WHERE $where
        ORDER BY FIELD(status, 'disapproved', 'pending', 'limited', 'eligible'), title ASC, product_key ASC", $params);

    $items = [];
    $totals = [];
    foreach ($rows as $r) {
        $issues = array_values(array_filter(json_decode((string) ($r['issues_json'] ?? ''), true) ?: [], static fn (array $i): bool => (!isset($filters['severity']) || $i['severity'] === $filters['severity']) && (!isset($filters['code']) || $i['code'] === $filters['code'])));
        if (!$issues && (isset($filters['severity']) || isset($filters['code']))) {
            continue;
        }
        foreach ($issues as $i) {
            $key = $i['severity'] . "\0" . allstat_gmc_issue_key($i['code'], $i['attribute']);
            $totals[$key] = ($totals[$key] ?? 0) + 1;
        }
        $items[] = [
            'offer_id' => allstat_mcp_tool_sanitize((string) $r['offer_id']),
            'title' => allstat_mcp_tool_sanitize_or_null($r['title'], 200),
            'language' => allstat_mcp_tool_sanitize((string) $r['language']),
            'feed_label' => allstat_mcp_tool_sanitize((string) $r['feed_label']),
            'status' => (string) $r['status'],
            'source' => (string) $r['source_kind'] !== '' ? (string) $r['source_kind'] : 'unknown',
            'availability' => allstat_mcp_tool_sanitize_or_null($r['availability'], 30),
            'expires_on' => $r['expires_on'] !== null ? (string) $r['expires_on'] : null,
            'issues' => array_map(static fn (array $i): array => [
                'code' => allstat_mcp_tool_sanitize((string) $i['code']),
                'attribute' => allstat_mcp_tool_sanitize_or_null($i['attribute'], 40),
                'severity' => (string) $i['severity'],
                'action_needed' => $i['resolution'] === 'MERCHANT_ACTION',
                'countries' => array_map(static fn ($c): string => allstat_mcp_tool_sanitize((string) $c, 5), $i['countries']),
            ], $issues),
        ];
    }
    arsort($totals);
    $issueTotals = [];
    $texts = allstat_gmc_issue_texts($pdo, $cid);
    foreach (array_slice($totals, 0, 50, true) as $key => $count) {
        [$severity, $issue] = explode("\0", (string) $key, 2);
        [$code, $attribute] = array_pad(explode('|', $issue, 2), 2, null);
        $guide = allstat_gmc_issue_guide($issue, $texts);
        $issueTotals[] = ['code' => allstat_mcp_tool_sanitize($code), 'attribute' => allstat_mcp_tool_sanitize_or_null($attribute, 40), 'severity' => $severity, 'products' => $count,
            'title' => allstat_mcp_tool_sanitize($guide['title'], 200), 'why' => allstat_mcp_tool_sanitize($guide['why'], 400), 'fix' => allstat_mcp_tool_sanitize($guide['fix'], 400), 'help_url' => $guide['url'] !== '' ? $guide['url'] : null];
    }
    $page = array_slice($items, (int) $q['offset'], (int) $q['limit']);
    $checked = allstat_fetch_one($pdo, 'SELECT MAX(checked_on) AS d FROM gmc_products WHERE connection_id = ?', [$cid]);
    $result = [
        'checked_on' => !empty($checked['d']) ? (string) $checked['d'] : null,
        'period_note' => 'Aktuální stav feedu; zvolené období, compare ani series se na něj nepoužijí.',
        'source_filter' => $filters['source'],
        'issue_totals' => $issueTotals,
        'rows_total' => count($items),
        'offset' => (int) $q['offset'],
        'returned' => count($page),
        'rows' => $page,
    ];
    if (count($items) > (int) $q['offset'] + count($page)) {
        $result['next_offset'] = (int) $q['offset'] + count($page);
    }

    return $result;
}
