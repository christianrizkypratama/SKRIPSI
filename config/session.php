
<?php

if (session_status() === PHP_SESSION_NONE) {

    // Pengaturan keamanan session
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_trans_sid', '0');

    // Mendeteksi penggunaan HTTPS
    $isHttps = (
        isset($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== 'off' &&
        $_SERVER['HTTPS'] !== ''
    );

    // Pengaturan cookie session
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    // Memulai session
    session_start();
}
