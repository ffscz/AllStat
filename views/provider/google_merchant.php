<?php
/**
 * Detail zdroje – Google Merchant Center: kliknutí podle způsobu a země, nejlepší produkty, zdraví feedu,
 * problémy, produkty před vypršením a cena proti trhu. Záložky metrik a graf kreslí views/provider.php.
 * V rozsahu z index.php: $gmc (methods, countries, values, products, feed, expiring, prices). Jen prezentace.
 */
$gmcNum = static fn (float|int $v): string => allstat_number((float) $v, 0);
// Věta rozhraní: předložky a poslední slovo drží pevná mezera, „e-shop“ se nezlomí v pomlčce.
$gmcText = static fn (string $text): string => h((string) preg_replace('/[ \t]+(?=\S+$)/u', "\u{00A0}", allstat_nbsp(str_replace('e-shop', "e-\u{2060}shop", $text))));
$gmcPct = static fn (?float $v, int $decimals = 2): string => $v !== null ? allstat_percent($v, $decimals) : '–';
$gmcTone = static fn (string $status): string => match ($status) { 'eligible' => 'tone-up', 'limited', 'pending', 'demoted' => 'tone-warn', 'disapproved' => 'tone-down', default => 'tone-flat' };
$gmcStat = static fn (string $label, string $value, string $hint = ''): string => '<div' . ($hint !== '' ? ' title="' . h($hint) . '"' : '') . '><span class="stat-label">'
    . h($label) . '</span><span class="stat-value num">' . h($value) . '</span></div>';
$gmcMeters = static function (array $rows, callable $label) use ($gmcNum, $gmcPct, $gmcText): array {
    $clicks = array_column($rows, 'clicks');
    $total = max(1.0, array_sum($clicks)); // podíl ze všech, ukazuje se nejvýš 6 největších
    $rows = array_slice($rows, 0, 6);
    $clicks = array_slice($clicks, 0, 6);
    $widths = allstat_ui_widths($clicks);

    return array_map(static fn (array $r, float $w): array => [
        'label' => $label($r['key']),
        'value' => $gmcNum($r['clicks']),
        'share' => allstat_percent($r['clicks'] / $total * 100, 0),
        'width' => $w,
        'noteHtml' => $r['impressions'] === null ? '' : $gmcText(t('{impressions} zobrazení, CTR {ctr}', ['impressions' => $gmcNum($r['impressions']), 'ctr' => $gmcPct($r['ctr'])])),
    ], $rows, $widths);
};
// Odkaz na stejný pohled s jiným parametrem; null parametr odebere.
$gmcUrl = static fn (array $extra, string $anchor = ''): string => '?' . http_build_query(array_filter(array_merge(array_filter($_GET, 'is_scalar'), ['domain_id' => (int) $data['domain']['id']], $extra), static fn ($v): bool => $v !== null && $v !== '')) . $anchor;
$gmcDownload = '<a class="btn btn-secondary btn-sm" href="' . h($gmcUrl(['download' => 'products'])) . '" title="' . h(t('Všechny vlastní produkty s cenou, cenou trhu a stavem, každý feed a země na vlastním listu')) . '">' . allstat_icon('download', 'icon-sm') . '<span>' . h(t('Stáhnout XLSX')) . '</span></a>';
$gmcFeed = $gmc['feed'];
$gmcHasConversions = array_filter($gmc['products'], static fn (array $p): bool => $p['conversions'] > 0 || $p['conversion_value'] > 0) !== [];
$gmcOtherValues = array_slice($gmc['values'], 1, null, true);
// Problém jako blok: co je špatně, proč, čeho se týká, jak to opravit a první produkty. $details viz allstat_get_gmc_issue_details().
$gmcList = static function (array $counts, callable $label, int $max): string {
    $names = array_map($label, array_map('strval', array_keys(array_slice($counts, 0, $max, true))));

    return implode(', ', $names) . (count($counts) > $max ? ' ' . t('a další ({count})', ['count' => count($counts) - $max]) : '');
};
$gmcIssues = static function (array $issues, array $details) use ($gmcNum, $gmcTone, $gmcText, $gmcList, $gmc): string {
    $html = '';
    foreach (array_slice($issues, 0, 15) as $i) {
        $guide = allstat_gmc_issue_guide($i['key'], $gmc['issueTexts']);
        $d = $details[$i['key']] ?? ['languages' => [], 'currencies' => [], 'countries' => [], 'products' => []];
        $where = array_filter([
            $d['currencies'] ? t('cena v {currencies}', ['currencies' => $gmcList($d['currencies'], static fn (string $c): string => $c, 4)]) : '',
            $d['languages'] ? t('jazyk {languages}', ['languages' => $gmcList($d['languages'], 'allstat_gmc_language_label', 4)]) : '',
            $d['countries'] ? t('země {countries}', ['countries' => $gmcList($d['countries'], 'allstat_gmc_country_label', 20)]) : '',
        ]);
        $facts = [[t('Proč'), $gmcText($guide['why'])]];
        if ($where) { $facts[] = [t('Čeho se týká'), $gmcText(mb_strtoupper(mb_substr(implode('; ', $where), 0, 1)) . mb_substr(implode('; ', $where), 1) . '.')]; }
        $facts[] = [t('Jak to opravit'), $gmcText($guide['fix']) . ($guide['url'] !== '' ? ' <a href="' . h($guide['url']) . '" target="_blank" rel="noopener">' . h(t('Nápověda Googlu')) . '</a>' : '')];
        $html .= '<article class="issue"><header class="issue-head"><h3 class="issue-title">' . $gmcText($guide['title']) . '</h3><span class="badge ' . $gmcTone($i['severity']) . '">' . h(allstat_gmc_severity_label($i['severity'])) . '</span><span class="issue-count">' . h(t('Produkty: {count}', ['count' => $gmcNum($i['products'])])) . '</span></header><dl class="issue-facts">';
        foreach ($facts as [$term, $text]) { $html .= '<div><dt>' . h($term) . '</dt><dd>' . $text . '</dd></div>'; }
        $html .= '</dl>';
        if ($d['products']) {
            $html .= '<details class="issue-products"><summary>' . h(count($d['products']) < $i['products'] ? t('Ukázat prvních {count} produktů', ['count' => count($d['products'])]) : t('Ukázat produkty')) . '</summary><ul>';
            foreach ($d['products'] as $p) { $html .= '<li>' . h($p['title']) . ' <span class="issue-id">' . h($p['offer_id'] . ($p['language'] !== '' ? ', ' . $p['language'] : '')) . '</span></li>'; }
            $html .= '</ul></details>';
        }
        $html .= '<p class="issue-code">' . h(t('Kód Googlu: {code}', ['code' => str_replace('|', ', ', $i['key'])])) . '</p></article>';
    }

    return $html;
};
?>
<div class="callout tone-flat">
    <?= allstat_icon('info', 'icon-sm') ?>
    <span><?= $gmcText(t('Kliknutí z Merchant Center se překrývají se Search Console i s GA4: stejnou návštěvu vidí všechny tři zdroje. Čísla proto nesčítej.')) ?><?php if ($gmcOtherValues): ?> <?= $gmcText(t('Hodnota konverzí v dalších měnách za období: {values}.', ['values' => implode(', ', array_map(static fn (string $c, float $v): string => $gmcNum($v) . ' ' . $c, array_keys($gmcOtherValues), $gmcOtherValues))])) ?><?php endif; ?></span>
</div>

<?php if ($gmc['methods'] || $gmc['countries']): ?>
<div class="grid grid-2">
    <section class="card">
        <?= allstat_ui_card_head(t('Kliknutí na produkty podle způsobu'), '', $gmcText(t('Neplacené záznamy a reklamy v Nákupech. Kliknutí na odkazy e-shopu tu nejsou.'))) ?>
        <div class="card-body"><?= allstat_ui_meters($gmcMeters($gmc['methods'], 'allstat_gmc_method_label'), '', t('Za období bez kliknutí na produkty.')) ?></div>
    </section>
    <section class="card">
        <?= allstat_ui_card_head(t('Kliknutí na produkty podle země'), '', h(t('Země, ve které byl zákazník.'))) ?>
        <div class="card-body"><?= allstat_ui_meters($gmcMeters($gmc['countries'], 'allstat_gmc_country_label'), '', t('Za období bez kliknutí na produkty.')) ?></div>
    </section>
</div>
<?php endif; ?>

<?php if ($gmc['products']): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Nejlepší produkty'), '', $gmcText(t('Produkty podle kliknutí za období, neplacené i z reklam. Stav je poslední známý, schválení mají jen produkty z tvého feedu.'))) ?>
    <div class="table-wrap">
        <table class="table table-wide">
            <thead><tr><th scope="col"><?= h(t('Produkt')) ?></th><th class="col-num" scope="col"><?= h(t('Kliknutí')) ?></th><th class="col-num" scope="col"><?= h(t('Z reklam')) ?></th><?php if ($gmcHasConversions): ?><th class="col-num" scope="col"><?= h(t('Konverze')) ?></th><th class="col-sm" scope="col"><?= h(trim(t('Hodnota') . ' ' . $gmc['products'][0]['currency'])) ?></th><?php endif; ?><th class="col-md" scope="col"><?= h(t('Stav')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($gmc['products'] as $p): ?>
                    <tr>
                        <td><div class="post"><span class="post-text"><?= h($p['title']) ?></span><span class="post-meta"><?= h($p['offer_id']) ?></span></div></td>
                        <td class="num is-strong"><?= h($gmcNum($p['clicks'])) ?></td>
                        <td class="num"><?= h($gmcNum($p['ads_clicks'])) ?></td>
                        <?php if ($gmcHasConversions): ?>
                        <td class="num"><?= h(allstat_number($p['conversions'], 1)) ?></td>
                        <td class="num"><?= h($gmcNum($p['conversion_value'])) ?></td>
                        <?php endif; ?>
                        <td><?= $p['status'] !== '' ? '<span class="badge ' . $gmcTone($p['status']) . '">' . h(allstat_gmc_status_label($p['status'])) . '</span>' : ($p['found'] || $p['missing'] ? '<span class="badge tone-flat">' . h($p['found'] ? t('Našel Google sám') : t('Není v Merchant Center')) . '</span>' : '–') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($gmcFeed !== null): $own = $gmcFeed['own']; $found = $gmcFeed['found']; ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Zdraví feedu'), t('stav k {date}', ['date' => allstat_date_label($gmcFeed['date'])]),
        $gmcText($gmcFeed['sourceKnown'] ? t('Produkty z tvých zdrojů dat. Produkty, které Google našel na webu sám, jsou zvlášť níže.') : t('Google tentokrát neřekl, ze kterého zdroje nové produkty jsou, takže tu mohou být i ty, které našel sám.')),
        $gmc['prices'] === null && ($own['total'] ?? 0) > 0 ? $gmcDownload : '') ?>
    <div class="card-body">
        <div class="stats">
            <?= $gmcStat(t('Produktů celkem'), $gmcNum($own['total'] ?? 0)) ?>
            <?= $gmcStat(t('Schválené'), $gmcNum($own['eligible'] ?? 0), t('Mohou se zobrazovat bez omezení.')) ?>
            <?= $gmcStat(t('Omezené'), $gmcNum($own['limited'] ?? 0), t('Zobrazují se jen někde, nebo méně často.')) ?>
            <?= $gmcStat(t('Čeká na kontrolu'), $gmcNum($own['pending'] ?? 0)) ?>
            <?= $gmcStat(t('Neschválené'), $gmcNum($own['disapproved'] ?? 0), t('Google je nezobrazuje.')) ?>
            <?= $gmcStat(t('Brzy vyprší'), $gmcNum($gmcFeed['expiring']), t('Vyprší do {days} dnů. Pluginy e-shopů posílají produkt znovu dřív, takže to obvykle znamená, že odesílání selhává.', ['days' => ALLSTAT_GMC_EXPIRING_DAYS])) ?>
        </div>
    </div>
    <?php if ($gmcFeed['issues']): ?>
        <div class="card-body issues"><?= $gmcIssues($gmcFeed['issues'], $gmc['issueDetails']['own']) ?></div>
        <div class="card-foot"><?= allstat_icon('info', 'icon-sm') ?><span><?= $gmcText(t('Jeden produkt může mít víc problémů. AllStat z Merchant Center jen čte, opravu udělej tam nebo v e-shopu.')) ?></span></div>
    <?php endif; ?>
</section>
<?php if (($found['total'] ?? 0) > 0): ?>
<details class="card note">
    <summary><?= allstat_icon('info', 'icon') ?><span><?= $gmcText(t('Produkty, které Google našel sám: {total}, z toho neschválené {disapproved}', ['total' => $gmcNum($found['total']), 'disapproved' => $gmcNum($found['disapproved'] ?? 0)])) ?></span><?= allstat_icon('chevron-down', 'note-chev') ?></summary>
    <div class="note-body">
        <p><?= $gmcText(t('Google je vytvořil sám podle webu, třeba z jiné jazykové verze. Nejsou z tvého feedu, proto do upozornění ani do počtů výše nevstupují.')) ?></p>
        <p><strong><?= h(t('Musíš to řešit?')) ?></strong> <?= $gmcText(t('Jen když chceš, aby Google ukazoval i tyhle stránky. Spolehlivější než opravovat nalezené produkty je poslat je ve vlastním feedu se správným jazykem a měnou. Pokud je nechceš, skryj je v Merchant Center: Nastavení, Zdroje dat, Nalezeno Googlem.')) ?> <a href="https://support.google.com/merchants/answer/7538732" target="_blank" rel="noopener"><?= h(t('Nápověda Googlu')) ?></a></p>
        <?php if ($gmcFeed['foundIssues']): ?><div class="issues"><?= $gmcIssues($gmcFeed['foundIssues'], $gmc['issueDetails']['found']) ?></div><?php endif; ?>
        <p><?= $gmcText(t('AllStat z Merchant Center jen čte, sám v něm nic neopraví.')) ?></p>
        <div><a class="btn btn-secondary btn-sm" href="<?= h($gmcUrl(['download' => 'found'])) ?>"><?= allstat_icon('download', 'icon-sm') ?><span><?= h(t('Stáhnout celý seznam (XLSX)')) ?></span></a></div>
    </div>
</details>
<?php endif; ?>
<?php endif; ?>

<?php if ($gmc['expiring']): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Produkty před vypršením'), '', $gmcText(t('Po tomto dni je Google přestane zobrazovat, pokud je e-shop nepošle znovu. Zkontroluj, jestli feed nebo plugin e-shopu odesílá data.'))) ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col"><?= h(t('Produkt')) ?></th><th class="col-num" scope="col"><?= h(t('Trh')) ?></th><th class="col-sm" scope="col"><?= h(t('Vyprší')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($gmc['expiring'] as $p): ?>
                    <tr>
                        <td><div class="post"><span class="post-text"><?= h((string) $p['title'] !== '' ? $p['title'] : $p['offer_id']) ?></span><span class="post-meta"><?= h($p['offer_id']) ?></span></div></td>
                        <td><?= h($p['feed_label']) ?></td>
                        <td class="num"><?= h(allstat_date_label($p['expires_on'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($gmc['prices'] !== null): ?>
<section class="card card-clip" id="cena-trhu">
    <?= allstat_ui_card_head(t('Cena proti trhu'), $gmc['pricesBelow'] ? t('nejvíc pod cenou trhu') : t('nejvíc nad cenou trhu'), $gmcText((string) preg_replace('/ (?=\d)/u', "\u{00A0}", t('Srovnání s průměrnou cenou stejného produktu v obchodech na Googlu ve stejné zemi. Porovnatelných produktů: {products}, dražší než trh {above}, levnější {below}.', ['products' => $gmcNum($gmc['prices']['products']), 'above' => $gmcNum($gmc['prices']['above']), 'below' => $gmcNum($gmc['prices']['below'])]))),
        '<div class="row-end"><a class="btn btn-ghost btn-sm" href="' . h($gmcUrl(['prices' => $gmc['pricesBelow'] ? null : 'below'], '#cena-trhu')) . '">' . h($gmc['pricesBelow'] ? t('Ukázat nejdražší') : t('Ukázat nejlevnější')) . '</a>' . $gmcDownload . '</div>') ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col"><?= h(t('Produkt')) ?></th><th class="col-num" scope="col"><?= h(t('Trh')) ?></th><th class="col-md" scope="col"><?= h(t('Tvoje cena')) ?></th><th class="col-md" scope="col"><?= h(t('Cena trhu')) ?></th><th class="col-num" scope="col"><?= h(t('Rozdíl')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($gmc['prices']['rows'] as $p): $diff = (float) $p['diff_pct']; ?>
                    <tr>
                        <td><div class="post"><span class="post-text"><?= h((string) $p['title'] !== '' ? $p['title'] : $p['offer_id']) ?></span><span class="post-meta"><?= h($p['offer_id']) ?></span></div></td>
                        <td><?= h((string) $p['benchmark_country'] !== '' ? $p['benchmark_country'] : '–') ?></td>
                        <td class="num"><?= h(allstat_number((float) $p['price'], 2) . ' ' . $p['currency']) ?></td>
                        <td class="num"><?= h(allstat_number((float) $p['benchmark_price'], 2) . ' ' . $p['currency']) ?></td>
                        <td class="num is-strong"><?= h(allstat_ui_signed($diff, 1) . ' %') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
