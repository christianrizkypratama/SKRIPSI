<?php
declare(strict_types=1);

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

function redirectRak(string $q = ''): never
{
    $url = 'rak.php';

    if ($q !== '') {
        $url .= '?' . http_build_query(['q' => $q]);
    }

    header('Location: ' . $url);
    exit;
}

function panjangTeks(string $teks): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($teks, 'UTF-8')
        : strlen($teks);
}

if (empty($_SESSION['csrf_rak'])) {
    $_SESSION['csrf_rak'] = bin2hex(random_bytes(32));
}

$error = '';
$flash = (string) ($_SESSION['flash_rak'] ?? '');
unset($_SESSION['flash_rak']);

$q = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));

// Mode tambah harus mengabaikan parameter ?edit=... dari halaman sebelumnya.
$modeTambahRak = (string) ($_GET['aksi'] ?? '') === 'tambah';

$formValues = [
    'id_rak' => '',
    'kode_rak' => '',
    'nama_rak' => '',
    'lokasi_rak' => '',
];

// Pertahankan isi formulir jika validasi gagal agar pengguna tidak perlu mengulang input.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && (string) ($_POST['aksi'] ?? '') === 'simpan'
) {
    $formValues = [
        'id_rak' => (string) ($_POST['id_rak'] ?? ''),
        'kode_rak' => strtoupper(trim((string) ($_POST['kode_rak'] ?? ''))),
        'nama_rak' => trim((string) ($_POST['nama_rak'] ?? '')),
        'lokasi_rak' => trim((string) ($_POST['lokasi_rak'] ?? '')),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token)
        || empty($_SESSION['csrf_rak'])
        || !hash_equals($_SESSION['csrf_rak'], $token)
    ) {
        $error = 'Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.';
    } else {
        $aksi = (string) ($_POST['aksi'] ?? '');

        try {
            if ($aksi === 'simpan') {
                $idRaw = trim((string) ($_POST['id_rak'] ?? ''));

                if ($idRaw !== '' && (!ctype_digit($idRaw) || (int) $idRaw < 1)) {
                    throw new InvalidArgumentException('ID rak tidak valid.');
                }

                $idRak = $idRaw !== '' ? (int) $idRaw : 0;
                $kodeRak = strtoupper(trim((string) ($_POST['kode_rak'] ?? '')));
                $namaRak = trim((string) ($_POST['nama_rak'] ?? ''));
                $lokasiRak = trim((string) ($_POST['lokasi_rak'] ?? ''));

                $formValues = [
                    'id_rak' => $idRak > 0 ? (string) $idRak : '',
                    'kode_rak' => $kodeRak,
                    'nama_rak' => $namaRak,
                    'lokasi_rak' => $lokasiRak,
                ];

                if ($kodeRak === '') {
                    throw new InvalidArgumentException('Kode rak wajib diisi.');
                }

                if (!preg_match('/^[A-Z0-9_-]{2,30}$/', $kodeRak)) {
                    throw new InvalidArgumentException(
                        'Kode rak harus 2–30 karakter dan hanya boleh berisi huruf, angka, tanda hubung, atau garis bawah.'
                    );
                }

                if ($namaRak === '') {
                    throw new InvalidArgumentException('Nama rak wajib diisi.');
                }

                if (panjangTeks($namaRak) > 80) {
                    throw new InvalidArgumentException('Nama rak maksimal 80 karakter.');
                }

                if (panjangTeks($lokasiRak) > 150) {
                    throw new InvalidArgumentException('Lokasi rak maksimal 150 karakter.');
                }

                $cekKode = $pdo->prepare(
                    'SELECT COUNT(*) FROM rak WHERE kode_rak = ? AND id_rak <> ?'
                );
                $cekKode->execute([$kodeRak, $idRak]);

                if ((int) $cekKode->fetchColumn() > 0) {
                    throw new InvalidArgumentException(
                        'Kode rak sudah digunakan. Gunakan kode rak yang berbeda.'
                    );
                }

                if ($idRak > 0) {
                    $cekRak = $pdo->prepare('SELECT id_rak FROM rak WHERE id_rak = ?');
                    $cekRak->execute([$idRak]);

                    if (!$cekRak->fetchColumn()) {
                        throw new InvalidArgumentException('Data rak yang akan diubah tidak ditemukan.');
                    }

                    $stmt = $pdo->prepare(
                        'UPDATE rak SET kode_rak = ?, nama_rak = ?, lokasi_rak = ? WHERE id_rak = ?'
                    );
                    $stmt->execute([
                        $kodeRak,
                        $namaRak,
                        $lokasiRak !== '' ? $lokasiRak : null,
                        $idRak,
                    ]);

                    $_SESSION['flash_rak'] = 'Data rak berhasil diperbarui.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO rak (kode_rak, nama_rak, lokasi_rak) VALUES (?, ?, ?)'
                    );
                    $stmt->execute([
                        $kodeRak,
                        $namaRak,
                        $lokasiRak !== '' ? $lokasiRak : null,
                    ]);

                    $_SESSION['flash_rak'] = 'Rak buku berhasil ditambahkan.';
                }

                redirectRak($q);
            }

            if ($aksi === 'hapus') {
                $idRaw = (string) ($_POST['id_rak'] ?? '');

                if ($idRaw === '' || !ctype_digit($idRaw) || (int) $idRaw < 1) {
                    throw new InvalidArgumentException('ID rak tidak valid.');
                }

                $idRak = (int) $idRaw;

                $cekRak = $pdo->prepare('SELECT nama_rak FROM rak WHERE id_rak = ?');
                $cekRak->execute([$idRak]);
                $namaRakDihapus = $cekRak->fetchColumn();

                if ($namaRakDihapus === false) {
                    throw new InvalidArgumentException('Data rak tidak ditemukan.');
                }

                $cekBuku = $pdo->prepare('SELECT COUNT(*) FROM buku WHERE id_rak = ?');
                $cekBuku->execute([$idRak]);
                $jumlahBukuTerkait = (int) $cekBuku->fetchColumn();

                if ($jumlahBukuTerkait > 0) {
                    throw new InvalidArgumentException(
                        'Rak tidak dapat dihapus karena masih digunakan oleh '
                        . $jumlahBukuTerkait
                        . ' judul buku. Pindahkan buku ke rak lain terlebih dahulu.'
                    );
                }

                $hapus = $pdo->prepare('DELETE FROM rak WHERE id_rak = ?');
                $hapus->execute([$idRak]);

                $_SESSION['flash_rak'] = 'Rak "' . (string) $namaRakDihapus . '" berhasil dihapus.';
                redirectRak($q);
            }

            throw new InvalidArgumentException('Aksi tidak dikenali.');
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $error = 'Kode rak atau nama rak sudah digunakan. Periksa kembali data yang dimasukkan.';
            } else {
                error_log('Kesalahan data rak: ' . $e->getMessage());
                $error = 'Data rak gagal diproses. Periksa konfigurasi database dan coba kembali.';
            }
        } catch (Throwable $e) {
            error_log('Kesalahan halaman rak: ' . $e->getMessage());
            $error = 'Terjadi kesalahan saat memproses data rak.';
        }
    }
}

$idEdit = $modeTambahRak
    ? false
    : filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT);
$dataEdit = null;

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $idEdit && $idEdit > 0) {
    $stmtEdit = $pdo->prepare(
        'SELECT id_rak, kode_rak, nama_rak, lokasi_rak FROM rak WHERE id_rak = ?'
    );
    $stmtEdit->execute([$idEdit]);
    $dataEdit = $stmtEdit->fetch(PDO::FETCH_ASSOC);

    if (!$dataEdit) {
        $_SESSION['flash_rak'] = 'Data rak yang dipilih tidak ditemukan.';
        redirectRak($q);
    }

    $formValues = [
        'id_rak' => (string) $dataEdit['id_rak'],
        'kode_rak' => (string) ($dataEdit['kode_rak'] ?? ''),
        'nama_rak' => (string) $dataEdit['nama_rak'],
        'lokasi_rak' => (string) ($dataEdit['lokasi_rak'] ?? ''),
    ];
}

$sedangEdit = (string) ($formValues['id_rak'] ?? '') !== '';

$bukaModalRakOtomatis = $modeTambahRak
    || $sedangEdit
    || (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && $error !== ''
        && (string) ($_POST['aksi'] ?? '') === 'simpan'
    );

$parameter = [];
$sqlWhere = '';

if ($q !== '') {
    $sqlWhere = 'WHERE r.kode_rak LIKE ? OR r.nama_rak LIKE ? OR r.lokasi_rak LIKE ?';
    $like = '%' . $q . '%';
    $parameter = [$like, $like, $like];
}

$sqlDaftar = "
    SELECT
        r.id_rak,
        r.kode_rak,
        r.nama_rak,
        r.lokasi_rak,
        COUNT(DISTINCT b.id_buku) AS jumlah_buku,
        COUNT(DISTINCT e.id_eksemplar) AS jumlah_eksemplar
    FROM rak r
    LEFT JOIN buku b ON b.id_rak = r.id_rak
    LEFT JOIN eksemplar e ON e.id_buku = b.id_buku
    $sqlWhere
    GROUP BY r.id_rak, r.kode_rak, r.nama_rak, r.lokasi_rak
    ORDER BY r.nama_rak ASC
";

$stmtDaftar = $pdo->prepare($sqlDaftar);
$stmtDaftar->execute($parameter);
$rakList = $stmtDaftar->fetchAll(PDO::FETCH_ASSOC);

$ringkasan = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM rak) AS total_rak,
        (SELECT COUNT(DISTINCT id_buku) FROM buku WHERE id_rak IS NOT NULL) AS buku_ditempatkan,
        (SELECT COUNT(*) FROM buku WHERE id_rak IS NULL) AS buku_belum_memiliki_rak
")->fetch(PDO::FETCH_ASSOC) ?: [
    'total_rak' => 0,
    'buku_ditempatkan' => 0,
    'buku_belum_memiliki_rak' => 0,
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rak Buku | Perpustakaan SMPN 1 Trangkil</title>

    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/rak.css?v=20261201-2">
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
                    <h1>Rak Buku</h1>
                    <p>Pengelolaan lokasi penyimpanan koleksi perpustakaan</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">Kembali ke Dashboard</a>
        </header>

        <main class="container admin-content rack-page">

            <section class="rack-heading">
                <div>
                    <h1>Data Rak Buku</h1>
                    <p>
                        Atur kode, nama, dan lokasi rak untuk membantu petugas menemukan
                        koleksi fisik di Perpustakaan SMPN 1 Trangkil.
                    </p>
                </div>

                <a
                    class="rack-btn rack-btn-primary"
                    id="openAddRackModal"
                    href="rak.php?aksi=tambah<?= $q !== '' ? '&amp;q=' . rawurlencode($q) : '' ?>"
                >
                    <span aria-hidden="true">＋</span> Tambah Rak
                </a>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="rack-alert rack-alert-success" role="status" aria-live="polite">
                    <?= h($flash) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="rack-alert rack-alert-danger" role="alert" aria-live="assertive">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <section class="rack-summary" aria-label="Ringkasan rak buku">
                <article class="rack-summary-card">
                    <div class="rack-summary-label">Total Rak</div>
                    <div class="rack-summary-value"><?= number_format((int) $ringkasan['total_rak']) ?></div>
                    <div class="rack-summary-note">Jumlah lokasi rak yang tercatat</div>
                </article>

                <article class="rack-summary-card">
                    <div class="rack-summary-label">Judul Buku Sudah Memiliki Rak</div>
                    <div class="rack-summary-value"><?= number_format((int) $ringkasan['buku_ditempatkan']) ?></div>
                    <div class="rack-summary-note">Judul buku dengan lokasi rak terpilih</div>
                </article>

                <article class="rack-summary-card">
                    <div class="rack-summary-label">Judul Buku Belum Memiliki Rak</div>
                    <div class="rack-summary-value"><?= number_format((int) $ringkasan['buku_belum_memiliki_rak']) ?></div>
                    <div class="rack-summary-note">Buku yang perlu ditetapkan lokasi raknya</div>
                </article>
            </section>

            <section class="rack-panel">
                <div class="rack-list-toolbar">
                    <div class="rack-list-heading">
                        <h2>Daftar Rak</h2>
                        <p class="rack-panel-description rack-list-description">
                            <?= number_format(count($rakList)) ?> rak ditampilkan
                            <?= $q !== '' ? ' untuk pencarian "' . h($q) . '"' : '' ?>.
                        </p>
                    </div>

                    <form method="get" action="rak.php" class="rack-search" role="search">
                        <input
                            type="search"
                            name="q"
                            value="<?= h($q) ?>"
                            placeholder="Cari kode, nama, atau lokasi rak..."
                            aria-label="Cari kode, nama, atau lokasi rak"
                        >
                        <button type="submit" class="rack-btn rack-btn-primary">Cari</button>
                        <?php if ($q !== ''): ?>
                            <a href="rak.php" class="rack-btn rack-btn-secondary">Reset</a>
                        <?php endif; ?>
                    </form>
                </div>

                <div class="rack-table-wrap">
                    <table class="rack-table">
                        <thead>
                            <tr>
                                <th>No.</th>
                                <th>Kode Rak</th>
                                <th>Nama Rak</th>
                                <th>Lokasi</th>
                                <th>Judul Buku</th>
                                <th>Eksemplar</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (!$rakList): ?>
                                <tr>
                                    <td colspan="7" class="rack-empty">
                                        <strong><?= $q !== '' ? 'Rak tidak ditemukan.' : 'Belum ada data rak.' ?></strong>
                                        <span>
                                            <?= $q !== ''
                                                ? 'Coba gunakan kata kunci pencarian yang lain.'
                                                : 'Gunakan tombol Tambah Rak untuk memasukkan lokasi penyimpanan baru.' ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($rakList as $index => $rak): ?>
                                    <tr>
                                        <td><?= $index + 1 ?></td>
                                        <td>
                                            <span class="rack-code"><?= h($rak['kode_rak'] ?? '-') ?></span>
                                        </td>
                                        <td>
                                            <span class="rack-name"><?= h($rak['nama_rak']) ?></span>
                                        </td>
                                        <td>
                                            <span class="rack-location">
                                                <?= trim((string) ($rak['lokasi_rak'] ?? '')) !== ''
                                                    ? h($rak['lokasi_rak'])
                                                    : 'Belum diisi' ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="rack-count"><?= number_format((int) $rak['jumlah_buku']) ?></span>
                                        </td>
                                        <td>
                                            <span class="rack-count"><?= number_format((int) $rak['jumlah_eksemplar']) ?></span>
                                        </td>
                                        <td>
                                            <div class="rack-actions">
                                                <a
                                                    class="rack-btn rack-btn-edit"
                                                    href="rak.php?edit=<?= (int) $rak['id_rak'] ?><?= $q !== '' ? '&q=' . rawurlencode($q) : '' ?>"
                                                >Edit</a>

                                                <button
                                                    type="button"
                                                    class="rack-btn rack-btn-delete"
                                                    data-delete-rack
                                                    data-rack-id="<?= (int) $rak['id_rak'] ?>"
                                                    data-rack-name="<?= h($rak['nama_rak']) ?>"
                                                    data-rack-code="<?= h($rak['kode_rak'] ?? '') ?>"
                                                    data-rack-books="<?= (int) $rak['jumlah_buku'] ?>"
                                                >Hapus</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="rack-hint">
                    <strong>Catatan pengelolaan:</strong>
                    rak yang masih digunakan oleh satu atau lebih judul buku tidak dapat dihapus.
                    Pindahkan buku ke rak lain melalui halaman Data Buku terlebih dahulu agar lokasi
                    koleksi tetap jelas. Jumlah eksemplar dihitung dari tabel <code>eksemplar</code>.
                </div>
            </section>

        </main>
    </div>
</div>

<!-- POPUP TAMBAH / EDIT RAK -->
<dialog class="rack-modal" id="rackModal" aria-labelledby="rackModalTitle">
    <div class="rack-modal-shell">
        <div class="rack-modal-header">
            <div>
                <span class="rack-modal-eyebrow">PENGELOLAAN LOKASI KOLEKSI</span>
                <h2 id="rackModalTitle"><?= $sedangEdit ? 'Edit Data Rak' : 'Tambah Rak Buku' ?></h2>
                <p>Masukkan kode, nama, dan lokasi rak perpustakaan.</p>
            </div>

            <button
                type="button"
                class="rack-modal-close"
                data-close-rack-modal
                aria-label="Tutup popup"
            >&times;</button>
        </div>

        <form method="post" action="rak.php" class="rack-modal-form">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_rak']) ?>">
            <input type="hidden" name="aksi" value="simpan">
            <input type="hidden" name="id_rak" value="<?= h($formValues['id_rak']) ?>">
            <input type="hidden" name="q" value="<?= h($q) ?>">

            <div class="rack-modal-body">
                <div class="rack-modal-form-grid">
                    <div class="rack-field">
                        <label for="kode_rak">Kode Rak <span>*</span></label>
                        <input
                            type="text"
                            id="kode_rak"
                            name="kode_rak"
                            maxlength="30"
                            required
                            pattern="[A-Za-z0-9_-]{2,30}"
                            title="2–30 karakter: huruf, angka, tanda hubung, atau garis bawah."
                            placeholder="Contoh: RAK-A1"
                            value="<?= h($formValues['kode_rak']) ?>"
                            autocomplete="off"
                        >
                        <small>Gunakan kode unik, misalnya RAK-A1 atau RAK-B2.</small>
                    </div>

                    <div class="rack-field">
                        <label for="nama_rak">Nama Rak <span>*</span></label>
                        <input
                            type="text"
                            id="nama_rak"
                            name="nama_rak"
                            maxlength="80"
                            required
                            placeholder="Contoh: Rak A1"
                            value="<?= h($formValues['nama_rak']) ?>"
                        >
                    </div>

                    <div class="rack-field rack-field-full">
                        <label for="lokasi_rak">Lokasi Rak</label>
                        <input
                            type="text"
                            id="lokasi_rak"
                            name="lokasi_rak"
                            maxlength="150"
                            placeholder="Contoh: Ruang utama, sisi kiri"
                            value="<?= h($formValues['lokasi_rak']) ?>"
                        >
                        <small>Isi lokasi yang memudahkan petugas menemukan rak secara langsung.</small>
                    </div>
                </div>

                <div class="rack-note">
                    Kode rak harus unik. Rak yang masih digunakan oleh judul buku tidak dapat dihapus.
                </div>
            </div>

            <div class="rack-modal-footer">
                <button type="submit" class="rack-btn rack-btn-primary">
                    <?= $sedangEdit ? 'Simpan Perubahan' : 'Simpan Rak' ?>
                </button>
                <button type="button" class="rack-btn rack-btn-secondary" data-close-rack-modal>
                    Batal
                </button>
            </div>
        </form>
    </div>
</dialog>

<!-- POPUP KONFIRMASI HAPUS -->
<dialog class="rack-modal rack-modal-small" id="rackDeleteModal" aria-labelledby="rackDeleteTitle">
    <div class="rack-modal-shell">
        <div class="rack-modal-header">
            <div>
                <span class="rack-modal-eyebrow">KONFIRMASI PENGHAPUSAN</span>
                <h2 id="rackDeleteTitle">Hapus Rak?</h2>
                <p>Periksa kembali rak yang akan dihapus.</p>
            </div>

            <button
                type="button"
                class="rack-modal-close"
                data-close-rack-modal
                aria-label="Tutup popup"
            >&times;</button>
        </div>

        <form method="post" action="rak.php">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_rak']) ?>">
            <input type="hidden" name="aksi" value="hapus">
            <input type="hidden" name="id_rak" id="deleteRackId">
            <input type="hidden" name="q" value="<?= h($q) ?>">

            <div class="rack-modal-body">
                <p class="rack-delete-message">
                    Anda akan menghapus rak
                    <strong id="deleteRackName">-</strong>
                    <span id="deleteRackCode"></span>.
                </p>

                <div class="rack-note rack-note-warning" id="deleteRackWarning">
                    Rak yang masih digunakan oleh buku tidak dapat dihapus.
                    Pindahkan buku ke rak lain terlebih dahulu.
                </div>
            </div>

            <div class="rack-modal-footer">
                <button type="submit" class="rack-btn rack-btn-danger" id="confirmDeleteRack">
                    Ya, Hapus Rak
                </button>
                <button type="button" class="rack-btn rack-btn-secondary" data-close-rack-modal>
                    Batal
                </button>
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
    const rackModal = document.getElementById('rackModal');
    const deleteModal = document.getElementById('rackDeleteModal');
    const bukaOtomatis = <?= $bukaModalRakOtomatis ? 'true' : 'false' ?>;

    function bukaDialog(dialog) {
        if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
            dialog.showModal();
        }
    }

    document.querySelectorAll('[data-close-rack-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            const dialog = button.closest('dialog');
            if (dialog && dialog.open) dialog.close();
        });
    });

    document.querySelectorAll('dialog.rack-modal').forEach(function (dialog) {
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });
    });

    if (bukaOtomatis) {
        bukaDialog(rackModal);
    }

    const deleteId = document.getElementById('deleteRackId');
    const deleteName = document.getElementById('deleteRackName');
    const deleteCode = document.getElementById('deleteRackCode');
    const deleteWarning = document.getElementById('deleteRackWarning');
    const confirmDelete = document.getElementById('confirmDeleteRack');

    document.querySelectorAll('[data-delete-rack]').forEach(function (button) {
        button.addEventListener('click', function () {
            const rackId = button.getAttribute('data-rack-id') || '';
            const rackName = button.getAttribute('data-rack-name') || '-';
            const rackCode = button.getAttribute('data-rack-code') || '';
            const rackBooks = Number(button.getAttribute('data-rack-books') || 0);

            if (deleteId) deleteId.value = rackId;
            if (deleteName) deleteName.textContent = rackName;
            if (deleteCode) deleteCode.textContent = rackCode ? '(' + rackCode + ')' : '';

            if (deleteWarning) {
                deleteWarning.textContent = rackBooks > 0
                    ? 'Rak ini masih digunakan oleh ' + rackBooks + ' judul buku. Pindahkan buku ke rak lain sebelum menghapus rak.'
                    : 'Pastikan rak ini memang sudah tidak digunakan. Tindakan penghapusan tidak dapat dibatalkan.';
            }

            if (confirmDelete) {
                confirmDelete.disabled = rackBooks > 0;
                confirmDelete.title = rackBooks > 0
                    ? 'Rak masih digunakan oleh buku.'
                    : '';
            }

            bukaDialog(deleteModal);
        });
    });
})();
</script>

</body>
</html>
