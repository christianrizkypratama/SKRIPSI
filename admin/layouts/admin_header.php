
<?php
/**
 * ADMIN HEADER
 * Kerangka utama seluruh halaman administrasi.
 */

// =====================================================
// 1. ROOT PROJECT
// =====================================================

$projectRoot = dirname(__DIR__, 2);

// =====================================================
// 2. SESSION
// =====================================================

require_once $projectRoot . '/config/session.php';

// =====================================================
// 3. FUNGSI HTML
// =====================================================

if (!function_exists('h')) {
    function h($value)
    {
        return htmlspecialchars(
            (string) $value,
            ENT_QUOTES,
            'UTF-8'
        );
    }
}

// =====================================================
// 4. PENGATURAN HALAMAN
// =====================================================

$pageTitle = $pageTitle ?? 'Halaman Admin';

$pageSubtitle = $pageSubtitle
    ?? 'Sistem Informasi Perpustakaan SMPN 1 Trangkil';

$pageCss = isset($pageCss)
    ? basename((string) $pageCss)
    : '';

$pageContentClass = trim(
    (string) ($pageContentClass ?? '')
);

$pageMainClass = trim(
    (string) ($pageMainClass ?? '')
);

$adminMainClasses = trim(
    'admin-main admin-main-wrap ' . $pageMainClass
);

$adminContentClasses = trim(
    'admin-content ' . $pageContentClass
);

// =====================================================
// 5. LOKASI CSS
// =====================================================

$cssDirectory = $projectRoot . '/assets/css/';
$cssUrl = '../assets/css/';

$cssVersion = '20261130-7';

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <meta name="theme-color" content="#211d1a">

    <title>
        <?= h($pageTitle) ?> - Perpustakaan SMPN 1 Trangkil
    </title>

    <!-- CSS LAYOUT UTAMA -->
    <?php if (is_file($cssDirectory . 'admin-layouts.css')): ?>

        <link
            rel="stylesheet"
            href="<?= h($cssUrl) ?>admin-layouts.css?v=<?= $cssVersion ?>"
        >

    <?php endif; ?>

    <!-- CSS SIDEBAR -->
    <?php if (is_file($cssDirectory . 'sidebar.css')): ?>

        <link
            rel="stylesheet"
            href="<?= h($cssUrl) ?>sidebar.css?v=<?= $cssVersion ?>"
        >

    <?php endif; ?>

    <!-- CSS TOPBAR -->
    <?php if (is_file($cssDirectory . 'topbar.css')): ?>

        <link
            rel="stylesheet"
            href="<?= h($cssUrl) ?>topbar.css?v=<?= $cssVersion ?>"
        >

    <?php endif; ?>

    <!-- CSS KHUSUS HALAMAN -->
    <?php if (
        $pageCss !== '' &&
        is_file($cssDirectory . $pageCss)
    ): ?>

        <link
            rel="stylesheet"
            href="<?= h($cssUrl . $pageCss) ?>?v=<?= $cssVersion ?>"
        >

    <?php endif; ?>

</head>

<body class="admin-body">

<div class="admin-shell">

    <!-- SIDEBAR -->
    <?php require __DIR__ . '/sidebar.php'; ?>

    <!-- OVERLAY -->
    <div
        class="sidebar-overlay"
        id="sidebarOverlay"
        aria-hidden="true"
    ></div>

    <!-- AREA UTAMA -->
    <div class="<?= h($adminMainClasses) ?>">

        <!-- TOPBAR -->
        <?php require __DIR__ . '/topbar.php'; ?>

        <!-- KONTEN -->
        <main
            class="<?= h($adminContentClasses) ?>"
            id="mainContent"
        >
