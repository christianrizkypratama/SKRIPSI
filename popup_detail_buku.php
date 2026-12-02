<?php
require_once __DIR__ . '/config/koneksi.php';

header('Content-Type: text/html; charset=UTF-8');

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('<div class="modal-message modal-message-error">Koneksi database tidak tersedia.</div>');
}

function modalH($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function modalStatus($status): array
{
    $key = strtolower(trim((string) ($status ?? '')));

    $statusMap = [
        'tersedia' => ['label' => 'Tersedia', 'class' => 'modal-status-available'],
        'dipinjam' => ['label' => 'Sedang dipinjam', 'class' => 'modal-status-borrowed'],
        'rusak' => ['label' => 'Rusak', 'class' => 'modal-status-damaged'],
        'hilang' => ['label' => 'Hilang', 'class' => 'modal-status-damaged'],
    ];

    return $statusMap[$key] ?? [
        'label' => $key !== '' ? ucwords(str_replace('_', ' ', $key)) : 'Tidak diketahui',
        'class' => 'modal-status-other',
    ];
}

function modalPageUrl(int $idBuku, int $halaman): string
{
    return 'popup_detail_buku.php?' . http_build_query([
        'id' => $idBuku,
        'eksemplar_page' => $halaman,
    ]);
}

$idBuku = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$halamanEksemplar = filter_var($_GET['eksemplar_page'] ?? 1, FILTER_VALIDATE_INT);

if ($idBuku === false || $idBuku === null || $idBuku < 1) {
    http_response_code(400);
    exit('<div class="modal-message modal-message-error">ID buku tidak valid.</div>');
}

if ($halamanEksemplar === false || $halamanEksemplar < 1) {
    $halamanEksemplar = 1;
}

$perPageEksemplar = 8;

try {
    // Mengambil data bibliografi buku, kategori, rak, dan riwayat peminjaman.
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
        exit('<div class="modal-message modal-message-error">Buku tidak ditemukan di katalog.</div>');
    }

    // Menghitung semua eksemplar dan jumlah yang tersedia.
    $stmtRingkasan = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_eksemplar,
            COALESCE(
                SUM(
                    CASE
                        WHEN LOWER(TRIM(status_ketersediaan)) = 'tersedia' THEN 1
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

    $totalHalamanEksemplar = max(1, (int) ceil($totalEksemplar / $perPageEksemplar));
    $halamanEksemplar = min((int) $halamanEksemplar, $totalHalamanEksemplar);
    $offsetEksemplar = ($halamanEksemplar - 1) * $perPageEksemplar;

    // Mengambil maksimal delapan eksemplar pada setiap halaman.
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

    $stmtEksemplar->bindValue(':id_buku', (int) $idBuku, PDO::PARAM_INT);
    $stmtEksemplar->bindValue(':batas', $perPageEksemplar, PDO::PARAM_INT);
    $stmtEksemplar->bindValue(':offset', $offsetEksemplar, PDO::PARAM_INT);
    $stmtEksemplar->execute();
    $eksemplar = $stmtEksemplar->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Kesalahan detail popup OPAC: ' . $e->getMessage());
    http_response_code(500);
    exit('<div class="modal-message modal-message-error">Detail buku belum dapat ditampilkan. Periksa koneksi dan struktur database.</div>');
}

$jumlahPeminjaman = (int) ($buku['jumlah_peminjaman'] ?? 0);
$fotoBuku = trim((string) ($buku['foto_buku'] ?? ''));

if ($totalEksemplar === 0) {
    $teksKetersediaan = 'Belum memiliki eksemplar fisik';
    $kelasKetersediaan = 'modal-unavailable';
} elseif ($totalTersedia > 0) {
    $teksKetersediaan = number_format($totalTersedia)
        . ' dari ' . number_format($totalEksemplar)
        . ' eksemplar tersedia';
    $kelasKetersediaan = 'modal-available';
} else {
    $teksKetersediaan = 'Tidak ada eksemplar tersedia saat ini';
    $kelasKetersediaan = 'modal-unavailable';
}

$rentangAwal = $totalEksemplar > 0 ? $offsetEksemplar + 1 : 0;
$rentangAkhir = min($offsetEksemplar + count($eksemplar), $totalEksemplar);
?>

<article class="modal-detail">
    <header class="modal-detail-heading">
        <div>
            <span class="modal-eyebrow">INFORMASI KOLEKSI PERPUSTAKAAN</span>
            <h2 id="book-modal-title"><?= modalH($buku['judul_buku']) ?></h2>
            <p class="modal-author">
                Oleh <?= modalH($buku['pengarang'] ?: 'Pengarang tidak dicantumkan') ?>
            </p>
        </div>
        <span class="modal-loan-badge">
            <?= number_format($jumlahPeminjaman) ?> kali dipinjam
        </span>
    </header>

    <section class="modal-book-main" aria-label="Informasi utama buku">
        <div class="modal-cover">
            <?php if ($fotoBuku !== ''): ?>
                <img
                    src="<?= modalH($fotoBuku) ?>"
                    alt="Sampul <?= modalH($buku['judul_buku']) ?>"
                    onerror="this.hidden=true; this.nextElementSibling.hidden=false;"
                >
                <div class="modal-cover-placeholder" hidden>
                    <span aria-hidden="true">▤</span>
                    <small>SAMPUL TIDAK TERSEDIA</small>
                </div>
            <?php else: ?>
                <div class="modal-cover-placeholder">
                    <span aria-hidden="true">▤</span>
                    <small>SAMPUL TIDAK TERSEDIA</small>
                </div>
            <?php endif; ?>
        </div>

        <div class="modal-book-info">
            <span class="modal-category">
                <?= modalH($buku['nama_kategori'] ?: 'Tanpa kategori') ?>
            </span>

            <div class="modal-availability <?= modalH($kelasKetersediaan) ?>">
                <?= modalH($teksKetersediaan) ?>
            </div>

            <div class="modal-facts" aria-label="Informasi bibliografi">
                <div class="modal-fact">
                    <span>Penerbit</span>
                    <strong><?= modalH($buku['penerbit'] ?: '-') ?></strong>
                </div>
                <div class="modal-fact">
                    <span>Tahun terbit</span>
                    <strong><?= modalH($buku['tahun_terbit'] ?: '-') ?></strong>
                </div>
                <div class="modal-fact">
                    <span>ISBN</span>
                    <strong><?= modalH($buku['isbn'] ?: '-') ?></strong>
                </div>
                <div class="modal-fact">
                    <span>Jumlah eksemplar</span>
                    <strong><?= number_format($totalEksemplar) ?></strong>
                </div>
                <div class="modal-fact">
                    <span>Nama rak</span>
                    <strong><?= modalH($buku['nama_rak'] ?: '-') ?></strong>
                </div>
                <div class="modal-fact">
                    <span>Lokasi rak</span>
                    <strong><?= modalH($buku['lokasi_rak'] ?: '-') ?></strong>
                </div>
            </div>
        </div>
    </section>

    <?php if (trim((string) ($buku['deskripsi'] ?? '')) !== ''): ?>
        <section class="modal-description">
            <h3>Deskripsi Buku</h3>
            <p><?= modalH($buku['deskripsi']) ?></p>
        </section>
    <?php endif; ?>

    <section class="modal-exemplars" aria-labelledby="modal-exemplar-title">
        <div class="modal-section-heading">
            <div>
                <h3 id="modal-exemplar-title">Informasi Eksemplar</h3>
                <p>Informasi nomor induk, status ketersediaan, dan kondisi fisik setiap buku.</p>
            </div>
            <div class="modal-copy-summary">
                <strong><?= number_format($totalEksemplar) ?> eksemplar</strong>
                <?php if ($totalEksemplar > 0): ?>
                    <small>
                        Menampilkan <?= number_format($rentangAwal) ?>–<?= number_format($rentangAkhir) ?>
                        dari <?= number_format($totalEksemplar) ?>
                    </small>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$eksemplar): ?>
            <div class="modal-empty">Belum ada data eksemplar fisik untuk buku ini.</div>
        <?php else: ?>
            <div class="modal-copy-grid" aria-label="Daftar eksemplar buku">
                <?php foreach ($eksemplar as $copy): ?>
                    <?php
                    $statusInfo = modalStatus($copy['status_ketersediaan'] ?? '');
                    $kondisiFisik = trim((string) ($copy['kondisi_fisik'] ?? ''));
                    $kondisiLabel = $kondisiFisik !== ''
                        ? ucwords(str_replace('_', ' ', $kondisiFisik))
                        : '-';
                    ?>
                    <article class="modal-copy-card">
                        <div class="modal-copy-number">
                            <span>Nomor induk buku</span>
                            <strong><?= modalH($copy['nomor_induk_buku'] ?: '-') ?></strong>
                        </div>
                        <div class="modal-copy-row">
                            <span>Status</span>
                            <span class="modal-copy-status <?= modalH($statusInfo['class']) ?>">
                                <?= modalH($statusInfo['label']) ?>
                            </span>
                        </div>
                        <div class="modal-copy-row">
                            <span>Kondisi fisik</span>
                            <strong><?= modalH($kondisiLabel) ?></strong>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($totalHalamanEksemplar > 1): ?>
                <nav class="modal-pagination" aria-label="Navigasi halaman eksemplar">
                    <?php if ($halamanEksemplar > 1): ?>
                        <a
                            class="modal-page-link"
                            data-modal-page
                            href="<?= modalH(modalPageUrl((int) $idBuku, $halamanEksemplar - 1)) ?>"
                        >← Sebelumnya</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>

                    <div class="modal-page-numbers">
                        <?php
                        $awalHalaman = max(1, $halamanEksemplar - 2);
                        $akhirHalaman = min($totalHalamanEksemplar, $halamanEksemplar + 2);
                        ?>
                        <?php for ($nomorHalaman = $awalHalaman; $nomorHalaman <= $akhirHalaman; $nomorHalaman++): ?>
                            <?php if ($nomorHalaman === $halamanEksemplar): ?>
                                <span class="modal-page-link current" aria-current="page">
                                    <?= $nomorHalaman ?>
                                </span>
                            <?php else: ?>
                                <a
                                    class="modal-page-link"
                                    data-modal-page
                                    href="<?= modalH(modalPageUrl((int) $idBuku, $nomorHalaman)) ?>"
                                ><?= $nomorHalaman ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>
                    </div>

                    <?php if ($halamanEksemplar < $totalHalamanEksemplar): ?>
                        <a
                            class="modal-page-link"
                            data-modal-page
                            href="<?= modalH(modalPageUrl((int) $idBuku, $halamanEksemplar + 1)) ?>"
                        >Berikutnya →</a>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</article>
