
<?php

require_once dirname(__DIR__) . '/config/session.php';
require_once dirname(__DIR__) . '/config/koneksi.php';

// =====================================================
// 1. VALIDASI LOGIN
// =====================================================

if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

$idAdminLogin = (int) $_SESSION['admin_id'];

$stmt = $pdo->prepare("
    SELECT id_admin, nama_admin, username
    FROM admin
    WHERE id_admin = ?
    LIMIT 1
");

$stmt->execute([$idAdminLogin]);
$adminLogin = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$adminLogin) {
    session_unset();
    session_destroy();

    header('Location: login.php');
    exit;
}

// Admin utama adalah ID 1.
$isAdminUtama = ($idAdminLogin === 1);

$_SESSION['admin_name'] = $adminLogin['nama_admin'];

// =====================================================
// 2. FUNGSI ESCAPE
// =====================================================

$esc = static function ($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
};

// =====================================================
// 3. CSRF TOKEN
// =====================================================

if (
    empty($_SESSION['csrf_admin']) ||
    !is_string($_SESSION['csrf_admin'])
) {
    $_SESSION['csrf_admin'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_admin'];

// =====================================================
// 4. REDIRECT NOTIFIKASI
// =====================================================

$redirect = static function ($type, $message) {

    $_SESSION['flash_admin'] = [
        'type' => $type,
        'message' => $message
    ];

    header('Location: admin.php');
    exit;
};

$getPost = static function ($key) {

    $value = $_POST[$key] ?? '';

    return is_string($value)
        ? trim($value)
        : '';
};

// =====================================================
// 5. PROSES FORM
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($csrfToken, $token)
    ) {
        $redirect(
            'danger',
            'Sesi tidak valid. Silakan muat ulang halaman.'
        );
    }

    $aksi = $getPost('aksi');

    try {

        // =============================================
        // TAMBAH ADMIN
        // =============================================

        if ($aksi === 'tambah') {

            if (!$isAdminUtama) {
                throw new RuntimeException(
                    'Anda tidak memiliki hak akses.'
                );
            }

            $nama = $getPost('nama_admin');
            $username = $getPost('username');

            $password = (
                isset($_POST['password']) &&
                is_string($_POST['password'])
            ) ? $_POST['password'] : '';

            if (
                $nama === '' ||
                $username === '' ||
                $password === ''
            ) {
                throw new RuntimeException(
                    'Semua kolom wajib diisi.'
                );
            }

            if (
                strlen($nama) > 100 ||
                strlen($username) > 50
            ) {
                throw new RuntimeException(
                    'Nama atau username terlalu panjang.'
                );
            }

            if (strlen($password) < 8) {
                throw new RuntimeException(
                    'Password minimal 8 karakter.'
                );
            }

            $cek = $pdo->prepare("
                SELECT id_admin
                FROM admin
                WHERE username = ?
                LIMIT 1
            ");

            $cek->execute([$username]);

            if ($cek->fetch()) {
                throw new RuntimeException(
                    'Username sudah digunakan.'
                );
            }

            $stmt = $pdo->prepare("
                INSERT INTO admin (
                    nama_admin,
                    username,
                    password
                ) VALUES (?, ?, ?)
            ");

            $stmt->execute([
                $nama,
                $username,
                password_hash($password, PASSWORD_DEFAULT)
            ]);

            $redirect(
                'success',
                'Admin berhasil ditambahkan.'
            );
        }

        // =============================================
        // EDIT ADMIN
        // =============================================

        elseif ($aksi === 'edit') {

            $idValue = $_POST['id_admin'] ?? '';
            $id = is_scalar($idValue) ? (int) $idValue : 0;

            $nama = $getPost('nama_admin');
            $username = $getPost('username');

            $password = (
                isset($_POST['password']) &&
                is_string($_POST['password'])
            ) ? $_POST['password'] : '';

            if (
                $id <= 0 ||
                $nama === '' ||
                $username === ''
            ) {
                throw new RuntimeException(
                    'Data admin tidak lengkap.'
                );
            }

            // Admin selain ID 1 hanya boleh mengedit dirinya.
            if (
                !$isAdminUtama &&
                $id !== $idAdminLogin
            ) {
                throw new RuntimeException(
                    'Anda tidak dapat mengubah akun admin lain.'
                );
            }

            if (
                strlen($nama) > 100 ||
                strlen($username) > 50
            ) {
                throw new RuntimeException(
                    'Nama atau username terlalu panjang.'
                );
            }

            if (
                $password !== '' &&
                strlen($password) < 8
            ) {
                throw new RuntimeException(
                    'Password minimal 8 karakter.'
                );
            }

            $cek = $pdo->prepare("
                SELECT id_admin
                FROM admin
                WHERE id_admin = ?
                LIMIT 1
            ");

            $cek->execute([$id]);

            if (!$cek->fetch()) {
                throw new RuntimeException(
                    'Admin tidak ditemukan.'
                );
            }

            $cekUsername = $pdo->prepare("
                SELECT id_admin
                FROM admin
                WHERE username = ?
                AND id_admin <> ?
                LIMIT 1
            ");

            $cekUsername->execute([
                $username,
                $id
            ]);

            if ($cekUsername->fetch()) {
                throw new RuntimeException(
                    'Username sudah digunakan.'
                );
            }

            if ($password !== '') {

                $stmt = $pdo->prepare("
                    UPDATE admin
                    SET nama_admin = ?,
                        username = ?,
                        password = ?,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id_admin = ?
                ");

                $stmt->execute([
                    $nama,
                    $username,
                    password_hash($password, PASSWORD_DEFAULT),
                    $id
                ]);

            } else {

                $stmt = $pdo->prepare("
                    UPDATE admin
                    SET nama_admin = ?,
                        username = ?,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id_admin = ?
                ");

                $stmt->execute([
                    $nama,
                    $username,
                    $id
                ]);
            }

            // Perbarui session jika mengedit akun sendiri.
            if ($id === $idAdminLogin) {
                $_SESSION['admin_name'] = $nama;
            }

            $redirect(
                'success',
                'Data admin berhasil diperbarui.'
            );
        }

        // =============================================
        // HAPUS ADMIN
        // =============================================

        elseif ($aksi === 'hapus') {

            if (!$isAdminUtama) {
                throw new RuntimeException(
                    'Anda tidak memiliki hak menghapus admin.'
                );
            }

            $idValue = $_POST['id_admin'] ?? '';
            $id = is_scalar($idValue) ? (int) $idValue : 0;

            if ($id <= 0) {
                throw new RuntimeException(
                    'ID admin tidak valid.'
                );
            }

            if ($id === 1) {
                throw new RuntimeException(
                    'Admin Utama tidak dapat dihapus.'
                );
            }

            if ($id === $idAdminLogin) {
                throw new RuntimeException(
                    'Anda tidak dapat menghapus akun sendiri.'
                );
            }

            $stmt = $pdo->prepare("
                DELETE FROM admin
                WHERE id_admin = ?
            ");

            $stmt->execute([$id]);

            if ($stmt->rowCount() === 0) {
                throw new RuntimeException(
                    'Admin tidak ditemukan.'
                );
            }

            $redirect(
                'success',
                'Akun admin berhasil dihapus.'
            );
        }

        else {
            throw new RuntimeException(
                'Aksi tidak dikenal.'
            );
        }

    } catch (RuntimeException $e) {

        $redirect('danger', $e->getMessage());

    } catch (PDOException $e) {

        error_log('Manajemen Admin: ' . $e->getMessage());

        $pesan = $e->getCode() === '23000'
            ? 'Username sudah digunakan atau data masih terhubung dengan transaksi lain.'
            : 'Terjadi kesalahan database. Silakan coba kembali.';

        $redirect('danger', $pesan);
    }
}

// =====================================================
// 6. AMBIL DATA ADMIN
// =====================================================

$stmt = $pdo->query("
    SELECT
        id_admin,
        nama_admin,
        username,
        created_at
    FROM admin
    ORDER BY id_admin ASC
");

$dataAdmin = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =====================================================
// 7. NOTIFIKASI
// =====================================================

$flash = $_SESSION['flash_admin'] ?? null;
unset($_SESSION['flash_admin']);

if (
    !is_array($flash) ||
    !in_array($flash['type'] ?? '', ['success', 'danger'], true)
) {
    $flash = null;
}

// =====================================================
// 8. LAYOUT
// =====================================================

$pageTitle = 'Manajemen Admin';
$pageSubtitle = 'Pengelolaan akun admin perpustakaan';
$pageCss = 'admin.css';
$pageContentClass = 'admin-management-content';

require_once __DIR__ . '/layouts/admin_header.php';

?>

<!-- =================================================
     JUDUL HALAMAN
================================================== -->

<div class="admin-management-heading">

    <div>

        <h2>Manajemen Admin</h2>

        <p>
            Kelola akun petugas perpustakaan.
        </p>
    </div>

    <?php if ($isAdminUtama): ?>

        <button
            type="button"
            class="admin-btn admin-btn-primary"
            id="openAddModal"
        >
            <span>+</span>
            Tambah Admin
        </button>

    <?php endif; ?>

</div>


<!-- =================================================
     NOTIFIKASI
================================================== -->

<?php if ($flash): ?>

    <div
        class="admin-alert <?= $esc($flash['type']) ?>"
        role="alert"
    >
        <span class="admin-alert-icon">
            <?= $flash['type'] === 'success' ? '✓' : '!' ?>
        </span>

        <span>
            <?= $esc($flash['message']) ?>
        </span>

    </div>

<?php endif; ?>


<!-- =================================================
     RINGKASAN
================================================== -->

<div class="admin-summary-grid">

    <div class="admin-summary-card">

        <div class="admin-summary-icon">♙</div>

        <div>
            <span>Total Admin</span>
            <strong><?= count($dataAdmin) ?></strong>
        </div>

    </div>

    <div class="admin-summary-card">

        <div class="admin-summary-icon">★</div>

        <div>
            <span>Admin Utama</span>
            <strong>1</strong>
        </div>

    </div>

    <div class="admin-summary-card">

        <div class="admin-summary-icon">✓</div>

        <div>
            <span>Status Akun</span>
            <strong>Aktif</strong>
        </div>

    </div>

</div>


<!-- =================================================
     TABEL ADMIN
================================================== -->

<section class="admin-management-panel">

    <div class="admin-panel-heading">

        <div>
            <h3>Daftar Admin</h3>
            <p>Informasi akun pengelola perpustakaan.</p>
        </div>

        <span class="admin-total-badge">
            <?= count($dataAdmin) ?> Akun
        </span>

    </div>

    <div class="admin-table-wrapper">

        <table class="admin-management-table">

            <thead>
                <tr>
                    <th width="55">No.</th>
                    <th>Nama Admin</th>
                    <th>Username</th>
                    <th>Jenis Akun</th>
                    <th width="190">Aksi</th>
                </tr>
            </thead>

            <tbody>

            <?php if (empty($dataAdmin)): ?>

                <tr>
                    <td colspan="5" class="admin-empty">
                        Belum ada data admin.
                    </td>
                </tr>

            <?php else: ?>

                <?php foreach ($dataAdmin as $index => $admin): ?>

                    <?php

                    $idTarget = (int) $admin['id_admin'];

                    $bolehEdit = (
                        $isAdminUtama ||
                        $idTarget === $idAdminLogin
                    );

                    $bolehHapus = (
                        $isAdminUtama &&
                        $idTarget !== 1 &&
                        $idTarget !== $idAdminLogin
                    );

                    ?>

                    <tr>

                        <td><?= $index + 1 ?></td>

                        <td>
                            <div class="admin-name-cell">

                                <div class="admin-table-avatar">
                                    <?= $esc(
                                        strtoupper(
                                            substr(
                                                $admin['nama_admin'],
                                                0,
                                                1
                                            )
                                        )
                                    ) ?>
                                </div>

                                <div>
                                    <strong>
                                        <?= $esc($admin['nama_admin']) ?>
                                    </strong>

                                    <?php if ($idTarget === $idAdminLogin): ?>
                                        <small>Akun Anda</small>
                                    <?php endif; ?>

                                </div>

                            </div>
                        </td>

                        <td>
                            <?= $esc($admin['username']) ?>
                        </td>

                        <td>

                            <?php if ($idTarget === 1): ?>

                                <span class="admin-badge main">
                                    Admin Utama
                                </span>

                            <?php else: ?>

                                <span class="admin-badge regular">
                                    Admin
                                </span>

                            <?php endif; ?>

                        </td>

                        <td>

                            <div class="admin-action-group">

                                <?php if ($bolehEdit): ?>

                                    <button
                                        type="button"
                                        class="admin-btn admin-btn-edit"
                                        data-edit-admin
                                        data-id="<?= $idTarget ?>"
                                        data-name="<?= $esc($admin['nama_admin']) ?>"
                                        data-username="<?= $esc($admin['username']) ?>"
                                    >
                                        ✎ Edit
                                    </button>

                                <?php endif; ?>


                                <?php if ($bolehHapus): ?>

                                    <form
                                        method="POST"
                                        action="admin.php"
                                        onsubmit="return confirm('Yakin ingin menghapus akun <?= $esc($admin['nama_admin']) ?>?')"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= $esc($csrfToken) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="aksi"
                                            value="hapus"
                                        >

                                        <input
                                            type="hidden"
                                            name="id_admin"
                                            value="<?= $idTarget ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="admin-btn admin-btn-delete"
                                        >
                                            Hapus
                                        </button>

                                    </form>

                                <?php endif; ?>


                                <?php if (!$bolehEdit && !$bolehHapus): ?>

                                    <span class="admin-view-only">
                                        Hanya lihat
                                    </span>

                                <?php elseif ($idTarget === $idAdminLogin): ?>

                                <?php endif; ?>

                            </div>

                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>


<!-- =================================================
     POPUP TAMBAH ADMIN
================================================== -->

<?php if ($isAdminUtama): ?>

<dialog class="admin-modal" id="addAdminModal">

    <div class="admin-modal-header">

        <div>
            <span class="admin-modal-eyebrow">
                AKUN BARU
            </span>

            <h3>Tambah Admin</h3>

            <p>
                Masukkan informasi akun admin baru.
            </p>
        </div>

        <button
            type="button"
            class="admin-modal-close"
            data-close-modal
            aria-label="Tutup popup"
        >
            &times;
        </button>

    </div>


    <form method="POST" action="admin.php">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= $esc($csrfToken) ?>"
        >

        <input
            type="hidden"
            name="aksi"
            value="tambah"
        >

        <div class="admin-modal-body">

            <div class="admin-form-group">

                <label for="addNama">
                    Nama Admin
                </label>

                <input
                    type="text"
                    id="addNama"
                    name="nama_admin"
                    class="admin-form-input"
                    maxlength="100"
                    placeholder="Masukkan nama lengkap"
                    required
                >

            </div>

            <div class="admin-form-group">

                <label for="addUsername">
                    Username
                </label>

                <input
                    type="text"
                    id="addUsername"
                    name="username"
                    class="admin-form-input"
                    maxlength="50"
                    autocomplete="off"
                    placeholder="Masukkan username"
                    required
                >

            </div>

            <div class="admin-form-group">

                <label for="addPassword">
                    Password
                </label>

                <input
                    type="password"
                    id="addPassword"
                    name="password"
                    class="admin-form-input"
                    minlength="8"
                    autocomplete="new-password"
                    placeholder="Minimal 8 karakter"
                    required
                >

                <label class="admin-password-visibility" for="showAddPassword">
                    <input
                        type="checkbox"
                        id="showAddPassword"
                        data-password-toggle="addPassword"
                    >
                    <span>Tampilkan password</span>
                </label>

                <small>
                    Gunakan password minimal 8 karakter.
                </small>

            </div>

        </div>


        <div class="admin-modal-footer">

            <button
                type="button"
                class="admin-btn admin-btn-cancel"
                data-close-modal
            >
                Batal
            </button>

            <button
                type="submit"
                class="admin-btn admin-btn-primary"
            >
                Tambahkan Admin
            </button>

        </div>

    </form>

</dialog>

<?php endif; ?>


<!-- =================================================
     POPUP EDIT ADMIN
     Bisa dibuka oleh admin utama maupun admin biasa
     sesuai hak akses pada tombol Edit.
================================================== -->

<dialog class="admin-modal" id="editAdminModal">

    <div class="admin-modal-header">

        <div>
            <span class="admin-modal-eyebrow">
                PENGATURAN AKUN
            </span>

            <h3>Edit Admin</h3>

            <p>
                Perbarui informasi akun admin.
            </p>
        </div>

        <button
            type="button"
            class="admin-modal-close"
            data-close-modal
            aria-label="Tutup popup"
        >
            &times;
        </button>

    </div>


    <form method="POST" action="admin.php">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= $esc($csrfToken) ?>"
        >

        <input
            type="hidden"
            name="aksi"
            value="edit"
        >

        <input
            type="hidden"
            name="id_admin"
            id="editId"
        >

        <div class="admin-modal-body">

            <div class="admin-form-group">

                <label for="editNama">
                    Nama Admin
                </label>

                <input
                    type="text"
                    id="editNama"
                    name="nama_admin"
                    class="admin-form-input"
                    maxlength="100"
                    required
                >

            </div>

            <div class="admin-form-group">

                <label for="editUsername">
                    Username
                </label>

                <input
                    type="text"
                    id="editUsername"
                    name="username"
                    class="admin-form-input"
                    maxlength="50"
                    required
                >

            </div>

            <div class="admin-form-group">

                <label for="editPassword">
                    Password Baru
                </label>

                <input
                    type="password"
                    id="editPassword"
                    name="password"
                    class="admin-form-input"
                    minlength="8"
                    autocomplete="new-password"
                    placeholder="Kosongkan jika tidak diubah"
                >

                <label class="admin-password-visibility" for="showEditPassword">
                    <input
                        type="checkbox"
                        id="showEditPassword"
                        data-password-toggle="editPassword"
                    >
                    <span>Tampilkan password</span>
                </label>

                <small>
                    Biarkan kosong jika password tidak ingin diganti.
                </small>

            </div>

        </div>


        <div class="admin-modal-footer">

            <button
                type="button"
                class="admin-btn admin-btn-cancel"
                data-close-modal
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


<!-- =================================================
     JAVASCRIPT POPUP
================================================== -->

<script>
document.addEventListener('DOMContentLoaded', function () {

    const addModal = document.getElementById('addAdminModal');
    const editModal = document.getElementById('editAdminModal');

    // Tampilkan/sembunyikan password melalui checkbox.
    document.querySelectorAll('[data-password-toggle]').forEach(function (checkbox) {

        checkbox.addEventListener('change', function () {

            const inputId = checkbox.dataset.passwordToggle;
            const passwordInput = document.getElementById(inputId);

            if (!passwordInput) return;

            passwordInput.type = checkbox.checked ? 'text' : 'password';

        });

    });

    // Kembalikan password ke kondisi tersembunyi.
    function resetPasswordVisibility(container) {

        if (!container) return;

        container.querySelectorAll('[data-password-toggle]').forEach(function (checkbox) {

            const inputId = checkbox.dataset.passwordToggle;
            const passwordInput = document.getElementById(inputId);

            if (passwordInput) {
                passwordInput.type = 'password';
            }

            checkbox.checked = false;

        });

    }

    // Membuka popup tambah admin.
    const openAddButton = document.getElementById('openAddModal');

    if (openAddButton && addModal) {

        openAddButton.addEventListener('click', function () {

            addModal.querySelector('form').reset();
            resetPasswordVisibility(addModal);
            addModal.showModal();

        });

    }

    // Membuka popup edit admin.
    document.querySelectorAll('[data-edit-admin]').forEach(function (button) {

        button.addEventListener('click', function () {

            if (!editModal) return;

            document.getElementById('editId').value = button.dataset.id;
            document.getElementById('editNama').value = button.dataset.name;
            document.getElementById('editUsername').value = button.dataset.username;
            document.getElementById('editPassword').value = '';

            resetPasswordVisibility(editModal);
            editModal.showModal();

        });

    });

    // Menutup popup.
    document.querySelectorAll('[data-close-modal]').forEach(function (button) {

        button.addEventListener('click', function () {

            const modal = button.closest('dialog');

            if (modal) {
                resetPasswordVisibility(modal);
                modal.close();
            }

        });

    });

    // Menutup popup ketika klik area luar.
    [addModal, editModal].forEach(function (modal) {

        if (!modal) return;

        modal.addEventListener('click', function (event) {

            if (event.target === modal) {
                resetPasswordVisibility(modal);
                modal.close();
            }

        });

    });

});
</script>

<?php require_once __DIR__ . '/layouts/admin_footer.php'; ?>
