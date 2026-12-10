<?php
/**
 * Detail e-mailového zdroje (Leadhub, Ecomail): detail vybrané kampaně, kampaně odeslané v období, automatizace,
 * historie a zdroje odběratelů, seznamy se zdravím, segmenty a zdraví účtu.
 * V rozsahu z index.php: $emailCampaigns, $emailAutomations, $emailLists, $emailSegments, $emailCurrency,
 * $selectedProvider; volitelně $emailDetail, $emailTestCount, $emailShowTests, $emailFlow, $emailSources, $emailHealth.
 * Jen prezentace.
 */
$emailProviderName = (string) ($selectedProvider['name'] ?? '');
$emailDetail ??= null;
$emailTestCount ??= 0;
$emailShowTests ??= false;
$emailFlow ??= null;
$emailSources ??= [];
$emailHealth ??= null;
$emailPct = static fn (?float $v): string => $v !== null ? allstat_percent($v, 1) : '–';
$emailNum = static fn (mixed $v): string => $v !== null ? allstat_number((float) $v, 0) : '–';
$emailDate = static fn (?string $d): string => $d ? allstat_short_date_label(new DateTimeImmutable($d)) : '';
$emailState = static fn (string $s): string => match ($s) {
    'active' => t('aktivní'),
    'paused' => t('pozastavená'),
    'archived' => t('archivovaná'),
    'sent' => t('odeslaná'),
    default => $s,
};
$emailChange = static function (?float $change): string {
    if ($change === null) {
        return '–';
    }
    return ($change > 0 ? '+' : '') . allstat_number($change, 0);
};
// Odkaz na stejný pohled s jinými parametry (detail kampaně, zkušební rozesílky); null parametr odebere.
$emailUrl = static function (array $extra, string $anchor = ''): string {
    $query = array_filter(array_merge(array_filter($_GET, 'is_scalar'), $extra), static fn ($v): bool => $v !== null && $v !== '');

    return '?' . http_build_query($query) . ($anchor !== '' ? '#' . $anchor : '');
};
$emailStat = static fn (string $label, string $value, string $hint = ''): string => '<div' . ($hint !== '' ? ' title="' . h($hint) . '"' : '') . '><span class="stat-label">'
    . h($label) . '</span><span class="stat-value num">' . h($value) . '</span></div>';
// Sloupce Objednávky a Tržby jen u účtu, který konverze měří (u ostatních samé nuly a tabulka by přetékala do strany).
$emailHasRevenue = static fn (array $rows): bool => array_filter($rows, static fn (array $r): bool => (float) ($r['orders'] ?? 0) > 0 || (float) ($r['revenue'] ?? 0) > 0) !== [];
// Rozpad (odkazy, klienti, země): řádky s počtem a podílem z celku rozpadu.
$emailRows = static function (string $title, array $items, bool $links = false): string {
    if ($items === []) {
        return '';
    }
    $total = max(1, array_sum(array_map(static fn ($v): int => (int) (is_array($v) ? ($v['clicks'] ?? 0) : $v), $items)));
    $html = '<div><span class="block-title">' . h($title) . '</span><div class="rows rows-compact">';
    foreach ($items as $label => $value) {
        $count = (int) (is_array($value) ? ($value['clicks'] ?? 0) : $value);
        $name = is_array($value) ? (string) ($value['url'] ?? '') : (string) $label;
        $shown = $name === 'unknown' ? t('neuvedeno') : $name;
        $labelHtml = $links ? '<a class="ellipsis" href="' . h($name) . '" target="_blank" rel="noopener noreferrer" title="' . h($name) . '">' . h(preg_replace('#^https?://(www\.)?#i', '', $name)) . '</a>'
            : h($shown);
        $html .= '<div class="row"><span class="row-label ellipsis">' . $labelHtml . '</span><span class="row-end"><span class="row-value num">' . h(allstat_number($count, 0))
            . '</span><span class="row-share num">' . h(allstat_percent($count / $total * 100, 0)) . '</span></span></div>';
    }

    return $html . '</div></div>';
};
?>
<?php if ($emailDetail !== null): $d = $emailDetail; $isAuto = in_array((string) $d['kind'], ['automation', 'sms_automation'], true); $isSmsDetail = in_array((string) $d['kind'], ['sms', 'sms_automation'], true); ?>
<section class="card" id="kampan">
    <?= allstat_ui_card_head((string) $d['name'], implode(', ', array_filter([allstat_email_kind_label((string) $d['kind']), $isAuto ? '' : $emailDate((string) $d['metric_date'])])),
        h((string) ($d['subject'] ?? '')) . ($d['lists'] !== [] ? ' ' . h(t('Seznamy: {lists}.', ['lists' => implode(', ', $d['lists'])])) : ''),
        '<div class="row-end">' . ($d['archive_url'] !== '' ? '<a class="btn-ghost btn-sm" href="' . h($d['archive_url']) . '" target="_blank" rel="noopener noreferrer">' . h(t('Zobrazit e-mail')) . '</a>' : '')
        . '<a class="btn-ghost btn-sm" href="' . h($emailUrl(['campaign' => null])) . '">' . h(t('Zavřít detail')) . '</a></div>') ?>
    <div class="card-body grid">
        <div class="stats">
            <?php if ($isAuto): ?>
                <?= $emailStat(t('Spuštěno'), $emailNum($d['triggered']), t('Kolikrát kontakt vstoupil do automatizace.')) ?>
                <?= $emailStat(t('Dokončeno'), $emailNum($d['ended']), t('Kolik kontaktů prošlo automatizací až do konce.')) ?>
            <?php endif; ?>
            <?= $emailStat(t('Odesláno'), $emailNum($d['recipients'])) ?>
            <?= $emailStat(t('Doručeno'), $emailPct($d['delivery_rate']), t('{n} doručených e-mailů', ['n' => $emailNum($d['delivered'])])) ?>
            <?php if (!$isSmsDetail): // SMS otevření neměří ?>
            <?= $emailStat(t('Otevření'), $emailPct($d['open_rate']), t('{n} příjemců otevřelo (každý jednou), z doručených. Orientační, Apple a některé schránky obrázky načítají samy.', ['n' => $emailNum($d['unique_opens'])])) ?>
            <?php endif; ?>
            <?= $emailStat(t('Prokliky'), $emailPct($d['click_rate']), t('{n} příjemců kliklo (každý jednou), z doručených.', ['n' => $emailNum($d['unique_clicks'])])) ?>
            <?php if (!$isSmsDetail): ?>
            <?= $emailStat(t('Proklik z otevření'), $emailPct($d['click_to_open']), t('Kolik z těch, kdo e-mail otevřeli, také kliklo (CTOR). Ukazuje, jak zaujal obsah.')) ?>
            <?php endif; ?>
            <?= $emailStat(t('Prokliků na klikajícího'), $d['clicks_per_clicker'] !== null ? allstat_number($d['clicks_per_clicker'], 1) : '–', t('Všechny prokliky ÷ příjemci, kteří klikli. Nad 1,5 znamená, že lidé procházeli víc odkazů.')) ?>
            <?= $emailStat(t('Odhlášení'), $emailPct($d['unsubscribe_rate']), t('{n} odhlášení z doručených.', ['n' => $emailNum($d['unsubscribes'])])) ?>
            <?= $emailStat(t('Nedoručené'), $emailNum($d['bounces']), $d['hard_bounces'] !== null ? t('Trvale nedoručitelné (neexistující adresa) {hard}, dočasně (plná schránka) {soft}.', ['hard' => $emailNum($d['hard_bounces']), 'soft' => $emailNum($d['soft_bounces'])]) : '') ?>
            <?= $emailStat(t('Stížnosti na spam'), $emailNum($d['spam_complaints'])) ?>
            <?php if (!$isSmsDetail && $d['machine_open_share'] !== null && (int) $d['machine_opens'] > 0): ?>
                <?= $emailStat(t('Strojová otevření'), $emailPct($d['machine_open_share']), t('Podíl otevření, která nejsou od lidí (ochrana soukromí Apple, bezpečnostní skenery). Čím vyšší, tím méně vypovídá míra otevření.')) ?>
            <?php endif; ?>
            <?php if ((float) $d['orders'] > 0 || (float) $d['revenue'] > 0): ?>
                <?= $emailStat(t('Objednávky'), $emailNum($d['orders'])) ?>
                <?= $emailStat(t('Tržby'), allstat_number((float) $d['revenue'], 0) . ' ' . $emailCurrency) ?>
            <?php endif; ?>
        </div>
        <?php $emailBlocks = $emailRows(t('Nejklikanější odkazy'), $d['links'], true) . $emailRows(t('Poštovní klienti'), $d['clients'])
            . $emailRows(t('Operační systémy'), $d['os']) . $emailRows(t('Země'), $d['countries']); ?>
        <?php if ($emailBlocks !== ''): ?>
        <div class="grid grid-facets"><?= $emailBlocks ?></div>
        <?php endif; ?>
        <?php if ((string) ($d['utm_campaign'] ?? '') !== ''): ?>
        <p class="card-desc"><?= h(t('Kampaň v Google Analytics: utm_campaign = {utm}. Návštěvy a konverze z ní najdeš v přehledu webu u kampaní UTM.', ['utm' => (string) $d['utm_campaign']])) ?></p>
        <?php endif; ?>
    </div>
</section>
<?php elseif (($emailCampaignId ?? '') !== ''): ?>
<div class="callout"><?= allstat_icon('info', 'icon-sm') ?><span><?= h(t('Kampaň v tomto napojení není nebo ještě nemá stažené statistiky.')) ?></span></div>
<?php endif; ?>

<?php if ($emailCampaigns !== [] || $emailTestCount > 0): $campRevenue = $emailHasRevenue($emailCampaigns); ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Kampaně'), $emailProviderName, h(t('Jednorázové kampaně odeslané v období, nejnovější nahoře. Čísla jsou za celou dobu od odeslání, míry z doručených e-mailů. Detail kampaně otevřeš kliknutím na název.'))) ?>
    <div class="table-wrap">
        <table class="table table-wide">
            <thead><tr><th scope="col"><?= h(t('Kampaň')) ?></th><th class="col-num" scope="col"><?= h(t('Odesláno')) ?></th><th class="col-xs" scope="col"><?= h(t('Doručeno')) ?></th><th class="col-xs" scope="col"><?= h(t('Otevření')) ?></th><th class="col-xs" scope="col"><?= h(t('Prokliky')) ?></th><th class="col-xs" scope="col" title="<?= h(t('Proklik z otevření (CTOR)')) ?>"><?= h(t('CTOR')) ?></th><th class="col-xs" scope="col"><?= h(t('Odhlášení')) ?></th><th class="col-num" scope="col"><?= h(t('Nedoručené')) ?></th><?php if ($campRevenue): ?><th class="col-num" scope="col"><?= h(t('Objednávky')) ?></th><th class="col-sm" scope="col"><?= h(t('Tržby')) ?></th><?php endif; ?></tr></thead>
            <tbody>
                <?php foreach ($emailCampaigns as $c): ?>
                    <?php $isSms = in_array((string) $c['kind'], ['sms', 'sms_automation'], true); ?>
                    <tr<?= ($emailDetail['campaign_id'] ?? null) === $c['campaign_id'] ? ' aria-current="true"' : '' ?>>
                        <td><div class="post post-min"><a class="post-text" href="<?= h($emailUrl(['campaign' => (string) $c['campaign_id']], 'kampan')) ?>"><?= h((string) $c['name']) ?></a><span class="post-meta"><?= h(implode(', ', array_filter([$emailDate((string) $c['metric_date']), allstat_email_kind_label((string) $c['kind']), (string) ($c['subject'] ?? '')]))) ?><?= !empty($c['is_test']) ? ' <span class="chip">' . h(t('zkušební')) . '</span>' : '' ?></span></div></td>
                        <td class="num is-strong"><?= h(allstat_number((float) $c['recipients'], 0)) ?></td>
                        <td class="num"><?= h($emailPct($c['delivery_rate'])) ?></td>
                        <td class="num"><?= h($emailPct($isSms ? null : $c['open_rate'])) ?></td>
                        <td class="num"><?= h($emailPct($c['click_rate'])) ?></td>
                        <td class="num"><?= h($emailPct($isSms ? null : $c['click_to_open'])) ?></td>
                        <td class="num"><?= h($emailPct($c['unsubscribe_rate'])) ?></td>
                        <td class="num"><?= h(allstat_number((float) $c['bounces'], 0)) ?></td>
                        <?php if ($campRevenue): ?>
                        <td class="num"><?= h(allstat_number((float) $c['orders'], 0)) ?></td>
                        <td class="num"><?= h(allstat_number((float) $c['revenue'], 0)) ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($emailTestCount > 0): ?>
    <div class="card-foot"><?= allstat_icon('info', 'icon-sm') ?><span><?= $emailShowTests
        ? h(t('Včetně zkušebních rozesílek (méně než {n} příjemců).', ['n' => ALLSTAT_EMAIL_TEST_MAX_RECIPIENTS])) . ' <a href="' . h($emailUrl(['tests' => null])) . '">' . h(t('Skrýt je')) . '</a>'
        : h(t('Skryto {count} zkušebních rozesílek (méně než {n} příjemců, např. náhled nebo PDF). Do součtů nahoře se počítají.', ['count' => $emailTestCount, 'n' => ALLSTAT_EMAIL_TEST_MAX_RECIPIENTS])) . ' <a href="' . h($emailUrl(['tests' => '1'])) . '">' . h(t('Zobrazit')) . '</a>' ?></span></div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($emailAutomations !== []): $autoFlow = array_filter($emailAutomations, static fn (array $a): bool => isset($a['extra']['triggered']) || isset($a['extra']['ended'])) !== []; $autoRevenue = $emailHasRevenue($emailAutomations); ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Automatizace'), $emailProviderName, h(t('Automatické e-maily a pop-upy, čísla za celou dobu běhu. Seřazeno podle počtu odeslaných e-mailů.'))) ?>
    <div class="table-wrap">
        <table class="table table-wide">
            <thead><tr><th scope="col"><?= h(t('Automatizace')) ?></th><?php if ($autoFlow): ?><th class="col-num" scope="col" title="<?= h(t('Kolikrát kontakt vstoupil do automatizace')) ?>"><?= h(t('Spuštěno')) ?></th><th class="col-num" scope="col" title="<?= h(t('Kolik kontaktů prošlo až do konce')) ?>"><?= h(t('Dokončeno')) ?></th><?php endif; ?><th class="col-num" scope="col"><?= h(t('Odesláno')) ?></th><th class="col-xs" scope="col"><?= h(t('Otevření')) ?></th><th class="col-xs" scope="col"><?= h(t('Prokliky')) ?></th><th class="col-xs" scope="col"><?= h(t('Odhlášení')) ?></th><?php if ($autoRevenue): ?><th class="col-num" scope="col"><?= h(t('Objednávky')) ?></th><th class="col-sm" scope="col"><?= h(t('Tržby')) ?></th><?php endif; ?></tr></thead>
            <tbody>
                <?php foreach ($emailAutomations as $a): ?>
                    <?php $isPopup = $a['kind'] === 'popup'; $isSms = in_array((string) $a['kind'], ['sms', 'sms_automation'], true); ?>
                    <tr>
                        <td><div class="post post-min"><?php if ($isPopup): ?><span class="post-text"><?= h((string) $a['name']) ?></span><?php else: ?><a class="post-text" href="<?= h($emailUrl(['campaign' => (string) $a['campaign_id']], 'kampan')) ?>"><?= h((string) $a['name']) ?></a><?php endif; ?><span class="post-meta"><?= h(implode(', ', array_filter([allstat_email_kind_label((string) $a['kind']), $emailState((string) ($a['state'] ?? '')),
                            $isPopup ? t('zobrazeno {reach}, kontaktů {leads}', ['reach' => allstat_number((float) ($a['extra']['reach'] ?? 0), 0), 'leads' => allstat_number((float) ($a['extra']['leads'] ?? 0), 0)]) : '']))) ?></span></div></td>
                        <?php if ($autoFlow): ?>
                        <td class="num"><?= h($isPopup ? '–' : $emailNum($a['extra']['triggered'] ?? null)) ?></td>
                        <td class="num"><?= h($isPopup ? '–' : $emailNum($a['extra']['ended'] ?? null)) ?></td>
                        <?php endif; ?>
                        <td class="num is-strong"><?= h($isPopup ? '–' : allstat_number((float) $a['recipients'], 0)) ?></td>
                        <td class="num"><?= h($isPopup ? '–' : $emailPct($isSms ? null : $a['open_rate'])) ?></td>
                        <td class="num"><?= h($isPopup ? '–' : $emailPct($a['click_rate'])) ?></td>
                        <td class="num"><?= h($isPopup ? '–' : $emailPct($a['unsubscribe_rate'])) ?></td>
                        <?php if ($autoRevenue): ?>
                        <td class="num"><?= h(allstat_number((float) $a['orders'], 0)) ?></td>
                        <td class="num"><?= h(allstat_number((float) $a['revenue'], 0)) ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($emailFlow !== null): ?>
<section class="card">
    <?= allstat_ui_card_head(t('Odběratelé v období'), $emailProviderName, h(t('Z historie kontaktů všech seznamů: kdo se v období poprvé přihlásil (bez nepotvrzených) a kdo se odhlásil. Kontakt ve více seznamech se počítá jednou. Funguje i zpětně před napojením, kontakty smazané v Ecomailu ale z historie zmizí.'))) ?>
    <div class="card-body grid">
        <div class="stats">
            <div><span class="stat-label"><?= h(t('Noví')) ?></span><span class="stat-value num is-up"><?= h(allstat_ui_signed($emailFlow['new_contacts'])) ?></span></div>
            <div><span class="stat-label"><?= h(t('Odhlášení')) ?></span><span class="stat-value num is-down"><?= h($emailFlow['unsubscribed'] > 0 ? '−' . allstat_number($emailFlow['unsubscribed'], 0) : '0') ?></span></div>
            <div><span class="stat-label"><?= h(t('Čistý přírůstek')) ?></span><span class="stat-value num<?= $emailFlow['net'] > 0 ? ' is-up' : ($emailFlow['net'] < 0 ? ' is-down' : '') ?>"><?= h(allstat_ui_signed($emailFlow['net'])) ?></span></div>
        </div>
        <?php if ($emailSources !== []): ?>
        <div><span class="block-title"><?= h(t('Odkud se noví přihlásili')) ?></span><div class="rows rows-compact">
            <?php foreach ($emailSources as $s): ?>
                <div class="row"><span class="row-label ellipsis"><?= h(allstat_email_source_name($s['source'])) ?></span><span class="row-end"><span class="row-value num"><?= h(allstat_number($s['contacts'], 0)) ?></span><span class="row-share num"><?= h($emailPct($s['share'])) ?></span></span></div>
            <?php endforeach; ?>
        </div></div>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($emailLists !== []): $listHealth = array_filter($emailLists, static fn (array $r): bool => ($r['unconfirmed'] ?? null) !== null || ($r['bounced'] ?? null) !== null || ($r['complained'] ?? null) !== null) !== []; ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Seznamy kontaktů'), $emailProviderName, h(t('Přihlášení odběratelé ke konci období a změna proti prvnímu dni s daty v období. Ostatní sloupce jsou stav ke stejnému dni. Vývoj se zaznamenává od napojení.'))) ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col"><?= h(t('Seznam')) ?></th><th class="col-num" scope="col"><?= h(t('Přihlášení')) ?></th><th class="col-num" scope="col"><?= h(t('Změna')) ?></th><?php if ($listHealth): ?><th class="col-num" scope="col" title="<?= h(t('Přihlásili se, ale nepotvrdili e-mail (double opt-in)')) ?>"><?= h(t('Nepotvrzení')) ?></th><?php endif; ?><th class="col-num" scope="col"><?= h(t('Odhlášení')) ?></th><?php if ($listHealth): ?><th class="col-num" scope="col" title="<?= h(t('Adresy, na které e-maily nejde doručit')) ?>"><?= h(t('Nedoručitelní')) ?></th><th class="col-num" scope="col"><?= h(t('Stížnosti')) ?></th><?php endif; ?></tr></thead>
            <tbody>
                <?php foreach ($emailLists as $r): ?>
                    <tr>
                        <td><?= h((string) $r['name']) ?></td>
                        <td class="num is-strong"><?= h(allstat_number((float) $r['value'], 0)) ?></td>
                        <td class="num"><?= h($emailChange($r['change'])) ?></td>
                        <?php if ($listHealth): ?><td class="num"><?= h($emailNum($r['unconfirmed'] ?? null)) ?></td><?php endif; ?>
                        <td class="num"><?= h($emailNum($r['unsubscribed'] ?? null)) ?></td>
                        <?php if ($listHealth): ?>
                        <td class="num"><?= h($emailNum($r['bounced'] ?? null)) ?></td>
                        <td class="num"><?= h($emailNum($r['complained'] ?? null)) ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($emailSegments !== []): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Segmenty'), $emailProviderName, h(t('Počet lidí v segmentu ke konci období a změna v období. Vývoj se zaznamenává od napojení.'))) ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col"><?= h(t('Segment')) ?></th><th class="col-num" scope="col"><?= h(t('Počet')) ?></th><th class="col-num" scope="col"><?= h(t('Změna')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($emailSegments as $r): ?>
                    <tr>
                        <td><?= h((string) $r['name']) ?></td>
                        <td class="num is-strong"><?= h(allstat_number((float) $r['value'], 0)) ?></td>
                        <td class="num"><?= h($emailChange($r['change'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($emailHealth !== null && ($emailHealth['domains'] !== [] || $emailHealth['doi'] !== null || $emailHealth['trans'] !== null)): ?>
<section class="card">
    <?= allstat_ui_card_head(t('Zdraví účtu'), $emailProviderName, h(t('Ověření odesílacích domén a potvrzovací a transakční e-maily za posledních 6 měsíců (stav k {date}).', ['date' => $emailDate($emailHealth['date'])]))) ?>
    <div class="card-body grid">
        <?php if ($emailHealth['domains'] !== []): ?>
        <div><span class="block-title"><?= h(t('Odesílací domény')) ?></span><div class="rows rows-compact">
            <?php foreach ($emailHealth['domains'] as $dom): ?>
                <div class="row"><span class="row-label ellipsis"><?= h($dom['domain']) ?></span><span class="row-end"><span class="chip <?= $dom['status'] === 'valid' ? 'tone-up' : 'tone-warn' ?>"><?= h(match ($dom['status']) { 'valid' => t('ověřená'), 'blocked' => t('blokovaná'), default => t('neověřená') }) ?></span></span></div>
            <?php endforeach; ?>
        </div></div>
        <?php endif; ?>
        <?php foreach ([['doi', t('Potvrzení přihlášení (double opt-in)'), t('Potvrzeno'), t('Kolik příjemců potvrzovacího e-mailu kliklo na potvrzení. Nízké číslo znamená, že noví zájemci se do seznamu nedostanou.')],
            ['trans', t('Transakční e-maily'), t('Prokliky'), t('Unikátní prokliky z doručených transakčních e-mailů.')]] as [$g, $title, $clickLabel, $clickHint]): ?>
            <?php if ($emailHealth[$g] !== null): $hs = $emailHealth[$g]; ?>
            <div><span class="block-title"><?= h($title) ?></span>
            <div class="stats">
                <?= $emailStat(t('Doručeno'), $emailNum($hs['delivered'] ?? null)) ?>
                <?= $emailStat(t('Otevření'), $emailPct($hs['open_rate'])) ?>
                <?= $emailStat($clickLabel, $emailPct($hs['click_rate']), $clickHint) ?>
                <?= $emailStat(t('Nedoručené'), $emailPct($hs['bounce_rate'])) ?>
                <?= $emailStat(t('Stížnosti na spam'), $emailNum($hs['spam_complaints'] ?? null)) ?>
            </div></div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<div class="callout">
    <?= allstat_icon('info', 'icon-sm') ?>
    <?php if (($selectedProvider['provider_key'] ?? '') === 'ecomail'): ?>
    <span><?= h(t('Objednávky a tržby jsou konverze, které Ecomail připsal kampaním, a počítají se ke dni odeslání kampaně. Měnu konverzí Ecomail neuvádí, AllStat je počítá v {currency}.', ['currency' => $emailCurrency])) ?></span>
    <?php else: ?>
    <span><?= h(t('Tržby jsou v {currency}. Jedna objednávka se připíše každé kampani a automatizaci, se kterou zákazník před nákupem pracoval, proto součet řádků v tabulkách bývá vyšší než dlaždice Objednávky z e-mailů, kde se každá objednávka počítá jednou.', ['currency' => $emailCurrency])) ?></span>
    <?php endif; ?>
</div>
