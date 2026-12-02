
<?php

require_once __DIR__ . '/../config/session.php';

// Logout hanya boleh dilakukan melalui POST.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}

// Mengambil token dari form sidebar.
$token = $_POST['csrf_logout'] ?? '';

// Memvalidasi token CSRF.
if (
    !isset($_SESSION['csrf_logout']) ||
    !is_string($_SESSION['csrf_logout']) ||
    !is_string($token) ||
    !hash_equals($_SESSION['csrf_logout'], $token)
) {
    http_response_code(403);

    exit(
        'Token keamanan tidak valid atau sesi telah berubah. ' .
        'Silakan buka kembali dashboard dan coba lagi.'
    );
}

// Menghapus seluruh data session.
$_SESSION = [];

// Menghapus cookie session.
if (ini_get('session.use_cookies')) {

    $params = session_get_cookie_params();

    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax'
    ]);
}

// Menghapus session dari server.
session_destroy();

// Kembali ke halaman login.
header('Location: login.php');
exit;
