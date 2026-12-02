<?php
require_once __DIR__ . '/config/koneksi.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Koneksi PDO tidak tersedia. Periksa config/koneksi.php.');
}

/**
 * Mengamankan nilai sebelum ditampilkan ke dalam HTML.
 */
function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Mengambil parameter integer positif dari URL.
 */
function getPositiveInt($value, int $default = 0): int
{
    if (!is_scalar($value)) {
        return $default;
    }

    $validated = filter_var($value, FILTER_VALIDATE_INT);

    return ($validated !== false && $validated > 0)
        ? (int) $validated
        : $default;
}

/**
 * Membuat URL navigasi dengan mempertahankan kata kunci dan filter aktif.
 */
function queryLink(array $currentParams, array $changes = []): string
{
    $params = array_merge($currentParams, $changes);

    foreach ($params as $key => $value) {
        if (
            $value === ''
            || ($key === 'halaman' && (string) $value === '1')
            || ($key === 'status' && $value === 'semua')
        ) {
            unset($params[$key]);
        }
    }

    return 'index.php' . ($params ? '?' . http_build_query($params) : '');
}

/**
 * Menampilkan ilustrasi pengganti apabila sampul buku tidak tersedia.
 */
function renderCoverPlaceholder(): void
{
    ?>
    <div class="cover-placeholder" hidden>
        <svg viewBox="0 0 64 64" fill="none" aria-hidden="true">
            <path
                d="M10 13c9-3 17-1 22 4v35c-5-5-13-7-22-4V13Z"
                stroke="currentColor"
                stroke-width="3"
                stroke-linejoin="round"
            />
            <path
                d="M54 13c-9-3-17-1-22 4v35c5-5 13-7 22-4V13Z"
                stroke="currentColor"
                stroke-width="3"
                stroke-linejoin="round"
            />
        </svg>
        <span>SAMPUL BUKU</span>
    </div>
    <?php
}

// -----------------------------------------------------------------------------
// Parameter pencarian dan filter
// -----------------------------------------------------------------------------
$qInput = $_GET['q'] ?? '';
$q = is_scalar($qInput) ? trim((string) $qInput) : '';

$kategoriId = getPositiveInt($_GET['kategori'] ?? '', 0);

$statusInput = $_GET['status'] ?? 'semua';
$status = is_scalar($statusInput) ? (string) $statusInput : 'semua';

if (!in_array($status, ['semua', 'tersedia'], true)) {
    $status = 'semua';
}

$page = getPositiveInt($_GET['halaman'] ?? 1, 1);
$perPage = 12;
$offset = ($page - 1) * $perPage;

// -----------------------------------------------------------------------------
// Data awal untuk tampilan
// -----------------------------------------------------------------------------
$error = '';
$kategoriList = [];
$bukuList = [];
$totalHasil = 0;
$totalHalaman = 1;

try {
    // Daftar kategori untuk pilihan filter.
    $kategoriList = $pdo->query(
        'SELECT id_kategori, nama_kategori
         FROM kategori
         ORDER BY nama_kategori ASC'
    )->fetchAll(PDO::FETCH_ASSOC);


    // Menyusun kondisi pencarian secara dinamis.
    $where = [];
    $params = [];

    if ($q !== '') {
        $where[] = '(
            b.judul_buku LIKE :q_judul
            OR b.pengarang LIKE :q_pengarang
            OR b.penerbit LIKE :q_penerbit
            OR b.isbn LIKE :q_isbn
        )';

        $keyword = '%' . $q . '%';
        $params[':q_judul'] = $keyword;
        $params[':q_pengarang'] = $keyword;
        $params[':q_penerbit'] = $keyword;
        $params[':q_isbn'] = $keyword;
    }

    if ($kategoriId > 0) {
        $where[] = 'b.id_kategori = :kategori';
        $params[':kategori'] = $kategoriId;
    }

    if ($status === 'tersedia') {
        $where[] = "EXISTS (
            SELECT 1
            FROM eksemplar AS e_filter
            WHERE e_filter.id_buku = b.id_buku
              AND e_filter.status_ketersediaan = 'tersedia'
        )";
    }

    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    // Menghitung jumlah judul yang sesuai dengan pencarian dan filter.
    $countStmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM buku AS b' . $whereSql
    );
    $countStmt->execute($params);
    $totalHasil = (int) $countStmt->fetchColumn();

    $totalHalaman = max(1, (int) ceil($totalHasil / $perPage));

    // Memastikan nomor halaman tidak melebihi jumlah halaman yang tersedia.
    if ($page > $totalHalaman) {
        $page = $totalHalaman;
        $offset = ($page - 1) * $perPage;
    }

    // Mengambil data buku, jumlah eksemplar, ketersediaan, dan riwayat peminjaman.
    $sql = '
        SELECT
            b.id_buku,
            b.isbn,
            b.judul_buku,
            b.pengarang,
            b.penerbit,
            b.tahun_terbit,
            b.foto_buku,
            k.nama_kategori,
            (
                SELECT COUNT(*)
                FROM eksemplar AS e
                WHERE e.id_buku = b.id_buku
            ) AS total_eksemplar,
            (
                SELECT COUNT(*)
                FROM eksemplar AS e
                WHERE e.id_buku = b.id_buku
                  AND e.status_ketersediaan = \'tersedia\'
            ) AS jumlah_tersedia,
            (
                SELECT COUNT(*)
                FROM detail_peminjaman AS dp
                INNER JOIN peminjaman AS p
                    ON p.id_peminjaman = dp.id_peminjaman
                INNER JOIN eksemplar AS e_pinjam
                    ON e_pinjam.id_eksemplar = dp.id_eksemplar
                WHERE e_pinjam.id_buku = b.id_buku
            ) AS jumlah_peminjaman
        FROM buku AS b
        LEFT JOIN kategori AS k
            ON k.id_kategori = b.id_kategori
        ' . $whereSql . '
        ORDER BY jumlah_peminjaman DESC, b.judul_buku ASC
        LIMIT :limit OFFSET :offset';

    $stmt = $pdo->prepare($sql);

    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value);
    }

    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $bukuList = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Kesalahan OPAC index: ' . $e->getMessage());
    $error = 'Katalog belum dapat ditampilkan. Periksa koneksi dan struktur tabel database.';
}

// Parameter yang dipertahankan ketika pengguna berpindah halaman.
$paginationParams = [
    'q' => $q,
    'kategori' => $kategoriId > 0 ? (string) $kategoriId : '',
    'status' => $status,
    'halaman' => (string) $page,
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta
        name="description"
        content="Katalog buku perpustakaan SMPN 1 Trangkil. Cari judul buku, pengarang, dan informasi ketersediaan koleksi."
    >
    <title>Katalog Buku | Perpustakaan SMPN 1 Trangkil</title>
    <link rel="stylesheet" href="assets/css/opac.css?v=20261203-fix-layout-2">
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <a
                class="brand"
                href="index.php"
                aria-label="Katalog Perpustakaan SMPN 1 Trangkil"
            >
                <span class="brand-logo-wrap">
                    <img
                        src="assets/images/logo-perpustakaan.png"
                        alt="Logo Perpustakaan SMPN 1 Trangkil"
                        class="brand-logo"
                        width="46"
                        height="46"
                    >
                </span>

                <span class="brand-text">
                    <span class="brand-name">Perpustakaan SMPN 1 Trangkil</span>
                    <span class="brand-sub">Katalog buku digital · OPAC</span>
                </span>
            </a>

            <div class="header-label">Layanan pencarian koleksi perpustakaan</div>
        </div>
    </header>

    <section class="hero">
        <div class="hero-inner">
            <span class="eyebrow">ONLINE PUBLIC ACCESS CATALOG</span>
            <h1>Temukan buku yang ingin kamu baca.</h1>
            <p>
                Telusuri koleksi perpustakaan SMPN 1 Trangkil dengan mudah melalui
                ponsel maupun komputer. Cari judul, pengarang, atau kategori buku
                dan periksa ketersediaannya.
            </p>
        </div>
    </section>

    <div class="search-wrap">
        <div class="search-panel">
            <form method="get" action="index.php" class="search-form">
                <div class="field">
                    <label for="q">Kata kunci</label>
                    <input
                        type="search"
                        id="q"
                        name="q"
                        value="<?= h($q) ?>"
                        placeholder="Judul, pengarang, penerbit, atau ISBN"
                    >
                </div>

                <div class="field">
                    <label for="kategori">Kategori buku</label>
                    <select id="kategori" name="kategori">
                        <option value="">Semua kategori</option>
                        <?php foreach ($kategoriList as $kategori): ?>
                            <option
                                value="<?= (int) $kategori['id_kategori'] ?>"
                                <?= $kategoriId === (int) $kategori['id_kategori'] ? 'selected' : '' ?>
                            >
                                <?= h($kategori['nama_kategori']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="status">Ketersediaan</label>
                    <select id="status" name="status">
                        <option value="semua" <?= $status === 'semua' ? 'selected' : '' ?>>
                            Semua buku
                        </option>
                        <option value="tersedia" <?= $status === 'tersedia' ? 'selected' : '' ?>>
                            Tersedia untuk dipinjam
                        </option>
                    </select>
                </div>

                <div class="search-actions">
                    <button class="btn" type="submit">⌕ Cari Buku</button>
                    <a class="btn btn-reset" href="index.php">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <main class="page-content">
        <?php if ($error !== ''): ?>
            <div class="alert" role="alert">
                <?= h($error) ?>
            </div>
        <?php else: ?>
            <section aria-labelledby="catalog-title">
                <div class="section-head">
                    <div>
                        <h2 id="catalog-title">Jelajahi Koleksi Buku</h2>
                        <p>
                            Buku yang paling sering dipinjam ditampilkan terlebih dahulu
                            berdasarkan riwayat transaksi.
                        </p>
                    </div>

                    <div class="result-count">
                        Menampilkan <?= number_format(count($bukuList)) ?>
                        dari <?= number_format($totalHasil) ?> judul
                    </div>
                </div>

                <div class="book-grid">
                    <?php if (!$bukuList): ?>
                        <div class="empty">
                            <strong>Buku tidak ditemukan</strong>
                            <p>Coba kata kunci lain atau ubah filter kategori dan ketersediaan.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($bukuList as $indexBuku => $buku): ?>
                            <?php
                            $tersedia = (int) $buku['jumlah_tersedia'];
                            $jumlahPeminjaman = (int) ($buku['jumlah_peminjaman'] ?? 0);
                            $peringkatBuku = $offset + $indexBuku + 1;
                            $foto = trim((string) ($buku['foto_buku'] ?? ''));
                            $detailUrl = 'detail_buku.php?id=' . (int) $buku['id_buku'];
                            $modalUrl = 'popup_detail_buku.php?id=' . (int) $buku['id_buku'];
                            ?>

                            <article class="book-card">
                                <a
                                    class="cover js-book-modal"
                                    href="<?= h($detailUrl) ?>"
                                    data-book-modal="<?= h($modalUrl) ?>"
                                    aria-haspopup="dialog"
                                    aria-label="Lihat detail <?= h($buku['judul_buku']) ?>"
                                >
                                    <?php if ($foto !== ''): ?>
                                        <img
                                            src="<?= h($foto) ?>"
                                            alt="Sampul <?= h($buku['judul_buku']) ?>"
                                            loading="lazy"
                                            onerror="this.hidden=true; this.nextElementSibling.hidden=false;"
                                        >
                                        <?php renderCoverPlaceholder(); ?>
                                    <?php else: ?>
                                        <div class="cover-placeholder">
                                            <svg viewBox="0 0 64 64" fill="none" aria-hidden="true">
                                                <path
                                                    d="M10 13c9-3 17-1 22 4v35c-5-5-13-7-22-4V13Z"
                                                    stroke="currentColor"
                                                    stroke-width="3"
                                                    stroke-linejoin="round"
                                                />
                                                <path
                                                    d="M54 13c-9-3-17-1-22 4v35c5-5 13-7 22-4V13Z"
                                                    stroke="currentColor"
                                                    stroke-width="3"
                                                    stroke-linejoin="round"
                                                />
                                            </svg>
                                            <span>SAMPUL BUKU</span>
                                        </div>
                                    <?php endif; ?>
                                </a>

                                <div class="book-info">
                                    <div class="book-card-labels">
                                        <div class="category">
                                            <?= h($buku['nama_kategori'] ?: 'Tanpa kategori') ?>
                                        </div>

                                        <?php if ($jumlahPeminjaman > 0 && $peringkatBuku <= 3): ?>
                                            <span class="popular-badge">
                                                #<?= $peringkatBuku ?> Terpopuler
                                            </span>
                                        <?php endif; ?>
                                    </div>

                                    <a
                                        class="book-title js-book-modal"
                                        href="<?= h($detailUrl) ?>"
                                        data-book-modal="<?= h($modalUrl) ?>"
                                        aria-haspopup="dialog"
                                    >
                                        <?= h($buku['judul_buku']) ?>
                                    </a>

                                    <div class="book-author">
                                        <?= h($buku['pengarang'] ?: 'Pengarang tidak dicantumkan') ?>
                                    </div>

                                    <div class="book-meta">
                                        <?= !empty($buku['tahun_terbit'])
                                            ? 'Tahun ' . h($buku['tahun_terbit']) . ' · '
                                            : '' ?>
                                        <?= number_format((int) $buku['total_eksemplar']) ?> eksemplar ·
                                        <?= number_format($jumlahPeminjaman) ?> kali dipinjam
                                    </div>

                                    <span class="availability <?= $tersedia > 0 ? 'available' : 'unavailable' ?>">
                                        <?= $tersedia > 0
                                            ? '● ' . number_format($tersedia) . ' tersedia'
                                            : '● Tidak tersedia' ?>
                                    </span>

                                    <div class="book-link">
                                        <a
                                            class="js-book-modal"
                                            href="<?= h($detailUrl) ?>"
                                            data-book-modal="<?= h($modalUrl) ?>"
                                            aria-haspopup="dialog"
                                        >
                                            Lihat Detail Buku →
                                        </a>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <?php if ($totalHalaman > 1): ?>
                    <nav class="pagination" aria-label="Navigasi halaman katalog">
                        <?php if ($page > 1): ?>
                            <a href="<?= h(queryLink($paginationParams, ['halaman' => $page - 1])) ?>">
                                ‹ Sebelumnya
                            </a>
                        <?php endif; ?>

                        <?php
                        $awalPage = max(1, $page - 2);
                        $akhirPage = min($totalHalaman, $page + 2);
                        ?>

                        <?php for ($nomorPage = $awalPage; $nomorPage <= $akhirPage; $nomorPage++): ?>
                            <?php if ($nomorPage === $page): ?>
                                <span class="current" aria-current="page">
                                    <?= $nomorPage ?>
                                </span>
                            <?php else: ?>
                                <a href="<?= h(queryLink($paginationParams, ['halaman' => $nomorPage])) ?>">
                                    <?= $nomorPage ?>
                                </a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($page < $totalHalaman): ?>
                            <a href="<?= h(queryLink($paginationParams, ['halaman' => $page + 1])) ?>">
                                Berikutnya ›
                            </a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>

    <footer class="site-footer">
        <div class="footer-inner">
            <span>© <?= date('Y') ?> Perpustakaan SMPN 1 Trangkil</span>
            <span>Katalog OPAC · Akses publik</span>
        </div>
    </footer>

    <!-- Popup Detail Buku OPAC -->
    <div
        class="book-modal"
        id="bookDetailModal"
        aria-hidden="true"
    >
        <button
            type="button"
            class="book-modal-backdrop"
            data-modal-close
            tabindex="-1"
            aria-label="Tutup popup detail buku"
        ></button>

        <section
            class="book-modal-dialog"
            role="dialog"
            aria-modal="true"
            aria-label="Informasi detail buku"
            tabindex="-1"
        >
            <button
                type="button"
                class="book-modal-close"
                data-modal-close
                aria-label="Tutup detail buku"
            >
                &times;
            </button>

            <div
                class="book-modal-content"
                id="bookDetailModalContent"
                aria-live="polite"
                aria-busy="false"
            >
                <div class="modal-loading" role="status">
                    Memuat informasi buku...
                </div>
            </div>
        </section>
    </div>

    <script>
    (() => {
        'use strict';

        const modal = document.getElementById('bookDetailModal');
        const dialog = modal.querySelector('.book-modal-dialog');
        const content = document.getElementById('bookDetailModalContent');
        const closeButtons = modal.querySelectorAll('[data-modal-close]');

        let lastFocusedElement = null;
        let activeController = null;

        function setLoading(isLoading) {
            content.setAttribute('aria-busy', isLoading ? 'true' : 'false');
        }

        async function loadModalContent(url) {
            if (activeController) {
                activeController.abort();
            }

            const controller = new AbortController();
            activeController = controller;
            setLoading(true);

            content.innerHTML = `
                <div class="modal-loading" role="status">
                    Memuat informasi buku...
                </div>
            `;

            try {
                const response = await fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    signal: controller.signal
                });

                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                const html = await response.text();

                if (controller.signal.aborted) {
                    return;
                }

                content.innerHTML = html;
            } catch (error) {
                if (error.name === 'AbortError') {
                    return;
                }

                content.innerHTML = `
                    <div class="modal-message modal-message-error" role="alert">
                        Informasi buku belum dapat dimuat. Silakan coba kembali.
                    </div>
                `;
            } finally {
                if (activeController === controller) {
                    setLoading(false);
                    activeController = null;
                }
            }
        }

        function openModal(url, trigger) {
            lastFocusedElement = trigger;
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('modal-open');
            closeButtons[1].focus();
            loadModalContent(url);
        }

        function closeModal() {
            if (!modal.classList.contains('is-open')) {
                return;
            }

            modal.classList.remove('is-open');
            modal.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('modal-open');

            if (activeController) {
                activeController.abort();
                activeController = null;
            }

            setLoading(false);

            if (lastFocusedElement && document.contains(lastFocusedElement)) {
                lastFocusedElement.focus();
            }
        }

        document.addEventListener('click', (event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }

            const detailLink = target.closest('[data-book-modal]');
            if (detailLink) {
                event.preventDefault();
                openModal(detailLink.dataset.bookModal, detailLink);
                return;
            }

            const pageLink = target.closest('[data-modal-page]');
            if (pageLink && modal.classList.contains('is-open')) {
                event.preventDefault();
                loadModalContent(pageLink.href);
                return;
            }

            if (target.closest('[data-modal-close]')) {
                closeModal();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (!modal.classList.contains('is-open')) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                closeModal();
                return;
            }

            if (event.key === 'Tab') {
                const focusable = Array.from(
                    dialog.querySelectorAll(
                        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
                    )
                ).filter((element) => element.getClientRects().length > 0);

                if (focusable.length === 0) {
                    event.preventDefault();
                    dialog.focus();
                    return;
                }

                const first = focusable[0];
                const last = focusable[focusable.length - 1];

                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
        });
    })();
    </script>

</body>
</html>
