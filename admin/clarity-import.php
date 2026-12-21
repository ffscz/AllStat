<?php

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_layout.php';

$pdo = allstat_admin_require_database($pdo, $config);
$user = allstat_require_user($pdo, $config);
// Správa je jen pro administrátora i pro čtení: stránka ukazuje všechny weby, běžný uživatel smí jen přehled a reporty svých webů.
allstat_require_admin($user);

require_once __DIR__ . '/../lib/clarity-csv.php';

$claritySourceId = (int) (allstat_fetch_one($pdo, "SELECT id FROM data_sources WHERE provider_key = 'clarity'")['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    allstat_csrf_check();
    allstat_require_admin($user);

    if ($claritySourceId === 0) {
        allstat_flash('error', t('Provider Microsoft Clarity není v katalogu zdrojů.'));
        allstat_redirect($config, 'admin/clarity-import.php');
    }

    if (($_POST['action'] ?? '') === 'cleanup') {
        $placeholders = implode(',', array_fill(0, count(ALLSTAT_CLARITY_KEYS), '?'));
        $statement = $pdo->prepare("DELETE FROM provider_metrics_daily WHERE source_id = ? AND metric_key NOT IN ($placeholders)");
        $statement->execute(array_merge([$claritySourceId], ALLSTAT_CLARITY_KEYS));
        $deleted = $statement->rowCount();
        allstat_audit($pdo, (int) $user['id'], null, 'clarity_legacy_purged', (string) $deleted);
        allstat_flash('ok', t('Smazáno {count} starých (nepoužívaných) řádků Clarity dat.', ['count' => $deleted]));
        allstat_redirect($config, 'admin/clarity-import.php');
    }

    $domainId = (int) ($_POST['domain_id'] ?? 0);
    // provider_metrics_daily is keyed per connection – resolve this domain's Clarity connection so the
    // imported rows line up with the dashboard (which reads by connection_id, not the catalog source_id).
    $clarityConnId = (int) (allstat_fetch_one($pdo, 'SELECT id FROM domain_sources WHERE domain_id = ? AND source_id = ? ORDER BY is_enabled DESC, id ASC LIMIT 1', [$domainId, $claritySourceId])['id'] ?? 0);
    if ($clarityConnId === 0) {
        allstat_flash('error', t('Pro tento web není napojená Microsoft Clarity. Přidej ji nejdřív ve Zdroje dat, pak importuj CSV.'));
        allstat_redirect($config, 'admin/clarity-import.php');
    }
    $file = $_FILES['csv'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) <= 0) {
        allstat_flash('error', t('Nahraj prosím CSV soubor exportovaný z Clarity.'));
        allstat_redirect($config, 'admin/clarity-import.php');
    }
    if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
        allstat_flash('error', t('Soubor je příliš velký (max 2 MB).'));
        allstat_redirect($config, 'admin/clarity-import.php');
    }

    $parsed = allstat_parse_clarity_csv((string) file_get_contents($file['tmp_name']));
    if (!$parsed['ok']) {
        allstat_flash('error', $parsed['message']);
        allstat_redirect($config, 'admin/clarity-import.php');
    }

    $dimRows = allstat_clarity_csv_store($pdo, $domainId, $claritySourceId, $clarityConnId, $parsed);

    // Import má celý včerejšek přesně, dopolední synchronizace ho nesmí přepsat posledními 24 hodinami.
    if ($parsed['date'] === (new DateTimeImmutable('yesterday'))->format('Y-m-d')) {
        require_once __DIR__ . '/../lib/sync.php';
        allstat_clarity_remember_day($pdo, $clarityConnId, $parsed['date'], 0);
    }

    allstat_audit($pdo, (int) $user['id'], null, 'clarity_csv_imported', $parsed['date'] . ' sessions=' . $parsed['sessions']);
    allstat_flash('ok', t('Importováno z Clarity CSV: {date}, {sessions} návštěv, {bots} botů, {metrics} metrik + {rows} řádků rozpadů.', ['date' => $parsed['date'], 'sessions' => allstat_number($parsed['sessions']), 'bots' => allstat_number($parsed['bots']), 'metrics' => count($parsed['scalars']), 'rows' => $dimRows]));
    allstat_redirect($config, 'admin/clarity-import.php');
}

$domains = allstat_admin_domains($pdo, false);
$preselect = allstat_current_domain_id($pdo, $domains, filter_input(INPUT_GET, 'domain_id', FILTER_VALIDATE_INT) ?: null);

$recent = $claritySourceId ? allstat_fetch_all($pdo, "
    SELECT d.url AS domain_url, pm.metric_date,
        MAX(CASE WHEN pm.metric_key = 'sessions' THEN pm.metric_value END) AS sessions,
        MAX(CASE WHEN pm.metric_key = 'bot_sessions' THEN pm.metric_value END) AS bot_sessions,
        SUM(pm.metric_key NOT IN ('sessions','bot_sessions')) AS dim_rows
    FROM provider_metrics_daily pm
    INNER JOIN domains d ON d.id = pm.domain_id
    WHERE pm.source_id = ?
    GROUP BY pm.domain_id, d.url, pm.metric_date
    ORDER BY pm.metric_date DESC
    LIMIT 40
", [$claritySourceId]) : [];

allstat_admin_header(t('Import Clarity CSV'), 'sources', $user, $config, 'clarity');
?>
<section class="card" aria-labelledby="clarity-import-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="clarity-import-title"><?= h(t('Import Microsoft Clarity CSV')) ?></h2>
            <p class="card-desc"><?= t('Clarity API neumí historii (jen poslední 1–3 dny), proto jde data doplnit ručně z exportu. Nahraj <strong>jednodenní</strong> export (Clarity → zvol „Dnes" nebo „Včera" → Export CSV). Uloží se návštěvy, boti, průměry (aktivní čas, scroll, stránky/relace) i rozpady (referrery, stránky, prohlížeče, smart events). Vícedenní souhrny (3 dny, celé období) nelze rozpadnout na dny.') ?> <?= h(t('Zařízení, operační systémy a země export nemá, u dne zůstanou uložené hodnoty.')) ?></p>
        </div>
    </div>
    <form method="post" enctype="multipart/form-data" class="card-body form-grid">
        <?= allstat_csrf_field() ?>
        <label class="field">
            <span class="field-label"><?= h(t('Web')) ?></span>
            <select class="input" name="domain_id" required>
                <?php foreach ($domains as $domain): ?>
                    <option value="<?= (int) $domain['id'] ?>" <?= $preselect === (int) $domain['id'] ? 'selected' : '' ?>><?= h($domain['url']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field"><span class="field-label"><?= h(t('Clarity CSV (jeden den)')) ?></span><input class="input" type="file" name="csv" accept=".csv,text/csv" required></label>
        <div class="form-actions field-full"><button class="btn btn-primary" type="submit"><?= h(t('Importovat')) ?></button></div>
    </form>
</section>

<section class="card" aria-labelledby="clarity-clean-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="clarity-clean-title"><?= h(t('Údržba dat')) ?></h2>
            <p class="card-desc"><?= h(t('Smaže stará nepoužívaná Clarity data (pozůstatky z dřívějšího syncu přes starý engine). Návštěvy, boti, průměry a rozpady zůstanou.')) ?></p>
        </div>
        <form method="post" data-confirm="<?= h(t('Smazat stará nepoužívaná Clarity data? Čisté metriky (návštěvy, boti, rozpady) zůstanou.')) ?>">
            <?= allstat_csrf_field() ?>
            <input type="hidden" name="action" value="cleanup">
            <button class="btn btn-secondary" type="submit"><?= h(t('Vyčistit stará Clarity data')) ?></button>
        </form>
    </div>
</section>

<section class="card card-clip" aria-labelledby="clarity-days-title">
    <div class="card-head">
        <div><h2 class="card-title" id="clarity-days-title"><?= h(t('Naimportované dny (Clarity)')) ?></h2></div>
    </div>
    <?php if ($recent): ?>
    <div class="table-wrap">
        <table class="table table-data">
            <colgroup><col class="col-md"><col><col class="col-md"><col class="col-md"><col class="col-lg"></colgroup>
            <thead><tr><th scope="col"><?= h(t('Datum')) ?></th><th scope="col"><?= h(t('Web')) ?></th><th scope="col"><?= h(t('Návštěvy')) ?></th><th scope="col"><?= h(t('Boti')) ?></th><th scope="col"><?= h(t('Metriky/rozpady (řádků)')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($recent as $row): ?>
                    <tr>
                        <td class="num"><?= h($row['metric_date']) ?></td>
                        <td class="ellipsis"><?= h($row['domain_url']) ?></td>
                        <td class="num"><?= h(allstat_number((float) ($row['sessions'] ?? 0))) ?></td>
                        <td class="num"><?= h(allstat_number((float) ($row['bot_sessions'] ?? 0))) ?></td>
                        <td class="num"><?= h(allstat_number((int) ($row['dim_rows'] ?? 0))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty">
        <span class="empty-title"><?= h(t('Zatím nic naimportováno. Nahraj jednodenní Clarity CSV výše.')) ?></span>
    </div>
    <?php endif; ?>
</section>
<?php allstat_admin_footer($config); ?>
