<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../config/koneksi.php';

if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirectEksemplar(int $idBuku): never
{
    header('Location: eksemplar.php?id=' . $idBuku);
    exit;
}

/**
 * Periksa apakah ID eksemplar masih dipakai tabel lain.
 * Pemeriksaan dilakukan berdasarkan kolom id_eksemplar di database aktif,
 * sehingga nama tabel transaksi tidak perlu ditebak.
 */
function eksemplarMasihDireferensikan(PDO $pdo, int $idEksemplar): bool
{
    $stmtKolom = $pdo->prepare(
        "SELECT TABLE_NAME, COLUMN_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND COLUMN_NAME = 'id_eksemplar'
           AND TABLE_NAME <> 'eksemplar'"
    );
    $stmtKolom->execute();

    foreach ($stmtKolom->fetchAll(PDO::FETCH_ASSOC) as $referensi) {
        $namaTabel = str_replace('`', '``', (string) $referensi['TABLE_NAME']);
        $namaKolom = str_replace('`', '``', (string) $referensi['COLUMN_NAME']);

        $sql = "SELECT COUNT(*) FROM `{$namaTabel}` WHERE `{$namaKolom}` = ?";
        $stmtCek = $pdo->prepare($sql);
        $stmtCek->execute([$idEksemplar]);

        if ((int) $stmtCek->fetchColumn() > 0) {
            return true;
        }
    }

    return false;
}

$idBukuRaw = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['id_buku'] ?? '')
    : ($_GET['id'] ?? '');

$idBuku = ctype_digit((string) $idBukuRaw) ? (int) $idBukuRaw : 0;

if ($idBuku < 1) {
    header('Location: buku.php');
    exit;
}

if (empty($_SESSION['csrf_eksemplar'])) {
    $_SESSION['csrf_eksemplar'] = bin2hex(random_bytes(32));
}

$error = '';
$flash = $_SESSION['flash_eksemplar'] ?? '';
unset($_SESSION['flash_eksemplar']);

$nomorIndukInput = '';
$kondisiInput = 'baik';
$statusInput = 'tersedia';

$stmtBuku = $pdo->prepare(
    'SELECT id_buku, judul_buku, isbn, pengarang, penerbit
     FROM buku
     WHERE id_buku = ?
     LIMIT 1'
);
$stmtBuku->execute([$idBuku]);
$buku = $stmtBuku->fetch(PDO::FETCH_ASSOC);

if (!$buku) {
    $_SESSION['flash_buku'] = 'Data buku tidak ditemukan.';
    header('Location: buku.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| Proses tambah, edit, dan hapus eksemplar
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $aksi = (string) ($_POST['aksi'] ?? '');

    if (
        !is_string($token)
        || empty($_SESSION['csrf_eksemplar'])
        || !hash_equals($_SESSION['csrf_eksemplar'], $token)
    ) {
        $error = 'Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.';
    } else {
        try {
            if ($aksi === 'tambah') {
                $nomorIndukInput = trim((string) ($_POST['nomor_induk_buku'] ?? ''));
                $kondisiInput = (string) ($_POST['kondisi_fisik'] ?? 'baik');

                if ($nomorIndukInput === '') {
                    throw new InvalidArgumentException('Nomor induk buku wajib diisi sesuai data inventaris.');
                }

                if (strlen($nomorIndukInput) > 60) {
                    throw new InvalidArgumentException('Nomor induk buku maksimal 60 karakter.');
                }

                if (!in_array($kondisiInput, ['baik', 'rusak ringan', 'rusak berat'], true)) {
                    throw new InvalidArgumentException('Kondisi fisik tidak valid.');
                }

                $cekNomor = $pdo->prepare(
                    'SELECT id_eksemplar
                     FROM eksemplar
                     WHERE nomor_induk_buku = ?
                     LIMIT 1'
                );
                $cekNomor->execute([$nomorIndukInput]);

                if ($cekNomor->fetchColumn()) {
                    throw new InvalidArgumentException('Nomor induk tersebut sudah terdaftar. Periksa kembali nomor inventaris.');
                }

                $statusAwal = $kondisiInput === 'baik' ? 'tersedia' : 'rusak';

                $stmtTambah = $pdo->prepare(
                    'INSERT INTO eksemplar
                        (id_buku, nomor_induk_buku, status_ketersediaan, kondisi_fisik)
                     VALUES (?, ?, ?, ?)'
                );
                $stmtTambah->execute([
                    $idBuku,
                    $nomorIndukInput,
                    $statusAwal,
                    $kondisiInput,
                ]);

                $_SESSION['flash_eksemplar'] =
                    'Eksemplar dengan nomor induk ' . $nomorIndukInput . ' berhasil ditambahkan.';
                redirectEksemplar($idBuku);
            }

            if ($aksi === 'edit') {
                $idEksemplarRaw = $_POST['id_eksemplar'] ?? '';
                $idEksemplar = ctype_digit((string) $idEksemplarRaw)
                    ? (int) $idEksemplarRaw
                    : 0;

                if ($idEksemplar < 1) {
                    throw new InvalidArgumentException('ID eksemplar tidak valid.');
                }

                $stmtLama = $pdo->prepare(
                    'SELECT id_eksemplar, nomor_induk_buku, status_ketersediaan
                     FROM eksemplar
                     WHERE id_eksemplar = ? AND id_buku = ?
                     LIMIT 1'
                );
                $stmtLama->execute([$idEksemplar, $idBuku]);
                $dataLama = $stmtLama->fetch(PDO::FETCH_ASSOC);

                if (!$dataLama) {
                    throw new InvalidArgumentException('Data eksemplar tidak ditemukan.');
                }

                if ($dataLama['status_ketersediaan'] === 'dipinjam') {
                    throw new InvalidArgumentException('Eksemplar sedang dipinjam. Perubahan data dilakukan setelah buku dikembalikan.');
                }

                $nomorIndukInput = trim((string) ($_POST['nomor_induk_buku'] ?? ''));
                $kondisiInput = (string) ($_POST['kondisi_fisik'] ?? '');
                $statusInput = (string) ($_POST['status_ketersediaan'] ?? '');

                if ($nomorIndukInput === '') {
                    throw new InvalidArgumentException('Nomor induk buku wajib diisi.');
                }

                if (strlen($nomorIndukInput) > 60) {
                    throw new InvalidArgumentException('Nomor induk buku maksimal 60 karakter.');
                }

                if (!in_array($kondisiInput, ['baik', 'rusak ringan', 'rusak berat'], true)) {
                    throw new InvalidArgumentException('Kondisi fisik tidak valid.');
                }

                if (!in_array($statusInput, ['tersedia', 'rusak', 'hilang'], true)) {
                    throw new InvalidArgumentException('Status ketersediaan tidak valid. Status dipinjam dikelola melalui transaksi.');
                }

                if ($statusInput === 'tersedia' && $kondisiInput !== 'baik') {
                    throw new InvalidArgumentException('Eksemplar hanya dapat berstatus tersedia jika kondisi fisiknya baik.');
                }

                if ($statusInput === 'rusak' && $kondisiInput === 'baik') {
                    throw new InvalidArgumentException('Jika kondisi fisik baik, pilih status tersedia atau sesuaikan kondisi fisiknya.');
                }

                $cekNomor = $pdo->prepare(
                    'SELECT id_eksemplar
                     FROM eksemplar
                     WHERE nomor_induk_buku = ?
                       AND id_eksemplar <> ?
                     LIMIT 1'
                );
                $cekNomor->execute([$nomorIndukInput, $idEksemplar]);

                if ($cekNomor->fetchColumn()) {
                    throw new InvalidArgumentException('Nomor induk tersebut sudah digunakan oleh eksemplar lain.');
                }

                $stmtUpdate = $pdo->prepare(
                    'UPDATE eksemplar
                     SET nomor_induk_buku = ?,
                         kondisi_fisik = ?,
                         status_ketersediaan = ?
                     WHERE id_eksemplar = ? AND id_buku = ?'
                );
                $stmtUpdate->execute([
                    $nomorIndukInput,
                    $kondisiInput,
                    $statusInput,
                    $idEksemplar,
                    $idBuku,
                ]);

                $_SESSION['flash_eksemplar'] =
                    'Data eksemplar ' . $nomorIndukInput . ' berhasil diperbarui.';
                redirectEksemplar($idBuku);
            }

            if ($aksi === 'hapus') {
                $idEksemplarRaw = $_POST['id_eksemplar'] ?? '';
                $idEksemplar = ctype_digit((string) $idEksemplarRaw)
                    ? (int) $idEksemplarRaw
                    : 0;

                if ($idEksemplar < 1) {
                    throw new InvalidArgumentException('ID eksemplar tidak valid.');
                }

                $stmtCek = $pdo->prepare(
                    'SELECT id_eksemplar, nomor_induk_buku, status_ketersediaan
                     FROM eksemplar
                     WHERE id_eksemplar = ? AND id_buku = ?
                     LIMIT 1'
                );
                $stmtCek->execute([$idEksemplar, $idBuku]);
                $dataHapus = $stmtCek->fetch(PDO::FETCH_ASSOC);

                if (!$dataHapus) {
                    throw new InvalidArgumentException('Data eksemplar tidak ditemukan.');
                }

                if ($dataHapus['status_ketersediaan'] === 'dipinjam') {
                    throw new InvalidArgumentException('Eksemplar sedang dipinjam dan tidak dapat dihapus.');
                }

                if (eksemplarMasihDireferensikan($pdo, $idEksemplar)) {
                    throw new InvalidArgumentException(
                        'Eksemplar tidak dapat dihapus karena sudah tercatat pada riwayat transaksi. Data inventaris perlu dipertahankan.'
                    );
                }

                $stmtHapus = $pdo->prepare(
                    'DELETE FROM eksemplar
                     WHERE id_eksemplar = ? AND id_buku = ?'
                );
                $stmtHapus->execute([$idEksemplar, $idBuku]);

                $_SESSION['flash_eksemplar'] =
                    'Eksemplar ' . $dataHapus['nomor_induk_buku'] . ' berhasil dihapus.';
                redirectEksemplar($idBuku);
            }

            throw new InvalidArgumentException('Aksi tidak dikenali.');
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (PDOException $e) {
            error_log('Kesalahan pengelolaan eksemplar: ' . $e->getMessage());
            if ($e->getCode() === '23000') {
                $error = 'Nomor induk sudah terdaftar atau eksemplar masih terhubung dengan data transaksi.';
            } else {
                $error = 'Data eksemplar gagal diproses. Periksa koneksi dan struktur database.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Data untuk formulir edit
|--------------------------------------------------------------------------
*/
$idEditRaw = trim((string) ($_GET['edit'] ?? ''));
$idEdit = ctype_digit($idEditRaw) ? (int) $idEditRaw : 0;
$dataEdit = null;

if ($idEdit > 0) {
    $stmtEdit = $pdo->prepare(
        'SELECT id_eksemplar, nomor_induk_buku, status_ketersediaan, kondisi_fisik
         FROM eksemplar
         WHERE id_eksemplar = ? AND id_buku = ?
         LIMIT 1'
    );
    $stmtEdit->execute([$idEdit, $idBuku]);
    $dataEdit = $stmtEdit->fetch(PDO::FETCH_ASSOC);

    if (!$dataEdit) {
        $_SESSION['flash_eksemplar'] = 'Data eksemplar yang dipilih tidak ditemukan.';
        redirectEksemplar($idBuku);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error !== '' && ($_POST['aksi'] ?? '') === 'edit') {
    $dataEdit = [
        'id_eksemplar' => (int) ($_POST['id_eksemplar'] ?? 0),
        'nomor_induk_buku' => (string) ($_POST['nomor_induk_buku'] ?? ''),
        'kondisi_fisik' => (string) ($_POST['kondisi_fisik'] ?? 'baik'),
        'status_ketersediaan' => (string) ($_POST['status_ketersediaan'] ?? 'tersedia'),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error !== '' && ($_POST['aksi'] ?? '') === 'tambah') {
    $nomorIndukInput = (string) ($_POST['nomor_induk_buku'] ?? '');
    $kondisiInput = (string) ($_POST['kondisi_fisik'] ?? 'baik');
}

/*
|--------------------------------------------------------------------------
| Ringkasan seluruh eksemplar untuk judul buku ini
|--------------------------------------------------------------------------
*/
$stmtRingkasan = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        COALESCE(SUM(status_ketersediaan = 'tersedia'), 0) AS tersedia,
        COALESCE(SUM(status_ketersediaan = 'dipinjam'), 0) AS dipinjam,
        COALESCE(SUM(status_ketersediaan = 'rusak'), 0) AS rusak,
        COALESCE(SUM(status_ketersediaan = 'hilang'), 0) AS hilang
     FROM eksemplar
     WHERE id_buku = ?"
);
$stmtRingkasan->execute([$idBuku]);
$ringkasan = $stmtRingkasan->fetch(PDO::FETCH_ASSOC) ?: [];

$jumlahTotal = (int) ($ringkasan['total'] ?? 0);
$jumlahTersedia = (int) ($ringkasan['tersedia'] ?? 0);
$jumlahDipinjam = (int) ($ringkasan['dipinjam'] ?? 0);
$jumlahRusak = (int) ($ringkasan['rusak'] ?? 0);
$jumlahHilang = (int) ($ringkasan['hilang'] ?? 0);

/*
|--------------------------------------------------------------------------
| Pencarian dan filter daftar eksemplar
|--------------------------------------------------------------------------
*/
$q = trim((string) ($_GET['q'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$filterKondisi = trim((string) ($_GET['kondisi'] ?? ''));

$where = ['id_buku = ?'];
$params = [$idBuku];

if ($q !== '') {
    $where[] = 'nomor_induk_buku LIKE ?';
    $params[] = '%' . $q . '%';
}

if (in_array($filterStatus, ['tersedia', 'dipinjam', 'rusak', 'hilang'], true)) {
    $where[] = 'status_ketersediaan = ?';
    $params[] = $filterStatus;
} else {
    $filterStatus = '';
}

if (in_array($filterKondisi, ['baik', 'rusak ringan', 'rusak berat'], true)) {
    $where[] = 'kondisi_fisik = ?';
    $params[] = $filterKondisi;
} else {
    $filterKondisi = '';
}

$sqlDaftar = '
    SELECT id_eksemplar, nomor_induk_buku, status_ketersediaan, kondisi_fisik, created_at
    FROM eksemplar
    WHERE ' . implode(' AND ', $where) . '
    ORDER BY nomor_induk_buku ASC';

$stmtDaftar = $pdo->prepare($sqlDaftar);
$stmtDaftar->execute($params);
$daftarEksemplar = $stmtDaftar->fetchAll(PDO::FETCH_ASSOC);


$jumlahHasil = count($daftarEksemplar);

// Popup tambah dibuka kembali jika validasi tambah gagal.
$bukaModalTambahOtomatis = (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && $error !== ''
    && (string) ($_POST['aksi'] ?? '') === 'tambah'
);

// Popup edit dibuka otomatis saat memilih Edit atau ketika validasi edit gagal.
$bukaModalEditOtomatis = $dataEdit !== null;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kelola Eksemplar | Perpustakaan SMPN 1 Trangkil</title>

    <!-- Layout bersama agar konsisten dengan halaman Data Buku dan Kategori Buku -->
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">

    <!-- CSS khusus halaman Kelola Eksemplar -->
    <link rel="stylesheet" href="../assets/css/eksemplar.css?v=20261201-2">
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
                    <h1>Kelola Eksemplar</h1>
                    <p>Pengelolaan inventaris fisik Perpustakaan SMPN 1 Trangkil</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="buku.php">
                Kembali ke Data Buku
            </a>
        </header>

        <main class="container admin-content copy-page">

            <section class="copy-heading">
                <div>
                    <h1>Kelola Eksemplar</h1>
                    <p>
                        Kelola nomor inventaris setiap buku fisik. Nomor induk harus mengikuti
                        nomor asli yang tercantum pada buku atau data inventaris perpustakaan.
                    </p>
                </div>

                <div class="copy-heading-actions">
                    <a href="buku.php" class="copy-btn copy-btn-light">← Data Buku</a>
                    <button type="button" class="copy-btn copy-btn-primary" id="openAddCopyModal">
                        <span aria-hidden="true">＋</span> Tambah Eksemplar
                    </button>
                </div>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="copy-alert copy-alert-success" role="status" aria-live="polite">
                    <?= h($flash) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="copy-alert copy-alert-danger" role="alert" aria-live="assertive">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <section class="copy-book-card">
                <div class="copy-book-label">Judul buku yang sedang dikelola</div>
                <h2><?= h($buku['judul_buku']) ?></h2>

                <div class="copy-book-meta">
                    <span>ID Buku: <?= (int) $buku['id_buku'] ?></span>
                    <span>ISBN: <?= !empty($buku['isbn']) ? h($buku['isbn']) : 'Tidak tersedia' ?></span>
                    <?php if (!empty($buku['pengarang'])): ?>
                        <span>Pengarang: <?= h($buku['pengarang']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($buku['penerbit'])): ?>
                        <span>Penerbit: <?= h($buku['penerbit']) ?></span>
                    <?php endif; ?>
                </div>
            </section>

            <section class="copy-stats" aria-label="Ringkasan eksemplar">
                <article class="copy-stat">
                    <span class="copy-stat-label">Total Eksemplar</span>
                    <strong class="copy-stat-value"><?= number_format($jumlahTotal, 0, ',', '.') ?></strong>
                </article>

                <article class="copy-stat copy-stat-available">
                    <span class="copy-stat-label">Tersedia</span>
                    <strong class="copy-stat-value"><?= number_format($jumlahTersedia, 0, ',', '.') ?></strong>
                </article>

                <article class="copy-stat copy-stat-loaned">
                    <span class="copy-stat-label">Sedang Dipinjam</span>
                    <strong class="copy-stat-value"><?= number_format($jumlahDipinjam, 0, ',', '.') ?></strong>
                </article>

                <article class="copy-stat copy-stat-damaged">
                    <span class="copy-stat-label">Rusak</span>
                    <strong class="copy-stat-value"><?= number_format($jumlahRusak, 0, ',', '.') ?></strong>
                </article>

                <article class="copy-stat copy-stat-lost">
                    <span class="copy-stat-label">Hilang</span>
                    <strong class="copy-stat-value"><?= number_format($jumlahHilang, 0, ',', '.') ?></strong>
                </article>
            </section>

            <section class="copy-panel copy-list-panel">
                <div class="copy-panel-heading">
                    <div>
                        <h2>Daftar Eksemplar</h2>
                        <p>
                            Cari nomor induk dan gunakan filter status atau kondisi untuk
                            menemukan eksemplar dengan lebih mudah.
                        </p>
                    </div>
                    <span class="copy-total-label">
                        <?= number_format($jumlahHasil, 0, ',', '.') ?> hasil
                    </span>
                </div>

                <form method="get" action="eksemplar.php" class="copy-filter">
                    <input type="hidden" name="id" value="<?= (int) $idBuku ?>">

                    <div class="copy-filter-search">
                        <label for="q">Cari Nomor Induk</label>
                        <input
                            type="search"
                            id="q"
                            name="q"
                            value="<?= h($q) ?>"
                            placeholder="Contoh: 21.632"
                        >
                    </div>

                    <div>
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            <option value="">Semua Status</option>
                            <option value="tersedia" <?= $filterStatus === 'tersedia' ? 'selected' : '' ?>>Tersedia</option>
                            <option value="dipinjam" <?= $filterStatus === 'dipinjam' ? 'selected' : '' ?>>Dipinjam</option>
                            <option value="rusak" <?= $filterStatus === 'rusak' ? 'selected' : '' ?>>Rusak</option>
                            <option value="hilang" <?= $filterStatus === 'hilang' ? 'selected' : '' ?>>Hilang</option>
                        </select>
                    </div>

                    <div>
                        <label for="kondisi">Kondisi Fisik</label>
                        <select id="kondisi" name="kondisi">
                            <option value="">Semua Kondisi</option>
                            <option value="baik" <?= $filterKondisi === 'baik' ? 'selected' : '' ?>>Baik</option>
                            <option value="rusak ringan" <?= $filterKondisi === 'rusak ringan' ? 'selected' : '' ?>>Rusak Ringan</option>
                            <option value="rusak berat" <?= $filterKondisi === 'rusak berat' ? 'selected' : '' ?>>Rusak Berat</option>
                        </select>
                    </div>

                    <div class="copy-filter-actions">
                        <button type="submit" class="copy-btn copy-btn-primary">Terapkan</button>
                        <a href="eksemplar.php?id=<?= (int) $idBuku ?>" class="copy-btn copy-btn-light">Reset</a>
                    </div>
                </form>

                <div class="copy-table-wrap">
                    <table class="copy-table">
                        <thead>
                            <tr>
                                <th>No.</th>
                                <th>Nomor Induk</th>
                                <th>Kondisi Fisik</th>
                                <th>Status</th>
                                <th>Ditambahkan</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (!$daftarEksemplar): ?>
                                <tr>
                                    <td colspan="6" class="copy-empty">
                                        <strong>Data eksemplar tidak ditemukan.</strong>
                                        <span>Ubah filter pencarian atau tambahkan eksemplar baru.</span>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($daftarEksemplar as $index => $item): ?>
                                    <?php
                                    $status = (string) $item['status_ketersediaan'];
                                    $kelasStatus = 'copy-badge-available';

                                    if ($status === 'dipinjam') {
                                        $kelasStatus = 'copy-badge-loaned';
                                    } elseif ($status === 'rusak') {
                                        $kelasStatus = 'copy-badge-damaged';
                                    } elseif ($status === 'hilang') {
                                        $kelasStatus = 'copy-badge-lost';
                                    }

                                    $tanggalTambah = !empty($item['created_at'])
                                        ? date('d-m-Y', strtotime((string) $item['created_at']))
                                        : '-';
                                    ?>

                                    <tr>
                                        <td><?= $index + 1 ?></td>
                                        <td class="copy-number"><?= h($item['nomor_induk_buku']) ?></td>
                                        <td><?= h(ucwords((string) $item['kondisi_fisik'])) ?></td>
                                        <td>
                                            <span class="copy-badge <?= h($kelasStatus) ?>">
                                                <?= h(ucwords($status)) ?>
                                            </span>
                                        </td>
                                        <td><?= h($tanggalTambah) ?></td>
                                        <td>
                                            <div class="copy-row-actions">
                                                <?php if ($status !== 'dipinjam'): ?>
                                                    <a
                                                        class="copy-action-edit"
                                                        href="eksemplar.php?id=<?= (int) $idBuku ?>&edit=<?= (int) $item['id_eksemplar'] ?>"
                                                    >
                                                        Edit
                                                    </a>

                                                    <button
                                                        type="button"
                                                        class="copy-action-delete"
                                                        data-delete-copy
                                                        data-copy-id="<?= (int) $item['id_eksemplar'] ?>"
                                                        data-copy-number="<?= h($item['nomor_induk_buku']) ?>"
                                                    >
                                                        Hapus
                                                    </button>
                                                <?php else: ?>
                                                    <span class="copy-action-disabled" title="Buku sedang dipinjam">
                                                        Sedang dipinjam
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="copy-footnote">
                    Nomor induk mengikuti data inventaris asli dan tidak dibuat otomatis.
                    Status <strong>Dipinjam</strong> dikelola melalui transaksi peminjaman dan
                    pengembalian. Eksemplar yang sudah tercatat pada riwayat transaksi tidak
                    dapat dihapus agar riwayat tetap terjaga.
                </div>
            </section>

        </main>
    </div>
</div>

<!-- POPUP TAMBAH EKSEMPLAR -->
<dialog class="copy-modal" id="addCopyModal" aria-labelledby="addCopyModalTitle">
    <div class="copy-modal-shell">
        <div class="copy-modal-header">
            <div>
                <span class="copy-modal-eyebrow">PENGELOLAAN INVENTARIS</span>
                <h2 id="addCopyModalTitle">Tambah Eksemplar</h2>
                <p>Masukkan nomor induk sesuai nomor inventaris buku fisik.</p>
            </div>

            <button
                type="button"
                class="copy-modal-close"
                data-close-copy-modal
                aria-label="Tutup popup"
            >&times;</button>
        </div>

        <form method="post" action="eksemplar.php?id=<?= (int) $idBuku ?>" class="copy-modal-form">
            <input type="hidden" name="id_buku" value="<?= (int) $idBuku ?>">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_eksemplar']) ?>">
            <input type="hidden" name="aksi" value="tambah">

            <div class="copy-modal-body">
                <div class="copy-modal-form-grid">
                    <div class="copy-field">
                        <label for="nomor_induk_buku">Nomor Induk Buku <span>*</span></label>
                        <input
                            type="text"
                            id="nomor_induk_buku"
                            name="nomor_induk_buku"
                            maxlength="60"
                            value="<?= h($nomorIndukInput) ?>"
                            placeholder="Contoh: 21.632"
                            autocomplete="off"
                            required
                        >
                        <small>Masukkan nomor asli dari label buku atau buku inventaris.</small>
                    </div>

                    <div class="copy-field">
                        <label for="kondisi_fisik">Kondisi Fisik <span>*</span></label>
                        <select id="kondisi_fisik" name="kondisi_fisik" required>
                            <option value="baik" <?= $kondisiInput === 'baik' ? 'selected' : '' ?>>Baik</option>
                            <option value="rusak ringan" <?= $kondisiInput === 'rusak ringan' ? 'selected' : '' ?>>Rusak Ringan</option>
                            <option value="rusak berat" <?= $kondisiInput === 'rusak berat' ? 'selected' : '' ?>>Rusak Berat</option>
                        </select>
                    </div>
                </div>

                <div class="copy-note">
                    Kondisi <strong>Baik</strong> otomatis berstatus <strong>Tersedia</strong>.
                    Kondisi <strong>Rusak Ringan</strong> atau <strong>Rusak Berat</strong>
                    otomatis berstatus <strong>Rusak</strong>.
                </div>
            </div>

            <div class="copy-modal-footer">
                <button type="submit" class="copy-btn copy-btn-primary">Simpan Eksemplar</button>
                <button type="button" class="copy-btn copy-btn-light" data-close-copy-modal>Batal</button>
            </div>
        </form>
    </div>
</dialog>

<!-- POPUP EDIT EKSEMPLAR -->
<?php if ($dataEdit): ?>
    <dialog class="copy-modal" id="editCopyModal" aria-labelledby="editCopyModalTitle">
        <div class="copy-modal-shell">
            <div class="copy-modal-header">
                <div>
                    <span class="copy-modal-eyebrow">PENGELOLAAN INVENTARIS</span>
                    <h2 id="editCopyModalTitle">Edit Eksemplar</h2>
                    <p>Perbarui nomor induk, kondisi fisik, atau status eksemplar.</p>
                </div>

                <button
                    type="button"
                    class="copy-modal-close"
                    data-close-copy-modal
                    aria-label="Tutup popup"
                >&times;</button>
            </div>

            <?php if (($dataEdit['status_ketersediaan'] ?? '') === 'dipinjam'): ?>
                <div class="copy-modal-body">
                    <div class="copy-note copy-note-warning">
                        Eksemplar ini sedang dipinjam. Perubahan nomor induk dan kondisi hanya
                        dapat dilakukan setelah buku dikembalikan.
                    </div>
                </div>
                <div class="copy-modal-footer">
                    <button type="button" class="copy-btn copy-btn-light" data-close-copy-modal>Tutup</button>
                </div>
            <?php else: ?>
                <form
                    method="post"
                    action="eksemplar.php?id=<?= (int) $idBuku ?>&edit=<?= (int) $dataEdit['id_eksemplar'] ?>"
                    class="copy-modal-form"
                >
                    <input type="hidden" name="id_buku" value="<?= (int) $idBuku ?>">
                    <input type="hidden" name="id_eksemplar" value="<?= (int) $dataEdit['id_eksemplar'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_eksemplar']) ?>">
                    <input type="hidden" name="aksi" value="edit">

                    <div class="copy-modal-body">
                        <div class="copy-modal-form-grid">
                            <div class="copy-field">
                                <label for="edit_nomor_induk">Nomor Induk Buku <span>*</span></label>
                                <input
                                    type="text"
                                    id="edit_nomor_induk"
                                    name="nomor_induk_buku"
                                    maxlength="60"
                                    value="<?= h($dataEdit['nomor_induk_buku'] ?? '') ?>"
                                    required
                                >
                            </div>

                            <div class="copy-field">
                                <label for="edit_kondisi">Kondisi Fisik <span>*</span></label>
                                <select id="edit_kondisi" name="kondisi_fisik" required>
                                    <option value="baik" <?= ($dataEdit['kondisi_fisik'] ?? '') === 'baik' ? 'selected' : '' ?>>Baik</option>
                                    <option value="rusak ringan" <?= ($dataEdit['kondisi_fisik'] ?? '') === 'rusak ringan' ? 'selected' : '' ?>>Rusak Ringan</option>
                                    <option value="rusak berat" <?= ($dataEdit['kondisi_fisik'] ?? '') === 'rusak berat' ? 'selected' : '' ?>>Rusak Berat</option>
                                </select>
                            </div>

                            <div class="copy-field copy-field-full">
                                <label for="edit_status">Status Ketersediaan <span>*</span></label>
                                <select id="edit_status" name="status_ketersediaan" required>
                                    <option value="tersedia" <?= ($dataEdit['status_ketersediaan'] ?? '') === 'tersedia' ? 'selected' : '' ?>>Tersedia</option>
                                    <option value="rusak" <?= ($dataEdit['status_ketersediaan'] ?? '') === 'rusak' ? 'selected' : '' ?>>Rusak</option>
                                    <option value="hilang" <?= ($dataEdit['status_ketersediaan'] ?? '') === 'hilang' ? 'selected' : '' ?>>Hilang</option>
                                </select>
                                <small>Status Dipinjam dikelola otomatis melalui transaksi peminjaman dan pengembalian.</small>
                            </div>
                        </div>

                        <div class="copy-note">
                            Jika kondisi fisik bukan <strong>Baik</strong>, status tidak dapat
                            diubah menjadi <strong>Tersedia</strong>.
                        </div>
                    </div>

                    <div class="copy-modal-footer">
                        <button type="submit" class="copy-btn copy-btn-primary">Simpan Perubahan</button>
                        <button type="button" class="copy-btn copy-btn-light" data-close-copy-modal>Batal</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </dialog>
<?php endif; ?>

<!-- POPUP KONFIRMASI HAPUS -->
<dialog class="copy-modal copy-modal-small" id="deleteCopyModal" aria-labelledby="deleteCopyModalTitle">
    <div class="copy-modal-shell">
        <div class="copy-modal-header">
            <div>
                <span class="copy-modal-eyebrow">KONFIRMASI</span>
                <h2 id="deleteCopyModalTitle">Hapus Eksemplar?</h2>
                <p>Pastikan eksemplar yang dipilih memang akan dihapus.</p>
            </div>

            <button
                type="button"
                class="copy-modal-close"
                data-close-copy-modal
                aria-label="Tutup popup"
            >&times;</button>
        </div>

        <form method="post" action="eksemplar.php?id=<?= (int) $idBuku ?>">
            <input type="hidden" name="id_buku" value="<?= (int) $idBuku ?>">
            <input type="hidden" name="id_eksemplar" id="deleteCopyId" value="">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_eksemplar']) ?>">
            <input type="hidden" name="aksi" value="hapus">

            <div class="copy-modal-body">
                <p class="copy-delete-message">
                    Anda akan menghapus eksemplar dengan nomor induk:
                    <strong id="deleteCopyNumber">-</strong>
                </p>
                <div class="copy-note copy-note-warning">
                    Eksemplar yang sudah tercatat pada riwayat transaksi tidak dapat dihapus.
                    Riwayat transaksi akan tetap dilindungi oleh sistem.
                </div>
            </div>

            <div class="copy-modal-footer">
                <button type="submit" class="copy-btn copy-btn-danger">Ya, Hapus</button>
                <button type="button" class="copy-btn copy-btn-light" data-close-copy-modal>Batal</button>
            </div>
        </form>
    </div>
</dialog>

<script>
(function () {
    const sidebar = document.getElementById('adminSidebar');
    const toggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');

    if (!sidebar || !toggle || !overlay) return;

    function bukaSidebar() {
        sidebar.classList.add('is-open');
        overlay.classList.add('is-visible');
        toggle.setAttribute('aria-expanded', 'true');
    }

    function tutupSidebar() {
        sidebar.classList.remove('is-open');
        overlay.classList.remove('is-visible');
        toggle.setAttribute('aria-expanded', 'false');
    }

    toggle.addEventListener('click', function () {
        sidebar.classList.contains('is-open') ? tutupSidebar() : bukaSidebar();
    });

    overlay.addEventListener('click', tutupSidebar);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') tutupSidebar();
    });

    sidebar.querySelectorAll('a.sidebar-link').forEach(function (link) {
        link.addEventListener('click', tutupSidebar);
    });
})();

(function () {
    const addModal = document.getElementById('addCopyModal');
    const editModal = document.getElementById('editCopyModal');
    const deleteModal = document.getElementById('deleteCopyModal');
    const openAddButton = document.getElementById('openAddCopyModal');

    function bukaModal(modal) {
        if (modal && typeof modal.showModal === 'function' && !modal.open) {
            modal.showModal();
        }
    }

    document.querySelectorAll('[data-close-copy-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            const modal = button.closest('dialog');
            if (modal && modal.open) modal.close();
        });
    });

    document.querySelectorAll('dialog.copy-modal').forEach(function (modal) {
        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                modal.close();
            }
        });
    });

    if (openAddButton) {
        openAddButton.addEventListener('click', function () {
            bukaModal(addModal);
        });
    }

    // Buka kembali popup secara otomatis jika validasi tambah atau edit gagal.
    const bukaTambahOtomatis = <?= $bukaModalTambahOtomatis ? 'true' : 'false' ?>;
    const bukaEditOtomatis = <?= $bukaModalEditOtomatis ? 'true' : 'false' ?>;

    if (bukaTambahOtomatis) bukaModal(addModal);
    if (bukaEditOtomatis) bukaModal(editModal);

    // Popup konfirmasi hapus menggunakan satu dialog untuk seluruh baris tabel.
    const deleteIdInput = document.getElementById('deleteCopyId');
    const deleteNumberText = document.getElementById('deleteCopyNumber');

    document.querySelectorAll('[data-delete-copy]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (deleteIdInput) {
                deleteIdInput.value = button.getAttribute('data-copy-id') || '';
            }

            if (deleteNumberText) {
                deleteNumberText.textContent = button.getAttribute('data-copy-number') || '-';
            }

            bukaModal(deleteModal);
        });
    });
})();
</script>

</body>
</html>
