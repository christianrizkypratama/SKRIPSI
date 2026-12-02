
<?php

// =====================================================
// 1. IDENTITAS ADMIN
// =====================================================

$idAdminSidebar = (int) ($_SESSION['admin_id'] ?? 0);

$namaAdminSidebar = $_SESSION['admin_name']
    ?? 'Administrator';

// Admin dengan ID 1 adalah Admin Utama.
$isAdminUtama = ($idAdminSidebar === 1);

$jenisAdminSidebar = $isAdminUtama
    ? 'Admin Utama'
    : 'Admin';

// Fungsi escape khusus sidebar.
// Tidak menggunakan h() agar tidak terjadi redeclare.
$escapeSidebar = static function ($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
};

// =====================================================
// 2. MENENTUKAN HALAMAN AKTIF
// =====================================================

$pathSaatIni = basename(
    parse_url(
        $_SERVER['REQUEST_URI'] ?? '',
        PHP_URL_PATH
    ) ?: ''
);

// Lokasi folder admin.
$folderAdmin = dirname(__DIR__);

// =====================================================
// 3. DAFTAR MENU SIDEBAR
// =====================================================

$menuSidebar = [

    [
        'label' => 'Dashboard',
        'icon' => '▦',
        'href' => 'dashboard.php',
        'file' => $folderAdmin . '/dashboard.php'
    ],

    [
        'label' => 'Manajemen Admin',
        'icon' => '♙',
        'href' => 'admin.php',
        'file' => $folderAdmin . '/admin.php'
    ],

        [
        'label' => 'Data Siswa',
        'icon' => '♙',
        'href' => 'siswa.php',
        'file' => $folderAdmin . '/siswa.php'
    ],

    [
        'label' => 'Data Guru',
        'icon' => '♟',
        'href' => 'guru.php',
        'file' => $folderAdmin . '/guru.php'
    ],

    [
        'label' => 'Kategori Buku',
        'icon' => '▤',
        'href' => 'kategori.php',
        'file' => $folderAdmin . '/kategori.php'
    ],

    [
        'label' => 'Data Buku',
        'icon' => '▣',
        'href' => 'buku.php',
        'file' => $folderAdmin . '/buku.php'
    ],

    [
        'label' => 'Rak Buku',
        'icon' => '▥',
        'href' => 'rak.php',
        'file' => $folderAdmin . '/rak.php'
    ],

    [
        'label' => 'Peminjaman',
        'icon' => '↗',
        'href' => 'peminjaman.php',
        'file' => $folderAdmin . '/peminjaman.php'
    ],

    [
        'label' => 'Pengembalian',
        'icon' => '↙',
        'href' => 'pengembalian.php',
        'file' => $folderAdmin . '/pengembalian.php'
    ],

    [
        'label' => 'Stock Opname',
        'icon' => '✓',
        'href' => 'stock_opname.php',
        'file' => $folderAdmin . '/stock_opname.php'
    ],

    [
        'label' => 'Laporan',
        'icon' => '▧',
        'href' => 'laporan.php',
        'file' => $folderAdmin . '/laporan.php'
    ],

    [
        'label' => 'Kunjungan Siswa',
        'icon' => '♧',
        'href' => 'kunjungan.php',
        'file' => $folderAdmin . '/kunjungan.php'
    ],

];

// =====================================================
// 4. TOKEN CSRF LOGOUT
// =====================================================

if (
    !isset($_SESSION['csrf_logout']) ||
    !is_string($_SESSION['csrf_logout']) ||
    $_SESSION['csrf_logout'] === ''
) {
    $_SESSION['csrf_logout'] = bin2hex(
        random_bytes(32)
    );
}

?>

<!-- ===================================================
     SIDEBAR
=================================================== -->

<aside class="admin-sidebar" id="adminSidebar">

    <!-- BRAND -->
    <a href="dashboard.php" class="sidebar-brand">

        <span class="sidebar-brand-logo">

            <img
                src="../assets/images/logo-perpustakaan.png"
                alt="Logo Perpustakaan SMPN 1 Trangkil"
                width="44"
                height="44"
            >

        </span>

        <span class="sidebar-brand-text">

            <strong>Perpustakaan</strong>

            <small>SMPN 1 Trangkil</small>

        </span>

    </a>


    <!-- LABEL MENU -->
    <div class="sidebar-section-label">
        MENU UTAMA
    </div>


    <!-- NAVIGASI -->
    <nav
        class="sidebar-nav"
        aria-label="Navigasi Admin"
    >

        <?php foreach ($menuSidebar as $item): ?>

            <?php

            // Memeriksa ketersediaan file.
            $tersedia = is_file($item['file']);

            // Menentukan menu aktif.
            $namaFileMenu = basename($item['href']);

            $aktif = (
                $pathSaatIni === $namaFileMenu
                ||
                (
                    $pathSaatIni === 'eksemplar.php'
                    && $namaFileMenu === 'buku.php'
                )
            );

            ?>

            <?php if ($tersedia): ?>

                <a
                    href="<?= $escapeSidebar($item['href']) ?>"
                    class="sidebar-link <?= $aktif ? 'active' : '' ?>"
                    <?= $aktif ? 'aria-current="page"' : '' ?>
                >

                    <span
                        class="sidebar-icon"
                        aria-hidden="true"
                    >
                        <?= $escapeSidebar($item['icon']) ?>
                    </span>

                    <span class="sidebar-link-label">
                        <?= $escapeSidebar($item['label']) ?>
                    </span>

                </a>

            <?php else: ?>

                <span
                    class="sidebar-link disabled"
                    aria-disabled="true"
                    title="Halaman belum tersedia"
                >

                    <span
                        class="sidebar-icon"
                        aria-hidden="true"
                    >
                        <?= $escapeSidebar($item['icon']) ?>
                    </span>

                    <span class="sidebar-link-label">

                        <?= $escapeSidebar($item['label']) ?>

                        <small>Belum tersedia</small>

                    </span>

                </span>

            <?php endif; ?>

        <?php endforeach; ?>

    </nav>


    <!-- =================================================
         FOOTER SIDEBAR
    ================================================== -->

    <div class="sidebar-footer">

        <!-- INFORMASI ADMIN -->
        <div class="sidebar-admin">

            <div
                class="admin-avatar"
                aria-hidden="true"
            >

                <?= $escapeSidebar(
                    function_exists('mb_substr')
                        ? mb_strtoupper(
                            mb_substr(
                                (string) $namaAdminSidebar,
                                0,
                                1,
                                'UTF-8'
                            ),
                            'UTF-8'
                        )
                        : strtoupper(
                            substr(
                                (string) $namaAdminSidebar,
                                0,
                                1
                            )
                        )
                ) ?>

            </div>

            <div class="sidebar-admin-info">

                <strong>
                    <?= $escapeSidebar($namaAdminSidebar) ?>
                </strong>

                <small>
                    <?= $escapeSidebar($jenisAdminSidebar) ?>
                </small>

            </div>

        </div>


        <!-- LOGOUT -->
        <form
            method="POST"
            action="logout.php"
        >

            <input
                type="hidden"
                name="csrf_logout"
                value="<?= $escapeSidebar($_SESSION['csrf_logout']) ?>"
            >

            <button
                type="submit"
                class="sidebar-logout"
            >

                <span aria-hidden="true">⇥</span>

                Keluar

            </button>

        </form>

    </div>

</aside>
