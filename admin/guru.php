<?php
// Halaman pengelolaan data guru Perpustakaan SMPN 1 Trangkil.

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/koneksi.php';

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirectGuru(): void
{
    header('Location: guru.php');
    exit;
}

if (empty($_SESSION['csrf_guru'])) {
    $_SESSION['csrf_guru'] = bin2hex(random_bytes(32));
}

$error = '';
$flash = (string) ($_SESSION['flash_guru'] ?? '');
unset($_SESSION['flash_guru']);

$namaInput = '';
$idEdit = 0;
$sedangEdit = false;
$q = trim((string) ($_GET['q'] ?? ''));
$modeTambahGuru = (string) ($_GET['aksi'] ?? '') === 'tambah';
$halaman = max(1, (int) ($_GET['page'] ?? 1));
$perHalaman = 10;
$offset = 0;
$totalData = 0;
$totalHalaman = 1;
$totalGuru = 0;
$guruDenganTransaksi = 0;
$guruList = [];
$relasiPeminjamanTersedia = false;
$dbError = '';

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Koneksi PDO tidak tersedia. Periksa config/koneksi.php.');
    }

    // Pastikan struktur tabel guru sesuai dengan migrasi yang digunakan.
    $kolomGuru = $pdo->query('SHOW COLUMNS FROM `guru`')->fetchAll(PDO::FETCH_COLUMN, 0);
    if (!$kolomGuru || !in_array('id_guru', $kolomGuru, true) || !in_array('nama_guru', $kolomGuru, true)) {
        throw new RuntimeException('Tabel guru belum tersedia atau belum memiliki kolom id_guru dan nama_guru. Jalankan migrasi data guru terlebih dahulu.');
    }

    $kolomPeminjaman = $pdo->query('SHOW COLUMNS FROM `peminjaman`')->fetchAll(PDO::FETCH_COLUMN, 0);
    $relasiPeminjamanTersedia = in_array('id_guru', $kolomPeminjaman, true);

    // Proses tambah, edit, dan hapus menggunakan POST serta token CSRF.
    // Kesalahan validasi ditampilkan tanpa menghentikan pemuatan daftar guru.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $token = $_POST['csrf_token'] ?? '';
            if (!is_string($token) || !hash_equals($_SESSION['csrf_guru'], $token)) {
                throw new InvalidArgumentException('Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.');
            }

            $aksi = (string) ($_POST['aksi'] ?? '');

            if ($aksi === 'simpan') {
                $namaInput = trim((string) ($_POST['nama_guru'] ?? ''));
                $idRaw = trim((string) ($_POST['id_guru'] ?? ''));
                $idGuru = ($idRaw !== '' && ctype_digit($idRaw)) ? (int) $idRaw : 0;
                $idEdit = $idGuru;
                $sedangEdit = $idGuru > 0;

                if ($namaInput === '') {
                    throw new InvalidArgumentException('Nama guru wajib diisi.');
                }

                $panjangNama = function_exists('mb_strlen') ? mb_strlen($namaInput, 'UTF-8') : strlen($namaInput);
                if ($panjangNama > 150) {
                    throw new InvalidArgumentException('Nama guru maksimal 150 karakter.');
                }

                if ($idGuru > 0) {
                    $cek = $pdo->prepare('SELECT id_guru FROM `guru` WHERE id_guru = ? LIMIT 1');
                    $cek->execute([$idGuru]);
                    if (!$cek->fetchColumn()) {
                        throw new InvalidArgumentException('Data guru yang akan diedit tidak ditemukan.');
                    }

                    $stmt = $pdo->prepare('UPDATE `guru` SET nama_guru = ? WHERE id_guru = ?');
                    $stmt->execute([$namaInput, $idGuru]);
                    $_SESSION['flash_guru'] = 'Data guru berhasil diperbarui.';
                } else {
                    $stmt = $pdo->prepare('INSERT INTO `guru` (nama_guru) VALUES (?)');
                    $stmt->execute([$namaInput]);
                    $_SESSION['flash_guru'] = 'Data guru berhasil ditambahkan.';
                }

                redirectGuru();
            }

            if ($aksi === 'hapus') {
                $idRaw = trim((string) ($_POST['id_guru'] ?? ''));
                if ($idRaw === '' || !ctype_digit($idRaw) || (int) $idRaw < 1) {
                    throw new InvalidArgumentException('ID guru tidak valid.');
                }
                $idGuru = (int) $idRaw;

                // Guru yang sudah memiliki riwayat peminjaman tidak boleh dihapus.
                if ($relasiPeminjamanTersedia) {
                    $cekRiwayat = $pdo->prepare('SELECT COUNT(*) FROM `peminjaman` WHERE id_guru = ?');
                    $cekRiwayat->execute([$idGuru]);
                    if ((int) $cekRiwayat->fetchColumn() > 0) {
                        throw new InvalidArgumentException('Data guru tidak dapat dihapus karena sudah memiliki riwayat peminjaman. Pertahankan data tersebut agar riwayat transaksi tetap utuh.');
                    }
                }

                $hapus = $pdo->prepare('DELETE FROM `guru` WHERE id_guru = ?');
                $hapus->execute([$idGuru]);
                if ($hapus->rowCount() < 1) {
                    throw new InvalidArgumentException('Data guru tidak ditemukan atau sudah dihapus.');
                }

                $_SESSION['flash_guru'] = 'Data guru berhasil dihapus.';
                redirectGuru();
            }

            throw new InvalidArgumentException('Aksi tidak dikenali.');
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (PDOException $e) {
            error_log('Kesalahan CRUD guru: ' . $e->getMessage());
            $error = $e->getCode() === '23000'
                ? 'Nama guru tersebut sudah terdaftar atau data masih digunakan pada transaksi peminjaman.'
                : 'Data guru gagal diproses. Periksa database dan coba kembali.';
        }
    }

    // Ambil data untuk mode edit.
    $idEditGet = $modeTambahGuru ? false : filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $idEditGet && $idEditGet > 0) {
        $idEdit = $idEditGet;
        $stmtEdit = $pdo->prepare('SELECT id_guru, nama_guru FROM `guru` WHERE id_guru = ? LIMIT 1');
        $stmtEdit->execute([$idEdit]);
        $dataEdit = $stmtEdit->fetch(PDO::FETCH_ASSOC);
        if (!$dataEdit) {
            $_SESSION['flash_guru'] = 'Data guru yang dipilih tidak ditemukan.';
            redirectGuru();
        }
        $namaInput = (string) $dataEdit['nama_guru'];
        $sedangEdit = true;
    }

    // Ringkasan data guru.
    $totalGuru = (int) $pdo->query('SELECT COUNT(*) FROM `guru`')->fetchColumn();
    if ($relasiPeminjamanTersedia) {
        $guruDenganTransaksi = (int) $pdo->query(
            'SELECT COUNT(DISTINCT id_guru) FROM `peminjaman` WHERE id_guru IS NOT NULL'
        )->fetchColumn();
    }

    // Pencarian nama atau ID guru.
    $where = '';
    $params = [];
    if ($q !== '') {
        $where = ' WHERE (g.nama_guru LIKE ? OR CAST(g.id_guru AS CHAR) LIKE ?)';
        $params = ['%' . $q . '%', '%' . $q . '%'];
    }

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM `guru` g' . $where);
    $countStmt->execute($params);
    $totalData = (int) $countStmt->fetchColumn();
    $totalHalaman = max(1, (int) ceil($totalData / $perHalaman));
    $halaman = min($halaman, $totalHalaman);
    $offset = ($halaman - 1) * $perHalaman;

    if ($relasiPeminjamanTersedia) {
        $sqlList = 'SELECT g.id_guru, g.nama_guru, COUNT(p.id_peminjaman) AS total_peminjaman
                    FROM `guru` g
                    LEFT JOIN `peminjaman` p ON p.id_guru = g.id_guru'
                    . $where . '
                    GROUP BY g.id_guru, g.nama_guru
                    ORDER BY g.nama_guru ASC
                    LIMIT ? OFFSET ?';
    } else {
        $sqlList = 'SELECT g.id_guru, g.nama_guru, 0 AS total_peminjaman
                    FROM `guru` g' . $where . '
                    ORDER BY g.nama_guru ASC
                    LIMIT ? OFFSET ?';
    }

    $listStmt = $pdo->prepare($sqlList);
    foreach ($params as $i => $param) {
        $listStmt->bindValue($i + 1, $param, PDO::PARAM_STR);
    }
    $listStmt->bindValue(count($params) + 1, $perHalaman, PDO::PARAM_INT);
    $listStmt->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $guruList = $listStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
} catch (PDOException $e) {
    error_log('Kesalahan halaman guru: ' . $e->getMessage());
    if ($e->getCode() === '23000') {
        $error = 'Nama guru tersebut sudah terdaftar atau data masih digunakan pada transaksi peminjaman.';
    } else {
        $dbError = 'Data guru belum dapat diproses. Periksa struktur database dan pastikan migrasi guru sudah dijalankan.';
    }
} catch (Throwable $e) {
    error_log('Kesalahan halaman guru: ' . $e->getMessage());
    $dbError = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Halaman Data Guru tidak dapat mengambil data. Periksa koneksi dan struktur database.';
}

$jumlahTampil = $totalData > 0 ? min($perHalaman, $totalData - $offset) : 0;
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Data Guru | Perpustakaan SMPN 1 Trangkil</title>

    <!-- Layout bersama agar konsisten dengan Data Buku, Rak, dan Siswa -->
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">

    <!-- CSS khusus halaman Data Guru -->
    <link rel="stylesheet" href="../assets/css/guru.css?v=20261201-2">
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
                    <h1>Data Guru</h1>
                    <p>Pengelolaan data guru untuk transaksi peminjaman perpustakaan</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">Kembali ke Dashboard</a>
        </header>

        <main class="container admin-content teachers-page">

            <section class="teachers-heading">
                <div>
                    <h1>Data Guru</h1>
                    <p>
                        Kelola daftar guru yang dapat melakukan peminjaman buku
                        di Perpustakaan SMPN 1 Trangkil.
                    </p>
                </div>

                <?php if ($dbError === ''): ?>
                    <a
                        class="teachers-btn teachers-btn-primary teachers-add-button"
                        id="openAddTeacherModal"
                        href="guru.php?aksi=tambah<?= $q !== '' ? '&amp;q=' . rawurlencode($q) : '' ?>&amp;page=<?= (int) $halaman ?>"
                    >
                        <span aria-hidden="true">＋</span> Tambah Guru
                    </a>
                <?php endif; ?>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="teachers-alert teachers-alert-success" role="status" aria-live="polite">
                    <?= h($flash) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="teachers-alert teachers-alert-danger" role="alert" aria-live="assertive">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($dbError !== ''): ?>
                <div class="teachers-alert teachers-alert-danger" role="alert">
                    <strong>Data guru belum dapat ditampilkan.</strong>
                    <p><?= h($dbError) ?></p>
                </div>
            <?php else: ?>

                <section class="teachers-summary" aria-label="Ringkasan data guru">
                    <article class="teachers-summary-card">
                        <div class="teachers-summary-label">Total Guru</div>
                        <div class="teachers-summary-value"><?= number_format($totalGuru, 0, ',', '.') ?></div>
                        <div class="teachers-summary-note">Jumlah guru yang tercatat dalam database</div>
                    </article>

                    <article class="teachers-summary-card">
                        <div class="teachers-summary-label">Guru dengan Riwayat Peminjaman</div>
                        <div class="teachers-summary-value"><?= number_format($guruDenganTransaksi, 0, ',', '.') ?></div>
                        <div class="teachers-summary-note">Guru yang pernah tercatat melakukan peminjaman</div>
                    </article>
                </section>

                <section class="teachers-panel teachers-list-panel">
                    <div class="teachers-toolbar">
                        <div class="teachers-toolbar-title">
                            <h2>Daftar Guru</h2>
                            <p class="teachers-description teachers-description-compact">
                                Menampilkan <?= number_format($jumlahTampil, 0, ',', '.') ?>
                                dari <?= number_format($totalData, 0, ',', '.') ?> data guru
                                <?= $q !== '' ? 'untuk pencarian "' . h($q) . '"' : '' ?>.
                            </p>
                        </div>

                        <form method="get" action="guru.php" class="teachers-search" role="search">
                            <input
                                type="search"
                                name="q"
                                value="<?= h($q) ?>"
                                placeholder="Cari nama atau ID guru..."
                                aria-label="Cari data guru"
                            >
                            <button type="submit" class="teachers-btn teachers-btn-primary">Cari</button>
                            <?php if ($q !== ''): ?>
                                <a href="guru.php" class="teachers-btn teachers-btn-secondary">Reset</a>
                            <?php endif; ?>
                        </form>
                    </div>

                    <div class="teachers-table-wrap">
                        <table class="teachers-table">
                            <thead>
                                <tr>
                                    <th class="teachers-number-col">No.</th>
                                    <th class="teachers-id-col">ID</th>
                                    <th>Nama Guru</th>
                                    <th>Jumlah Peminjaman</th>
                                    <th class="teachers-action-heading">Aksi</th>
                                </tr>
                            </thead>

                            <tbody>
                            <?php if (!$guruList): ?>
                                <tr>
                                    <td colspan="5" class="teachers-empty">
                                        <strong><?= $q !== '' ? 'Data guru tidak ditemukan.' : 'Belum ada data guru.' ?></strong>
                                        <span>
                                            <?= $q !== ''
                                                ? 'Coba gunakan kata kunci pencarian yang berbeda.'
                                                : 'Gunakan tombol Tambah Guru untuk memasukkan data.' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($guruList as $index => $guru): ?>
                                    <?php
                                    $idBaris = (int) $guru['id_guru'];
                                    $namaBaris = (string) $guru['nama_guru'];
                                    $pernahMeminjam = (int) ($guru['total_peminjaman'] ?? 0) > 0;
                                    $editUrl = 'guru.php?edit=' . $idBaris
                                        . ($q !== '' ? '&q=' . rawurlencode($q) : '')
                                        . '&page=' . $halaman;
                                    ?>
                                    <tr>
                                        <td><?= $offset + $index + 1 ?></td>
                                        <td class="teachers-id"><?= $idBaris ?></td>
                                        <td><span class="teachers-name"><?= h($namaBaris) ?></span></td>
                                        <td>
                                            <span class="teachers-count">
                                                <?= number_format((int) ($guru['total_peminjaman'] ?? 0), 0, ',', '.') ?>
                                                transaksi
                                            </span>
                                        </td>
                                        <td>
                                            <div class="teachers-actions">
                                                <a class="teachers-btn teachers-btn-edit" href="<?= h($editUrl) ?>">
                                                    Edit
                                                </a>

                                                <?php if ($pernahMeminjam): ?>
                                                    <button
                                                        type="button"
                                                        class="teachers-btn teachers-btn-delete"
                                                        disabled
                                                        title="Guru memiliki riwayat peminjaman"
                                                    >Dipakai</button>
                                                <?php else: ?>
                                                    <button
                                                        type="button"
                                                        class="teachers-btn teachers-btn-delete"
                                                        data-delete-teacher
                                                        data-teacher-id="<?= $idBaris ?>"
                                                        data-teacher-name="<?= h($namaBaris) ?>"
                                                    >Hapus</button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="teachers-pagination">
                        <span>Halaman <?= $halaman ?> dari <?= $totalHalaman ?></span>

                        <div class="teachers-pagination-links">
                            <a
                                class="teachers-page-link <?= $halaman <= 1 ? 'disabled' : '' ?>"
                                href="guru.php?page=<?= max(1, $halaman - 1) ?><?= $q !== '' ? '&q=' . rawurlencode($q) : '' ?>"
                                <?= $halaman <= 1 ? 'aria-disabled="true"' : '' ?>
                            >Sebelumnya</a>

                            <a
                                class="teachers-page-link <?= $halaman >= $totalHalaman ? 'disabled' : '' ?>"
                                href="guru.php?page=<?= min($totalHalaman, $halaman + 1) ?><?= $q !== '' ? '&q=' . rawurlencode($q) : '' ?>"
                                <?= $halaman >= $totalHalaman ? 'aria-disabled="true"' : '' ?>
                            >Berikutnya</a>
                        </div>
                    </div>

                    <div class="teachers-hint">
                        <strong>Catatan pengelolaan:</strong>
                        data guru yang sudah memiliki riwayat peminjaman tidak dapat dihapus
                        agar keterkaitan dan riwayat transaksi tetap terjaga. Nama guru masih
                        dapat diperbarui melalui tombol Edit.
                    </div>
                </section>

                <!-- POPUP TAMBAH DAN EDIT GURU -->
                <dialog class="teachers-modal" id="teacherModal" aria-labelledby="teacherModalTitle">
                    <div class="teachers-modal-shell">
                        <div class="teachers-modal-header">
                            <div>
                                <span class="teachers-modal-eyebrow">PENGELOLAAN DATA GURU</span>
                                <h2 id="teacherModalTitle"><?= $sedangEdit ? 'Edit Data Guru' : 'Tambah Guru' ?></h2>
                                <p>
                                    <?= $sedangEdit
                                        ? 'Perbarui nama guru sesuai data sekolah.'
                                        : 'Masukkan nama lengkap guru beserta gelar jika ada.' ?>
                                </p>
                            </div>

                            <button
                                type="button"
                                class="teachers-modal-close"
                                data-close-teacher-modal
                                aria-label="Tutup popup"
                            >&times;</button>
                        </div>

                        <form method="post" action="guru.php" autocomplete="off">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_guru']) ?>">
                            <input type="hidden" name="aksi" value="simpan">
                            <input type="hidden" name="id_guru" value="<?= $sedangEdit ? (int) $idEdit : '' ?>">

                            <div class="teachers-modal-body">
                                <div class="teachers-field">
                                    <label for="nama_guru">
                                        Nama Guru <span class="teachers-required">*</span>
                                    </label>
                                    <input
                                        type="text"
                                        id="nama_guru"
                                        name="nama_guru"
                                        value="<?= h($namaInput) ?>"
                                        maxlength="150"
                                        required
                                        placeholder="Contoh: Nama Guru, S.Pd."
                                        autocomplete="off"
                                    >
                                    <small class="teachers-field-help">
                                        Masukkan nama lengkap guru sesuai data sekolah. Maksimal 150 karakter.
                                    </small>
                                </div>
                            </div>

                            <div class="teachers-modal-footer">
                                <button type="submit" class="teachers-btn teachers-btn-primary">
                                    <?= $sedangEdit ? 'Simpan Perubahan' : 'Simpan Guru' ?>
                                </button>
                                <button type="button" class="teachers-btn teachers-btn-secondary" data-close-teacher-modal>
                                    Batal
                                </button>
                            </div>
                        </form>
                    </div>
                </dialog>

                <!-- POPUP KONFIRMASI HAPUS -->
                <dialog class="teachers-modal teachers-modal-small" id="deleteTeacherModal" aria-labelledby="deleteTeacherModalTitle">
                    <div class="teachers-modal-shell">
                        <div class="teachers-modal-header">
                            <div>
                                <span class="teachers-modal-eyebrow">KONFIRMASI</span>
                                <h2 id="deleteTeacherModalTitle">Hapus Data Guru?</h2>
                                <p>Pastikan data guru yang dipilih sudah benar.</p>
                            </div>

                            <button
                                type="button"
                                class="teachers-modal-close"
                                data-close-teacher-modal
                                aria-label="Tutup popup"
                            >&times;</button>
                        </div>

                        <form method="post" action="guru.php">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_guru']) ?>">
                            <input type="hidden" name="aksi" value="hapus">
                            <input type="hidden" name="id_guru" id="deleteTeacherId" value="">

                            <div class="teachers-modal-body">
                                <p class="teachers-delete-message">
                                    Anda akan menghapus data guru:
                                    <strong id="deleteTeacherName">-</strong>
                                </p>

                                <div class="teachers-form-note">
                                    Penghapusan hanya dapat dilakukan jika guru belum memiliki
                                    riwayat peminjaman. Riwayat transaksi yang sudah ada tetap dilindungi.
                                </div>
                            </div>

                            <div class="teachers-modal-footer">
                                <button type="submit" class="teachers-btn teachers-btn-danger-solid">
                                    Ya, Hapus
                                </button>
                                <button type="button" class="teachers-btn teachers-btn-secondary" data-close-teacher-modal>
                                    Batal
                                </button>
                            </div>
                        </form>
                    </div>
                </dialog>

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

(function () {
    const teacherModal = document.getElementById('teacherModal');
    const deleteModal = document.getElementById('deleteTeacherModal');
    const deleteIdInput = document.getElementById('deleteTeacherId');
    const deleteNameText = document.getElementById('deleteTeacherName');

    function openDialog(dialog) {
        if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
            dialog.showModal();
        }
    }

    document.querySelectorAll('[data-close-teacher-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            const dialog = button.closest('dialog');
            if (dialog && dialog.open) dialog.close();
        });
    });

    document.querySelectorAll('dialog.teachers-modal').forEach(function (dialog) {
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });
    });

    document.querySelectorAll('[data-delete-teacher]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (deleteIdInput) {
                deleteIdInput.value = button.getAttribute('data-teacher-id') || '';
            }

            if (deleteNameText) {
                deleteNameText.textContent = button.getAttribute('data-teacher-name') || '-';
            }

            openDialog(deleteModal);
        });
    });

    const bukaPopupOtomatis = <?= ($modeTambahGuru || $sedangEdit || (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && (string) ($_POST['aksi'] ?? '') === 'simpan'
        && $error !== ''
    )) ? 'true' : 'false' ?>;

    if (bukaPopupOtomatis) {
        openDialog(teacherModal);
    }
})();
</script>

</body>
</html>
