<?php

/**
 * Import jednodenního exportu z přehledu Microsoft Clarity (CSV), stránka admin/clarity-import.php.
 */

/** Klíče, které přehled Clarity používá (z API i z CSV). Ostatní řádky zdroje jsou pozůstatek starého enginu a jdou smazat. */
const ALLSTAT_CLARITY_KEYS = [
    'sessions', 'bot_sessions', 'distinct_users', 'new_user_sessions', 'returning_user_sessions',
    'scroll_depth', 'active_time', 'total_time', 'pages_per_session',
    'dead_clicks', 'dead_clicks_pct', 'rage_clicks', 'rage_clicks_pct', 'quickbacks', 'quickbacks_pct',
    'excessive_scroll', 'excessive_scroll_pct', 'script_errors', 'script_errors_pct', 'error_clicks', 'error_clicks_pct',
    'referrer', 'page', 'browser', 'device', 'os', 'country', 'smart_event',
];

/**
 * Přečte jednodenní export. Vícedenní je souhrn za období, na dny ho rozpadnout nejde.
 *
 * scalars = přesné hodnoty dne, at_least = spodní hranice (počet relací se signálem, celkový počet signálů CSV nemá),
 * breakdowns = jen oddíly, které v souboru jsou, i když prázdné.
 */
function allstat_parse_clarity_csv(string $raw): array
{
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    $start = null;
    $end = null;
    $sessions = null;
    $bots = null;
    $scalars = [];
    $atLeast = [];
    $breakdowns = [];
    $sectionToKey = ['Referrer' => 'referrer', 'Top pages' => 'page', 'Browsers' => 'browser', 'Smart events' => 'smart_event'];
    $insights = ['Rage clicks' => 'rage_clicks', 'Dead click' => 'dead_clicks', 'Dead clicks' => 'dead_clicks', 'Excessive scrolling' => 'excessive_scroll',
        'Quick back click' => 'quickbacks', 'Quick backs' => 'quickbacks'];
    $section = null;

    foreach ($lines as $line) {
        if (trim($line) === '') { $section = null; continue; }
        $cols = str_getcsv($line, ',', '"', '');
        $c0 = trim((string) ($cols[0] ?? ''));
        $c1 = trim((string) ($cols[1] ?? ''));
        $c2 = trim((string) ($cols[2] ?? ''));

        if ($c0 === 'Date range') {
            if (preg_match('#(\d{2})/(\d{2})/(\d{4}).*?-\s*(\d{2})/(\d{2})/(\d{4})#', $c1, $m)) {
                $start = $m[3] . '-' . $m[1] . '-' . $m[2];
                $end = $m[6] . '-' . $m[4] . '-' . $m[5];
            }
            continue;
        }
        if ($c0 === 'Metric') {
            $section = $c1;
            if (isset($sectionToKey[$section])) { $breakdowns[$sectionToKey[$section]] = []; }
            continue;
        }
        if (!is_numeric($c2)) { continue; }

        if ($section === 'Sessions') {
            if ($c1 === 'Total sessions') { $sessions = (int) $c2; }
            elseif ($c1 === 'Bot sessions') { $bots = (int) $c2; }
        } elseif ($section === 'Scroll depth' && $c1 === 'Average') {
            $scalars['scroll_depth'] = (float) $c2;
        } elseif ($section === 'Active time spent') {
            if ($c1 === 'Active time') { $scalars['active_time'] = (float) $c2; }
            elseif ($c1 === 'Total time') { $scalars['total_time'] = (float) $c2; }
        } elseif ($section === 'Pages per session' && $c1 === 'Average') {
            $scalars['pages_per_session'] = (float) $c2;
        } elseif ($section === 'Users overview') {
            if ($c1 === 'Unique users') { $scalars['distinct_users'] = (float) $c2; }
            elseif ($c1 === 'Sessions with new users') { $scalars['new_user_sessions'] = (float) $c2; }
            elseif ($c1 === 'Sessions with returning users') { $scalars['returning_user_sessions'] = (float) $c2; }
        } elseif ($section === 'Insights' && isset($insights[$c1])) {
            $share = rtrim(trim((string) ($cols[3] ?? '')), '% ');
            if (is_numeric($share)) {
                $scalars[$insights[$c1] . '_pct'] = (float) $share;
                if ((float) $c2 > 0) { $atLeast[$insights[$c1]] = (float) $c2; } else { $scalars[$insights[$c1]] = 0.0; }
            }
        } elseif ($section === 'JavaScript errors' && $c1 === 'total JavaScript errors') {
            // Podíl relací s chybou export nevyplňuje, jistý je jen u nuly.
            $scalars['script_errors'] = (float) $c2;
            if ((float) $c2 === 0.0) { $scalars['script_errors_pct'] = 0.0; }
        } elseif (isset($sectionToKey[$section]) && $c1 !== '') {
            $breakdowns[$sectionToKey[$section]][] = ['name' => $c1, 'value' => (int) $c2];
        }
    }

    if (!$start || !$end) {
        return ['ok' => false, 'message' => t('V CSV se nenašel řádek „Date range", je to opravdu export z Clarity?')];
    }
    if ($start !== $end) {
        return ['ok' => false, 'message' => t('Tohle je agregát za období ({start} → {end}). Pro denní řadu nahraj jednodenní export (Clarity → Dnes nebo Včera). Vícedenní souhrn nelze rozpadnout na dny.', ['start' => $start, 'end' => $end])];
    }
    if ($sessions === null) {
        return ['ok' => false, 'message' => t('V CSV se nenašlo „Total sessions".')];
    }

    return ['ok' => true, 'date' => $start, 'sessions' => $sessions, 'bots' => $bots ?? 0, 'scalars' => $scalars, 'at_least' => $atLeast, 'breakdowns' => $breakdowns];
}

/**
 * Uloží přečtený den. Přepíše jen to, co export obsahuje: zařízení, systémy a země umí dát jen API a zpětně je stáhnout nejde.
 *
 * @return int počet řádků rozpadů
 */
function allstat_clarity_csv_store(PDO $pdo, int $domainId, int $sourceId, int $connectionId, array $parsed): int
{
    $dimRows = 0;
    $pdo->beginTransaction();
    try {
        $saved = $pdo->prepare("SELECT metric_key, metric_value FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND dimension = ''");
        $saved->execute([$domainId, $connectionId, $parsed['date']]);
        $saved = array_map('floatval', $saved->fetchAll(PDO::FETCH_KEY_PAIR));
        // Celkový počet signálů z API platí dál, jen když sedí i podíl. Jinak je u dne uložený přehled jiného dne.
        $scalars = $parsed['scalars'];
        foreach ($parsed['at_least'] as $key => $value) {
            $sameDay = abs(($saved[$key . '_pct'] ?? -100.0) - $scalars[$key . '_pct']) < 1;
            $scalars[$key] = $sameDay ? max($value, $saved[$key] ?? 0.0) : $value;
        }
        $insert = 'INSERT INTO provider_metrics_daily (domain_id, source_id, connection_id, metric_date, metric_key, dimension, metric_value) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE metric_value = ';
        $put = $pdo->prepare($insert . 'VALUES(metric_value)');
        // Stránky a weby lišící se jen velikostí písmen, diakritikou nebo až za 120. znakem jsou v databázi jeden řádek.
        $add = $pdo->prepare($insert . 'metric_value + VALUES(metric_value)');
        foreach (['sessions' => $parsed['sessions'], 'bot_sessions' => $parsed['bots']] + $scalars as $key => $value) {
            $put->execute([$domainId, $sourceId, $connectionId, $parsed['date'], $key, '', $value]);
        }
        // Podíl relací s chybou JavaScriptu export nedává. K jinému počtu chyb uložený podíl nepatří.
        if (isset($scalars['script_errors']) && !isset($scalars['script_errors_pct']) && ($saved['script_errors'] ?? null) !== $scalars['script_errors']) {
            $pdo->prepare("DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key = 'script_errors_pct'")
                ->execute([$domainId, $connectionId, $parsed['date']]);
        }
        $clear = $pdo->prepare("DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key = ? AND dimension <> ''");
        foreach ($parsed['breakdowns'] as $key => $items) {
            $clear->execute([$domainId, $connectionId, $parsed['date'], $key]);
            foreach ($items as $item) {
                $add->execute([$domainId, $sourceId, $connectionId, $parsed['date'], $key, mb_substr((string) $item['name'], 0, 120), (int) $item['value']]);
                $dimRows++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    return $dimRows;
}
