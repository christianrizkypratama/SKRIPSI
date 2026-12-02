<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/session.php';

if (empty($_SESSION['admin_id']) || (int) $_SESSION['admin_id'] < 1) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/koneksi.php';

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tanggalValid(string $tanggal): bool
{
    if ($tanggal === '') {
        return true;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $tanggal);
    return $date instanceof DateTime && $date->format('Y-m-d') === $tanggal;
}

function urlLaporan(array $ubah = []): string
{
    $parameter = [
        'jenis' => (string) ($_GET['jenis'] ?? 'peminjaman'),
        'mulai' => (string) ($_GET['mulai'] ?? ''),
        'sampai' => (string) ($_GET['sampai'] ?? ''),
        'q' => (string) ($_GET['q'] ?? ''),
        'status' => (string) ($_GET['status'] ?? ''),
    ];

    foreach ($ubah as $key => $value) {
        $parameter[$key] = $value;
    }

    return 'laporan.php?' . http_build_query($parameter);
}

$jenis = (string) ($_GET['jenis'] ?? 'peminjaman');
$jenisDiizinkan = ['peminjaman', 'pengembalian', 'koleksi', 'kunjungan'];
if (!in_array($jenis, $jenisDiizinkan, true)) {
    $jenis = 'peminjaman';
}

$mulai = trim((string) ($_GET['mulai'] ?? ''));
$sampai = trim((string) ($_GET['sampai'] ?? ''));
$q = trim((string) ($_GET['q'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));

if (strlen($q) > 100) {
    $q = substr($q, 0, 100);
}

$error = '';
$rows = [];
$stats = [];
$totalRows = 0;
$totalPages = 1;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = ($page !== false && $page > 0) ? $page : 1;
$perPage = 40;
$offset = ($page - 1) * $perPage;
$isExport = (($_GET['export'] ?? '') === 'csv');
$isPrint = (($_GET['print'] ?? '') === '1');

$judulLaporan = [
    'peminjaman' => 'Laporan Peminjaman',
    'pengembalian' => 'Laporan Pengembalian',
    'koleksi' => 'Laporan Koleksi Buku',
    'kunjungan' => 'Laporan Kunjungan Perpustakaan',
];

$columns = [];
$statCards = [];

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Koneksi database tidak tersedia.');
    }

    if (!tanggalValid($mulai) || !tanggalValid($sampai)) {
        throw new InvalidArgumentException('Format tanggal tidak valid.');
    }

    if ($mulai !== '' && $sampai !== '' && $mulai > $sampai) {
        throw new InvalidArgumentException('Tanggal mulai tidak boleh melebihi tanggal sampai.');
    }

    $fromSql = '';
    $selectSql = '';
    $where = [];
    $params = [];
    $orderBy = '';

    if ($jenis === 'peminjaman') {
        $fromSql = "
            FROM peminjaman p
            INNER JOIN detail_peminjaman dp ON dp.id_peminjaman = p.id_peminjaman
            LEFT JOIN siswa s ON s.id_siswa = p.id_siswa
            LEFT JOIN guru g ON g.id_guru = p.id_guru
            INNER JOIN eksemplar e ON e.id_eksemplar = dp.id_eksemplar
            INNER JOIN buku b ON b.id_buku = e.id_buku
        ";

        $selectSql = "
            SELECT
                p.kode_peminjaman,
                CASE WHEN p.id_guru IS NOT NULL THEN 'Guru' ELSE 'Siswa' END AS jenis_peminjam,
                COALESCE(g.nama_guru, s.nama_siswa, '-') AS nama_peminjam,
                p.tanggal_pinjam,
                p.batas_kembali,
                b.judul_buku,
                e.nomor_induk_buku,
                CASE
                    WHEN dp.status_detail = 'dikembalikan' THEN 'Dikembalikan'
                    WHEN p.batas_kembali < CURRENT_DATE() THEN 'Terlambat'
                    ELSE 'Dipinjam'
                END AS status_buku,
                dp.tanggal_kembali
        ";

        if ($mulai !== '') {
            $where[] = 'p.tanggal_pinjam >= ?';
            $params[] = $mulai;
        }
        if ($sampai !== '') {
            $where[] = 'p.tanggal_pinjam <= ?';
            $params[] = $sampai;
        }
        if ($q !== '') {
            $where[] = "(
                p.kode_peminjaman LIKE ?
                OR COALESCE(g.nama_guru, s.nama_siswa, '') LIKE ?
                OR b.judul_buku LIKE ?
                OR e.nomor_induk_buku LIKE ?
            )";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        $orderBy = ' ORDER BY p.tanggal_pinjam DESC, p.id_peminjaman DESC, dp.id_detail_peminjaman ASC';

        $statSql = "
            SELECT
                COUNT(DISTINCT p.id_peminjaman) AS transaksi,
                COUNT(dp.id_detail_peminjaman) AS eksemplar,
                COALESCE(SUM(dp.status_detail = 'dipinjam'), 0) AS masih_dipinjam,
                COALESCE(SUM(dp.status_detail = 'dikembalikan'), 0) AS sudah_dikembalikan,
                COALESCE(SUM(dp.status_detail = 'dipinjam' AND p.batas_kembali < CURRENT_DATE()), 0) AS terlambat
            {$fromSql}
        ";

        $columns = [
            ['label' => 'Kode Transaksi', 'key' => 'kode_peminjaman'],
            ['label' => 'Peminjam', 'key' => 'nama_peminjam'],
            ['label' => 'Jenis', 'key' => 'jenis_peminjam'],
            ['label' => 'Judul Buku', 'key' => 'judul_buku'],
            ['label' => 'Nomor Induk', 'key' => 'nomor_induk_buku'],
            ['label' => 'Tanggal Pinjam', 'key' => 'tanggal_pinjam'],
            ['label' => 'Batas Kembali', 'key' => 'batas_kembali'],
            ['label' => 'Status', 'key' => 'status_buku'],
        ];

        $statCards = [
            ['label' => 'Transaksi', 'key' => 'transaksi', 'note' => 'Jumlah transaksi unik'],
            ['label' => 'Eksemplar Dipinjam', 'key' => 'eksemplar', 'note' => 'Jumlah buku fisik dalam transaksi'],
            ['label' => 'Masih Dipinjam', 'key' => 'masih_dipinjam', 'note' => 'Eksemplar belum dikembalikan'],
            ['label' => 'Terlambat', 'key' => 'terlambat', 'note' => 'Masih dipinjam melewati batas'],
        ];
    } elseif ($jenis === 'pengembalian') {
        $fromSql = "
            FROM pengembalian pg
            INNER JOIN detail_peminjaman dp ON dp.id_detail_peminjaman = pg.id_detail_peminjaman
            INNER JOIN peminjaman p ON p.id_peminjaman = dp.id_peminjaman
            LEFT JOIN siswa s ON s.id_siswa = p.id_siswa
            LEFT JOIN guru g ON g.id_guru = p.id_guru
            INNER JOIN eksemplar e ON e.id_eksemplar = dp.id_eksemplar
            INNER JOIN buku b ON b.id_buku = e.id_buku
        ";

        $selectSql = "
            SELECT
                p.kode_peminjaman,
                CASE WHEN p.id_guru IS NOT NULL THEN 'Guru' ELSE 'Siswa' END AS jenis_peminjam,
                COALESCE(g.nama_guru, s.nama_siswa, '-') AS nama_peminjam,
                b.judul_buku,
                e.nomor_induk_buku,
                p.batas_kembali,
                pg.tanggal_kembali,
                pg.kondisi_buku,
                CASE
                    WHEN pg.tanggal_kembali > p.batas_kembali THEN 'Terlambat'
                    ELSE 'Tepat Waktu'
                END AS ketepatan
        ";

        if ($mulai !== '') {
            $where[] = 'pg.tanggal_kembali >= ?';
            $params[] = $mulai;
        }
        if ($sampai !== '') {
            $where[] = 'pg.tanggal_kembali <= ?';
            $params[] = $sampai;
        }
        if ($q !== '') {
            $where[] = "(
                p.kode_peminjaman LIKE ?
                OR COALESCE(g.nama_guru, s.nama_siswa, '') LIKE ?
                OR b.judul_buku LIKE ?
                OR e.nomor_induk_buku LIKE ?
            )";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        $orderBy = ' ORDER BY pg.tanggal_kembali DESC, pg.id_pengembalian DESC';

        $statSql = "
            SELECT
                COUNT(*) AS total_kembali,
                COALESCE(SUM(pg.tanggal_kembali <= p.batas_kembali), 0) AS tepat_waktu,
                COALESCE(SUM(pg.tanggal_kembali > p.batas_kembali), 0) AS terlambat,
                COALESCE(SUM(pg.kondisi_buku <> 'baik'), 0) AS kondisi_perlu_perhatian
            {$fromSql}
        ";

        $columns = [
            ['label' => 'Kode Transaksi', 'key' => 'kode_peminjaman'],
            ['label' => 'Peminjam', 'key' => 'nama_peminjam'],
            ['label' => 'Jenis', 'key' => 'jenis_peminjam'],
            ['label' => 'Judul Buku', 'key' => 'judul_buku'],
            ['label' => 'Nomor Induk', 'key' => 'nomor_induk_buku'],
            ['label' => 'Batas Kembali', 'key' => 'batas_kembali'],
            ['label' => 'Tanggal Kembali', 'key' => 'tanggal_kembali'],
            ['label' => 'Kondisi Buku', 'key' => 'kondisi_buku'],
            ['label' => 'Ketepatan', 'key' => 'ketepatan'],
        ];

        $statCards = [
            ['label' => 'Total Pengembalian', 'key' => 'total_kembali', 'note' => 'Jumlah eksemplar dikembalikan'],
            ['label' => 'Tepat Waktu', 'key' => 'tepat_waktu', 'note' => 'Dikembalikan sesuai batas waktu'],
            ['label' => 'Terlambat', 'key' => 'terlambat', 'note' => 'Dikembalikan setelah batas waktu'],
            ['label' => 'Kondisi Perlu Perhatian', 'key' => 'kondisi_perlu_perhatian', 'note' => 'Rusak atau hilang'],
        ];
    } elseif ($jenis === 'koleksi') {
        $fromSql = "
            FROM eksemplar e
            INNER JOIN buku b ON b.id_buku = e.id_buku
            LEFT JOIN kategori k ON k.id_kategori = b.id_kategori
            LEFT JOIN rak r ON r.id_rak = b.id_rak
        ";

        $selectSql = "
            SELECT
                b.judul_buku,
                b.pengarang,
                k.nama_kategori,
                e.nomor_induk_buku,
                e.status_ketersediaan,
                e.kondisi_fisik,
                r.kode_rak,
                r.nama_rak
        ";

        if ($q !== '') {
            $where[] = "(
                b.judul_buku LIKE ?
                OR b.pengarang LIKE ?
                OR e.nomor_induk_buku LIKE ?
                OR k.nama_kategori LIKE ?
                OR r.nama_rak LIKE ?
                OR r.kode_rak LIKE ?
            )";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        $statusDiizinkan = ['', 'tersedia', 'dipinjam', 'rusak', 'hilang'];
        if (!in_array($statusFilter, $statusDiizinkan, true)) {
            $statusFilter = '';
        }
        if ($statusFilter !== '') {
            $where[] = 'e.status_ketersediaan = ?';
            $params[] = $statusFilter;
        }

        $orderBy = ' ORDER BY b.judul_buku ASC, e.nomor_induk_buku ASC';

        $statSql = "
            SELECT
                COUNT(DISTINCT b.id_buku) AS judul,
                COUNT(e.id_eksemplar) AS eksemplar,
                COALESCE(SUM(e.status_ketersediaan = 'tersedia'), 0) AS tersedia,
                COALESCE(SUM(e.status_ketersediaan = 'dipinjam'), 0) AS dipinjam,
                COALESCE(SUM(e.status_ketersediaan IN ('rusak', 'hilang')), 0) AS rusak_hilang
            {$fromSql}
        ";

        $columns = [
            ['label' => 'Judul Buku', 'key' => 'judul_buku'],
            ['label' => 'Pengarang', 'key' => 'pengarang'],
            ['label' => 'Kategori', 'key' => 'nama_kategori'],
            ['label' => 'Nomor Induk', 'key' => 'nomor_induk_buku'],
            ['label' => 'Rak', 'key' => 'nama_rak'],
            ['label' => 'Status', 'key' => 'status_ketersediaan'],
            ['label' => 'Kondisi Fisik', 'key' => 'kondisi_fisik'],
        ];

        $statCards = [
            ['label' => 'Judul Buku', 'key' => 'judul', 'note' => 'Jumlah judul koleksi'],
            ['label' => 'Total Eksemplar', 'key' => 'eksemplar', 'note' => 'Jumlah seluruh buku fisik'],
            ['label' => 'Tersedia', 'key' => 'tersedia', 'note' => 'Siap dipinjam'],
            ['label' => 'Dipinjam', 'key' => 'dipinjam', 'note' => 'Sedang digunakan peminjam'],
        ];
    } else {
        $fromSql = "
            FROM kunjungan k
            LEFT JOIN siswa s ON s.id_siswa = k.id_siswa
            LEFT JOIN guru g ON g.id_guru = k.id_guru
        ";

        $selectSql = "
            SELECT
                k.tanggal_kunjungan,
                k.waktu_kunjungan,
                CASE
                    WHEN k.id_guru IS NOT NULL THEN 'Guru'
                    ELSE 'Siswa'
                END AS jenis_pengunjung,
                CASE
                    WHEN k.id_guru IS NOT NULL THEN CONCAT('ID Guru: ', k.id_guru)
                    ELSE COALESCE(NULLIF(s.nis, ''), CONCAT('ID Siswa: ', k.id_siswa))
                END AS identitas,
                COALESCE(s.nama_siswa, g.nama_guru) AS nama_pengunjung,
                CASE
                    WHEN k.id_guru IS NOT NULL THEN 'Guru'
                    ELSE COALESCE(NULLIF(s.kelas, ''), '-')
                END AS kelas_peran,
                k.metode_pencatatan,
                k.keterangan
        ";

        if ($mulai !== '') {
            $where[] = 'k.tanggal_kunjungan >= ?';
            $params[] = $mulai;
        }
        if ($sampai !== '') {
            $where[] = 'k.tanggal_kunjungan <= ?';
            $params[] = $sampai;
        }
        if ($q !== '') {
            $where[] = "(
                s.nis LIKE ?
                OR s.nama_siswa LIKE ?
                OR s.kelas LIKE ?
                OR g.nama_guru LIKE ?
                OR CAST(g.id_guru AS CHAR) LIKE ?
                OR k.keterangan LIKE ?
            )";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        $orderBy = ' ORDER BY k.tanggal_kunjungan DESC, k.waktu_kunjungan DESC, k.id_kunjungan DESC';

        $statSql = "
            SELECT
                COUNT(*) AS total_kunjungan,
                COUNT(DISTINCT k.id_siswa) AS siswa_unik,
                COUNT(DISTINCT k.id_guru) AS guru_unik
            {$fromSql}
        ";

        $columns = [
            ['label' => 'Tanggal', 'key' => 'tanggal_kunjungan'],
            ['label' => 'Waktu', 'key' => 'waktu_kunjungan'],
            ['label' => 'Jenis Pengunjung', 'key' => 'jenis_pengunjung'],
            ['label' => 'Identitas', 'key' => 'identitas'],
            ['label' => 'Nama Pengunjung', 'key' => 'nama_pengunjung'],
            ['label' => 'Kelas/Peran', 'key' => 'kelas_peran'],
            ['label' => 'Metode Pencatatan', 'key' => 'metode_pencatatan'],
            ['label' => 'Keterangan', 'key' => 'keterangan'],
        ];

        $statCards = [
            ['label' => 'Total Kunjungan', 'key' => 'total_kunjungan', 'note' => 'Jumlah catatan kunjungan siswa dan guru'],
            ['label' => 'Siswa Unik', 'key' => 'siswa_unik', 'note' => 'Siswa berbeda pada periode terpilih'],
            ['label' => 'Guru Unik', 'key' => 'guru_unik', 'note' => 'Guru berbeda pada periode terpilih'],
        ];
    }

    $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql . $whereSql);
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();

    $statsStmt = $pdo->prepare($statSql . $whereSql);
    $statsStmt->execute($params);
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    if ($isExport) {
        $exportStmt = $pdo->prepare($selectSql . $fromSql . $whereSql . $orderBy);
        $exportStmt->execute($params);
        $exportRows = $exportStmt->fetchAll(PDO::FETCH_ASSOC);

        $namaFile = 'laporan_' . $jenis . '_' . date('Ymd_His') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $namaFile . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new RuntimeException('File laporan tidak dapat dibuat.');
        }

        // BOM agar karakter Indonesia terbaca dengan baik di Excel.
        fwrite($output, "\xEF\xBB\xBF");

        $headerCsv = array_column($columns, 'label');
        fputcsv($output, $headerCsv, ';', '"', '');

        foreach ($exportRows as $exportRow) {
            $line = [];
            foreach ($columns as $column) {
                $value = (string) ($exportRow[$column['key']] ?? '');
                // Mencegah isi data dianggap sebagai formula ketika dibuka di spreadsheet.
                if ($value !== '' && preg_match('/^[=+\-@]/', $value)) {
                    $value = "'" . $value;
                }
                $line[] = $value;
            }
            fputcsv($output, $line, ';', '"', '');
        }

        fclose($output);
        exit;
    }

    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $perPage;
    }

    $sqlData = $selectSql . $fromSql . $whereSql . $orderBy;
    if (!$isPrint) {
        $sqlData .= ' LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset;
    }
    $dataStmt = $pdo->prepare($sqlData);
    $dataStmt->execute($params);
    $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    error_log('Kesalahan laporan perpustakaan: ' . $e->getMessage());
    $error = 'Laporan belum dapat ditampilkan. Periksa koneksi dan struktur database perpustakaan.';
}

function formatTanggalLaporan(string $tanggal): string
{
    if ($tanggal === '' || $tanggal === '0000-00-00') {
        return '-';
    }

    $bulan = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret',
        4 => 'April', 5 => 'Mei', 6 => 'Juni',
        7 => 'Juli', 8 => 'Agustus', 9 => 'September',
        10 => 'Oktober', 11 => 'November', 12 => 'Desember'
    ];

    $timestamp = strtotime($tanggal);
    if ($timestamp === false) {
        return $tanggal;
    }

    return (int) date('j', $timestamp) . ' ' .
        $bulan[(int) date('n', $timestamp)] . ' ' .
        date('Y', $timestamp);
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Laporan Perpustakaan | SMPN 1 Trangkil</title>

    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/laporan.css?v=20261201-2">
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
                    <h1>Laporan</h1>
                    <p>Rekap aktivitas dan koleksi perpustakaan</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">Kembali ke Dashboard</a>
        </header>

        <main class="container admin-content report-page">
            <section class="report-heading">
                <div>
                    <h1>Laporan Perpustakaan</h1>
                    <p>Pilih jenis laporan, tentukan periode, lalu tampilkan, cetak, atau unduh hasil laporan perpustakaan.</p>
                </div>
            </section>

            <?php if ($error !== ''): ?>
                <div class="report-alert" role="alert"><?= h($error) ?></div>
            <?php endif; ?>

            <section class="report-panel report-filter-panel">
                <form method="get" action="laporan.php" class="report-filter-form report-filter-form-<?= h($jenis) ?>" id="reportFilterForm">
                    <div class="report-field report-field-type">
                        <label for="jenis">Jenis Laporan</label>
                        <select name="jenis" id="jenis" onchange="this.form.submit()">
                            <option value="peminjaman" <?= $jenis === 'peminjaman' ? 'selected' : '' ?>>Peminjaman</option>
                            <option value="pengembalian" <?= $jenis === 'pengembalian' ? 'selected' : '' ?>>Pengembalian</option>
                            <option value="koleksi" <?= $jenis === 'koleksi' ? 'selected' : '' ?>>Koleksi Buku</option>
                            <option value="kunjungan" <?= $jenis === 'kunjungan' ? 'selected' : '' ?>>Kunjungan Siswa</option>
                        </select>
                    </div>

                    <?php if ($jenis !== 'koleksi'): ?>
                        <div class="report-field">
                            <label for="mulai">Tanggal Mulai</label>
                            <input type="date" name="mulai" id="mulai" value="<?= h($mulai) ?>">
                        </div>
                        <div class="report-field">
                            <label for="sampai">Tanggal Sampai</label>
                            <input type="date" name="sampai" id="sampai" value="<?= h($sampai) ?>">
                        </div>
                    <?php endif; ?>

                    <div class="report-field report-field-search">
                        <label for="q">Pencarian</label>
                        <input
                            type="search"
                            name="q"
                            id="q"
                            value="<?= h($q) ?>"
                            placeholder="<?= $jenis === 'kunjungan' ? 'Nama pengunjung atau identitas...' : 'Nama, judul, kode, atau nomor induk...' ?>"
                        >
                    </div>

                    <?php if ($jenis === 'koleksi'): ?>
                        <div class="report-field">
                            <label for="status">Status Koleksi</label>
                            <select name="status" id="status">
                                <option value="">Semua status</option>
                                <option value="tersedia" <?= $statusFilter === 'tersedia' ? 'selected' : '' ?>>Tersedia</option>
                                <option value="dipinjam" <?= $statusFilter === 'dipinjam' ? 'selected' : '' ?>>Dipinjam</option>
                                <option value="rusak" <?= $statusFilter === 'rusak' ? 'selected' : '' ?>>Rusak</option>
                                <option value="hilang" <?= $statusFilter === 'hilang' ? 'selected' : '' ?>>Hilang</option>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="report-filter-actions">
                        <button type="submit" class="report-btn report-btn-primary">Tampilkan</button>
                        <a href="laporan.php?jenis=<?= h($jenis) ?>" class="report-btn report-btn-light">Reset</a>
                    </div>
                </form>
            </section>

            <?php if ($error === ''): ?>
                <section class="report-summary report-summary-<?= count($statCards) ?>" aria-label="Ringkasan laporan">
                    <?php foreach ($statCards as $card): ?>
                        <article class="report-stat-card">
                            <span><?= h($card['label']) ?></span>
                            <strong><?= number_format((int) ($stats[$card['key']] ?? 0), 0, ',', '.') ?></strong>
                            <small><?= h($card['note']) ?></small>
                        </article>
                    <?php endforeach; ?>
                </section>

                <section class="report-panel">
                    <div class="report-table-heading">
                        <div>
                            <h2><?= h($judulLaporan[$jenis]) ?></h2>
                            <p>
                                <?php if ($jenis === 'koleksi'): ?>
                                    Daftar setiap eksemplar buku yang tercatat pada sistem.
                                <?php elseif ($mulai !== '' || $sampai !== ''): ?>
                                    Periode <?= $mulai !== '' ? h(formatTanggalLaporan($mulai)) : 'awal data' ?>
                                    sampai <?= $sampai !== '' ? h(formatTanggalLaporan($sampai)) : 'data terbaru' ?>.
                                <?php else: ?>
                                    Menampilkan data dari seluruh periode yang tersedia.
                                <?php endif; ?>
                            </p>
                        </div>
                        <div class="report-actions">
                            <a class="report-btn report-btn-light" href="<?= h(urlLaporan(['export' => 'csv', 'page' => 1])) ?>">
                                Unduh CSV
                            </a>
                            <a class="report-btn report-btn-primary" href="<?= h(urlLaporan(['print' => '1', 'page' => 1])) ?>" target="_blank" rel="noopener">
                                Cetak / Simpan PDF
                            </a>
                        </div>
                    </div>

                    <div class="report-table-meta">
                        <span>Total <?= number_format($totalRows, 0, ',', '.') ?> baris data</span>
                        <span><?= $isPrint ? 'Seluruh data laporan' : 'Halaman ' . (int) $page . ' dari ' . (int) $totalPages ?></span>
                    </div>

                    <div class="report-table-wrap">
                        <table class="report-table">
                            <thead>
                            <tr>
                                <th>No.</th>
                                <?php foreach ($columns as $column): ?>
                                    <th><?= h($column['label']) ?></th>
                                <?php endforeach; ?>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (!$rows): ?>
                                <tr>
                                    <td colspan="<?= count($columns) + 1 ?>" class="report-empty">
                                        Tidak ada data laporan untuk filter yang dipilih.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($rows as $index => $row): ?>
                                    <tr>
                                        <td><?= (int) ($offset + $index + 1) ?></td>
                                        <?php foreach ($columns as $column): ?>
                                            <?php
                                            $value = $row[$column['key']] ?? '';
                                            if (in_array($column['key'], ['tanggal_pinjam', 'batas_kembali', 'tanggal_kembali', 'tanggal_kunjungan'], true)) {
                                                $value = formatTanggalLaporan((string) $value);
                                            } elseif ($column['key'] === 'waktu_kunjungan') {
                                                $value = $value ? substr((string) $value, 0, 5) : '-';
                                            } elseif ($value === null || $value === '') {
                                                $value = '-';
                                            }
                                            $badgeKeys = ['status_buku', 'status_ketersediaan', 'ketepatan', 'kondisi_buku'];
                                            $isBadge = in_array($column['key'], $badgeKeys, true);
                                            ?>
                                            <td>
                                                <?php if ($isBadge): ?>
                                                    <span class="report-badge report-badge-<?= h(str_replace([' ', '_'], '-', strtolower((string) $value))) ?>">
                                                        <?= h(ucfirst((string) $value)) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <?= h($value) ?>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if (!$isPrint && $totalPages > 1): ?>
                        <nav class="report-pagination" aria-label="Navigasi halaman laporan">
                            <span><?= $isPrint ? 'Seluruh data laporan' : 'Halaman ' . (int) $page . ' dari ' . (int) $totalPages ?></span>
                            <div>
                                <?php if ($page > 1): ?>
                                    <a href="<?= h(urlLaporan(['page' => $page - 1])) ?>">← Sebelumnya</a>
                                <?php endif; ?>
                                <?php if ($page < $totalPages): ?>
                                    <a href="<?= h(urlLaporan(['page' => $page + 1])) ?>">Berikutnya →</a>
                                <?php endif; ?>
                            </div>
                        </nav>
                    <?php endif; ?>
                </section>

                <p class="report-footnote">
                    Laporan disusun berdasarkan data yang tercatat dalam sistem perpustakaan. Unduh CSV dapat dibuka menggunakan Microsoft Excel atau aplikasi spreadsheet lainnya. Tombol cetak juga dapat digunakan untuk menyimpan laporan sebagai PDF melalui pengaturan printer browser.
                </p>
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
        toggle.setAttribute('aria-expanded', 'true');
    }

    function closeSidebar() {
        sidebar.classList.remove('is-open');
        overlay.classList.remove('is-visible');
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
<?php if ($isPrint): ?>
<script>window.addEventListener('load', function () { window.print(); });</script>
<?php endif; ?>
</body>
</html>
