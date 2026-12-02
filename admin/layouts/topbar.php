<?php

$pageTitle = $pageTitle ?? 'Halaman Admin';

$pageSubtitle = $pageSubtitle
    ?? 'Sistem Informasi Perpustakaan SMPN 1 Trangkil';

?>

<header class="admin-topbar">

    <div class="topbar-left">

        <!-- Tombol Sidebar Mobile -->
        <button
            type="button"
            class="sidebar-toggle"
            id="sidebarToggle"
            aria-label="Buka navigasi"
            aria-controls="adminSidebar"
            aria-expanded="false">

            <span></span>
            <span></span>
            <span></span>

        </button>

        <!-- Judul Halaman -->
        <div class="topbar-heading">

            <h1>
                <?= h($pageTitle) ?>
            </h1>

            <p>
                <?= h($pageSubtitle) ?>
            </p>

        </div>

    </div>

    <!-- Tombol OPAC -->
    <a
        href="../index.php"
        class="topbar-opac-link"
        target="_blank"
        rel="noopener">

        Buka Katalog OPAC

        <span aria-hidden="true">↗</span>

    </a>

</header>