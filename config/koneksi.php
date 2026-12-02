
<?php

// Konfigurasi database
$host = '127.0.0.1';
$port = 3306;
$dbname = 'perpustakaan_smpn1_trangkil';
$username = 'root';
$password = '';

// Koneksi PHP ke MySQL
try {
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

} catch (PDOException $e) {
    error_log($e->getMessage());

    http_response_code(500);
    exit('Koneksi database gagal. Periksa konfigurasi database.');
}
