<?php

/**
 * Uložená čísla nesmí žádné stažení vynulovat ani smazat.
 *
 * API drží historii jen omezenou dobu a za starší dny vrací nuly, prázdnou odpověď nebo nic (LinkedIn po 12 měsících,
 * 21. 12. 2026 tak „Stáhnout historii“ přepsalo měsíce čísel nulami). Jindy přijde celý den a nulová je jen jedna metrika
 * (GA4 účtu bez práva na tržby). Proto platí pro všechny dny kromě dneška a pro každou metriku zvlášť:
 * - nula se přes nenulové číslo vůbec nezapíše. Hlídá to přímo zápis do databáze (allstat_keep_sql), takže nezáleží na
 *   tom, jestli stahování doběhne, spadne, nebo běží dvakrát najednou,
 * - rozpad metriky se nahradí, jen když za ten den přišel nenulový (allstat_day_replacer, allstat_daily_replace),
 * - skutečné opravy na nulu (odebraná konverze) se použijí až po celém úspěšném stažení (allstat_zero_fix_days).
 */
const ALLSTAT_SETTLED_DAYS = 1;
/** V tolika a více dnech najednou už nula jedné metriky není oprava, ale zdroj, který metriku pro staré dny nedává. */
const ALLSTAT_ZERO_FIX_DAYS = 3;

/** Co zdroj v tomhle běhu poslal k ustáleným dnům: [id napojení nebo 'site'][metrika][den] = přišlo nenulové číslo. */
final class AllstatSyncSeen
{
    /** @var array<int|string, array<string, array<string, bool>>> */
    public static array $values = [];

    public static function reset(): void
    {
        self::$values = [];
    }

    public static function note(int|string $scope, string $date, string $key, float $value): void
    {
        if ($date > allstat_settled_day()) { return; }
        self::$values[$scope][$key][$date] = $value != 0.0 || (self::$values[$scope][$key][$date] ?? false);
    }
}

/** Poslední den, jehož čísla se nulou nepřepisují (včerejšek). */
function allstat_settled_day(): string
{
    static $day = null;

    return $day ??= (new DateTimeImmutable('today'))->modify('-' . ALLSTAT_SETTLED_DAYS . ' days')->format('Y-m-d');
}

/** Pravá strana přiřazení v ON DUPLICATE KEY UPDATE: nová hodnota sloupce, nula ale uložené číslo ustáleného dne nepřepíše. */
function allstat_keep_sql(string $column): string
{
    return "IF(VALUES($column) = 0 AND metric_date <= '" . allstat_settled_day() . "', $column, VALUES($column))";
}

/** Totéž pro čísla příspěvků. Ta jsou za celou dobu příspěvku, takže nula je chybějící údaj, ne pokles. */
function allstat_post_keep_sql(string $column): string
{
    return "IF(VALUES($column) = 0, $column, VALUES($column))";
}

/**
 * Dny, ve kterých je nula místo uloženého čísla oprava ve zdroji. Zdroj musel tutéž metriku v tomhle běhu poslat nenulovou
 * i za některý starší den (na konci historie a při výpadku metriky ji nepošle), nula smí být jen v pár dnech a jít musí
 * o konverze a tržby, které se zpětně odebírají, nebo o drobný počet ($anySize = na velikosti nezáleží).
 *
 * @param array<string, float|string> $lost den => uložené číslo, za které přišla nula
 * @param array<string, bool> $sent den => metrika přišla nenulová
 * @return list<string>
 */
function allstat_zero_fix_days(string $key, array $lost, array $sent, bool $anySize = false): array
{
    $sent = array_filter($sent);
    if (!$sent || !$lost || count($lost) >= ALLSTAT_ZERO_FIX_DAYS) { return []; }
    $first = min(array_keys($sent));
    $money = $anySize || preg_match('/conversion|key_events|revenue|_value$/', $key) === 1;

    return array_keys(array_filter($lost, static fn (float|string $value, string $date): bool => $first < $date && ($money || abs((float) $value) <= 2), ARRAY_FILTER_USE_BOTH));
}

/**
 * Nahrazení rozpadu (kampaně, země) po dnech a metrikách. Vrácená funkce se volá před zápisem každého řádku a vrací, jestli
 * se má zapsat: první nenulové číslo metriky smaže její uložený rozpad za ten den, nula se k ustálenému dni nepíše.
 * Na konci se zavolá s null: smaže se dnešek, za který nic nepřišlo, a použijí se opravy na nulu. Volat uvnitř transakce.
 *
 * @return Closure(?string, string=, float=): bool
 */
function allstat_day_replacer(PDO $pdo, int $domainId, int $connectionId, array $keys, string $startDate, string $endDate): Closure
{
    $delete = $pdo->prepare('DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key = ?');
    $clear = static function (string $date, array $keys) use ($delete, $domainId, $connectionId): void {
        foreach ($keys as $key) { $delete->execute([$domainId, $connectionId, $date, $key]); }
    };
    $done = [];
    $sent = [];

    return static function (?string $date, string $key = '', float $value = 0.0) use ($pdo, $clear, $domainId, $connectionId, $keys, $startDate, $endDate, &$done, &$sent): bool {
        if ($date === null) {
            $day = new DateTimeImmutable(max($startDate, (new DateTimeImmutable(allstat_settled_day()))->modify('+1 day')->format('Y-m-d')));
            for (; $day->format('Y-m-d') <= $endDate; $day = $day->modify('+1 day')) {
                if (!isset($done[$day->format('Y-m-d')])) { $clear($day->format('Y-m-d'), $keys); }
            }
            allstat_breakdown_zero_fixes($pdo, $domainId, $connectionId, $keys, $sent);

            return false;
        }
        if ($date > allstat_settled_day()) {
            if (!isset($done[$date])) { $clear($date, $keys); }
            $done[$date] = true;

            return true;
        }
        if ($value == 0.0) { return false; }
        if (!isset($sent[$key][$date])) { $clear($date, [$key]); }

        return $sent[$key][$date] = true;
    };
}

/**
 * Po stažení celého rozpadu: metrika, která za den nepřišla, ačkoli jiné ano, se smaže, jen když jde o opravu na nulu.
 *
 * @param array<string, array<string, bool>> $sent metrika => dny, za které přišla nenulová
 */
function allstat_breakdown_zero_fixes(PDO $pdo, int $domainId, int $connectionId, array $keys, array $sent): void
{
    $known = $sent ? array_replace(...array_values($sent)) : [];
    $keys = array_values(array_filter($keys, static fn (string $key): bool => !empty($sent[$key]) && count($sent[$key]) < count($known)));
    if (!$keys) { return; }
    $rows = $pdo->prepare('SELECT metric_key, metric_date, SUM(ABS(metric_value)) FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ?
        AND metric_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ') AND metric_date BETWEEN ? AND ? AND metric_value <> 0 GROUP BY metric_key, metric_date');
    $rows->execute([$domainId, $connectionId, ...$keys, min(array_keys($known)), max(array_keys($known))]);
    $lost = [];
    foreach ($rows->fetchAll(PDO::FETCH_NUM) as [$key, $date, $value]) {
        if (!isset($sent[$key][$date])) { $lost[$key][$date] = $value; }
    }
    $delete = $pdo->prepare('DELETE FROM provider_metrics_daily WHERE domain_id = ? AND connection_id = ? AND metric_key = ? AND metric_date = ?');
    foreach ($lost as $key => $days) {
        foreach (allstat_zero_fix_days($key, $days, $sent[$key]) as $date) {
            if (isset($known[$date])) { $delete->execute([$domainId, $connectionId, $key, $date]); }
        }
    }
}

/**
 * Po úspěšném stažení projde nuly, které zápis odmítl, a opravy zapíše (den musí zdroj dál znát, tedy poslat k němu jiné
 * nenulové číslo).
 *
 * @return array{0: int, 1: list<string>} počet dnů, ve kterých zůstala uložená čísla, a opravy s původní hodnotou („conversions 2026-11-10: 3 → 0“)
 */
function allstat_apply_zero_fixes(PDO $pdo, int $domainId, int $connectionId): array
{
    $kept = [];
    $fixed = [];
    foreach (AllstatSyncSeen::$values as $scope => $seen) {
        $site = $scope === 'site';
        if (!$site && $scope !== $connectionId) { continue; }
        $zeros = array_filter(array_map(static fn (array $days): array => array_filter($days, static fn (bool $sent): bool => !$sent), $seen));
        if (!$zeros) { continue; }
        $dates = array_keys(array_replace(...array_values($zeros)));
        $lost = [];
        if ($site) {
            $columns = array_map('strval', array_keys($zeros));
            $rows = $pdo->prepare('SELECT metric_date, ' . implode(', ', $columns) . ' FROM metrics_daily WHERE domain_id = ? AND metric_date BETWEEN ? AND ?');
            $rows->execute([$domainId, min($dates), max($dates)]);
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                foreach ($columns as $i => $key) { if (isset($zeros[$key][$row[0]]) && (float) $row[$i + 1] != 0.0) { $lost[$key][$row[0]] = $row[$i + 1]; } }
            }
        } else {
            $rows = $pdo->prepare("SELECT metric_date, metric_key, metric_value FROM provider_metrics_daily
                WHERE domain_id = ? AND connection_id = ? AND dimension = '' AND metric_value <> 0 AND metric_date BETWEEN ? AND ?");
            $rows->execute([$domainId, $connectionId, min($dates), max($dates)]);
            while ($row = $rows->fetch(PDO::FETCH_NUM)) { if (isset($zeros[$row[1]][$row[0]])) { $lost[$row[1]][$row[0]] = $row[2]; } }
        }
        $known = array_filter(array_replace(...array_map('array_filter', array_values($seen))));
        foreach ($lost as $key => $days) {
            $fix = $site ? $pdo->prepare("UPDATE metrics_daily SET $key = 0, updated_at = NOW() WHERE domain_id = ? AND metric_date = ?")
                : $pdo->prepare("UPDATE provider_metrics_daily SET metric_value = 0 WHERE domain_id = ? AND metric_date = ? AND connection_id = ? AND metric_key = ? AND dimension = ''");
            $fixes = array_filter(allstat_zero_fix_days((string) $key, $days, $seen[$key]), static fn (string $date): bool => isset($known[$date]));
            foreach ($fixes as $date) {
                $fix->execute($site ? [$domainId, $date] : [$domainId, $date, $connectionId, $key]);
                $fixed[] = $key . ' ' . $date . ': ' . (float) $days[$date] . ' → 0';
            }
            $kept += array_diff_key($days, array_flip($fixes));
        }
    }
    AllstatSyncSeen::reset();

    return [count($kept), $fixed];
}
