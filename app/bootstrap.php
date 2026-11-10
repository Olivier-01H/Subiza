<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self'; style-src 'self'; script-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");

$config = require __DIR__ . '/config.php';
$pdo = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

if (isset($_SESSION['user']['user_id'])) {
    $account = $pdo->prepare('SELECT role, is_active FROM users WHERE user_id = ?');
    $account->execute([$_SESSION['user']['user_id']]);
    $account = $account->fetch();
    if (!$account || !(bool) $account['is_active']) {
        unset($_SESSION['user']);
        session_regenerate_id(true);
    } else {
        $_SESSION['user']['role'] = $account['role'];
    }
}

require __DIR__ . '/functions.php';
