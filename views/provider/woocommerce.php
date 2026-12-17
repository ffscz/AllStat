<?php
/**
 * Detail zdroje – WooCommerce: typická objednávka, noví a stálí zákazníci, zdroje objednávek, zákazníci za celou dobu
 * a kontrola měření proti Google Analytics. Záložky metrik a graf kreslí views/provider.php.
 * V rozsahu z index.php: $woo (period, months, customers, measurement). Jen prezentace, čísla počítá lib/woocommerce.php.
 */
$wooNum = static fn (float|int $v): string => allstat_number((float) $v, 0);
$wooText = static fn (string $text): string => h((string) preg_replace('/[ \t]+(?=\S+$)/u', "\u{00A0}", allstat_nbsp(str_replace('e-shop', "e-\u{2060}shop", $text))));
$wooMoney = static fn (?float $v, string $currency): string => $v === null ? '–' : allstat_number($v, 0) . "\u{00A0}" . allstat_currency_label($currency);
$wooShare = static fn (float $part, float $total): string => $total > 0 ? allstat_percent($part / $total * 100, 0) : '–';
$wooStat = static fn (string $label, string $value, string $hint = ''): string => '<div' . ($hint !== '' ? ' title="' . h($hint) . '"' : '') . '><span class="stat-label">'
    . $wooText($label) . '</span><span class="stat-value num">' . h($value) . '</span></div>';
/** Měřáky: řádky [popis, počet, poznámka]. Podíl ze součtu všech, délka pruhu podle největšího. */
$wooMeters = static function (array $rows) use ($wooNum, $wooShare, $wooText): array {
    $total = (float) array_sum(array_column($rows, 1));

    return array_map(static fn (array $r, float $w): array => ['label' => $r[0], 'value' => $wooNum($r[1]), 'share' => $wooShare($r[1], $total), 'width' => $w,
        'noteHtml' => ($r[2] ?? '') !== '' ? $wooText($r[2]) : ''], $rows, allstat_ui_widths(array_column($rows, 1)));
};
$period = $woo['period'];
$wooCurrency = $period['currency'];
$wooMain = $period['currencies'][$wooCurrency] ?? null;
$wooOther = array_diff_key($period['currencies'], [$wooCurrency => 1]);
$customers = $woo['customers'];
$measurement = $woo['measurement'];
// Zdroj s názvem (Google, Seznam), bez názvu jen typ (přímý vstup). Nejvýš osm řádků, zbytek dohromady.
$wooSources = array_map(static fn (array $s): array => $s['name'] !== '' ? [allstat_woo_source_name_label($s['name']), $s['orders'], allstat_woo_source_label($s['type'])] : [allstat_woo_source_label($s['type']), $s['orders']], $period['source_names']);
if (count($wooSources) > 8) {
    $wooSources = [...array_slice($wooSources, 0, 7), [t('Ostatní'), array_sum(array_column(array_slice($wooSources, 7), 1))]];
}
$wooNotPaid = array_values(array_filter($period['statuses'], static fn (array $s): bool => !$s['paid']));
?>
<div class="callout tone-flat">
    <?= allstat_icon('info', 'icon-sm') ?>
    <span><?= $wooText(t('Čísla jsou přímo z e-shopu. Google Analytics, reklamy i e-maily měří tytéž objednávky po svém, proto je s těmito nesčítej.')) ?><?php if ($wooOther): ?> <?= $wooText(t('Tržby v dalších měnách za období: {values}.', ['values' => implode(', ', array_map(static fn (string $c, array $r): string => $wooMoney($r['revenue'], $c) . ' (' . $wooNum($r['orders']) . ')', array_keys($wooOther), $wooOther))])) ?><?php endif; ?></span>
</div>

<?php if ($wooMain !== null): ?>
<div class="grid grid-2">
    <section class="card">
        <?= allstat_ui_card_head(t('Typická objednávka'), '', $wooText(t('Medián je prostřední objednávka: půlka je menší, půlka větší. Průměr zvednou i dvě tři velké zakázky.'))) ?>
        <div class="card-body">
            <div class="stats">
                <?= $wooStat(t('Medián'), $wooMoney($wooMain['median'], $wooCurrency)) ?>
                <?= $wooStat(t('Průměr'), $wooMoney($wooMain['average'], $wooCurrency)) ?>
                <?= $wooStat(t('Bez DPH a dopravy'), $wooMoney($wooMain['net'], $wooCurrency), t('Tržby po odečtení vrácených peněz. U částečně vrácené objednávky se DPH a doprava odečítají poměrně.')) ?>
            </div>
            <?= allstat_ui_meters($wooMeters(array_map(static fn (array $b): array => [
                $b['to'] === null ? t('od {from}', ['from' => $wooMoney($b['from'], $wooCurrency)]) : ($b['from'] <= 0 ? t('do {to}', ['to' => $wooMoney($b['to'], $wooCurrency)]) : $wooNum($b['from']) . ' – ' . $wooMoney($b['to'], $wooCurrency)),
                $b['orders'],
                $b['orders'] > 0 ? t('{share} tržeb', ['share' => $wooShare($b['revenue'], $wooMain['revenue'])]) : '',
            ], $wooMain['baskets']))) ?>
        </div>
    </section>
    <section class="card">
        <?= allstat_ui_card_head(t('Noví a stálí zákazníci'), '', $wooText(t('Stálý zákazník už někdy dřív nakoupil, klidně před začátkem období. Pozná se podle e-mailu v objednávce.'))) ?>
        <div class="card-body">
            <?= allstat_ui_stack(t('Objednávky'), $wooNum($period['orders']), array_map(static fn (array $s): array => ['label' => $s[0], 'value' => $wooNum($s[1]), 'share' => $wooShare($s[1], $period['orders']), 'pct' => $period['orders'] > 0 ? $s[1] / $period['orders'] * 100 : 0],
                array_filter([[t('Noví zákazníci'), $period['new']], [t('Stálí zákazníci'), $period['returning']], [t('Nejde poznat'), $period['unknown']]], static fn (array $s): bool => $s[1] > 0))) ?>
            <?= allstat_ui_rows([
                ['label' => t('Tržby od nových zákazníků'), 'value' => $wooMoney($wooMain['new_revenue'], $wooCurrency)],
                ['label' => t('Tržby od stálých zákazníků'), 'value' => $wooMoney($wooMain['returning_revenue'], $wooCurrency)],
                ['label' => t('Průměrná objednávka nového zákazníka'), 'value' => $wooMoney($wooMain['new'] > 0 ? $wooMain['new_revenue'] / $wooMain['new'] : null, $wooCurrency)],
                ['label' => t('Průměrná objednávka stálého zákazníka'), 'value' => $wooMoney($wooMain['returning'] > 0 ? $wooMain['returning_revenue'] / $wooMain['returning'] : null, $wooCurrency)],
            ]) ?>
        </div>
    </section>
</div>
<?php endif; ?>

<?php if (count($woo['months']) > 1): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Noví a stálí zákazníci po měsících'), '', $wooText(t('Objednávky ve všech měnách, tržby jen v hlavní měně. První a poslední měsíc může být neúplný podle zvoleného období.'))) ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col"><?= h(t('Měsíc')) ?></th><th class="col-num" scope="col"><?= h(t('Objednávky')) ?></th><th class="col-num" scope="col"><?= h(t('Noví')) ?></th><th class="col-num" scope="col"><?= h(t('Stálí')) ?></th><th class="col-md" scope="col"><?= h(t('Tržby')) ?></th><th class="col-md" scope="col"><?= h(t('Z toho stálí')) ?></th></tr></thead>
            <tbody>
                <?php foreach (array_reverse($woo['months']) as $m): ?>
                    <tr>
                        <td><?= h(allstat_growth_month_label($m['month'], true)) ?></td>
                        <td class="num is-strong"><?= h($wooNum($m['orders'])) ?></td>
                        <td class="num"><?= h($wooNum($m['new_customers'])) ?></td>
                        <td class="num"><?= h($wooNum($m['returning_orders'])) ?></td>
                        <td class="num is-strong"><?= h($wooMoney($m['revenue'], $wooCurrency)) ?></td>
                        <td class="num"><?= h($wooShare($m['returning_revenue'], $m['revenue'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($customers !== null): $cur = $customers['currency']; ?>
<section class="card">
    <?= allstat_ui_card_head(t('Zákazníci za celou dobu'), t('stav k {date}', ['date' => allstat_date_label($customers['as_of'])]), $wooText(t('Z celé historie e-shopu, na zvoleném období nezáleží. Útrata je v hlavní měně.'))) ?>
    <div class="card-body">
        <div class="stats">
            <?= $wooStat(t('Zákazníků'), $wooNum($customers['customers'])) ?>
            <?= $wooStat(t('Nakoupili víckrát'), $wooShare($customers['repeat'], $customers['customers']), t('Zákazníci s aspoň dvěma objednávkami: {count}.', ['count' => $wooNum($customers['repeat'])])) ?>
            <?= $wooStat(t('Podíl na tržbách'), $customers['repeat_revenue'] === null ? '–' : $wooShare($customers['repeat_revenue'], $customers['revenue'])) ?>
            <?= $wooStat(t('Medián útraty'), $wooMoney($customers['spend_median'], $cur), t('Průměr: {amount}', ['amount' => $wooMoney($customers['spend_avg'], $cur)])) ?>
            <?= $wooStat(t('Druhý nákup'), $customers['second_median'] === null ? '–' : t('za {days} dní', ['days' => $wooNum($customers['second_median'])]), $customers['second_p75'] === null ? '' : t('Tři ze čtyř vracejících se zákazníků to stihnou do {days} dní.', ['days' => $wooNum($customers['second_p75'])])) ?>
            <?= $wooStat(t('Nenakupují'), $wooNum($customers['lapsed']), t('Poslední objednávka je starší než {days} dní.', ['days' => $wooNum($customers['lapsed_after'])])) ?>
        </div>
    </div>
    <div class="card-foot"><?= allstat_icon('info', 'icon-sm') ?><span><?= $wooText($customers['lapsed_from_data']
        ? t('Kdo přestal nakupovat, se počítá z dat e-shopu: 9 z 10 opakovaných nákupů přišlo do {days} dní od předchozího. Kdo mlčí déle, se nejspíš sám nevrátí.', ['days' => $wooNum($customers['lapsed_after'])])
        : t('Opakovaných nákupů je zatím málo, hranice pro „přestali nakupovat“ je proto pevných {days} dní.', ['days' => $wooNum($customers['lapsed_after'])])) ?></span></div>
</section>

<div class="grid grid-2">
    <section class="card">
        <?= allstat_ui_card_head(t('Kolikrát zákazníci nakoupili'), '', h(t('Počet zákazníků podle objednávek za celou dobu.'))) ?>
        <div class="card-body"><?= allstat_ui_meters($wooMeters(array_map(static fn (array $f): array => [
            match ($f['orders']) { '1' => t('Jednou'), '2' => t('Dvakrát'), '3-4' => t('Třikrát až čtyřikrát'), default => t('Pětkrát a víc') },
            $f['customers'],
            $f['revenue'] === null ? '' : t('{share} tržeb', ['share' => $wooShare($f['revenue'], $customers['revenue'])]),
        ], $customers['frequency']))) ?></div>
    </section>
    <?php if ($period['sources']): ?>
    <section class="card">
        <?= allstat_ui_card_head(t('Odkud objednávky přišly'), '', $wooText(t('Objednávky za období podle návštěvy, ve které vznikly. Ukládá to sám WooCommerce (od verze 8.5).'))) ?>
        <div class="card-body"><?= allstat_ui_meters($wooMeters($wooSources)) ?></div>
    </section>
    <?php endif; ?>
</div>

<?php if ($customers['cohorts']): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Kolik zákazník časem utratí'), '', $wooText(t('Zákazníci podle měsíce prvního nákupu a průměrná útrata jednoho za 90, 180 a 365 dní od něj. Tolik ti nový zákazník přinese, ne jen první objednávka. Pomlčka = dny ještě neuplynuly, nebo je ve skupině méně než {count} zákazníků.', ['count' => ALLSTAT_WOO_MIN_GROUP]))) ?>
    <div class="table-wrap">
        <table class="table table-wide">
            <thead><tr><th scope="col"><?= h(t('První nákup')) ?></th><th class="col-num" scope="col"><?= h(t('Zákazníků')) ?></th><th class="col-num" scope="col"><?= h(t('Vrátili se')) ?></th><th class="col-md" scope="col"><?= h(t('Do 90 dní')) ?></th><th class="col-md" scope="col"><?= h(t('Do 180 dní')) ?></th><th class="col-md" scope="col"><?= h(t('Do 365 dní')) ?></th><th class="col-md" scope="col"><?= h(t('Dosud')) ?></th></tr></thead>
            <tbody>
                <?php foreach (array_slice($customers['cohorts'], 0, 24) as $c): ?>
                    <tr>
                        <td><?= h(allstat_growth_month_label($c['month'], true)) ?></td>
                        <td class="num is-strong"><?= h($wooNum($c['customers'])) ?></td>
                        <td class="num"><?= h($wooShare($c['repeat'], $c['customers'])) ?></td>
                        <?php foreach (['d90', 'd180', 'd365', 'total'] as $k): ?><td class="num"><?= h($wooMoney($c[$k], $cur)) ?></td><?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
<?php endif; ?>

<?php if ($measurement !== null): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Kolik nákupů vidí Google Analytics'), allstat_ui_period_label($measurement['start'], $measurement['end']), $wooText($measurement['ga4'] === 0
        ? t('Google Analytics za období nezaznamenal žádný nákup, e-shop jich má {shop}. Zkontroluj, jestli e-shop posílá událost purchase.', ['shop' => $wooNum($measurement['shop'])])
        : t('Objednávky z e-shopu: {shop}, nákupy v Google Analytics: {ga4}, to je {share}. Konverzní poměr a tržby v GA4 ber v tomhle poměru.', ['shop' => $wooNum($measurement['shop']), 'ga4' => $wooNum($measurement['ga4']), 'share' => $measurement['share'] === null ? '–' : allstat_percent($measurement['share'], 0)]))) ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col"><?= h(t('Měsíc')) ?></th><th class="col-num" scope="col"><?= h(t('E-shop')) ?></th><th class="col-num" scope="col">GA4</th><th class="col-num" scope="col"><?= h(t('Zachyceno')) ?></th></tr></thead>
            <tbody>
                <?php foreach (array_reverse(array_slice($measurement['months'], -12)) as $m): ?>
                    <tr>
                        <td><?= h(allstat_growth_month_label($m['month'], true)) ?></td>
                        <td class="num"><?= h($wooNum($m['shop'])) ?></td>
                        <td class="num"><?= h($wooNum($m['ga4'])) ?></td>
                        <td class="num is-strong"><?= h($wooShare($m['ga4'], $m['shop'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-foot"><?= allstat_icon('info', 'icon-sm') ?><span><?= $wooText(t('Pár procent chybí vždy (odmítnuté cookies, blokování reklam, návrat z platební brány jinam). Když chybí víc než třetina, bývá chyba v měření na děkovné stránce nebo v liště souhlasu.')) ?><?php if ($measurement['manual'] > 0): ?> <?= $wooText(t('Ručně založené objednávky a obnovená předplatná tu nejsou, ty GA4 vidět nemůže: {count}.', ['count' => $wooNum($measurement['manual'])])) ?><?php endif; ?></span></div>
</section>
<?php endif; ?>

<?php if ($wooNotPaid || count($period['currencies']) > 1): ?>
<div class="grid grid-2">
    <?php if ($wooNotPaid): ?>
    <section class="card">
        <?= allstat_ui_card_head(t('Objednávky, které se nepočítají'), '', $wooText(t('Zrušené, neúspěšné, nezaplacené a celé vrácené za období. V tržbách ani mezi zákazníky nejsou.'))) ?>
        <div class="card-body"><?= allstat_ui_rows(array_map(static fn (array $s): array => ['label' => allstat_woo_status_label($s['status']), 'value' => $wooNum($s['orders'])], $wooNotPaid)) ?></div>
    </section>
    <?php endif; ?>
    <?php if (count($period['currencies']) > 1): ?>
    <section class="card">
        <?= allstat_ui_card_head(t('Objednávky podle měny'), '', h(t('Měny se nesčítají ani nepřepočítávají.'))) ?>
        <div class="card-body"><?= allstat_ui_meters($wooMeters(array_map(static fn (string $c, array $r): array => [$c !== '' ? $c : '–', $r['orders'], t('tržby {revenue}, medián objednávky {median}', ['revenue' => $wooMoney($r['revenue'], $c), 'median' => $wooMoney($r['median'], $c)])], array_keys($period['currencies']), $period['currencies']))) ?></div>
    </section>
    <?php endif; ?>
</div>
<?php endif; ?>
