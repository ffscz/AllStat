<?php

require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_layout.php';
require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/delivery.php';

$pdo = allstat_admin_require_database($pdo, $config);
$user = allstat_require_user($pdo, $config);
allstat_require_admin($user);

/** Vybrané weby z formuláře přiřazení (pole domain_ids[]). @return list<int> */
function allstat_delivery_posted_domains(): array
{
    return array_values(array_filter(array_map('intval', array_filter((array) ($_POST['domain_ids'] ?? []), 'is_scalar')), static fn (int $id): bool => $id > 0));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    allstat_csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $actorId = (int) $user['id'];
    $back = 'admin/delivery.php';
    $result = null;

    switch ($action) {
        case 'save_profile':
            $result = allstat_delivery_save_profile($pdo, $config, $actorId, $_POST);
            if ($result['ok'] && (string) allstat_setting($pdo, 'delivery.app_url', '') === '' && ($detected = allstat_notify_detect_app_url($config)) !== '') {
                allstat_set_setting($pdo, 'delivery.app_url', $detected);
            }
            $back = $result['ok'] ? 'admin/delivery.php#profiles' : 'admin/delivery.php' . ((int) ($_POST['id'] ?? 0) > 0 ? '?edit=' . (int) $_POST['id'] : '') . '#profile-form';
            if (!$result['ok']) {
                // Vyplněné údaje bez tajemství zůstanou ve formuláři.
                $_SESSION['delivery_form_old'] = array_intersect_key(array_filter($_POST, 'is_string'), array_flip(['id', 'name', 'kind', 'smtp_host', 'smtp_port', 'smtp_security', 'smtp_user', 'from_email', 'from_name', 'reply_to', 'hourly_limit', 'make_default']));
            }
            break;
        case 'delete_profile':
            $result = allstat_delivery_delete_profile($pdo, $actorId, (int) ($_POST['id'] ?? 0));
            $back = 'admin/delivery.php#profiles';
            break;
        case 'set_default':
            $result = allstat_delivery_set_default($pdo, $actorId, (int) ($_POST['id'] ?? 0));
            $back = 'admin/delivery.php#profiles';
            break;
        case 'test_profile':
            $profile = allstat_delivery_profile($pdo, (int) ($_POST['id'] ?? 0));
            if ($profile) {
                @set_time_limit(60);
                $test = allstat_delivery_test_profile($pdo, $config, $profile, $user);
                if (allstat_delivery_is_email_kind((string) $profile['kind'])) {
                    $test['dns'] = allstat_delivery_sender_dns((string) $profile['from_email']);
                }
                $_SESSION['delivery_test'] = $test + ['profile' => (string) $profile['name']];
            } else {
                $result = ['ok' => false, 'message' => t('Profil neexistuje.')];
            }
            $back = 'admin/delivery.php#profiles';
            break;
        case 'assign_email':
            $result = allstat_delivery_assign_email($pdo, $actorId, allstat_delivery_posted_domains(), (int) ($_POST['email_profile_id'] ?? 0));
            $back = 'admin/delivery.php#assign';
            break;
        case 'webhook_add':
        case 'webhook_remove':
            $types = array_values(array_filter((array) ($_POST['types'] ?? []), 'is_string'));
            $result = allstat_delivery_assign_webhook($pdo, $actorId, allstat_delivery_posted_domains(), (int) ($_POST['webhook_profile_id'] ?? 0), $types, $action === 'webhook_remove');
            $back = 'admin/delivery.php#assign';
            break;
        case 'confirm_install':
            $count = allstat_delivery_confirm_install($pdo, $actorId, !empty($_POST['discard_pending']));
            $result = ['ok' => true, 'message' => tn($count, 'Odesílání z této instalace je potvrzené pro {count} profil.', 'Odesílání z této instalace je potvrzené pro {count} profily.', 'Odesílání z této instalace je potvrzené pro {count} profilů.')];
            break;
        case 'outbox_retry':
        case 'outbox_cancel':
            $result = allstat_outbox_admin_action($pdo, $actorId, (int) ($_POST['id'] ?? 0), $action === 'outbox_retry' ? 'retry' : 'cancel');
            $back = 'admin/delivery.php#outbox';
            break;
        case 'save_app_url':
            $url = rtrim(trim((string) ($_POST['app_url'] ?? '')), '/');
            $parts = $url !== '' ? parse_url($url) : null;
            if ($url !== '' && (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])
                || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || preg_match('/[\s<>"\']/', $url) === 1 || strlen($url) > 300)) {
                $result = ['ok' => false, 'message' => t('Adresa AllStatu musí být celá adresa začínající https:// (bez parametrů za otazníkem).')];
            } else {
                allstat_set_setting($pdo, 'delivery.app_url', $url);
                allstat_set_setting($pdo, 'notify.weekly_day', (string) (allstat_notify_weekly_day_clean($_POST['weekly_day'] ?? '') ?? 1));
                allstat_set_setting($pdo, 'delivery.list_unsubscribe', ($_POST['list_unsubscribe'] ?? '') === '1' ? '1' : '0');
                allstat_audit($pdo, $actorId, null, 'settings_updated', 'delivery.app_url,notify.weekly_day,delivery.list_unsubscribe');
                $result = ['ok' => true, 'message' => t('Nastavení zpráv bylo uloženo.')];
            }
            $back = 'admin/delivery.php#links';
            break;
        default:
            http_response_code(400);
            exit('Neznámá akce.');
    }

    if ($result !== null) {
        allstat_flash($result['ok'] ? 'ok' : 'error', $result['message']);
    }
    allstat_redirect($config, $back);
}

$profiles = allstat_delivery_profiles($pdo);
$profilesById = [];
foreach ($profiles as $p) {
    $profilesById[(int) $p['id']] = $p;
}
$emailProfiles = array_values(array_filter($profiles, static fn (array $p): bool => allstat_delivery_is_email_kind((string) $p['kind'])));
$webhookProfiles = array_values(array_filter($profiles, static fn (array $p): bool => !allstat_delivery_is_email_kind((string) $p['kind'])));
$default = null;
foreach ($emailProfiles as $p) {
    if ((int) ($p['is_default'] ?? 0) === 1) {
        $default = $p;
    }
}
$kindLabels = allstat_delivery_kind_labels();
$typeLabels = allstat_notify_type_labels();
$pause = allstat_delivery_pause_state($pdo, $profiles);
$fingerprintInfo = allstat_delivery_fingerprint_info();
$editing = isset($_GET['edit']) ? ($profilesById[(int) $_GET['edit']] ?? null) : null;
$old = is_array($_SESSION['delivery_form_old'] ?? null) ? $_SESSION['delivery_form_old'] : [];
unset($_SESSION['delivery_form_old']);
if ($old && (int) ($old['id'] ?? 0) !== (int) ($editing['id'] ?? 0)) {
    $old = [];
}
$form = $old + ($editing ?? []);
$formKind = $editing ? (string) $editing['kind'] : (string) ($form['kind'] ?? 'smtp');
$test = is_array($_SESSION['delivery_test'] ?? null) ? $_SESSION['delivery_test'] : null;
unset($_SESSION['delivery_test']);
$routes = allstat_delivery_routes($pdo);
$domains = allstat_admin_domains($pdo);
$preselect = (int) ($_GET['domain'] ?? 0);
$outbox = allstat_outbox_overview($pdo, 50);
$appUrl = (string) allstat_setting($pdo, 'delivery.app_url', '');
$weeklyDefault = allstat_notify_weekly_default_day($pdo);
$listUnsubscribe = allstat_delivery_list_unsubscribe($pdo);
$lastRun = (string) allstat_setting($pdo, 'delivery.last_run', '');
$statusLabels = ['pending' => t('Čeká'), 'sending' => t('Odesílá se'), 'sent' => t('Odesláno'), 'failed' => t('Neodesláno'), 'cancelled' => t('Zrušeno')];
$statusTones = ['pending' => 'pending', 'sending' => 'pending', 'sent' => 'ok', 'failed' => 'error', 'cancelled' => 'off'];
$typeNames = ['alerts' => $typeLabels['alerts']['label'], 'weekly' => $typeLabels['weekly']['label'], ALLSTAT_NOTIFY_SYSTEM => t('Systémová'), ALLSTAT_NOTIFY_TEST => t('Zkušební')];

allstat_admin_header(t('Odesílání'), 'delivery', $user, $config, null, [
    'sub' => allstat_nbsp(t('Profily pro e-maily a webhooky, jejich přiřazení k webům a fronta zpráv.')),
    'actions' => '<a class="btn btn-secondary" href="notifications.php">' . allstat_icon('bell', 'icon-sm') . '<span>' . h(allstat_nbsp(t('Moje upozornění'))) . '</span></a>'
        . '<a class="btn btn-primary" href="delivery.php#profile-form">' . allstat_icon('plus', 'icon-sm') . '<span>' . h(allstat_nbsp(t('Nový profil'))) . '</span></a>',
]);
?>
<?php if ($pause['web'] && $profiles): ?>
<div class="callout tone-down" role="alert" id="confirm-install">
    <?= allstat_icon('shield-check', 'icon-sm') ?>
    <div>
        <strong><?= h(allstat_nbsp(t('Odesílání je pozastavené.'))) ?></strong>
        <?= h(allstat_nbsp(t('AllStat teď běží na jiném počítači nebo v jiné složce, než kde byly profily nastavené. Je to kopie databáze (staging, lokální vývoj)? Pak nic nepotvrzuj, jinak by zprávy dostali skuteční lidé. Pokud jsi AllStat přestěhoval, odesílání odsud potvrď.'))) ?>
        <br><?= h(allstat_nbsp(t('Tato instalace: počítač {host}, složka {path}.', ['host' => $fingerprintInfo['host'], 'path' => $fingerprintInfo['path']]))) ?>
        <?php foreach ($pause['seen'] as $seen): if ($seen['fp'] === allstat_delivery_fingerprint()) { continue; } ?>
            <br><?= h(allstat_nbsp(t('Cron čeká na potvrzení: počítač {host}, složka {path} ({date}).', ['host' => $seen['host'], 'path' => $seen['path'], 'date' => allstat_date_label($seen['at'], true)]))) ?>
        <?php endforeach; ?>
        <form method="post" class="callout-actions" data-confirm="<?= h(allstat_nbsp(t('Potvrdit odesílání zpráv z této instalace?'))) ?>">
            <?= allstat_csrf_field() ?>
            <input type="hidden" name="action" value="confirm_install">
            <label class="check"><input type="checkbox" name="discard_pending" value="1" checked><span><?= h(allstat_nbsp(t('Zahodit zprávy, které mezitím čekaly'))) ?></span></label>
            <button class="btn btn-danger btn-sm" type="submit"><?= h(allstat_nbsp(t('Potvrdit odesílání odsud'))) ?></button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!$default): ?>
<div class="callout tone-warn" role="status">
    <?= allstat_icon('info', 'icon-sm') ?>
    <div><?= h(allstat_nbsp(t('Není nastavený výchozí e-mailový profil. Systémové zprávy a e-maily webů bez vlastního profilu se nebudou posílat. Založ profil SMTP nebo PHP mail(), první se stane výchozím sám.'))) ?></div>
</div>
<?php endif; ?>

<div class="callout" role="note">
    <?= allstat_icon('clock', 'icon-sm') ?>
    <div><?= h(allstat_nbsp(t('Zprávy se posílají po synchronizaci v cronu, u většiny instalací jednou až dvakrát denně, ne okamžitě. Neúspěšné odeslání se zkusí ještě dvakrát s delším odstupem. Ve webové stránce odchází jen zkušební zpráva.'))) ?>
        <?= $lastRun !== '' ? h(allstat_nbsp(t('Fronta naposledy zpracována {date}.', ['date' => allstat_date_label($lastRun, true)]))) : h(allstat_nbsp(t('Fronta zatím nebyla zpracována.'))) ?></div>
</div>

<section class="card" id="profiles" aria-labelledby="profiles-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="profiles-title"><?= h(allstat_nbsp(t('Profily odesílání'))) ?> <small class="num"><?= count($profiles) ?></small></h2>
            <p class="card-desc"><?= h(allstat_nbsp(t('E-mailový profil určuje server a odesílatele; zprávy dostanou uživatelé, kteří si je zapnou. Webhook do kanálu v Teams, Slacku nebo Discordu je volitelný doplněk. Výchozí profil platí pro systémové zprávy a weby bez vlastního profilu.'))) ?></p>
        </div>
    </div>
    <?php if ($test): ?>
    <div class="card-body section">
        <div class="callout <?= $test['ok'] ? 'tone-up' : 'tone-down' ?>" role="status">
            <?= allstat_icon($test['ok'] ? 'check' : 'info', 'icon-sm') ?>
            <div>
                <strong><?= h(allstat_nbsp(t('Test profilu {name}:', ['name' => $test['profile']]))) ?></strong> <?= h(allstat_nbsp($test['message'])) ?>
                <?php foreach (($test['dns'] ?? []) as $dns): ?><br><?= h(($dns['ok'] ? '✓ ' : '⚠ ') . $dns['text']) ?><?php endforeach; ?>
            </div>
        </div>
        <?php foreach ($test['warnings'] as $warning): ?>
        <div class="callout tone-warn" role="status"><?= allstat_icon('info', 'icon-sm') ?><div><?= h(allstat_nbsp($warning)) ?></div></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($profiles): ?>
    <div class="table-wrap">
        <table class="table table-data">
            <colgroup><col><col class="col-lg"><col class="col-md"><col class="col-md"><col class="col-sm"></colgroup>
            <thead><tr><th scope="col"><?= h(allstat_nbsp(t('Název'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Odesílatel nebo cíl'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Použití'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Poslední test'))) ?></th><th scope="col" data-no-sort><span class="sr-only"><?= h(allstat_nbsp(t('Akce'))) ?></span></th></tr></thead>
            <tbody>
            <?php foreach ($profiles as $p): $pid = (int) $p['id']; $isEmail = allstat_delivery_is_email_kind((string) $p['kind']); $isDefault = (int) ($p['is_default'] ?? 0) === 1; $confirmed = allstat_delivery_profile_confirmed($p); ?>
                <tr>
                    <td>
                        <div class="name-stack">
                            <span class="name-main ellipsis"><?= h($p['name']) ?></span>
                            <span class="name-sub ellipsis"><?= h(implode(', ', array_filter([$kindLabels[$p['kind']] ?? $p['kind'], $isDefault ? mb_strtolower(t('Výchozí')) : '', !$confirmed ? t('pozastavený na této instalaci') : '']))) ?></span>
                        </div>
                    </td>
                    <td class="ellipsis" title="<?= h($isEmail ? (string) $p['from_email'] : (string) $p['webhook_host']) ?>">
                        <?php if ($isEmail): ?>
                            <?= h(trim((string) $p['from_name'] . ' <' . $p['from_email'] . '>')) ?><?= $p['kind'] === 'smtp' ? '<br><span class="is-muted">' . h($p['smtp_host'] . ':' . $p['smtp_port']) . '</span>' : '' ?>
                        <?php else: ?>
                            <?= h((string) $p['webhook_host']) ?>
                        <?php endif; ?>
                    </td>
                    <td class="is-wrap"><?php
                        $n = $isEmail ? (int) $p['email_domains'] : (int) $p['webhook_domains'];
                        echo h($isDefault ? t('weby bez vlastního profilu') . ($n > 0 ? ' + ' . tn($n, '{count} web', '{count} weby', '{count} webů') : '') : tn($n, '{count} web', '{count} weby', '{count} webů'));
                    ?></td>
                    <td><?php if ($p['last_test_at']): ?><span title="<?= h((string) $p['last_test_message']) ?>"><?= allstat_status_pill((int) $p['last_test_ok'] === 1 ? 'ok' : 'error', (int) $p['last_test_ok'] === 1 ? t('V pořádku') : t('Chyba')) ?></span><br><span class="is-muted"><?= h(allstat_date_label((string) $p['last_test_at'], true)) ?></span><?php else: ?><span class="is-muted"><?= h(allstat_nbsp(t('zatím ne'))) ?></span><?php endif; ?></td>
                    <td>
                        <div class="cell-actions dropdown">
                            <form method="post">
                                <?= allstat_csrf_field() ?>
                                <input type="hidden" name="action" value="test_profile">
                                <input type="hidden" name="id" value="<?= $pid ?>">
                                <button class="btn btn-secondary btn-sm" type="submit" title="<?= h($isEmail ? t('Pošle zkušební e-mail na {email}', ['email' => $user['email']]) : t('Pošle zkušební zprávu do webhooku')) ?>"><?= allstat_icon('send', 'icon-sm') ?><span><?= h(allstat_nbsp(t('Test'))) ?></span></button>
                            </form>
                            <button type="button" class="btn-icon btn-sm" aria-label="<?= h(allstat_nbsp(t('Další akce pro {name}', ['name' => $p['name']]))) ?>" aria-haspopup="true" aria-expanded="false" data-menu-toggle="profile-menu-<?= $pid ?>"><?= allstat_icon('ellipsis', 'icon-sm') ?></button>
                            <div class="menu menu-end" id="profile-menu-<?= $pid ?>" hidden>
                                <a class="menu-item" href="delivery.php?edit=<?= $pid ?>#profile-form"><?= allstat_icon('pencil', 'icon-sm') ?><span><?= h(allstat_nbsp(t('Upravit'))) ?></span></a>
                                <?php if ($isEmail && !$isDefault): ?>
                                <form method="post">
                                    <?= allstat_csrf_field() ?>
                                    <input type="hidden" name="action" value="set_default">
                                    <input type="hidden" name="id" value="<?= $pid ?>">
                                    <button class="menu-item" type="submit"><?= allstat_icon('star', 'icon-sm') ?><span><?= h(allstat_nbsp(t('Nastavit jako výchozí'))) ?></span></button>
                                </form>
                                <?php endif; ?>
                                <div class="menu-sep"></div>
                                <form method="post" data-confirm="<?= h($isEmail ? t('Smazat profil? Weby, které ho používají, přejdou na výchozí profil a jeho čekající zprávy se zruší.') : t('Smazat webhook? Odebere se ze všech webů a jeho čekající zprávy se zruší.')) ?>">
                                    <?= allstat_csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_profile">
                                    <input type="hidden" name="id" value="<?= $pid ?>">
                                    <button class="menu-item is-danger" type="submit"><?= allstat_icon('trash-2', 'icon-sm') ?><span><?= h(allstat_nbsp(t('Smazat'))) ?></span></button>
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
    <div class="empty"><span class="empty-desc"><?= h(allstat_nbsp(t('Zatím žádný profil. Založ první níže.'))) ?></span></div>
    <?php endif; ?>
</section>

<section class="card" id="profile-form" aria-labelledby="profile-form-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="profile-form-title"><?= h($editing ? t('Upravit profil {name}', ['name' => $editing['name']]) : t('Nový profil')) ?></h2>
            <p class="card-desc"><?= h(allstat_nbsp(t('Heslo a adresa webhooku se ukládají šifrovaně a do formuláře se už nevrací. Při úpravě je nech prázdné, zůstanou beze změny.'))) ?></p>
        </div>
    </div>
    <form method="post" class="card-body form-grid" autocomplete="off" data-delivery-form>
        <?= allstat_csrf_field() ?>
        <input type="hidden" name="action" value="save_profile">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Název'))) ?></span><input class="input" type="text" name="name" required maxlength="120" value="<?= h((string) ($form['name'] ?? '')) ?>" placeholder="<?= h(allstat_nbsp(t('např. SMTP hostingu, Teams marketing'))) ?>"></label>
        <label class="field">
            <span class="field-label"><?= h(allstat_nbsp(t('Typ'))) ?></span>
            <?php if ($editing): ?>
                <input class="input" type="text" value="<?= h($kindLabels[$formKind] ?? $formKind) ?>" readonly>
                <input type="hidden" name="kind" value="<?= h($formKind) ?>" data-delivery-kind>
                <span class="field-help"><?= h(allstat_nbsp(t('Typ nejde změnit, pro jiný typ založ nový profil.'))) ?></span>
            <?php else: ?>
                <select class="input" name="kind" data-delivery-kind>
                    <?php foreach ($kindLabels as $kind => $label): ?>
                    <option value="<?= h($kind) ?>"<?= $formKind === $kind ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </label>

        <div class="field-full form-grid" data-kinds="smtp"<?= $formKind === 'smtp' ? '' : ' hidden' ?>>
            <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Server SMTP'))) ?></span><input class="input" type="text" name="smtp_host" maxlength="253" value="<?= h((string) ($form['smtp_host'] ?? '')) ?>" placeholder="smtp.example.cz" spellcheck="false"></label>
            <label class="field">
                <span class="field-label"><?= h(allstat_nbsp(t('Šifrování'))) ?></span>
                <?php $security = (string) ($form['smtp_security'] ?? 'starttls'); ?>
                <select class="input" name="smtp_security" data-smtp-security>
                    <option value="starttls"<?= $security === 'starttls' ? ' selected' : '' ?>><?= h(allstat_nbsp(t('STARTTLS (port 587)'))) ?></option>
                    <option value="ssl"<?= $security === 'ssl' ? ' selected' : '' ?>><?= h(allstat_nbsp(t('SSL/TLS (port 465)'))) ?></option>
                    <option value="none"<?= $security === 'none' ? ' selected' : '' ?>><?= h(allstat_nbsp(t('Žádné (port 25, jen místní server)'))) ?></option>
                </select>
            </label>
            <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Port'))) ?></span><input class="input" type="number" name="smtp_port" min="1" max="65535" value="<?= h((string) ($form['smtp_port'] ?? '')) ?>" placeholder="587" data-smtp-port></label>
            <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Uživatel'))) ?></span><input class="input" type="text" name="smtp_user" maxlength="255" value="<?= h((string) ($form['smtp_user'] ?? '')) ?>" autocomplete="off" spellcheck="false"><span class="field-help"><?= h(allstat_nbsp(t('Obvykle celá e-mailová adresa schránky. Prázdné = server přihlášení nechce.'))) ?></span></label>
            <label class="field">
                <span class="field-label"><?= h(allstat_nbsp(t('Heslo'))) ?></span>
                <input class="input" type="password" name="smtp_password" maxlength="1000" autocomplete="new-password" placeholder="<?= h($editing && allstat_secret_present($editing['smtp_password_enc'] ?? null) ? t('uložené, nech prázdné pro zachování') : '') ?>">
                <?php if ($editing && allstat_secret_present($editing['smtp_password_enc'] ?? null)): ?>
                <label class="check"><input type="checkbox" name="clear_password" value="1"><span><?= h(allstat_nbsp(t('Smazat uložené heslo'))) ?></span></label>
                <?php endif; ?>
            </label>
        </div>

        <div class="field-full form-grid" data-kinds="smtp mail"<?= allstat_delivery_is_email_kind($formKind) ? '' : ' hidden' ?>>
            <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Adresa odesílatele'))) ?></span><input class="input" type="email" name="from_email" maxlength="190" value="<?= h((string) ($form['from_email'] ?? '')) ?>" placeholder="allstat@example.cz" spellcheck="false"><span class="field-help"><?= h(allstat_nbsp(t('Musí patřit doméně, za kterou SMTP účet smí posílat (SPF, DKIM, DMARC), jinak zprávy skončí ve spamu.'))) ?></span></label>
            <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Jméno odesílatele'))) ?></span><input class="input" type="text" name="from_name" maxlength="120" value="<?= h((string) ($form['from_name'] ?? '')) ?>" placeholder="AllStat"></label>
            <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Odpovědi na adresu (Reply-To, volitelné)'))) ?></span><input class="input" type="email" name="reply_to" maxlength="190" value="<?= h((string) ($form['reply_to'] ?? '')) ?>" spellcheck="false"></label>
            <label class="field"><span class="field-label"><?= h(allstat_nbsp(t('Nejvýš e-mailů za hodinu'))) ?></span><input class="input" type="number" name="hourly_limit" min="0" max="10000" value="<?= h((string) ($form['hourly_limit'] ?? '100')) ?>"><span class="field-help"><?= h(allstat_nbsp(t('Hostingy mívají hodinový limit. Co se nevejde, odejde v dalším běhu cronu. 0 = bez limitu.'))) ?></span></label>
            <?php if (!$editing || (int) ($editing['is_default'] ?? 0) !== 1): ?>
            <label class="check field-full"><input type="checkbox" name="make_default" value="1"<?= !empty($form['make_default']) || !$default ? ' checked' : '' ?>><span><?= h(allstat_nbsp(t('Výchozí profil instalace (systémové zprávy a weby bez vlastního profilu)'))) ?></span></label>
            <?php endif; ?>
        </div>

        <div class="field-full form-grid" data-kinds="teams slack discord webhook"<?= allstat_delivery_is_email_kind($formKind) ? ' hidden' : '' ?>>
            <label class="field field-full">
                <span class="field-label"><?= h(allstat_nbsp(t('Adresa webhooku'))) ?></span>
                <input class="input mono" type="text" name="webhook_url" maxlength="2000" autocomplete="off" spellcheck="false" placeholder="<?= h($editing && allstat_secret_present($editing['webhook_url_enc'] ?? null) ? t('uložená ({host}), nech prázdné pro zachování', ['host' => $editing['webhook_host']]) : 'https://') ?>">
                <span class="field-help"><?= h(allstat_nbsp(t('Adresa je tajemství: kdo ji zná, může do kanálu psát. Jen https a jen veřejné adresy, AllStat nevolá adresy ve vnitřní síti.'))) ?></span>
            </label>
        </div>

        <div class="form-actions field-full">
            <button class="btn btn-primary" type="submit"><?= h($editing ? t('Uložit profil') : t('Vytvořit profil')) ?></button>
            <?php if ($editing): ?><a class="btn btn-secondary" href="delivery.php#profiles"><?= h(allstat_nbsp(t('Zrušit úpravu'))) ?></a><?php endif; ?>
        </div>
    </form>
    <details class="card note">
        <summary><?= allstat_icon('info', 'icon') ?><span><?= h(allstat_nbsp(t('Jak nastavit e-mail'))) ?></span><?= allstat_icon('chevron-down', 'note-chev') ?></summary>
        <div class="note-body">
            <p><?= allstat_nbsp(t('<strong>SMTP hostingu nebo schránky</strong> (Seznam, Forpsi, Wedos a další): server, port a celá adresa schránky jako uživatel. Odesílatel má být stejná schránka nebo adresa ve stejné doméně.')) ?></p>
            <p><?= allstat_nbsp(t('<strong>Transakční služby</strong> (Ecomail, Brevo, Mailgun, Amazon SES): údaje SMTP najdeš v jejich administraci, doménu odesílatele je potřeba ověřit (SPF, DKIM).')) ?></p>
            <p><?= allstat_nbsp(t('<strong>Gmail</strong>: smtp.gmail.com, port 465 nebo 587, uživatel je adresa Gmailu a místo hesla k účtu <strong>heslo aplikace</strong> (vyžaduje dvoufázové ověření). <strong>Microsoft 365</strong> přihlášení heslem přes SMTP postupně vypíná; přihlášení přes OAuth2 AllStat zatím neumí.')) ?></p>
            <p><?= allstat_nbsp(t('<strong>Hosting často blokuje odchozí porty</strong> 25, 465 a 587 k cizím serverům. Test pak hlásí, že se spojení nenavázalo. Použij SMTP server hostingu, nebo profil <strong>PHP mail()</strong>, který zprávu předá poštovnímu serveru hostingu.')) ?></p>
            <p><?= allstat_nbsp(t('<strong>SPF, DKIM a DMARC</strong> v DNS domény odesílatele určují, kdo za ni smí posílat. Bez nich zprávy padají do spamu. Test profilu ukáže, jestli doména SPF a DMARC má.')) ?></p>
        </div>
    </details>
    <details class="card note">
        <summary><?= allstat_icon('info', 'icon') ?><span><?= h(allstat_nbsp(t('Jak získat adresu webhooku'))) ?></span><?= allstat_icon('chevron-down', 'note-chev') ?></summary>
        <div class="note-body">
            <p><?= allstat_nbsp(t('<strong>Microsoft Teams</strong>: v kanálu Další možnosti, Workflows, šablona „Send webhook alerts to a channel“. Po uložení zkopíruj adresu webhooku. Starší konektory Office 365 Microsoft v květnu 2026 vypnul. Teams přijme nejvýš 28 KB na zprávu a asi 100 zpráv za hodinu, delší zprávu AllStat zkrátí.')) ?></p>
            <p><?= allstat_nbsp(t('<strong>Slack</strong>: aplikace Incoming Webhooks (api.slack.com/apps, Incoming Webhooks, Add New Webhook to Workspace), vyber kanál.')) ?></p>
            <p><?= allstat_nbsp(t('<strong>Discord</strong>: nastavení kanálu, Integrace, Webhooky, Nový webhook, Kopírovat URL webhooku.')) ?></p>
            <p><?= allstat_nbsp(t('<strong>Obecný webhook</strong> dostane JSON s poli type, subject, intro, sections, link, domains a text (celá zpráva jako prostý text).')) ?></p>
        </div>
    </details>
</section>

<section class="card" id="assign" aria-labelledby="assign-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="assign-title"><?= h(allstat_nbsp(t('Přiřazení k webům'))) ?></h2>
            <p class="card-desc"><?= h(allstat_nbsp(t('Web bez vlastního e-mailového profilu posílá přes výchozí. Webhooků může mít web libovolně, každý pro zvolené typy zpráv. Zaškrtni weby a dole vyber, co se jim má nastavit.'))) ?></p>
        </div>
    </div>
    <?php if (!$domains): ?>
    <div class="empty"><span class="empty-desc"><?= h(allstat_nbsp(t('Zatím tu není žádný web.'))) ?></span></div>
    <?php else: ?>
    <form method="post" class="card-body section" data-bulk>
        <?= allstat_csrf_field() ?>
        <div class="form-actions">
            <?php if (count($domains) >= 8): ?><input class="input" type="search" placeholder="<?= h(allstat_nbsp(t('Hledat web'))) ?>" aria-label="<?= h(allstat_nbsp(t('Hledat web'))) ?>" data-bulk-filter><?php endif; ?>
            <button class="btn btn-secondary btn-sm" type="button" data-bulk-check="all"><?= h(allstat_nbsp(t('Vybrat vše'))) ?></button>
            <button class="btn btn-secondary btn-sm" type="button" data-bulk-check="none"><?= h(allstat_nbsp(t('Zrušit výběr'))) ?></button>
            <span class="is-muted" data-bulk-count aria-live="polite"></span>
        </div>
        <div class="table-wrap">
            <table class="table table-data">
                <colgroup><col class="col-xs"><col><col class="col-xl"><col class="col-xl"></colgroup>
                <thead><tr><th scope="col" data-no-sort><span class="sr-only"><?= h(allstat_nbsp(t('Vybrat'))) ?></span></th><th scope="col"><?= h(allstat_nbsp(t('Web'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('E-mail'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Webhooky'))) ?></th></tr></thead>
                <tbody>
                <?php foreach ($domains as $domain): $did = (int) $domain['id']; $route = $routes[$did] ?? ['email' => null, 'webhooks' => []]; $emailProfile = $route['email'] !== null ? ($profilesById[$route['email']] ?? null) : null; ?>
                    <tr data-bulk-item data-search="<?= h(mb_strtolower($domain['name'] . ' ' . $domain['url'])) ?>">
                        <td><input type="checkbox" name="domain_ids[]" value="<?= $did ?>" aria-label="<?= h(allstat_nbsp(t('Vybrat {name}', ['name' => $domain['name']]))) ?>"<?= $preselect === $did ? ' checked' : '' ?>></td>
                        <td>
                            <div class="name-stack">
                                <span class="name-main ellipsis"><?= h($domain['name']) ?></span>
                                <span class="name-sub ellipsis"><?= h(allstat_normalize_host((string) $domain['url'])) ?><?= (int) $domain['is_active'] === 1 ? '' : h(', ' . t('vypnutý')) ?></span>
                            </div>
                        </td>
                        <td><?= $emailProfile ? h($emailProfile['name']) : '<span class="is-muted">' . h($default ? t('výchozí ({name})', ['name' => $default['name']]) : t('výchozí (nenastaven)')) . '</span>' ?></td>
                        <td class="is-wrap">
                            <?php if (!$route['webhooks']): ?><span class="is-muted"><?= h(allstat_nbsp(t('žádné'))) ?></span><?php endif; ?>
                            <?php foreach ($route['webhooks'] as $hookId => $hookTypes): if (!isset($profilesById[$hookId])) { continue; } ?>
                                <span class="chip" title="<?= h($kindLabels[$profilesById[$hookId]['kind']] ?? '') ?>"><?= h($profilesById[$hookId]['name'] . ' (' . implode(', ', array_map(static fn (string $tp): string => mb_strtolower($typeLabels[$tp]['label'] ?? $tp), $hookTypes)) . ')') ?></span>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="field-help" data-bulk-empty hidden><?= h(allstat_nbsp(t('Žádný web neodpovídá hledání.'))) ?></p>
        <div class="form-grid">
            <div class="field">
                <label class="field-label" for="bulk-email"><?= h(allstat_nbsp(t('E-mailový profil vybraných webů'))) ?></label>
                <select class="input" id="bulk-email" name="email_profile_id">
                    <option value="0"><?= h($default ? t('Výchozí profil ({name})', ['name' => $default['name']]) : t('Výchozí profil (zatím nenastaven)')) ?></option>
                    <?php foreach ($emailProfiles as $p): ?>
                    <option value="<?= (int) $p['id'] ?>"><?= h($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-actions"><button class="btn btn-secondary btn-sm" type="submit" name="action" value="assign_email"><?= h(allstat_nbsp(t('Nastavit e-mail'))) ?></button></div>
            </div>
            <div class="field">
                <label class="field-label" for="bulk-webhook"><?= h(allstat_nbsp(t('Webhook'))) ?></label>
                <?php if ($webhookProfiles): ?>
                <select class="input" id="bulk-webhook" name="webhook_profile_id">
                    <?php foreach ($webhookProfiles as $p): ?>
                    <option value="<?= (int) $p['id'] ?>"><?= h($p['name'] . ' (' . ($kindLabels[$p['kind']] ?? $p['kind']) . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-actions" role="group" aria-label="<?= h(allstat_nbsp(t('Typy zpráv pro webhook'))) ?>">
                    <?php foreach ($typeLabels as $type => $info): ?>
                    <label class="check"><input type="checkbox" name="types[]" value="<?= h($type) ?>" checked><span><?= h($info['label']) ?></span></label>
                    <?php endforeach; ?>
                </div>
                <div class="form-actions">
                    <button class="btn btn-secondary btn-sm" type="submit" name="action" value="webhook_add"><?= h(allstat_nbsp(t('Přidat k vybraným'))) ?></button>
                    <button class="btn btn-secondary btn-sm" type="submit" name="action" value="webhook_remove"><?= h(allstat_nbsp(t('Odebrat z vybraných'))) ?></button>
                </div>
                <?php else: ?>
                <p class="field-help"><?= h(allstat_nbsp(t('Webhook je volitelný. Kdo chce zprávy i do kanálu, založí profil typu Teams, Slack, Discord nebo obecný webhook.'))) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </form>
    <?php endif; ?>
</section>

<section class="card" id="outbox" aria-labelledby="outbox-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="outbox-title"><?= h(allstat_nbsp(t('Fronta zpráv'))) ?></h2>
            <p class="card-desc"><?= h(allstat_nbsp(t('Čeká {pending}, neodesláno {failed}, odesláno {sent}, zrušeno {cancelled}. Odeslané a zrušené zprávy se mažou po 30 dnech, ostatní po 90.', [
                'pending' => $outbox['counts']['pending'] + $outbox['counts']['sending'], 'failed' => $outbox['counts']['failed'], 'sent' => $outbox['counts']['sent'], 'cancelled' => $outbox['counts']['cancelled'],
            ]))) ?></p>
        </div>
    </div>
    <?php if ($outbox['items']): ?>
    <div class="table-wrap">
        <table class="table table-data">
            <colgroup><col class="col-md"><col><col class="col-lg"><col class="col-md"><col class="col-xl"><col class="col-sm"></colgroup>
            <thead><tr><th scope="col"><?= h(allstat_nbsp(t('Vytvořeno'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Zpráva'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Příjemce'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Stav'))) ?></th><th scope="col"><?= h(allstat_nbsp(t('Poznámka'))) ?></th><th scope="col" data-no-sort><span class="sr-only"><?= h(allstat_nbsp(t('Akce'))) ?></span></th></tr></thead>
            <tbody>
            <?php foreach ($outbox['items'] as $item): $oid = (int) $item['id']; $status = (string) $item['status']; ?>
                <tr>
                    <td data-sort="<?= h((string) $item['created_at']) ?>"><?= h(allstat_date_label((string) $item['created_at'], true)) ?></td>
                    <td><div class="name-stack"><span class="name-main ellipsis" title="<?= h((string) $item['subject']) ?>"><?= h((string) $item['subject']) ?></span><span class="name-sub"><?= h($typeNames[$item['message_type']] ?? $item['message_type']) ?><?= $item['profile_name'] !== null ? h(', ' . $item['profile_name']) : '' ?></span></div></td>
                    <td class="ellipsis"><?= $item['channel'] === 'email' ? h((string) ($item['user_name'] ?? t('smazaný účet'))) : h(allstat_nbsp(t('webhook'))) ?></td>
                    <td><?= allstat_status_pill($statusTones[$status] ?? 'off', $statusLabels[$status] ?? $status) ?><?php if ((int) $item['attempts'] > 0 && $status !== 'sent'): ?><br><span class="is-muted"><?= h(allstat_nbsp(tn((int) $item['attempts'], '{count} pokus', '{count} pokusy', '{count} pokusů'))) ?></span><?php endif; ?></td>
                    <td class="is-muted is-wrap"><?php
                        if ($status === 'sent') {
                            echo h(allstat_date_label((string) $item['sent_at'], true));
                        } elseif ($status === 'pending' && (string) $item['next_attempt_at'] > allstat_delivery_now()) {
                            echo h(allstat_nbsp(t('další pokus {date}', ['date' => allstat_date_label((string) $item['next_attempt_at'], true)]))) . ($item['last_error'] ? '<br>' . h((string) $item['last_error']) : '');
                        } else {
                            echo h((string) ($item['last_error'] ?? ''));
                        }
                    ?></td>
                    <td>
                        <?php if (in_array($status, ['failed', 'cancelled'], true) && $item['message_type'] !== ALLSTAT_NOTIFY_TEST && $item['profile_id'] !== null): ?>
                        <form method="post"><?= allstat_csrf_field() ?><input type="hidden" name="action" value="outbox_retry"><input type="hidden" name="id" value="<?= $oid ?>"><button class="btn btn-secondary btn-sm" type="submit"><?= h(allstat_nbsp(t('Znovu'))) ?></button></form>
                        <?php elseif ($status === 'pending'): ?>
                        <form method="post" data-confirm="<?= h(allstat_nbsp(t('Zrušit tuto zprávu?'))) ?>"><?= allstat_csrf_field() ?><input type="hidden" name="action" value="outbox_cancel"><input type="hidden" name="id" value="<?= $oid ?>"><button class="btn btn-secondary btn-sm" type="submit"><?= h(allstat_nbsp(t('Zrušit'))) ?></button></form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty"><span class="empty-desc"><?= h(allstat_nbsp(t('Fronta je prázdná. Zprávy sem zařazují upozornění a souhrny, zkušební zprávy se tu zobrazí taky.'))) ?></span></div>
    <?php endif; ?>
</section>

<section class="card" id="links" aria-labelledby="links-title">
    <div class="card-head">
        <div>
            <h2 class="card-title" id="links-title"><?= h(allstat_nbsp(t('Nastavení zpráv'))) ?></h2>
            <p class="card-desc"><?= h(allstat_nbsp(t('Adresa pro odkazy, výchozí den týdenního souhrnu a odkaz na odhlášení v e-mailech.'))) ?></p>
        </div>
    </div>
    <form method="post" class="card-body form-grid">
        <?= allstat_csrf_field() ?>
        <input type="hidden" name="action" value="save_app_url">
        <label class="field field-full">
            <span class="field-label"><?= h(allstat_nbsp(t('Adresa AllStatu'))) ?></span>
            <input class="input" type="url" name="app_url" maxlength="300" value="<?= h($appUrl !== '' ? $appUrl : allstat_notify_detect_app_url($config)) ?>" placeholder="https://example.cz/allstat" spellcheck="false">
            <span class="field-help"><?= h(allstat_nbsp(t('Celá adresa AllStatu, na kterou vedou odkazy v e-mailech a webhoocích. Cron ji sám nezjistí, proto je uložená tady.'))) ?></span>
            <?php if ($appUrl === ''): ?><span class="field-help"><?= h(allstat_nbsp(t('Zatím neuložená, předvyplněná podle této stránky. Ulož ji, jinak zprávy budou bez odkazů.'))) ?></span><?php endif; ?>
        </label>
        <label class="field">
            <span class="field-label"><?= h(allstat_nbsp(t('Výchozí den týdenního souhrnu'))) ?></span>
            <select class="input" name="weekly_day">
                <?php foreach (allstat_notify_weekly_day_labels() as $day => $label): ?>
                <option value="<?= $day ?>"<?= $day === $weeklyDefault ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <span class="field-help"><?= h(allstat_nbsp(t('Pro webhooky a uživatele, kteří si v Moje upozornění den nevybrali. Souhrn je vždy za minulý týden.'))) ?></span>
        </label>
        <div class="field field-full">
            <label class="check"><input type="checkbox" name="list_unsubscribe" value="1"<?= $listUnsubscribe ? ' checked' : '' ?>><span><?= h(allstat_nbsp(t('Přidávat do e-mailů odkaz na odhlášení (hlavička List-Unsubscribe)'))) ?></span></label>
            <span class="field-help"><?= h(allstat_nbsp(t('Poštovní programy u zprávy mohou ukázat Odhlásit (Gmail jen u odkazu jedním kliknutím, ten AllStat nemá). Odkaz vede na Moje upozornění, kde si příjemce po přihlášení zprávy vypne. Pomáhá doručitelnosti, potřebuje uloženou adresu AllStatu.'))) ?></span>
        </div>
        <div class="form-actions field-full"><button class="btn btn-primary" type="submit"><?= h(allstat_nbsp(t('Uložit nastavení zpráv'))) ?></button></div>
    </form>
</section>
<script src="<?= h(allstat_asset_url($config, 'assets/js/delivery.js')) ?>" nonce="<?= h(allstat_nonce()) ?>"></script>
<?php allstat_admin_footer($config); ?>
