<?php

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_layout.php';
require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/delivery.php';

// Moje upozornění: každý přihlášený uživatel si sám zapíná typy zpráv po webech, které vidí (výchozí vypnuto).
$pdo = allstat_admin_require_database($pdo, $config);
$user = allstat_require_user($pdo, $config);
$isAdmin = ($user['role'] ?? '') === 'admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    allstat_csrf_check();
    $matrix = [];
    foreach ((array) ($_POST['sub'] ?? []) as $domainId => $types) {
        if (is_array($types)) {
            $matrix[(int) $domainId] = array_map(static fn ($v): bool => $v === '1', array_filter($types, 'is_string'));
        }
    }
    try {
        allstat_notify_save_subscriptions($pdo, $user, $matrix, $isAdmin && ($_POST['system'] ?? '') === '1');
        allstat_notify_save_weekly_day($pdo, (int) $user['id'], allstat_notify_weekly_day_clean($_POST['weekly_day'] ?? ''));
        allstat_flash('ok', t('Upozornění byla uložena.'));
    } catch (Throwable $exception) {
        error_log('AllStat notifications: ' . $exception->getMessage());
        allstat_flash('error', t('Upozornění se nepodařilo uložit.'));
    }
    allstat_redirect($config, 'admin/notifications.php');
}

$domains = allstat_notify_visible_domains($pdo, $user);
$subs = allstat_notify_user_subscriptions($pdo, (int) $user['id']);
$typeLabels = allstat_notify_type_labels();
$dayLabels = allstat_notify_weekly_day_labels();
$weeklyDay = allstat_notify_weekly_day_clean($user['notify_weekly_day'] ?? null);
$defaultDay = allstat_notify_weekly_default_day($pdo);
$hasDefault = allstat_delivery_default_profile($pdo) !== null;
$localeLabel = ALLSTAT_LOCALES[(string) ($user['locale'] ?? '')] ?? ALLSTAT_LOCALES[(string) allstat_setting($pdo, 'app.locale', 'cs')] ?? ALLSTAT_LOCALES['cs'];

allstat_admin_header(t('Moje upozornění'), 'notifications', $user, $config, null, [
    'sub' => allstat_nbsp(t('Zprávy chodí na {email}, jazyk zpráv: {language}.', ['email' => $user['email'], 'language' => $localeLabel])),
    'actions' => $isAdmin ? '<a class="btn btn-secondary" href="delivery.php">' . allstat_icon('send', 'icon-sm') . '<span>' . h(allstat_nbsp(t('Odesílání'))) . '</span></a>' : '',
]);
?>
<?php if (!$hasDefault): ?>
<div class="callout tone-warn" role="status">
    <?= allstat_icon('info', 'icon-sm') ?>
    <div><?php if ($isAdmin): ?><?= h(allstat_nbsp(t('Odesílání e-mailů zatím není nastavené. Volby se uloží a začnou platit, až založíš e-mailový profil.'))) ?> <a href="delivery.php"><?= h(allstat_nbsp(t('Nastavit odesílání'))) ?></a><?php else: ?><?= h(allstat_nbsp(t('Odesílání e-mailů zatím nenastavil správce. Volby se uloží a začnou platit, až ho nastaví.'))) ?><?php endif; ?></div>
</div>
<?php endif; ?>

<div class="callout" role="note">
    <?= allstat_icon('clock', 'icon-sm') ?>
    <div><?= h(allstat_nbsp(t('Upozornění chodí po synchronizaci dat, u většiny instalací jednou až dvakrát denně, ne okamžitě. Souhrn za víc webů může přijít ve víc e-mailech, když weby posílají přes různé odesílatele.'))) ?></div>
</div>

<form method="post" class="page-stack" data-bulk>
    <?= allstat_csrf_field() ?>
    <section class="card" aria-labelledby="subs-title">
        <div class="card-head">
            <div>
                <h2 class="card-title" id="subs-title"><?= h(allstat_nbsp(t('Zprávy o webech'))) ?> <small class="num"><?= count($domains) ?></small></h2>
                <p class="card-desc"><?php foreach ($typeLabels as $info): ?><strong><?= h($info['label']) ?>:</strong> <?= h($info['desc']) ?> <?php endforeach; ?></p>
            </div>
        </div>
        <?php if (!$domains): ?>
        <div class="empty"><span class="empty-desc"><?= h(allstat_nbsp(t('Nemáš přístup k žádnému webu.'))) ?></span></div>
        <?php else: ?>
        <div class="card-body section">
            <div class="form-actions">
                <?php if (count($domains) >= 8): ?><input class="input" type="search" placeholder="<?= h(allstat_nbsp(t('Hledat web'))) ?>" aria-label="<?= h(allstat_nbsp(t('Hledat web'))) ?>" data-bulk-filter><?php endif; ?>
                <?php foreach ($typeLabels as $type => $info): ?>
                <button class="btn btn-secondary btn-sm" type="button" data-col-toggle="<?= h($type) ?>"><?= h(allstat_nbsp(t('{type}: zapnout vše', ['type' => $info['label']]))) ?></button>
                <?php endforeach; ?>
                <button class="btn btn-secondary btn-sm" type="button" data-bulk-check="none"><?= h(allstat_nbsp(t('Vypnout vše'))) ?></button>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table table-data table-subs">
                <colgroup><col><?php foreach ($typeLabels as $info): ?><col class="col-md"><?php endforeach; ?></colgroup>
                <thead><tr><th scope="col"><?= h(allstat_nbsp(t('Web'))) ?></th><?php foreach ($typeLabels as $info): ?><th scope="col" data-no-sort><?= h($info['label']) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($domains as $domain): $did = $domain['id']; ?>
                    <tr data-bulk-item data-search="<?= h(mb_strtolower($domain['name'] . ' ' . $domain['url'])) ?>">
                        <th scope="row">
                            <div class="name-stack">
                                <span class="name-main ellipsis"><?= h($domain['name']) ?></span>
                                <span class="name-sub ellipsis"><?= h(allstat_normalize_host($domain['url'])) ?></span>
                            </div>
                        </th>
                        <?php foreach ($typeLabels as $type => $info): ?>
                        <td><label class="check"><input type="checkbox" name="sub[<?= $did ?>][<?= h($type) ?>]" value="1" data-col="<?= h($type) ?>"<?= !empty($subs['domains'][$did][$type]) ? ' checked' : '' ?>><span class="sr-only"><?= h($info['label'] . ', ' . $domain['name']) ?></span></label></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="field-help card-body" data-bulk-empty hidden><?= h(allstat_nbsp(t('Žádný web neodpovídá hledání.'))) ?></p>
        <?php endif; ?>
    </section>

    <section class="card" aria-labelledby="weekly-title">
        <div class="card-head">
            <div>
                <h2 class="card-title" id="weekly-title"><?= h(allstat_nbsp(t('Týdenní souhrn'))) ?></h2>
                <p class="card-desc"><?= h(allstat_nbsp(t('Souhrn je vždy za minulý týden (pondělí až neděle) a za weby se zapnutým Týdenním souhrnem. Přijde s první synchronizací dat ve zvolený den po {hour}:00, a když se data stahují jen v noci, až další den.', ['hour' => ALLSTAT_NOTIFY_WEEKLY_HOUR]))) ?></p>
            </div>
        </div>
        <div class="card-body form-grid">
            <label class="field">
                <span class="field-label"><?= h(allstat_nbsp(t('Posílat v den'))) ?></span>
                <select class="input" name="weekly_day">
                    <option value=""<?= $weeklyDay === null ? ' selected' : '' ?>><?= h(allstat_nbsp(t('Výchozí podle správce ({day})', ['day' => $dayLabels[$defaultDay]]))) ?></option>
                    <?php foreach ($dayLabels as $day => $label): ?>
                    <option value="<?= $day ?>"<?= $weeklyDay === $day ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
    </section>

    <?php if ($isAdmin): ?>
    <section class="card" aria-labelledby="system-title">
        <div class="card-head">
            <div>
                <h2 class="card-title" id="system-title"><?= h(allstat_nbsp(t('Systémové zprávy'))) ?></h2>
                <p class="card-desc"><?= h(allstat_nbsp(t('Jen pro správce: nová verze AllStatu, cron, který po výpadku znovu naběhl, nedoběhlé nebo opakovaně selhávající stahování dat, zprávy, které se nepodařilo odeslat, a bezpečnostní události (nový správce, připojení AI, výměna šifrovacího klíče, opakovaná neúspěšná přihlášení). Chodí vždy přes výchozí profil odesílání.'))) ?></p>
            </div>
        </div>
        <div class="card-body">
            <label class="check"><input type="checkbox" name="system" value="1"<?= $subs['system'] ? ' checked' : '' ?>><span><?= h(allstat_nbsp(t('Posílat mi systémové zprávy'))) ?></span></label>
        </div>
    </section>
    <?php endif; ?>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit"><?= h(allstat_nbsp(t('Uložit upozornění'))) ?></button>
    </div>
</form>
<script src="<?= h(allstat_asset_url($config, 'assets/js/delivery.js')) ?>" nonce="<?= h(allstat_nonce()) ?>"></script>
<?php allstat_admin_footer($config); ?>
