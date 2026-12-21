<?php

/**
 * Declarative provider sync recipes + per-API-family engines.
 *
 * Adding a provider in an already-supported family = add a recipe entry below (config only).
 * A brand-new API family = add one engine function + a recipe. GA4/GSC keep their own
 * (verified) sync functions in lib/sync.php and are dispatched separately.
 *
 * All family engines here write into the generic provider_metrics_daily store, so no
 * per-provider table/dashboard code is ever needed.
 */
require_once __DIR__ . '/sync-guard.php';

require_once __DIR__ . '/social-thumbs.php';
require_once __DIR__ . '/openai-ads.php';
require_once __DIR__ . '/bing-wmt.php';
require_once __DIR__ . '/google-business.php';
require_once __DIR__ . '/google-merchant.php';
require_once __DIR__ . '/tiktok-ads.php';
require_once __DIR__ . '/leadhub.php';
require_once __DIR__ . '/ecomail.php';
require_once __DIR__ . '/woocommerce.php';

require_once __DIR__ . '/oauth.php';
require_once __DIR__ . '/microsoft-ads.php';

/**
 * Highest Meta rate-limit usage % from a response's headers. Meta reports each limit as 0–100 (%
 * of the rolling-window budget consumed): X-App-Usage (call_count/cputime/time), X-Ad-Account-Usage
 * (acc_id_util_pct) and X-Business-Use-Case-Usage (per-asset array). Page-token & ads calls are
 * governed by the BUC header, app-token calls by App-Usage. Returns -1 when no usage header present.
 */
function allstat_meta_usage_pct(array $resp): float
{
    $headers = $resp['headers'] ?? [];
    $max = -1.0;
    $bump = static function ($v) use (&$max): void {
        if (is_numeric($v) && (float) $v > $max) { $max = (float) $v; }
    };

    if (isset($headers['x-app-usage']) && is_array($a = json_decode((string) $headers['x-app-usage'], true))) {
        foreach (['call_count', 'total_cputime', 'total_time'] as $k) { $bump($a[$k] ?? null); }
    }
    if (isset($headers['x-ad-account-usage']) && is_array($a = json_decode((string) $headers['x-ad-account-usage'], true))) {
        $bump($a['acc_id_util_pct'] ?? null);
    }
    if (isset($headers['x-business-use-case-usage']) && is_array($b = json_decode((string) $headers['x-business-use-case-usage'], true))) {
        foreach ($b as $entries) {
            foreach ((array) $entries as $e) {
                if (!is_array($e)) { continue; }
                foreach (['call_count', 'total_cputime', 'total_time'] as $k) { $bump($e[$k] ?? null); }
            }
        }
    }

    return $max;
}

/**
 * Persist the latest Meta usage % to the connection's quota_json (visible in the admin) and, if it is
 * at/over $threshold, throw to abort the sync BEFORE the next expensive phase. Because the sync writes
 * to the DB incrementally, partial data is kept and the rest is picked up on the next (cron) run. This
 * is the actual guard that keeps backfills / repeated manual syncs from blowing the rate limit.
 */
function allstat_meta_guard(PDO $pdo, int $connId, array $resp, float $threshold = 90.0): float
{
    $pct = allstat_meta_usage_pct($resp);
    if ($pct >= 0) {
        try {
            $pdo->prepare('UPDATE domain_sources SET quota_json = ?, quota_updated_at = NOW() WHERE id = ?')
                ->execute([json_encode(['meta_usage_pct' => round($pct, 1), 'at' => date('c')]), $connId]);
        } catch (Throwable) { /* quota column is optional */ }
        if ($pct >= $threshold) {
            throw new RuntimeException(sprintf('Meta rate limit na %.0f %% – sync zastaven kvůli ochraně limitu. Zbytek se dosynuje při dalším běhu.', $pct));
        }
    }

    return $pct;
}

function allstat_sync_recipe(string $providerKey): ?array
{
    return match ($providerKey) {
        'facebook_pages' => [
            'engine' => 'meta_graph',
            'object' => 'page',
            // Post-Nov-2025 valid Page Insights metrics (page_impressions + page_fans were retired).
            // All are daily counts → safely summable over a range. The engine skips any that Meta
            // rejects (further deprecations land 15. 6. 2026), so the sync never 400s as a whole.
            'metrics' => [
                // Dosah = počet různých lidí (Business Suite mu od 31. 10. 2026 říká „Diváci“). Starý
                // page_impressions_unique Meta zrušila 15. 6. 2026, proto se už nežádá.
                // page_fan_adds/page_fan_removes are ALREADY dead (verified live → "must be a valid insights
                // metric"); the surviving follower-change metrics are page_daily_follows/page_daily_unfollows.
                'page_total_media_view_unique' => 'reach',
                'page_media_view' => 'page_impressions',
                'page_post_engagements' => 'engagements',
                'page_views_total' => 'page_views',
                // Noví sledující jako v Business Suite („Sledování“): unikátní varianta. page_daily_follows počítal
                // i opakovaná sledování a vycházel jinak (ověřeno sondou 3. 11. 2026: unikátní 2 = Business Suite 2).
                'page_daily_follows_unique' => 'new_follows',
                'page_daily_unfollows' => 'unfollows',
                // Zhlédnutí videí aspoň na 3 s (Business Suite „Zhlédnutí 3 sekund“). Zrušená je jen unikátní
                // varianta page_video_views_unique; kdyby Meta vzala i tuhle, engine ji sám ztlumí.
                'page_video_views' => 'video_views',
                // Doba sledování videí stránky v ms (Business Suite „Doba sledování“) a reakce na obsah stránky po dnech
                // (objekt like/love/… → engine ho sečte). Komentáře a sdílení za stránku API jako metriku nedává.
                'page_video_view_time' => 'video_view_time',
                'page_actions_post_reactions_total' => 'reactions',
            ],
        ],
        'instagram_business' => [
            'engine' => 'meta_graph',
            'object' => 'ig',
            // reach + follower_count are valid period=day time series. profile_views was DROPPED – Meta
            // moved it to metric_type=total_value (a single range value, no daily series), which doesn't fit
            // the daily-sum model; it 400'd and was skipped anyway. follower_count = daily new followers.
            'metrics' => ['reach' => 'reach', 'follower_count' => 'new_follows'],
        ],
        'meta_ads' => [
            'engine' => 'meta_graph',
            'object' => 'ads',
            'metrics' => ['impressions' => 'impressions', 'clicks' => 'clicks', 'spend' => 'spend', 'reach' => 'reach'],
            // Konverze a jejich hodnota jsou v polích `actions` a `action_values`. Meta tam jednu událost uvádí
            // pod víc typy: souhrnným (omni_purchase, lead) a zároveň podle místa (pixel, Facebook). Proto se u každé
            // události bere první souhrnný typ, který v odpovědi je, a součet dílčích typů jen tehdy, když souhrn chybí.
            // událost => [souhrnné typy podle přednosti, dílčí typy, které se nepřekrývají]
            'conversion_actions' => [
                'purchase' => [['omni_purchase', 'purchase'], ['offsite_conversion.fb_pixel_purchase', 'onsite_conversion.purchase']],
                'lead' => [['lead'], ['offsite_conversion.fb_pixel_lead', 'onsite_conversion.lead_grouped']],
                'complete_registration' => [['omni_complete_registration', 'complete_registration'], ['offsite_conversion.fb_pixel_complete_registration']],
                'submit_application' => [['submit_application_total', 'submit_application'], []],
                'subscribe' => [['subscribe_total', 'subscribe'], []],
                'start_trial' => [['start_trial_total', 'start_trial'], []],
            ],
            'value_actions' => [
                'purchase' => [['omni_purchase', 'purchase'], ['offsite_conversion.fb_pixel_purchase', 'onsite_conversion.purchase']],
            ],
        ],
        'linkedin_company' => [
            'engine' => 'linkedin',
            'history_months' => ALLSTAT_LINKEDIN_HISTORY_MONTHS,
            'metrics' => ['impressionCount' => 'impressions', 'clickCount' => 'clicks', 'likeCount' => 'likes', 'shareCount' => 'shares', 'commentCount' => 'comments', 'engagement' => 'engagement_rate'],
        ],
        'clarity' => [
            'engine' => 'clarity',
            // Clarity API is a tiny rolling window (last ~3 days) hard-capped at 10 calls/day,
            // so month-by-month backfill is impossible – treat backfill as a single call.
            'single_shot' => true,
        ],
        'google_ads' => [
            'engine' => 'google_ads',
            'metrics' => ['impressions' => 'impressions', 'clicks' => 'clicks', 'cost' => 'cost', 'conversions' => 'conversions', 'conversion_value' => 'conversion_value'],
        ],
        'openai_ads' => [
            'engine' => 'openai_ads',
            'metrics' => ['impressions' => 'impressions', 'clicks' => 'clicks', 'spend' => 'cost', 'conversions' => 'conversions', 'order_created_attributed_sales' => 'conversion_value'],
        ],
        'microsoft_ads' => [
            'engine' => 'microsoft_ads',
            'metrics' => ['impressions' => 'impressions', 'clicks' => 'clicks', 'cost' => 'cost', 'conversions' => 'conversions', 'conversion_value' => 'conversion_value'],
        ],
        'tiktok_ads' => [
            'engine' => 'tiktok_ads',
            'metrics' => ['impressions' => 'impressions', 'clicks' => 'clicks', 'spend' => 'cost', 'conversion' => 'conversions', 'total_purchase_value' => 'conversion_value'],
        ],
        'bing_wmt' => [
            'engine' => 'bing_wmt',
            // API nemá parametr období a vrací celou historii (~6 měsíců) jedním voláním: „Stáhnout historii“ = jeden běh.
            'single_shot' => true,
            'metrics' => ['Clicks' => 'clicks', 'Impressions' => 'impressions', 'CrawledPages' => 'crawled_pages', 'InIndex' => 'in_index', 'InLinks' => 'inlinks'],
        ],
        'google_business' => [
            'engine' => 'google_business',
            'metrics' => allstat_google_business_metrics(),
        ],
        'google_merchant' => [
            'engine' => 'google_merchant',
            'metrics' => ['clicks' => 'clicks', 'impressions' => 'impressions', 'conversions' => 'conversions'],
        ],
        'seznam_wmt' => [
            'engine' => 'seznam_wmt',
            'metrics' => ['indexed' => 'indexed', 'content' => 'content', 'downloaded' => 'downloaded', 'error' => 'error', 'redirected' => 'redirected', 'doc_count' => 'doc_count'],
        ],
        'leadhub' => [
            'engine' => 'leadhub',
            // Kampaně mají celoživotní čísla, období se nepoužívá. Běh má časový rozpočet; co nestihne
            // (stats['pending']), doplní další běh, „Stáhnout historii“ proto volá znovu, dokud něco zbývá.
            'single_shot' => true,
            'resumable' => true,
            'metrics' => [],
        ],
        'ecomail' => [
            'engine' => 'ecomail',
            'single_shot' => true,
            'resumable' => true,
            'metrics' => [],
        ],
        'woocommerce' => [
            'engine' => 'woocommerce',
            'single_shot' => true,
            'resumable' => true,
            'metrics' => [],
        ],
        'youtube' => [
            'engine' => 'youtube',
            // YouTube Analytics (dimensions=day) → lokální klíče; všechno denní COUNTY kromě
            // averageViewDuration (denní PRŮMĚR v sekundách, ve view se přepočítá ze součtů).
            'metrics' => ['views' => 'views', 'estimatedMinutesWatched' => 'watch_time_min', 'averageViewDuration' => 'avg_view_duration',
                'likes' => 'likes', 'comments' => 'comments', 'shares' => 'shares', 'subscribersGained' => 'new_follows', 'subscribersLost' => 'unfollows'],
        ],
        default => null,
    };
}

/**
 * Zápis do provider_metrics_daily. $add = true hodnoty stejného klíče sčítá: patří k rozpadům podle textu (kampaň,
 * dotaz, stránka), kde databáze bere jako stejné i názvy lišící se diakritikou, velikostí písmen nebo až za 120. znakem.
 * Jen po smazání toho, co se nahrazuje, jinak by se čísla s každou synchronizací zvětšovala.
 * Bez $add nula nepřepíše číslo ustáleného dne (lib/sync-guard.php).
 */
function allstat_pm_statement(PDO $pdo, bool $add = false): PDOStatement
{
    return $pdo->prepare('
        INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE metric_value = ' . ($add ? 'metric_value + VALUES(metric_value)' : allstat_keep_sql('metric_value')) . '
    ');
}

/**
 * $connectionId is domain_sources.id – the per-connection grain, so two connections of the same
 * provider on one domain (e.g. two Facebook pages) never overwrite each other. $sourceId stays the
 * data_sources.id (provider type) for provider-name joins/reports.
 */
function allstat_pm_put(PDOStatement $stmt, int $domainId, int $sourceId, int $connectionId, string $date, string $key, float $value, string $dimension = ''): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $stmt->execute([$domainId, $sourceId, $connectionId, $date, mb_substr($key, 0, 80), mb_substr($dimension, 0, 120), $value]);
    if ($dimension === '') { AllstatSyncSeen::note($connectionId, $date, $key, $value); }

    return true;
}

/**
 * Run a recipe-based engine. Returns stats array with a 'summary'.
 */
function allstat_run_engine(string $engine, PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    return match ($engine) {
        'meta_graph' => allstat_engine_meta_graph($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'linkedin' => allstat_engine_linkedin($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'clarity' => allstat_engine_clarity($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'google_ads' => allstat_engine_google_ads($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'openai_ads' => allstat_engine_openai_ads($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'microsoft_ads' => allstat_engine_microsoft_ads($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'seznam_wmt' => allstat_engine_seznam_wmt($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'bing_wmt' => allstat_engine_bing_wmt($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'google_business' => allstat_engine_google_business($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'google_merchant' => allstat_engine_google_merchant($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'tiktok_ads' => allstat_engine_tiktok_ads($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'youtube' => allstat_engine_youtube($pdo, $config, $connection, $token, $startDate, $endDate, $recipe),
        'leadhub' => allstat_email_locked($pdo, $connection, static fn (): array => allstat_engine_leadhub($pdo, $config, $connection, $token, $startDate, $endDate, $recipe)),
        'ecomail' => allstat_email_locked($pdo, $connection, static fn (): array => allstat_engine_ecomail($pdo, $config, $connection, $token, $startDate, $endDate, $recipe)),
        'woocommerce' => allstat_email_locked($pdo, $connection, static fn (): array => allstat_engine_woocommerce($pdo, $config, $connection, $token, $startDate, $endDate, $recipe)),
        default => throw new RuntimeException('Neznámý engine: ' . $engine),
    };
}

/**
 * Další stránka z `paging.next` odpovědi Graph API, jen když míří přes HTTPS na stejný host jako $base.
 * Adresa nese access_token v query, takže ji nepouštíme jinam. Prázdný řetězec = konec stránkování.
 */
function allstat_meta_paging_next(array $resp, string $base): string
{
    $next = (string) ($resp['json']['paging']['next'] ?? '');
    $baseHost = strtolower((string) parse_url($base, PHP_URL_HOST));

    if ($next === '' || strtolower((string) parse_url($next, PHP_URL_SCHEME)) !== 'https'
        || $baseHost === '' || strtolower((string) parse_url($next, PHP_URL_HOST)) !== $baseHost) {
        return '';
    }

    return $next;
}

/**
 * Stejná pole pro víc objektů Graph API najednou → [id => objekt]. Dřív přes `GET /?ids=a,b&fields=…`, jenže Meta
 * tenhle dotaz od Graph API v26.0 ruší a od 27. 10. 2026 i ve všech starších verzích („Root requests using
 * GET /?ids=... return an error. Use per-object requests or supported batching."). Teď přes Batch API:
 * POST na kořen verze s `batch=[{method, relative_url}]`, nejvýš 50 požadavků v dávce, každý vrací vlastní
 * `code` a `body`. Objekt s chybou (třeba metrika, kterou daný typ příspěvku nemá) se jen vynechá, ostatní
 * z dávky zůstanou; dřív jedna chyba zahodila celých 50 id. Položky, které Meta nestihla (null v odpovědi),
 * se jednou zopakují. Selhání celé dávky (síť, 5xx) se zopakuje jednou, pak dávka chybí, jako dřív.
 */
function allstat_meta_batch_get(string $base, string $token, array $ids, string $fields): array
{
    $out = [];
    $relative = static fn (string $id): string => rawurlencode($id) . '?fields=' . rawurlencode($fields);
    $post = static function (array $chunk) use ($base, $token, $relative): array {
        $batch = array_map(static fn (string $id): array => ['method' => 'GET', 'relative_url' => $relative($id)], $chunk);
        $body = 'access_token=' . rawurlencode($token) . '&include_headers=false&batch=' . rawurlencode((string) json_encode($batch));
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'];
        $resp = allstat_http_request('POST', rtrim($base, '/') . '/', $headers, $body, 90);
        if ($resp['status'] === 0 || $resp['status'] >= 500) {
            usleep(1500000);
            $resp = allstat_http_request('POST', rtrim($base, '/') . '/', $headers, $body, 90);
        }
        return $resp['status'] === 200 && is_array($resp['json'] ?? null) ? $resp['json'] : [];
    };
    $ids = array_values(array_unique(array_map('strval', $ids)));
    foreach (array_chunk($ids, 50) as $chunk) {
        $retry = [];
        foreach ([$chunk, null] as $round => $todo) {
            $todo ??= $retry;
            if (!$todo) { break; }
            $answers = $post($todo);
            foreach ($todo as $i => $id) {
                $item = $answers[$i] ?? null;
                if (!is_array($item)) {
                    if ($round === 0 && $answers) { $retry[] = $id; }
                    continue;
                }
                $obj = json_decode((string) ($item['body'] ?? ''), true);
                if ((int) ($item['code'] ?? 0) === 200 && is_array($obj)) {
                    $out[$id] = $obj;
                }
            }
        }
    }
    return $out;
}

/**
 * Konverze a jejich hodnota z polí `actions` / `action_values` ([['action_type' => 'purchase', 'value' => '3'], ...]).
 * $conversionEvents a $valueEvents viz recept meta_ads: každá událost se započítá jednou, i když ji Meta uvádí pod
 * několika typy. Chybějící nebo nečitelné hodnoty se přeskočí.
 */
function allstat_meta_parse_actions(array $row, array $conversionEvents, array $valueEvents): array
{
    $sum = static function (mixed $actions, array $events): float {
        $byType = [];
        foreach (is_array($actions) ? $actions : [] as $action) {
            if (is_array($action) && is_numeric($action['value'] ?? null)) {
                $byType[(string) ($action['action_type'] ?? '')] = (float) $action['value'];
            }
        }
        $total = 0.0;
        foreach ($events as [$totals, $parts]) {
            foreach ($totals as $type) {
                if (isset($byType[$type])) {
                    $total += $byType[$type];
                    continue 2;
                }
            }
            $total += array_sum(array_intersect_key($byType, array_flip($parts)));
        }

        return $total;
    };
    $conversions = $sum($row['actions'] ?? null, $conversionEvents);
    $value = $sum($row['action_values'] ?? null, $valueEvents);
    // Awareness/traffic actions – always extracted (the useful metrics for accounts with no conversions:
    // link clicks, landing-page views, video views, post engagement). Stored as their own metric keys.
    $aware = ['link_click' => 0.0, 'landing_page_view' => 0.0, 'video_view' => 0.0, 'post_engagement' => 0.0];
    foreach (is_array($row['actions'] ?? null) ? $row['actions'] : [] as $action) {
        $t = (string) ($action['action_type'] ?? '');
        if (array_key_exists($t, $aware) && is_numeric($action['value'] ?? null)) {
            $aware[$t] = (float) $action['value'];
        }
    }

    return ['conversions' => $conversions, 'conversion_value' => $value, 'aware' => $aware];
}

/**
 * Sum the numeric values of a Meta insights action-shaped field (e.g. video_play_actions,
 * video_thruplay_watched_actions), which arrives as [['action_type'=>..., 'value'=>'N'], ...].
 */
function allstat_meta_sum_action_field($field): float
{
    if (!is_array($field)) {
        return 0.0;
    }
    $sum = 0.0;
    foreach ($field as $entry) {
        if (is_array($entry) && is_numeric($entry['value'] ?? null)) {
            $sum += (float) $entry['value'];
        }
    }

    return $sum;
}

/**
 * Projde všechny stránky insights a každý řádek předá $row. Bez `limit` vrací Meta 25 řádků na stránku, měsíc po dnech
 * by tedy přišel o konec. Chybový stav, nečitelná odpověď i odpověď delší než 100 stránek jsou výjimka: oříznutá data
 * by vypadala jako skutečná. Vrací poslední odpověď (nese vytížení limitu API).
 */
function allstat_meta_insights_each(PDO $pdo, int $connectionId, string $base, string $url, callable $row): array
{
    for ($page = 1; ; $page++) {
        $resp = allstat_http_request('GET', $url, ['Accept' => 'application/json'], null, 60);
        $url = $resp['status'] === 200 ? allstat_meta_paging_next($resp, $base) : '';
        if ($resp['status'] !== 200 || $url !== '') {
            allstat_meta_guard($pdo, $connectionId, $resp);
        }
        if ($resp['status'] !== 200) {
            throw new RuntimeException('Meta Ads API HTTP ' . $resp['status'] . ': ' . (substr((string) $resp['body'], 0, 180) ?: allstat_http_transport_detail($resp)));
        }
        foreach ($resp['json']['data'] ?? [] as $data) {
            $row($data);
        }
        if ($url === '') { return $resp; }
        if ($page >= 100) {
            throw new RuntimeException('Meta Ads: odpověď má víc než 100 stránek, zkrať období.');
        }
    }
}

/**
 * Uloží rozpad reklam $days[den][název][klíč metriky] = hodnota místo toho, co je za tyhle dny uložené. Kampaně, sestavy
 * a reklamy se stejným názvem se sčítají. $keys = všechny klíče rozpadu, $checkKey = klíč se zobrazeními.
 *
 * Celý den se smaže, jen když rozpad dá dohromady aspoň zobrazení celého účtu ($account[den]). Když je menší, něco
 * v odpovědi chybí (dokumentace Mety neříká, jestli vrací i archivované a smazané reklamy), takže se nahradí jen
 * názvy, které přišly, a zbytek uloženého dne zůstane. Metrika, která je za celý ustálený den nulová, nenahradí nic.
 */
function allstat_ads_breakdown_store(PDO $pdo, array $connection, array $days, array $keys, string $checkKey, array $account): int
{
    $scope = [(int) $connection['domain_id'], (int) $connection['id']];
    $in = static fn (array $values): string => implode(',', array_fill(0, count($values), '?'));
    $stmt = allstat_pm_statement($pdo, true);
    $written = 0;
    $sent = [];
    $pdo->beginTransaction();
    try {
        foreach ($days as $date => $names) {
            $settled = (string) $date <= allstat_settled_day();
            $live = $settled ? array_values(array_filter($keys, static fn (string $key): bool => (bool) array_filter(array_column($names, $key)))) : $keys;
            if ($settled) { $names = array_filter($names, static fn (array $values): bool => (bool) array_filter($values)); }
            if (!$names || !$live) { continue; }
            $delete = 'DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key IN (' . $in($live) . ')';
            $params = [...$scope, (string) $date, ...$live];
            if (isset($account[$date]) && array_sum(array_column($names, $checkKey)) >= $account[$date]) {
                if ($settled) { foreach ($live as $key) { $sent[$key][(string) $date] = true; } }
                $pdo->prepare($delete . " AND dimension <> ''")->execute($params);
            } else {
                foreach (array_chunk(array_map(static fn ($name): string => mb_substr((string) $name, 0, 120), array_keys($names)), 500) as $chunk) {
                    $pdo->prepare($delete . ' AND dimension IN (' . $in($chunk) . ')')->execute([...$params, ...$chunk]);
                }
            }
            foreach ($names as $name => $values) {
                foreach (array_intersect_key($values, array_flip($live)) as $key => $value) {
                    if (allstat_pm_put($stmt, $scope[0], (int) $connection['source_id'], $scope[1], (string) $date, (string) $key, (float) $value, (string) $name)) { $written++; }
                }
            }
        }
        allstat_breakdown_zero_fixes($pdo, ...$scope, keys: $keys, sent: $sent);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    return $written;
}

/**
 * Souhrny Meta Ads za CELOU dobu (insights s date_preset=maximum a bez time_increment) pro kampaně, sestavy
 * a reklamy → tabulka meta_ads_totals. Meta tu vrací DEDUPLIKOVANÝ dosah, takže zobrazení ÷ dosah je skutečná
 * frekvence (kolikrát reklamu viděl tentýž člověk). Z denních řádků ji spočítat nejde: součet denních dosahů
 * počítá stejného člověka každý den znovu, proto „frekvence" z nich vycházela kolem 1,0 i u kampaně, kterou
 * lidé viděli opakovaně. Bere i cíl kampaně (objective) a optimalizaci sestavy, podle kterých se kampaň
 * hodnotí. Jméno se ořezává stejně jako `dimension` v provider_metrics_daily (trim + 120 znaků), aby šly
 * souhrny spárovat s denními řádky. Vrací počet zapsaných řádků; chyby DB / rate limitu nechává probublat.
 */
function allstat_meta_ads_sync_totals(PDO $pdo, string $base, string $accountId, string $token, int $connectionId): int
{
    $stmt = $pdo->prepare('INSERT INTO meta_ads_totals (connection_id, level, entity_id, name, objective, optimization_goal, impressions, reach, spend)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name = VALUES(name), objective = VALUES(objective), optimization_goal = VALUES(optimization_goal),
            impressions = VALUES(impressions), reach = VALUES(reach), spend = VALUES(spend), updated_at = CURRENT_TIMESTAMP');
    $levels = [
        'campaign' => ['campaign_id', 'campaign_name', 'objective'],
        'adset' => ['adset_id', 'adset_name', 'objective,optimization_goal'],
        'ad' => ['ad_id', 'ad_name', 'objective,optimization_goal'],
    ];
    $written = 0;
    foreach ($levels as $level => [$idField, $nameField, $goalFields]) {
        $url = $base . '/' . rawurlencode($accountId) . '/insights?level=' . $level . '&date_preset=maximum'
            . '&fields=' . $idField . ',' . $nameField . ',' . $goalFields . ',impressions,reach,spend&limit=500&access_token=' . urlencode($token);
        $guard = 0;
        while ($url !== '' && $guard < 10) {
            $resp = allstat_http_request('GET', $url, ['Accept' => 'application/json'], null, 60);
            allstat_meta_guard($pdo, $connectionId, $resp);
            if ($resp['status'] !== 200) { break; } // nepodporované pole / oprávnění → jen tahle úroveň chybí
            foreach ($resp['json']['data'] ?? [] as $row) {
                $entityId = trim((string) ($row[$idField] ?? ''));
                $name = mb_substr(trim((string) ($row[$nameField] ?? '')), 0, 120);
                if ($entityId === '' || $name === '') { continue; }
                $stmt->execute([
                    $connectionId, $level, mb_substr($entityId, 0, 40), $name,
                    mb_substr((string) ($row['objective'] ?? ''), 0, 40), mb_substr((string) ($row['optimization_goal'] ?? ''), 0, 40),
                    (int) round((float) ($row['impressions'] ?? 0)), (int) round((float) ($row['reach'] ?? 0)), round((float) ($row['spend'] ?? 0), 2),
                ]);
                $written++;
            }
            $url = allstat_meta_paging_next($resp, $base);
            $guard++;
        }
    }

    return $written;
}

/**
 * Convert a Meta time value to the app timezone, returning ['date'=>'Y-m-d','dt'=>'Y-m-d H:i:s']
 * (both '' on failure). Accepts ISO-8601 with offset (created_time / timestamp, default +0000) or a
 * Unix-epoch string (stories' creation_time). FIX: previously the code sliced the first 10 chars of the
 * raw UTC string, which filed a late-evening Prague post under the previous (UTC) day – an off-by-one
 * that both mis-dated posts and could shift them across the selected period boundary. Parsing the full
 * value WITH its offset and converting to Europe/Prague yields the correct local publish date + time.
 */
function allstat_meta_local_time(?string $raw, DateTimeZone $tz): array
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return ['date' => '', 'dt' => ''];
    }
    try {
        $d = (ctype_digit($raw) ? new DateTimeImmutable('@' . $raw) : new DateTimeImmutable($raw))->setTimezone($tz);

        return ['date' => $d->format('Y-m-d'), 'dt' => $d->format('Y-m-d H:i:s')];
    } catch (Throwable) {
        return ['date' => '', 'dt' => ''];
    }
}

/**
 * Dny Instagramu, ke kterým API vrátilo nulu a uložené číslo přitom přišlo k následujícímu dni: verze 1.5.4 až 1.7.3
 * ukládaly řady o den dřív. Číslo se neztrácí, jen se stěhuje na správný den, takže tady se nula zapsat smí.
 *
 * @param array<string, float> $days den => hodnota z API
 * @return list<string>
 */
function allstat_meta_ig_moved_days(PDO $pdo, int $connectionId, string $key, array $days): array
{
    $zeros = array_keys(array_filter($days, static fn (float $value): bool => $value === 0.0));
    if (!$zeros) { return []; }
    $rows = $pdo->prepare("SELECT metric_date, metric_value FROM provider_metrics_daily
        WHERE connection_id = ? AND metric_key = ? AND dimension = '' AND metric_value <> 0 AND metric_date BETWEEN ? AND ?");
    $rows->execute([$connectionId, $key, min($zeros), max($zeros)]);
    $stored = $rows->fetchAll(PDO::FETCH_KEY_PAIR);

    return array_values(array_filter($zeros, static function (string $date) use ($days, $stored): bool {
        $next = $days[(new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d')] ?? 0.0;

        return $next > 0 && isset($stored[$date]) && (float) $stored[$date] === $next;
    }));
}

/**
 * Jednou znovu stáhne dosah Instagramu uložený staršími verzemi o den dřív: od dne před $before po 24 dnech zpátky,
 * takže správné dny určí Meta, ne odhad. Kam se došlo, drží nastavení meta.ig_dates.<napojení> ('ok' = hotovo).
 * Končí u nejstaršího uloženého dne, nebo tam, kam už historie Mety nesahá; starší dny zůstanou, jak byly.
 * Prázdná odpověď a chyba nejsou konec historie: pokračuje se při další synchronizaci.
 */
function allstat_meta_ig_fix_dates(PDO $pdo, int $connectionId, callable $fetch, callable $write, string $before): void
{
    $setting = 'meta.ig_dates.' . $connectionId;
    $state = allstat_fetch_one($pdo, 'SELECT setting_value FROM allstat_settings WHERE setting_key = ?', [$setting])['setting_value'] ?? null;
    if ($state === 'ok') { return; }

    $save = static function (string $value) use ($pdo, $setting): void {
        $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([$setting, $value]);
    };
    $day = static fn (string $date, string $by): string => (new DateTimeImmutable($date))->modify($by)->format('Y-m-d');
    $oldest = allstat_fetch_one($pdo, "SELECT MIN(metric_date) AS d FROM provider_metrics_daily WHERE connection_id = ? AND metric_key = 'reach' AND dimension = '' AND metric_value <> 0", [$connectionId])['d'] ?? null;
    $to = $state ?? $day($before, '-1 day');
    $deadline = microtime(true) + 20;
    while ($oldest !== null && $to >= $oldest) {
        $from = max((string) $oldest, $day($to, '-23 days'));
        // O den víc na konci (číslo z posledního dne úseku patří k tomu následujícímu) a o tři dny víc na začátku, podle
        // kterých se pozná konec historie. Dohromady 28 dnů, tedy jedno volání.
        $start = $day($from, '-' . ALLSTAT_ZERO_FIX_DAYS . ' days');
        $resp = $fetch(['reach'], $start, $day($to, '+1 day'));
        if (($resp['status'] ?? 0) === 400 && (int) ($resp['json']['error']['code'] ?? 0) === 100) { break; } // tak staré dny už Meta nedává
        $points = $resp['json']['data'][0]['values'] ?? [];
        if (($resp['status'] ?? 0) !== 200 || !$points) { return; }
        $dated = array_column($points, 'value', 'end_time');
        $nonZero = array_map(static fn (string $time): string => substr($time, 0, 10), array_keys(array_filter($dated)));
        $first = $nonZero ? min($nonZero) : $day($to, '+2 days');
        // Tři a víc nulových dnů na začátku, ke kterým je uložené číslo = historie Mety končí tady. Starší dny už správně
        // určit nejde, zůstanou, jak byly. Jeden nebo dva dny umí Meta vynulovat i uprostřed historie, tam se pokračuje.
        // (Den těsně před prvním nenulovým se teprve posouvá.)
        $older = $first >= $day($start, '+' . ALLSTAT_ZERO_FIX_DAYS . ' days') && allstat_fetch_one($pdo, "SELECT 1 AS x FROM provider_metrics_daily WHERE connection_id = ? AND metric_key = 'reach'
            AND dimension = '' AND metric_value <> 0 AND metric_date >= ? AND metric_date < ? LIMIT 1", [$connectionId, $day($start, '-1 day'), $day($first, '-1 day')]);
        $keepFrom = $older ? max($first, $from) : $from;
        $resp['json']['data'][0]['values'] = array_values(array_filter($points, static fn (array $point): bool => substr((string) ($point['end_time'] ?? ''), 0, 10) >= $keepFrom));
        $write($resp['json']['data']);
        if ($older) { break; }
        $to = $day($from, '-1 day');
        $save($to);
        if (allstat_meta_usage_pct($resp) >= 75 || microtime(true) > $deadline) { return; }
    }
    $save('ok');
}

/**
 * Meta Graph API (Facebook Pages, Instagram Business, Meta Ads).
 * page/ig: GET {base}/{id}/insights?metric=...&period=day&since&until → data[].values[].{value,end_time}
 * ads:     GET {base}/{id}/insights?fields=...&time_increment=1&time_range → data[].{date_start,<field>}
 */
function allstat_engine_meta_graph(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $base = rtrim((string) ($connection['api_base_url'] ?: 'https://graph.facebook.com/v25.0'), '/');
    $object = $recipe['object'] ?? 'page';
    $id = trim((string) ($connection['property_id'] ?? ''));
    if ($id === '') {
        throw new RuntimeException('Meta: vyplň Property ID (Page ID / IG Business ID / act_…).');
    }
    $metrics = $recipe['metrics'] ?? [];
    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $written = 0;

    if ($object === 'ads') {
        // Měna reklamního účtu (pole currency, ISO 4217) pro Růst kanálů a Reklamu napříč platformami. Best-effort.
        try {
            $cresp = allstat_http_request('GET', $base . '/' . rawurlencode($id) . '?fields=currency&access_token=' . urlencode($token), ['Accept' => 'application/json'], null, 30);
            if ($cresp['status'] === 200) {
                allstat_ads_save_currency($pdo, 'meta_ads', $connectionId, (string) ($cresp['json']['currency'] ?? ''));
            }
        } catch (Throwable) { /* měna je bonus */ }
        $conversionTypes = $recipe['conversion_actions'] ?? [];
        $valueTypes = $recipe['value_actions'] ?? [];
        $wantActions = $conversionTypes || $valueTypes;
        $timeRange = rawurlencode(json_encode(['since' => $startDate, 'until' => $endDate]));

        // Optional attribution window from the connection's config_json, e.g.
        // {"attribution_windows":["7d_click","1d_view"]}. Omitted = Meta's own account default.
        $cfg = json_decode((string) ($connection['config_json'] ?? ''), true);
        $attrParam = (is_array($cfg) && !empty($cfg['attribution_windows']) && is_array($cfg['attribution_windows']))
            ? '&action_attribution_windows=' . rawurlencode(json_encode(array_values($cfg['attribution_windows'])))
            : '';

        // 1) Account-level daily headline metrics (+ conversions/value parsed from actions).
        $fields = array_keys($metrics);
        if ($wantActions) { $fields[] = 'actions'; $fields[] = 'action_values'; }
        $url = $base . '/' . rawurlencode($id) . '/insights?level=account&time_increment=1&fields=' . implode(',', $fields)
            . '&time_range=' . $timeRange . $attrParam . '&limit=500&access_token=' . urlencode($token);
        $accountRows = [];
        $resp = allstat_meta_insights_each($pdo, $connectionId, $base, $url, static function (array $row) use (&$accountRows): void { $accountRows[] = $row; });
        allstat_meta_guard($pdo, $connectionId, $resp);
        $accountImpressions = [];
        foreach ($accountRows as $row) {
            $date = (string) ($row['date_start'] ?? '');
            $accountImpressions[$date] = (float) ($row['impressions'] ?? 0);
            foreach ($metrics as $apiKey => $localKey) {
                if (isset($row[$apiKey]) && is_numeric($row[$apiKey])) {
                    if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $localKey, (float) $row[$apiKey])) { $written++; }
                }
            }
            if ($wantActions && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $parsed = allstat_meta_parse_actions($row, $conversionTypes, $valueTypes);
                allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, 'conversions', $parsed['conversions']);
                allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, 'conversion_value', $parsed['conversion_value']);
                // Awareness/traffic metrics (useful when there are no conversions): link clicks, landing-page
                // views, video views, post engagement.
                foreach (['link_click' => 'link_clicks', 'landing_page_view' => 'lp_views', 'video_view' => 'video_views', 'post_engagement' => 'post_engagement'] as $atype => $key) {
                    allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $key, $parsed['aware'][$atype]);
                }
                $written += 6;
            }
        }

        // 2) Per-campaign / ad-set / ad daily breakdowns. Each is best-effort (an unsupported field
        //    or missing permission just skips that level; the account-level headline data is kept).
        //    Stored dimensioned by name with a level prefix; every level keeps 3s video views
        //    (`<prefix>_video_views`) and the ad level also thruplays, so the dashboard can show the
        //    hook rate. Frequency over a whole campaign comes from allstat_meta_ads_sync_totals() below.
        $breakdown = function (string $level, string $nameField, string $prefix, bool $withVideo)
                use ($pdo, $connection, $base, $id, $timeRange, $attrParam, $token, $wantActions, $conversionTypes, $valueTypes, $connectionId, $accountImpressions): int {
            // POZOR na dva různé „prokliky": `clicks` jsou VŠECHNA kliknutí (i lajky, jméno stránky,
            // rozbalení textu), kdežto `inline_link_clicks` jsou kliknutí NA ODKAZ. Business Suite ukazuje
            // v hlavičce reklamy to druhé („Kliknutí na odkaz" a „Za kliknutí na odkaz"), takže bez něj
            // vycházela cena za proklik jinak než v Metě (ověřeno 17. 8. 2026: účet 0,54–0,67 Kč za klik
            // vs. 0,67–1,39 Kč za klik na odkaz podle reklamy).
            // `actions` se tahají vždy: kromě konverzí nesou i `video_view` = přehrání videa aspoň 3 s.
            // Dřív se hook rate počítal z `video_play_actions`, což je KAŽDÉ spuštění videa (i automatické
            // při scrollování), takže vycházel mnohonásobně vyšší (září 2026: 25 835 spuštění vs. 3 240
            // přehrání na 3 s). Starý klíč <prefix>_video3s se proto už nezapisuje a nikde nečte.
            $fields = [$nameField, 'spend', 'impressions', 'clicks', 'inline_link_clicks', 'reach', 'actions'];
            if ($wantActions) { $fields[] = 'action_values'; }
            if ($withVideo) { $fields[] = 'video_thruplay_watched_actions'; }
            $url = $base . '/' . rawurlencode($id) . '/insights?level=' . $level . '&time_increment=1&fields=' . implode(',', $fields)
                . '&time_range=' . $timeRange . $attrParam . '&limit=500&access_token=' . urlencode($token);
            $days = [];
            allstat_meta_insights_each($pdo, $connectionId, $base, $url, static function (array $row) use (&$days, $nameField, $prefix, $withVideo, $wantActions, $conversionTypes, $valueTypes): void {
                $date = (string) ($row['date_start'] ?? '');
                $name = trim((string) ($row[$nameField] ?? ''));
                if ($name === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return; }
                $values = [];
                // Kliknutí na odkaz se ukládají pod vlastní klíč (na účtové úrovni je to `link_clicks`,
                // tady s prefixem úrovně), ať jde spočítat cena za proklik na odkaz per reklama.
                foreach (['spend' => 'spend', 'impressions' => 'impressions', 'clicks' => 'clicks', 'reach' => 'reach', 'inline_link_clicks' => 'link_clicks'] as $field => $key) {
                    if (isset($row[$field]) && is_numeric($row[$field])) { $values[$key] = (float) $row[$field]; }
                }
                $p = allstat_meta_parse_actions($row, $conversionTypes, $valueTypes);
                if ($wantActions) {
                    $values['conversions'] = $p['conversions'];
                    $values['value'] = $p['conversion_value'];
                }
                $values['video_views'] = $p['aware']['video_view'];
                if ($withVideo) { $values['thruplays'] = allstat_meta_sum_action_field($row['video_thruplay_watched_actions'] ?? null); }
                foreach ($values as $key => $value) {
                    $days[$date][$name][$prefix . '_' . $key] = ($days[$date][$name][$prefix . '_' . $key] ?? 0.0) + $value;
                }
            });
            $keys = array_map(static fn (string $key): string => $prefix . '_' . $key, ['spend', 'impressions', 'clicks', 'reach', 'link_clicks', 'conversions', 'value', 'video_views', 'thruplays']);

            return allstat_ads_breakdown_store($pdo, $connection, $days, $keys, $prefix . '_impressions', $accountImpressions);
        };
        $missing = [];
        foreach ([['campaign', 'campaign_name', 'campaign', false], ['adset', 'adset_name', 'adset', false], ['ad', 'ad_name', 'ad', true]] as [$lvl, $nameField, $prefix, $withVideo]) {
            try { $written += $breakdown($lvl, $nameField, $prefix, $withVideo); } catch (Throwable) { $missing[] = $lvl; }
        }

        // 3) Demografie a umístění reklam: age / gender / region / publisher_platform (impressions per hodnota,
        //    denně → dimension). Best-effort: od 6. 8. 2026 mohou region/publisher_platform bez opt-inu v Ads
        //    Manageru vrátit chybu → daný breakdown se jen přeskočí, zbytek (a účtová data) zůstává.
        $demoBreakdown = function (string $bd, string $key)
                use ($pdo, $connection, $base, $id, $timeRange, $token, $connectionId, $accountImpressions): int {
            $url = $base . '/' . rawurlencode($id) . '/insights?level=account&time_increment=1&breakdowns=' . $bd
                . '&fields=impressions&time_range=' . $timeRange . '&limit=500&access_token=' . urlencode($token);
            $days = [];
            allstat_meta_insights_each($pdo, $connectionId, $base, $url, static function (array $row) use (&$days, $bd, $key): void {
                $date = (string) ($row['date_start'] ?? '');
                $dim = trim((string) ($row[$bd] ?? ''));
                $imp = (float) ($row['impressions'] ?? 0);
                if ($dim === '' || $imp <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return; }
                $days[$date][$dim][$key] = ($days[$date][$dim][$key] ?? 0.0) + $imp;
            });

            return allstat_ads_breakdown_store($pdo, $connection, $days, [$key], $key, $accountImpressions);
        };
        foreach ([['age', 'ads_age'], ['gender', 'ads_gender'], ['region', 'ads_region'], ['publisher_platform', 'ads_platform']] as [$bd, $key]) {
            try { $written += $demoBreakdown($bd, $key); } catch (Throwable) { /* breakdown best-effort */ }
        }

        // 4) Souhrny za celou dobu kampaní / sestav / reklam (skutečná frekvence + cíl kampaně). Jen u
        //    aktuálního okna (cron, ruční sync, poslední chunk backfillu), ne u každého historického měsíce:
        //    souhrn je pokaždé stejný „za celou dobu", 16 měsíčních chunků by ho jen 16× zbytečně stahovalo.
        if ($endDate >= (new DateTimeImmutable('today'))->modify('-2 days')->format('Y-m-d')) {
            try { $written += allstat_meta_ads_sync_totals($pdo, $base, $id, $token, $connectionId); } catch (Throwable) { /* souhrny jsou bonus */ }
        }

        return ['rows' => $written, 'summary' => sprintf('%d metrik (%s → %s)', $written, $startDate, $endDate)
            . ($missing ? '; nestažené úrovně, zůstávají dřívější čísla: ' . implode(', ', $missing) : '')];
    }

    // page / ig insights. Meta keeps retiring Page Insights metrics (page_impressions + page_fans
    // already gone 11/2025; more on 15. 6. 2026) and a single invalid metric 400s the WHOLE request.
    // So: try the batch, and on a 400 retry each metric alone, skipping (and reporting) the dead ones –
    // the sync stays green and self-heals as Meta's metric set shifts.
    $apiKeys = array_keys($metrics);
    $skipped = [];

    // Dead-metric mute cache (per connection). Meta keeps retiring Page/IG insights metrics and a single
    // invalid one 400s the WHOLE batch, which then triggers a per-metric retry storm on EVERY sync. We
    // remember rejected metrics for 30 days (in allstat_settings) and skip them, so the daily sync stops
    // re-probing dead metrics. They auto-revive after 30 days (one re-probe), so the set self-heals.
    $muteKey = 'meta.dead.' . $connectionId;
    $muteStmt = $pdo->prepare('SELECT setting_value FROM allstat_settings WHERE setting_key = ?');
    $muteStmt->execute([$muteKey]);
    $muteVal = $muteStmt->fetchColumn();
    $muted = $muteVal ? (json_decode((string) $muteVal, true) ?: []) : [];
    $today = date('Y-m-d');
    $saveMuted = function () use ($pdo, $muteKey, &$muted): void {
        $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([$muteKey, json_encode($muted)]);
    };
    $active = array_values(array_filter($apiKeys, static fn($m) => !isset($muted[$m]) || (string) $muted[$m] < $today));
    if (!$active) { $active = $apiKeys; } // never mute everything, force a re-probe

    // Ztlumit metriku smí jen běžná (čerstvá) synchronizace. Stahování historie se ptá na staré měsíce a Meta
    // některé metriky dává jen za posledních 30 dní (IG follower_count): odmítnutí starého okna neznamená
    // zrušenou metriku. Dřív ho tak AllStat bral a vypnul noví sledující i pro denní sync (9. a 29. 9. 2026).
    $recentWindow = $endDate >= (new DateTimeImmutable('today'))->modify('-3 days')->format('Y-m-d');
    // IG follower_count: jen posledních 30 dní. Do starého okna se vůbec neposílá (jinak 400 celé dávky), v čerstvém
    // okně se stáhne zvlášť za posledních 29 dní, takže se díry (výpadek cronu, dřívější ztlumení) samy dorovnají.
    $windowLimited = $object === 'ig' && in_array('follower_count', $active, true);
    if ($windowLimited) {
        $active = array_values(array_diff($active, ['follower_count']));
    }

    // until je výlučné: bod za den X má end_time X+1, takže until = konec + 1 den, jinak by poslední den okna
    // (u historie konec každé dávky) zůstal nepřepsaný. Instagram bere nejvýš 30 dní (v sekundách, pozor na
    // přechod času), proto se dotaz dělí na úseky po 28 dnech a řady se spojí.
    $fetch = static function (array $names, ?string $fromDate = null, ?string $toDate = null) use ($base, $id, $startDate, $endDate, $token, $object): array {
        $until = (new DateTimeImmutable($toDate ?? $endDate))->modify('+1 day');
        $step = $object === 'ig' ? 28 : 90;
        $merged = [];
        $last = ['status' => 200, 'json' => ['data' => []], 'body' => ''];
        for ($from = new DateTimeImmutable($fromDate ?? $startDate); $from < $until; $from = $to) {
            $to = min($until, $from->modify('+' . $step . ' days'));
            $url = $base . '/' . rawurlencode($id) . '/insights?metric=' . urlencode(implode(',', $names))
                . '&period=day&since=' . urlencode($from->format('Y-m-d')) . '&until=' . urlencode($to->format('Y-m-d'))
                . '&access_token=' . urlencode($token);
            $last = allstat_http_request('GET', $url, ['Accept' => 'application/json'], null, 60);
            if (($last['status'] ?? 0) !== 200) {
                return $last; // chyba úseku = chyba dotazu (stejně jako dřív u jednoho volání)
            }
            foreach ($last['json']['data'] ?? [] as $series) {
                $name = (string) ($series['name'] ?? '');
                if (!isset($merged[$name])) { $merged[$name] = $series; $merged[$name]['values'] = []; }
                array_push($merged[$name]['values'], ...($series['values'] ?? []));
            }
        }
        $last['json']['data'] = array_values($merged);

        return $last;
    };

    // Přesun čísla na následující den smí zapsat nulu jen při opravě posunutých dnů, potom už je každá nula podezřelá.
    $igShifted = $object === 'ig' && !allstat_fetch_one($pdo, "SELECT 1 AS x FROM allstat_settings WHERE setting_key = ? AND setting_value = 'ok'", ['meta.ig_dates.' . $connectionId]);
    $writeSeries = function (array $data) use (&$written, $pdo, $metrics, $stmt, $domainId, $sourceId, $connectionId, $object, $today, $igShifted): void {
        foreach ($data as $series) {
            $apiKey = (string) ($series['name'] ?? '');
            $localKey = $metrics[$apiKey] ?? null;
            if (!$localKey) { continue; }
            $days = [];
            foreach ($series['values'] ?? [] as $point) {
                // Facebook: end_time je půlnoc PT NA KONCI dne, hodnota patří dni předtím (since=1. 10. vrátí první bod
                // s end_time 2. 10. 07:00). Business Suite ji ukazuje k 1. 10.; ověřeno živě 3. 11. 2026.
                // Instagram: Business Suite ukazuje hodnotu přímo k datu end_time (ověřeno po dnech 21. 12. 2026,
                // dosah 78 ze 78 dnů a noví sledující 39 z 39). Verze 1.5.4 až 1.7.3 ho ukládaly o den dřív.
                $endTime = substr((string) ($point['end_time'] ?? ''), 0, 10);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endTime)) { continue; }
                $date = $object === 'ig' ? $endTime : (new DateTimeImmutable($endTime))->modify('-1 day')->format('Y-m-d');
                $value = $point['value'] ?? null;
                // A few metrics return a per-breakdown object instead of a scalar – sum its numeric parts.
                if (is_array($value)) { $value = array_sum(array_filter($value, 'is_numeric')); }
                if (is_numeric($value) && $date <= $today) { $days[$date] = (float) $value; }
            }
            $moved = $igShifted ? allstat_meta_ig_moved_days($pdo, $connectionId, $localKey, $days) : [];
            foreach ($days as $date => $value) {
                if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $localKey, $value)) { $written++; }
            }
            if ($moved) {
                $pdo->prepare("UPDATE provider_metrics_daily SET metric_value = 0 WHERE domain_id = ? AND connection_id = ? AND metric_key = ? AND dimension = ''
                    AND metric_date IN (" . implode(',', array_fill(0, count($moved), '?')) . ')')->execute([$domainId, $connectionId, $localKey, ...$moved]);
            }
        }
    };

    $resp = $active ? $fetch($active) : ['status' => 200, 'json' => ['data' => []], 'body' => ''];
    allstat_meta_guard($pdo, $connectionId, $resp);
    if ($resp['status'] === 200) {
        $writeSeries($resp['json']['data'] ?? []);
    } elseif ($resp['status'] === 400) {
        foreach ($active as $name) {
            $one = $fetch([$name]);
            if ($one['status'] === 200) {
                $writeSeries($one['json']['data'] ?? []);
            } else {
                $skipped[] = $name;
                if ($recentWindow) {
                    $muted[$name] = date('Y-m-d', strtotime('+30 days')); // mute this dead metric for 30 days
                }
            }
        }
        if ($skipped && $recentWindow) { $saveMuted(); }
        if (count($skipped) === count($active)) {
            // Every metric failed – a real error (bad Page ID / permissions), not just one dead metric.
            throw new RuntimeException('Meta Graph API HTTP 400 (žádná metrika neprošla): ' . substr($resp['body'], 0, 150));
        }
    } else {
        throw new RuntimeException('Meta Graph API HTTP ' . $resp['status'] . ': ' . substr($resp['body'], 0, 180));
    }

    // IG follower_count zvlášť: v čerstvém okně za posledních 29 dní (dorovná díry), ve starém okně vůbec.
    if ($windowLimited && $recentWindow) {
        $fcFetch = static fn (string $since, string $until): array => allstat_http_request('GET', $base . '/' . rawurlencode($id) . '/insights?metric=follower_count&period=day&since=' . urlencode($since)
            . '&until=' . urlencode($until) . '&access_token=' . urlencode($token), ['Accept' => 'application/json'], null, 60);
        $fc = $fcFetch((new DateTimeImmutable('today'))->modify('-28 days')->format('Y-m-d'), (new DateTimeImmutable('today'))->format('Y-m-d'));
        if ($fc['status'] === 400) {
            $fc = $fcFetch($startDate, $endDate); // delší rozsah Meta nevzala → aspoň běžné okno synchronizace
        }
        if ($fc['status'] === 200) {
            $writeSeries($fc['json']['data'] ?? []);
        } else {
            $skipped[] = 'follower_count';
            if ($fc['status'] === 400) {
                $muted['follower_count'] = date('Y-m-d', strtotime('+30 days'));
                $saveMuted();
            }
        }
    }

    // Dosah Instagramu uložený staršími verzemi o den dřív se jednou stáhne znovu se správnými dny.
    if ($object === 'ig' && $recentWindow && in_array('reach', $active, true)) {
        allstat_meta_ig_fix_dates($pdo, $connectionId, $fetch, $writeSeries, $startDate);
    }

    // Celkový počet sledujících: insights vrací jen denní PŘÍRŮSTKY (page_daily_follows /
    // follower_count), absolutní stav je object field na Page / IG Useru. Ukládá se k dnešku jako
    // followers_total (FB navíc fan_count → fans_total, skrytý), takže denními syncy postupně
    // vznikne řada vývoje; zpětnou historii Graph API nedává. Best-effort, nesmí shodit sync.
    if ($object === 'page' || $object === 'ig') {
        try {
            $snapFields = $object === 'page' ? 'followers_count,fan_count' : 'followers_count';
            $snapResp = allstat_http_request('GET', $base . '/' . rawurlencode($id) . '?fields=' . $snapFields
                . '&access_token=' . urlencode($token), ['Accept' => 'application/json'], null, 30);
            if ($snapResp['status'] === 200) {
                $snapDate = date('Y-m-d');
                if (is_numeric($snapResp['json']['followers_count'] ?? null)) {
                    if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $snapDate, 'followers_total', (float) $snapResp['json']['followers_count'])) { $written++; }
                }
                if ($object === 'page' && is_numeric($snapResp['json']['fan_count'] ?? null)) {
                    if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $snapDate, 'fans_total', (float) $snapResp['json']['fan_count'])) { $written++; }
                }
            }
        } catch (Throwable) { /* snapshot je bonus */ }
    }

    // IG: demografie sledujících (věk/pohlaví/země/město) + okruh (dosah/zobrazení podle sledující/nesledující).
    // Ověřeno sondou 2026-07-14: breakdown existuje JEN na metric_type=total_value (time_series ho nepodporuje).
    // Vše best-effort a izolované – chybějící read_insights / práh 100 sledujících jen přeskočí danou část.
    if ($object === 'ig') {
        $today = date('Y-m-d');
        // Demografie = lifetime snímek → uloží se na dnešní datum, view čte poslední den.
        foreach (['age' => 'dem_age', 'gender' => 'dem_gender', 'country' => 'dem_country', 'city' => 'dem_city'] as $bd => $key) {
            try {
                $u = $base . '/' . rawurlencode($id) . '/insights?metric=follower_demographics&period=lifetime'
                    . '&metric_type=total_value&timeframe=this_month&breakdown=' . $bd . '&access_token=' . urlencode($token);
                $r = allstat_http_request('GET', $u, ['Accept' => 'application/json'], null, 30);
                foreach ($r['json']['data'][0]['total_value']['breakdowns'][0]['results'] ?? [] as $res) {
                    $dim = trim((string) ($res['dimension_values'][0] ?? ''));
                    if ($dim !== '' && is_numeric($res['value'] ?? null)
                        && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $today, $key, (float) $res['value'], $dim)) {
                        $written++;
                    }
                }
            } catch (Throwable) { /* demografie best-effort (práh 100 sledujících / oprávnění) */ }
        }
        // Okruh = dosah/zobrazení podle follow_type, per den (total_value agreguje přes okno, takže voláme
        // 1denní okna). JEN posledních ~45 dní OD DNEŠKA (recent audience) protnuto s oknem syncu – starý
        // backfill okruh přeskočí (0 volání), ať se API nevytíží; incremental / recentní chunk ho stáhne.
        try {
            $today = new DateTimeImmutable('today');
            $last = new DateTimeImmutable($endDate);
            if ($last > $today) { $last = $today; }
            $floor = $today->modify('-44 days');
            $lo = new DateTimeImmutable($startDate);
            $from = $lo > $floor ? $lo : $floor;
            // follows_and_unfollows: rozpad FOLLOWER = nová sledování, NON_FOLLOWER = zrušená sledování (Business Suite
            // „Sledování“ a „Zrušení sledování“). Interakce podle sledujících / nesledujících ukazuje jen Business Suite,
            // API rozpad follow_type u total_interactions nedává (ověřeno živě 3. 11. 2026), proto se nežádá.
            $okruhMetrics = ($from <= $last) ? ['reach' => 'reach_follow', 'views' => 'views_follow',
                'follows_and_unfollows' => 'follows_follow'] : [];
            foreach ($okruhMetrics as $metric => $key) {
                // Rozpad, který Meta odmítne (HTTP 400), se ztlumí na 30 dní stejně jako mrtvé metriky výš, ať se
                // nezkouší den po dni při každém běhu.
                $muteName = 'okruh.' . $metric;
                if (isset($muted[$muteName]) && (string) $muted[$muteName] >= $today->format('Y-m-d')) {
                    continue;
                }
                for ($day = $from; $day <= $last; $day = $day->modify('+1 day')) {
                    $u = $base . '/' . rawurlencode($id) . '/insights?metric=' . $metric . '&period=day&metric_type=total_value'
                        . '&breakdown=follow_type&since=' . $day->getTimestamp() . '&until=' . $day->modify('+1 day')->getTimestamp()
                        . '&access_token=' . urlencode($token);
                    $r = allstat_http_request('GET', $u, ['Accept' => 'application/json'], null, 25);
                    if (($r['status'] ?? 0) === 400) {
                        // Ztlumit jen neplatnou metriku/rozpad (#100) v čerstvém okně. Limit API (#4, #17, #32) chodí
                        // taky jako 400 a staré okno může Meta odmítnout jen kvůli stáří; tam stačí skončit a zkusit příště.
                        if ($recentWindow && (int) ($r['json']['error']['code'] ?? 0) === 100) {
                            $muted[$muteName] = date('Y-m-d', strtotime('+30 days'));
                            $saveMuted();
                        }
                        $skipped[] = $metric . ' (follow_type)';
                        break;
                    }
                    $daySum = 0.0;
                    foreach ($r['json']['data'][0]['total_value']['breakdowns'][0]['results'] ?? [] as $res) {
                        $dim = trim((string) ($res['dimension_values'][0] ?? ''));
                        if ($dim !== '' && is_numeric($res['value'] ?? null)) {
                            $daySum += (float) $res['value'];
                            allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $day->format('Y-m-d'), $key, (float) $res['value'], $dim);
                            $written++;
                            // Zrušená sledování jako běžná denní metrika (sčítá se jako u Facebooku a YouTube).
                            if ($key === 'follows_follow' && strtoupper($dim) === 'NON_FOLLOWER') {
                                allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $day->format('Y-m-d'), 'unfollows', (float) $res['value']);
                            }
                        }
                    }
                    // Zobrazení účtu za den jako běžná denní metrika (horní karta „Zobrazení“ s grafem): views se
                    // sčítat smí, každé zobrazení je samostatná událost.
                    if ($key === 'views_follow' && $daySum > 0) {
                        $dayViews = $r['json']['data'][0]['total_value']['value'] ?? $daySum;
                        allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $day->format('Y-m-d'), 'views', (float) (is_numeric($dayViews) ? $dayViews : $daySum));
                    }
                }
            }
        } catch (Throwable) { /* okruh best-effort */ }

        // Interakce za den (lajky, komentáře, uložení, sdílení na příspěvcích, reels i stories) pro horní kartu
        // „Interakce“. Jen total_value za 1denní okna, stejně jako okruh. Napoprvé (napojení ještě nemá žádný den)
        // se dorovná rovnou posledních 45 dní, dál jen okno synchronizace.
        try {
            $today = new DateTimeImmutable('today');
            $last = new DateTimeImmutable($endDate);
            if ($last > $today) { $last = $today; }
            $floor = $today->modify('-44 days');
            $hasAny = $pdo->prepare("SELECT 1 FROM provider_metrics_daily WHERE connection_id = ? AND metric_key = 'interactions' LIMIT 1");
            $hasAny->execute([$connectionId]);
            $lo = $hasAny->fetchColumn() ? new DateTimeImmutable($startDate) : $floor;
            for ($day = $lo > $floor ? $lo : $floor; $day <= $last; $day = $day->modify('+1 day')) {
                $r = allstat_http_request('GET', $base . '/' . rawurlencode($id) . '/insights?metric=total_interactions&period=day&metric_type=total_value'
                    . '&since=' . $day->getTimestamp() . '&until=' . $day->modify('+1 day')->getTimestamp() . '&access_token=' . urlencode($token),
                    ['Accept' => 'application/json'], null, 25);
                if (($r['status'] ?? 0) !== 200) {
                    break; // limit, oprávnění nebo zrušená metrika: zbytek příště
                }
                $v = $r['json']['data'][0]['total_value']['value'] ?? null;
                if (is_numeric($v) && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $day->format('Y-m-d'), 'interactions', (float) $v)) {
                    $written++;
                }
            }
        } catch (Throwable) { /* best-effort */ }

        // Demografie lidí, kteří s obsahem reagovali (ne jen sledujících). Lifetime snímek za tento měsíc jako
        // u sledujících; Meta ho dává až od 100 zapojených účtů, jinak se jen přeskočí.
        foreach (['age' => 'eng_dem_age', 'gender' => 'eng_dem_gender', 'country' => 'eng_dem_country', 'city' => 'eng_dem_city'] as $bd => $key) {
            try {
                $u = $base . '/' . rawurlencode($id) . '/insights?metric=engaged_audience_demographics&period=lifetime'
                    . '&metric_type=total_value&timeframe=this_month&breakdown=' . $bd . '&access_token=' . urlencode($token);
                $r = allstat_http_request('GET', $u, ['Accept' => 'application/json'], null, 30);
                foreach ($r['json']['data'][0]['total_value']['breakdowns'][0]['results'] ?? [] as $res) {
                    $dim = trim((string) ($res['dimension_values'][0] ?? ''));
                    if ($dim !== '' && is_numeric($res['value'] ?? null)
                        && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, date('Y-m-d'), $key, (float) $res['value'], $dim)) {
                        $written++;
                    }
                }
            } catch (Throwable) { /* best-effort */ }
        }
    }

    // Různí lidé za období (Business Suite „Diváci“ / „Dosah“). Denní dosah se sčítat nedá, stejný člověk by se
    // počítal každý den znovu, proto se ptáme na celé okno najednou. Dvě okna:
    // - posledních 28 dní do včerejška, stejně jako výchozí pohled Business Suite → `reach_28d_unique`, dimenze =
    //   poslední den okna (Y-m-d), uloženo k tomu dni; čísla jdou porovnat se Suite 1:1,
    // - kalendářní měsíc pro měsíční reporty → `reach_month_unique`, dimenze „YYYY-MM“ k prvnímu dni měsíce,
    //   `reach_month_unique_days` = kolik dní číslo pokrývá. Instagram bere okno nejvýš 30 dní (u 31denních
    //   měsíců tedy 1.–30.), FB total_over_range až 93 dní. Běžný měsíc pokrývá dny do včerejška.
    // Dimenze zajistí, že tyto řádky obecné součty metrik (dimension = '') nesečtou. Běžný sync: 28 dní, běžný
    // a minulý měsíc. Stažení historie: každý celý měsíc dávky (1 dotaz na měsíc), aby Přehled a Růst kanálů
    // mohly ukázat různé lidi za měsíc jako Business Suite místo součtu denních dosahů.
    $uniqMonths = [];
    if ($recentWindow) {
        $uniqMonths = [date('Y-m'), date('Y-m', strtotime('first day of last month'))];
    }
    for ($m = new DateTimeImmutable(substr($startDate, 0, 7) . '-01'); $m->format('Y-m-d') <= $endDate; $m = $m->modify('first day of next month')) {
        // Dávky historie nejdou po kalendářních měsících (2. 7. – 1. 8.), proto se měsíc stáhne v dávce, kde leží
        // jeho poslední den (dotaz je vždy na celý měsíc). Uzavřené měsíce, ne starší než 2 roky (víc Meta nedrží).
        $mLast = $m->modify('last day of this month')->format('Y-m-d');
        if ($mLast >= $startDate && $mLast <= $endDate && $mLast < date('Y-m-d') && $m >= new DateTimeImmutable('first day of -23 months midnight')) {
            $uniqMonths[] = $m->format('Y-m');
        }
    }
    if (($object === 'page' || $object === 'ig') && $uniqMonths) {
        $todayDt = new DateTimeImmutable('today');
        $uniqWindows = $recentWindow ? [[$todayDt->modify('-28 days'), $todayDt, 'reach_28d_unique', $todayDt->modify('-1 day')->format('Y-m-d'), $todayDt->modify('-1 day')]] : [];
        foreach (array_unique($uniqMonths) as $ym) {
            $mStart = new DateTimeImmutable($ym . '-01');
            $mEnd = $mStart->modify('first day of next month');
            if ($mEnd > $todayDt) { $mEnd = $todayDt; }
            // Limit Instagramu je 30 × 24 h v sekundách: měsíc s přechodem na zimní čas (říjen) má od půlnoci do
            // půlnoci o hodinu víc, proto se konec počítá od začátku v sekundách, ne v kalendářních dnech.
            if ($object === 'ig' && $mEnd->getTimestamp() - $mStart->getTimestamp() > 30 * 86400) { $mEnd = $mStart->setTimestamp($mStart->getTimestamp() + 30 * 86400); }
            $uniqWindows[] = [$mStart, $mEnd, 'reach_month_unique', $ym, $mStart];
        }
        foreach ($uniqWindows as [$wStart, $wEnd, $wKey, $wDim, $wDate]) {
            if ($wEnd <= $wStart) { continue; }
            try {
                $u = $object === 'ig'
                    ? $base . '/' . rawurlencode($id) . '/insights?metric=reach&period=day&metric_type=total_value'
                        . '&since=' . $wStart->getTimestamp() . '&until=' . $wEnd->getTimestamp() . '&access_token=' . urlencode($token)
                    : $base . '/' . rawurlencode($id) . '/insights?metric=page_total_media_view_unique&period=total_over_range'
                        . '&since=' . $wStart->format('Y-m-d') . '&until=' . $wEnd->format('Y-m-d') . '&access_token=' . urlencode($token);
                $r = allstat_http_request('GET', $u, ['Accept' => 'application/json'], null, 30);
                $series = $r['json']['data'][0] ?? [];
                $val = $series['total_value']['value'] ?? ($series['values'][0]['value'] ?? null);
                if (($r['status'] ?? 0) === 200 && is_numeric($val)
                    && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $wDate->format('Y-m-d'), $wKey, (float) $val, $wDim)) {
                    if ($wKey === 'reach_month_unique') {
                        allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $wDate->format('Y-m-d'), 'reach_month_unique_days', (float) round(($wEnd->getTimestamp() - $wStart->getTimestamp()) / 86400), $wDim);
                    }
                    $written++;
                }
            } catch (Throwable) { /* best-effort */ }

            // Instagram za stejných 28 dní všechno, co ukazuje přehled Business Suite (ověřeno sondou 3. 11. 2026):
            // zobrazení, interakce a zapojené účty celkem, dosah a zobrazení podle sledujících / nesledujících,
            // nová a zrušená sledování a interakce podle typu obsahu. Klíče `w28_*` s dimenzí = poslední den okna.
            if ($object === 'ig' && $wKey === 'reach_28d_unique') {
                $w28 = static function (string $q) use ($base, $id, $token, $wStart, $wEnd): array {
                    $r = allstat_http_request('GET', $base . '/' . rawurlencode($id) . '/insights?' . $q . '&period=day&metric_type=total_value&since='
                        . $wStart->getTimestamp() . '&until=' . $wEnd->getTimestamp() . '&access_token=' . urlencode($token), ['Accept' => 'application/json'], null, 30);
                    return ($r['status'] ?? 0) === 200 ? ($r['json']['data'] ?? []) : [];
                };
                $put28 = function (string $key, $value) use ($stmt, $domainId, $sourceId, $connectionId, $wDate, $wDim, &$written): void {
                    if (is_numeric($value) && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $wDate->format('Y-m-d'), $key, (float) $value, $wDim)) {
                        $written++;
                    }
                };
                try {
                    foreach ($w28('metric=views,total_interactions,accounts_engaged') as $d) {
                        $put28('w28_' . (string) ($d['name'] ?? ''), $d['total_value']['value'] ?? null);
                    }
                    $parts = [
                        'metric=reach&breakdown=follow_type' => ['FOLLOWER' => 'w28_reach_follower', 'NON_FOLLOWER' => 'w28_reach_nonfollower'],
                        'metric=views&breakdown=follow_type' => ['FOLLOWER' => 'w28_views_follower', 'NON_FOLLOWER' => 'w28_views_nonfollower'],
                        'metric=follows_and_unfollows&breakdown=follow_type' => ['FOLLOWER' => 'w28_follows', 'NON_FOLLOWER' => 'w28_unfollows'],
                        'metric=total_interactions&breakdown=media_product_type' => null, // POST / REEL / STORY / AD …
                    ];
                    foreach ($parts as $q => $map) {
                        foreach ($w28($q)[0]['total_value']['breakdowns'][0]['results'] ?? [] as $res) {
                            $dim = strtoupper(trim((string) ($res['dimension_values'][0] ?? '')));
                            $key = $map === null ? 'w28_inter_' . strtolower(preg_replace('/[^A-Z_]/', '', $dim)) : ($map[$dim] ?? null);
                            if ($key !== null && $dim !== '') { $put28($key, $res['value'] ?? null); }
                        }
                    }
                } catch (Throwable) { /* best-effort */ }
            }
        }
    }

    // Per-post engagement (FB posts + Reels + Stories / IG media) → social_posts, for the "Top
    // příspěvky" view + post counts. CRITICAL: we request the post LIST with LIGHT fields and NO
    // inline reactions.summary / comments.summary – Facebook silently DROPS a post from a list query
    // when it can't compute that summary (e.g. some ZoomSphere / third-party-published posts;
    // verified live: the same window returned 4 posts without summary but only 3 with it). Engagement,
    // reach/impressions/clicks, reaction breakdown and post metadata (status_type / object_id) are all
    // fetched separately via batched object lookups (Batch API), which do NOT drop posts – and each as its OWN
    // call so a missing read_insights permission only zeroes the insights, never the base engagement.
    // We also page in small sub-windows (FB's since/until is flaky on wide windows). Best-effort.
    $postsWritten = 0;
    $network = $object === 'ig' ? 'instagram' : 'facebook';
    $tz = new DateTimeZone((string) ($config['app']['timezone'] ?? 'Europe/Prague'));
    // Rozpad reakcí drží s celkem: když celkem z API nepřišlo a zůstává uložené, zůstává i rozpad.
    $keepTypes = implode(', ', array_map(static fn (string $c): string => "$c = IF(VALUES(reactions) = 0, $c, VALUES($c))",
        ['r_like', 'r_love', 'r_haha', 'r_wow', 'r_sad', 'r_angry']));
    $postStmt = $pdo->prepare("
        INSERT INTO social_posts
            (domain_id, connection_id, metric_date, published_at, network, post_type, post_format, post_id, message, permalink,
             reactions, r_like, r_love, r_haha, r_wow, r_sad, r_angry, reactions_viral, comments, comments_viral, shares, saved, total_interactions, story_replies, story_navigation, impressions, post_clicks, link_clicks, clicks_json, reach, fan_reach, video_views, watch_time_sec, plays, engagement, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?,  ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE metric_date = VALUES(metric_date), published_at = VALUES(published_at),
            post_type = IF(post_type = 'reel' AND VALUES(post_type) = 'post', 'reel', VALUES(post_type)),
            post_format = CASE WHEN VALUES(post_format) IN ('', 'status') AND post_format NOT IN ('', 'status') THEN post_format
                               WHEN post_format = 'reel' AND VALUES(post_format) = 'video' THEN 'reel'
                               ELSE VALUES(post_format) END,
            message = VALUES(message), permalink = VALUES(permalink), $keepTypes, reactions = " . allstat_post_keep_sql('reactions') . ",
            reactions_viral = GREATEST(reactions_viral, VALUES(reactions_viral)), comments_viral = GREATEST(comments_viral, VALUES(comments_viral)),
            link_clicks = GREATEST(link_clicks, VALUES(link_clicks)), clicks_json = IF(VALUES(clicks_json) = '', clicks_json, VALUES(clicks_json)), fan_reach = GREATEST(fan_reach, VALUES(fan_reach)),
            comments = " . allstat_post_keep_sql('comments') . ", shares = GREATEST(shares, VALUES(shares)),
            saved = GREATEST(saved, VALUES(saved)), total_interactions = GREATEST(total_interactions, VALUES(total_interactions)),
            story_replies = GREATEST(story_replies, VALUES(story_replies)), story_navigation = GREATEST(story_navigation, VALUES(story_navigation)),
            impressions = GREATEST(impressions, VALUES(impressions)), post_clicks = GREATEST(post_clicks, VALUES(post_clicks)),
            reach = GREATEST(reach, VALUES(reach)), video_views = " . allstat_post_keep_sql('video_views') . ",
            watch_time_sec = GREATEST(watch_time_sec, VALUES(watch_time_sec)), plays = GREATEST(plays, VALUES(plays)),
            engagement = " . allstat_post_keep_sql('reactions') . ' + ' . allstat_post_keep_sql('comments') . " + GREATEST(shares, VALUES(shares)), updated_at = NOW()
    ");
    // Hodnoty, které doplňuje ruční import CSV z Business Suite (admin/social-import.php), se tu drží přes
    // GREATEST: čísla za celou dobu příspěvku jen rostou a 0 nebo nižší číslo z API nesmí smazat, co přišlo
    // z CSV (dosah, zobrazení, kliknutí, cizí reakce a komentáře, sdílení, uložení, doba sledování). Dřív
    // synchronizace (i „Stáhnout historii") dosah a zobrazení přepsala a CSV se muselo nahrát znovu (29. 9. 2026).
    // Typ a formát: obecný údaj z API ('status' nebo prázdný) nepřepíše přesnější z CSV a reel nezmění zpět
    // na video/příspěvek; konkrétní formát z API má přednost (API rozlišuje reels a videa, export ne).
    // Engagement se skládá ze stejných výrazů jako SET, ne z VALUES(engagement), a nezávisí na pořadí
    // vyhodnocení přiřazení (MariaDB SIMULTANEOUS_ASSIGNMENT); post_type a post_format čtou jen svou starou hodnotu.
    // One assoc-array store so callers pass only what an edge actually has (everything else defaults to 0).
    $store = function (array $row) use (&$postsWritten, $postStmt, $domainId, $connectionId, $network): void {
        $pid = (string) ($row['post_id'] ?? '');
        $date = (string) ($row['metric_date'] ?? '');
        if ($pid === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return; }
        $rea = (int) ($row['reactions'] ?? 0); $com = (int) ($row['comments'] ?? 0); $sha = (int) ($row['shares'] ?? 0);
        $pub = ((string) ($row['published_at'] ?? '')) !== '' ? (string) $row['published_at'] : null;
        $postStmt->execute([
            $domainId, $connectionId, $date, $pub, $network, (string) ($row['post_type'] ?? 'post'), (string) ($row['post_format'] ?? ''),
            mb_substr($pid, 0, 150), mb_substr((string) ($row['message'] ?? ''), 0, 500), mb_substr((string) ($row['permalink'] ?? ''), 0, 400),
            $rea, (int) ($row['r_like'] ?? 0), (int) ($row['r_love'] ?? 0), (int) ($row['r_haha'] ?? 0), (int) ($row['r_wow'] ?? 0), (int) ($row['r_sad'] ?? 0), (int) ($row['r_angry'] ?? 0),
            (int) ($row['reactions_viral'] ?? 0),
            $com, (int) ($row['comments_viral'] ?? 0), $sha, (int) ($row['saved'] ?? 0), (int) ($row['total_interactions'] ?? 0), (int) ($row['story_replies'] ?? 0), (int) ($row['story_navigation'] ?? 0), (int) ($row['impressions'] ?? 0), (int) ($row['post_clicks'] ?? 0),
            (int) ($row['link_clicks'] ?? 0), mb_substr((string) ($row['clicks_json'] ?? ''), 0, 255), (int) ($row['reach'] ?? 0), (int) ($row['fan_reach'] ?? 0), (int) ($row['video_views'] ?? 0),
            (int) ($row['watch_time_sec'] ?? 0), (int) ($row['plays'] ?? 0), $rea + $com + $sha,
        ]);
        $postsWritten++;
    };
    // Small overlapping sub-windows (~7 days, since = subStart-2) – FB's since/until is flaky on wide
    // windows; small windows reliably return in-range posts. Covers incremental + month backfills.
    $windows = [];
    try {
        $cur = new DateTimeImmutable($startDate);
        $endDt = new DateTimeImmutable($endDate);
        while ($cur <= $endDt) {
            $subEnd = $cur->modify('+6 days');
            if ($subEnd > $endDt) { $subEnd = $endDt; }
            $windows[] = [$cur->modify('-2 days')->format('Y-m-d'), $subEnd->format('Y-m-d')];
            $cur = $subEnd->modify('+1 day');
        }
    } catch (Throwable) {
        $windows = [[$startDate, $endDate]];
    }
    // Local (Europe/Prague) publish date+time per row – fixes the UTC-slice off-by-one (see allstat_meta_local_time).
    $timePost = static fn (array $r): array => allstat_meta_local_time((string) ($r['created_time'] ?? $r['timestamp'] ?? ''), $tz);
    $timeStory = static fn (array $r): array => allstat_meta_local_time((string) ($r['creation_time'] ?? ''), $tz);

    // Collect an edge's posts across the sub-windows with LIGHT fields → keyed by post_id (dedup),
    // each value = ['day' => Y-m-d, 'dt' => Y-m-d H:i:s, 'p' => raw row]. No summary fields here (they drop posts).
    // Chyby seznamů příspěvků (edge => stručný popis): dřív se tiše skončilo a v poznámce bylo jen „0 příspěvků".
    $listErrors = [];
    $collect = function (string $edge, string $listFields, callable $timeFn)
            use ($base, $id, $windows, $startDate, $endDate, $token, &$listErrors): array {
        $rows = [];
        foreach ($windows as [$ws, $we]) {
            // `until` musí být AŽ ZA posledním dnem okna: Facebook bere holé datum jako půlnoc, takže
            // příspěvek publikovaný v poslední den okna třeba v 10:09 se do výsledku nevejde. U vnitřních
            // sub-oken to zachraňoval dvoudenní překryv `since`, ale poslední sub-okno dávky už nic
            // nenásleduje – proto měly příspěvky z posledního dne měsíční dávky backfillu samé nuly
            // (ověřeno 17. 8. 2026: 15. 2., 15. 3., 15. 4., 15. 5. a 15. 8.). Rozsah se stejně ještě
            // filtruje níž podle $startDate/$endDate, takže širší `until` nic navíc nepropustí.
            $until = $we;
            try { $until = (new DateTimeImmutable($we))->modify('+1 day')->format('Y-m-d'); } catch (Throwable) { /* ponech */ }
            $url = $base . '/' . rawurlencode($id) . '/' . $edge . '?fields=' . rawurlencode($listFields)
                . '&since=' . urlencode($ws) . '&until=' . urlencode($until) . '&limit=50&access_token=' . urlencode($token);
            $guard = 0;
            while ($url !== '' && $guard < 20) {
                $resp = allstat_http_request('GET', $url, ['Accept' => 'application/json'], null, 60);
                if ($resp['status'] === 0 || $resp['status'] >= 500) {
                    // Výpadek spojení nebo chyba serveru Mety: jednou zopakovat.
                    usleep(1500000);
                    $resp = allstat_http_request('GET', $url, ['Accept' => 'application/json'], null, 60);
                }
                if ($resp['status'] !== 200) {
                    $err = $resp['json']['error'] ?? [];
                    $listErrors[$edge] = 'HTTP ' . $resp['status'] . (isset($err['code']) ? ' #' . $err['code'] : '')
                        . (isset($err['message']) ? ' ' . mb_substr((string) $err['message'], 0, 70) : '');
                    break;
                }
                $data = $resp['json']['data'] ?? [];
                if (!$data) { break; }
                foreach ($data as $p) {
                    $pid = (string) ($p['id'] ?? '');
                    $t = $timeFn($p);
                    $day = $t['date'];
                    if ($pid === '' || $day === '' || $day < $startDate || $day > $endDate) { continue; }
                    $rows[$pid] = ['day' => $day, 'dt' => $t['dt'], 'p' => $p];
                }
                $url = allstat_meta_paging_next($resp, $base);
                $guard++;
            }
        }
        return $rows;
    };
    // Batch a field set by ids (Batch API, chunks of 50, see allstat_meta_batch_get). A direct object lookup,
    // so it does NOT drop posts the way a list+summary query does. Returns id => row. Best-effort: an object
    // that errors (e.g. read_insights not granted) just yields no entry – callers default to 0.
    $batchById = static fn (array $ids, string $fields): array => allstat_meta_batch_get($base, $token, $ids, $fields);
    // Parse a post-insights object into our fields. The batched fields=insights.metric(...){name,values}
    // form returns entries WITH `name` (we also fall back to the `id` path); reactions arrive as ONE
    // post_reactions_by_type_total metric whose value is a {like,love,haha,wow,sorry,anger} object.
    // VERIFIED LIVE on a production account: reactions.summary 403s, but these insight metrics all return 200.
    $insOf = static function (array $obj): array {
        $out = ['reach' => 0, 'impressions' => 0, 'post_clicks' => 0, 'video_views' => 0, 'watch_time' => 0, 'reactions_total' => 0, 'comments' => 0,
                'saved' => 0, 'total_interactions' => 0, 'shares' => 0, 'replies' => 0, 'navigation' => 0, 'link_clicks' => 0, 'clicks_by_type' => [], 'fan_reach' => 0,
                'r_like' => 0, 'r_love' => 0, 'r_haha' => 0, 'r_wow' => 0, 'r_sad' => 0, 'r_angry' => 0];
        foreach (($obj['insights']['data'] ?? []) as $m) {
            $name = (string) ($m['name'] ?? '');
            if ($name === '' && preg_match('#/insights/([^/]+)/#', (string) ($m['id'] ?? ''), $mm)) { $name = $mm[1]; }
            $val = $m['values'][0]['value'] ?? 0;
            // POZOR: Facebook vrací některé metriky v jedné odpovědi DVAKRÁT – nejdřív lifetime hodnotu a na
            // konci ještě denní řez (s end_time), který bývá 0. Slepý přepis v tomhle cyklu proto nulovaly
            // dosah u ~92 % příspěvků (ověřeno živě 17. 8. 2026 na post_total_media_view_unique: 2244, pak 0).
            // Skalární metriky se kvůli tomu zapisují přes max(), aby pozdější nula nepřebila platnou hodnotu.
            $keepMax = static function (int $old, mixed $new): int { $n = (int) $new; return $n > $old ? $n : $old; };
            switch ($name) {
                // reach: FB new media-views-unique / legacy unique-impressions, OR IG media's plain `reach`.
                case 'reach':
                case 'post_total_media_view_unique':
                case 'story_total_media_view_unique':
                case 'post_impressions_unique': $out['reach'] = $keepMax($out['reach'], $val); break;
                // total views/impressions: new media_view (FB) / views (IG universal metric) replaces retired impressions.
                case 'views':
                case 'post_media_view':
                case 'story_media_view':
                case 'post_impressions': $out['impressions'] = $keepMax($out['impressions'], $val); break;
                case 'post_clicks': $out['post_clicks'] = $keepMax($out['post_clicks'], $val); break;
                // Rozpad kliků (Business Suite „Kliknutí na odkazy" je položka „link clicks"; zbytek jsou
                // prokliky fotky, rozbalení textu apod. – proto se nesmí míchat do jednoho čísla).
                case 'post_clicks_by_type':
                    if (is_array($val)) {
                        $out['clicks_by_type'] = array_map('intval', array_filter($val, 'is_numeric'));
                        $out['link_clicks'] = (int) ($val['link clicks'] ?? $val['link_clicks'] ?? 0);
                    }
                    break;
                case 'post_fan_reach': $out['fan_reach'] = $keepMax($out['fan_reach'], $val); break;
                // IG media: uložení + celkové interakce (like+comment+save+share). Signál kvality obsahu.
                case 'saved': $out['saved'] = $keepMax($out['saved'], $val); break;
                case 'total_interactions': $out['total_interactions'] = $keepMax($out['total_interactions'], $val); break;
                // IG media: sdílení příspěvku (FB bere sdílení z pole shares.count v seznamu příspěvků, ne z insights).
                case 'shares': $out['shares'] = $keepMax($out['shares'], $val); break;
                // IG Stories: odpovědi + navigace (celkem posunů/odchodů). Signál retence stories.
                case 'replies': $out['replies'] = (int) $val; break;
                case 'navigation': $out['navigation'] = is_numeric($val) ? (int) $val : (is_array($val) ? array_sum(array_map('intval', array_filter($val, 'is_numeric'))) : 0); break;
                case 'post_video_views': $out['video_views'] = $keepMax($out['video_views'], $val); break;
                // Watch time in MS (converted to sec at store). FB post_video_view_time / IG ig_reels_video_view_total_time.
                case 'post_video_view_time':
                case 'ig_reels_video_view_total_time': $out['watch_time'] = $keepMax($out['watch_time'], $val); break;
                case 'post_reactions_by_type_total':
                    if (is_array($val)) {
                        $out['r_like'] = (int) ($val['like'] ?? 0); $out['r_love'] = (int) ($val['love'] ?? 0);
                        $out['r_haha'] = (int) ($val['haha'] ?? 0); $out['r_wow'] = (int) ($val['wow'] ?? 0);
                        $out['r_sad'] = (int) ($val['sorry'] ?? $val['sad'] ?? 0); $out['r_angry'] = (int) ($val['anger'] ?? $val['angry'] ?? 0);
                        $out['reactions_total'] = array_sum(array_map('intval', array_filter($val, 'is_numeric')));
                    }
                    break;
                // Comment count: comments.summary(total_count) as a FIELD returns null on this page (verified
                // live), but this insight's {comment} value is correct → that's where comments come from.
                case 'post_activity_by_action_type':
                    if (is_array($val)) { $out['comments'] = (int) ($val['comment'] ?? 0); }
                    break;
            }
        }
        return $out;
    };
    // Media format (photo/video/reel/link/status/share) from status_type + permalink – for the "podle typu" breakdown.
    $formatOf = static function (array $p, array $meta): string {
        if (stripos((string) ($p['permalink_url'] ?? ''), '/reel') !== false) { return 'reel'; }
        return match ((string) ($meta['status_type'] ?? '')) {
            'added_photos' => 'photo',
            'added_video' => 'video',
            'shared_story' => 'share',
            'mobile_status_update', 'created_note' => 'status',
            default => (trim((string) ($p['message'] ?? '')) !== '' ? 'status' : ''),
        };
    };

    try {
        if ($object === 'ig') {
            // IG media: scalar like_count / comments_count (engagement) + per-post reach via a batched media
            // insights call (insights.metric(reach) – verified live; reach is the universal IG media metric).
            $media = $collect('media', 'id,caption,timestamp,permalink,like_count,comments_count,media_type,media_product_type', $timePost);
            $mids = array_keys($media);
            $mins = $mids ? $batchById($mids, 'insights.metric(reach){name,values}') : [];
            // Views = IG's universal impressions replacement (feed/reel/story/video). Isolated call so a media
            // type that lacks `views` can't void the reach batch. Stored to impressions ("Zobrazení").
            $mviews = $mids ? $batchById($mids, 'insights.metric(views){name,values}') : [];
            // Uložení + celkové interakce (like+comment+save+share) – kvalita obsahu. Isolovaně, ať typ média
            // bez některé metriky nevoidne dávku. „saved"/„total_interactions" jsou univerzální IG media metriky.
            $msaved = $mids ? $batchById($mids, 'insights.metric(saved,total_interactions){name,values}') : [];
            // Sdílení (univerzální IG media metrika pro feed i reels). Bez ní měl AllStat u IG všude 0, přitom
            // Business Suite ukazoval 206 sdílení za 3 měsíce (29. 9. 2026). Izolovaně jako ostatní metriky.
            $mshares = $mids ? $batchById($mids, 'insights.metric(shares){name,values}') : [];
            // Reels watch time (ms). Isolated; ig_reels_video_view_total_time only exists on REELS media.
            $mwatch = $mids ? $batchById($mids, 'insights.metric(ig_reels_video_view_total_time){name,values}') : [];
            foreach ($media as $pid => $r) {
                $p = $r['p'];
                // Distinguish reels from feed posts: media_product_type = REELS (else FEED / AD).
                $isReel = strtoupper((string) ($p['media_product_type'] ?? '')) === 'REELS';
                $store([
                    'post_id' => $pid, 'metric_date' => $r['day'], 'published_at' => $r['dt'],
                    'post_type' => $isReel ? 'reel' : 'post',
                    'post_format' => $isReel ? 'reel' : strtolower((string) ($p['media_type'] ?? '')),
                    'message' => (string) ($p['caption'] ?? ''), 'permalink' => (string) ($p['permalink'] ?? ''),
                    'reactions' => (int) ($p['like_count'] ?? 0), 'comments' => (int) ($p['comments_count'] ?? 0),
                    'reach' => $insOf($mins[$pid] ?? [])['reach'],
                    'impressions' => $insOf($mviews[$pid] ?? [])['impressions'],
                    'saved' => $insOf($msaved[$pid] ?? [])['saved'],
                    'total_interactions' => $insOf($msaved[$pid] ?? [])['total_interactions'],
                    'shares' => $insOf($mshares[$pid] ?? [])['shares'],
                    'watch_time_sec' => $isReel ? intdiv($insOf($mwatch[$pid] ?? [])['watch_time'], 1000) : 0,
                ]);
            }
            // IG Stories – ephemeral (~24 h), captured only while live (run cron/story-sync.php frequently).
            // Best-effort: reach + views if the account exposes them; IG hides stories with < 5 views.
            try {
                $igStories = $collect('stories', 'id,media_type,timestamp,permalink,media_url,thumbnail_url', $timeStory);
                $sids = array_keys($igStories);
                // reach + views (známé dobré) v jedné dávce; replies a navigation ISOLOVANĚ, ať jejich
                // případná deprecace/nedostupnost nevoidne reach/views.
                $sins = $sids ? $batchById($sids, 'insights.metric(reach,views){name,values}') : [];
                $srepl = $sids ? $batchById($sids, 'insights.metric(replies){name,values}') : [];
                $snav = $sids ? $batchById($sids, 'insights.metric(navigation){name,values}') : [];
                $stHas = $pdo->prepare('SELECT thumb_file FROM social_posts WHERE connection_id = ? AND post_id = ?');
                $stSet = $pdo->prepare('UPDATE social_posts SET thumb_file = ? WHERE connection_id = ? AND post_id = ?');
                foreach ($igStories as $spid => $sr) {
                    $sp = $sr['p'];
                    $si = $insOf($sins[$spid] ?? []);
                    $store([
                        'post_id' => $spid, 'metric_date' => $sr['day'], 'published_at' => $sr['dt'], 'post_type' => 'story', 'post_format' => 'story',
                        'message' => '(Story' . (($sp['media_type'] ?? '') !== '' ? ' ' . strtolower((string) $sp['media_type']) : '') . ')',
                        'permalink' => (string) ($sp['permalink'] ?? ''),
                        'reach' => $si['reach'], 'impressions' => $si['impressions'],
                        'story_replies' => $insOf($srepl[$spid] ?? [])['replies'],
                        'story_navigation' => $insOf($snav[$spid] ?? [])['navigation'],
                    ]);
                    // Náhled story jde stáhnout jen, dokud je živá (pak odkaz z API zmizí), proto hned tady.
                    $stSrc = (string) (($sp['thumbnail_url'] ?? '') !== '' ? $sp['thumbnail_url'] : ($sp['media_url'] ?? ''));
                    $stHas->execute([$connectionId, (string) $spid]);
                    if ($stSrc !== '' && (string) $stHas->fetchColumn() === '') {
                        $stFile = allstat_thumb_store($stSrc, $connectionId, (string) $spid);
                        if ($stFile !== null) {
                            $stSet->execute([is_string($stFile) ? $stFile : '-', $connectionId, (string) $spid]);
                        }
                    }
                }
            } catch (Throwable) { /* IG stories edge unsupported / none active */ }
        } else {
            // Page posts: light list (returns ALL posts incl. third-party-published) + separate batched insights.
            // Reactions come from the post_reactions_by_type_total INSIGHT (the reactions.summary field is
            // permission-blocked → HTTP 403); comments via .summary and shares from the list field both work.
            $posts = $collect('published_posts', 'id,message,created_time,permalink_url,shares', $timePost);
            $ids = array_keys($posts);
            $met = $ids ? $batchById($ids, 'status_type') : [];
            // REAKCE A KOMENTÁŘE NA ORIGINÁLU – přesně to, co ukazuje Meta Business Suite u příspěvku.
            // Insight post_reactions_by_type_total počítá i reakce na PŘESDÍLENÍCH („stories created about your
            // post"), takže u sdíleného obsahu nadhodnocuje (ověřeno 17. 8. 2026: insight 89 vs. reálných 36 při
            // 10 sdíleních) a u příspěvků typu created_event vrací prázdno, tedy nulu místo reálných reakcí.
            // Summary edge tenhle problém nemá. Historický komentář tvrdil, že 403uje – to už neplatí, ověřeno
            // živě na produkčním účtu. Drží se ale pravidlo výše: summary NIKDY v list dotazu (tam mizí příspěvky),
            // vždy jen v dávkovém dotazu po id (Batch API), který nic nezahazuje.
            $rxTypes = ['LIKE' => 'rx_like', 'LOVE' => 'rx_love', 'HAHA' => 'rx_haha', 'WOW' => 'rx_wow', 'SAD' => 'rx_sad', 'ANGRY' => 'rx_angry'];
            $rxFields = ['reactions.limit(0).summary(total_count).as(rx_all)', 'comments.limit(0).summary(total_count).as(cm_all)'];
            foreach ($rxTypes as $t => $alias) { $rxFields[] = "reactions.type($t).limit(0).summary(total_count).as($alias)"; }
            $edgeRx = $ids ? $batchById($ids, implode(',', $rxFields)) : [];
            $sumOf = static fn (array $o, string $k): ?int => isset($o[$k]['summary']['total_count']) ? (int) $o[$k]['summary']['total_count'] : null;
            // Future-proof insight set (all survive the 15.6.2026 cull): new reach + total views + clicks +
            // reactions-by-type + activity-by-type. The last one carries the COMMENT count – comments.summary
            // as a field-expansion returns null on this page (verified live), so comments come from here.
            $insMain = $ids ? $batchById($ids, 'insights.metric(post_total_media_view_unique,post_media_view,post_clicks,post_clicks_by_type,post_fan_reach,post_reactions_by_type_total,post_activity_by_action_type){name,values}') : [];
            // 3s video (no replacement) – isolated so its death can't void the rest. Starý dosah post_impressions_unique
            // Meta zrušila 15. 6. 2026, jeho samostatné volání jen pálilo limit API, proto zmizelo.
            $insVideo = $ids ? $batchById($ids, 'insights.metric(post_video_views,post_video_view_time){name,values}') : [];
            foreach ($posts as $pid => $r) {
                $p = $r['p'];
                $m = $met[$pid] ?? [];
                $fmt = $formatOf($p, $m);
                $main = $insOf($insMain[$pid] ?? []);
                $ex = $edgeRx[$pid] ?? [];
                // Edge je zdroj pravdy pro reakce/komentáře; insight zůstává jen jako fallback (kdyby edge
                // chybělo) a jako samostatná „virální" hodnota do detailu. null = edge nic nevrátil.
                $eAll = $sumOf($ex, 'rx_all');
                $eCom = $sumOf($ex, 'cm_all');
                $store([
                    'post_id' => $pid, 'metric_date' => $r['day'], 'published_at' => $r['dt'],
                    'post_type' => $fmt === 'reel' ? 'reel' : 'post', 'post_format' => $fmt,
                    'message' => (string) ($p['message'] ?? ''), 'permalink' => (string) ($p['permalink_url'] ?? ''),
                    'reactions' => $eAll ?? $main['reactions_total'],
                    'comments' => $eCom ?? $main['comments'],
                    'reactions_viral' => $main['reactions_total'],
                    'comments_viral' => $main['comments'],
                    'shares' => (int) ($p['shares']['count'] ?? 0),
                    'reach' => $main['reach'],
                    'fan_reach' => $main['fan_reach'],
                    'impressions' => $main['impressions'],
                    'post_clicks' => $main['post_clicks'],
                    'link_clicks' => $main['link_clicks'],
                    'clicks_json' => $main['clicks_by_type'] ? json_encode($main['clicks_by_type'], JSON_UNESCAPED_UNICODE) : '',
                    'video_views' => $insOf($insVideo[$pid] ?? [])['video_views'],
                    'watch_time_sec' => intdiv($insOf($insVideo[$pid] ?? [])['watch_time'], 1000),
                    // Rozpad po typech taky z edge, ať sedí součet na celkové číslo. Bez edge padá na insight.
                    'r_like' => $sumOf($ex, 'rx_like') ?? $main['r_like'], 'r_love' => $sumOf($ex, 'rx_love') ?? $main['r_love'],
                    'r_haha' => $sumOf($ex, 'rx_haha') ?? $main['r_haha'], 'r_wow' => $sumOf($ex, 'rx_wow') ?? $main['r_wow'],
                    'r_sad' => $sumOf($ex, 'rx_sad') ?? $main['r_sad'], 'r_angry' => $sumOf($ex, 'rx_angry') ?? $main['r_angry'],
                ]);
            }
            // NOTE: we deliberately do NOT pull the video_reels edge. Reels published by the page already appear
            // in published_posts with a real pageid_postid id, so post insights (reach/clicks/reactions) work on
            // them; the video_reels edge returns BARE video ids on which post insights 400 (reach stays 0) and it
            // costs extra API calls. published_posts is the single source for reels.
            // Stories – ephemeral (~24 h), best-effort; engagement not exposed via API. Stored but EXCLUDED
            // from the "počet příspěvků" / frequency KPIs in the repository (post_type = 'story').
            try {
                $fbStories = $collect('stories', 'id,creation_time,media_type,permalink_url', $timeStory);
                $stIds = array_keys($fbStories);
                // Story insights are limited and only available while live; best-effort views + reach. Původní
                // post_impressions(_unique) Meta zrušila, náhrada podle changelogu v25.0 je story_media_view
                // (zobrazení) a story_total_media_view_unique (diváci).
                $stIns = $stIds ? $batchById($stIds, 'insights.metric(story_media_view,story_total_media_view_unique){name,values}') : [];
                foreach ($fbStories as $pid => $r) {
                    $p = $r['p'];
                    $si = $insOf($stIns[$pid] ?? []);
                    $store([
                        'post_id' => $pid, 'metric_date' => $r['day'], 'published_at' => $r['dt'], 'post_type' => 'story', 'post_format' => 'story',
                        'message' => '(Story' . (($p['media_type'] ?? '') !== '' ? ' ' . strtolower((string) $p['media_type']) : '') . ')',
                        'permalink' => (string) ($p['permalink_url'] ?? ''),
                        'reach' => $si['reach'], 'impressions' => $si['impressions'],
                    ]);
                }
            } catch (Throwable) { /* stories edge unsupported / no active stories */ }
        }
    } catch (Throwable $e) {
        // posts/media edge unsupported or permission-limited – keep page metrics.
        $listErrors['posts'] = mb_substr($e->getMessage(), 0, 80);
    }

    // Náhledy příspěvků (best-effort, nesmí shodit synchronizaci): nejnovější příspěvky bez náhledu.
    $thumbsSaved = 0;
    try {
        $thumbsSaved = allstat_thumbs_fill($pdo, $base, $token, $connectionId, $object);
    } catch (Throwable) { /* náhledy jsou bonus */ }

    $summary = sprintf('%d metrik, %d příspěvků (%s → %s)', $written, $postsWritten, $startDate, $endDate);
    if ($thumbsSaved > 0) {
        $summary .= sprintf('; %d nových náhledů', $thumbsSaved);
    }
    if ($skipped) {
        $summary .= '; přeskočeno (zrušené/neplatné): ' . implode(', ', $skipped);
    }
    // Stories se často nedají číst (žádné aktivní, chybí oprávnění), to není chyba synchronizace.
    unset($listErrors['stories']);
    if ($listErrors) {
        $summary .= '; seznam příspěvků se nestáhl (' . implode('; ', array_map(static fn (string $k, string $v): string => $k . ': ' . $v, array_keys($listErrors), $listErrors)) . ')';
    }
    return ['rows' => $written, 'posts' => $postsWritten, 'summary' => $summary];
}

/**
 * LinkedIn dává denní čísla jen za posledních 12 měsíců: starší dny vrací jako nuly a nejstarší dny v okně neúplné
 * (ověřeno 21. 12. 2026, neúplných bylo asi 11 měsíců a víc zpět). Den mimo okno se proto nezapisuje vůbec a den starší
 * než 10 měsíců jen tehdy, když ještě uložený není. Jinak by stažení historie přepsalo správná čísla.
 *
 * @return Closure(string $date, string $metricKey): bool
 */
function allstat_linkedin_writable(PDO $pdo, int $connectionId, string $startDate): Closure
{
    $oldest = (new DateTimeImmutable('today'))->modify('-' . ALLSTAT_LINKEDIN_HISTORY_MONTHS . ' months')->format('Y-m-d');
    $settled = (new DateTimeImmutable('today'))->modify('-10 months')->format('Y-m-d');
    $saved = [];
    if ($startDate <= $settled) {
        $rows = $pdo->prepare("SELECT metric_date, metric_key FROM provider_metrics_daily
            WHERE connection_id = ? AND dimension = '' AND metric_value <> 0 AND metric_date BETWEEN ? AND ?");
        $rows->execute([$connectionId, $oldest, $settled]);
        foreach ($rows->fetchAll(PDO::FETCH_NUM) as [$date, $key]) { $saved[$date . '|' . $key] = true; }
    }

    return static fn (string $date, string $key): bool => $date >= $oldest && ($date >= $settled || !isset($saved[$date . '|' . $key]));
}

/**
 * LinkedIn organizationalEntityShareStatistics with daily time granularity.
 */
function allstat_engine_linkedin(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    // Verzované REST API (/rest + hlavička LinkedIn-Version). Neverzované /v2 LinkedIn oficiálně ukončil 16. 12. 2024
    // a dál ho jen toleruje; starší napojení mají /v2 uložené v api_base_url, proto se tu převádí.
    $base = preg_replace('#/v2$#', '/rest', rtrim((string) ($connection['api_base_url'] ?: 'https://api.linkedin.com/rest'), '/'));
    $urn = trim((string) ($connection['property_id'] ?? ''));
    if ($urn === '') {
        throw new RuntimeException('LinkedIn: vyplň Property ID (urn:li:organization:…).');
    }
    // Accept a bare numeric id or a urn:li:company: URN and normalise to urn:li:organization:ID.
    if (preg_match('/^\d+$/', $urn)) {
        $urn = 'urn:li:organization:' . $urn;
    } elseif (preg_match('/urn:li:(?:organization|company):(\d+)/i', $urn, $m)) {
        $urn = 'urn:li:organization:' . $m[1];
    }
    $startMs = (new DateTimeImmutable($startDate))->getTimestamp() * 1000;
    $endMs = (new DateTimeImmutable($endDate))->modify('+1 day')->getTimestamp() * 1000;
    // Rest.li 2.0.0 (the X-Restli-Protocol-Version header below) wants complex params in the REDUCED
    // PARENTHETICAL form, not dot-notation. Dot-notation (timeIntervals.timeRange.start=…) → HTTP 403
    // "Unpermitted fields present in PARAMETER … [/timeIntervals…]". Parens/colons/commas go literal.
    $url = $base . '/organizationalEntityShareStatistics?q=organizationalEntity'
        . '&organizationalEntity=' . rawurlencode($urn)
        . '&timeIntervals=(timeRange:(start:' . $startMs . ',end:' . $endMs . '),timeGranularityType:DAY)';
    $resp = allstat_http_request('GET', $url, [
        'Authorization' => 'Bearer ' . $token,
        'X-Restli-Protocol-Version' => '2.0.0',
        'LinkedIn-Version' => ALLSTAT_LINKEDIN_VERSION,
        'Accept' => 'application/json',
    ], null, 60);
    if ($resp['status'] !== 200) {
        if ($resp['status'] === 429) {
            throw new RuntimeException('LinkedIn: vyčerpán denní limit API (HTTP 429 – Development tier 500/app/den, 100/member/den; reset o půlnoci UTC). Zkus zítra.');
        }
        throw new RuntimeException('LinkedIn API HTTP ' . $resp['status'] . ': ' . substr($resp['body'], 0, 180));
    }
    $metrics = $recipe['metrics'] ?? [];
    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $written = 0;
    $writable = allstat_linkedin_writable($pdo, $connectionId, $startDate);
    foreach ($resp['json']['elements'] ?? [] as $el) {
        $startTs = (int) ($el['timeRange']['start'] ?? 0);
        if ($startTs <= 0) { continue; }
        $date = (new DateTimeImmutable('@' . (int) ($startTs / 1000)))->format('Y-m-d');
        $stats = $el['totalShareStatistics'] ?? [];
        foreach ($metrics as $apiKey => $localKey) {
            if (isset($stats[$apiKey]) && is_numeric($stats[$apiKey]) && $writable($date, $localKey)) {
                if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $localKey, (float) $stats[$apiKey])) { $written++; }
            }
        }
    }

    // Návštěvy firemní stránky (Fáze C) – denní page_views z organizationPageStatistics (per-období,
    // jde i do historie přes backfill; best-effort, nesmí shodit sync).
    try {
        $written += allstat_linkedin_sync_page_views($pdo, $connection, $token, $urn, $startMs, $endMs, $stmt, $writable);
    } catch (Throwable $e) {
        error_log('AllStat LinkedIn page views: ' . $e->getMessage());
    }

    // Denní přírůstky sledujících (per-období, jde i do historie přes backfill; best-effort).
    try {
        $written += allstat_linkedin_sync_follower_gains($pdo, $connection, $token, $urn, $startMs, $endMs, $stmt, $writable);
    } catch (Throwable $e) {
        error_log('AllStat LinkedIn follower gains: ' . $e->getMessage());
    }

    // Celkový počet sledujících stránky: share statistics ho nemají, je to samostatný snapshot
    // endpoint /networkSizes. Ukládá se k dnešku jako followers_total (denní syncy → řada vývoje,
    // zpětnou historii API nedává). Best-effort, nesmí shodit sync.
    try {
        // REST API chce hodnotu velkými písmeny; CompanyFollowedByMember (zápis z /v2) vrací HTTP 400 (ověřeno 3. 11. 2026).
        $nsResp = allstat_http_request('GET', $base . '/networkSizes/' . rawurlencode($urn) . '?edgeType=COMPANY_FOLLOWED_BY_MEMBER', [
            'Authorization' => 'Bearer ' . $token,
            'X-Restli-Protocol-Version' => '2.0.0',
            'LinkedIn-Version' => ALLSTAT_LINKEDIN_VERSION,
            'Accept' => 'application/json',
        ], null, 30);
        if ($nsResp['status'] === 200 && is_numeric($nsResp['json']['firstDegreeSize'] ?? null)) {
            if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, date('Y-m-d'), 'followers_total', (float) $nsResp['json']['firstDegreeSize'])) { $written++; }
        }
    } catch (Throwable) { /* snapshot je bonus */ }

    // Per-post content analytics → social_posts (network='linkedin'), best-effort (aggregate už uloženo).
    $postsWritten = 0;
    try {
        $postsWritten = allstat_linkedin_sync_posts($pdo, $config, $connection, $token, $urn, $startDate, $endDate);
    } catch (Throwable $e) {
        error_log('AllStat LinkedIn posts: ' . $e->getMessage());
    }

    // Demografie sledujících (Fáze C): organizationalEntityFollowerStatistics bez timeIntervals = celoživotní
    // rozpad po facetech (seniorita/funkce/obor/země/velikost firmy). Jsou to STAVOVÉ (lifetime) počty, ne
    // per-období → ukládají se snapshotem k dnešku a jen u AKTUÁLNÍHO syncu (endDate v posledních 2 dnech);
    // historické backfill chunky přeskočíme, ať nevznikají zavádějící „demografie k lednu" a nepálí API.
    try {
        if ($endDate >= (new DateTimeImmutable('today'))->modify('-2 days')->format('Y-m-d')) {
            $today = (new DateTimeImmutable('today'))->format('Y-m-d');
            try { $written += allstat_linkedin_sync_follower_demographics($pdo, $connection, $token, $urn, $today); }
            catch (Throwable $e) { error_log('AllStat LinkedIn follower demographics: ' . $e->getMessage()); }
            try { $written += allstat_linkedin_sync_visitor_demographics($pdo, $connection, $token, $urn, $today); }
            catch (Throwable $e) { error_log('AllStat LinkedIn visitor demographics: ' . $e->getMessage()); }
        }
    } catch (Throwable $e) {
        error_log('AllStat LinkedIn demographics gate: ' . $e->getMessage());
    }

    return ['rows' => $written, 'posts' => $postsWritten,
        'summary' => sprintf('%d metrik, %d příspěvků (%s → %s)', $written, $postsWritten, $startDate, $endDate)];
}

/**
 * Detect a LinkedIn post's media format from the /rest/posts `content` block → our post_format vocabulary
 * (photo/video/document/link/album/poll/status). Used by the LinkedIn view's "výkon podle typu obsahu".
 */
function allstat_linkedin_post_format(array $post): string
{
    $c = $post['content'] ?? null;
    if (!is_array($c)) { return 'status'; }            // no media = text-only
    if (isset($c['poll'])) { return 'poll'; }
    if (isset($c['multiImage'])) { return 'album'; }    // carousel
    if (isset($c['article'])) { return 'link'; }        // article / external link share
    if (isset($c['media'])) {
        $id = (string) ($c['media']['id'] ?? '');
        if (str_contains($id, ':video:')) { return 'video'; }
        if (str_contains($id, ':document:')) { return 'document'; }
        if (str_contains($id, ':image:')) { return 'photo'; }
        return 'photo';
    }
    return 'status';
}

/**
 * LinkedIn seniority URN (urn:li:seniority:N) → český label. Stabilní standardized-data enum (10 hodnot,
 * ověřeno z MS Learn: 1=Unpaid … 9=Partner). Neznámé id dostane neutrální fallback.
 */
function allstat_linkedin_seniority_label(string $id): string
{
    static $m = [
        '1' => 'Neplacené', '2' => 'Ve výcviku', '3' => 'Junior', '4' => 'Senior', '5' => 'Manažer',
        '6' => 'Ředitel', '7' => 'Viceprezident', '8' => 'CxO (vedení)', '9' => 'Partner', '10' => 'Majitel',
    ];
    return $m[$id] ?? ('Seniorita #' . $id);
}

/**
 * LinkedIn function URN (urn:li:function:N) → český label. Stabilní standardized-data enum (1..26,
 * ověřeno z MS Learn: 10=Finance, 22=Quality Assurance …).
 */
function allstat_linkedin_function_label(string $id): string
{
    static $m = [
        '1' => 'Účetnictví', '2' => 'Administrativa', '3' => 'Umění a design', '4' => 'Obchodní rozvoj',
        '5' => 'Komunitní a sociální služby', '6' => 'Poradenství', '7' => 'Vzdělávání', '8' => 'Inženýrství',
        '9' => 'Podnikání', '10' => 'Finance', '11' => 'Zdravotnictví', '12' => 'Lidské zdroje (HR)',
        '13' => 'IT', '14' => 'Právo', '15' => 'Marketing', '16' => 'Média a komunikace',
        '17' => 'Armáda a ochrana', '18' => 'Provoz', '19' => 'Produktový management',
        '20' => 'Projektový management', '21' => 'Nákup', '22' => 'Kvalita (QA)', '23' => 'Reality',
        '24' => 'Výzkum', '25' => 'Prodej', '26' => 'Podpora',
    ];
    return $m[$id] ?? ('Funkce #' . $id);
}

/**
 * LinkedIn staffCountRange enum → český label (velikost firmy, ve které sledující pracuje). Spojovník,
 * ne pomlčka (UI konvence).
 */
function allstat_linkedin_staff_label(string $e): string
{
    static $m = [
        'SIZE_1' => '1 zaměstnanec', 'SIZE_2_TO_10' => '2-10', 'SIZE_11_TO_50' => '11-50',
        'SIZE_51_TO_200' => '51-200', 'SIZE_201_TO_500' => '201-500', 'SIZE_501_TO_1000' => '501-1 000',
        'SIZE_1001_TO_5000' => '1 001-5 000', 'SIZE_5001_TO_10000' => '5 001-10 000',
        'SIZE_10001_OR_MORE' => '10 001+',
    ];
    return $m[$e] ?? $e;
}

/**
 * Best-effort dávkové přeložení LinkedIn standardized URN (geo / industries) → lidský název.
 * Vrací [numericId => label] pro ty, co se povedlo přeložit; při chybě prázdné pole (caller přeskočí).
 * $resource = 'geo' | 'industries'; $ids jsou číselné části urn:li:{typ}:{id}.
 */
function allstat_linkedin_resolve_labels(string $resource, array $ids, array $headers): array
{
    $ids = array_values(array_unique(array_filter($ids, static fn ($x) => (string) $x !== '')));
    if (!$ids) { return []; }
    $out = [];
    foreach (array_chunk($ids, 100) as $chunk) {
        $url = 'https://api.linkedin.com/rest/' . $resource . '?ids=List(' . implode(',', array_map('rawurlencode', $chunk)) . ')';
        try {
            $resp = allstat_http_request('GET', $url, $headers, null, 60);
            if (($resp['status'] ?? 0) !== 200) {
                error_log('AllStat LinkedIn resolve ' . $resource . ': HTTP ' . ($resp['status'] ?? '?') . ' ' . substr((string) ($resp['body'] ?? ''), 0, 140));
                continue;
            }
            foreach ($resp['json']['results'] ?? [] as $id => $obj) {
                $label = (string) ($obj['defaultLocalizedName']['value'] ?? $obj['name']['localized']['en_US'] ?? (is_string($obj['name'] ?? null) ? $obj['name'] : ''));
                if ($label !== '') { $out[(string) $id] = $label; }
            }
        } catch (Throwable $e) {
            error_log('AllStat LinkedIn resolve ' . $resource . ': ' . $e->getMessage());
        }
    }
    return $out;
}

/**
 * Demografie sledujících (Fáze C) → provider_metrics_daily dimension řádky. organizationalEntityFollowerStatistics
 * BEZ timeIntervals vrací per-facet rozpad (top 100/facet); použij organicFollowerCount (rolluje organic+paid,
 * paidFollowerCount se u demografie ignoruje). Ukládá se jako snapshot na $onDate (read bere poslední datum,
 * stejně jako IG demografie). Facety: seniorita/funkce/velikost firmy (labely z enumu) + obor/země (resolved,
 * best-effort; nepřeložené se přeskočí, ať nevznikají „Obor #96"). Vrací počet zapsaných řádků.
 */
function allstat_linkedin_sync_follower_demographics(PDO $pdo, array $connection, string $token, string $orgUrn, string $onDate): int
{
    $headers = [
        'Authorization' => 'Bearer ' . $token,
        'X-Restli-Protocol-Version' => '2.0.0',
        'LinkedIn-Version' => ALLSTAT_LINKEDIN_VERSION,
        'Accept' => 'application/json',
    ];
    $url = 'https://api.linkedin.com/rest/organizationalEntityFollowerStatistics?q=organizationalEntity&organizationalEntity=' . rawurlencode($orgUrn);
    $resp = allstat_http_request('GET', $url, $headers, null, 60);
    if (($resp['status'] ?? 0) !== 200) {
        throw new RuntimeException('follower stats HTTP ' . ($resp['status'] ?? '?') . ': ' . substr((string) ($resp['body'] ?? ''), 0, 180));
    }
    $el = $resp['json']['elements'][0] ?? null;
    if (!is_array($el)) { return 0; }

    // [urnNeboEnum => organicFollowerCount] pro daný facet (víc řádků se stejným klíčem se sečte).
    $facet = static function (array $rows, string $valueField): array {
        $out = [];
        foreach ($rows as $r) {
            $key = (string) ($r[$valueField] ?? '');
            $cnt = (int) ($r['followerCounts']['organicFollowerCount'] ?? 0);
            if ($key === '' || $cnt <= 0) { continue; }
            $out[$key] = ($out[$key] ?? 0) + $cnt;
        }
        return $out;
    };
    $urnId = static fn (string $urn): string => (($p = strrpos($urn, ':')) !== false ? substr($urn, $p + 1) : $urn);

    $seniority = $facet($el['followerCountsBySeniority'] ?? [], 'seniority');
    $function  = $facet($el['followerCountsByFunction'] ?? [], 'function');
    $staff     = $facet($el['followerCountsByStaffCountRange'] ?? [], 'staffCountRange');
    $industry  = $facet($el['followerCountsByIndustry'] ?? [], 'industry');
    $country   = $facet($el['followerCountsByGeoCountry'] ?? [], 'geo');
    $region    = $facet($el['followerCountsByGeo'] ?? [], 'geo'); // jemnější „Lokalita" (například Praha a okolí)

    // Obor + zemi/lokalitu je nutné přeložit z URN (velké taxonomie) → dávkově, best-effort. Geo ids země
    // i regionu do JEDNOHO resolveru, ať se šetří API volání.
    $indLabels = allstat_linkedin_resolve_labels('industries', array_map($urnId, array_keys($industry)), $headers);
    $geoLabels = allstat_linkedin_resolve_labels('geo', array_merge(array_map($urnId, array_keys($country)), array_map($urnId, array_keys($region))), $headers);

    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $n = 0;
    $put = static function (string $key, string $dim, int $val) use (&$n, $stmt, $domainId, $sourceId, $connectionId, $onDate): void {
        if ($dim === '' || $val <= 0) { return; }
        if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $onDate, $key, (float) $val, $dim)) { $n++; }
    };
    foreach ($seniority as $urn => $v) { $put('foll_seniority', allstat_linkedin_seniority_label($urnId($urn)), $v); }
    foreach ($function as $urn => $v)  { $put('foll_function', allstat_linkedin_function_label($urnId($urn)), $v); }
    foreach ($staff as $e => $v)       { $put('foll_staff', allstat_linkedin_staff_label($e), $v); }
    foreach ($industry as $urn => $v)  { if (($lbl = $indLabels[$urnId($urn)] ?? null) !== null) { $put('foll_industry', $lbl, $v); } }
    foreach ($country as $urn => $v)   { if (($lbl = $geoLabels[$urnId($urn)] ?? null) !== null) { $put('foll_country', $lbl, $v); } }
    foreach ($region as $urn => $v)    { if (($lbl = $geoLabels[$urnId($urn)] ?? null) !== null) { $put('foll_region', $lbl, $v); } }

    return $n;
}

/**
 * Složení návštěvníků stránky (Fáze C, „Návštěvníci → Složení návštěvníků" v LinkedIn UI) → provider_metrics_daily
 * dimension řádky. organizationPageStatistics BEZ timeIntervals = lifetime rozpad NÁVŠTĚV stránky po facetech
 * (funkce/seniorita/obor/velikost firmy/lokalita), value = pageStatistics.views.allPageViews.pageViews. Stejný
 * snapshot model jako demografie sledujících (jen aktuální sync). Klíče pv_*. Best-effort. Vrací počet řádků.
 */
function allstat_linkedin_sync_visitor_demographics(PDO $pdo, array $connection, string $token, string $orgUrn, string $onDate): int
{
    $headers = [
        'Authorization' => 'Bearer ' . $token,
        'X-Restli-Protocol-Version' => '2.0.0',
        'LinkedIn-Version' => ALLSTAT_LINKEDIN_VERSION,
        'Accept' => 'application/json',
    ];
    $url = 'https://api.linkedin.com/rest/organizationPageStatistics?q=organization&organization=' . rawurlencode($orgUrn);
    $resp = allstat_http_request('GET', $url, $headers, null, 60);
    if (($resp['status'] ?? 0) !== 200) {
        throw new RuntimeException('page stats (visitor demo) HTTP ' . ($resp['status'] ?? '?') . ': ' . substr((string) ($resp['body'] ?? ''), 0, 180));
    }
    $el = $resp['json']['elements'][0] ?? null;
    if (!is_array($el)) { return 0; }
    $urnId = static fn (string $urn): string => (($p = strrpos($urn, ':')) !== false ? substr($urn, $p + 1) : $urn);
    // [urnNeboEnum => pageViews] z page-stats facetu (value = pageStatistics.views.allPageViews.pageViews).
    $facet = static function (array $rows, string $keyField): array {
        $out = [];
        foreach ($rows as $r) {
            $key = (string) ($r[$keyField] ?? '');
            $v = (int) ($r['pageStatistics']['views']['allPageViews']['pageViews'] ?? 0);
            if ($key === '' || $v <= 0) { continue; }
            $out[$key] = ($out[$key] ?? 0) + $v;
        }
        return $out;
    };
    $function  = $facet($el['pageStatisticsByFunction'] ?? [], 'function');
    $seniority = $facet($el['pageStatisticsBySeniority'] ?? [], 'seniority');
    $staff     = $facet($el['pageStatisticsByStaffCountRange'] ?? [], 'staffCountRange');
    $industry  = $facet($el['pageStatisticsByIndustryV2'] ?? [], 'industryV2'); // pozn.: klíč je industryV2, ne industry
    $region    = $facet($el['pageStatisticsByGeo'] ?? [], 'geo');

    $indLabels = allstat_linkedin_resolve_labels('industries', array_map($urnId, array_keys($industry)), $headers);
    $geoLabels = allstat_linkedin_resolve_labels('geo', array_map($urnId, array_keys($region)), $headers);

    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $n = 0;
    $put = static function (string $key, string $dim, int $val) use (&$n, $stmt, $domainId, $sourceId, $connectionId, $onDate): void {
        if ($dim === '' || $val <= 0) { return; }
        if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $onDate, $key, (float) $val, $dim)) { $n++; }
    };
    foreach ($function as $urn => $v)  { $put('pv_function', allstat_linkedin_function_label($urnId($urn)), $v); }
    foreach ($seniority as $urn => $v) { $put('pv_seniority', allstat_linkedin_seniority_label($urnId($urn)), $v); }
    foreach ($staff as $e => $v)       { $put('pv_staff', allstat_linkedin_staff_label($e), $v); }
    foreach ($industry as $urn => $v)  { if (($lbl = $indLabels[$urnId($urn)] ?? null) !== null) { $put('pv_industry', $lbl, $v); } }
    foreach ($region as $urn => $v)    { if (($lbl = $geoLabels[$urnId($urn)] ?? null) !== null) { $put('pv_region', $lbl, $v); } }

    return $n;
}

/**
 * Návštěvy firemní stránky (Fáze C) → denní metrika page_views. organizationPageStatistics time-bound
 * (timeGranularityType:DAY) vrací per-den totalPageStatistics.views.allPageViews.pageViews (souhrn všech
 * záložek stránky, mobil+desktop). Na rozdíl od demografie je to PER-OBDOBÍ → volá se v každém okně
 * (backfill i inkrement), takže historie naroste. Best-effort. Vrací počet zapsaných dní.
 */
/**
 * Denní přírůstky sledujících → provider_metrics_daily (new_follows / unfollows). Stejný endpoint jako
 * demografie sledujících, ale S timeIntervals: pak vrací per-den `followerGains` (organic + paid), což je
 * přesně to, co LinkedIn v UI ukazuje jako „Noví sledující uživatelé za 30 dní". BEZ timeIntervals vrací
 * celoživotní facety a žádné gains, proto to dřív vypadalo, že LinkedIn přírůstky nedává.
 * Ověřeno proti LinkedIn UI (org 1919137): okno 17. 6. – 16. 7. 2026 = 25, sedí přesně.
 *
 * `followerGain` je ČISTÁ denní změna a může být i záporná; rozpad na příchody a odchody API nedává. Ukládá
 * se proto SE ZNAMÉNKEM do new_follows a `unfollows` se nezapisuje vůbec: dlaždice „Odhlášení: 0" by tvrdila,
 * že se nikdo neodhlásil, což nevíme, a rozpad na kladné/záporné dny by zase nadsadil „Noví sledující"
 * (10 příchodů v pondělí a -5 v úterý není 10 nových, ale +5). Součet za období = přesně to, co LinkedIn
 * ukazuje jako „Noví sledující uživatelé". Zapisují se i nulové dny, ať je poznat, že období JE naměřené
 * (repository rozlišuje „řádky chybí" od „řádky jsou nulové").
 *
 * Per-období → volá se v každém okně (backfill i inkrement), takže historie naroste i zpětně, na rozdíl od
 * snapshotu followers_total. Best-effort. Vrací počet zapsaných dní.
 */
function allstat_linkedin_sync_follower_gains(PDO $pdo, array $connection, string $token, string $orgUrn, int $startMs, int $endMs, PDOStatement $stmt, Closure $writable): int
{
    $headers = [
        'Authorization' => 'Bearer ' . $token,
        'X-Restli-Protocol-Version' => '2.0.0',
        'LinkedIn-Version' => ALLSTAT_LINKEDIN_VERSION,
        'Accept' => 'application/json',
    ];
    $url = 'https://api.linkedin.com/rest/organizationalEntityFollowerStatistics?q=organizationalEntity&organizationalEntity=' . rawurlencode($orgUrn)
        . '&timeIntervals=(timeRange:(start:' . $startMs . ',end:' . $endMs . '),timeGranularityType:DAY)';
    $resp = allstat_http_request('GET', $url, $headers, null, 60);
    if (($resp['status'] ?? 0) !== 200) {
        throw new RuntimeException('follower gains HTTP ' . ($resp['status'] ?? '?') . ': ' . substr((string) ($resp['body'] ?? ''), 0, 180));
    }
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $n = 0;
    foreach ($resp['json']['elements'] ?? [] as $el) {
        $startTs = (int) ($el['timeRange']['start'] ?? 0);
        if ($startTs <= 0) { continue; }
        $date = (new DateTimeImmutable('@' . (int) ($startTs / 1000)))->format('Y-m-d');
        $gain = (int) ($el['followerGains']['organicFollowerGain'] ?? 0) + (int) ($el['followerGains']['paidFollowerGain'] ?? 0);
        if ($writable($date, 'new_follows') && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, 'new_follows', (float) $gain)) { $n++; }
    }

    return $n;
}

function allstat_linkedin_sync_page_views(PDO $pdo, array $connection, string $token, string $orgUrn, int $startMs, int $endMs, PDOStatement $stmt, Closure $writable): int
{
    $headers = [
        'Authorization' => 'Bearer ' . $token,
        'X-Restli-Protocol-Version' => '2.0.0',
        'LinkedIn-Version' => ALLSTAT_LINKEDIN_VERSION,
        'Accept' => 'application/json',
    ];
    $url = 'https://api.linkedin.com/rest/organizationPageStatistics?q=organization&organization=' . rawurlencode($orgUrn)
        . '&timeIntervals=(timeRange:(start:' . $startMs . ',end:' . $endMs . '),timeGranularityType:DAY)';
    $resp = allstat_http_request('GET', $url, $headers, null, 60);
    if (($resp['status'] ?? 0) !== 200) {
        throw new RuntimeException('page stats HTTP ' . ($resp['status'] ?? '?') . ': ' . substr((string) ($resp['body'] ?? ''), 0, 180));
    }
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $n = 0;
    foreach ($resp['json']['elements'] ?? [] as $el) {
        $startTs = (int) ($el['timeRange']['start'] ?? 0);
        if ($startTs <= 0) { continue; }
        $date = (new DateTimeImmutable('@' . (int) ($startTs / 1000)))->format('Y-m-d');
        $all = (int) ($el['totalPageStatistics']['views']['allPageViews']['pageViews'] ?? 0);
        if ($writable($date, 'page_views') && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, 'page_views', (float) $all)) { $n++; }
    }
    return $n;
}

/**
 * Per-post statistics for a batch of post URNs via organizationalEntityShareStatistics. Splits by URN type
 * (urn:li:share: → `shares` facet, urn:li:ugcPost: → `ugcPosts` facet). Best-effort: returns
 * [postUrn => totalShareStatistics]; logs + skips a facet that errors. Heavily logged (format-fiddly API).
 */
function allstat_linkedin_post_stats(string $orgUrn, array $postUrns, array $headers): array
{
    $base = 'https://api.linkedin.com/rest/organizationalEntityShareStatistics'; // $headers nesou LinkedIn-Version
    $out = [];
    $byType = ['shares' => [], 'ugcPosts' => []];
    foreach ($postUrns as $u) {
        if (str_contains($u, ':ugcPost:')) { $byType['ugcPosts'][] = $u; }
        elseif (str_contains($u, ':share:')) { $byType['shares'][] = $u; }
    }
    foreach ($byType as $facet => $urns) {
        if (!$urns) { continue; }
        foreach (array_chunk($urns, 20) as $chunk) {
            $list = 'List(' . implode(',', array_map('rawurlencode', $chunk)) . ')';
            $url = $base . '?q=organizationalEntity&organizationalEntity=' . rawurlencode($orgUrn) . '&' . $facet . '=' . $list;
            $resp = allstat_http_request('GET', $url, $headers, null, 60);
            if (($resp['status'] ?? 0) !== 200) {
                error_log('AllStat LinkedIn post stats (' . $facet . '): HTTP ' . ($resp['status'] ?? '?') . ' ' . substr((string) ($resp['body'] ?? ''), 0, 160));
                continue;
            }
            foreach ($resp['json']['elements'] ?? [] as $el) {
                $key = (string) ($el['share'] ?? $el['ugcPost'] ?? '');
                if ($key === '') { continue; }
                $out[$key] = $el['totalShareStatistics'] ?? [];
            }
        }
    }
    return $out;
}

/**
 * Sync the organization's posts (versioned /rest/posts) + per-post statistics into social_posts
 * (network='linkedin'). Paginates the author finder (start/count, up to 100/page, sortBy=CREATED so it
 * can stop once a page falls entirely before the window), keeps in-range posts, enriches with per-post
 * stats. Before this it fetched a single page of 50 → "počet příspěvků za období" was capped/undercounted.
 */
function allstat_linkedin_sync_posts(PDO $pdo, array $config, array $connection, string $token, string $orgUrn, string $startDate, string $endDate): int
{
    $headers = [
        'Authorization' => 'Bearer ' . $token,
        'X-Restli-Protocol-Version' => '2.0.0',
        // Verzované REST API: verze žijí ~12 měsíců (202506 = červen 2025, sunset ~červen 2026).
        // Při dalším ročním bumpu stačí přepsat tady.
        'LinkedIn-Version' => ALLSTAT_LINKEDIN_VERSION,
        'Accept' => 'application/json',
    ];
    $tz = new DateTimeZone((string) ($config['app']['timezone'] ?? 'Europe/Prague'));
    $startTs = (new DateTimeImmutable($startDate))->getTimestamp() * 1000 - 86400000;
    $endTs = (new DateTimeImmutable($endDate))->modify('+1 day')->getTimestamp() * 1000;

    // Stránkování Posts API: bez něj se stahovalo jen prvních 50 „naposledy upravených" příspěvků, takže
    // „Počet příspěvků za období" byl podhodnocený, jakmile stránka publikovala víc (za 6 měsíců běžně >50).
    // /rest/posts vrací max 100/stránku přes offset start/count; řadíme podle CREATED (chronologicky,
    // nejnovější první) → jakmile CELÁ stránka spadne PŘED začátek období, dál už jsou jen starší = konec.
    // POZOR: API může vrátit méně než `count` prvků, i když další existují → NEkončit na krátké stránce,
    // jen na prázdné (start se posouvá o požadovaný count, ne o počet vrácených). Strop stránek = pojistka
    // proti runaway (per-post statistiky jsou stejně dostupné jen ~12 měsíců zpět).
    $pageSize = 100;
    $maxPages = 20;
    $posts = [];
    for ($page = 0; $page < $maxPages; $page++) {
        $listUrl = 'https://api.linkedin.com/rest/posts?q=author&author=' . rawurlencode($orgUrn)
            . '&count=' . $pageSize . '&start=' . ($page * $pageSize) . '&sortBy=CREATED';
        $resp = allstat_http_request('GET', $listUrl, $headers, null, 60);
        if (($resp['status'] ?? 0) !== 200) {
            // 1. stránka = tvrdá chyba (nemáme co ukládat); další stránky best-effort (necháme, co už máme).
            if ($page === 0) {
                throw new RuntimeException('posts list HTTP ' . ($resp['status'] ?? '?') . ': ' . substr((string) ($resp['body'] ?? ''), 0, 180));
            }
            error_log('AllStat LinkedIn posts list page ' . $page . ': HTTP ' . ($resp['status'] ?? '?') . ' ' . substr((string) ($resp['body'] ?? ''), 0, 160));
            break;
        }
        $elements = $resp['json']['elements'] ?? [];
        if ($page === 0) {
            error_log('AllStat LinkedIn posts list: HTTP 200 page0 elements=' . count($elements) . ' body0=' . substr((string) ($resp['body'] ?? ''), 0, 200));
        }
        if (!$elements) { break; }                               // prázdná stránka = konec dat
        $allOlder = true;
        foreach ($elements as $el) {
            $pid = (string) ($el['id'] ?? '');
            if ($pid === '') { continue; }
            $ms = (int) ($el['createdAt'] ?? $el['publishedAt'] ?? $el['firstPublishedAt'] ?? 0);
            if ($ms <= 0 || $ms >= $startTs) { $allOlder = false; } // neznámé datum nebo v/nad oknem → pokračuj
            if ($ms > 0 && ($ms < $startTs || $ms > $endTs)) { continue; }
            $posts[$pid] = ['text' => (string) ($el['commentary'] ?? ''), 'ms' => $ms, 'format' => allstat_linkedin_post_format($el)];
        }
        if ($allOlder) { break; }                                // chronologicky jsme přešli za začátek období
        if ($page === $maxPages - 1) {
            error_log('AllStat LinkedIn posts: dosažen strop ' . $maxPages . ' stránek – nejstarší příspěvky v období mohou chybět.');
        }
    }
    if (!$posts) { return 0; }

    $stats = [];
    try { $stats = allstat_linkedin_post_stats($orgUrn, array_keys($posts), $headers); }
    catch (Throwable $e) { error_log('AllStat LinkedIn post stats: ' . $e->getMessage()); }

    // Příspěvek, ke kterému statistika nepřišla (chyba, vyčerpaný limit), si nechá uložená čísla.
    $insert = "INSERT INTO social_posts
        (domain_id, connection_id, metric_date, published_at, network, post_type, post_format, post_id, message, permalink,
         reactions, comments, shares, impressions, post_clicks, reach, engagement, updated_at)
        VALUES (?, ?, ?, ?, 'linkedin', 'post', ?, ?, ?, ?,  ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE metric_date=VALUES(metric_date), published_at=VALUES(published_at), post_format=VALUES(post_format),
          message=VALUES(message), permalink=VALUES(permalink), updated_at=NOW()";
    $keepStats = $pdo->prepare($insert);
    $withStats = $pdo->prepare($insert . ', engagement=' . implode(' + ', array_map('allstat_post_keep_sql', ['reactions', 'comments', 'shares'])) . ', '
        . implode(', ', array_map(static fn (string $c): string => $c . '=' . allstat_post_keep_sql($c), ['reactions', 'comments', 'shares', 'impressions', 'post_clicks', 'reach'])));
    $domainId = (int) $connection['domain_id'];
    $connectionId = (int) $connection['id'];
    $n = 0;
    foreach ($posts as $pid => $p) {
        if ($p['ms'] <= 0) { continue; }
        $dt = (new DateTimeImmutable('@' . (int) ($p['ms'] / 1000)))->setTimezone($tz);
        $s = $stats[$pid] ?? [];
        $rea = (int) ($s['likeCount'] ?? 0); $com = (int) ($s['commentCount'] ?? 0); $sha = (int) ($s['shareCount'] ?? 0);
        $permalink = 'https://www.linkedin.com/feed/update/' . rawurlencode($pid) . '/';
        (isset($stats[$pid]) ? $withStats : $keepStats)->execute([
            $domainId, $connectionId, $dt->format('Y-m-d'), $dt->format('Y-m-d H:i:s'),
            $p['format'], mb_substr($pid, 0, 150), mb_substr($p['text'], 0, 500), mb_substr($permalink, 0, 400),
            $rea, $com, $sha, (int) ($s['impressionCount'] ?? 0), (int) ($s['clickCount'] ?? 0),
            (int) ($s['uniqueImpressionsCount'] ?? 0), $rea + $com + $sha,
        ]);
        $n++;
    }

    // Rozpad reakcí podle typu (Fáze C) → li_reaction dimension řádky (socialMetadata), best-effort.
    try { allstat_linkedin_sync_post_reactions($pdo, $connection, $posts, $headers); }
    catch (Throwable $e) { error_log('AllStat LinkedIn reactions: ' . $e->getMessage()); }

    return $n;
}

/**
 * LinkedIn reakce enum → český label (dle socialMetadata reactionType, ověřeno z MS Learn).
 */
function allstat_linkedin_reaction_label(string $type): string
{
    static $m = [
        'LIKE' => 'To se mi líbí', 'PRAISE' => 'Gratuluji', 'CELEBRATION' => 'Gratuluji',
        'EMPATHY' => 'Super (láska)', 'APPRECIATION' => 'Podpora', 'INTEREST' => 'Zajímavé',
        'MAYBE' => 'Zaujalo mě', 'ENTERTAINMENT' => 'Zábavné',
    ];
    return $m[strtoupper($type)] ?? ucfirst(mb_strtolower($type));
}

/**
 * Rozpad reakcí příspěvků podle typu (Fáze C) → provider_metrics_daily (metric_key li_reaction, dimension =
 * typ reakce, metric_date = datum příspěvku, value = počet). socialMetadata vrací AKTUÁLNÍ součty reakcí per
 * typ (LIKE/PRAISE/EMPATHY/…); attribujeme je k datu publikace příspěvku, sečteme per den+typ. Read pak sečte
 * přes období. $posts = [postUrn => ['ms'=>...]]. Best-effort. Vrací počet zapsaných řádků.
 */
function allstat_linkedin_sync_post_reactions(PDO $pdo, array $connection, array $posts, array $headers): int
{
    $ids = array_keys($posts);
    if (!$ids) { return 0; }
    $tz = new DateTimeZone('Europe/Prague');
    $byDayType = []; // [Y-m-d][label] => count
    foreach (array_chunk($ids, 50) as $chunk) {
        $url = 'https://api.linkedin.com/rest/socialMetadata?ids=List(' . implode(',', array_map('rawurlencode', $chunk)) . ')';
        $resp = allstat_http_request('GET', $url, $headers, null, 60);
        $st = (int) ($resp['status'] ?? 0);
        if ($st !== 200) {
            error_log('AllStat LinkedIn socialMetadata: HTTP ' . $st . ' ' . substr((string) ($resp['body'] ?? ''), 0, 160));
            // 403 = appka nemá r_organization_social_feed, 429 = vyčerpán denní limit → další chunky
            // nemá smysl zkoušet (jinak by rozpad reakcí pálil API volání při každém syncu nadarmo).
            if ($st === 403 || $st === 429) { break; }
            continue;
        }
        foreach ($resp['json']['results'] ?? [] as $pid => $meta) {
            $ms = (int) ($posts[$pid]['ms'] ?? 0);
            if ($ms <= 0) { continue; }
            $date = (new DateTimeImmutable('@' . (int) ($ms / 1000)))->setTimezone($tz)->format('Y-m-d');
            foreach ($meta['reactionSummaries'] ?? [] as $type => $rs) {
                $cnt = (int) ($rs['count'] ?? 0);
                if ($cnt <= 0) { continue; }
                $label = allstat_linkedin_reaction_label((string) ($rs['reactionType'] ?? $type));
                $byDayType[$date][$label] = ($byDayType[$date][$label] ?? 0) + $cnt;
            }
        }
    }
    if (!$byDayType) { return 0; }
    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $n = 0;
    foreach ($byDayType as $date => $types) {
        foreach ($types as $label => $cnt) {
            if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, 'li_reaction', (float) $cnt, $label)) { $n++; }
        }
    }
    return $n;
}

/**
 * Kterému dni patří přehled Clarity za posledních 24 hodin: tomu, do kterého spadá jeho větší část. Druhá hodnota je
 * vzdálenost stažení od konce toho dne v sekundách (0 = přehled pokrývá přesně celý den, čím víc, tím hůř).
 *
 * @return array{0: string, 1: int}
 */
function allstat_clarity_day(DateTimeImmutable $now): array
{
    $day = $now->modify('-12 hours')->setTime(0, 0);

    return [$day->format('Y-m-d'), abs($day->modify('+1 day')->getTimestamp() - $now->getTimestamp())];
}

/** Zapamatuje si, jak přesně je den uložený, aby ho horší přehled nepřepsal. */
function allstat_clarity_remember_day(PDO $pdo, int $connectionId, string $date, int $distance): void
{
    $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute(['clarity.day.' . $connectionId, (string) json_encode(['date' => $date, 'distance' => $distance])]);
}

/**
 * Microsoft Clarity – API token (Bearer). The export API only returns a rolling aggregate of the
 * last 1-3 days (no per-day breakdown, no history, 10 req/day). So we pull a single 24h window and
 * stamp it on the sync day; the daily cron then accumulates a clean day-by-day series going forward
 * (24h snapshots; allstat_clarity_day() decides which day each one belongs to).
 * Historical days can never be fetched retroactively – use GA4 for traffic history.
 */
function allstat_engine_clarity(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe, ?DateTimeImmutable $now = null): array
{
    $base = rtrim((string) ($connection['api_base_url'] ?: 'https://www.clarity.ms/export-data/api'), '/');
    $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];

    // One insights call (last 24h, optional single dimension). Throws on non-200, so the base call
    // surfaces 429/auth errors; dimension calls are wrapped by the caller so they degrade gracefully.
    $fetch = static function (?string $dimension) use ($base, $headers): array {
        $url = $base . '/v1/project-live-insights?numOfDays=1' . ($dimension ? '&dimension1=' . urlencode($dimension) : '');
        $resp = allstat_http_request('GET', $url, $headers, null, ALLSTAT_CLARITY_TIMEOUT);
        if ($resp['status'] === 429) {
            throw new RuntimeException('Clarity: vyčerpán denní limit API (HTTP 429 – max 10 callů/den/projekt). Zkus to zítra; backfill u Clarity nespouštěj.');
        }
        if ($resp['status'] === 0) {
            throw new RuntimeException('Clarity API: ' . allstat_http_transport_detail($resp));
        }
        $gateway = allstat_clarity_gateway_message($resp);
        if ($gateway !== null) {
            throw new RuntimeException('Clarity API ' . $gateway);
        }
        if ($resp['status'] !== 200) {
            throw new RuntimeException('Clarity API HTTP ' . $resp['status'] . ': ' . substr($resp['body'], 0, 180));
        }
        return $resp['json'] ?? [];
    };

    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];

    // Den se řídí časem stažení, ne $endDate: přehled o půlnoci je celý včerejšek. Běh později v noci nebo dopoledne
    // má z včerejška míň, proto přesnější uložený přehled nepřepíše a denní limit API nečerpá.
    [$date, $distance] = allstat_clarity_day($now ?? new DateTimeImmutable('now'));
    $saved = $pdo->prepare('SELECT setting_value FROM allstat_settings WHERE setting_key = ?');
    $saved->execute(['clarity.day.' . $connectionId]);
    $saved = json_decode((string) $saved->fetchColumn(), true) ?: [];
    if (($saved['date'] ?? '') === $date && (int) ($saved['distance'] ?? PHP_INT_MAX) < $distance) {
        return ['rows' => 0, 'summary' => sprintf('Clarity %s: den už je uložený přesněji, dnešní data se stáhnou od poledne', $date)];
    }

    // 1) Volání bez dimenze vrací celý přehled: návštěvy, čas zapojení, scroll, frustrační signály (rage/dead
    //    clicks…) i rozpady (prohlížeč, zařízení, OS, země, nejnavštěvovanější stránky). Dřív se z něj brala
    //    jen Traffic a zbytek se zahazoval. Klíče navazují na CSV import (active_time, scroll_depth…).
    $rows = [];
    $put = static function (string $key, float $value, string $dimension = '') use (&$rows): void {
        $rows[] = [$key, $value, $dimension];
    };
    $parsed = allstat_clarity_store_insights($fetch(null), $put);
    $sessions = $parsed['sessions'];
    $bots = $parsed['bot_sessions'];

    // 2) Best-effort rozpad podle zdroje (referrer), stejné klíče a dimenze jako CSV import. Stránky už dodá
    //    PopularPages z prvního volání, takže se šetří denní limit (10 volání na projekt). Chyba jen přeskočí rozpad.
    $failed = '';
    foreach (['Source' => 'referrer'] as $apiDimension => $localKey) {
        try {
            foreach ($fetch($apiDimension) as $metric) {
                if (($metric['metricName'] ?? '') !== 'Traffic') { continue; }
                foreach ($metric['information'] ?? [] as $info) {
                    $name = $info[$apiDimension] ?? null;
                    $value = $info['totalSessionCount'] ?? null;
                    if (is_string($name) && $name !== '' && is_numeric($value)) {
                        $put($localKey, (float) $value, $name);
                    }
                }
            }
        } catch (Throwable) {
            // dimension unsupported / quota reached – keep what we already stored.
            $failed = '; odkazující weby se nepodařilo stáhnout';
        }
    }

    // 3) Uložit najednou. Rozpady se nahrazují celé: stránka nebo odkaz jen z dřívějšího přehledu téhož dne by v něm
    //    jinak zůstaly, i když patří ke dni předchozímu.
    $written = 0;
    $pdo->beginTransaction();
    try {
        $clear = $pdo->prepare("DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key = ? AND dimension <> ''");
        foreach (array_unique(array_column(array_filter($rows, static fn (array $r): bool => $r[2] !== ''), 0)) as $key) {
            $clear->execute([$domainId, $connectionId, $date, $key]);
        }
        $stmt = allstat_pm_statement($pdo);
        $dimStmt = allstat_pm_statement($pdo, true);
        foreach ($rows as [$key, $value, $dimension]) {
            if (allstat_pm_put($dimension === '' ? $stmt : $dimStmt, $domainId, $sourceId, $connectionId, $date, $key, $value, $dimension)) { $written++; }
        }
        if ($written > 0) { allstat_clarity_remember_day($pdo, $connectionId, $date, $distance); }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    return ['rows' => $written, 'summary' => sprintf('Clarity %s: %s sessions, %s bot_sessions, %d metrik%s + rozpady (posledních 24 h, denně se akumuluje)%s', $date, $sessions ?? '0', $bots ?? '0', count($parsed['keys']),
        $parsed['unknown'] ? '; neznámé: ' . implode(', ', array_slice($parsed['unknown'], 0, 6)) : '', $failed)];
}

/**
 * Rozbor odpovědi Clarity project-live-insights (volání bez dimenze) → skalární metriky a rozpady přes $put(key, value, dimension).
 * Tvar podle dokumentace a reálné odpovědi: [{metricName, information: [{…}]}], čísla často jako řetězce.
 * Vrací sessions/bot_sessions, seznam uložených klíčů a neznámé metricName (pro poznámku v logu synchronizace).
 *
 * @return array{sessions: ?float, bot_sessions: ?float, keys: list<string>, unknown: list<string>}
 */
function allstat_clarity_store_insights(array $response, callable $put): array
{
    $num = static fn ($v): ?float => is_numeric($v) ? (float) $v : null;
    $keys = [];
    $unknown = [];
    $sessions = null;
    $bots = null;
    $scalar = static function (string $key, ?float $value) use ($put, &$keys): void {
        if ($value !== null) { $put($key, $value); $keys[$key] = true; }
    };
    // Frustrační signály: podíl relací se signálem (%) a celkový počet (subTotal).
    $frustration = [
        'DeadClickCount' => 'dead_clicks', 'RageClickCount' => 'rage_clicks', 'QuickbackClick' => 'quickbacks',
        'ExcessiveScroll' => 'excessive_scroll', 'ScriptErrorCount' => 'script_errors', 'ErrorClickCount' => 'error_clicks',
    ];
    // Rozpady: název metriky → [lokální klíč, pole s názvem, pole s počtem].
    $breakdowns = [
        'Browser' => ['browser', 'name', 'sessionsCount'], 'Device' => ['device', 'name', 'sessionsCount'],
        'OS' => ['os', 'name', 'sessionsCount'], 'Country' => ['country', 'name', 'sessionsCount'],
        'PopularPages' => ['page', 'url', 'visitsCount'],
    ];

    foreach ($response as $metric) {
        if (!is_array($metric)) { continue; }
        $name = (string) ($metric['metricName'] ?? '');
        $info = is_array($metric['information'] ?? null) ? $metric['information'] : [];
        $first = is_array($info[0] ?? null) ? $info[0] : [];
        if ($name === 'Traffic') {
            foreach ($info as $row) {
                if (($v = $num($row['totalSessionCount'] ?? null)) !== null) { $sessions = ($sessions ?? 0) + $v; }
                if (($v = $num($row['totalBotSessionCount'] ?? null)) !== null) { $bots = ($bots ?? 0) + $v; }
            }
            $scalar('sessions', $sessions);
            $scalar('bot_sessions', $bots);
            $scalar('distinct_users', $num($first['distinctUserCount'] ?? $first['distantUserCount'] ?? null));
            $scalar('pages_per_session', $num($first['pagesPerSessionPercentage'] ?? $first['PagesPerSessionPercentage'] ?? null));
        } elseif ($name === 'EngagementTime') {
            $scalar('active_time', $num($first['activeTime'] ?? null));
            $scalar('total_time', $num($first['totalTime'] ?? null));
        } elseif ($name === 'ScrollDepth') {
            $scalar('scroll_depth', $num($first['averageScrollDepth'] ?? null));
        } elseif (isset($frustration[$name])) {
            $scalar($frustration[$name] . '_pct', $num($first['sessionsWithMetricPercentage'] ?? null));
            $scalar($frustration[$name], $num($first['subTotal'] ?? null));
        } elseif (isset($breakdowns[$name])) {
            [$key, $nameField, $countField] = $breakdowns[$name];
            foreach ($info as $row) {
                $dim = trim((string) ($row[$nameField] ?? ''));
                if ($dim !== '' && ($v = $num($row[$countField] ?? null)) !== null) {
                    $put($key, $v, mb_substr($dim, 0, 250));
                    $keys[$key] = true;
                }
            }
        } elseif ($name !== '' && !in_array($name, ['PageTitle', 'ReferrerUrl'], true)) {
            $unknown[] = $name;
        }
    }

    return ['sessions' => $sessions, 'bot_sessions' => $bots, 'keys' => array_keys($keys), 'unknown' => $unknown];
}

/**
 * Google Ads API (GAQL searchStream, verze ALLSTAT_GOOGLE_ADS_API_VERSION v oauth.php). Stačí OAuth token,
 * developer token se od 9. 9. 2026 nepoužívá (přístup určuje Google Cloud projekt OAuth klienta).
 */
function allstat_engine_google_ads(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $customerId = preg_replace('/[^0-9]/', '', (string) ($connection['property_id'] ?? ''));
    if ($customerId === '') {
        throw new RuntimeException('Google Ads: vyplň Property ID (Customer ID bez pomlček).');
    }

    $gaql = "SELECT segments.date, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions, metrics.conversions_value "
        . "FROM customer WHERE segments.date BETWEEN '" . $startDate . "' AND '" . $endDate . "'";
    $resp = allstat_http_request(
        'POST',
        allstat_google_ads_url($connection, 'customers/' . $customerId . '/googleAds:searchStream'),
        allstat_google_ads_headers($connection, $token),
        json_encode(['query' => $gaql]),
        60
    );
    if ($resp['status'] !== 200) {
        throw new RuntimeException(allstat_explain_google_ads_error($resp));
    }

    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $written = 0;
    $accountImpressions = [];
    // searchStream returns an array of batches, each with results[] (int64 metriky chodí jako string).
    $batches = is_array($resp['json']) ? $resp['json'] : [];
    if (isset($batches['results'])) { $batches = [$batches]; }
    foreach ($batches as $batch) {
        foreach ($batch['results'] ?? [] as $row) {
            $date = (string) ($row['segments']['date'] ?? '');
            $m = $row['metrics'] ?? [];
            $map = [
                'impressions' => (float) ($m['impressions'] ?? 0),
                'clicks' => (float) ($m['clicks'] ?? 0),
                'cost' => isset($m['costMicros']) ? ((float) $m['costMicros']) / 1_000_000 : 0,
                'conversions' => (float) ($m['conversions'] ?? 0),
                'conversion_value' => (float) ($m['conversionsValue'] ?? 0),
            ];
            foreach ($map as $key => $value) {
                if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $key, $value)) { $written++; }
            }
            $accountImpressions[$date] = $map['impressions'];
        }
    }

    // Kampaně po dnech (klíče campaign_*, název kampaně v dimension). Jen dny se zobrazením, ať je řádků málo.
    // Best-effort: chyba rozpadu nesmí shodit souhrn účtu, který už je uložený.
    $campaignRows = 0;
    $campaignNote = '';
    try {
        $cq = "SELECT campaign.name, segments.date, metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions, metrics.conversions_value "
            . "FROM campaign WHERE segments.date BETWEEN '" . $startDate . "' AND '" . $endDate . "' AND metrics.impressions > 0";
        $cresp = allstat_http_request(
            'POST',
            allstat_google_ads_url($connection, 'customers/' . $customerId . '/googleAds:searchStream'),
            allstat_google_ads_headers($connection, $token),
            json_encode(['query' => $cq]),
            60
        );
        if ($cresp['status'] === 200) {
            $days = [];
            allstat_google_ads_store_campaigns(is_array($cresp['json']) ? $cresp['json'] : [], static function (string $date, string $key, float $value, string $name) use (&$days): bool {
                $days[$date][$name][$key] = $value;
                return true;
            });
            $campaignRows = allstat_ads_breakdown_store($pdo, $connection, $days, ['campaign_impressions', 'campaign_clicks', 'campaign_cost', 'campaign_conversions', 'campaign_value'], 'campaign_impressions', $accountImpressions);
            $written += $campaignRows;
        } else {
            $campaignNote = '; kampaně HTTP ' . $cresp['status'];
        }
    } catch (Throwable $e) {
        $campaignNote = '; kampaně: ' . mb_substr($e->getMessage(), 0, 60);
    }

    // Měna účtu (customer.currency_code) pro Růst kanálů a Reklamu napříč platformami. Best-effort.
    try {
        $mresp = allstat_http_request(
            'POST',
            allstat_google_ads_url($connection, 'customers/' . $customerId . '/googleAds:searchStream'),
            allstat_google_ads_headers($connection, $token),
            json_encode(['query' => 'SELECT customer.currency_code FROM customer LIMIT 1']),
            30
        );
        if ($mresp['status'] === 200) {
            allstat_ads_save_currency($pdo, 'google_ads', $connectionId, (string) ($mresp['json'][0]['results'][0]['customer']['currencyCode'] ?? ''));
        }
    } catch (Throwable) { /* měna je bonus */ }

    return ['rows' => $written, 'summary' => sprintf('%d metrik, %d řádků kampaní%s (%s → %s)', $written - $campaignRows, $campaignRows, $campaignNote, $startDate, $endDate)];
}

/** Uloží měnu reklamního účtu (ISO 4217) jako <provider>.currency.<napojení>; čte ji allstat_ads_currency(). */
function allstat_ads_save_currency(PDO $pdo, string $providerKey, int $connectionId, string $currency): void
{
    $currency = strtoupper(trim($currency));
    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        return;
    }
    $pdo->prepare('INSERT INTO allstat_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute([$providerKey . '.currency.' . $connectionId, $currency]);
}

/**
 * Řádky kampaní z odpovědi searchStream (pole dávek s results[]) → $put(datum, klíč, hodnota, název kampaně).
 * Vrací počet uložených hodnot. Oddělené od HTTP, ať jde ověřit na vzorové odpovědi bez volání API.
 */
function allstat_google_ads_store_campaigns(array $batches, callable $put): int
{
    if (isset($batches['results'])) { $batches = [$batches]; }
    // Sečíst po (den, název): dvě kampaně se stejným názvem by se jinak v jednom řádku přepsaly.
    $agg = [];
    foreach ($batches as $batch) {
        foreach (($batch['results'] ?? []) as $row) {
            $date = (string) ($row['segments']['date'] ?? '');
            $name = mb_substr(trim((string) ($row['campaign']['name'] ?? '')), 0, 120);
            if ($name === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { continue; }
            $m = $row['metrics'] ?? [];
            $values = [
                'campaign_impressions' => (float) ($m['impressions'] ?? 0),
                'campaign_clicks' => (float) ($m['clicks'] ?? 0),
                'campaign_cost' => isset($m['costMicros']) ? ((float) $m['costMicros']) / 1_000_000 : 0.0,
                'campaign_conversions' => (float) ($m['conversions'] ?? 0),
                'campaign_value' => (float) ($m['conversionsValue'] ?? 0),
            ];
            foreach ($values as $key => $value) {
                $agg[$date][$name][$key] = ($agg[$date][$name][$key] ?? 0.0) + $value;
            }
        }
    }
    $written = 0;
    foreach ($agg as $date => $byName) {
        foreach ($byName as $name => $values) {
            foreach ($values as $key => $value) {
                if ($put((string) $date, $key, $value, (string) $name)) { $written++; }
            }
        }
    }

    return $written;
}

/**
 * Seznam Webmaster (reporter.seznam.cz/wm-api) – organic INDEXATION status for Seznam.cz search (NOT
 * clicks/queries; this API doesn't expose those). One GET /web/documents-history?key= returns the full
 * daily history as [{date, counts:{indexed, content, downloaded, error, redirected, doc_count}}], so a
 * single call backfills everything; we store only the days inside the requested [start,end] window. The
 * key is per-web and IS the access token (supports_oauth=0 → token = decrypted access_token_enc).
 */
function allstat_engine_seznam_wmt(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $base = rtrim((string) ($connection['api_base_url'] ?: 'https://reporter.seznam.cz/wm-api'), '/');
    $url = $base . '/web/documents-history?key=' . urlencode($token);
    $resp = allstat_http_request('GET', $url, ['Accept' => 'application/json'], null, 60);
    // 204 = klíč platí, ale Seznam pro web zatím nemá historii indexace (čerstvě ověřený web). Není to chyba.
    if ($resp['status'] === 204) {
        return ['rows' => 0, 'summary' => 'Seznam zatím nemá pro web žádná data o indexaci (nově ověřený web se naplní během několika dní).'];
    }
    if ($resp['status'] !== 200) {
        throw new RuntimeException('Seznam Webmaster API HTTP ' . $resp['status'] . ': ' . substr($resp['body'], 0, 180));
    }
    $history = $resp['json'] ?? [];
    if (!is_array($history)) {
        throw new RuntimeException('Seznam Webmaster: neočekávaná odpověď API (čekáno pole historie indexace).');
    }

    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $keys = ['indexed', 'content', 'downloaded', 'error', 'redirected', 'doc_count'];
    $written = 0;
    foreach ($history as $row) {
        $date = (string) ($row['date'] ?? '');
        if ($date < $startDate || $date > $endDate) { continue; } // respect the sync window (date strings sort lexically)
        $counts = is_array($row['counts'] ?? null) ? $row['counts'] : [];
        foreach ($keys as $k) {
            if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $k, (float) ($counts[$k] ?? 0))) { $written++; }
        }
    }

    return ['rows' => $written, 'summary' => sprintf('%d záznamů indexace (%s → %s)', $written, $startDate, $endDate)];
}

/**
 * YouTube kanál = YouTube Data API v3 + YouTube Analytics API v2 (jeden Google OAuth token s oběma scopes).
 *
 *  - channels.list (mine=true, nebo id=UC… z Property ID) → snapshot kanálu K DNEŠKU: followers_total
 *    (odběratelé), views_total, videos_total; + uploads playlist a název kanálu (doplní account_label).
 *  - Analytics reports?dimensions=day za [start,end] → denní views / watch_time_min / avg_view_duration /
 *    likes / comments / shares / new_follows (subscribersGained) / unfollows (subscribersLost). Backfill-able.
 *  - Analytics dimensions=day,insightTrafficSourceType → `traffic_source` dimension řádky per den (sčitatelné).
 *  - JEN u aktuálního syncu (endDate ≥ dnes−2): geografie `geo_country` (views, posledních 90 dní) a
 *    demografie `viewer_age` / `viewer_gender` (viewerPercentage, 90 dní) jako snapshot k dnešku – tyhle
 *    reporty nemají denní dimenzi, takže se čtou jako „stav k datu" (viz allstat_get_youtube_audience).
 *  - Videa: uploads playlist → videos.list (veřejné statistiky, délka, stav) + Analytics dimensions=video
 *    (sledovaný čas, Ø doba a % zhlédnutí, sdílení, odběratelé z videa; celoživotně) → social_posts
 *    (network='youtube', post_type='video', metric_date = datum publikace, hodnoty = celoživotní stav
 *    jako u FB/IG příspěvků). Soukromá videa se přeskakují.
 *
 * Kvóta Data API (10 000 jednotek/den): channels 1 + playlistItems 1/50 videí + videos 1/50 videí → jeden
 * sync stojí řádově desítky jednotek. Analytics API se počítá na dotazy, tady 3–6 dotazů na sync.
 */
function allstat_engine_youtube(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    $analyticsBase = rtrim((string) ($connection['api_base_url'] ?: 'https://youtubeanalytics.googleapis.com'), '/');
    // Data API má pevnou adresu. Dřív šla přebít v config_json (data_api_base) bez kontroly hostu, takže
    // administrátor mohl poslat Bearer token kamkoli, i na http:// do vnitřní sítě.
    $dataBase = 'https://www.googleapis.com/youtube/v3';
    $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    $tz = new DateTimeZone('Europe/Prague');
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $isCurrent = $endDate >= (new DateTimeImmutable('today', $tz))->modify('-2 days')->format('Y-m-d');

    $dataGet = static function (string $resource, array $params) use ($dataBase, $headers): array {
        $resp = allstat_http_request('GET', $dataBase . '/' . $resource . '?' . http_build_query($params), $headers, null, 60);
        if ($resp['status'] !== 200 || !is_array($resp['json'])) {
            throw new RuntimeException('YouTube Data API ' . $resource . ': ' . allstat_explain_youtube_error($resp));
        }
        return $resp['json'];
    };
    // Analytics: výsledek je tabulka columnHeaders + rows → převést na řádky klíčované názvem sloupce.
    $analytics = static function (array $params) use ($analyticsBase, $headers): array {
        $resp = allstat_http_request('GET', $analyticsBase . '/v2/reports?' . http_build_query($params), $headers, null, 60);
        if ($resp['status'] !== 200 || !is_array($resp['json'])) {
            throw new RuntimeException('YouTube Analytics: ' . allstat_explain_youtube_error($resp));
        }
        $cols = array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), $resp['json']['columnHeaders'] ?? []);
        $rows = [];
        foreach ($resp['json']['rows'] ?? [] as $r) {
            if (is_array($r) && count($r) === count($cols)) { $rows[] = array_combine($cols, $r); }
        }
        return $rows;
    };

    // 1) Kanál (snapshot + uploads playlist).
    $channelId = trim((string) ($connection['property_id'] ?? ''));
    $chanResp = $dataGet('channels', ['part' => 'snippet,statistics,contentDetails'] + ($channelId !== '' ? ['id' => $channelId] : ['mine' => 'true']));
    $chan = $chanResp['items'][0] ?? null;
    if (!is_array($chan)) {
        throw new RuntimeException($channelId !== ''
            ? 'YouTube: kanál s ID "' . $channelId . '" neexistuje nebo k němu účet nemá přístup.'
            : 'YouTube: autorizovaný Google účet nemá žádný kanál. Spusť OAuth znovu účtem značky s kanálem, nebo vyplň ID kanálu.');
    }
    $channelId = (string) ($chan['id'] ?? $channelId);
    $uploads = (string) ($chan['contentDetails']['relatedPlaylists']['uploads'] ?? '');
    $title = trim((string) ($chan['snippet']['title'] ?? ''));
    if ($title !== '') {
        // Název kanálu jako popisek napojení (picker „Zdroj dat" ho ukazuje místo generického „YouTube").
        $pdo->prepare("UPDATE domain_sources SET account_label = ? WHERE id = ? AND (account_label IS NULL OR account_label = '')")
            ->execute([mb_substr($title, 0, 190), (int) $connection['id']]);
    }
    $ids = 'channel==' . (trim((string) ($connection['property_id'] ?? '')) !== '' ? $channelId : 'MINE');

    $stmt = allstat_pm_statement($pdo);
    $domainId = (int) $connection['domain_id'];
    $sourceId = (int) $connection['source_id'];
    $connectionId = (int) $connection['id'];
    $written = 0;
    $st = $chan['statistics'] ?? [];
    foreach (['followers_total' => 'subscriberCount', 'views_total' => 'viewCount', 'videos_total' => 'videoCount'] as $key => $field) {
        if (isset($st[$field]) && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $today, $key, (float) $st[$field])) { $written++; }
    }

    // 2) Denní metriky kanálu za okno.
    $metricMap = (array) ($recipe['metrics'] ?? []);
    $rows = $analytics(['ids' => $ids, 'startDate' => $startDate, 'endDate' => $endDate, 'dimensions' => 'day',
        'metrics' => implode(',', array_keys($metricMap)), 'sort' => 'day']);
    $days = 0;
    foreach ($rows as $r) {
        $date = (string) ($r['day'] ?? '');
        foreach ($metricMap as $api => $local) {
            if (isset($r[$api]) && allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $date, $local, (float) $r[$api])) { $written++; }
        }
        $days++;
    }

    // 3) Zdroje návštěvnosti per den (best-effort: hlavní sync kvůli tomu nespadne).
    $trafficRows = 0;
    try {
        $rows = $analytics(['ids' => $ids, 'startDate' => $startDate, 'endDate' => $endDate,
            'dimensions' => 'day,insightTrafficSourceType', 'metrics' => 'views', 'sort' => 'day']);
        foreach ($rows as $r) {
            $dim = (string) ($r['insightTrafficSourceType'] ?? '');
            if ($dim === '') { continue; }
            if (allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, (string) ($r['day'] ?? ''), 'traffic_source', (float) ($r['views'] ?? 0), $dim)) { $trafficRows++; }
        }
    } catch (Throwable $e) {
        error_log('AllStat YouTube traffic sources: ' . $e->getMessage());
    }

    // 4) Geografie + demografie: snapshot k dnešku za posledních 90 dní (reporty nemají denní dimenzi).
    if ($isCurrent) {
        $snapStart = (new DateTimeImmutable('today', $tz))->modify('-90 days')->format('Y-m-d');
        try {
            $rows = $analytics(['ids' => $ids, 'startDate' => $snapStart, 'endDate' => $today, 'dimensions' => 'country',
                'metrics' => 'views', 'sort' => '-views', 'maxResults' => 25]);
            foreach ($rows as $r) {
                $c = (string) ($r['country'] ?? '');
                if ($c !== '') { allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $today, 'geo_country', (float) ($r['views'] ?? 0), $c); }
            }
        } catch (Throwable $e) {
            error_log('AllStat YouTube geography: ' . $e->getMessage());
        }
        try {
            $rows = $analytics(['ids' => $ids, 'startDate' => $snapStart, 'endDate' => $today, 'dimensions' => 'ageGroup,gender', 'metrics' => 'viewerPercentage']);
            $age = [];
            $gender = [];
            foreach ($rows as $r) {
                $pct = (float) ($r['viewerPercentage'] ?? 0);
                $age[(string) ($r['ageGroup'] ?? '')] = ($age[(string) ($r['ageGroup'] ?? '')] ?? 0) + $pct;
                $gender[(string) ($r['gender'] ?? '')] = ($gender[(string) ($r['gender'] ?? '')] ?? 0) + $pct;
            }
            foreach ($age as $dim => $val) { if ($dim !== '') { allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $today, 'viewer_age', round($val, 2), $dim); } }
            foreach ($gender as $dim => $val) { if ($dim !== '') { allstat_pm_put($stmt, $domainId, $sourceId, $connectionId, $today, 'viewer_gender', round($val, 2), $dim); } }
        } catch (Throwable $e) {
            error_log('AllStat YouTube demographics: ' . $e->getMessage());
        }
    }

    // 5) Videa (celý seznam nahraných videí, strop 1 000; hodnoty = celoživotní stav). Jen u aktuálního
    //    syncu: backfill jede po měsíčních chuncích a videa jsou vždy „stav teď", nemá smysl je tahat 16×.
    $videos = 0;
    $playlists = 0;
    if ($uploads !== '' && $isCurrent) {
        $videos = allstat_youtube_sync_videos($pdo, $connection, $uploads, $ids, $dataGet, $analytics, $tz);
        // Playlisty = kategorie kanálu (Motivační videa, Žijeme regionem…); best-effort.
        try {
            $playlists = allstat_youtube_sync_playlists($pdo, $connection, $channelId, trim((string) ($connection['property_id'] ?? '')) === '', $uploads, $dataGet);
        } catch (Throwable $e) {
            error_log('AllStat YouTube playlists: ' . $e->getMessage());
        }
    }

    return [
        'rows' => $written,
        'summary' => sprintf('%d dní, %d metrik, %d řádků zdrojů návštěvnosti, %d videí, %d playlistů (%s → %s)', $days, $written, $trafficRows, $videos, $playlists, $startDate, $endDate),
    ];
}

/**
 * ISO 8601 délka videa (PT1H2M3S) → sekundy.
 */
function allstat_youtube_duration_seconds(string $iso): int
{
    if (!preg_match('/^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', $iso, $m)) {
        return 0;
    }
    return (int) ($m[1] ?? 0) * 86400 + (int) ($m[2] ?? 0) * 3600 + (int) ($m[3] ?? 0) * 60 + (int) ($m[4] ?? 0);
}

/**
 * Videa kanálu → social_posts. $dataGet / $analytics = klienti z allstat_engine_youtube.
 * Vrací počet zapsaných videí.
 */
function allstat_youtube_sync_videos(PDO $pdo, array $connection, string $uploadsPlaylist, string $ids, callable $dataGet, callable $analytics, DateTimeZone $tz): int
{
    // a) ID všech nahraných videí (playlist je řazený od nejnovějšího; strop 20 stránek = 1 000 videí).
    $videoIds = [];
    $pageToken = '';
    for ($page = 0; $page < 20; $page++) {
        $params = ['part' => 'contentDetails', 'playlistId' => $uploadsPlaylist, 'maxResults' => 50];
        if ($pageToken !== '') { $params['pageToken'] = $pageToken; }
        $list = $dataGet('playlistItems', $params);
        foreach ($list['items'] ?? [] as $it) {
            $vid = (string) ($it['contentDetails']['videoId'] ?? '');
            if ($vid !== '') { $videoIds[$vid] = true; }
        }
        $pageToken = (string) ($list['nextPageToken'] ?? '');
        if ($pageToken === '') { break; }
    }
    $videoIds = array_keys($videoIds);
    if (!$videoIds) { return 0; }

    // b) Veřejné statistiky + metadata (po 50).
    $meta = [];
    foreach (array_chunk($videoIds, 50) as $chunk) {
        $resp = $dataGet('videos', ['part' => 'snippet,statistics,contentDetails,status,liveStreamingDetails', 'id' => implode(',', $chunk)]);
        foreach ($resp['items'] ?? [] as $v) {
            $vid = (string) ($v['id'] ?? '');
            if ($vid === '' || (string) ($v['status']['privacyStatus'] ?? 'public') === 'private') { continue; }
            $dur = allstat_youtube_duration_seconds((string) ($v['contentDetails']['duration'] ?? ''));
            $isLive = !empty($v['liveStreamingDetails']['actualStartTime']) || (string) ($v['snippet']['liveBroadcastContent'] ?? 'none') !== 'none';
            $meta[$vid] = [
                'title' => (string) ($v['snippet']['title'] ?? ''),
                'published' => (string) ($v['snippet']['publishedAt'] ?? ''),
                'thumb' => (string) ($v['snippet']['thumbnails']['medium']['url'] ?? $v['snippet']['thumbnails']['default']['url'] ?? ''),
                'duration' => $dur,
                // Shorts YouTube API neoznačuje; ≤ 60 s bereme jako short (konzervativně, Shorts smí mít až 3 min).
                'format' => $isLive ? 'live' : ($dur > 0 && $dur <= 60 ? 'short' : 'video'),
                'privacy' => (string) ($v['status']['privacyStatus'] ?? 'public'),
                'views' => (int) ($v['statistics']['viewCount'] ?? 0),
                'likes' => (int) ($v['statistics']['likeCount'] ?? 0),
                'comments' => (int) ($v['statistics']['commentCount'] ?? 0),
            ];
        }
    }
    if (!$meta) { return 0; }

    // c) Analytics per video (celoživotně; best-effort, po 200 ID = strop maxResults pro dimension=video).
    $an = [];
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    foreach (array_chunk(array_keys($meta), 200) as $chunk) {
        try {
            $rows = $analytics(['ids' => $ids, 'startDate' => '2005-01-01', 'endDate' => $today, 'dimensions' => 'video',
                'filters' => 'video==' . implode(',', $chunk),
                'metrics' => 'views,estimatedMinutesWatched,averageViewDuration,averageViewPercentage,shares,subscribersGained',
                'sort' => '-views', 'maxResults' => 200]);
            foreach ($rows as $r) {
                $vid = (string) ($r['video'] ?? '');
                if ($vid !== '') { $an[$vid] = $r; }
            }
        } catch (Throwable $e) {
            error_log('AllStat YouTube video analytics: ' . $e->getMessage());
        }
    }

    // Video, ke kterému Analytics nic nevrátilo, si nechá uložené sdílení, dobu sledování a podrobnosti.
    $upsert = static fn (bool $withAnalytics): PDOStatement => $pdo->prepare("INSERT INTO social_posts
        (domain_id, connection_id, metric_date, published_at, network, post_type, post_format, post_id, message, permalink,
         reactions, comments, shares, impressions, video_views, watch_time_sec, plays, engagement, stats_json, updated_at)
        VALUES (?, ?, ?, ?, 'youtube', 'video', ?, ?, ?, ?,  ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE metric_date=VALUES(metric_date), published_at=VALUES(published_at), post_format=VALUES(post_format),
          message=VALUES(message), permalink=VALUES(permalink),
          engagement=" . implode(' + ', array_map('allstat_post_keep_sql', ['reactions', 'comments', 'shares'])) . ',
          ' . implode(', ', array_map(static fn (string $c): string => $c . '=' . allstat_post_keep_sql($c), ['reactions', 'comments', 'shares', 'impressions', 'video_views', 'plays', 'watch_time_sec']))
          . ($withAnalytics ? ', stats_json=VALUES(stats_json)' : '') . ', updated_at=NOW()');
    $stmt = $upsert(true);
    $keepStmt = $upsert(false);
    $domainId = (int) $connection['domain_id'];
    $connectionId = (int) $connection['id'];
    // Videa starší než retence metrik nezapisovat: noční údržba maže social_posts podle metric_date (= datum
    // publikace) a další sync by je zas vracel, zbytečné přepisování dokola.
    $retentionDays = 1095;
    try {
        $row = allstat_fetch_one($pdo, "SELECT setting_value FROM allstat_settings WHERE setting_key = 'storage.metric_retention_days'");
        if ($row && (int) $row['setting_value'] > 0) { $retentionDays = max(30, min(3650, (int) $row['setting_value'])); }
    } catch (Throwable) { /* výchozí retence */ }
    $cutoff = (new DateTimeImmutable('today', $tz))->modify('-' . $retentionDays . ' days')->format('Y-m-d');
    $n = 0;
    foreach ($meta as $vid => $m) {
        $pub = allstat_meta_local_time($m['published'], $tz);
        if ($pub['date'] === '' || $pub['date'] < $cutoff) { continue; }
        $a = $an[$vid] ?? [];
        $shares = (int) ($a['shares'] ?? 0);
        $watchSec = (int) round((float) ($a['estimatedMinutesWatched'] ?? 0) * 60);
        $stats = [
            'dur' => (int) $m['duration'],
            'avg_sec' => (int) round((float) ($a['averageViewDuration'] ?? 0)),
            'avg_pct' => round((float) ($a['averageViewPercentage'] ?? 0), 1),
            'subs' => (int) ($a['subscribersGained'] ?? 0),
            'an_views' => (int) ($a['views'] ?? 0),
            'privacy' => $m['privacy'],
            'thumb' => $m['thumb'],
        ];
        (isset($an[$vid]) ? $stmt : $keepStmt)->execute([
            $domainId, $connectionId, $pub['date'], $pub['dt'],
            $m['format'], mb_substr($vid, 0, 150), mb_substr($m['title'], 0, 500), 'https://www.youtube.com/watch?v=' . $vid,
            $m['likes'], $m['comments'], $shares, $m['views'], $m['views'], $watchSec, $m['views'],
            $m['likes'] + $m['comments'] + $shares, mb_substr(json_encode($stats, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 0, 500),
        ]);
        $n++;
    }

    return $n;
}

/**
 * Playlisty kanálu → social_collections (playlist = kolekce, video = post_id). Načte všechny playlisty kanálu
 * (mine=true u autorizovaného kanálu, jinak channelId=) a jejich položky; cizí videa (z jiných kanálů) se
 * nepřebírají, uploads playlist se přeskakuje. Membership se přepíše celá (DELETE + INSERT v transakci).
 * Vrací počet playlistů.
 */
function allstat_youtube_sync_playlists(PDO $pdo, array $connection, string $channelId, bool $useMine, string $uploadsPlaylist, callable $dataGet): int
{
    $connectionId = (int) $connection['id'];
    $playlists = [];
    $pageToken = '';
    for ($page = 0; $page < 10; $page++) {
        $params = ['part' => 'snippet,contentDetails', 'maxResults' => 50] + ($useMine ? ['mine' => 'true'] : ['channelId' => $channelId]);
        if ($pageToken !== '') { $params['pageToken'] = $pageToken; }
        $list = $dataGet('playlists', $params);
        foreach ($list['items'] ?? [] as $it) {
            $pid = (string) ($it['id'] ?? '');
            if ($pid === '' || $pid === $uploadsPlaylist) { continue; }
            $playlists[$pid] = ['title' => trim((string) ($it['snippet']['title'] ?? '')) ?: $pid, 'count' => (int) ($it['contentDetails']['itemCount'] ?? 0)];
        }
        $pageToken = (string) ($list['nextPageToken'] ?? '');
        if ($pageToken === '') { break; }
    }

    // Videa kanálu (jen ta, která máme v social_posts) – cizí videa v playlistech ignorovat.
    $own = [];
    foreach (allstat_fetch_all($pdo, "SELECT post_id FROM social_posts WHERE connection_id = ? AND network = 'youtube'", [$connectionId]) as $r) {
        $own[(string) $r['post_id']] = true;
    }

    $rows = [];
    foreach ($playlists as $pid => $pl) {
        if ($pl['count'] === 0) { continue; }
        $pageToken = '';
        for ($page = 0; $page < 20; $page++) {
            $params = ['part' => 'contentDetails', 'playlistId' => $pid, 'maxResults' => 50];
            if ($pageToken !== '') { $params['pageToken'] = $pageToken; }
            $list = $dataGet('playlistItems', $params);
            foreach ($list['items'] ?? [] as $i => $it) {
                $vid = (string) ($it['contentDetails']['videoId'] ?? '');
                if ($vid !== '' && isset($own[$vid])) {
                    $rows[] = [$connectionId, mb_substr($pid, 0, 150), mb_substr($pl['title'], 0, 255), $vid, $page * 50 + $i];
                }
            }
            $pageToken = (string) ($list['nextPageToken'] ?? '');
            if ($pageToken === '') { break; }
        }
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM social_collections WHERE connection_id = ?')->execute([$connectionId]);
        $ins = $pdo->prepare('INSERT INTO social_collections (connection_id, collection_id, title, post_id, position) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE title = VALUES(title), position = VALUES(position)');
        foreach ($rows as $r) { $ins->execute($r); }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return count($playlists);
}
