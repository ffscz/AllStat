<?php
/**
 * Detail e-mailového zdroje (Leadhub, Ecomail): kampaně odeslané v období, automatizace, seznamy a segmenty.
 * V rozsahu z index.php: $emailCampaigns, $emailAutomations, $emailLists, $emailSegments, $emailCurrency,
 * $selectedProvider. Jen prezentace.
 */
$emailProviderName = (string) ($selectedProvider['name'] ?? '');
$emailPct = static fn (?float $v): string => $v !== null ? allstat_percent($v, 1) : '–';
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
?>
<?php if ($emailCampaigns !== []): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Kampaně'), $emailProviderName, h(t('Jednorázové kampaně odeslané v období, nejnovější nahoře. Čísla jsou za celou dobu od odeslání, míry z doručených e-mailů.'))) ?>
    <div class="table-wrap">
        <table class="table table-wide">
            <thead><tr><th scope="col"><?= h(t('Kampaň')) ?></th><th class="col-num" scope="col"><?= h(t('Odesláno')) ?></th><th class="col-xs" scope="col"><?= h(t('Otevření')) ?></th><th class="col-xs" scope="col"><?= h(t('Prokliky')) ?></th><th class="col-xs" scope="col"><?= h(t('Odhlášení')) ?></th><th class="col-num" scope="col"><?= h(t('Objednávky')) ?></th><th class="col-sm" scope="col"><?= h(t('Tržby')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($emailCampaigns as $c): ?>
                    <?php $isSms = in_array((string) $c['kind'], ['sms', 'sms_automation'], true); ?>
                    <tr>
                        <td><div class="post"><span class="post-text"><?= h((string) $c['name']) ?></span><span class="post-meta"><?= h(implode(', ', array_filter([$emailDate((string) $c['metric_date']), allstat_email_kind_label((string) $c['kind']), (string) ($c['subject'] ?? '')]))) ?></span></div></td>
                        <td class="num is-strong"><?= h(allstat_number((float) $c['recipients'], 0)) ?></td>
                        <td class="num"><?= h($emailPct($isSms ? null : $c['open_rate'])) ?></td>
                        <td class="num"><?= h($emailPct($c['click_rate'])) ?></td>
                        <td class="num"><?= h($emailPct($c['unsubscribe_rate'])) ?></td>
                        <td class="num"><?= h(allstat_number((float) $c['orders'], 0)) ?></td>
                        <td class="num"><?= h(allstat_number((float) $c['revenue'], 0)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($emailAutomations !== []): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head(t('Automatizace'), $emailProviderName, h(t('Automatické e-maily a pop-upy, čísla za celou dobu běhu. Seřazeno podle počtu odeslaných e-mailů.'))) ?>
    <div class="table-wrap">
        <table class="table table-wide">
            <thead><tr><th scope="col"><?= h(t('Automatizace')) ?></th><th class="col-num" scope="col"><?= h(t('Odesláno')) ?></th><th class="col-xs" scope="col"><?= h(t('Otevření')) ?></th><th class="col-xs" scope="col"><?= h(t('Prokliky')) ?></th><th class="col-num" scope="col"><?= h(t('Objednávky')) ?></th><th class="col-sm" scope="col"><?= h(t('Tržby')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($emailAutomations as $a): ?>
                    <?php $isPopup = $a['kind'] === 'popup'; $isSms = in_array((string) $a['kind'], ['sms', 'sms_automation'], true); ?>
                    <tr>
                        <td><div class="post"><span class="post-text"><?= h((string) $a['name']) ?></span><span class="post-meta"><?= h(implode(', ', array_filter([allstat_email_kind_label((string) $a['kind']), $emailState((string) ($a['state'] ?? '')),
                            $isPopup ? t('zobrazeno {reach}, kontaktů {leads}', ['reach' => allstat_number((float) ($a['extra']['reach'] ?? 0), 0), 'leads' => allstat_number((float) ($a['extra']['leads'] ?? 0), 0)]) : '']))) ?></span></div></td>
                        <td class="num is-strong"><?= h($isPopup ? '–' : allstat_number((float) $a['recipients'], 0)) ?></td>
                        <td class="num"><?= h($isPopup ? '–' : $emailPct($isSms ? null : $a['open_rate'])) ?></td>
                        <td class="num"><?= h($isPopup ? '–' : $emailPct($a['click_rate'])) ?></td>
                        <td class="num"><?= h(allstat_number((float) $a['orders'], 0)) ?></td>
                        <td class="num"><?= h(allstat_number((float) $a['revenue'], 0)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php foreach ([[$emailLists, t('Seznamy kontaktů'), t('Seznam'), t('Přihlášení odběratelé ke konci období a změna proti prvnímu dni s daty v období. Vývoj se zaznamenává od napojení.')],
    [$emailSegments, t('Segmenty'), t('Segment'), t('Počet lidí v segmentu ke konci období a změna v období. Vývoj se zaznamenává od napojení.')]] as [$emailRows, $emailTitle, $emailCol, $emailDesc]): ?>
<?php if ($emailRows !== []): ?>
<section class="card card-clip">
    <?= allstat_ui_card_head($emailTitle, $emailProviderName, h($emailDesc)) ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col"><?= h($emailCol) ?></th><th class="col-num" scope="col"><?= h(t('Počet')) ?></th><th class="col-num" scope="col"><?= h(t('Změna')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($emailRows as $r): ?>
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
<?php endforeach; ?>

<div class="callout">
    <?= allstat_icon('info', 'icon-sm') ?>
    <?php if (($selectedProvider['provider_key'] ?? '') === 'ecomail'): ?>
    <span><?= h(t('Objednávky a tržby jsou konverze, které Ecomail připsal kampaním, a počítají se ke dni odeslání kampaně. Měnu konverzí Ecomail neuvádí, AllStat je počítá v {currency}.', ['currency' => $emailCurrency])) ?></span>
    <?php else: ?>
    <span><?= h(t('Tržby jsou v {currency}. Jedna objednávka se připíše každé kampani a automatizaci, se kterou zákazník před nákupem pracoval, proto součet řádků v tabulkách bývá vyšší než dlaždice Objednávky z e-mailů, kde se každá objednávka počítá jednou.', ['currency' => $emailCurrency])) ?></span>
    <?php endif; ?>
</div>
