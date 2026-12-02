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
 * Mengubah status eksemplar menjadi label dan kelas CSS.
 */
function statusEksemplar($status): array
{
    $key = strtolower(trim((string) ($status ?? '')));

    $statusMap = [
        'tersedia' => [
            'label' => 'Tersedia',
            'class' => 'status-tersedia',
        ],
        'dipinjam' => [
            'label' => 'Sedang dipinjam',
            'class' => 'status-dipinjam',
        ],
        'rusak' => [
            'label' => 'Rusak',
            'class' => 'status-rusak',
        ],
        'hilang' => [
            'label' => 'Hilang',
            'class' => 'status-hilang',
        ],
    ];

    return $statusMap[$key] ?? [
        'label' => $key !== ''
            ? ucwords(str_replace('_', ' ', $key))
            : 'Tidak diketahui',
        'class' => 'status-lain',
    ];
}

/**
 * Membentuk URL pagination untuk daftar eksemplar.
 */
function urlHalamanEksemplar(int $idBuku, int $halaman): string
{
    return 'detail_buku.php?' . http_build_query([
        'id' => $idBuku,
        'eksemplar_page' => $halaman,
    ]);
}

/*
|--------------------------------------------------------------------------
| Parameter halaman
|--------------------------------------------------------------------------
*/

$idBuku = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

$halamanEksemplar = filter_var(
    $_GET['eksemplar_page'] ?? 1,
    FILTER_VALIDATE_INT
);

if ($halamanEksemplar === false || $halamanEksemplar < 1) {
    $halamanEksemplar = 1;
}

$perPageEksemplar = 8;
$offsetEksemplar = ($halamanEksemplar - 1) * $perPageEksemplar;

/*
|--------------------------------------------------------------------------
| Inisialisasi data
|--------------------------------------------------------------------------
*/

$pesanError = '';
$buku = null;
$eksemplar = [];

$totalEksemplar = 0;
$totalTersedia = 0;
$totalHalamanEksemplar = 1;

if ($idBuku === false || $idBuku === null || $idBuku < 1) {
    http_response_code(400);
    $pesanError = 'ID buku tidak valid.';
} else {
    try {
        /*
         * Mengambil informasi utama buku.
         */
        $stmtBuku = $pdo->prepare(
            'SELECT
                b.id_buku,
                b.isbn,
                b.judul_buku,
                b.pengarang,
                b.penerbit,
                b.tahun_terbit,
                b.deskripsi,
                b.foto_buku,
                k.nama_kategori,
                r.nama_rak,
                r.lokasi_rak,
                (
                    SELECT COUNT(*)
                    FROM detail_peminjaman dp
                    INNER JOIN peminjaman p
                        ON p.id_peminjaman = dp.id_peminjaman
                    INNER JOIN eksemplar e_pinjam
                        ON e_pinjam.id_eksemplar = dp.id_eksemplar
                    WHERE e_pinjam.id_buku = b.id_buku
                ) AS jumlah_peminjaman
            FROM buku b
            LEFT JOIN kategori k
                ON k.id_kategori = b.id_kategori
            LEFT JOIN rak r
                ON r.id_rak = b.id_rak
            WHERE b.id_buku = ?
            LIMIT 1'
        );

        $stmtBuku->execute([(int) $idBuku]);
        $buku = $stmtBuku->fetch(PDO::FETCH_ASSOC);

        if (!$buku) {
            http_response_code(404);
            $pesanError = 'Buku tidak ditemukan di katalog.';
        } else {
            /*
             * Mengambil jumlah seluruh eksemplar dan jumlah yang tersedia.
             * Perhitungan dilakukan terpisah dari pagination agar ringkasan
             * tetap menunjukkan jumlah keseluruhan data.
             */
            $stmtRingkasan = $pdo->prepare(
                "SELECT
                    COUNT(*) AS total_eksemplar,
                    COALESCE(
                        SUM(
                            CASE
                                WHEN LOWER(TRIM(status_ketersediaan)) = 'tersedia'
                                THEN 1
                                ELSE 0
                            END
                        ),
                        0
                    ) AS total_tersedia
                FROM eksemplar
                WHERE id_buku = ?"
            );

            $stmtRingkasan->execute([(int) $idBuku]);
            $ringkasan = $stmtRingkasan->fetch(PDO::FETCH_ASSOC);

            $totalEksemplar = (int) ($ringkasan['total_eksemplar'] ?? 0);
            $totalTersedia = (int) ($ringkasan['total_tersedia'] ?? 0);

            $totalHalamanEksemplar = max(
                1,
                (int) ceil($totalEksemplar / $perPageEksemplar)
            );

            if ($halamanEksemplar > $totalHalamanEksemplar) {
                $halamanEksemplar = $totalHalamanEksemplar;
            }

            $offsetEksemplar = ($halamanEksemplar - 1) * $perPageEksemplar;

            /*
             * Mengambil maksimal delapan eksemplar pada setiap halaman.
             */
            $stmtEksemplar = $pdo->prepare(
                'SELECT
                    nomor_induk_buku,
                    status_ketersediaan,
                    kondisi_fisik
                FROM eksemplar
                WHERE id_buku = :id_buku
                ORDER BY nomor_induk_buku ASC
                LIMIT :batas OFFSET :offset'
            );

            $stmtEksemplar->bindValue(
                ':id_buku',
                (int) $idBuku,
                PDO::PARAM_INT
            );
            $stmtEksemplar->bindValue(
                ':batas',
                $perPageEksemplar,
                PDO::PARAM_INT
            );
            $stmtEksemplar->bindValue(
                ':offset',
                $offsetEksemplar,
                PDO::PARAM_INT
            );

            $stmtEksemplar->execute();
            $eksemplar = $stmtEksemplar->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        error_log('Kesalahan detail OPAC: ' . $e->getMessage());

        http_response_code(500);
        $pesanError = 'Detail buku belum dapat ditampilkan. Periksa koneksi dan struktur database.';

        $buku = null;
        $eksemplar = [];
        $totalEksemplar = 0;
        $totalTersedia = 0;
    }
}

/*
|--------------------------------------------------------------------------
| Data turunan untuk tampilan
|--------------------------------------------------------------------------
*/

$jumlahPeminjaman = (int) ($buku['jumlah_peminjaman'] ?? 0);
$fotoBuku = trim((string) ($buku['foto_buku'] ?? ''));

$kelasKetersediaan = $totalTersedia > 0
    ? 'available'
    : 'unavailable';

if ($totalEksemplar === 0) {
    $teksKetersediaan = 'Belum memiliki eksemplar fisik';
} elseif ($totalTersedia > 0) {
    $teksKetersediaan = number_format($totalTersedia)
        . ' dari '
        . number_format($totalEksemplar)
        . ' eksemplar tersedia';
} else {
    $teksKetersediaan = 'Tidak ada eksemplar tersedia saat ini';
}

$rentangAwal = $totalEksemplar > 0
    ? $offsetEksemplar + 1
    : 0;

$rentangAkhir = min(
    $offsetEksemplar + count($eksemplar),
    $totalEksemplar
);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <meta
        name="description"
        content="<?= $buku
            ? 'Informasi detail, ketersediaan, dan lokasi ' . h($buku['judul_buku']) . ' di Perpustakaan SMPN 1 Trangkil.'
            : 'Detail katalog buku Perpustakaan SMPN 1 Trangkil.' ?>"
    >

    <title>
        <?= $buku ? h($buku['judul_buku']) . ' | ' : '' ?>
        Detail Buku Perpustakaan
    </title>

    <link
        rel="stylesheet"
        href="assets/css/detail_buku.css?v=20261203-eksemplar-grid-1"
    >
</head>

<body>
    <header class="site-header">
        <div class="header-inner">
            <a
                class="brand"
                href="index.php"
                aria-label="Kembali ke katalog Perpustakaan SMPN 1 Trangkil"
            >
                <span class="brand-logo-wrap">
                    <img
                        src="assets/images/logo-perpustakaan.png"
                        alt="Logo Perpustakaan SMPN 1 Trangkil"
                        class="brand-logo"
                        width="48"
                        height="48"
                    >
                </span>

                <span class="brand-text">
                    <span class="brand-name">Perpustakaan SMPN 1 Trangkil</span>
                    <span class="brand-sub">Katalog buku digital · OPAC</span>
                </span>
            </a>

            <span class="header-label">
                Informasi koleksi perpustakaan
            </span>
        </div>
    </header>

    <main class="page">
        <a class="back" href="index.php">
            <span aria-hidden="true">←</span>
            Kembali ke katalog
        </a>

        <?php if ($pesanError !== ''): ?>
            <div class="error" role="alert">
                <?= h($pesanError) ?>
            </div>

        <?php elseif ($buku): ?>
            <article class="detail-card">
                <section
                    class="book-layout"
                    aria-labelledby="book-title"
                >
                    <div class="cover">
                        <?php if ($fotoBuku !== ''): ?>
                            <img
                                src="<?= h($fotoBuku) ?>"
                                alt="Sampul <?= h($buku['judul_buku']) ?>"
                                onerror="this.hidden=true;this.nextElementSibling.hidden=false"
                            >

                            <div class="placeholder" hidden>
                                <span class="placeholder-icon" aria-hidden="true">▤</span>
                                <span>Sampul buku tidak tersedia</span>
                            </div>
                        <?php else: ?>
                            <div class="placeholder">
                                <span class="placeholder-icon" aria-hidden="true">▤</span>
                                <span>Sampul buku tidak tersedia</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="book-summary">
                        <div class="book-labels">
                            <span class="category">
                                <?= h($buku['nama_kategori'] ?: 'Tanpa kategori') ?>
                            </span>

                            <span class="loan-count">
                                <?= number_format($jumlahPeminjaman) ?> kali dipinjam
                            </span>
                        </div>

                        <h1 class="title" id="book-title">
                            <?= h($buku['judul_buku']) ?>
                        </h1>

                        <p class="author">
                            Oleh <?= h($buku['pengarang'] ?: 'Pengarang tidak dicantumkan') ?>
                        </p>

                        <span class="availability <?= h($kelasKetersediaan) ?>">
                            <?= h($teksKetersediaan) ?>
                        </span>

                        <div class="facts" aria-label="Informasi buku">
                            <div class="fact">
                                <div class="fact-label">Penerbit</div>
                                <div class="fact-value">
                                    <?= h($buku['penerbit'] ?: '-') ?>
                                </div>
                            </div>

                            <div class="fact">
                                <div class="fact-label">Tahun terbit</div>
                                <div class="fact-value">
                                    <?= h($buku['tahun_terbit'] ?: '-') ?>
                                </div>
                            </div>

                            <div class="fact">
                                <div class="fact-label">ISBN</div>
                                <div class="fact-value">
                                    <?= h($buku['isbn'] ?: '-') ?>
                                </div>
                            </div>

                            <div class="fact">
                                <div class="fact-label">Jumlah eksemplar</div>
                                <div class="fact-value">
                                    <?= number_format($totalEksemplar) ?>
                                </div>
                            </div>

                            <div class="fact">
                                <div class="fact-label">Nama rak</div>
                                <div class="fact-value">
                                    <?= h($buku['nama_rak'] ?: '-') ?>
                                </div>
                            </div>

                            <div class="fact">
                                <div class="fact-label">Lokasi rak</div>
                                <div class="fact-value">
                                    <?= h($buku['lokasi_rak'] ?: '-') ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <?php if (trim((string) ($buku['deskripsi'] ?? '')) !== ''): ?>
                    <section class="detail-section">
                        <h2>Deskripsi Buku</h2>

                        <p class="description">
                            <?= h($buku['deskripsi']) ?>
                        </p>
                    </section>
                <?php endif; ?>

                <section
                    class="detail-section exemplar-section"
                    aria-labelledby="exemplar-title"
                >
                    <div class="section-heading">
                        <div>
                            <h2 id="exemplar-title">Informasi Eksemplar</h2>
                            <p>
                                Informasi nomor induk, status ketersediaan,
                                dan kondisi fisik setiap buku.
                            </p>
                        </div>

                        <div class="copy-summary">
                            <span class="copy-total">
                                <?= number_format($totalEksemplar) ?> eksemplar
                            </span>

                            <?php if ($totalEksemplar > 0): ?>
                                <span class="copy-range">
                                    Menampilkan <?= number_format($rentangAwal) ?>
                                    –<?= number_format($rentangAkhir) ?>
                                    dari <?= number_format($totalEksemplar) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($totalEksemplar === 0): ?>
                        <div class="empty">
                            Belum ada data eksemplar fisik untuk buku ini.
                        </div>
                    <?php else: ?>
                        <div class="copy-grid" aria-label="Daftar eksemplar buku">
                            <?php foreach ($eksemplar as $copy): ?>
                                <?php
                                $statusInfo = statusEksemplar(
                                    $copy['status_ketersediaan'] ?? ''
                                );

                                $kondisiFisik = trim(
                                    (string) ($copy['kondisi_fisik'] ?? '')
                                );

                                $kondisiLabel = $kondisiFisik !== ''
                                    ? ucwords(str_replace('_', ' ', $kondisiFisik))
                                    : '-';
                                ?>

                                <article class="copy-card">
                                    <div class="copy-card-heading">
                                        <span class="copy-card-label">
                                            Nomor induk
                                        </span>

                                        <strong class="copy-number">
                                            <?= h($copy['nomor_induk_buku'] ?: '-') ?>
                                        </strong>
                                    </div>

                                    <div class="copy-card-details">
                                        <div class="copy-detail">
                                            <span class="copy-detail-label">
                                                Status
                                            </span>

                                            <span class="status <?= h($statusInfo['class']) ?>">
                                                <?= h($statusInfo['label']) ?>
                                            </span>
                                        </div>

                                        <div class="copy-detail">
                                            <span class="copy-detail-label">
                                                Kondisi fisik
                                            </span>

                                            <strong class="condition-value">
                                                <?= h($kondisiLabel) ?>
                                            </strong>
                                        </div>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>

                        <?php if ($totalHalamanEksemplar > 1): ?>
                            <nav
                                class="copy-pagination"
                                aria-label="Navigasi halaman eksemplar"
                            >
                                <?php if ($halamanEksemplar > 1): ?>
                                    <a
                                        class="page-link page-direction"
                                        href="<?= h(urlHalamanEksemplar((int) $idBuku, $halamanEksemplar - 1)) ?>"
                                    >
                                        ← Sebelumnya
                                    </a>
                                <?php endif; ?>

                                <div class="page-numbers">
                                    <?php
                                    $awalHalaman = max(1, $halamanEksemplar - 2);
                                    $akhirHalaman = min(
                                        $totalHalamanEksemplar,
                                        $halamanEksemplar + 2
                                    );
                                    ?>

                                    <?php for (
                                        $nomorHalaman = $awalHalaman;
                                        $nomorHalaman <= $akhirHalaman;
                                        $nomorHalaman++
                                    ): ?>
                                        <?php if ($nomorHalaman === $halamanEksemplar): ?>
                                            <span
                                                class="page-link current"
                                                aria-current="page"
                                            >
                                                <?= $nomorHalaman ?>
                                            </span>
                                        <?php else: ?>
                                            <a
                                                class="page-link"
                                                href="<?= h(urlHalamanEksemplar((int) $idBuku, $nomorHalaman)) ?>"
                                            >
                                                <?= $nomorHalaman ?>
                                            </a>
                                        <?php endif; ?>
                                    <?php endfor; ?>
                                </div>

                                <?php if ($halamanEksemplar < $totalHalamanEksemplar): ?>
                                    <a
                                        class="page-link page-direction"
                                        href="<?= h(urlHalamanEksemplar((int) $idBuku, $halamanEksemplar + 1)) ?>"
                                    >
                                        Berikutnya →
                                    </a>
                                <?php endif; ?>
                            </nav>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            </article>
        <?php endif; ?>
    </main>

    <footer class="site-footer">
        <span>© <?= date('Y') ?> Perpustakaan SMPN 1 Trangkil</span>
        <span>Katalog OPAC · Akses publik</span>
    </footer>
</body>
</html>
