<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../config/koneksi.php';

// Hanya admin yang sudah login yang dapat mengakses halaman ini.
if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

function h($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function kembaliKeKategori(string $q = ''): never
{
    $url = 'kategori.php';

    if ($q !== '') {
        $url .= '?q=' . rawurlencode($q);
    }

    header('Location: ' . $url);
    exit;
}

// Token CSRF untuk formulir tambah, edit, dan hapus.
if (empty($_SESSION['csrf_kategori'])) {
    $_SESSION['csrf_kategori'] = bin2hex(random_bytes(32));
}

$error = '';
$q = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));

// Memproses formulir.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (
        empty($_SESSION['csrf_kategori'])
        || !is_string($token)
        || !hash_equals($_SESSION['csrf_kategori'], $token)
    ) {
        $error = 'Sesi keamanan tidak valid. Muat ulang halaman lalu coba kembali.';
    } else {
        $aksi = (string) ($_POST['aksi'] ?? '');

        try {
            if ($aksi === 'simpan') {
                $idRaw = trim((string) ($_POST['id_kategori'] ?? ''));
                $id = null;

                if ($idRaw !== '') {
                    $idValid = filter_var($idRaw, FILTER_VALIDATE_INT);

                    if ($idValid === false || $idValid < 1) {
                        throw new InvalidArgumentException(
                            'ID kategori tidak valid.'
                        );
                    }

                    $id = $idValid;
                }

                $nama = trim((string) ($_POST['nama_kategori'] ?? ''));
                $deskripsi = trim((string) ($_POST['deskripsi'] ?? ''));

                if ($nama === '') {
                    throw new InvalidArgumentException(
                        'Nama kategori wajib diisi.'
                    );
                }

                if (mb_strlen($nama, 'UTF-8') > 80) {
                    throw new InvalidArgumentException(
                        'Nama kategori maksimal 80 karakter.'
                    );
                }

                if (mb_strlen($deskripsi, 'UTF-8') > 1000) {
                    throw new InvalidArgumentException(
                        'Deskripsi maksimal 1.000 karakter.'
                    );
                }

                if ($id !== null) {
                    $cek = $pdo->prepare(
                        'SELECT id_kategori FROM kategori WHERE id_kategori = ?'
                    );
                    $cek->execute([$id]);

                    if (!$cek->fetchColumn()) {
                        throw new InvalidArgumentException(
                            'Kategori yang akan diedit tidak ditemukan.'
                        );
                    }

                    $stmt = $pdo->prepare(
                        'UPDATE kategori
                         SET nama_kategori = ?, deskripsi = ?
                         WHERE id_kategori = ?'
                    );

                    $stmt->execute([
                        $nama,
                        $deskripsi !== '' ? $deskripsi : null,
                        $id
                    ]);

                    $_SESSION['flash_kategori'] =
                        'Kategori berhasil diperbarui.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO kategori (nama_kategori, deskripsi)
                         VALUES (?, ?)'
                    );

                    $stmt->execute([
                        $nama,
                        $deskripsi !== '' ? $deskripsi : null
                    ]);

                    $_SESSION['flash_kategori'] =
                        'Kategori berhasil ditambahkan.';
                }

                kembaliKeKategori($q);
            }

            if ($aksi === 'hapus') {
                $idRaw = trim((string) ($_POST['id_kategori'] ?? ''));
                $id = filter_var($idRaw, FILTER_VALIDATE_INT);

                if ($id === false || $id < 1) {
                    throw new InvalidArgumentException(
                        'ID kategori tidak valid.'
                    );
                }

                // Jangan menghapus kategori yang masih dipakai oleh data buku.
                $cekBuku = $pdo->prepare(
                    'SELECT COUNT(*) FROM buku WHERE id_kategori = ?'
                );
                $cekBuku->execute([$id]);
                $jumlahBukuTerkait = (int) $cekBuku->fetchColumn();

                if ($jumlahBukuTerkait > 0) {
                    throw new InvalidArgumentException(
                        'Kategori tidak dapat dihapus karena masih digunakan oleh '
                        . $jumlahBukuTerkait
                        . ' buku. Ubah kategori buku tersebut terlebih dahulu.'
                    );
                }

                $stmt = $pdo->prepare(
                    'DELETE FROM kategori WHERE id_kategori = ?'
                );
                $stmt->execute([$id]);

                $_SESSION['flash_kategori'] =
                    'Kategori berhasil dihapus.';

                kembaliKeKategori($q);
            }

            throw new InvalidArgumentException(
                'Aksi yang diminta tidak dikenali.'
            );

        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();

        } catch (PDOException $e) {
            error_log($e->getMessage());

            if ($e->getCode() === '23000') {
                $error = 'Nama kategori mungkin sudah digunakan atau data masih terhubung dengan data lain.';
            } else {
                $error = 'Data kategori gagal diproses. Periksa konfigurasi database.';
            }
        }
    }
}

// Mengambil data kategori untuk formulir edit.
$dataEdit = null;
$idEditRaw = trim((string) ($_GET['edit'] ?? ''));

if ($idEditRaw !== '') {
    $idEdit = filter_var($idEditRaw, FILTER_VALIDATE_INT);

    if ($idEdit === false || $idEdit < 1) {
        $error = 'ID kategori untuk edit tidak valid.';
    } else {
        $stmt = $pdo->prepare(
            'SELECT id_kategori, nama_kategori, deskripsi
             FROM kategori
             WHERE id_kategori = ?'
        );
        $stmt->execute([$idEdit]);
        $dataEdit = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$dataEdit) {
            $error = 'Kategori yang dipilih tidak ditemukan.';
        }
    }
}

// Jika penyimpanan gagal, pertahankan mode edit dan isian formulir.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error !== '') {
    $postedIdRaw = trim((string) ($_POST['id_kategori'] ?? ''));
    $postedId = $postedIdRaw !== ''
        ? filter_var($postedIdRaw, FILTER_VALIDATE_INT)
        : null;

    if (
        $postedId !== null
        && $postedId !== false
        && $postedId > 0
        && $dataEdit === null
    ) {
        $stmt = $pdo->prepare(
            'SELECT id_kategori, nama_kategori, deskripsi
             FROM kategori
             WHERE id_kategori = ?'
        );
        $stmt->execute([$postedId]);
        $dataEdit = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

$formNama = (
    $_SERVER['REQUEST_METHOD'] === 'POST' && $error !== ''
)
    ? (string) ($_POST['nama_kategori'] ?? '')
    : (string) ($dataEdit['nama_kategori'] ?? '');

$formDeskripsi = (
    $_SERVER['REQUEST_METHOD'] === 'POST' && $error !== ''
)
    ? (string) ($_POST['deskripsi'] ?? '')
    : (string) ($dataEdit['deskripsi'] ?? '');

// Mengambil daftar kategori beserta jumlah buku yang terkait.
$sql = '
    SELECT
        k.id_kategori,
        k.nama_kategori,
        k.deskripsi,
        COUNT(b.id_buku) AS jumlah_buku
    FROM kategori k
    LEFT JOIN buku b ON b.id_kategori = k.id_kategori
';

$params = [];

if ($q !== '') {
    $sql .= ' WHERE k.nama_kategori LIKE ? OR k.deskripsi LIKE ?';
    $kataKunci = '%' . $q . '%';
    $params = [$kataKunci, $kataKunci];
}

$sql .= '
    GROUP BY
        k.id_kategori,
        k.nama_kategori,
        k.deskripsi
    ORDER BY k.nama_kategori ASC
';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$kategoriList = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalKategoriTampil = count($kategoriList);
$totalBukuTerkait = array_sum(
    array_map(
        static fn(array $item): int => (int) $item['jumlah_buku'],
        $kategoriList
    )
);

$flash = (string) ($_SESSION['flash_kategori'] ?? '');
unset($_SESSION['flash_kategori']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Data Kategori Buku | Perpustakaan SMPN 1 Trangkil</title>
    <!-- CSS layout bersama Admin -->
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261130-5">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261130-5">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261130-5">

    <!-- CSS khusus halaman Kategori Buku -->
    <link rel="stylesheet" href="../assets/css/kategori.css?v=20261130-6">

</head>

<body class="admin-body category-page">

<div class="admin-shell">

    <?php require __DIR__ . '/layouts/sidebar.php'; ?>

    <div class="sidebar-overlay" id="sidebarOverlay"></div>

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
                    <h1>Data Kategori Buku</h1>
                    <p>Pengelolaan kategori koleksi perpustakaan</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">
                Kembali ke Dashboard
            </a>
        </header>

        <main class="container admin-content">

            <section class="category-page-heading">
                <div class="category-page-heading-copy">
                    <h1>Data Kategori Buku</h1>
                    <p>
                        Kelola pengelompokan koleksi buku agar data katalog
                        perpustakaan tersusun dengan terstruktur.
                    </p>
                </div>

                <button
                    type="button"
                    class="category-add-button"
                    id="openAddCategory"
                >
                    <span aria-hidden="true">＋</span>
                    Tambah Kategori
                </button>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="category-alert category-alert-success" role="status">
                    <?= h($flash) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="category-alert category-alert-danger" role="alert">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <section class="category-summary" aria-label="Ringkasan kategori">
                <article class="category-summary-card">
                    <div class="category-summary-label">
                        <?= $q !== '' ? 'Kategori Ditemukan' : 'Jumlah Kategori' ?>
                    </div>
                    <div class="category-summary-value">
                        <?= number_format($totalKategoriTampil, 0, ',', '.') ?>
                    </div>
                </article>

                <article class="category-summary-card">
                    <div class="category-summary-label">
                        Buku dalam Hasil Daftar
                    </div>
                    <div class="category-summary-value">
                        <?= number_format((int) $totalBukuTerkait, 0, ',', '.') ?>
                    </div>
                </article>
            </section>

            <div class="category-layout">
                <section class="category-panel category-list-panel">
                    <div class="category-panel-heading">
                        <div>
                            <h2>Daftar Kategori</h2>
                            <p>
                                Lihat jumlah buku yang terhubung pada setiap kategori.
                            </p>
                        </div>
                        <span class="category-total-badge">
                            <?= number_format($totalKategoriTampil, 0, ',', '.') ?> kategori
                        </span>
                    </div>

                    <form class="category-search" method="get" action="kategori.php">
                        <input
                            class="form-control"
                            type="search"
                            name="q"
                            value="<?= h($q) ?>"
                            placeholder="Cari nama atau deskripsi kategori..."
                            aria-label="Cari kategori"
                        >
                        <button class="btn" type="submit">Cari</button>
                        <?php if ($q !== ''): ?>
                            <a class="category-btn-secondary" href="kategori.php">Reset</a>
                        <?php endif; ?>
                    </form>

                    <?php if (count($kategoriList) === 0): ?>
                        <div class="category-empty">
                            <?= $q !== ''
                                ? 'Kategori yang sesuai dengan pencarian tidak ditemukan.'
                                : 'Belum ada kategori. Klik tombol Tambah Kategori untuk membuat kategori baru.' ?>
                        </div>
                    <?php else: ?>
                        <div class="category-table-wrap">
                            <table class="category-table">
                                <thead>
                                    <tr>
                                        <th>Kategori</th>
                                        <th>Jumlah Buku</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>

                                <tbody>
                                <?php foreach ($kategoriList as $kategori): ?>
                                    <tr>
                                        <td data-label="Kategori">
                                            <strong class="category-name">
                                                <?= h($kategori['nama_kategori']) ?>
                                            </strong>

                                            <?php if (!empty($kategori['deskripsi'])): ?>
                                                <div class="category-description">
                                                    <?= h($kategori['deskripsi']) ?>
                                                </div>
                                            <?php else: ?>
                                                <div class="category-description">
                                                    Tidak ada deskripsi.
                                                </div>
                                            <?php endif; ?>
                                        </td>

                                        <td data-label="Jumlah Buku">
                                            <span class="category-count">
                                                <?= number_format((int) $kategori['jumlah_buku'], 0, ',', '.') ?>
                                                buku
                                            </span>
                                        </td>

                                        <td data-label="Aksi">
                                            <div class="category-actions">
                                                <button
                                                    type="button"
                                                    class="category-edit-button"
                                                    data-edit-category
                                                    data-id="<?= (int) $kategori['id_kategori'] ?>"
                                                    data-name="<?= h($kategori['nama_kategori']) ?>"
                                                    data-description="<?= h($kategori['deskripsi'] ?? '') ?>"
                                                >
                                                    Edit
                                                </button>

                                                <form
                                                    class="category-delete-form"
                                                    method="post"
                                                    action="kategori.php"
                                                    onsubmit="return confirm('Yakin ingin menghapus kategori ini? Kategori yang masih digunakan oleh buku tidak dapat dihapus.');"
                                                >
                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= h($_SESSION['csrf_kategori']) ?>"
                                                    >
                                                    <input type="hidden" name="aksi" value="hapus">
                                                    <input
                                                        type="hidden"
                                                        name="id_kategori"
                                                        value="<?= (int) $kategori['id_kategori'] ?>"
                                                    >
                                                    <button
                                                        class="category-delete-button"
                                                        type="submit"
                                                    >Hapus</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </main>
    </div>
</div>


<!-- =================================================
     POPUP TAMBAH KATEGORI
================================================== -->

<dialog class="admin-modal category-admin-modal" id="addCategoryModal" aria-labelledby="addCategoryTitle">

    <div class="admin-modal-header">

        <div>
            <span class="admin-modal-eyebrow">
                DATA KATEGORI
            </span>

            <h3 id="addCategoryTitle">Tambah Kategori</h3>

            <p>
                Masukkan nama dan deskripsi kategori buku.
            </p>
        </div>

        <button
            type="button"
            class="admin-modal-close"
            data-close-category-modal
            aria-label="Tutup popup"
        >
            &times;
        </button>

    </div>

    <form method="POST" action="kategori.php">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= h($_SESSION['csrf_kategori']) ?>"
        >

        <input
            type="hidden"
            name="aksi"
            value="simpan"
        >

        <input
            type="hidden"
            name="q"
            value="<?= h($q) ?>"
        >

        <div class="admin-modal-body">

            <div class="admin-form-group">

                <label for="addCategoryName">
                    Nama Kategori
                </label>

                <input
                    type="text"
                    id="addCategoryName"
                    name="nama_kategori"
                    class="admin-form-input"
                    maxlength="80"
                    placeholder="Contoh: Fiksi"
                    value="<?= !$dataEdit ? h($formNama) : '' ?>"
                    required
                >

            </div>

            <div class="admin-form-group">

                <label for="addCategoryDescription">
                    Deskripsi
                </label>

                <textarea
                    id="addCategoryDescription"
                    name="deskripsi"
                    class="admin-form-input category-modal-textarea"
                    rows="4"
                    maxlength="1000"
                    placeholder="Tuliskan keterangan singkat kategori buku..."
                ><?= !$dataEdit ? h($formDeskripsi) : '' ?></textarea>

            </div>

        </div>

        <div class="admin-modal-footer">

            <button
                type="button"
                class="admin-btn admin-btn-cancel"
                data-close-category-modal
            >
                Batal
            </button>

            <button
                type="submit"
                class="admin-btn admin-btn-primary"
            >
                Tambah Kategori
            </button>

        </div>

    </form>

</dialog>


<!-- =================================================
     POPUP EDIT KATEGORI
================================================== -->

<dialog class="admin-modal category-admin-modal" id="editCategoryModal" aria-labelledby="editCategoryTitle">

    <div class="admin-modal-header">

        <div>
            <span class="admin-modal-eyebrow">
                PERBARUI DATA
            </span>

            <h3 id="editCategoryTitle">Edit Kategori</h3>

            <p>
                Perbarui nama atau deskripsi kategori buku.
            </p>
        </div>

        <button
            type="button"
            class="admin-modal-close"
            data-close-category-modal
            aria-label="Tutup popup"
        >
            &times;
        </button>

    </div>

    <form method="POST" action="kategori.php">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= h($_SESSION['csrf_kategori']) ?>"
        >

        <input
            type="hidden"
            name="aksi"
            value="simpan"
        >

        <input
            type="hidden"
            name="q"
            value="<?= h($q) ?>"
        >

        <input
            type="hidden"
            name="id_kategori"
            id="editCategoryId"
            value="<?= $dataEdit ? (int) $dataEdit['id_kategori'] : '' ?>"
        >

        <div class="admin-modal-body">

            <div class="admin-form-group">

                <label for="editCategoryName">
                    Nama Kategori
                </label>

                <input
                    type="text"
                    id="editCategoryName"
                    name="nama_kategori"
                    class="admin-form-input"
                    maxlength="80"
                    placeholder="Masukkan nama kategori"
                    value="<?= $dataEdit ? h($formNama) : '' ?>"
                    required
                >

            </div>

            <div class="admin-form-group">

                <label for="editCategoryDescription">
                    Deskripsi
                </label>

                <textarea
                    id="editCategoryDescription"
                    name="deskripsi"
                    class="admin-form-input category-modal-textarea"
                    rows="4"
                    maxlength="1000"
                    placeholder="Tuliskan keterangan singkat kategori buku..."
                ><?= $dataEdit ? h($formDeskripsi) : '' ?></textarea>

            </div>

        </div>

        <div class="admin-modal-footer">

            <button
                type="button"
                class="admin-btn admin-btn-cancel"
                data-close-category-modal
            >
                Batal
            </button>

            <button
                type="submit"
                class="admin-btn admin-btn-primary"
            >
                Simpan Perubahan
            </button>

        </div>

    </form>

</dialog>


<script>
(function () {
    const sidebar = document.getElementById('adminSidebar');
    const toggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');

    if (!sidebar || !toggle || !overlay) {
        return;
    }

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
        if (sidebar.classList.contains('is-open')) {
            closeSidebar();
        } else {
            openSidebar();
        }
    });

    overlay.addEventListener('click', closeSidebar);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeSidebar();
        }
    });

    sidebar.querySelectorAll('a.sidebar-link').forEach(function (link) {
        link.addEventListener('click', closeSidebar);
    });
})();
</script>


<script>
(function () {
    const addModal = document.getElementById('addCategoryModal');
    const editModal = document.getElementById('editCategoryModal');
    const addButton = document.getElementById('openAddCategory');

    // Buka popup tambah kategori.
    if (addButton && addModal) {
        addButton.addEventListener('click', function () {
            const form = addModal.querySelector('form');

            if (form) {
                form.reset();
            }

            addModal.showModal();
        });
    }

    // Buka popup edit dengan data kategori dari baris tabel.
    document.querySelectorAll('[data-edit-category]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!editModal) return;

            document.getElementById('editCategoryId').value = button.dataset.id || '';
            document.getElementById('editCategoryName').value = button.dataset.name || '';
            document.getElementById('editCategoryDescription').value = button.dataset.description || '';

            editModal.showModal();
        });
    });

    // Tombol tutup dan batal.
    document.querySelectorAll('[data-close-category-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            const dialog = button.closest('dialog');

            if (dialog && dialog.open) {
                dialog.close();
            }
        });
    });

    // Klik area gelap di luar popup untuk menutup dialog.
    [addModal, editModal].forEach(function (dialog) {
        if (!dialog) return;

        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                dialog.close();
            }
        });
    });

    // Buka kembali popup yang sesuai jika validasi server gagal.
    const reopenAddModal = <?= (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && $error !== ''
        && empty($_POST['id_kategori'])
    ) ? 'true' : 'false' ?>;

    const reopenEditModal = <?= $dataEdit !== null ? 'true' : 'false' ?>;

    if (reopenEditModal && editModal) {
        editModal.showModal();
    } else if (reopenAddModal && addModal) {
        addModal.showModal();
    }
})();
</script>

</body>
</html>