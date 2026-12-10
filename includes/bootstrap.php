<?php

declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    session_name('DNBCRMSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/security.php';

app_trust_proxy();

function db(): PDO
{
    if (!app_config()) {
        throw new RuntimeException('CRM não instalado.');
    }
    return app_db();
}

if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'install.php') {
    try {
        $appInstalled = is_installed();
    } catch (PDOException $e) {
        error_log('CRM: banco indisponível: ' . $e->getMessage());
        http_response_code(503);
        exit('Banco de dados indisponível. Tente novamente em instantes.');
    }
    if (!$appInstalled) {
        redirect('install.php');
    }
    unset($appInstalled);
}
