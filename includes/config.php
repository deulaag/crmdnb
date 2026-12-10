<?php

declare(strict_types=1);

/**
 * Configuração e estado da instalação.
 *
 * Dois modos:
 * - Arquivo (hospedagem tradicional): config/database.local.php + storage/installed.lock.
 * - Variáveis de ambiente (VPS/Coolify): definida DB_HOST, tudo vem do ambiente e "instalado"
 *   significa que já existe um administrador no banco. O contêiner é recriado a cada deploy,
 *   então nada pode depender de arquivo gravado pelo instalador.
 */

const APP_ENV_KEYS = [
    'DB_HOST' => 'db_host',
    'DB_PORT' => 'db_port',
    'DB_NAME' => 'db_name',
    'DB_USER' => 'db_user',
    'DB_PASS' => 'db_pass',
    'APP_KEY' => 'app_key',
];

function app_env_mode(): bool
{
    return trim((string) getenv('DB_HOST')) !== '';
}

/** Nomes (nunca valores) das variáveis obrigatórias que ainda faltam no modo ambiente. */
function app_env_missing(): array
{
    $missing = [];
    foreach (array_keys(APP_ENV_KEYS) as $name) {
        if ($name !== 'DB_PORT' && trim((string) getenv($name)) === '') {
            $missing[] = $name;
        }
    }
    return $missing;
}

function app_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    if (app_env_mode()) {
        if (app_env_missing()) {
            return $config = [];
        }
        $config = [];
        foreach (APP_ENV_KEYS as $name => $key) {
            $value = (string) getenv($name);
            $config[$key] = $key === 'db_pass' ? $value : trim($value);
        }
        $config['db_port'] = (int) ($config['db_port'] ?: 3306);
        return $config;
    }

    $path = dirname(__DIR__) . '/config/database.local.php';
    if (!is_file($path)) {
        return $config = [];
    }
    $loaded = require $path;
    return $config = is_array($loaded) ? $loaded : [];
}

/** Conexão PDO a partir de uma configuração no formato de app_config(). */
function app_pdo(array $config): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $pdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['db_host'],
            (int) ($config['db_port'] ?? 3306),
            $config['db_name']
        ),
        $config['db_user'],
        $config['db_pass'],
        $options
    );

    // O contêiner do MariaDB roda em UTC; o CRM trabalha no horário de Brasília (php.ini).
    if (app_env_mode()) {
        $pdo->exec("SET time_zone = '-03:00'");
    }

    return $pdo;
}

/** Conexão única da requisição, com a configuração atual. */
function app_db(): PDO
{
    static $pdo = null;
    return $pdo ??= app_pdo(app_config());
}

/**
 * No modo ambiente, uma falha de conexão lança exceção em vez de devolver false:
 * banco fora do ar não pode reabrir o instalador.
 */
function is_installed(): bool
{
    static $installed = null;
    if ($installed !== null) {
        return $installed;
    }

    if (!app_env_mode()) {
        return is_file(dirname(__DIR__) . '/storage/installed.lock') && !empty(app_config());
    }

    if (!app_config()) {
        return false;
    }

    try {
        $found = app_db()->query("SELECT 1 FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') {
            return false;
        }
        throw $e;
    }

    // Só o "instalado" fica em cache: o instalador consulta de novo depois de criar o administrador.
    if ($found !== false) {
        $installed = true;
    }
    return $found !== false;
}

/** Atrás do proxy do Coolify, REMOTE_ADDR é o proxy: usa o IP que ele acrescentou ao X-Forwarded-For. */
function app_trust_proxy(): void
{
    if (!app_env_mode()) {
        return;
    }
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    $isPublic = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    if ($forwarded === '' || $isPublic) {
        return;
    }
    $parts = explode(',', $forwarded);
    $client = trim((string) end($parts));
    if (filter_var($client, FILTER_VALIDATE_IP) !== false) {
        $_SERVER['REMOTE_ADDR'] = $client;
    }
}
