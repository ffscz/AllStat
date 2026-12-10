<?php

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_layout.php';

$pdo = allstat_admin_require_database($pdo, $config);
$user = allstat_require_user($pdo, $config);
$isAdmin = ($user['role'] ?? '') === 'admin';
// Správce vždy; běžný uživatel jen když mu správce v Nastavení povolil zápis událostí (číst je může v grafech i tak).
if (!allstat_annotation_can_add($pdo, $user)) {
    http_response_code(403);
    exit(t('K této stránce nemáte oprávnění.'));
}

$categories = allstat_annotation_categories();
$domains = allstat_admin_domains($pdo, false);
$domainIds = array_map(static fn (array $d): int => (int) $d['id'], $domains);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

/** Návrat do přehledu, odkud uživatel přišel (jen adresa uvnitř AllStatu), jinak null. */
$safeNext = static function (mixed $value) use ($config): ?string {
    $next = is_string($value) ? trim($value) : '';

    return $next !== '' && allstat_is_local_next($config, $next) ? $next : null;
};

/** Přesměrování po uložení: zpět do přehledu, nebo na seznam událostí webu. */
$finish = static function (int $domainId, ?string $next, ?int $year = null) use ($config): never {
    if ($next !== null) {
        header('Location: ' . $next);
        exit;
    }
    allstat_redirect($config, 'admin/annotations.php?domain_id=' . $domainId . ($year ? '&year=' . $year : ''));
};

$formState = null;
$next = $safeNext($_POST['next'] ?? $_GET['next'] ?? null);

if ($isPost) {
    allstat_csrf_check();

    $postDomain = (int) ($_POST['domain_id'] ?? 0);
    if (!in_array($postDomain, $domainIds, true)) {
        allstat_flash('error', t('Web neexistuje nebo není aktivní.'));
        allstat_redirect($config, 'admin/annotations.php');
    }
    allstat_remember_domain_id($postDomain);

    $action = (string) ($_POST['action'] ?? 'save');
    $annotationId = (int) ($_POST['id'] ?? 0);
    $existing = $annotationId > 0 ? allstat_annotation_get($pdo, $annotationId, $postDomain) : null;
    if ($annotationId > 0 && (!$existing || !allstat_annotation_can_edit($pdo, $user, $existing))) {
        allstat_flash('error', t('Událost neexistuje, patří jinému webu, nebo ji nesmíš měnit.'));
        $finish($postDomain, $next);
    }

    if ($action === 'delete') {
        if ($existing && allstat_annotation_delete($pdo, $annotationId, $postDomain)) {
            allstat_audit($pdo, (int) $user['id'], null, 'annotation_deleted', 'domain_id=' . $postDomain . ', annotation_id=' . $annotationId . ', title=' . $existing['title']);
            allstat_flash('ok', t('Událost „{title}“ byla smazána.', ['title' => $existing['title']]));
        } else {
            allstat_flash('error', t('Událost se nepodařilo smazat.'));
        }
        $finish($postDomain, $next);
    }

    $input = [
        'date_from' => is_string($_POST['date_from'] ?? null) ? $_POST['date_from'] : '',
        'date_to' => is_string($_POST['date_to'] ?? null) ? $_POST['date_to'] : '',
        'title' => is_string($_POST['title'] ?? null) ? $_POST['title'] : '',
        'note' => is_string($_POST['note'] ?? null) ? $_POST['note'] : '',
        'category' => is_string($_POST['category'] ?? null) ? $_POST['category'] : 'other',
    ];
    $result = allstat_annotation_save($pdo, $postDomain, $existing ? $annotationId : null, $input, (int) $user['id']);
    if ($result['ok']) {
        allstat_audit($pdo, (int) $user['id'], null, 'annotation_saved', 'domain_id=' . $postDomain . ', annotation_id=' . (int) $result['id']);
        allstat_flash('ok', $result['message']);
        $finish($postDomain, $next, (int) substr($input['date_from'], 0, 4) ?: null);
    }

    // Chyba ve formuláři: bez přesměrování, ať zadaný text nezmizí (hláška se ukáže nahoře).
    allstat_flash('error', $result['message']);
    $formState = ['id' => $existing ? $annotationId : null] + $input;
    $domainId = $postDomain;
} else {
    $domainId = $domains
        ? allstat_current_domain_id($pdo, $domains, filter_input(INPUT_GET, 'domain_id', FILTER_VALIDATE_INT) ?: null)
        : 0;
}

if (!$domains) {
    allstat_admin_header(t('Události'), 'annotations', $user, $config);
    echo '<div class="callout"><div>' . h(t('Zatím tu není žádný aktivní web.')) . '</div></div>';
    allstat_admin_footer($config);
    exit;
}

$mode = $formState !== null ? 'form' : 'list';
if ($mode === 'list' && isset($_GET['edit'])) {
    $editing = allstat_annotation_get($pdo, (int) $_GET['edit'], $domainId);
    if (!$editing || !allstat_annotation_can_edit($pdo, $user, $editing)) {
        allstat_flash('error', t('Událost neexistuje, patří jinému webu, nebo ji nesmíš měnit.'));
        allstat_redirect($config, 'admin/annotations.php?domain_id=' . $domainId);
    }
    $formState = [
        'id' => $editing['id'],
        'date_from' => $editing['date_from'],
        'date_to' => $editing['date_to'] !== $editing['date_from'] ? $editing['date_to'] : '',
        'title' => $editing['title'],
        'note' => $editing['note'],
        'category' => $editing['category'],
    ];
    $mode = 'form';
} elseif ($mode === 'list' && isset($_GET['new'])) {
    $prefill = allstat_annotation_parse_date($_GET['date'] ?? null) ?? (new DateTimeImmutable('today'))->format('Y-m-d');
    $formState = ['id' => null, 'date_from' => $prefill, 'date_to' => '', 'title' => '', 'note' => '', 'category' => 'campaign'];
    $mode = 'form';
}

$years = allstat_annotation_years($pdo, $domainId);
$yearParam = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
$year = $yearParam && in_array($yearParam, $years, true) ? $yearParam : null;
$annotations = allstat_annotations_for_domain($pdo, $domainId, $year);
$usersCanEdit = allstat_annotations_users_can_edit($pdo);

$currentDomain = null;
foreach ($domains as $domain) {
    if ((int) $domain['id'] === $domainId) {
        $currentDomain = $domain;
    }
}
$listUrl = 'annotations.php?domain_id=' . $domainId;

$headActions = $mode === 'list'
    ? '<a class="btn btn-primary" href="' . h($listUrl . '&new=1') . '">' . allstat_icon('plus', 'icon-sm') . '<span>' . h(t('Přidat událost')) . '</span></a>'
    : '';
allstat_admin_header(t('Události'), 'annotations', $user, $config, null, [
    'sub' => t('Kampaně, změny webu, výpadky nebo svátky, které vysvětlují výkyvy v datech. Ukazují se jako značky v grafech, v reportu Analyzovat s AI a v AI konektoru.'),
    'actions' => $headActions,
]);
?>
<?php if ($mode === 'form'): $isNew = $formState['id'] === null; ?>
<section class="card">
    <div class="card-head">
        <div>
            <h2 class="card-title"><?= h($isNew ? t('Nová událost') : t('Upravit událost')) ?> <small>(<?= h($currentDomain['url'] ?? '') ?>)</small></h2>
            <p class="card-desc"><?= h(t('Jednodenní událost má jen datum začátku. U delší (kampaň, výpadek) vyplň i konec.')) ?></p>
        </div>
    </div>
    <div class="card-body">
        <form method="post" class="form-grid">
            <?= allstat_csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="domain_id" value="<?= (int) $domainId ?>">
            <input type="hidden" name="id" value="<?= (int) ($formState['id'] ?? 0) ?>">
            <?php if ($next !== null): ?><input type="hidden" name="next" value="<?= h($next) ?>"><?php endif; ?>
            <label class="field">
                <span class="field-label"><?= h(t('Začátek')) ?></span>
                <input class="input" type="date" name="date_from" required value="<?= h((string) $formState['date_from']) ?>">
            </label>
            <label class="field">
                <span class="field-label"><?= h(t('Konec (nepovinné)')) ?></span>
                <input class="input" type="date" name="date_to" value="<?= h((string) $formState['date_to']) ?>">
                <span class="field-help"><?= h(t('Nejvýš {days} dní od začátku.', ['days' => ALLSTAT_ANNOTATION_MAX_DAYS])) ?></span>
            </label>
            <label class="field">
                <span class="field-label"><?= h(t('Název')) ?></span>
                <input class="input" type="text" name="title" required maxlength="<?= ALLSTAT_ANNOTATION_TITLE_MAX ?>" value="<?= h((string) $formState['title']) ?>" placeholder="<?= h(t('Např. Spuštění jarní kampaně')) ?>">
            </label>
            <label class="field">
                <span class="field-label"><?= h(t('Kategorie')) ?></span>
                <select class="input" name="category">
                    <?php foreach ($categories as $key => $label): ?><option value="<?= h($key) ?>"<?= $formState['category'] === $key ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="field field-full">
                <span class="field-label"><?= h(t('Poznámka (nepovinné)')) ?></span>
                <textarea class="input" name="note" rows="3" maxlength="<?= ALLSTAT_ANNOTATION_NOTE_MAX ?>" placeholder="<?= h(t('Co se stalo a proč na tom záleží, třeba rozpočet kampaně nebo co přesně se na webu změnilo.')) ?>"><?= h((string) $formState['note']) ?></textarea>
                <span class="field-help"><?= h(t('Název i poznámku uvidí všichni, kdo mají přístup k webu, a dostane je i AI v reportu.')) ?></span>
            </label>
            <div class="form-actions field-full">
                <button class="btn btn-primary" type="submit"><?= h(t('Uložit událost')) ?></button>
                <a class="btn btn-secondary" href="<?= h($next ?? $listUrl) ?>"><?= h(t('Zrušit')) ?></a>
            </div>
        </form>
    </div>
</section>
<?php endif; ?>

<section class="card" aria-labelledby="annotations-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="annotations-title"><?= h(t('Události webu')) ?></h2>
        </div>
    </div>
    <div class="filterbar">
        <form method="get" class="filterbar-form">
            <label class="sr-only" for="annotations-domain"><?= h(t('Web')) ?></label>
            <select class="input" id="annotations-domain" name="domain_id" data-autosubmit aria-label="<?= h(t('Web')) ?>">
                <?php foreach ($domains as $domain): ?><option value="<?= (int) $domain['id'] ?>"<?= (int) $domain['id'] === $domainId ? ' selected' : '' ?>><?= h($domain['url']) ?></option><?php endforeach; ?>
            </select>
            <?php if (count($years) > 1): ?>
            <label class="sr-only" for="annotations-year"><?= h(t('Rok')) ?></label>
            <select class="input" id="annotations-year" name="year" data-autosubmit aria-label="<?= h(t('Rok')) ?>">
                <option value=""><?= h(t('Všechny roky')) ?></option>
                <?php foreach ($years as $y): ?><option value="<?= (int) $y ?>"<?= $y === $year ? ' selected' : '' ?>><?= (int) $y ?></option><?php endforeach; ?>
            </select>
            <?php endif; ?>
        </form>
    </div>
    <?php if ($annotations): ?>
    <div class="table-wrap">
        <table class="table table-data">
            <colgroup><col class="col-md"><col><col class="col-md"><col class="col-md"><col class="col-sm"></colgroup>
            <thead><tr><th scope="col"><?= h(t('Datum')) ?></th><th scope="col"><?= h(t('Událost')) ?></th><th scope="col"><?= h(t('Kategorie')) ?></th><th scope="col"><?= h(t('Zapsal')) ?></th><th scope="col" data-no-sort><span class="sr-only"><?= h(t('Akce')) ?></span></th></tr></thead>
            <tbody>
            <?php foreach ($annotations as $a): $aid = (int) $a['id']; $canEdit = allstat_annotation_can_edit($pdo, $user, $a, $usersCanEdit); ?>
                <tr>
                    <td class="is-nowrap" data-sort="<?= h($a['date_from']) ?>"><?= h(allstat_annotation_date_label($a)) ?></td>
                    <td class="is-wrap">
                        <div class="name-stack">
                            <span class="name-main"><?= h($a['title']) ?></span>
                            <?php if ($a['note'] !== ''): ?><span class="is-muted annotation-note"><?= h($a['note']) ?></span><?php endif; ?>
                        </div>
                    </td>
                    <td><span class="chip annotation-chip" data-category="<?= h($a['category']) ?>"><?= h($a['category_label']) ?></span></td>
                    <td class="ellipsis is-muted" title="<?= h($a['author']) ?>"><?= h($a['author'] !== '' ? $a['author'] : t('neznámý')) ?></td>
                    <td>
                        <?php if ($canEdit): ?>
                        <div class="cell-actions dropdown">
                            <a class="btn-icon btn-sm" href="<?= h($listUrl . '&edit=' . $aid) ?>" title="<?= h(t('Upravit')) ?>" aria-label="<?= h(t('Upravit')) ?>: <?= h($a['title']) ?>"><?= allstat_icon('pencil', 'icon-sm') ?></a>
                            <button type="button" class="btn-icon btn-sm" aria-label="<?= h(t('Další akce pro {name}', ['name' => $a['title']])) ?>" aria-haspopup="true" aria-expanded="false" data-menu-toggle="annotation-menu-<?= $aid ?>"><?= allstat_icon('ellipsis', 'icon-sm') ?></button>
                            <div class="menu menu-end" id="annotation-menu-<?= $aid ?>" hidden>
                                <form method="post" data-confirm="<?= h(t('Smazat událost „{title}“?', ['title' => $a['title']])) ?>">
                                    <?= allstat_csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="domain_id" value="<?= (int) $domainId ?>">
                                    <input type="hidden" name="id" value="<?= $aid ?>">
                                    <button class="menu-item is-danger" type="submit"><?= allstat_icon('trash-2', 'icon-sm') ?><span><?= h(t('Smazat')) ?></span></button>
                                </form>
                            </div>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty">
        <span class="empty-desc"><?= h($year ? t('V roce {year} tento web nemá žádnou událost.', ['year' => $year]) : t('Tento web zatím nemá žádnou událost. Zapiš třeba spuštění kampaně nebo změnu webu, v grafech pak hned uvidíš, co se kdy dělo.')) ?></span>
    </div>
    <?php endif; ?>
</section>

<?php if ($isAdmin): ?>
<details class="card note">
    <summary><?= allstat_icon('info', 'icon') ?><span><?= h(t('Kdo smí události zapisovat')) ?></span><?= allstat_icon('chevron-down', 'note-chev') ?></summary>
    <div class="note-body">
        <p><?= h(t('Události vidí v grafech každý, kdo má přístup k webu. Zapisovat je smí správce. Běžným uživatelům můžeš zápis povolit v Nastavení; pak smí přidávat události u webů, které vidí, a upravovat jen ty své.')) ?></p>
    </div>
</details>
<?php endif; ?>
<?php allstat_admin_footer($config); ?>
