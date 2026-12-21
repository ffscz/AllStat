<?php

/**
 * Starší uložená čísla nesmí žádné stažení vynulovat ani smazat.
 *
 * API drží historii jen omezenou dobu a za starší dny vrací nuly, prázdnou odpověď nebo nic (LinkedIn po 12 měsících,
 * 21. 12. 2026 tak „Stáhnout historii“ přepsalo měsíce čísel nulami). Proto platí:
 * - nula se přes nenulové číslo starší než ALLSTAT_SETTLED_DAYS dny vůbec nezapíše. Hlídá to přímo zápis do databáze
 *   (allstat_keep_sql), takže nezáleží na tom, jestli stahování doběhne, spadne, nebo běží dvakrát najednou,
 * - rozpad starého dne se smaže, jen když za ten den přišel nový (allstat_day_replacer, allstat_daily_replace),
 * - skutečné opravy na nulu (odebraná konverze) se použijí až po celém úspěšném stažení (allstat_apply_zero_fixes).
 */
const ALLSTAT_SETTLED_DAYS = 3;
/** V tolika a více dnech najednou už nula jedné metriky není oprava, ale zdroj, který metriku pro staré dny nedává. */
const ALLSTAT_ZERO_FIX_DAYS = 3;
/** Metriky, které zdroje zpětně odebírají i ve větší hodnotě. U ostatních je opravou jen pokles z 1 nebo 2 na nulu. */
const ALLSTAT_ZERO_FIX_KEYS = ['conversions', 'conversion_value'];

/** Nuly odmítnuté při zápisu a dny, ke kterým zdroj v tomhle běhu poslal aspoň jedno nenulové číslo. */
final class AllstatRefusedZeros
{
    /** @var array<int, array<string, array<string, true>>> napojení => den => metrika */
    public static array $zeros = [];
    /** @var array<int, array<string, true>> napojení => den */
    public static array $known = [];

    public static function reset(int $connectionId): void
    {
        unset(self::$zeros[$connectionId], self::$known[$connectionId]);
    }
}

/** Poslední den, jehož čísla už jsou ustálená: tenhle a starší se nulou nepřepisují. */
function allstat_settled_day(): string
{
    static $day = null;

    return $day ??= (new DateTimeImmutable('today'))->modify('-' . ALLSTAT_SETTLED_DAYS . ' days')->format('Y-m-d');
}

/**
 * Pravá strana přiřazení v ON DUPLICATE KEY UPDATE: nová hodnota sloupce, u ustáleného dne ale nula nepřepíše uloženou.
 * $by = sloupec, podle kterého se pozná prázdný řádek. U souhrnu webu rozhodují návštěvy (nebo zobrazení) za celý řádek:
 * den s návštěvami a bez konverzí je platný údaj, den bez návštěv je chybějící odpověď.
 */
function allstat_keep_sql(string $column, string $by = ''): string
{
    return "IF(VALUES(" . ($by ?: $column) . ") = 0 AND metric_date <= '" . allstat_settled_day() . "', $column, VALUES($column))";
}

/** Totéž pro čísla příspěvků. Ta jsou za celou dobu příspěvku, takže nula je chybějící údaj, ne pokles. */
function allstat_post_keep_sql(string $column): string
{
    return "IF(VALUES($column) = 0, $column, VALUES($column))";
}

/**
 * Nahrazení rozpadu (kampaně, země) po dnech. Vrácená funkce se volá před zápisem řádku s jeho dnem a uložený rozpad
 * dne smaže, jen poprvé. Na konci se zavolá s null: smažou se i dny bez jediného řádku, ale jen ty neustálené. Starší
 * den, za který nic nepřišlo, zůstane, jak byl. Volat uvnitř transakce.
 */
function allstat_day_replacer(PDO $pdo, int $domainId, int $connectionId, array $keys, string $startDate, string $endDate): Closure
{
    $where = ' WHERE domain_id = ? AND connection_id = ? AND metric_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')';
    $delete = $pdo->prepare('DELETE FROM provider_metrics_daily' . $where . ' AND metric_date = ?');
    $done = [];

    return static function (?string $date) use ($delete, $domainId, $connectionId, $keys, $startDate, $endDate, &$done): void {
        $days = [$date];
        if ($date === null) {
            $days = [];
            $day = new DateTimeImmutable(max($startDate, (new DateTimeImmutable(allstat_settled_day()))->modify('+1 day')->format('Y-m-d')));
            for (; $day->format('Y-m-d') <= $endDate; $day = $day->modify('+1 day')) { $days[] = $day->format('Y-m-d'); }
        }
        foreach ($days as $day) {
            if (isset($done[$day])) { continue; }
            $done[$day] = true;
            $delete->execute([$domainId, $connectionId, ...$keys, $day]);
        }
    };
}

/**
 * Po úspěšném stažení projde nuly, které zápis odmítl. Oprava ve zdroji je to jen tehdy, když zdroj ten den dál zná
 * (poslal k němu jiné nenulové číslo), metrika nezmizela ve více dnech najednou a jde o konverze nebo drobný počet.
 * Taková nula se zapíše, ostatní čísla zůstanou. Vrací počet dnů, ve kterých zůstala uložená čísla.
 */
function allstat_apply_zero_fixes(PDO $pdo, int $domainId, int $connectionId): int
{
    $zeros = AllstatRefusedZeros::$zeros[$connectionId] ?? [];
    $known = AllstatRefusedZeros::$known[$connectionId] ?? [];
    AllstatRefusedZeros::reset($connectionId);
    if (!$zeros) { return 0; }

    $rows = $pdo->prepare("SELECT metric_date, metric_key, metric_value FROM provider_metrics_daily
        WHERE domain_id = ? AND connection_id = ? AND dimension = '' AND metric_value <> 0 AND metric_date BETWEEN ? AND ?");
    $rows->execute([$domainId, $connectionId, min(array_keys($zeros)), max(array_keys($zeros))]);
    $kept = [];
    while ($row = $rows->fetch(PDO::FETCH_NUM)) {
        if (isset($zeros[$row[0]][$row[1]])) { $kept[$row[1]][$row[0]] = $row[2]; }
    }

    $fix = $pdo->prepare("UPDATE provider_metrics_daily SET metric_value = 0
        WHERE domain_id = ? AND connection_id = ? AND metric_date = ? AND metric_key = ? AND dimension = '' AND metric_value = ?");
    $days = [];
    foreach ($kept as $key => $values) {
        foreach ($values as $date => $value) {
            if (isset($known[$date]) && count($values) < ALLSTAT_ZERO_FIX_DAYS && (abs((float) $value) <= 2 || in_array($key, ALLSTAT_ZERO_FIX_KEYS, true))) {
                $fix->execute([$domainId, $connectionId, $date, $key, $value]);
            } else {
                $days[$date] = true;
            }
        }
    }

    return count($days);
}
