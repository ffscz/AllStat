<?php

// Bez config.php ještě neproběhla instalace: přesměrovat na instalačního průvodce.
if (!is_file(__DIR__ . '/../config.php')) {
    header('Location: ' . rtrim(str_replace('\\', '/', dirname(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php')))), '/') . '/install.php');
    exit;
}

$config = require __DIR__ . '/../config.php';
date_default_timezone_set($config['app']['timezone']);

require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/users.php';
require_once __DIR__ . '/../lib/admin-repository.php';
require_once __DIR__ . '/../lib/annotations.php';

// Uložení tajemství bez vlastního šifrovacího klíče (lib/crypto.php) skončí srozumitelnou stránkou místo chyby 500.
set_exception_handler(static function (Throwable $exception) use ($config): void {
    if (!$exception instanceof AllstatCryptoKeyException) {
        restore_exception_handler();
        throw $exception;
    }
    if (!headers_sent()) {
        http_response_code(409);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!DOCTYPE html><meta charset="utf-8"><title>AllStat</title><p>' . h($exception->getMessage()) . '</p><p><a href="'
        . h(allstat_url($config, 'admin/security.php')) . '">' . h(t('Otevřít Bezpečnost')) . '</a></p>';
});

allstat_session_start($config); // posílá i bezpečnostní hlavičky + CSP (allstat_send_security_headers)

$pdo = allstat_db($config);

if ($pdo && allstat_tables_ready($pdo)) {
    allstat_migrate($pdo);

    // Instalační kód (lib/install-wizard.php) je po založení prvního účtu k ničemu. Zůstane po instalaci
    // s ručně nahraným config.php nebo když se ho instalátoru nepodařilo smazat.
    if (is_file(__DIR__ . '/../install-token.php') && allstat_user_count($pdo) > 0) {
        @unlink(__DIR__ . '/../install-token.php');
    }

    // Jazyk před přihlášením (cookie, jinak výchozí jazyk instalace); po přihlášení ho upřesní allstat_current_user.
    allstat_locale_apply($pdo, null);
}

function allstat_admin_require_database(?PDO $pdo, array $config): PDO
{
    if (!$pdo || !allstat_tables_ready($pdo)) {
        allstat_redirect($config, 'install.php');
    }

    return $pdo;
}
