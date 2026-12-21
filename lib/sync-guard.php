<?php

/** Dny mladší než tohle se nehlídají: zdroje je ještě dopočítávají a nula v nich může být správně. */
const ALLSTAT_GUARD_RECENT_DAYS = 3;
/** Tolik dnů bez hodnoty jedné metriky už není oprava ve zdroji, ale zdroj, který metriku pro staré dny nedává. */
const ALLSTAT_GUARD_METRIC_DAYS = 3;

/**
 * Pojistka pro všechny zdroje: stažení nesmí vynulovat ani smazat starší čísla, která už jsou uložená.
 *
 * API drží historii jen omezenou dobu a za starší dny vrací nuly, prázdnou odpověď nebo nic (LinkedIn po 12 měsících,
 * 21. 12. 2026 tak „Stáhnout historii“ přepsalo měsíce čísel nulami). Volá se před stažením, zapamatuje si nenulová
 * čísla dnů, do kterých stažení sahá. Vrácená funkce po stažení (i po chybě uprostřed) vrátí zpátky:
 * - den, ze kterého nezbylo ani jedno nenulové číslo,
 * - metriku, která zmizela aspoň ve ALLSTAT_GUARD_METRIC_DAYS dnech.
 * Oprava jednotlivého čísla na nulu (odebraná konverze) projde, protože zdroj ten den dál zná.
 *
 * Vrácená funkce bere klíče, které engine v tomhle běhu záměrně přepsal celé, a vrací počet zachráněných dnů.
 */
function allstat_sync_guard(PDO $pdo, array $connection, ?array $recipe, string $startDate, string $endDate): Closure
{
    // WooCommerce, Leadhub a Ecomail denní čísla pokaždé skládají znovu z vlastních uložených objednávek a kampaní.
    if (!empty($recipe['resumable'])) {
        return static fn (array $rewritten = []): int => 0;
    }

    $domainId = (int) $connection['domain_id'];
    $connectionId = (int) $connection['id'];
    $today = new DateTimeImmutable('today');
    $shift = static fn (string $date, string $by): string => (new DateTimeImmutable($date))->modify($by)->format('Y-m-d');
    $limit = $today->modify('-' . ALLSTAT_GUARD_RECENT_DAYS . ' days')->format('Y-m-d');
    // Dny z API jsou v UTC nebo pacifickém čase, takže dávka zasáhne i den vedle. Běžná synchronizace navíc dorovnává
    // některé řady měsíc zpět a zdroje s jedním voláním (Bing) vrací pokaždé celou historii.
    $from = $shift($startDate, '-1 day');
    if ($endDate >= $limit) { $from = min($from, $today->modify('-31 days')->format('Y-m-d')); }
    if (!empty($recipe['single_shot'])) { $from = '2000-01-01'; }
    $to = !empty($recipe['single_shot']) ? $limit : min($shift($endDate, '+1 day'), $limit);
    if ($from > $to) {
        return static fn (array $rewritten = []): int => 0;
    }

    // GA4 a Search Console mají denní souhrn ve sloupcích metrics_daily, ostatní zdroje v provider_metrics_daily.
    $columns = match ((string) ($connection['provider_key'] ?? '')) {
        'ga4' => ['visits', 'engaged_sessions', 'engagement_time_sec', 'users_count', 'new_users', 'conversions', 'revenue'],
        'gsc' => ['clicks', 'impressions'],
        default => [],
    };
    $read = static function (callable $onRow) use ($pdo, $columns, $domainId, $connectionId, $from, $to): void {
        if ($columns) {
            $rows = $pdo->prepare('SELECT metric_date, ' . implode(', ', $columns) . ' FROM metrics_daily WHERE domain_id = ? AND metric_date BETWEEN ? AND ?');
            $rows->execute([$domainId, $from, $to]);
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                foreach ($columns as $column) {
                    if ((float) $row[$column] != 0.0) { $onRow([$row['metric_date'], $column, '', $row[$column]]); }
                }
            }

            return;
        }
        $rows = $pdo->prepare('SELECT metric_date, metric_key, dimension, metric_value FROM provider_metrics_daily
            WHERE domain_id = ? AND connection_id = ? AND metric_date BETWEEN ? AND ? AND metric_value <> 0');
        $rows->execute([$domainId, $connectionId, $from, $to]);
        while ($row = $rows->fetch(PDO::FETCH_NUM)) { $onRow($row); }
    };
    // Souhrn a rozpad (kampaně, dotazy) jsou dvě různé věci, i když mají stejný klíč.
    $cell = static fn (array $row): string => $row[1] . ($row[2] === '' ? '' : ' *');

    $stored = fopen('php://temp/maxmemory:8388608', 'w+b');
    $before = [];
    $read(static function (array $row) use ($stored, $cell, &$before): void {
        fwrite($stored, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        $before[$row[0]][$cell($row)] = true;
    });

    return static function (array $rewritten = []) use ($pdo, $connection, $domainId, $connectionId, $columns, $read, $cell, $stored, $before): int {
        if (!$before) { return 0; }
        $after = [];
        $read(static function (array $row) use ($cell, &$after): void { $after[$row[0]][$cell($row)] = true; });

        $restore = [];
        $lostDays = [];
        foreach ($before as $date => $cells) {
            $cells = array_diff_key($cells, array_flip($rewritten));
            $lost = array_diff_key($cells, $after[$date] ?? []);
            foreach (array_keys($lost) as $key) { $lostDays[$key][] = $date; }
            if ($lost && count($lost) === count($cells)) { $restore[$date] = $lost; }
        }
        foreach ($lostDays as $key => $dates) {
            if (count($dates) < ALLSTAT_GUARD_METRIC_DAYS) { continue; }
            foreach ($dates as $date) { $restore[$date][$key] = true; }
        }
        if (!$restore) { return 0; }

        $put = $columns ? null : allstat_pm_statement($pdo);
        $own = !$pdo->inTransaction();
        if ($own) { $pdo->beginTransaction(); }
        try {
            rewind($stored);
            while (($line = fgets($stored)) !== false) {
                $row = json_decode($line, true);
                if (!isset($restore[$row[0]][$cell($row)])) { continue; }
                if ($put === null) {
                    // Název sloupce je z pevného seznamu výš, nikdy ne z dat.
                    $pdo->prepare('UPDATE metrics_daily SET ' . $row[1] . ' = ? WHERE domain_id = ? AND metric_date = ?')->execute([$row[3], $domainId, $row[0]]);
                } else {
                    allstat_pm_put($put, $domainId, (int) $connection['source_id'], $connectionId, $row[0], $row[1], (float) $row[3], $row[2]);
                }
            }
            if ($own) { $pdo->commit(); }
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }

        return count($restore);
    };
}

/** Část SQL pro příspěvky: čísla za celou dobu příspěvku neklesají na nulu, nula z API je chybějící údaj. */
function allstat_post_keep_sql(string $column): string
{
    return "IF(VALUES($column) = 0 AND $column > 2, $column, VALUES($column))";
}
