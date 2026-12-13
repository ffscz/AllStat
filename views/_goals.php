<?php
/**
 * Karta „Plnění cílů“ na Přehledu (Růst kanálů, views/growth.php), v Přehledu GA4 + GSC (views/overview.php), v detailu
 * zdroje (views/provider.php, cíle napojení) a v Reklamách (views/ads.php, cíle reklamních účtů): cíle aktuálního
 * měsíce a roku z allstat_goals_dashboard() (lib/goals.php). Bez cílů karta nezabírá místo, správce vidí na přehledech
 * jen nenápadný odkaz „Nastavit cíle“ ($goalsSetupLink); běžný uživatel cíle jen čte.
 * Vstup: $goalsDashboard (null = výpočet selhal, karta se nevypíše), $goalsSetupLink, $goalsShowSource (v detailu zdroje
 * se zdroj u cíle neopakuje), $user, $data['domain'].
 * Pruh: vyplnění = skutečnost vůči cíli (u stavových metrik cesta od stavu na začátku období k cíli),
 * svislá značka = očekávaný stav k poslednímu dni s daty.
 */
require_once __DIR__ . '/_ui.php';

if (!isset($goalsDashboard) || !is_array($goalsDashboard)) {
    return;
}
$gIsAdmin = ($user['role'] ?? '') === 'admin';
$gAdminUrl = 'admin/goals.php?domain_id=' . (int) $data['domain']['id'];

if (!$goalsDashboard['items']) {
    if ($gIsAdmin && ($goalsSetupLink ?? true)) {
        echo '<p class="goals-setup"><a href="' . h($gAdminUrl . '&new=1') . '">' . allstat_icon('target', 'icon-sm') . '<span>' . h(t('Nastavit cíle')) . '</span></a></p>';
    }

    return;
}

$gNbsp = static fn (string $text): string => str_replace(' ', "\u{00A0}", $text);
// Zkratky právní formy v názvu účtu (p. o., s. r. o., a. s.) se nerozdělí na dva řádky ani neodtrhnou od názvu.
$gAbbr = static fn (string $text): string => (string) preg_replace(['/\b(\p{L}\.) (?=\p{L}\.)/u', '/ (?=(?:s\.\s?r\.\s?o|a\.\s?s|p\.\s?o|z\.\s?s|z\.\s?ú|spol)\.)| (?=s r\.)|(?<=\bs) (?=r\.)/iu'], ["\$1\u{00A0}", "\u{00A0}"], $text);
$gDay = static fn (?string $day): string => $day ? $gNbsp(allstat_short_date_label(new DateTimeImmutable($day))) : '';
// Poznámka cíle (text uživatele): pevné mezery jako jinde v aplikaci; tisíce (1 315), slovo a číslo za ním (prosinec 713)
// a poslední slovo odstavce se nerozdělí.
$gNote = static fn (string $text): string => (string) preg_replace('/[ \t]+(?=\S+$)/u', "\u{00A0}", (string) preg_replace('/(?<=\d)[ \t]+(?=\d{3}(?!\d))|(?<=\p{L})[ \t]+(?=\d)/u', "\u{00A0}", allstat_nbsp(trim($text))));
$gClamp = static fn (float $share): float => max(0.0, min(100.0, round($share * 100, 1)));
$gFormat = static fn (?float $value, array $g): string => $gNbsp(allstat_goal_format($value, $g['unit'], $g['currency']));
$gHelp = static fn (array $g): string => (string) (allstat_goal_metrics()[$g['goal']['metric']]['help'] ?? '');
$gFill = ['achieved' => ' is-up', 'on_track' => ' is-up', 'behind' => ' is-warn', 'missed' => ' is-down'];
$gMethodTitle = [
    'seasonal' => t('Prognóza podle průběhu stejného období loni.'),
    'linear' => t('Prognóza podle dosavadního průměru na den.'),
    'state' => t('Prognóza pokračuje dosavadním tempem změny.'),
];
$gPeriods = [];
foreach ($goalsDashboard['items'] as $g) {
    $gPeriods[$g['periodStart'] . $g['goal']['period_type']] = allstat_goal_period_label($g['goal']['period_type'], $g['goal']['period_start']);
}
$gAside = $gIsAdmin ? '<a class="btn btn-secondary btn-sm" href="' . h($gAdminUrl) . '">' . h(t('Spravovat cíle')) . '</a>' : '';
?>
<section class="card goals-card" aria-labelledby="goals-card-title">
    <?= str_replace('<h2 class="card-title">', '<h2 class="card-title" id="goals-card-title">', allstat_ui_card_head(t('Plnění cílů'), implode(', ', $gPeriods), h(t('Skutečnost proti cíli k poslednímu dni s daty. Značka na pruhu ukazuje, kde by stav měl být při plnění podle plánu.')), $gAside)) ?>
    <div class="card-body">
        <ul class="goals-list">
            <?php foreach ($goalsDashboard['items'] as $g):
                $down = $g['direction'] === 'down';
                $isState = $g['kind'] === 'state';
                $isRatio = $g['kind'] === 'ratio';
                $fill = null;
                $mark = null;
                if ($g['actual'] !== null && $g['target'] > 0) {
                    $span = $isState && $g['base'] !== null ? $g['target'] - $g['base'] : 0.0;
                    if ($isState && abs($span) > 1e-9) {
                        $fill = $gClamp(($g['actual'] - $g['base']) / $span);
                        $mark = $g['expected'] !== null ? $gClamp(($g['expected'] - $g['base']) / $span) : null;
                    } else {
                        $fill = $gClamp($g['actual'] / $g['target']);
                        $mark = !$isRatio && $g['expected'] !== null && !$g['final'] ? $gClamp($g['expected'] / $g['target']) : null;
                    }
                } elseif ($g['zeroBase']) {
                    $fill = 100.0;
                }
                $statusLabel = t(allstat_goal_status_label($g['status'], $g['direction']));
                $sub = array_filter([($goalsShowSource ?? true) ? $gAbbr((string) $g['source']) : '', allstat_goal_period_label($g['goal']['period_type'], $g['goal']['period_start'])]);
                $through = $gDay($g['dataThrough']);
                $change = $isState && $g['actual'] !== null && $g['base'] !== null ? $g['actual'] - $g['base'] : null;
                $targetText = $gFormat($g['target'], $g);
                $of = $down ? t('strop {target}', ['target' => $targetText]) : ($isState || $isRatio ? t('cíl {target}', ['target' => $targetText]) : t('z {target}', ['target' => $targetText]));
                $note = (string) ($g['goal']['note'] ?? '');
                ?>
                <li class="goal">
                    <div class="goal-head">
                        <span class="name-stack">
                            <span class="name-main"<?= $gHelp($g) !== '' ? ' title="' . h(t($gHelp($g))) . '"' : '' ?>><?= h(t($g['label'])) ?></span>
                            <span class="name-sub"><?= h(implode(', ', $sub)) ?></span>
                        </span>
                        <span class="status <?= h(allstat_goal_status_tone($g['status'])) ?>"><span class="dot"></span><?= h($statusLabel) ?></span>
                    </div>
                    <p class="goal-figure">
                        <?php if ($g['zeroBase']): ?>
                            <span class="goal-figure-text"><?= h(t(allstat_goal_zero_base_label($g['goal']['metric']))) ?></span>
                            <span class="goal-of"><?= h($gNbsp($of)) ?></span>
                        <?php else: ?>
                            <span class="goal-actual num"><?= h($gFormat($g['actual'], $g)) ?></span>
                            <span class="goal-of"><?= h($gNbsp($of)) ?></span>
                            <?php if ($change !== null): ?>
                                <span class="goal-pct num" title="<?= h(t('Změna od {date}', ['date' => $gDay($g['baseDate'])])) ?>"><?= h(($change > 0 ? '+' : ($change < 0 ? '−' : '')) . $gFormat(abs($change), $g)) ?></span>
                            <?php elseif (!$isState && !$isRatio && $g['progress'] !== null): ?>
                                <span class="goal-pct num" title="<?= h(t('Plnění cíle')) ?>"><?= h($gNbsp(allstat_goal_progress_label($g['progress']))) ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </p>
                    <div class="track goal-track" aria-hidden="true">
                        <?php if ($fill !== null): ?><div class="track-fill<?= $gFill[$g['status']] ?? '' ?>" style="width: <?= $fill ?>%"></div><?php endif; ?>
                        <?php if ($mark !== null): ?><span class="goal-mark" style="left: <?= $mark ?>%"></span><?php endif; ?>
                    </div>
                    <dl class="goal-stats">
                        <?php if ($isRatio): ?>
                            <div>
                                <dt class="stat-label"><?= h(t('Data do')) ?></dt>
                                <dd class="stat-value num"><?= $through !== '' ? h($through) : '–' ?></dd>
                            </div>
                        <?php else: ?>
                            <div>
                                <dt class="stat-label"><?= $through !== '' && !$g['final'] ? h($gNbsp(t('Očekáváno k {date}', ['date' => $through]))) : h(t('Očekáváno')) ?></dt>
                                <dd class="stat-value num"><?= h($g['final'] ? '–' : $gFormat($g['expected'], $g)) ?></dd>
                            </div>
                            <div>
                                <dt class="stat-label"><?= h(t('Prognóza na konec')) ?></dt>
                                <dd class="stat-value num"<?= isset($gMethodTitle[$g['method'] ?? '']) ? ' title="' . h($gMethodTitle[$g['method']]) . '"' : '' ?>><?= h($gFormat($g['forecast'], $g)) ?></dd>
                            </div>
                        <?php endif; ?>
                    </dl>
                    <?php if ($note !== ''): ?><p class="goal-note"><?= h($gNote($note)) ?></p><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</section>
