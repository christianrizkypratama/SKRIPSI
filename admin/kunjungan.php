<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/koneksi.php';

// Pastikan hanya admin yang sudah login dapat mengakses halaman ini.
if (empty($_SESSION['admin_id']) || (int) $_SESSION['admin_id'] <= 0) {
    header('Location: login.php');
    exit;
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Koneksi PDO tidak tersedia. Periksa config/koneksi.php.');
}

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirectKunjungan(string $jenis, string $q = ''): void
{
    if (!in_array($jenis, ['siswa', 'guru'], true)) {
        $jenis = 'siswa';
    }

    $parameter = ['jenis' => $jenis];
    $q = trim($q);

    if (strlen($q) > 100) {
        $q = substr($q, 0, 100);
    }

    if ($q !== '') {
        $parameter['q'] = $q;
    }

    header('Location: kunjungan.php?' . http_build_query($parameter));
    exit;
}

function identifier(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Nama kolom database tidak valid.');
    }

    return '`' . $name . '`';
}

function getColumns(PDO $pdo, string $table): array
{
    return $pdo->query('SHOW COLUMNS FROM ' . identifier($table))
        ->fetchAll(PDO::FETCH_ASSOC);
}

function findColumn(array $columns, array $candidates): ?string
{
    $available = [];

    foreach ($columns as $column) {
        $available[strtolower((string) $column['Field'])] =
            (string) $column['Field'];
    }

    foreach ($candidates as $candidate) {
        if (isset($available[strtolower($candidate)])) {
            return $available[strtolower($candidate)];
        }
    }

    return null;
}

if (empty($_SESSION['csrf_kunjungan'])) {
    $_SESSION['csrf_kunjungan'] = bin2hex(random_bytes(32));
}

$flash = $_SESSION['flash_kunjungan'] ?? null;
unset($_SESSION['flash_kunjungan']);

if (!is_array($flash)) {
    $flash = null;
}

$error = '';
$dbError = '';
$hasilCari = [];
$pencarianDijalankan = false;
$riwayat = [];
$riwayatPerBulan = [];
$bulanDipilih = '';
$totalHariIni = 0;
$totalMingguIni = 0;
$totalBulanIni = 0;

$cari = trim((string) ($_GET['q'] ?? ''));
if (strlen($cari) > 100) {
    $cari = substr($cari, 0, 100);
}
$jenisPengunjung = strtolower(trim((string) ($_GET['jenis'] ?? 'siswa')));
if (!in_array($jenisPengunjung, ['siswa', 'guru'], true)) {
    $jenisPengunjung = 'siswa';
}

try {
    // Deteksi struktur tabel siswa.
    $kolomSiswa = getColumns($pdo, 'siswa');
    $kolomIdSiswa = findColumn($kolomSiswa, ['id_siswa']);
    $kolomNamaSiswa = findColumn($kolomSiswa, ['nama_siswa', 'nama_lengkap', 'nama']);
    $kolomNomorInduk = findColumn(
        $kolomSiswa,
        ['nisn', 'nis', 'nomor_induk_siswa', 'nomor_induk', 'no_induk']
    );
    $kolomKelas = findColumn($kolomSiswa, ['kelas']);

    if (!$kolomIdSiswa || !$kolomNamaSiswa) {
        throw new RuntimeException('Kolom id_siswa atau nama siswa tidak ditemukan pada tabel siswa.');
    }

    // Struktur tabel guru pada database perpustakaan.
    $kolomGuru = getColumns($pdo, 'guru');
    $kolomIdGuru = findColumn($kolomGuru, ['id_guru']);
    $kolomNamaGuru = findColumn($kolomGuru, ['nama_guru', 'nama_lengkap', 'nama']);

    if (!$kolomIdGuru || !$kolomNamaGuru) {
        throw new RuntimeException('Kolom id_guru atau nama_guru tidak ditemukan pada tabel guru.');
    }

    // Tabel kunjungan harus mendukung dua jenis pengunjung.
    $kolomKunjungan = getColumns($pdo, 'kunjungan');
    $kolomIdSiswaKunjungan = findColumn($kolomKunjungan, ['id_siswa']);
    $kolomIdGuruKunjungan = findColumn($kolomKunjungan, ['id_guru']);
    $kolomIdKunjungan = findColumn($kolomKunjungan, ['id_kunjungan']);
    $kolomTanggalKunjungan = findColumn($kolomKunjungan, ['tanggal_kunjungan']);

    foreach ([
        $kolomIdSiswaKunjungan,
        $kolomIdGuruKunjungan,
        $kolomIdKunjungan,
        $kolomTanggalKunjungan
    ] as $kolomWajib) {
        if ($kolomWajib === null) {
            throw new RuntimeException(
                'Struktur tabel kunjungan belum lengkap. Pastikan kolom id_kunjungan, id_siswa, id_guru, dan tanggal_kunjungan tersedia.'
            );
        }
    }

    // Kedua kolom relasi harus boleh NULL karena satu kunjungan
    // hanya dimiliki oleh siswa atau guru.
    $detailKolomKunjungan = [];
    foreach ($kolomKunjungan as $detailKolom) {
        $detailKolomKunjungan[strtolower((string) $detailKolom['Field'])] = $detailKolom;
    }

    if (
        strtoupper((string) ($detailKolomKunjungan[strtolower($kolomIdSiswaKunjungan)]['Null'] ?? 'NO')) !== 'YES'
        || strtoupper((string) ($detailKolomKunjungan[strtolower($kolomIdGuruKunjungan)]['Null'] ?? 'NO')) !== 'YES'
    ) {
        throw new RuntimeException(
            'Kolom id_siswa dan id_guru pada tabel kunjungan harus mengizinkan nilai NULL agar kunjungan siswa dan guru dapat dicatat dalam satu tabel.'
        );
    }

    $sqlNamaSiswa = 's.' . identifier($kolomNamaSiswa);
    $sqlNomorInduk = $kolomNomorInduk
        ? 's.' . identifier($kolomNomorInduk)
        : 'NULL';
    $sqlKelas = $kolomKelas
        ? 's.' . identifier($kolomKelas)
        : 'NULL';

    // Proses pencatatan kunjungan siswa atau guru.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        $aksi = (string) ($_POST['aksi'] ?? '');
        $jenisPost = strtolower(trim((string) ($_POST['jenis_pengunjung'] ?? '')));
        $qPost = trim((string) ($_POST['q'] ?? ''));
        if (strlen($qPost) > 100) {
            $qPost = substr($qPost, 0, 100);
        }
        $idPengunjung = filter_var(
            $_POST['id_pengunjung'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            !is_string($token) ||
            empty($_SESSION['csrf_kunjungan']) ||
            !hash_equals($_SESSION['csrf_kunjungan'], $token)
        ) {
            http_response_code(403);
            exit('Token keamanan tidak valid. Muat ulang halaman dan coba kembali.');
        }

        if ($aksi !== 'catat') {
            http_response_code(400);
            exit('Aksi tidak dikenali.');
        }

        if (!in_array($jenisPost, ['siswa', 'guru'], true)) {
            $_SESSION['flash_kunjungan'] = [
                'tipe' => 'error',
                'teks' => 'Pilih jenis pengunjung yang benar.'
            ];
            redirectKunjungan('siswa');
        }

        if (!$idPengunjung || $idPengunjung <= 0) {
            $_SESSION['flash_kunjungan'] = [
                'tipe' => 'error',
                'teks' => 'Identitas pengunjung tidak valid.'
            ];
            redirectKunjungan($jenisPost, $qPost);
        }

        try {
            $pdo->beginTransaction();

            if ($jenisPost === 'siswa') {
                $stmtPengunjung = $pdo->prepare(
                    'SELECT ' . identifier($kolomIdSiswa) . '
                     FROM siswa
                     WHERE ' . identifier($kolomIdSiswa) . ' = ?
                     FOR UPDATE'
                );
                $stmtPengunjung->execute([$idPengunjung]);
                $labelJenis = 'siswa';
                $kolomRelasi = 'id_siswa';
            } else {
                $stmtPengunjung = $pdo->prepare(
                    'SELECT ' . identifier($kolomIdGuru) . '
                     FROM guru
                     WHERE ' . identifier($kolomIdGuru) . ' = ?
                     FOR UPDATE'
                );
                $stmtPengunjung->execute([$idPengunjung]);
                $labelJenis = 'guru';
                $kolomRelasi = 'id_guru';
            }

            if (!$stmtPengunjung->fetchColumn()) {
                throw new InvalidArgumentException(
                    'Data ' . $labelJenis . ' tidak ditemukan.'
                );
            }

            // Satu orang hanya boleh mempunyai satu catatan kunjungan per hari.
            $stmtCek = $pdo->prepare(
                'SELECT id_kunjungan
                 FROM kunjungan
                 WHERE ' . identifier($kolomRelasi) . ' = ?
                   AND tanggal_kunjungan = CURRENT_DATE()
                 LIMIT 1'
            );
            $stmtCek->execute([$idPengunjung]);

            if ($stmtCek->fetchColumn()) {
                throw new InvalidArgumentException(
                    'Kunjungan ' . $labelJenis . ' ini sudah tercatat hari ini.'
                );
            }

            $nilaiSiswa = $jenisPost === 'siswa' ? $idPengunjung : null;
            $nilaiGuru = $jenisPost === 'guru' ? $idPengunjung : null;

            // Tabel kunjungan hanya menggunakan id_siswa, id_guru,
            // tanggal_kunjungan, dan created_at (otomatis dari database).
            $stmtInsert = $pdo->prepare(
                "INSERT INTO kunjungan (
                    id_siswa,
                    id_guru,
                    tanggal_kunjungan
                ) VALUES (?, ?, CURRENT_DATE())"
            );
            $stmtInsert->execute([$nilaiSiswa, $nilaiGuru]);

            $pdo->commit();

            $_SESSION['flash_kunjungan'] = [
                'tipe' => 'sukses',
                'teks' => 'Kunjungan ' . $labelJenis . ' berhasil dicatat.'
            ];
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $_SESSION['flash_kunjungan'] = [
                'tipe' => 'error',
                'teks' => $e->getMessage()
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($e->getCode() === '23000') {
                $_SESSION['flash_kunjungan'] = [
                    'tipe' => 'error',
                    'teks' => 'Kunjungan orang tersebut sudah tercatat hari ini atau data pengunjung tidak valid.'
                ];
            } else {
                error_log('Gagal mencatat kunjungan: ' . $e->getMessage());
                $_SESSION['flash_kunjungan'] = [
                    'tipe' => 'error',
                    'teks' => 'Terjadi kesalahan saat menyimpan kunjungan. Periksa log PHP atau struktur database.'
                ];
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Gagal mencatat kunjungan: ' . $e->getMessage());
            $_SESSION['flash_kunjungan'] = [
                'tipe' => 'error',
                'teks' => 'Kunjungan belum dapat disimpan. Periksa konfigurasi database.'
            ];
        }

        redirectKunjungan($jenisPost, $qPost);
    }

    // Statistik seluruh kunjungan, mencakup siswa dan guru.
    $totalHariIni = (int) $pdo->query(
        'SELECT COUNT(*) FROM kunjungan WHERE tanggal_kunjungan = CURRENT_DATE()'
    )->fetchColumn();

    $totalMingguIni = (int) $pdo->query(
        'SELECT COUNT(*)
         FROM kunjungan
         WHERE tanggal_kunjungan >= DATE_SUB(CURRENT_DATE(), INTERVAL WEEKDAY(CURRENT_DATE()) DAY)
           AND tanggal_kunjungan <= CURRENT_DATE()'
    )->fetchColumn();

    $totalBulanIni = (int) $pdo->query(
        'SELECT COUNT(*)
         FROM kunjungan
         WHERE YEAR(tanggal_kunjungan) = YEAR(CURRENT_DATE())
           AND MONTH(tanggal_kunjungan) = MONTH(CURRENT_DATE())'
    )->fetchColumn();

    // Pencarian sesuai jenis pengunjung yang dipilih.
    if ($cari !== '') {
        $panjangCari = function_exists('mb_strlen')
            ? mb_strlen($cari, 'UTF-8')
            : strlen($cari);

        if ($panjangCari < 2) {
            $error = 'Masukkan minimal 2 karakter untuk mencari pengunjung.';
        } else {
            $pencarianDijalankan = true;
        }

        if ($pencarianDijalankan && $jenisPengunjung === 'siswa') {
            $kondisi = [
                'CAST(s.' . identifier($kolomIdSiswa) . ' AS CHAR) LIKE :q_id',
                $sqlNamaSiswa . ' LIKE :q_nama'
            ];

            $parameter = [
                ':q_id' => '%' . $cari . '%',
                ':q_nama' => '%' . $cari . '%'
            ];

            if ($kolomNomorInduk) {
                $kondisi[] = $sqlNomorInduk . ' LIKE :q_nomor';
                $parameter[':q_nomor'] = '%' . $cari . '%';
            }

            $sqlCari = '
                SELECT
                    s.' . identifier($kolomIdSiswa) . ' AS id_pengunjung,
                    \'Siswa\' AS jenis_pengunjung,
                    ' . $sqlNamaSiswa . ' AS nama_pengunjung,
                    ' . $sqlNomorInduk . ' AS nomor_identitas,
                    ' . $sqlKelas . ' AS kelas_peran,
                    CASE WHEN EXISTS (
                        SELECT 1
                        FROM kunjungan k
                        WHERE k.id_siswa = s.' . identifier($kolomIdSiswa) . '
                          AND k.tanggal_kunjungan = CURRENT_DATE()
                    ) THEN 1 ELSE NULL END AS kunjungan_hari_ini
                FROM siswa s
                WHERE ' . implode(' OR ', $kondisi) . '
                ORDER BY nama_pengunjung ASC
                LIMIT 30';

            $stmtCari = $pdo->prepare($sqlCari);
            $stmtCari->execute($parameter);
            $hasilCari = $stmtCari->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($pencarianDijalankan) {
            $sqlCari = '
                SELECT
                    g.' . identifier($kolomIdGuru) . ' AS id_pengunjung,
                    \'Guru\' AS jenis_pengunjung,
                    g.' . identifier($kolomNamaGuru) . ' AS nama_pengunjung,
                    CAST(g.' . identifier($kolomIdGuru) . ' AS CHAR) AS nomor_identitas,
                    \'Guru\' AS kelas_peran,
                    CASE WHEN EXISTS (
                        SELECT 1
                        FROM kunjungan k
                        WHERE k.id_guru = g.' . identifier($kolomIdGuru) . '
                          AND k.tanggal_kunjungan = CURRENT_DATE()
                    ) THEN 1 ELSE NULL END AS kunjungan_hari_ini
                FROM guru g
                WHERE (
                    CAST(g.' . identifier($kolomIdGuru) . ' AS CHAR) LIKE :q_id
                    OR g.' . identifier($kolomNamaGuru) . ' LIKE :q_nama
                )
                ORDER BY nama_pengunjung ASC
                LIMIT 30';

            $stmtCari = $pdo->prepare($sqlCari);
            $stmtCari->execute([
                ':q_id' => '%' . $cari . '%',
                ':q_nama' => '%' . $cari . '%'
            ]);
            $hasilCari = $stmtCari->fetchAll(PDO::FETCH_ASSOC);
        }

    }

    // Riwayat menampilkan siswa dan guru dalam satu daftar.
    // Waktu dan metode pencatatan tidak ditampilkan karena kolom tersebut
    // memang tidak digunakan pada struktur tabel kunjungan.
    $sqlRiwayat = '
        SELECT
            k.id_kunjungan,
            k.tanggal_kunjungan,
            CASE
                WHEN k.id_guru IS NOT NULL THEN \'Guru\'
                ELSE \'Siswa\'
            END AS jenis_pengunjung,
            CASE
                WHEN k.id_guru IS NOT NULL THEN CONCAT(\'ID Guru: \', k.id_guru)
                ELSE COALESCE(
                    NULLIF(TRIM(s.' . identifier($kolomNomorInduk ?: $kolomIdSiswa) . '), \'\'),
                    CONCAT(\'ID Siswa: \', k.id_siswa)
                )
            END AS nomor_identitas,
            COALESCE(' . $sqlNamaSiswa . ', g.' . identifier($kolomNamaGuru) . ') AS nama_pengunjung,
            CASE
                WHEN k.id_guru IS NOT NULL THEN \'Guru\'
                ELSE COALESCE(NULLIF(TRIM(' . $sqlKelas . '), \'\'), \'-\')
            END AS kelas_peran
        FROM kunjungan k
        LEFT JOIN siswa s
            ON s.' . identifier($kolomIdSiswa) . ' = k.id_siswa
        LEFT JOIN guru g
            ON g.' . identifier($kolomIdGuru) . ' = k.id_guru
        ORDER BY k.tanggal_kunjungan DESC, k.id_kunjungan DESC';

    $riwayat = $pdo->query($sqlRiwayat)->fetchAll(PDO::FETCH_ASSOC);

    $namaBulanIndonesia = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember'
    ];

    foreach ($riwayat as $itemRiwayat) {
        $timestampKunjungan = strtotime((string) $itemRiwayat['tanggal_kunjungan']);
        $kunciBulan = date('Y-m', $timestampKunjungan);
        $nomorBulan = (int) date('n', $timestampKunjungan);
        $tahunKunjungan = date('Y', $timestampKunjungan);

        if (!isset($riwayatPerBulan[$kunciBulan])) {
            $riwayatPerBulan[$kunciBulan] = [
                'label' => $namaBulanIndonesia[$nomorBulan] . ' ' . $tahunKunjungan,
                'data' => []
            ];
        }

        $riwayatPerBulan[$kunciBulan]['data'][] = $itemRiwayat;
    }

    $bulanDipilih = trim((string) ($_GET['bulan'] ?? ''));
    if (!isset($riwayatPerBulan[$bulanDipilih])) {
        $bulanDipilih = array_key_first($riwayatPerBulan) ?? '';
    }

    $jumlahRiwayatArsip = count($riwayat);
    $jumlahBulanArsip = count($riwayatPerBulan);

} catch (Throwable $e) {
    error_log('Kesalahan halaman kunjungan: ' . $e->getMessage());
    $dbError = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Data kunjungan belum dapat ditampilkan. Periksa koneksi dan struktur tabel database.';
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kunjungan Perpustakaan | SMPN 1 Trangkil</title>
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/kunjungan.css?v=20261201-3">
</head>
<body class="admin-body">
<div class="admin-shell">
    <?php require __DIR__ . '/layouts/sidebar.php'; ?>
    <div class="sidebar-overlay" id="sidebarOverlay" aria-hidden="true"></div>

    <div class="admin-main admin-main-wrap">
        <header class="admin-topbar">
            <div class="topbar-left">
                <button
                    type="button"
                    class="sidebar-toggle"
                    id="sidebarToggle"
                    aria-label="Buka menu navigasi"
                    aria-expanded="false"
                    aria-controls="adminSidebar"
                >
                    <span></span>
                    <span></span>
                    <span></span>
                </button>

                <div class="topbar-heading">
                    <h1>Kunjungan Perpustakaan</h1>
                    <p>Pencatatan dan monitoring kunjungan siswa serta guru</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">Kembali ke Dashboard</a>
        </header>

        <main class="container admin-content visit-page">
            <section class="visit-heading">
                <h1>Pencatatan Kunjungan Perpustakaan</h1>
                <p>Catat kunjungan siswa maupun guru dan pantau jumlah kunjungan harian, mingguan, serta bulanan.</p>
            </section>

            <?php if ($flash): ?>
                <div class="visit-alert <?= ($flash['tipe'] ?? '') === 'sukses' ? 'visit-alert-success' : 'visit-alert-danger' ?>" role="status">
                    <?= h($flash['teks'] ?? '') ?>
                </div>
            <?php endif; ?>

            <?php if ($dbError !== ''): ?>
                <div class="visit-alert visit-alert-danger" role="alert">
                    <strong>Halaman kunjungan belum dapat digunakan.</strong><br>
                    <?= h($dbError) ?>
                </div>
            <?php else: ?>
                <?php if ($error !== ''): ?>
                    <div class="visit-alert visit-alert-danger" role="alert"><?= h($error) ?></div>
                <?php endif; ?>

                <section class="visit-stats" aria-label="Ringkasan kunjungan">
                    <article class="visit-stat">
                        <div class="visit-stat-label">Kunjungan Hari Ini</div>
                        <div class="visit-stat-value"><?= number_format($totalHariIni, 0, ',', '.') ?></div>
                        <div class="visit-stat-note">Jumlah kunjungan siswa dan guru hari ini</div>
                    </article>
                    <article class="visit-stat">
                        <div class="visit-stat-label">Kunjungan Minggu Ini</div>
                        <div class="visit-stat-value"><?= number_format($totalMingguIni, 0, ',', '.') ?></div>
                        <div class="visit-stat-note">Dihitung dari Senin hingga hari ini</div>
                    </article>
                    <article class="visit-stat">
                        <div class="visit-stat-label">Kunjungan Bulan Ini</div>
                        <div class="visit-stat-value"><?= number_format($totalBulanIni, 0, ',', '.') ?></div>
                        <div class="visit-stat-note">Akumulasi kunjungan pada bulan berjalan</div>
                    </article>
                </section>

                <section class="visit-panel">
                    <h2>Catat Kunjungan Baru</h2>
                    <p class="visit-description">Pilih jenis pengunjung, lalu cari berdasarkan nama atau nomor identitas. Setiap siswa maupun guru hanya dapat dicatat satu kali per tanggal.</p>

                    <form method="get" action="kunjungan.php" class="visit-search <?= $cari !== '' ? 'visit-search-has-reset' : '' ?>" role="search">
                        <select name="jenis" id="jenisPengunjung" aria-label="Jenis pengunjung">
                            <option value="siswa" <?= $jenisPengunjung === 'siswa' ? 'selected' : '' ?>>Siswa</option>
                            <option value="guru" <?= $jenisPengunjung === 'guru' ? 'selected' : '' ?>>Guru</option>
                        </select>
                        <input
                            type="search"
                            name="q"
                            value="<?= h($cari) ?>"
                            placeholder="<?= $jenisPengunjung === 'guru' ? 'Masukkan nama atau ID guru...' : 'Masukkan nama, NIS, atau ID siswa...' ?>"
                            aria-label="Cari pengunjung"
                            autocomplete="off"
                            maxlength="100"
                            minlength="2"
                            required
                        >
                        <button type="submit" class="visit-btn visit-btn-primary">Cari Pengunjung</button>
                        <?php if ($cari !== ''): ?>
                            <a href="kunjungan.php?jenis=<?= h($jenisPengunjung) ?>" class="visit-btn visit-btn-secondary">Reset</a>
                        <?php endif; ?>
                    </form>
                    <p class="visit-search-hint">Pencarian dapat menggunakan nama, nomor identitas, atau ID pengunjung. Minimal 2 karakter.</p>

                    <?php if ($cari !== '' && $pencarianDijalankan): ?>
                        <div class="visit-search-results">
                            <div class="visit-results-heading">
                                <h3 class="visit-results-title">
                                    Hasil Pencarian <?= $jenisPengunjung === 'guru' ? 'Guru' : 'Siswa' ?>
                                </h3>
                                <span class="visit-results-count">
                                    <?= number_format(count($hasilCari), 0, ',', '.') ?> hasil
                                    <?= count($hasilCari) >= 30 ? '(maksimal 30)' : '' ?>
                                </span>
                            </div>
                            <div class="visit-table-wrap">
                                <table class="visit-table">
                                    <thead>
                                        <tr>
                                            <th><?= $jenisPengunjung === 'guru' ? 'ID Guru' : 'ID Siswa' ?></th>
                                            <?php if ($jenisPengunjung === 'siswa'): ?>
                                                <th>NIS/NISN</th>
                                            <?php endif; ?>
                                            <th>Nama Pengunjung</th>
                                            <?php if ($jenisPengunjung === 'siswa'): ?>
                                                <th>Kelas</th>
                                            <?php endif; ?>
                                            <th>Status Hari Ini</th>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php if (!$hasilCari): ?>
                                        <tr><td colspan="<?= $jenisPengunjung === 'guru' ? 4 : 6 ?>" class="visit-empty">Tidak ditemukan data <?= $jenisPengunjung === 'guru' ? 'guru' : 'siswa' ?> yang cocok. Coba kata kunci lain.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($hasilCari as $pengunjung): ?>
                                            <tr>
                                                <td><?= (int) $pengunjung['id_pengunjung'] ?></td>
                                                <?php if ($jenisPengunjung === 'siswa'): ?>
                                                    <td><?= h($pengunjung['nomor_identitas'] ?? '-') ?></td>
                                                <?php endif; ?>
                                                <td><span class="visit-primary"><?= h($pengunjung['nama_pengunjung']) ?></span></td>
                                                <?php if ($jenisPengunjung === 'siswa'): ?>
                                                    <td><?= h($pengunjung['kelas_peran'] ?? '-') ?></td>
                                                <?php endif; ?>
                                                <td>
                                                    <?php if (!empty($pengunjung['kunjungan_hari_ini'])): ?>
                                                        <span class="visit-badge visit-badge-done">Sudah dicatat</span>
                                                    <?php else: ?>
                                                        <span class="visit-badge visit-badge-pending">Belum dicatat</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if (!empty($pengunjung['kunjungan_hari_ini'])): ?>
                                                        <button type="button" class="visit-btn visit-btn-secondary" disabled>Sudah Dicatat</button>
                                                    <?php else: ?>
                                                        <form method="post" action="kunjungan.php" class="visit-action-form" onsubmit="return confirm('Catat kunjungan <?= $jenisPengunjung === 'guru' ? 'guru' : 'siswa' ?> ini untuk hari ini?');">
                                                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_kunjungan']) ?>">
                                                            <input type="hidden" name="aksi" value="catat">
                                                            <input type="hidden" name="jenis_pengunjung" value="<?= h($jenisPengunjung) ?>">
                                                            <input type="hidden" name="id_pengunjung" value="<?= (int) $pengunjung['id_pengunjung'] ?>">
                                                            <input type="hidden" name="q" value="<?= h($cari) ?>">
                                                            <button type="submit" class="visit-btn visit-btn-primary">Catat Kunjungan</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="visit-panel visit-archive">
                    <div class="visit-archive-head">
                        <div>
                            <h2>Riwayat Kunjungan</h2>
                            <p>Riwayat kunjungan siswa dan guru yang tercatat pada sistem.</p>
                        </div>
                        <div class="visit-archive-total">
                            <strong><?= number_format($jumlahRiwayatArsip, 0, ',', '.') ?></strong>
                            total kunjungan
                            <small><?= number_format($jumlahBulanArsip, 0, ',', '.') ?> bulan tersimpan</small>
                        </div>
                    </div>

                    <?php if (!$riwayatPerBulan): ?>
                        <p class="visit-empty">Belum ada kunjungan yang tercatat.</p>
                    <?php else: ?>
                        <div class="visit-month-select-row">
                            <label for="pilihBulanKunjungan">Pilih Periode Riwayat</label>
                            <form method="get" action="kunjungan.php">
                                <input type="hidden" name="jenis" value="<?= h($jenisPengunjung) ?>">
                                <?php if ($cari !== ''): ?>
                                    <input type="hidden" name="q" value="<?= h($cari) ?>">
                                <?php endif; ?>
                                <select
                                    id="pilihBulanKunjungan"
                                    class="visit-month-select"
                                    name="bulan"
                                    onchange="this.form.submit()"
                                >
                                    <?php foreach ($riwayatPerBulan as $keyBulan => $bulan): ?>
                                        <option value="<?= h($keyBulan) ?>" <?= $keyBulan === $bulanDipilih ? 'selected' : '' ?>>
                                            <?= h($bulan['label']) ?> (<?= number_format(count($bulan['data']), 0, ',', '.') ?> kunjungan)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <noscript><button type="submit" class="visit-btn visit-btn-primary">Tampilkan</button></noscript>
                            </form>
                            <span class="visit-month-count">
                                <?= number_format(count($riwayatPerBulan[$bulanDipilih]['data'] ?? []), 0, ',', '.') ?> kunjungan
                            </span>
                        </div>

                        <?php if ($bulanDipilih !== '' && isset($riwayatPerBulan[$bulanDipilih])): ?>
                            <div class="visit-table-wrap">
                                <table class="visit-table">
                                    <thead>
                                        <tr>
                                            <th>No.</th>
                                            <th>Jenis</th>
                                            <th>Identitas</th>
                                            <th>Nama Pengunjung</th>
                                            <th>Kelas/Peran</th>
                                            <th>Tanggal</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($riwayatPerBulan[$bulanDipilih]['data'] as $nomor => $kunjungan): ?>
                                            <tr>
                                                <td><?= $nomor + 1 ?></td>
                                                <td><span class="visit-method"><?= h($kunjungan['jenis_pengunjung']) ?></span></td>
                                                <td><?= h($kunjungan['nomor_identitas'] ?? '-') ?></td>
                                                <td><span class="visit-primary"><?= h($kunjungan['nama_pengunjung'] ?? '-') ?></span></td>
                                                <td><?= h($kunjungan['kelas_peran'] ?? '-') ?></td>
                                                <td><?= h(date('d-m-Y', strtotime((string) $kunjungan['tanggal_kunjungan']))) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </main>
    </div>
</div>

<script>
(function () {
    const sidebar = document.getElementById('adminSidebar');
    const toggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');

    if (!sidebar || !toggle || !overlay) return;

    function openSidebar() {
        sidebar.classList.add('is-open');
        overlay.classList.add('is-visible');
        overlay.setAttribute('aria-hidden', 'false');
        toggle.setAttribute('aria-expanded', 'true');
    }

    function closeSidebar() {
        sidebar.classList.remove('is-open');
        overlay.classList.remove('is-visible');
        overlay.setAttribute('aria-hidden', 'true');
        toggle.setAttribute('aria-expanded', 'false');
    }

    toggle.addEventListener('click', function () {
        sidebar.classList.contains('is-open') ? closeSidebar() : openSidebar();
    });

    overlay.addEventListener('click', closeSidebar);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeSidebar();
    });

    sidebar.querySelectorAll('a.sidebar-link').forEach(function (link) {
        link.addEventListener('click', closeSidebar);
    });
})();
</script>
</body>
</html>
