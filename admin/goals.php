<?php

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_layout.php';
require_once __DIR__ . '/../lib/goals.php';

$pdo = allstat_admin_require_database($pdo, $config);
$user = allstat_require_user($pdo, $config);
// Cíle nastavuje jen administrátor; běžný uživatel vidí plnění na Přehledu, v Reklamě napříč platformami a v detailu zdroje (jen čtení).
allstat_require_admin($user);

$metrics = allstat_goal_metrics();
$domains = allstat_admin_domains($pdo, false);
$domainIds = array_map(static fn (array $d): int => (int) $d['id'], $domains);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$userId = (int) $user['id'];
$today = new DateTimeImmutable('today');
$currentMonth = $today->modify('first day of this month')->format('Y-m');
$currentYear = $today->format('Y');

/** Skalár z requestu jako text (pole a objekty dávají prázdný řetězec, ne varování „Array to string“). */
function allstat_goal_form_text(mixed $value): string
{
    return is_scalar($value) ? trim((string) $value) : '';
}

/** Filtr seznamu: current (aktuální měsíc a rok), all, month:YYYY-MM nebo year:YYYY. */
function allstat_goal_filter_value(mixed $value): string
{
    $value = allstat_goal_form_text($value);

    return preg_match('/^(current|all|month:\d{4}-(0[1-9]|1[0-2])|year:\d{4})$/', $value) ? $value : 'current';
}

$formState = null;

if ($isPost) {
    allstat_csrf_check();
    allstat_require_admin($user);

    $postDomain = (int) ($_POST['domain_id'] ?? 0);
    if (!in_array($postDomain, $domainIds, true)) {
        allstat_flash('error', t('Web neexistuje nebo není aktivní.'));
        allstat_redirect($config, 'admin/goals.php');
    }
    allstat_remember_domain_id($postDomain);

    $action = allstat_goal_form_text($_POST['action'] ?? 'save');
    $goalId = (int) ($_POST['id'] ?? 0);
    $backFilter = allstat_goal_filter_value($_POST['filter'] ?? 'current');
    $back = 'admin/goals.php?domain_id=' . $postDomain . '&period=' . rawurlencode($backFilter);

    if ($action === 'delete') {
        $existing = $goalId > 0 ? allstat_goal_get($pdo, $goalId, $postDomain) : null;
        if ($existing && allstat_goal_delete($pdo, $goalId, $postDomain)) {
            allstat_audit($pdo, $userId, null, 'goal_deleted', 'domain_id=' . $postDomain . ', goal_id=' . $goalId . ', metric=' . $existing['metric'] . ', period=' . $existing['period_start']);
            allstat_flash('ok', t('Cíl byl smazán.'));
        } else {
            allstat_flash('error', t('Cíl se nepodařilo smazat, neexistuje nebo patří jinému webu.'));
        }
        allstat_redirect($config, $back);
    }

    if ($action === 'copy_month') {
        $month = allstat_goal_form_text($_POST['month'] ?? '');
        if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            allstat_flash('error', t('Neplatný měsíc ke zkopírování.'));
            allstat_redirect($config, $back);
        }
        $copy = allstat_goals_copy_month($pdo, $postDomain, $month . '-01', $userId);
        $nextLabel = allstat_goal_period_label('month', $copy['target']);
        if ($copy['copied'] > 0) {
            allstat_audit($pdo, $userId, null, 'goals_copied', 'domain_id=' . $postDomain . ', from=' . $month . ', to=' . substr($copy['target'], 0, 7) . ', count=' . $copy['copied']);
        }
        $message = $copy['copied'] > 0
            ? tn($copy['copied'], 'Na {month} se zkopíroval {count} cíl.', 'Na {month} se zkopírovaly {count} cíle.', 'Na {month} se zkopírovalo {count} cílů.', ['month' => $nextLabel])
            : t('Na {month} se nic nezkopírovalo.', ['month' => $nextLabel]);
        if ($copy['orphaned'] > 0) {
            $message .= ' ' . tn($copy['orphaned'], '{count} cíl patří odebranému napojení, nezkopíroval se.', '{count} cíle patří odebranému napojení, nezkopírovaly se.', '{count} cílů patří odebranému napojení, nezkopírovaly se.');
        }
        if ($copy['limited'] > 0) {
            $message .= ' ' . tn($copy['limited'], '{count} cíl se nevešel do limitu {max} cílů na web.', '{count} cíle se nevešly do limitu {max} cílů na web.', '{count} cílů se nevešlo do limitu {max} cílů na web.', ['max' => ALLSTAT_GOALS_MAX_PER_DOMAIN]);
        }
        if ($copy['skipped'] > 0) {
            $message .= ' ' . tn($copy['skipped'], '{count} cíl tam už byl, zůstal beze změny.', '{count} cíle tam už byly, zůstaly beze změny.', '{count} cílů tam už bylo, zůstaly beze změny.');
        }
        allstat_flash($copy['copied'] > 0 ? 'ok' : 'warn', $message);
        allstat_redirect($config, 'admin/goals.php?domain_id=' . $postDomain . '&period=' . rawurlencode('month:' . substr($copy['target'], 0, 7)));
    }

    // Metrika a napojení jsou v jednom výběru („ad_spend:38“, u metrik webu „visits:0“).
    [$metricKey, $connectionRef] = array_pad(explode(':', allstat_goal_form_text($_POST['metric_ref'] ?? ''), 2), 2, '0');
    $input = [
        'metric' => $metricKey,
        'connection_id' => (int) $connectionRef,
        'period' => allstat_goal_form_text($_POST['period'] ?? ''),
        'target' => allstat_goal_form_text($_POST['target'] ?? ''),
        'direction' => allstat_goal_form_text($_POST['direction'] ?? 'auto'),
        'note' => allstat_goal_form_text($_POST['note'] ?? ''),
    ];
    $result = allstat_goal_save($pdo, $postDomain, $goalId > 0 ? $goalId : null, $input, $userId);
    if ($result['ok']) {
        allstat_audit($pdo, $userId, null, 'goal_saved', 'domain_id=' . $postDomain . ', goal_id=' . (int) $result['id'] . ', metric=' . $metricKey . ', period=' . $input['period']);
        allstat_flash('ok', $result['message']);
        $savedFilter = preg_match('/^(month:\d{4}-\d{2}|year:\d{4})$/', $input['period']) ? $input['period'] : $backFilter;
        allstat_redirect($config, 'admin/goals.php?domain_id=' . $postDomain . '&period=' . rawurlencode($savedFilter));
    }

    // Chyba ve formuláři: bez přesměrování, ať o zadané hodnoty nepřijdeš (hláška se ukáže hned nahoře).
    allstat_flash('error', $result['message']);
    $formState = [
        'id' => $goalId > 0 ? $goalId : null,
        'metric_ref' => $metricKey . ':' . (int) $connectionRef,
        'period' => $input['period'],
        'target' => $input['target'],
        'direction' => in_array($input['direction'], ['up', 'down'], true) ? $input['direction'] : 'auto',
        'note' => $input['note'],
    ];
    $domainId = $postDomain;
    $filter = $backFilter;
} else {
    $domainId = $domains
        ? allstat_current_domain_id($pdo, $domains, filter_input(INPUT_GET, 'domain_id', FILTER_VALIDATE_INT) ?: null)
        : 0;
    $filter = allstat_goal_filter_value($_GET['period'] ?? 'current');
}

if (!$domains) {
    allstat_admin_header(t('Cíle'), 'goals', $user, $config);
    echo '<div class="callout"><div>' . t('Zatím není žádný aktivní web. Nejdřív ho přidej v části <a href="domains.php">Weby</a>.') . '</div></div>';
    allstat_admin_footer($config);
    exit;
}

$connections = allstat_goal_connections($pdo, $domainId);
$allGoals = allstat_goals_for_domain($pdo, $domainId);
$atLimit = count($allGoals) >= ALLSTAT_GOALS_MAX_PER_DOMAIN;
$mode = $formState !== null ? 'form' : 'list';

if ($mode === 'list' && isset($_GET['edit'])) {
    $editing = allstat_goal_get($pdo, (int) $_GET['edit'], $domainId);
    if (!$editing) {
        allstat_flash('error', t('Cíl neexistuje nebo patří jinému webu.'));
        allstat_redirect($config, 'admin/goals.php?domain_id=' . $domainId);
    }
    $formState = [
        'id' => $editing['id'],
        'metric_ref' => $editing['metric'] . ':' . $editing['connection_id'],
        'period' => $editing['period_type'] === 'year' ? 'year:' . substr($editing['period_start'], 0, 4) : 'month:' . substr($editing['period_start'], 0, 7),
        'target' => allstat_goal_input_number($editing['target']),
        'direction' => $editing['direction'],
        'note' => $editing['note'],
        'meta' => $editing,
    ];
    $mode = 'form';
} elseif ($mode === 'list' && isset($_GET['new'])) {
    if ($atLimit) {
        allstat_flash('error', t('Web může mít nejvýše {max} cílů. Smaž staré cíle, které už nepotřebuješ.', ['max' => ALLSTAT_GOALS_MAX_PER_DOMAIN]));
        allstat_redirect($config, 'admin/goals.php?domain_id=' . $domainId);
    }
    $formState = ['id' => null, 'metric_ref' => '', 'period' => 'month:' . $currentMonth, 'target' => '', 'direction' => 'auto', 'note' => ''];
    $mode = 'form';
}

$currentDomain = null;
foreach ($domains as $domain) {
    if ((int) $domain['id'] === $domainId) {
        $currentDomain = $domain;
    }
}

// Cíle podle filtru období.
$matchesFilter = static function (array $g) use ($filter, $currentMonth, $currentYear): bool {
    $key = $g['period_type'] === 'year' ? 'year:' . substr($g['period_start'], 0, 4) : 'month:' . substr($g['period_start'], 0, 7);

    return match (true) {
        $filter === 'all' => true,
        $filter === 'current' => $key === 'month:' . $currentMonth || $key === 'year:' . $currentYear,
        default => $key === $filter,
    };
};
$goals = array_values(array_filter($allGoals, $matchesFilter));
$evaluations = array_map(static fn (array $g): array => allstat_goal_evaluate($pdo, $g, $connections, $today), $goals);

// Výběr období ve filtru: aktuální, všechna a období, pro která web cíle má.
$periodOptions = [];
foreach ($allGoals as $g) {
    $key = $g['period_type'] === 'year' ? 'year:' . substr($g['period_start'], 0, 4) : 'month:' . substr($g['period_start'], 0, 7);
    $periodOptions[$key] = allstat_goal_period_label($g['period_type'], $g['period_start']);
}
if (!in_array($filter, ['current', 'all'], true) && !isset($periodOptions[$filter])) {
    $periodOptions[$filter] = str_starts_with($filter, 'year:')
        ? allstat_goal_period_label('year', substr($filter, 5) . '-01-01')
        : allstat_goal_period_label('month', substr($filter, 6) . '-01');
}
krsort($periodOptions);

// Kopie na další měsíc: měsíc, který seznam právě ukazuje (aktuální nebo vybraný), když v něm jsou měsíční cíle.
$copyMonth = $filter === 'current' ? $currentMonth : (str_starts_with($filter, 'month:') ? substr($filter, 6) : null);
$copyCount = $copyMonth === null ? 0 : count(array_filter($allGoals, static fn (array $g): bool => $g['period_type'] === 'month' && substr($g['period_start'], 0, 7) === $copyMonth));
$copyNextLabel = $copyMonth !== null ? allstat_goal_period_label('month', (new DateTimeImmutable($copyMonth . '-01'))->modify('first day of next month')->format('Y-m-d')) : '';

// Formulář: metriky webu a metriky každého napojení, období (12 měsíců zpět až 12 dopředu, roky kolem dneška).
$metricGroups = [];
$unitHint = static function (array $meta, string $currency): string {
    return match ($meta['unit']) {
        'percent' => ' (%)',
        'multiple' => ' (×)',
        'money' => $currency !== '' ? ' (' . allstat_currency_label($currency) . ')' : '',
        default => '',
    };
};
$webOptions = [];
foreach ($metrics as $key => $meta) {
    if ($meta['group'] === 'web') {
        $webOptions[$key . ':0'] = t($meta['label']) . $unitHint($meta, '');
    }
}
$metricGroups[] = ['label' => t('Web (Google Analytics a Search Console)'), 'options' => $webOptions];
foreach ($connections as $conn) {
    $options = [];
    $currency = null;
    foreach ($metrics as $key => $meta) {
        if ($meta['group'] !== 'source' || !isset($meta['providers'][$conn['provider_key']])) {
            continue;
        }
        if ($meta['unit'] === 'money' && $currency === null) {
            $currency = in_array($conn['provider_key'], ['leadhub', 'ecomail'], true)
                ? allstat_email_currency($pdo, $conn['id'])
                : allstat_ads_currency($pdo, $conn['provider_key'], $conn['id'], $conn['label']);
        }
        $options[$key . ':' . $conn['id']] = t(allstat_goal_metric_label($key, $conn['provider_key'])) . $unitHint($meta, (string) $currency);
    }
    if ($options) {
        $groupLabel = $conn['name'] . ($conn['label'] !== '' && $conn['label'] !== $conn['name'] ? ': ' . $conn['label'] : '') . ($conn['is_enabled'] ? '' : ' (' . t('vypnuto') . ')');
        $metricGroups[] = ['label' => $groupLabel, 'options' => $options];
    }
}
$monthOptions = [];
for ($i = -12; $i <= 12; $i++) {
    $d = $today->modify('first day of this month')->modify(($i >= 0 ? '+' : '') . $i . ' months');
    $monthOptions['month:' . $d->format('Y-m')] = allstat_goal_period_label('month', $d->format('Y-m-d'));
}
$yearOptions = [];
for ($y = (int) $currentYear - 1; $y <= (int) $currentYear + 1; $y++) {
    $yearOptions['year:' . $y] = allstat_goal_period_label('year', $y . '-01-01');
}
if ($formState !== null && $formState['period'] !== '' && !isset($monthOptions[$formState['period']]) && !isset($yearOptions[$formState['period']])) {
    if (preg_match('/^month:(\d{4}-\d{2})$/', $formState['period'], $m)) {
        $monthOptions[$formState['period']] = allstat_goal_period_label('month', $m[1] . '-01');
        ksort($monthOptions);
    } elseif (preg_match('/^year:(\d{4})$/', $formState['period'], $m)) {
        $yearOptions[$formState['period']] = allstat_goal_period_label('year', $m[1] . '-01-01');
        ksort($yearOptions);
    }
}

$filterQuery = '&amp;period=' . h(rawurlencode($filter));
$headActions = '';
if (!$atLimit) {
    $headActions = '<a class="btn btn-primary" href="goals.php?domain_id=' . (int) $domainId . $filterQuery . '&amp;new=1">' . allstat_icon('plus', 'icon-sm') . '<span>' . h(t('Nový cíl')) . '</span></a>';
}
allstat_admin_header(t('Cíle'), 'goals', $user, $config, null, [
    'sub' => t('Měsíční a roční cíle webu s tempem plnění a prognózou konce období. Plnění vidí všichni, kdo mají k webu přístup: na Přehledu, cíle reklam i v Reklamě napříč platformami a cíle zdroje v jeho detailu.'),
    'actions' => $headActions,
]);

/** Štítek stavu plnění. */
$statusPill = static fn (array $ev): string => '<span class="status ' . allstat_goal_status_tone($ev['status']) . '"><span class="dot"></span>' . h(t(allstat_goal_status_label($ev['status'], $ev['direction']))) . '</span>';
?>
<?php if ($mode === 'form'): $isNew = $formState['id'] === null; ?>
<section class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title"><?= h($isNew ? t('Nový cíl') : t('Upravit cíl')) ?> <small>(<?= h($currentDomain['url'] ?? '') ?>)</small></h2>
            <p class="card-desc"><?= h(t('Cíl je cílová hodnota jedné metriky za měsíc nebo rok. Metriky zdrojů se počítají vždy z jednoho napojení, částky v jeho měně.')) ?></p>
        </div>
        <div class="form-actions">
            <a class="btn btn-secondary" href="goals.php?domain_id=<?= (int) $domainId ?><?= $filterQuery ?>"><span><?= h(t('Zpět na seznam')) ?></span></a>
        </div>
    </div>
    <div class="card-body">
        <form method="post" class="section">
            <?= allstat_csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="domain_id" value="<?= (int) $domainId ?>">
            <input type="hidden" name="id" value="<?= (int) ($formState['id'] ?? 0) ?>">
            <input type="hidden" name="filter" value="<?= h($filter) ?>">
            <div class="form-grid">
                <label class="field">
                    <span class="field-label"><?= h(t('Metrika')) ?></span>
                    <select class="input" name="metric_ref" required>
                        <option value=""<?= $formState['metric_ref'] === '' ? ' selected' : '' ?>><?= h(t('Vyber metriku…')) ?></option>
                        <?php
                        $knownRef = false;
                        foreach ($metricGroups as $group): ?>
                            <optgroup label="<?= h($group['label']) ?>">
                                <?php foreach ($group['options'] as $value => $label): $knownRef = $knownRef || $value === $formState['metric_ref']; ?>
                                    <option value="<?= h($value) ?>"<?= $value === $formState['metric_ref'] ? ' selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                        <?php if (!$knownRef && $formState['metric_ref'] !== '' && isset($formState['meta'])): ?>
                            <option value="<?= h($formState['metric_ref']) ?>" selected><?= h(t(allstat_goal_metric_label($formState['meta']['metric']))) ?> (<?= h(t('napojení bylo odstraněno')) ?>)</option>
                        <?php endif; ?>
                    </select>
                    <span class="field-help"><?= h(t('Metriky webu jsou z Google Analytics a Search Console, další jsou po napojených zdrojích webu.')) ?></span>
                </label>
                <label class="field">
                    <span class="field-label"><?= h(t('Období')) ?></span>
                    <select class="input" name="period" required>
                        <optgroup label="<?= h(t('Měsíc')) ?>">
                            <?php foreach ($monthOptions as $value => $label): ?><option value="<?= h($value) ?>"<?= $value === $formState['period'] ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                        </optgroup>
                        <optgroup label="<?= h(t('Rok')) ?>">
                            <?php foreach ($yearOptions as $value => $label): ?><option value="<?= h($value) ?>"<?= $value === $formState['period'] ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                        </optgroup>
                    </select>
                </label>
                <label class="field">
                    <span class="field-label"><?= h(t('Cílová hodnota')) ?></span>
                    <input class="input" type="text" name="target" inputmode="decimal" required maxlength="20" autocomplete="off" value="<?= h($formState['target']) ?>" placeholder="<?= h(t('Např. 12 500')) ?>">
                    <span class="field-help"><?= h(t('U poměrů v procentech (15 = 15 %), u ROAS násobek (4 = 4×), částky v měně zdroje.')) ?></span>
                </label>
                <label class="field">
                    <span class="field-label"><?= h(t('Směr')) ?></span>
                    <select class="input" name="direction">
                        <option value="auto"<?= $formState['direction'] === 'auto' ? ' selected' : '' ?>><?= h(t('Podle metriky')) ?></option>
                        <option value="up"<?= $formState['direction'] === 'up' ? ' selected' : '' ?>><?= h(t('Víc je lépe (cíl k dosažení)')) ?></option>
                        <option value="down"<?= $formState['direction'] === 'down' ? ' selected' : '' ?>><?= h(t('Méně je lépe (strop)')) ?></option>
                    </select>
                    <span class="field-help"><?= h(t('Podle metriky: útrata, PNO a cena za konverzi jsou strop, ostatní cíl k dosažení.')) ?></span>
                </label>
                <label class="field field-full">
                    <span class="field-label"><?= h(t('Poznámka')) ?> <span class="is-muted"><?= h(t('(nepovinná)')) ?></span></span>
                    <input class="input" type="text" name="note" maxlength="<?= ALLSTAT_GOALS_NOTE_LENGTH ?>" value="<?= h($formState['note']) ?>" placeholder="<?= h(t('Např. podle marketingového plánu na rok 2027')) ?>">
                </label>
            </div>
            <?php if (!$isNew && isset($formState['meta'])): $gm = $formState['meta']; ?>
                <p class="field-help"><?= h(t('Založil {name} {date}.', ['name' => $gm['created_by_name'] !== '' ? $gm['created_by_name'] : t('neznámý uživatel'), 'date' => allstat_date_label($gm['created_at'], true)])) ?><?php if ($gm['updated_at'] !== '' && $gm['updated_at'] !== $gm['created_at']): ?> <?= h(t('Naposledy upravil {name} {date}.', ['name' => $gm['updated_by_name'] !== '' ? $gm['updated_by_name'] : t('neznámý uživatel'), 'date' => allstat_date_label($gm['updated_at'], true)])) ?><?php endif; ?></p>
            <?php endif; ?>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= h(t('Uložit cíl')) ?></button>
                <a class="btn btn-secondary" href="goals.php?domain_id=<?= (int) $domainId ?><?= $filterQuery ?>"><?= h(t('Zrušit')) ?></a>
            </div>
        </form>
    </div>
</section>
<?php endif; ?>

<section class="card" aria-labelledby="goals-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="goals-title"><?= h(t('Cíle webu')) ?></h2>
            <p class="card-desc"><?= h(t('Skutečnost a prognóza jsou k poslednímu dni s daty. Stav ukazuje, jestli cíl při dosavadním tempu do konce období splníš.')) ?></p>
        </div>
        <?php if ($copyMonth !== null && $copyCount > 0): ?>
            <form method="post" class="form-actions">
                <?= allstat_csrf_field() ?>
                <input type="hidden" name="action" value="copy_month">
                <input type="hidden" name="domain_id" value="<?= (int) $domainId ?>">
                <input type="hidden" name="month" value="<?= h($copyMonth) ?>">
                <input type="hidden" name="filter" value="<?= h($filter) ?>">
                <button class="btn btn-secondary btn-sm" type="submit" title="<?= h(t('Měsíční cíle z {from} se zkopírují na {to}, které tam ještě nejsou. Hodnoty pak můžeš upravit.', ['from' => allstat_goal_period_label('month', $copyMonth . '-01'), 'to' => $copyNextLabel])) ?>"><?= allstat_icon('copy', 'icon-sm') ?><span><?= h(t('Zkopírovat na {month}', ['month' => $copyNextLabel])) ?></span></button>
            </form>
        <?php endif; ?>
    </div>
    <form method="get" class="filterbar">
        <label class="field"><span class="field-label"><?= h(t('Web')) ?></span>
            <select class="input" name="domain_id" data-autosubmit>
                <?php foreach ($domains as $domain): ?><option value="<?= (int) $domain['id'] ?>"<?= (int) $domain['id'] === $domainId ? ' selected' : '' ?>><?= h($domain['url']) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="field"><span class="field-label"><?= h(t('Období')) ?></span>
            <select class="input" name="period" data-autosubmit>
                <option value="current"<?= $filter === 'current' ? ' selected' : '' ?>><?= h(t('Aktuální: {month} a {year}', ['month' => allstat_goal_period_label('month', $currentMonth . '-01'), 'year' => allstat_goal_period_label('year', $currentYear . '-01-01')])) ?></option>
                <?php foreach ($periodOptions as $value => $label): ?><option value="<?= h($value) ?>"<?= $value === $filter ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                <option value="all"<?= $filter === 'all' ? ' selected' : '' ?>><?= h(t('Všechna období')) ?></option>
            </select>
        </label>
    </form>
    <?php if ($evaluations): ?>
    <div class="table-wrap">
        <table class="table table-data">
            <colgroup><col class="col-xl"><col class="col-md"><col class="col-md"><col class="col-md"><col class="col-md"><col class="col-md"><col class="col-sm"></colgroup>
            <thead><tr>
                <th scope="col"><?= h(t('Metrika')) ?></th>
                <th scope="col"><?= h(t('Období')) ?></th>
                <th scope="col" class="num"><?= h(t('Cíl')) ?></th>
                <th scope="col" class="num"><?= h(t('Skutečnost')) ?></th>
                <th scope="col" class="num"><?= h(t('Prognóza')) ?></th>
                <th scope="col"><?= h(t('Stav')) ?></th>
                <th scope="col" data-no-sort><span class="sr-only"><?= h(t('Akce')) ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($evaluations as $ev): $g = $ev['goal']; $gid = (int) $g['id'];
                $name = t($ev['label']);
                $help = (string) (allstat_goal_metrics()[$g['metric']]['help'] ?? '');
                $source = $ev['source'] !== '' ? $ev['source'] : t('napojení bylo odstraněno');
                $conn = $connections[$g['connection_id']] ?? null;
                ?>
                <tr>
                    <td class="is-wrap">
                        <div class="name-stack">
                            <span class="name-main"<?= $help !== '' ? ' title="' . h(t($help)) . '"' : '' ?>><?= h($name) ?></span>
                            <span class="name-sub"><?= h($source) ?><?= $conn !== null && !$conn['is_enabled'] ? ' (' . h(t('vypnuto')) . ')' : '' ?></span>
                            <?php if ($g['note'] !== ''): ?><span class="name-sub is-muted"><?= h($g['note']) ?></span><?php endif; ?>
                        </div>
                    </td>
                    <td class="ellipsis"><?= h(allstat_goal_period_label($g['period_type'], $g['period_start'])) ?></td>
                    <td class="num" data-sort="<?= h((string) $ev['target']) ?>">
                        <div class="name-stack"><span><?= h(allstat_goal_format($ev['target'], $ev['unit'], $ev['currency'])) ?></span><span class="name-sub"><?= h($g['direction'] === 'down' ? t('strop') : t('k dosažení')) ?></span></div>
                    </td>
                    <td class="num" data-sort="<?= $ev['actual'] === null ? '' : h((string) $ev['actual']) ?>">
                        <div class="name-stack"><span><?= h(allstat_goal_format($ev['actual'], $ev['unit'], $ev['currency'])) ?></span><?php if ($ev['zeroBase']): ?><span class="name-sub"><?= h(t(allstat_goal_zero_base_label($ev['goal']['metric']))) ?></span><?php elseif ($ev['progress'] !== null): ?><span class="name-sub"><?= h(t('{pct} z cíle', ['pct' => allstat_goal_progress_label($ev['progress'])])) ?></span><?php endif; ?></div>
                    </td>
                    <td class="num" data-sort="<?= $ev['forecast'] === null ? '' : h((string) $ev['forecast']) ?>"><?= h($ev['method'] === 'ratio' || $ev['final'] ? '–' : allstat_goal_format($ev['forecast'], $ev['unit'], $ev['currency'])) ?></td>
                    <td><?= $statusPill($ev) ?></td>
                    <td>
                        <div class="cell-actions dropdown">
                            <a class="btn-icon btn-sm" href="goals.php?domain_id=<?= (int) $domainId ?><?= $filterQuery ?>&amp;edit=<?= $gid ?>" title="<?= h(t('Upravit')) ?>" aria-label="<?= h(t('Upravit')) ?>: <?= h($name) ?>"><?= allstat_icon('pencil', 'icon-sm') ?></a>
                            <button type="button" class="btn-icon btn-sm" aria-label="<?= h(t('Další akce pro {name}', ['name' => $name])) ?>" aria-haspopup="true" aria-expanded="false" data-menu-toggle="goal-menu-<?= $gid ?>"><?= allstat_icon('ellipsis', 'icon-sm') ?></button>
                            <div class="menu menu-end" id="goal-menu-<?= $gid ?>" hidden>
                                <form method="post" data-confirm="<?= h(t('Smazat cíl „{name}“ ({period})? Nedá se to vrátit.', ['name' => $name, 'period' => allstat_goal_period_label($g['period_type'], $g['period_start'])])) ?>">
                                    <?= allstat_csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="domain_id" value="<?= (int) $domainId ?>">
                                    <input type="hidden" name="id" value="<?= $gid ?>">
                                    <input type="hidden" name="filter" value="<?= h($filter) ?>">
                                    <button class="menu-item is-danger" type="submit"><?= allstat_icon('trash-2', 'icon-sm') ?><span><?= h(t('Smazat')) ?></span></button>
                                </form>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty">
        <span class="empty-desc"><?= h($allGoals
            ? t('Pro vybrané období web žádné cíle nemá. Vyber jiné období, nebo přidej nový cíl.')
            : t('Tento web zatím nemá žádný cíl. Klikni na „Nový cíl“ a nastav třeba návštěvy nebo útratu za reklamu na tento měsíc.')) ?></span>
    </div>
    <?php endif; ?>
    <?php if ($atLimit): ?><div class="card-foot"><?= h(t('Web má maximální počet cílů ({count}). Nový přidáš po smazání některého ze starých.', ['count' => ALLSTAT_GOALS_MAX_PER_DOMAIN])) ?></div><?php endif; ?>
</section>

<details class="card note">
    <summary><?= allstat_icon('info', 'icon') ?><span><?= h(t('Jak se počítá plnění')) ?></span><?= allstat_icon('chevron-down', 'note-chev') ?></summary>
    <div class="note-body">
        <p><?= t('<strong>Skutečnost</strong> je součet za dny období do posledního dne s daty, nejpozději do včerejška. Search Console má zpoždění 2 až 3 dny; dny, za které data ještě nejsou, se nepočítají jako nula, jen se s nimi ještě nepočítá.') ?></p>
        <p><?= t('<strong>Očekávaný stav</strong> ukazuje, kde by skutečnost měla být, aby se cíl splnil. Když jsou data za celé stejné období loni, rozloží se cíl podle loňského průběhu (sezónně), jinak rovnoměrně na všechny dny. <strong>Prognóza</strong> stejným tempem dopočítá konec období.') ?></p>
        <p><?= t('<strong>Stavové metriky</strong> (sledující, odběratelé seznamu) se nesčítají: platí hodnota k poslednímu dni s daty a tempo se měří od stavu na začátku období. <strong>Poměry</strong> (konverzní poměr, PNO, ROAS, cena za konverzi) se počítají z poměru součtů za období.') ?></p>
        <p><?= t('<strong>Méně je lépe</strong> (útrata, PNO, cena za konverzi): cíl je strop. Jakmile ho skutečnost překročí, je cíl překročený; dodržený je až po konci období.') ?></p>
    </div>
</details>
<?php allstat_admin_footer($config); ?>
