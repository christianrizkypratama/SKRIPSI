<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../config/koneksi.php';

if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirectBuku(): never
{
    header('Location: buku.php');
    exit;
}

function panjangTeks(string $teks): int
{
    return function_exists('mb_strlen') ? mb_strlen($teks, 'UTF-8') : strlen($teks);
}

function batalkanSimpanBuku(PDO $pdo, ?string $fileFotoBaru): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if ($fileFotoBaru !== null && is_file($fileFotoBaru)) {
        @unlink($fileFotoBaru);
    }
}


if (empty($_SESSION['csrf_buku'])) {
    $_SESSION['csrf_buku'] = bin2hex(random_bytes(32));
}


/**
 * Mengirim respons JSON untuk proses eksemplar melalui AJAX.
 */
function kirimJsonBuku(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

/**
 * Memastikan eksemplar tidak dihapus jika masih direferensikan tabel transaksi/riwayat.
 */
function eksemplarMasihDireferensikan(PDO $pdo, int $idEksemplar): bool
{
    $stmtKolom = $pdo->prepare(
        "SELECT TABLE_NAME, COLUMN_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND COLUMN_NAME = 'id_eksemplar'
           AND TABLE_NAME <> 'eksemplar'"
    );
    $stmtKolom->execute();

    foreach ($stmtKolom->fetchAll(PDO::FETCH_ASSOC) as $referensi) {
        $namaTabel = str_replace('`', '``', (string) $referensi['TABLE_NAME']);
        $namaKolom = str_replace('`', '``', (string) $referensi['COLUMN_NAME']);

        $stmtCek = $pdo->prepare(
            "SELECT COUNT(*) FROM `{$namaTabel}` WHERE `{$namaKolom}` = ?"
        );
        $stmtCek->execute([$idEksemplar]);

        if ((int) $stmtCek->fetchColumn() > 0) {
            return true;
        }
    }

    return false;
}

/**
 * Mengambil data buku, ringkasan, dan daftar eksemplar untuk isi popup.
 */
function ambilDataPopupEksemplar(PDO $pdo, int $idBuku): array
{
    $stmtBuku = $pdo->prepare(
        'SELECT id_buku, judul_buku, isbn, pengarang, penerbit
         FROM buku
         WHERE id_buku = ?
         LIMIT 1'
    );
    $stmtBuku->execute([$idBuku]);
    $bukuPopup = $stmtBuku->fetch(PDO::FETCH_ASSOC);

    if (!$bukuPopup) {
        throw new InvalidArgumentException('Data buku tidak ditemukan.');
    }

    $stmtRingkasan = $pdo->prepare(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(status_ketersediaan = 'tersedia'), 0) AS tersedia,
            COALESCE(SUM(status_ketersediaan = 'dipinjam'), 0) AS dipinjam,
            COALESCE(SUM(status_ketersediaan = 'rusak'), 0) AS rusak,
            COALESCE(SUM(status_ketersediaan = 'hilang'), 0) AS hilang
         FROM eksemplar
         WHERE id_buku = ?"
    );
    $stmtRingkasan->execute([$idBuku]);
    $ringkasanPopup = $stmtRingkasan->fetch(PDO::FETCH_ASSOC) ?: [];

    $stmtDaftar = $pdo->prepare(
        'SELECT
            id_eksemplar,
            nomor_induk_buku,
            status_ketersediaan,
            kondisi_fisik,
            created_at
         FROM eksemplar
         WHERE id_buku = ?
         ORDER BY nomor_induk_buku ASC'
    );
    $stmtDaftar->execute([$idBuku]);
    $daftarPopup = $stmtDaftar->fetchAll(PDO::FETCH_ASSOC);

    $ringkasanGlobal = $pdo->query(
        "SELECT
            COUNT(DISTINCT b.id_buku) AS jumlah_judul,
            COUNT(e.id_eksemplar) AS total_eksemplar,
            COALESCE(SUM(e.status_ketersediaan = 'tersedia'), 0) AS tersedia,
            COALESCE(SUM(e.status_ketersediaan = 'dipinjam'), 0) AS dipinjam
         FROM buku b
         LEFT JOIN eksemplar e ON e.id_buku = b.id_buku"
    )->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'buku' => [
            'id_buku' => (int) $bukuPopup['id_buku'],
            'judul_buku' => (string) $bukuPopup['judul_buku'],
            'isbn' => (string) ($bukuPopup['isbn'] ?? ''),
            'pengarang' => (string) ($bukuPopup['pengarang'] ?? ''),
            'penerbit' => (string) ($bukuPopup['penerbit'] ?? ''),
        ],
        'ringkasan' => [
            'total' => (int) ($ringkasanPopup['total'] ?? 0),
            'tersedia' => (int) ($ringkasanPopup['tersedia'] ?? 0),
            'dipinjam' => (int) ($ringkasanPopup['dipinjam'] ?? 0),
            'rusak' => (int) ($ringkasanPopup['rusak'] ?? 0),
            'hilang' => (int) ($ringkasanPopup['hilang'] ?? 0),
        ],
        'daftar' => $daftarPopup,
        'ringkasan_global' => [
            'jumlah_judul' => (int) ($ringkasanGlobal['jumlah_judul'] ?? 0),
            'total_eksemplar' => (int) ($ringkasanGlobal['total_eksemplar'] ?? 0),
            'tersedia' => (int) ($ringkasanGlobal['tersedia'] ?? 0),
            'dipinjam' => (int) ($ringkasanGlobal['dipinjam'] ?? 0),
        ],
    ];
}


$error = '';
$flash = $_SESSION['flash_buku'] ?? '';
unset($_SESSION['flash_buku']);


// Endpoint JSON untuk memuat daftar eksemplar ke dalam popup tanpa membuka halaman lain.
if (
    $_SERVER['REQUEST_METHOD'] === 'GET'
    && (string) ($_GET['ajax'] ?? '') === 'daftar_eksemplar'
) {
    $idBukuAjaxRaw = (string) ($_GET['id'] ?? '');
    $idBukuAjax = ctype_digit($idBukuAjaxRaw) ? (int) $idBukuAjaxRaw : 0;

    if ($idBukuAjax < 1) {
        kirimJsonBuku(['ok' => false, 'message' => 'ID buku tidak valid.'], 400);
    }

    try {
        kirimJsonBuku([
            'ok' => true,
            'data' => ambilDataPopupEksemplar($pdo, $idBukuAjax),
        ]);
    } catch (InvalidArgumentException $e) {
        kirimJsonBuku(['ok' => false, 'message' => $e->getMessage()], 404);
    } catch (PDOException $e) {
        error_log('Gagal memuat popup eksemplar: ' . $e->getMessage());
        kirimJsonBuku([
            'ok' => false,
            'message' => 'Daftar eksemplar gagal dimuat. Periksa koneksi database.',
        ], 500);
    }
}

// Endpoint tambah, edit, dan hapus eksemplar. Semua perubahan dilakukan melalui AJAX.
$aksiEksemplarAjax = (string) ($_POST['aksi'] ?? '');
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($aksiEksemplarAjax, [
        'eksemplar_tambah',
        'eksemplar_edit',
        'eksemplar_hapus',
    ], true)
) {
    $tokenAjax = $_POST['csrf_token'] ?? '';

    if (
        !is_string($tokenAjax)
        || empty($_SESSION['csrf_buku'])
        || !hash_equals($_SESSION['csrf_buku'], $tokenAjax)
    ) {
        kirimJsonBuku([
            'ok' => false,
            'message' => 'Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.',
        ], 419);
    }

    try {
        $idBukuRawAjax = (string) ($_POST['id_buku'] ?? '');
        $idBukuAjax = ctype_digit($idBukuRawAjax) ? (int) $idBukuRawAjax : 0;

        if ($idBukuAjax < 1) {
            throw new InvalidArgumentException('ID buku tidak valid.');
        }

        // Pastikan judul buku masih ada sebelum eksemplar diproses.
        $stmtCekBukuAjax = $pdo->prepare(
            'SELECT id_buku FROM buku WHERE id_buku = ? LIMIT 1'
        );
        $stmtCekBukuAjax->execute([$idBukuAjax]);

        if (!$stmtCekBukuAjax->fetchColumn()) {
            throw new InvalidArgumentException('Data buku tidak ditemukan.');
        }

        if ($aksiEksemplarAjax === 'eksemplar_tambah') {
            $nomorIndukAjax = trim((string) ($_POST['nomor_induk_buku'] ?? ''));
            $kondisiAjax = (string) ($_POST['kondisi_fisik'] ?? 'baik');

            if ($nomorIndukAjax === '') {
                throw new InvalidArgumentException('Nomor induk buku wajib diisi sesuai data inventaris.');
            }

            if (panjangTeks($nomorIndukAjax) > 60) {
                throw new InvalidArgumentException('Nomor induk buku maksimal 60 karakter.');
            }

            if (!in_array($kondisiAjax, ['baik', 'rusak ringan', 'rusak berat'], true)) {
                throw new InvalidArgumentException('Kondisi fisik tidak valid.');
            }

            $stmtCekNomorAjax = $pdo->prepare(
                'SELECT id_eksemplar
                 FROM eksemplar
                 WHERE nomor_induk_buku = ?
                 LIMIT 1'
            );
            $stmtCekNomorAjax->execute([$nomorIndukAjax]);

            if ($stmtCekNomorAjax->fetchColumn()) {
                throw new InvalidArgumentException(
                    'Nomor induk tersebut sudah terdaftar. Periksa kembali nomor inventaris.'
                );
            }

            $statusAwalAjax = $kondisiAjax === 'baik' ? 'tersedia' : 'rusak';

            $stmtTambahAjax = $pdo->prepare(
                'INSERT INTO eksemplar
                    (id_buku, nomor_induk_buku, status_ketersediaan, kondisi_fisik)
                 VALUES (?, ?, ?, ?)'
            );
            $stmtTambahAjax->execute([
                $idBukuAjax,
                $nomorIndukAjax,
                $statusAwalAjax,
                $kondisiAjax,
            ]);

            $pesanAjax = 'Eksemplar dengan nomor induk ' . $nomorIndukAjax . ' berhasil ditambahkan.';
        } elseif ($aksiEksemplarAjax === 'eksemplar_edit') {
            $idEksemplarRawAjax = (string) ($_POST['id_eksemplar'] ?? '');
            $idEksemplarAjax = ctype_digit($idEksemplarRawAjax) ? (int) $idEksemplarRawAjax : 0;

            if ($idEksemplarAjax < 1) {
                throw new InvalidArgumentException('ID eksemplar tidak valid.');
            }

            $stmtLamaAjax = $pdo->prepare(
                'SELECT id_eksemplar, nomor_induk_buku, status_ketersediaan
                 FROM eksemplar
                 WHERE id_eksemplar = ? AND id_buku = ?
                 LIMIT 1'
            );
            $stmtLamaAjax->execute([$idEksemplarAjax, $idBukuAjax]);
            $dataLamaAjax = $stmtLamaAjax->fetch(PDO::FETCH_ASSOC);

            if (!$dataLamaAjax) {
                throw new InvalidArgumentException('Data eksemplar tidak ditemukan.');
            }

            if ($dataLamaAjax['status_ketersediaan'] === 'dipinjam') {
                throw new InvalidArgumentException(
                    'Eksemplar sedang dipinjam. Perubahan data dilakukan setelah buku dikembalikan.'
                );
            }

            $nomorIndukAjax = trim((string) ($_POST['nomor_induk_buku'] ?? ''));
            $kondisiAjax = (string) ($_POST['kondisi_fisik'] ?? '');
            $statusAjax = (string) ($_POST['status_ketersediaan'] ?? '');

            if ($nomorIndukAjax === '') {
                throw new InvalidArgumentException('Nomor induk buku wajib diisi.');
            }

            if (panjangTeks($nomorIndukAjax) > 60) {
                throw new InvalidArgumentException('Nomor induk buku maksimal 60 karakter.');
            }

            if (!in_array($kondisiAjax, ['baik', 'rusak ringan', 'rusak berat'], true)) {
                throw new InvalidArgumentException('Kondisi fisik tidak valid.');
            }

            if (!in_array($statusAjax, ['tersedia', 'rusak', 'hilang'], true)) {
                throw new InvalidArgumentException(
                    'Status ketersediaan tidak valid. Status dipinjam dikelola melalui transaksi.'
                );
            }

            if ($statusAjax === 'tersedia' && $kondisiAjax !== 'baik') {
                throw new InvalidArgumentException(
                    'Eksemplar hanya dapat berstatus tersedia jika kondisi fisiknya baik.'
                );
            }

            if ($statusAjax === 'rusak' && $kondisiAjax === 'baik') {
                throw new InvalidArgumentException(
                    'Jika kondisi fisik baik, pilih status tersedia atau sesuaikan kondisi fisiknya.'
                );
            }

            $stmtCekNomorAjax = $pdo->prepare(
                'SELECT id_eksemplar
                 FROM eksemplar
                 WHERE nomor_induk_buku = ?
                   AND id_eksemplar <> ?
                 LIMIT 1'
            );
            $stmtCekNomorAjax->execute([$nomorIndukAjax, $idEksemplarAjax]);

            if ($stmtCekNomorAjax->fetchColumn()) {
                throw new InvalidArgumentException(
                    'Nomor induk tersebut sudah digunakan oleh eksemplar lain.'
                );
            }

            $stmtUpdateAjax = $pdo->prepare(
                'UPDATE eksemplar
                 SET nomor_induk_buku = ?,
                     kondisi_fisik = ?,
                     status_ketersediaan = ?
                 WHERE id_eksemplar = ? AND id_buku = ?'
            );
            $stmtUpdateAjax->execute([
                $nomorIndukAjax,
                $kondisiAjax,
                $statusAjax,
                $idEksemplarAjax,
                $idBukuAjax,
            ]);

            $pesanAjax = 'Data eksemplar ' . $nomorIndukAjax . ' berhasil diperbarui.';
        } else {
            $idEksemplarRawAjax = (string) ($_POST['id_eksemplar'] ?? '');
            $idEksemplarAjax = ctype_digit($idEksemplarRawAjax) ? (int) $idEksemplarRawAjax : 0;

            if ($idEksemplarAjax < 1) {
                throw new InvalidArgumentException('ID eksemplar tidak valid.');
            }

            $stmtHapusCekAjax = $pdo->prepare(
                'SELECT id_eksemplar, nomor_induk_buku, status_ketersediaan
                 FROM eksemplar
                 WHERE id_eksemplar = ? AND id_buku = ?
                 LIMIT 1'
            );
            $stmtHapusCekAjax->execute([$idEksemplarAjax, $idBukuAjax]);
            $dataHapusAjax = $stmtHapusCekAjax->fetch(PDO::FETCH_ASSOC);

            if (!$dataHapusAjax) {
                throw new InvalidArgumentException('Data eksemplar tidak ditemukan.');
            }

            if ($dataHapusAjax['status_ketersediaan'] === 'dipinjam') {
                throw new InvalidArgumentException('Eksemplar sedang dipinjam dan tidak dapat dihapus.');
            }

            if (eksemplarMasihDireferensikan($pdo, $idEksemplarAjax)) {
                throw new InvalidArgumentException(
                    'Eksemplar tidak dapat dihapus karena sudah tercatat pada riwayat transaksi. Data inventaris perlu dipertahankan.'
                );
            }

            $stmtHapusAjax = $pdo->prepare(
                'DELETE FROM eksemplar
                 WHERE id_eksemplar = ? AND id_buku = ?'
            );
            $stmtHapusAjax->execute([$idEksemplarAjax, $idBukuAjax]);

            $pesanAjax = 'Eksemplar ' . $dataHapusAjax['nomor_induk_buku'] . ' berhasil dihapus.';
        }

        kirimJsonBuku([
            'ok' => true,
            'message' => $pesanAjax,
            'data' => ambilDataPopupEksemplar($pdo, $idBukuAjax),
        ]);
    } catch (InvalidArgumentException $e) {
        kirimJsonBuku(['ok' => false, 'message' => $e->getMessage()], 422);
    } catch (PDOException $e) {
        error_log('Kesalahan AJAX pengelolaan eksemplar: ' . $e->getMessage());

        $pesanGagal = $e->getCode() === '23000'
            ? 'Nomor induk sudah terdaftar atau eksemplar masih terhubung dengan data transaksi.'
            : 'Data eksemplar gagal diproses. Periksa koneksi dan struktur database.';

        kirimJsonBuku(['ok' => false, 'message' => $pesanGagal], 500);
    }
}


/**
 * Memproses tambah, edit, dan hapus data buku.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token)
        || empty($_SESSION['csrf_buku'])
        || !hash_equals($_SESSION['csrf_buku'], $token)
    ) {
        $error = 'Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.';
    } else {
        $aksi = (string) ($_POST['aksi'] ?? '');
        $fileFotoBaru = null;

        try {
            if ($aksi === 'simpan') {
                $idBukuRaw = $_POST['id_buku'] ?? '';
                $idBuku = ($idBukuRaw !== '' && ctype_digit((string) $idBukuRaw))
                    ? (int) $idBukuRaw
                    : 0;

                $judul = trim((string) ($_POST['judul_buku'] ?? ''));
                $pengarang = trim((string) ($_POST['pengarang'] ?? ''));
                $penerbit = trim((string) ($_POST['penerbit'] ?? ''));
                $isbn = trim((string) ($_POST['isbn'] ?? ''));
                $tahunRaw = trim((string) ($_POST['tahun_terbit'] ?? ''));
                $deskripsi = trim((string) ($_POST['deskripsi'] ?? ''));

                $idKategoriRaw = trim((string) ($_POST['id_kategori'] ?? ''));
                $idRakRaw = trim((string) ($_POST['id_rak'] ?? ''));

                $idKategori = $idKategoriRaw !== '' && ctype_digit($idKategoriRaw)
                    ? (int) $idKategoriRaw
                    : null;
                $idRak = $idRakRaw !== '' && ctype_digit($idRakRaw)
                    ? (int) $idRakRaw
                    : null;

                $tahunTerbit = null;

                if ($tahunRaw !== '') {
                    if (!ctype_digit($tahunRaw)) {
                        throw new InvalidArgumentException('Tahun terbit harus berupa angka.');
                    }

                    $tahunTerbit = (int) $tahunRaw;

                    if ($tahunTerbit < 1000 || $tahunTerbit > ((int) date('Y') + 1)) {
                        throw new InvalidArgumentException('Tahun terbit tidak valid.');
                    }
                }

                if ($judul === '') {
                    throw new InvalidArgumentException('Judul buku wajib diisi.');
                }

                if (panjangTeks($judul) > 200) {
                    throw new InvalidArgumentException('Judul buku maksimal 200 karakter.');
                }

                if (panjangTeks($pengarang) > 150) {
                    throw new InvalidArgumentException('Nama pengarang maksimal 150 karakter.');
                }

                if (panjangTeks($penerbit) > 150) {
                    throw new InvalidArgumentException('Nama penerbit maksimal 150 karakter.');
                }

                if (panjangTeks($isbn) > 30) {
                    throw new InvalidArgumentException('ISBN maksimal 30 karakter.');
                }

                if ($idKategori !== null) {
                    $cekKategori = $pdo->prepare(
                        'SELECT id_kategori FROM kategori WHERE id_kategori = ?'
                    );
                    $cekKategori->execute([$idKategori]);

                    if (!$cekKategori->fetchColumn()) {
                        throw new InvalidArgumentException('Kategori yang dipilih tidak tersedia.');
                    }
                }

                if ($idRak !== null) {
                    $cekRak = $pdo->prepare(
                        'SELECT id_rak FROM rak WHERE id_rak = ?'
                    );
                    $cekRak->execute([$idRak]);

                    if (!$cekRak->fetchColumn()) {
                        throw new InvalidArgumentException('Rak yang dipilih tidak tersedia.');
                    }
                }

                // Ambil foto lama langsung dari database, bukan dari hidden input pengguna.
                $fotoBukuLamaDb = '';
                if ($idBuku > 0) {
                    $stmtFotoLama = $pdo->prepare(
                        'SELECT foto_buku FROM buku WHERE id_buku = ?'
                    );
                    $stmtFotoLama->execute([$idBuku]);
                    $fotoBukuLamaDb = (string) ($stmtFotoLama->fetchColumn() ?: '');
                }

                $fotoBuku = $fotoBukuLamaDb;
                $fileFotoBaru = null;

                if (
                    isset($_FILES['foto_buku'])
                    && is_array($_FILES['foto_buku'])
                    && (int) ($_FILES['foto_buku']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
                ) {
                    $upload = $_FILES['foto_buku'];

                    if ((int) $upload['error'] !== UPLOAD_ERR_OK) {
                        throw new InvalidArgumentException('Foto gagal diunggah. Silakan coba kembali.');
                    }

                    if ((int) $upload['size'] > 2 * 1024 * 1024) {
                        throw new InvalidArgumentException('Ukuran foto maksimal 2 MB.');
                    }

                    $tmpFile = (string) $upload['tmp_name'];

                    if (!is_uploaded_file($tmpFile)) {
                        throw new InvalidArgumentException('Berkas foto tidak valid.');
                    }

                    $mime = '';
                    if (function_exists('finfo_open')) {
                        $finfo = finfo_open(FILEINFO_MIME_TYPE);
                        if ($finfo !== false) {
                            $mime = (string) finfo_file($finfo, $tmpFile);
                            finfo_close($finfo);
                        }
                    }

                    $ekstensiDiizinkan = [
                        'image/jpeg' => 'jpg',
                        'image/png' => 'png',
                        'image/webp' => 'webp',
                    ];

                    if (!isset($ekstensiDiizinkan[$mime]) || @getimagesize($tmpFile) === false) {
                        throw new InvalidArgumentException('Format foto harus JPG, PNG, atau WEBP.');
                    }

                    $folderUpload = dirname(__DIR__) . '/assets/uploads/buku';

                    if (
                        !is_dir($folderUpload)
                        && !mkdir($folderUpload, 0755, true)
                        && !is_dir($folderUpload)
                    ) {
                        throw new RuntimeException('Folder penyimpanan foto tidak dapat dibuat.');
                    }

                    $namaFile = bin2hex(random_bytes(16)) . '.' . $ekstensiDiizinkan[$mime];
                    $tujuanFile = $folderUpload . '/' . $namaFile;

                    if (!move_uploaded_file($tmpFile, $tujuanFile)) {
                        throw new RuntimeException('Foto tidak dapat disimpan ke server.');
                    }

                    $fotoBuku = 'assets/uploads/buku/' . $namaFile;
                    $fileFotoBaru = $tujuanFile;
                }

                $isbnSimpan = $isbn !== '' ? $isbn : null;
                $deskripsiSimpan = $deskripsi !== '' ? $deskripsi : null;
                $pengarangSimpan = $pengarang !== '' ? $pengarang : null;
                $penerbitSimpan = $penerbit !== '' ? $penerbit : null;
                $fotoSimpan = $fotoBuku !== '' ? $fotoBuku : null;

                /*
                 * Simpan data master judul buku dalam satu transaksi.
                 * Nomor induk dan kondisi fisik dikelola terpisah melalui eksemplar.php.
                 */
                $sedangMemperbarui = $idBuku > 0;
                $pdo->beginTransaction();

                if ($idBuku > 0) {
                    $cekBuku = $pdo->prepare('SELECT id_buku FROM buku WHERE id_buku = ?');
                    $cekBuku->execute([$idBuku]);

                    if (!$cekBuku->fetchColumn()) {
                        throw new InvalidArgumentException('Data buku yang akan diedit tidak ditemukan.');
                    }

                    $stmt = $pdo->prepare(
                        'UPDATE buku
                         SET id_kategori = ?,
                             id_rak = ?,
                             judul_buku = ?,
                             pengarang = ?,
                             penerbit = ?,
                             isbn = ?,
                             tahun_terbit = ?,
                             deskripsi = ?,
                             foto_buku = ?
                         WHERE id_buku = ?'
                    );

                    $stmt->execute([
                        $idKategori,
                        $idRak,
                        $judul,
                        $pengarangSimpan,
                        $penerbitSimpan,
                        $isbnSimpan,
                        $tahunTerbit,
                        $deskripsiSimpan,
                        $fotoSimpan,
                        $idBuku,
                    ]);
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO buku
                            (id_kategori, id_rak, judul_buku, pengarang, penerbit,
                             isbn, tahun_terbit, deskripsi, foto_buku)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );

                    $stmt->execute([
                        $idKategori,
                        $idRak,
                        $judul,
                        $pengarangSimpan,
                        $penerbitSimpan,
                        $isbnSimpan,
                        $tahunTerbit,
                        $deskripsiSimpan,
                        $fotoSimpan,
                    ]);

                    $idBuku = (int) $pdo->lastInsertId();
                }

                $pdo->commit();

                $_SESSION['flash_buku'] = $sedangMemperbarui
                    ? 'Data buku berhasil diperbarui.'
                    : 'Data buku berhasil ditambahkan.';

                // Hapus foto lama hanya setelah data berhasil tersimpan dan foto baru sudah diunggah.
                if ($fileFotoBaru !== null && str_starts_with($fotoBukuLamaDb, 'assets/uploads/buku/')) {
                    $namaFotoLama = substr($fotoBukuLamaDb, strlen('assets/uploads/buku/'));

                    // Hanya hapus file dengan nama langsung di folder unggahan; cegah path traversal.
                    if ($namaFotoLama !== '' && basename($namaFotoLama) === $namaFotoLama) {
                        $fotoLamaPath = dirname(__DIR__) . '/assets/uploads/buku/' . $namaFotoLama;

                        if (is_file($fotoLamaPath)) {
                            @unlink($fotoLamaPath);
                        }
                    }
                }

                redirectBuku();
            }

            if ($aksi === 'hapus') {
                $idBukuRaw = $_POST['id_buku'] ?? '';

                if (!ctype_digit((string) $idBukuRaw) || (int) $idBukuRaw < 1) {
                    throw new InvalidArgumentException('ID buku tidak valid.');
                }

                $idBuku = (int) $idBukuRaw;

                $cek = $pdo->prepare(
                    'SELECT b.foto_buku,
                            (SELECT COUNT(*) FROM eksemplar e WHERE e.id_buku = b.id_buku) AS jumlah_eksemplar
                     FROM buku b
                     WHERE b.id_buku = ?'
                );
                $cek->execute([$idBuku]);
                $dataHapus = $cek->fetch(PDO::FETCH_ASSOC);

                if (!$dataHapus) {
                    throw new InvalidArgumentException('Data buku tidak ditemukan.');
                }

                if ((int) $dataHapus['jumlah_eksemplar'] > 0) {
                    throw new InvalidArgumentException(
                        'Buku tidak dapat dihapus karena masih memiliki eksemplar fisik. Kelola atau hapus data eksemplar terkait terlebih dahulu.'
                    );
                }

                $hapus = $pdo->prepare('DELETE FROM buku WHERE id_buku = ?');
                $hapus->execute([$idBuku]);

                if (
                    !empty($dataHapus['foto_buku'])
                    && str_starts_with((string) $dataHapus['foto_buku'], 'assets/uploads/buku/')
                ) {
                    $namaFotoHapus = substr((string) $dataHapus['foto_buku'], strlen('assets/uploads/buku/'));

                    if ($namaFotoHapus !== '' && basename($namaFotoHapus) === $namaFotoHapus) {
                        $fotoPath = dirname(__DIR__) . '/assets/uploads/buku/' . $namaFotoHapus;
                        if (is_file($fotoPath)) {
                            @unlink($fotoPath);
                        }
                    }
                }

                $_SESSION['flash_buku'] = 'Data buku berhasil dihapus.';
                redirectBuku();
            }

            throw new InvalidArgumentException('Aksi yang diminta tidak dikenali.');
        } catch (InvalidArgumentException $e) {
            batalkanSimpanBuku($pdo, $fileFotoBaru);
            $error = $e->getMessage();
        } catch (PDOException $e) {
            batalkanSimpanBuku($pdo, $fileFotoBaru);
            error_log($e->getMessage());

            if ($e->getCode() === '23000') {
                $error = 'ISBN sudah digunakan atau data buku masih memiliki relasi. Periksa kembali data yang dimasukkan.';
            } else {
                $error = 'Data buku gagal diproses. Periksa konfigurasi database.';
            }
        } catch (RuntimeException $e) {
            batalkanSimpanBuku($pdo, $fileFotoBaru);
            $error = $e->getMessage();
        }
    }
}

// Ambil kategori dan rak untuk pilihan pada formulir.
$kategoriList = $pdo->query(
    'SELECT id_kategori, nama_kategori FROM kategori ORDER BY nama_kategori ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$rakList = $pdo->query(
    'SELECT id_rak, nama_rak, lokasi_rak FROM rak ORDER BY nama_rak ASC'
)->fetchAll(PDO::FETCH_ASSOC);

// Tentukan mode formulir: tambah dan edit harus dipisahkan.
$modeTambah = (string) ($_GET['aksi'] ?? '') === 'tambah';

// Saat mode tambah dipilih, abaikan parameter edit agar data lama
// tidak ikut dimuat ke dalam popup Tambah Buku.
$idEdit = $modeTambah
    ? false
    : filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);

$dataEdit = null;

if ($idEdit && $idEdit > 0) {
    $stmtEdit = $pdo->prepare('SELECT * FROM buku WHERE id_buku = ?');
    $stmtEdit->execute([$idEdit]);
    $dataEdit = $stmtEdit->fetch(PDO::FETCH_ASSOC);

    if (!$dataEdit) {
        $_SESSION['flash_buku'] = 'Data buku yang dipilih tidak ditemukan.';
        redirectBuku();
    }
}

$formValues = $dataEdit ?? [];

$sedangEdit = !empty($formValues['id_buku']);

// Pertahankan nilai formulir jika proses tambah/edit gagal agar pengguna tidak perlu mengisi ulang.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && $error !== ''
    && (string) ($_POST['aksi'] ?? '') === 'simpan'
) {
    $formValues = array_merge($formValues, [
        'id_buku' => $_POST['id_buku'] ?? ($formValues['id_buku'] ?? ''),
        'judul_buku' => $_POST['judul_buku'] ?? '',
        'pengarang' => $_POST['pengarang'] ?? '',
        'penerbit' => $_POST['penerbit'] ?? '',
        'isbn' => $_POST['isbn'] ?? '',
        'tahun_terbit' => $_POST['tahun_terbit'] ?? '',
        'id_kategori' => $_POST['id_kategori'] ?? '',
        'id_rak' => $_POST['id_rak'] ?? '',
        'deskripsi' => $_POST['deskripsi'] ?? '',
    ]);

    $sedangEdit = !empty($formValues['id_buku']);
}

$bukaModalBukuOtomatis = $modeTambah
    || $sedangEdit
    || (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && $error !== ''
        && (string) ($_POST['aksi'] ?? '') === 'simpan'
    );

// Filter pencarian dan pagination.
$q = trim((string) ($_GET['q'] ?? ''));
$filterKategoriRaw = trim((string) ($_GET['kategori'] ?? ''));
$filterKategori = ctype_digit($filterKategoriRaw) && (int) $filterKategoriRaw > 0
    ? (int) $filterKategoriRaw
    : 0;

$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;

$where = [];
$params = [];

if ($q !== '') {
    $where[] = '(b.judul_buku LIKE :q1 OR b.pengarang LIKE :q2 OR b.penerbit LIKE :q3 OR b.isbn LIKE :q4)';
    $polaCari = '%' . $q . '%';
    $params[':q1'] = $polaCari;
    $params[':q2'] = $polaCari;
    $params[':q3'] = $polaCari;
    $params[':q4'] = $polaCari;
}

if ($filterKategori > 0) {
    $where[] = 'b.id_kategori = :kategori';
    $params[':kategori'] = $filterKategori;
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM buku b {$whereSql}"
);
foreach ($params as $key => $value) {
    $countStmt->bindValue($key, $value, $key === ':kategori' ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$countStmt->execute();

$totalHasil = (int) $countStmt->fetchColumn();
$totalHalaman = max(1, (int) ceil($totalHasil / $perPage));

if ($page > $totalHalaman) {
    $page = $totalHalaman;
}

$offset = ($page - 1) * $perPage;

$sqlList = "
    SELECT
        b.id_buku,
        b.id_kategori,
        b.id_rak,
        b.judul_buku,
        b.pengarang,
        b.penerbit,
        b.isbn,
        b.tahun_terbit,
        b.deskripsi,
        b.foto_buku,
        b.created_at,
        k.nama_kategori,
        r.nama_rak,
        COALESCE(e.total_eksemplar, 0) AS total_eksemplar,
        COALESCE(e.tersedia, 0) AS jumlah_tersedia,
        COALESCE(e.dipinjam, 0) AS jumlah_dipinjam,
        COALESCE(e.rusak, 0) AS jumlah_rusak,
        COALESCE(e.hilang, 0) AS jumlah_hilang
    FROM buku b
    LEFT JOIN kategori k ON k.id_kategori = b.id_kategori
    LEFT JOIN rak r ON r.id_rak = b.id_rak
    LEFT JOIN (
        SELECT
            id_buku,
            COUNT(*) AS total_eksemplar,
            SUM(status_ketersediaan = 'tersedia') AS tersedia,
            SUM(status_ketersediaan = 'dipinjam') AS dipinjam,
            SUM(status_ketersediaan = 'rusak') AS rusak,
            SUM(status_ketersediaan = 'hilang') AS hilang
        FROM eksemplar
        GROUP BY id_buku
    ) e ON e.id_buku = b.id_buku
    {$whereSql}
    ORDER BY b.judul_buku ASC
    LIMIT :limit OFFSET :offset
";

$listStmt = $pdo->prepare($sqlList);
foreach ($params as $key => $value) {
    $listStmt->bindValue($key, $value, $key === ':kategori' ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$bukuList = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// Ringkasan koleksi berdasarkan judul dan eksemplar fisik.
$ringkasan = $pdo->query("
    SELECT
        COUNT(DISTINCT b.id_buku) AS jumlah_judul,
        COUNT(e.id_eksemplar) AS total_eksemplar,
        COALESCE(SUM(e.status_ketersediaan = 'tersedia'), 0) AS tersedia,
        COALESCE(SUM(e.status_ketersediaan = 'dipinjam'), 0) AS dipinjam
    FROM buku b
    LEFT JOIN eksemplar e ON e.id_buku = b.id_buku
")->fetch(PDO::FETCH_ASSOC) ?: [
    'jumlah_judul' => 0,
    'total_eksemplar' => 0,
    'tersedia' => 0,
    'dipinjam' => 0,
];

$mulaiTampil = $totalHasil > 0 ? $offset + 1 : 0;
$akhirTampil = min($offset + $perPage, $totalHasil);

function urlHalamanBuku(int $halaman, string $q, int $kategori): string
{
    $parameter = ['page' => $halaman];

    if ($q !== '') {
        $parameter['q'] = $q;
    }

    if ($kategori > 0) {
        $parameter['kategori'] = $kategori;
    }

    return 'buku.php?' . http_build_query($parameter);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Data Buku | Perpustakaan SMPN 1 Trangkil</title>
    <!-- CSS layout bersama Admin: sama seperti halaman Kategori Buku -->
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">

    <!-- CSS khusus halaman Data Buku -->
    <link rel="stylesheet" href="../assets/css/buku.css?v=20261201-3">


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
                    <h1>Data Buku</h1>
                    <p>Pengelolaan koleksi Perpustakaan SMPN 1 Trangkil</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">
                Kembali ke Dashboard
            </a>
        </header>

        <main class="container admin-content book-page">

            <section class="book-heading">
                <div>
                    <h1>Data Buku</h1>
                    <p>Kelola informasi bibliografi buku. Jumlah dan kondisi buku fisik dapat dipantau melalui ringkasan eksemplar.</p>
                </div>

                <a class="book-btn book-btn-primary" href="buku.php?aksi=tambah" id="openBookModal">
                    <span aria-hidden="true">＋</span> Tambah Buku
                </a>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="book-alert book-alert-success" role="status"><?= h($flash) ?></div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="book-alert book-alert-danger" role="alert"><?= h($error) ?></div>
            <?php endif; ?>

            <section class="book-summary" aria-label="Ringkasan koleksi buku">
                <article class="summary-card">
                    <div class="summary-label">Jumlah Judul Buku</div>
                    <div class="summary-value" id="summaryJumlahJudul"><?= number_format((int) ($ringkasan['jumlah_judul'] ?? 0)) ?></div>
                </article>
                <article class="summary-card">
                    <div class="summary-label">Total Eksemplar</div>
                    <div class="summary-value" id="summaryTotalEksemplar"><?= number_format((int) ($ringkasan['total_eksemplar'] ?? 0)) ?></div>
                </article>
                <article class="summary-card">
                    <div class="summary-label">Eksemplar Tersedia</div>
                    <div class="summary-value" id="summaryEksemplarTersedia"><?= number_format((int) ($ringkasan['tersedia'] ?? 0)) ?></div>
                </article>
                <article class="summary-card">
                    <div class="summary-label">Sedang Dipinjam</div>
                    <div class="summary-value" id="summaryEksemplarDipinjam"><?= number_format((int) ($ringkasan['dipinjam'] ?? 0)) ?></div>
                </article>
            </section>

            <dialog class="book-modal" id="bookModal" aria-labelledby="bookModalTitle">
                <div class="book-modal-shell">
                    <div class="book-modal-header">
                        <div>
                            <span class="book-modal-eyebrow">PENGELOLAAN KOLEKSI</span>
                            <h2 id="bookModalTitle"><?= $sedangEdit ? 'Edit Data Buku' : 'Tambah Buku Baru' ?></h2>
                            <p>Lengkapi informasi bibliografi buku. Data eksemplar fisik dikelola secara terpisah.</p>
                        </div>

                        <button
                            type="button"
                            class="book-modal-close"
                            data-close-book-modal
                            aria-label="Tutup popup"
                        >&times;</button>
                    </div>

                    <form class="book-form book-modal-form" method="post" action="buku.php<?= $sedangEdit ? '?edit=' . (int) $formValues['id_buku'] : '' ?>" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_buku']) ?>">
                        <input type="hidden" name="aksi" value="simpan">
                        <?php if ($sedangEdit): ?>
                            <input type="hidden" name="id_buku" value="<?= (int) $formValues['id_buku'] ?>">
                        <?php endif; ?>

                        <div class="book-modal-body">

                        <div class="form-group">
                            <label for="judul_buku">Judul buku <span aria-hidden="true">*</span></label>
                            <input
                                class="form-control"
                                type="text"
                                id="judul_buku"
                                name="judul_buku"
                                maxlength="200"
                                value="<?= h($formValues['judul_buku'] ?? '') ?>"
                                placeholder="Masukkan judul buku"
                                required
                            >
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="pengarang">Pengarang</label>
                                <input
                                    class="form-control"
                                    type="text"
                                    id="pengarang"
                                    name="pengarang"
                                    maxlength="150"
                                    value="<?= h($formValues['pengarang'] ?? '') ?>"
                                    placeholder="Nama pengarang"
                                >
                            </div>
                            <div class="form-group">
                                <label for="penerbit">Penerbit</label>
                                <input
                                    class="form-control"
                                    type="text"
                                    id="penerbit"
                                    name="penerbit"
                                    maxlength="150"
                                    value="<?= h($formValues['penerbit'] ?? '') ?>"
                                    placeholder="Nama penerbit"
                                >
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="isbn">ISBN</label>
                                <input
                                    class="form-control"
                                    type="text"
                                    id="isbn"
                                    name="isbn"
                                    maxlength="30"
                                    value="<?= h($formValues['isbn'] ?? '') ?>"
                                    placeholder="Opsional"
                                >
                            </div>
                            <div class="form-group">
                                <label for="tahun_terbit">Tahun terbit</label>
                                <input
                                    class="form-control"
                                    type="number"
                                    id="tahun_terbit"
                                    name="tahun_terbit"
                                    min="1000"
                                    max="<?= (int) date('Y') + 1 ?>"
                                    value="<?= h($formValues['tahun_terbit'] ?? '') ?>"
                                    placeholder="Contoh: 2024"
                                >
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="id_kategori">Kategori</label>
                                <select class="form-control" id="id_kategori" name="id_kategori">
                                    <option value="">Tanpa kategori</option>
                                    <?php foreach ($kategoriList as $kategori): ?>
                                        <option
                                            value="<?= (int) $kategori['id_kategori'] ?>"
                                            <?= (string) ($formValues['id_kategori'] ?? '') === (string) $kategori['id_kategori'] ? 'selected' : '' ?>
                                        >
                                            <?= h($kategori['nama_kategori']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="id_rak">Lokasi rak</label>
                                <select class="form-control" id="id_rak" name="id_rak">
                                    <option value="">Belum ditentukan</option>
                                    <?php foreach ($rakList as $rak): ?>
                                        <option
                                            value="<?= (int) $rak['id_rak'] ?>"
                                            <?= (string) ($formValues['id_rak'] ?? '') === (string) $rak['id_rak'] ? 'selected' : '' ?>
                                        >
                                            <?= h($rak['nama_rak']) ?><?= !empty($rak['lokasi_rak']) ? ' — ' . h($rak['lokasi_rak']) : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="deskripsi">Deskripsi buku</label>
                            <textarea
                                class="form-control"
                                id="deskripsi"
                                name="deskripsi"
                                rows="4"
                                placeholder="Ringkasan atau keterangan buku (opsional)"
                            ><?= h($formValues['deskripsi'] ?? '') ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="foto_buku">Foto sampul (opsional)</label>
                            <input
                                class="form-control"
                                type="file"
                                id="foto_buku"
                                name="foto_buku"
                                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            >
                            <small class="book-upload-help">
                                Format JPG, PNG, atau WEBP; ukuran maksimal 2 MB.
                            </small>

                            <?php if (!empty($formValues['foto_buku'])): ?>
                                <div class="current-photo">
                                    <img src="../<?= h($formValues['foto_buku']) ?>" alt="Sampul buku saat ini">
                                    <span>Foto saat ini. Unggah foto baru jika ingin menggantinya.</span>
                                </div>
                            <?php endif; ?>
                        </div>

                        </div>

                        <div class="book-modal-footer">
                            <button class="book-btn book-btn-primary" type="submit">
                                <?= $sedangEdit ? 'Simpan Perubahan' : 'Tambah Buku' ?>
                            </button>
                            <button class="book-btn book-btn-light" type="button" data-close-book-modal>
                                Batal
                            </button>
                        </div>
                    </form>

                    <?php if (count($kategoriList) === 0): ?>
                        <p class="book-footnote book-modal-note">Belum ada kategori. Tambahkan melalui menu Kategori Buku.</p>
                    <?php endif; ?>

                    <?php if (count($rakList) === 0): ?>
                        <p class="book-footnote book-modal-note">Belum ada data rak. Tambahkan melalui menu Rak Buku agar lokasi buku dapat dipilih.</p>
                    <?php endif; ?>
                </div>
            </dialog>

            <!-- POPUP UTAMA: DAFTAR DAN RINGKASAN EKSEMPLAR -->
            <dialog class="copy-modal" id="copyListModal" aria-labelledby="copyListModalTitle">
                <div class="copy-modal-shell">
                    <div class="copy-modal-header">
                        <div>
                            <span class="copy-modal-eyebrow">INVENTARIS BUKU FISIK</span>
                            <h2 id="copyListModalTitle">Kelola Eksemplar</h2>
                            <p id="copyListBookMeta">Memuat informasi buku...</p>
                        </div>
                        <button type="button" class="copy-modal-close" data-close-copy-modal aria-label="Tutup popup">&times;</button>
                    </div>

                    <div class="copy-modal-body">
                        <div class="copy-modal-alert" id="copyListAlert" role="status" aria-live="polite" hidden></div>

                        <section class="copy-book-info">
                            <div class="copy-book-info-label">Judul buku</div>
                            <h3 id="copyCurrentBookTitle">-</h3>
                            <div class="copy-book-info-meta" id="copyCurrentBookDetails"></div>
                        </section>

                        <section class="copy-stats" aria-label="Ringkasan eksemplar">
                            <article class="copy-stat">
                                <span class="copy-stat-label">Total Eksemplar</span>
                                <strong class="copy-stat-value" id="copyStatTotal">0</strong>
                            </article>
                            <article class="copy-stat copy-stat-available">
                                <span class="copy-stat-label">Tersedia</span>
                                <strong class="copy-stat-value" id="copyStatAvailable">0</strong>
                            </article>
                            <article class="copy-stat copy-stat-loaned">
                                <span class="copy-stat-label">Sedang Dipinjam</span>
                                <strong class="copy-stat-value" id="copyStatLoaned">0</strong>
                            </article>
                            <article class="copy-stat copy-stat-damaged">
                                <span class="copy-stat-label">Rusak</span>
                                <strong class="copy-stat-value" id="copyStatDamaged">0</strong>
                            </article>
                            <article class="copy-stat copy-stat-lost">
                                <span class="copy-stat-label">Hilang</span>
                                <strong class="copy-stat-value" id="copyStatLost">0</strong>
                            </article>
                        </section>

                        <section class="copy-list-section">
                            <div class="copy-list-heading">
                                <div>
                                    <h3>Daftar Nomor Induk</h3>
                                    <p>Kelola setiap buku fisik berdasarkan nomor inventarisnya.</p>
                                </div>
                                <button type="button" class="book-btn book-btn-primary" id="openAddCopyForm">
                                    ＋ Tambah Eksemplar
                                </button>
                            </div>

                            <div class="copy-filter">
                                <div class="copy-filter-search">
                                    <label for="copySearch">Cari Nomor Induk</label>
                                    <input type="search" id="copySearch" placeholder="Masukkan nomor induk...">
                                </div>
                                <div>
                                    <label for="copyStatusFilter">Status</label>
                                    <select id="copyStatusFilter">
                                        <option value="">Semua Status</option>
                                        <option value="tersedia">Tersedia</option>
                                        <option value="dipinjam">Dipinjam</option>
                                        <option value="rusak">Rusak</option>
                                        <option value="hilang">Hilang</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="copyConditionFilter">Kondisi Fisik</label>
                                    <select id="copyConditionFilter">
                                        <option value="">Semua Kondisi</option>
                                        <option value="baik">Baik</option>
                                        <option value="rusak ringan">Rusak Ringan</option>
                                        <option value="rusak berat">Rusak Berat</option>
                                    </select>
                                </div>
                            </div>

                            <div class="copy-table-wrap">
                                <table class="copy-table">
                                    <thead>
                                        <tr>
                                            <th>No.</th>
                                            <th>Nomor Induk</th>
                                            <th>Kondisi Fisik</th>
                                            <th>Status</th>
                                            <th>Ditambahkan</th>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody id="copyTableBody">
                                        <tr>
                                            <td colspan="6" class="copy-empty">Memuat daftar eksemplar...</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <p class="copy-footnote">
                                Status <strong>Dipinjam</strong> dikelola otomatis melalui transaksi peminjaman dan pengembalian.
                                Eksemplar yang sedang dipinjam atau sudah tercatat dalam riwayat transaksi tidak dapat dihapus.
                            </p>
                        </section>
                    </div>

                    <div class="copy-modal-footer">
                        <button type="button" class="book-btn book-btn-light" data-close-copy-modal>Tutup</button>
                    </div>
                </div>
            </dialog>

            <!-- POPUP TAMBAH / EDIT EKSEMPLAR -->
            <dialog class="copy-modal copy-form-modal" id="copyFormModal" aria-labelledby="copyFormModalTitle">
                <div class="copy-modal-shell">
                    <div class="copy-modal-header">
                        <div>
                            <span class="copy-modal-eyebrow">PENGELOLAAN INVENTARIS</span>
                            <h2 id="copyFormModalTitle">Tambah Eksemplar</h2>
                            <p id="copyFormModalDescription">Masukkan nomor induk sesuai nomor inventaris buku fisik.</p>
                        </div>
                        <button type="button" class="copy-modal-close" data-close-copy-modal aria-label="Tutup popup">&times;</button>
                    </div>

                    <form id="copyForm" class="copy-modal-form" novalidate>
                        <input type="hidden" name="aksi" id="copyFormAction" value="eksemplar_tambah">
                        <input type="hidden" name="id_buku" id="copyFormBookId" value="">
                        <input type="hidden" name="id_eksemplar" id="copyFormCopyId" value="">

                        <div class="copy-modal-body">
                            <div class="copy-modal-alert" id="copyFormAlert" role="alert" aria-live="assertive" hidden></div>

                            <div class="copy-modal-form-grid">
                                <div class="copy-field">
                                    <label for="copyNumberInput">Nomor Induk Buku <span>*</span></label>
                                    <input
                                        type="text"
                                        id="copyNumberInput"
                                        name="nomor_induk_buku"
                                        maxlength="60"
                                        placeholder="Contoh: 21.632"
                                        autocomplete="off"
                                        required
                                    >
                                    <small>Masukkan nomor asli dari label buku atau buku inventaris.</small>
                                </div>

                                <div class="copy-field">
                                    <label for="copyConditionInput">Kondisi Fisik <span>*</span></label>
                                    <select id="copyConditionInput" name="kondisi_fisik" required>
                                        <option value="baik">Baik</option>
                                        <option value="rusak ringan">Rusak Ringan</option>
                                        <option value="rusak berat">Rusak Berat</option>
                                    </select>
                                </div>

                                <div class="copy-field copy-field-full" id="copyStatusField" hidden>
                                    <label for="copyStatusInput">Status Ketersediaan <span>*</span></label>
                                    <select id="copyStatusInput" name="status_ketersediaan">
                                        <option value="tersedia">Tersedia</option>
                                        <option value="rusak">Rusak</option>
                                        <option value="hilang">Hilang</option>
                                    </select>
                                    <small>Status Dipinjam dikelola melalui transaksi peminjaman dan pengembalian.</small>
                                </div>
                            </div>

                            <div class="copy-note" id="copyAddNote">
                                Kondisi <strong>Baik</strong> otomatis berstatus <strong>Tersedia</strong>.
                                Kondisi <strong>Rusak Ringan</strong> atau <strong>Rusak Berat</strong>
                                otomatis berstatus <strong>Rusak</strong>.
                            </div>
                        </div>

                        <div class="copy-modal-footer">
                            <button type="submit" class="book-btn book-btn-primary" id="copyFormSubmit">Simpan Eksemplar</button>
                            <button type="button" class="book-btn book-btn-light" data-close-copy-modal>Batal</button>
                        </div>
                    </form>
                </div>
            </dialog>

            <!-- POPUP KONFIRMASI HAPUS EKSEMPLAR -->
            <dialog class="copy-modal copy-modal-small" id="copyDeleteModal" aria-labelledby="copyDeleteModalTitle">
                <div class="copy-modal-shell">
                    <div class="copy-modal-header">
                        <div>
                            <span class="copy-modal-eyebrow">KONFIRMASI</span>
                            <h2 id="copyDeleteModalTitle">Hapus Eksemplar?</h2>
                            <p>Pastikan nomor induk yang dipilih sudah benar.</p>
                        </div>
                        <button type="button" class="copy-modal-close" data-close-copy-modal aria-label="Tutup popup">&times;</button>
                    </div>

                    <form id="copyDeleteForm">
                        <input type="hidden" id="copyDeleteId" value="">
                        <div class="copy-modal-body">
                            <p class="copy-delete-message">
                                Anda akan menghapus eksemplar dengan nomor induk:
                                <strong id="copyDeleteNumber">-</strong>
                            </p>
                            <div class="copy-note copy-note-warning">
                                Eksemplar yang sudah tercatat pada riwayat transaksi tidak dapat dihapus.
                            </div>
                            <div class="copy-modal-alert" id="copyDeleteAlert" role="alert" aria-live="assertive" hidden></div>
                        </div>
                        <div class="copy-modal-footer">
                            <button type="submit" class="book-btn book-btn-danger" id="copyDeleteSubmit">Ya, Hapus</button>
                            <button type="button" class="book-btn book-btn-light" data-close-copy-modal>Batal</button>
                        </div>
                    </form>
                </div>
            </dialog>

            <div class="book-layout">

                <section class="book-panel">
                    <h2>Daftar Koleksi Buku</h2>
                    <p class="panel-help">Cari judul, pengarang, penerbit, atau ISBN; gunakan filter kategori untuk mempersempit daftar.</p>

                    <form class="book-filter" method="get" action="buku.php">
                        <div class="form-group">
                            <label for="q">Pencarian</label>
                            <input
                                class="form-control"
                                type="search"
                                id="q"
                                name="q"
                                value="<?= h($q) ?>"
                                placeholder="Cari judul, pengarang, ISBN..."
                            >
                        </div>
                        <div class="form-group">
                            <label for="kategori">Kategori</label>
                            <select class="form-control" id="kategori" name="kategori">
                                <option value="">Semua kategori</option>
                                <?php foreach ($kategoriList as $kategori): ?>
                                    <option value="<?= (int) $kategori['id_kategori'] ?>" <?= $filterKategori === (int) $kategori['id_kategori'] ? 'selected' : '' ?>>
                                        <?= h($kategori['nama_kategori']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="book-btn" type="submit">Cari</button>
                        <a class="book-btn book-btn-light" href="buku.php">Reset</a>
                    </form>

                    <div class="book-table-wrap">
                        <table class="book-table">
                            <thead>
                                <tr>
                                    <th>Buku</th>
                                    <th>Kategori / Rak</th>
                                    <th>Eksemplar</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$bukuList): ?>
                                <tr>
                                    <td colspan="4">
                                        <div class="book-empty">
                                            <?= $q !== '' || $filterKategori > 0
                                                ? 'Tidak ada buku yang cocok dengan pencarian.'
                                                : 'Belum ada data buku. Gunakan tombol Tambah Buku untuk memasukkan koleksi baru.' ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($bukuList as $buku): ?>
                                    <tr data-book-row-id="<?= (int) $buku['id_buku'] ?>">
                                        <td>
                                            <div class="book-info">
                                                <?php if (!empty($buku['foto_buku'])): ?>
                                                    <img
                                                        class="book-thumb"
                                                        src="../<?= h($buku['foto_buku']) ?>"
                                                        alt="Sampul <?= h($buku['judul_buku']) ?>"
                                                        loading="lazy"
                                                    >
                                                <?php else: ?>
                                                    <div class="book-thumb book-thumb-placeholder" aria-hidden="true">▤</div>
                                                <?php endif; ?>

                                                <div>
                                                    <div class="book-title"><?= h($buku['judul_buku']) ?></div>
                                                    <div class="book-subtitle">
                                                        <?= h($buku['pengarang'] ?: 'Pengarang belum diisi') ?>
                                                    </div>
                                                    <?php if (!empty($buku['isbn'])): ?>
                                                        <div class="book-subtitle">ISBN: <?= h($buku['isbn']) ?></div>
                                                    <?php endif; ?>
                                                    <?php if (!empty($buku['tahun_terbit'])): ?>
                                                        <div class="book-subtitle">Terbit <?= (int) $buku['tahun_terbit'] ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div><?= h($buku['nama_kategori'] ?? 'Belum dikategorikan') ?></div>
                                            <div class="book-subtitle">
                                                <?= h($buku['nama_rak'] ?? 'Rak belum ditentukan') ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="copy-badges">
                                                <span class="copy-badge"><?= (int) $buku['total_eksemplar'] ?> total</span>
                                                <span class="copy-badge available"><?= (int) $buku['jumlah_tersedia'] ?> tersedia</span>
                                                <span class="copy-badge borrowed"><?= (int) $buku['jumlah_dipinjam'] ?> dipinjam</span>
                                                <?php if ((int) $buku['jumlah_rusak'] + (int) $buku['jumlah_hilang'] > 0): ?>
                                                    <span class="copy-badge other"><?= (int) $buku['jumlah_rusak'] + (int) $buku['jumlah_hilang'] ?> rusak/hilang</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="book-actions">
                                                <button
                                                    type="button"
                                                    class="book-btn book-btn-light"
                                                    data-open-copy-modal
                                                    data-book-id="<?= (int) $buku['id_buku'] ?>"
                                                    data-book-title="<?= h($buku['judul_buku']) ?>"
                                                >
                                                    Kelola Eksemplar
                                                </button>

                                                <a class="book-btn book-btn-light" href="buku.php?edit=<?= (int) $buku['id_buku'] ?>">Edit</a>

                                                <form method="post" action="buku.php" onsubmit="return confirm('Hapus data judul buku ini? Penghapusan hanya dapat dilakukan jika buku belum memiliki eksemplar fisik.');">
                                                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_buku']) ?>">
                                                    <input type="hidden" name="aksi" value="hapus">
                                                    <input type="hidden" name="id_buku" value="<?= (int) $buku['id_buku'] ?>">
                                                    <button class="book-btn book-btn-danger" type="submit">Hapus</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="book-pagination">
                        <span>Menampilkan <?= $mulaiTampil ?>–<?= $akhirTampil ?> dari <?= $totalHasil ?> buku</span>

                        <?php if ($totalHalaman > 1): ?>
                            <nav class="pagination-links" aria-label="Halaman daftar buku">
                                <?php if ($page > 1): ?>
                                    <a href="<?= h(urlHalamanBuku($page - 1, $q, $filterKategori)) ?>" aria-label="Halaman sebelumnya">‹</a>
                                <?php endif; ?>

                                <?php
                                $awalHalaman = max(1, $page - 2);
                                $akhirHalaman = min($totalHalaman, $page + 2);
                                for ($nomor = $awalHalaman; $nomor <= $akhirHalaman; $nomor++):
                                ?>
                                    <?php if ($nomor === $page): ?>
                                        <span class="current" aria-current="page"><?= $nomor ?></span>
                                    <?php else: ?>
                                        <a href="<?= h(urlHalamanBuku($nomor, $q, $filterKategori)) ?>"><?= $nomor ?></a>
                                    <?php endif; ?>
                                <?php endfor; ?>

                                <?php if ($page < $totalHalaman): ?>
                                    <a href="<?= h(urlHalamanBuku($page + 1, $q, $filterKategori)) ?>" aria-label="Halaman berikutnya">›</a>
                                <?php endif; ?>
                            </nav>
                        <?php endif; ?>
                    </div>

                    <p class="book-footnote">
                        Jumlah eksemplar dihitung dari tabel <code>eksemplar</code>. Gunakan tombol <strong>Kelola Eksemplar</strong> untuk melihat dan mengelola nomor induk buku fisik langsung melalui popup, tanpa berpindah halaman.
                    </p>
                </section>

            </div>
        </main>
    </div>
</div>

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
    const modal = document.getElementById('bookModal');

    if (!modal) return;

    const closeButtons = modal.querySelectorAll('[data-close-book-modal]');

    closeButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            modal.close();
        });
    });

    // Klik pada area backdrop menutup popup.
    modal.addEventListener('click', function (event) {
        if (event.target === modal) {
            modal.close();
        }
    });

    // Buka otomatis untuk mode tambah, mode edit, atau saat validasi gagal.
    const bukaOtomatis = <?= $bukaModalBukuOtomatis ? 'true' : 'false' ?>;

    if (bukaOtomatis && typeof modal.showModal === 'function') {
        modal.showModal();
    }
})();

(function () {
    const csrfToken = <?= json_encode($_SESSION['csrf_buku'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

    const listModal = document.getElementById('copyListModal');
    const formModal = document.getElementById('copyFormModal');
    const deleteModal = document.getElementById('copyDeleteModal');

    const listTitle = document.getElementById('copyListModalTitle');
    const listMeta = document.getElementById('copyListBookMeta');
    const currentBookTitle = document.getElementById('copyCurrentBookTitle');
    const currentBookDetails = document.getElementById('copyCurrentBookDetails');
    const tableBody = document.getElementById('copyTableBody');
    const listAlert = document.getElementById('copyListAlert');

    const copyForm = document.getElementById('copyForm');
    const copyFormAction = document.getElementById('copyFormAction');
    const copyFormBookId = document.getElementById('copyFormBookId');
    const copyFormCopyId = document.getElementById('copyFormCopyId');
    const copyNumberInput = document.getElementById('copyNumberInput');
    const copyConditionInput = document.getElementById('copyConditionInput');
    const copyStatusInput = document.getElementById('copyStatusInput');
    const copyStatusField = document.getElementById('copyStatusField');
    const copyAddNote = document.getElementById('copyAddNote');
    const copyFormTitle = document.getElementById('copyFormModalTitle');
    const copyFormDescription = document.getElementById('copyFormModalDescription');
    const copyFormSubmit = document.getElementById('copyFormSubmit');
    const copyFormAlert = document.getElementById('copyFormAlert');

    const deleteForm = document.getElementById('copyDeleteForm');
    const deleteIdInput = document.getElementById('copyDeleteId');
    const deleteNumber = document.getElementById('copyDeleteNumber');
    const deleteSubmit = document.getElementById('copyDeleteSubmit');
    const deleteAlert = document.getElementById('copyDeleteAlert');

    const searchInput = document.getElementById('copySearch');
    const statusFilter = document.getElementById('copyStatusFilter');
    const conditionFilter = document.getElementById('copyConditionFilter');

    if (!listModal || !formModal || !deleteModal || !copyForm) return;

    let currentBookId = 0;
    let currentData = null;
    let currentItems = [];

    function angka(value) {
        return new Intl.NumberFormat('id-ID').format(Number(value || 0));
    }

    function tampilkanAlert(element, message, type) {
        if (!element) return;
        element.textContent = message || '';
        element.className = 'copy-modal-alert ' + (type === 'success' ? 'is-success' : 'is-error');
        element.hidden = !message;
    }

    function sembunyikanAlert(element) {
        if (!element) return;
        element.hidden = true;
        element.textContent = '';
        element.className = 'copy-modal-alert';
    }

    function buatSel(teks, className) {
        const cell = document.createElement('td');
        cell.textContent = teks == null || teks === '' ? '-' : String(teks);
        if (className) cell.className = className;
        return cell;
    }

    function buatTombol(teks, className, handler) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = className;
        button.textContent = teks;
        button.addEventListener('click', handler);
        return button;
    }

    function labelKondisi(kondisi) {
        const map = {
            'baik': 'Baik',
            'rusak ringan': 'Rusak Ringan',
            'rusak berat': 'Rusak Berat'
        };
        return map[kondisi] || kondisi || '-';
    }

    function labelStatus(status) {
        const map = {
            'tersedia': ['Tersedia', 'copy-badge-available'],
            'dipinjam': ['Dipinjam', 'copy-badge-loaned'],
            'rusak': ['Rusak', 'copy-badge-damaged'],
            'hilang': ['Hilang', 'copy-badge-lost']
        };
        return map[status] || [status || '-', 'copy-badge-damaged'];
    }

    function formatTanggal(value) {
        if (!value) return '-';
        const datePart = String(value).substring(0, 10);
        const parts = datePart.split('-');
        return parts.length === 3 ? parts.reverse().join('-') : datePart;
    }

    function perbaruiRingkasan(data) {
        const ringkasan = data.ringkasan || {};
        document.getElementById('copyStatTotal').textContent = angka(ringkasan.total);
        document.getElementById('copyStatAvailable').textContent = angka(ringkasan.tersedia);
        document.getElementById('copyStatLoaned').textContent = angka(ringkasan.dipinjam);
        document.getElementById('copyStatDamaged').textContent = angka(ringkasan.rusak);
        document.getElementById('copyStatLost').textContent = angka(ringkasan.hilang);

        const global = data.ringkasan_global || {};
        const globalFields = [
            ['summaryJumlahJudul', global.jumlah_judul],
            ['summaryTotalEksemplar', global.total_eksemplar],
            ['summaryEksemplarTersedia', global.tersedia],
            ['summaryEksemplarDipinjam', global.dipinjam]
        ];

        globalFields.forEach(function (field) {
            const element = document.getElementById(field[0]);
            if (element) element.textContent = angka(field[1]);
        });

        const row = document.querySelector('[data-book-row-id="' + String(currentBookId) + '"]');
        if (row) {
            const badges = row.querySelector('.copy-badges');
            if (badges) {
                badges.replaceChildren();

                const daftarBadge = [
                    [ringkasan.total, 'total', ''],
                    [ringkasan.tersedia, 'tersedia', 'available'],
                    [ringkasan.dipinjam, 'dipinjam', 'borrowed']
                ];

                if (Number(ringkasan.rusak || 0) + Number(ringkasan.hilang || 0) > 0) {
                    daftarBadge.push([
                        Number(ringkasan.rusak || 0) + Number(ringkasan.hilang || 0),
                        'rusak/hilang',
                        'other'
                    ]);
                }

                daftarBadge.forEach(function (item) {
                    const badge = document.createElement('span');
                    badge.className = 'copy-badge' + (item[2] ? ' ' + item[2] : '');
                    badge.textContent = angka(item[0]) + ' ' + item[1];
                    badges.appendChild(badge);
                });
            }
        }
    }

    function renderDaftar() {
        if (!currentData) return;

        const keyword = (searchInput.value || '').trim().toLocaleLowerCase('id-ID');
        const status = statusFilter.value;
        const kondisi = conditionFilter.value;

        const hasil = currentItems.filter(function (item) {
            const cocokNomor = String(item.nomor_induk_buku || '').toLocaleLowerCase('id-ID').includes(keyword);
            const cocokStatus = !status || item.status_ketersediaan === status;
            const cocokKondisi = !kondisi || item.kondisi_fisik === kondisi;
            return cocokNomor && cocokStatus && cocokKondisi;
        });

        tableBody.replaceChildren();

        if (hasil.length === 0) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 6;
            cell.className = 'copy-empty';
            cell.textContent = currentItems.length === 0
                ? 'Belum ada eksemplar untuk judul buku ini. Klik Tambah Eksemplar untuk memulai.'
                : 'Tidak ada eksemplar yang sesuai dengan pencarian atau filter.';
            row.appendChild(cell);
            tableBody.appendChild(row);
            return;
        }

        hasil.forEach(function (item, index) {
            const row = document.createElement('tr');
            row.appendChild(buatSel(index + 1));
            row.appendChild(buatSel(item.nomor_induk_buku, 'copy-number'));
            row.appendChild(buatSel(labelKondisi(item.kondisi_fisik)));

            const statusCell = document.createElement('td');
            const statusInfo = labelStatus(item.status_ketersediaan);
            const badge = document.createElement('span');
            badge.className = 'copy-badge ' + statusInfo[1];
            badge.textContent = statusInfo[0];
            statusCell.appendChild(badge);
            row.appendChild(statusCell);

            row.appendChild(buatSel(formatTanggal(item.created_at)));

            const actionCell = document.createElement('td');
            const actionWrap = document.createElement('div');
            actionWrap.className = 'copy-row-actions';

            if (item.status_ketersediaan === 'dipinjam') {
                const info = document.createElement('span');
                info.className = 'copy-action-disabled';
                info.textContent = 'Sedang dipinjam';
                actionWrap.appendChild(info);
            } else {
                actionWrap.appendChild(buatTombol('Edit', 'copy-action-edit', function () {
                    bukaFormEdit(item);
                }));

                actionWrap.appendChild(buatTombol('Hapus', 'copy-action-delete', function () {
                    bukaKonfirmasiHapus(item);
                }));
            }

            actionCell.appendChild(actionWrap);
            row.appendChild(actionCell);
            tableBody.appendChild(row);
        });
    }

    function perbaruiData(data) {
        currentData = data;
        currentItems = Array.isArray(data.daftar) ? data.daftar : [];

        const buku = data.buku || {};
        currentBookTitle.textContent = buku.judul_buku || '-';
        listTitle.textContent = 'Kelola Eksemplar';
        listMeta.textContent = 'Inventaris fisik untuk judul buku ini';

        const detail = [];
        if (buku.isbn) detail.push('ISBN: ' + buku.isbn);
        if (buku.pengarang) detail.push('Pengarang: ' + buku.pengarang);
        if (buku.penerbit) detail.push('Penerbit: ' + buku.penerbit);
        currentBookDetails.textContent = detail.join('  •  ') || 'Informasi tambahan buku tidak tersedia.';

        perbaruiRingkasan(data);
        renderDaftar();
    }

    async function ambilJson(url, options) {
        const response = await fetch(url, options || {});
        let hasil;

        try {
            hasil = await response.json();
        } catch (error) {
            throw new Error('Server memberikan respons yang tidak dapat dibaca. Silakan muat ulang halaman.');
        }

        if (!response.ok || !hasil || hasil.ok !== true) {
            throw new Error((hasil && hasil.message) || 'Permintaan tidak dapat diproses.');
        }

        return hasil;
    }

    async function bukaDaftarEksemplar(button) {
        currentBookId = Number(button.dataset.bookId || 0);
        const judul = button.dataset.bookTitle || 'Buku';
        currentData = null;
        currentItems = [];

        listTitle.textContent = 'Kelola Eksemplar';
        currentBookTitle.textContent = judul;
        currentBookDetails.textContent = '';
        listMeta.textContent = 'Memuat inventaris buku...';
        tableBody.innerHTML = '<tr><td colspan="6" class="copy-empty">Memuat daftar eksemplar...</td></tr>';
        sembunyikanAlert(listAlert);

        searchInput.value = '';
        statusFilter.value = '';
        conditionFilter.value = '';

        if (!listModal.open) listModal.showModal();

        try {
            const hasil = await ambilJson(
                'buku.php?ajax=daftar_eksemplar&id=' + encodeURIComponent(currentBookId),
                { headers: { 'X-Requested-With': 'XMLHttpRequest' } }
            );
            perbaruiData(hasil.data);
        } catch (error) {
            tampilkanAlert(listAlert, error.message, 'error');
            tableBody.innerHTML = '<tr><td colspan="6" class="copy-empty">Daftar eksemplar gagal dimuat.</td></tr>';
        }
    }

    function bukaFormTambah() {
        copyForm.reset();
        sembunyikanAlert(copyFormAlert);

        copyFormAction.value = 'eksemplar_tambah';
        copyFormBookId.value = String(currentBookId);
        copyFormCopyId.value = '';
        copyNumberInput.value = '';
        copyConditionInput.value = 'baik';
        copyStatusInput.value = 'tersedia';

        copyFormTitle.textContent = 'Tambah Eksemplar';
        copyFormDescription.textContent = 'Masukkan nomor induk sesuai nomor inventaris buku fisik.';
        copyFormSubmit.textContent = 'Simpan Eksemplar';
        copyStatusField.hidden = true;
        copyStatusInput.required = false;
        copyAddNote.hidden = false;

        if (!formModal.open) formModal.showModal();
        window.setTimeout(function () { copyNumberInput.focus(); }, 30);
    }

    function bukaFormEdit(item) {
        copyForm.reset();
        sembunyikanAlert(copyFormAlert);

        copyFormAction.value = 'eksemplar_edit';
        copyFormBookId.value = String(currentBookId);
        copyFormCopyId.value = String(item.id_eksemplar);
        copyNumberInput.value = item.nomor_induk_buku || '';
        copyConditionInput.value = item.kondisi_fisik || 'baik';
        copyStatusInput.value = item.status_ketersediaan || 'tersedia';

        copyFormTitle.textContent = 'Edit Eksemplar';
        copyFormDescription.textContent = 'Perbarui data inventaris fisik buku yang dipilih.';
        copyFormSubmit.textContent = 'Simpan Perubahan';
        copyStatusField.hidden = false;
        copyStatusInput.required = true;
        copyAddNote.hidden = true;

        if (!formModal.open) formModal.showModal();
        window.setTimeout(function () { copyNumberInput.focus(); }, 30);
    }

    function bukaKonfirmasiHapus(item) {
        deleteIdInput.value = String(item.id_eksemplar);
        deleteNumber.textContent = item.nomor_induk_buku || '-';
        sembunyikanAlert(deleteAlert);
        if (!deleteModal.open) deleteModal.showModal();
    }

    async function kirimAksi(formData, submitButton, alertElement) {
        if (submitButton) submitButton.disabled = true;

        formData.append('csrf_token', csrfToken);

        try {
            const hasil = await ambilJson('buku.php', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            perbaruiData(hasil.data);
            tampilkanAlert(listAlert, hasil.message || 'Perubahan berhasil disimpan.', 'success');

            return true;
        } catch (error) {
            tampilkanAlert(alertElement || listAlert, error.message, 'error');
            return false;
        } finally {
            if (submitButton) submitButton.disabled = false;
        }
    }

    copyForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        sembunyikanAlert(copyFormAlert);

        const nomor = copyNumberInput.value.trim();
        if (!nomor) {
            tampilkanAlert(copyFormAlert, 'Nomor induk buku wajib diisi.', 'error');
            copyNumberInput.focus();
            return;
        }

        const formData = new FormData(copyForm);
        formData.set('id_buku', String(currentBookId));

        const berhasil = await kirimAksi(formData, copyFormSubmit, copyFormAlert);
        if (berhasil) {
            formModal.close();
        }
    });

    deleteForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        sembunyikanAlert(deleteAlert);

        const formData = new FormData();
        formData.set('aksi', 'eksemplar_hapus');
        formData.set('id_buku', String(currentBookId));
        formData.set('id_eksemplar', deleteIdInput.value);

        const berhasil = await kirimAksi(formData, deleteSubmit, deleteAlert);
        if (berhasil) {
            deleteModal.close();
        }
    });

    document.querySelectorAll('[data-open-copy-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            bukaDaftarEksemplar(button);
        });
    });

    document.getElementById('openAddCopyForm').addEventListener('click', bukaFormTambah);

    copyConditionInput.addEventListener('change', function () {
        if (copyStatusField.hidden) return;

        if (copyConditionInput.value !== 'baik' && copyStatusInput.value === 'tersedia') {
            copyStatusInput.value = 'rusak';
        } else if (copyConditionInput.value === 'baik' && copyStatusInput.value === 'rusak') {
            copyStatusInput.value = 'tersedia';
        }
    });

    searchInput.addEventListener('input', renderDaftar);
    statusFilter.addEventListener('change', renderDaftar);
    conditionFilter.addEventListener('change', renderDaftar);

    document.querySelectorAll('[data-close-copy-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            const dialog = button.closest('dialog');
            if (dialog && dialog.open) dialog.close();
        });
    });

    [listModal, formModal, deleteModal].forEach(function (dialog) {
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });
    });
})();
</script>

</body>
</html>
