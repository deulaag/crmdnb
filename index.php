<?php
// O servidor entrega a este arquivo qualquer endereço que não existe; sem o 404, isso virava redirecionamento sem fim.
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!in_array($path, ['', '/', '/index.php'], true)) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><meta charset="utf-8"><title>Página não encontrada</title><p>Página não encontrada. <a href="/">Voltar ao início</a></p>');
}
require_once __DIR__ . '/includes/auth.php';
redirect(current_user() ? 'painel.php' : 'login.php');
