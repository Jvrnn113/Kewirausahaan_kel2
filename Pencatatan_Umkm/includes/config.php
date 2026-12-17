<?php
declare(strict_types=1);

// Konfigurasi koneksi SQL (XAMPP MySQL/MariaDB default)
define('DB_HOST', getenv('NETTABLE_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('NETTABLE_DB_PORT') ?: '3306');
define('DB_NAME', getenv('NETTABLE_DB_NAME') ?: 'nettable_umkm');
define('DB_USER', getenv('NETTABLE_DB_USER') ?: 'root');
define('DB_PASS', getenv('NETTABLE_DB_PASS') !== false ? getenv('NETTABLE_DB_PASS') : '');

// Harga tunggal langganan & masa uji coba gratis NetTable
define('SUBSCRIPTION_PRICE', 15000);
define('SUBSCRIPTION_DAYS', 30);
define('SUBSCRIPTION_PLAN_NAME', 'Paket Langganan NetTable');
define('TRIAL_DAYS', 30);
define('TRIAL_PLAN_NAME', 'Trial Gratis 1 Bulan');

// Hardening sesi PHP sebelum session_start
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
