<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['admin_id']) || (int) $_SESSION['admin_id'] < 1) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/koneksi.php';

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function ident(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Nama kolom database tidak valid.');
    }
    return '`' . $name . '`';
}

function findCol(array $columns, array $candidates): ?string
{
    $map = [];
    foreach ($columns as $column) {
        $map[strtolower((string) $column['Field'])] = (string) $column['Field'];
    }

    foreach ($candidates as $candidate) {
        if (isset($map[strtolower($candidate)])) {
            return $map[strtolower($candidate)];
        }
    }

    return null;
}

function readColumns(PDO $pdo, string $table): array
{
    return $pdo->query('SHOW COLUMNS FROM ' . ident($table))->fetchAll(PDO::FETCH_ASSOC);
}

function isValidDate(string $date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function redirectPeminjaman(): void
{
    header('Location: peminjaman.php');
    exit;
}

if (empty($_SESSION['csrf_peminjaman'])) {
    $_SESSION['csrf_peminjaman'] = bin2hex(random_bytes(32));
}

$error = '';
$flash = (string) ($_SESSION['flash_peminjaman'] ?? '');
unset($_SESSION['flash_peminjaman']);
$dbError = '';

$siswaList = [];
$guruList = [];
$teacherSupportReady = false;
$teacherSupportMessage = '';
$eksemplarTersedia = [];
$eksemplarLookup = [];
$bukuTersedia = [];
$transaksiList = [];
$jumlahTransaksi = 0;
$jumlahAktif = 0;
$jumlahTerlambat = 0;
$q = trim((string) ($_GET['q'] ?? ''));

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Koneksi PDO tidak ditemukan. Periksa config/koneksi.php.');
    }

    $siswaCols = readColumns($pdo, 'siswa');
    $studentIdCol = findCol($siswaCols, ['id_siswa']);
    $studentNameCol = findCol($siswaCols, ['nama_siswa', 'nama', 'nama_lengkap']);
    $studentNisnCol = findCol($siswaCols, ['nis', 'nisn']);
    $studentLevelCol = findCol($siswaCols, ['tingkat']);
    $studentClassCol = findCol($siswaCols, ['kelas']);

    if (!$studentIdCol || !$studentNameCol) {
        throw new RuntimeException(
            'Tabel siswa harus memiliki id_siswa dan kolom nama (nama_siswa, nama, atau nama_lengkap).'
        );
    }

    // Dukungan peminjaman guru memerlukan tabel guru dan kolom id_guru pada tabel peminjaman.
    $peminjamanCols = readColumns($pdo, 'peminjaman');
    $loanStudentCol = findCol($peminjamanCols, ['id_siswa']);
    $loanTeacherCol = findCol($peminjamanCols, ['id_guru']);
    $studentLoanColumn = null;
    $teacherLoanColumn = null;

    foreach ($peminjamanCols as $column) {
        $fieldName = strtolower((string) $column['Field']);

        if ($fieldName === 'id_siswa') {
            $studentLoanColumn = $column;
        }

        if ($fieldName === 'id_guru') {
            $teacherLoanColumn = $column;
        }
    }

    $guruCols = [];
    $teacherIdCol = null;
    $teacherNameCol = null;
    try {
        $guruCols = readColumns($pdo, 'guru');
        $teacherIdCol = findCol($guruCols, ['id_guru']);
        $teacherNameCol = findCol($guruCols, ['nama_guru', 'nama', 'nama_lengkap']);
    } catch (Throwable $e) {
        $guruCols = [];
    }

    $teacherSupportReady = (bool) (
        $loanStudentCol
        && $loanTeacherCol
        && $studentLoanColumn
        && strtoupper((string) ($studentLoanColumn['Null'] ?? 'NO')) === 'YES'
        && $teacherLoanColumn
        && strtoupper((string) ($teacherLoanColumn['Null'] ?? 'NO')) === 'YES'
        && $teacherIdCol
        && $teacherNameCol
    );

    if (!$teacherSupportReady) {
        $teacherSupportMessage = 'Peminjaman guru belum aktif. Pastikan tabel guru tersedia dan migrasi kolom id_guru pada tabel peminjaman sudah dijalankan. Lihat file migrasi_peminjaman_guru.sql.';
    }

    // Pastikan tabel detail sudah dibuat menggunakan file SQL yang disediakan.
    try {
        readColumns($pdo, 'detail_peminjaman');
    } catch (Throwable $e) {
        throw new RuntimeException(
            'Tabel detail_peminjaman belum tersedia. Jalankan file database/detail_peminjaman.sql di phpMyAdmin, kemudian muat ulang halaman.'
        );
    }

    // Simpan transaksi peminjaman baru.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';

        if (
            !is_string($token)
            || empty($_SESSION['csrf_peminjaman'])
            || !hash_equals($_SESSION['csrf_peminjaman'], $token)
        ) {
            $error = 'Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.';
        } else {
            try {
                $aksiPost = $_POST['aksi'] ?? '';
                if (!is_string($aksiPost) || $aksiPost !== 'simpan') {
                    throw new InvalidArgumentException('Aksi tidak dikenali.');
                }

                $jenisRaw = $_POST['jenis_peminjam'] ?? 'siswa';
                $idPeminjamValue = $_POST['id_peminjam'] ?? '';
                $tanggalPinjamValue = $_POST['tanggal_pinjam'] ?? '';
                $batasKembaliValue = $_POST['batas_kembali'] ?? '';

                $jenisPeminjam = is_scalar($jenisRaw) ? trim((string) $jenisRaw) : '';
                $idPeminjamRaw = is_scalar($idPeminjamValue) ? trim((string) $idPeminjamValue) : '';
                $tanggalPinjam = is_scalar($tanggalPinjamValue) ? trim((string) $tanggalPinjamValue) : '';
                $batasKembali = is_scalar($batasKembaliValue) ? trim((string) $batasKembaliValue) : '';
                $idEksemplarRaw = $_POST['id_eksemplar'] ?? [];

                if (!in_array($jenisPeminjam, ['siswa', 'guru'], true)) {
                    throw new InvalidArgumentException('Jenis peminjam tidak valid.');
                }

                if ($idPeminjamRaw === '' || !ctype_digit($idPeminjamRaw) || (int) $idPeminjamRaw < 1) {
                    throw new InvalidArgumentException('Pilih siswa atau guru yang akan meminjam buku.');
                }

                if ($jenisPeminjam === 'guru' && !$teacherSupportReady) {
                    throw new InvalidArgumentException($teacherSupportMessage);
                }

                if (!is_array($idEksemplarRaw)) {
                    throw new InvalidArgumentException('Pilihan eksemplar tidak valid.');
                }

                $idEksemplar = [];
                foreach ($idEksemplarRaw as $value) {
                    if (!is_scalar($value)) {
                        throw new InvalidArgumentException('Terdapat ID eksemplar yang tidak valid.');
                    }

                    $value = trim((string) $value);
                    if ($value === '') {
                        continue;
                    }
                    if (!ctype_digit($value) || (int) $value < 1) {
                        throw new InvalidArgumentException('Terdapat ID eksemplar yang tidak valid.');
                    }
                    $idEksemplar[] = (int) $value;
                }

                $idEksemplar = array_values(array_unique($idEksemplar));

                if (!$idEksemplar) {
                    throw new InvalidArgumentException('Pilih minimal satu buku yang tersedia.');
                }

                if (!isValidDate($tanggalPinjam)) {
                    throw new InvalidArgumentException('Tanggal peminjaman tidak valid.');
                }

                if (!isValidDate($batasKembali)) {
                    throw new InvalidArgumentException('Batas pengembalian tidak valid.');
                }

                if ($tanggalPinjam > date('Y-m-d')) {
                    throw new InvalidArgumentException('Tanggal peminjaman tidak boleh setelah hari ini.');
                }

                if ($batasKembali < $tanggalPinjam) {
                    throw new InvalidArgumentException('Batas pengembalian tidak boleh sebelum tanggal peminjaman.');
                }

                $idAdmin = (int) $_SESSION['admin_id'];
                if ($idAdmin < 1) {
                    throw new RuntimeException('ID admin pada sesi tidak valid. Silakan login kembali.');
                }

                $pdo->beginTransaction();

                if ($jenisPeminjam === 'siswa') {
                    $borrowerCheck = $pdo->prepare(
                        'SELECT ' . ident($studentIdCol) . ' FROM `siswa` WHERE '
                        . ident($studentIdCol) . ' = ? FOR UPDATE'
                    );
                    $borrowerCheck->execute([(int) $idPeminjamRaw]);

                    if (!$borrowerCheck->fetchColumn()) {
                        throw new InvalidArgumentException('Data siswa tidak ditemukan.');
                    }

                    // Blokir siswa jika masih memiliki minimal satu eksemplar yang terlambat dikembalikan.
                    $overdueCheck = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM peminjaman p
                         INNER JOIN detail_peminjaman dp ON dp.id_peminjaman = p.id_peminjaman
                         WHERE p.id_siswa = ?
                           AND dp.status_detail = 'dipinjam'
                           AND p.batas_kembali < CURRENT_DATE()"
                    );
                    $overdueCheck->execute([(int) $idPeminjamRaw]);
                    $overdueCount = (int) $overdueCheck->fetchColumn();

                    if ($overdueCount > 0) {
                        throw new InvalidArgumentException(
                            'Peminjaman ditolak. Siswa masih memiliki ' . $overdueCount
                            . ' eksemplar yang melewati batas pengembalian. Kembalikan seluruh buku terlambat terlebih dahulu.'
                        );
                    }

                } else {
                    $borrowerCheck = $pdo->prepare(
                        'SELECT ' . ident($teacherIdCol) . ' FROM `guru` WHERE '
                        . ident($teacherIdCol) . ' = ? FOR UPDATE'
                    );
                    $borrowerCheck->execute([(int) $idPeminjamRaw]);

                    if (!$borrowerCheck->fetchColumn()) {
                        throw new InvalidArgumentException('Data guru tidak ditemukan.');
                    }
                }

                // Kunci dan validasi setiap eksemplar untuk mencegah peminjaman ganda.
                $copyCheck = $pdo->prepare(
                    'SELECT id_eksemplar, id_buku, nomor_induk_buku, status_ketersediaan
                     FROM eksemplar
                     WHERE id_eksemplar = ?
                     FOR UPDATE'
                );

                $copiesToBorrow = [];
                foreach ($idEksemplar as $copyId) {
                    $copyCheck->execute([$copyId]);
                    $copy = $copyCheck->fetch(PDO::FETCH_ASSOC);

                    if (!$copy) {
                        throw new InvalidArgumentException('Salah satu eksemplar tidak ditemukan. Muat ulang halaman dan coba kembali.');
                    }

                    if ($copy['status_ketersediaan'] !== 'tersedia') {
                        throw new InvalidArgumentException(
                            'Eksemplar nomor induk ' . $copy['nomor_induk_buku']
                            . ' tidak lagi tersedia. Pilih eksemplar lain.'
                        );
                    }

                    $copiesToBorrow[] = $copy;
                }

                // Gunakan kode sementara di dalam transaksi, lalu ganti dengan PJM- + angka.
                // Nomor diambil dari ID transaksi agar unik dan tidak memakai huruf acak.
                $kodeSementara = 'TMP-' . strtoupper(bin2hex(random_bytes(12)));

                if ($teacherSupportReady) {
                    $idSiswaInsert = $jenisPeminjam === 'siswa' ? (int) $idPeminjamRaw : null;
                    $idGuruInsert = $jenisPeminjam === 'guru' ? (int) $idPeminjamRaw : null;

                    $insertLoan = $pdo->prepare(
                        'INSERT INTO peminjaman
                            (kode_peminjaman, id_admin, id_siswa, id_guru, tanggal_pinjam, batas_kembali, status_transaksi)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    $insertLoan->execute([
                        $kodeSementara,
                        $idAdmin,
                        $idSiswaInsert,
                        $idGuruInsert,
                        $tanggalPinjam,
                        $batasKembali,
                        'dipinjam',
                    ]);
                } else {
                    // Mode kompatibilitas: peminjaman siswa tetap berjalan sebelum migrasi guru dipasang.
                    $insertLoan = $pdo->prepare(
                        'INSERT INTO peminjaman
                            (kode_peminjaman, id_admin, id_siswa, tanggal_pinjam, batas_kembali, status_transaksi)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $insertLoan->execute([
                        $kodeSementara,
                        $idAdmin,
                        (int) $idPeminjamRaw,
                        $tanggalPinjam,
                        $batasKembali,
                        'dipinjam',
                    ]);
                }

                $idPeminjaman = (int) $pdo->lastInsertId();
                if ($idPeminjaman < 1) {
                    throw new RuntimeException('ID transaksi peminjaman tidak berhasil dibuat.');
                }

                $nomorUrut = $idPeminjaman;
                $checkLoanCode = $pdo->prepare(
                    'SELECT 1
                     FROM peminjaman
                     WHERE kode_peminjaman = ?
                       AND id_peminjaman <> ?
                     LIMIT 1'
                );

                do {
                    $kodePeminjaman = 'PJM-' . str_pad((string) $nomorUrut, 4, '0', STR_PAD_LEFT);
                    $checkLoanCode->execute([$kodePeminjaman, $idPeminjaman]);
                    $kodeSudahDipakai = (bool) $checkLoanCode->fetchColumn();

                    if ($kodeSudahDipakai) {
                        $nomorUrut++;
                    }
                } while ($kodeSudahDipakai);

                $updateLoanCode = $pdo->prepare(
                    'UPDATE peminjaman SET kode_peminjaman = ? WHERE id_peminjaman = ?'
                );
                $updateLoanCode->execute([$kodePeminjaman, $idPeminjaman]);

                if ($updateLoanCode->rowCount() !== 1) {
                    throw new RuntimeException('Kode transaksi peminjaman gagal diperbarui.');
                }

                $insertDetail = $pdo->prepare(
                    'INSERT INTO detail_peminjaman (id_peminjaman, id_eksemplar, status_detail)
                     VALUES (?, ?, ?)'
                );
                $updateCopy = $pdo->prepare(
                    "UPDATE eksemplar
                     SET status_ketersediaan = 'dipinjam'
                     WHERE id_eksemplar = ?
                       AND status_ketersediaan = 'tersedia'"
                );

                foreach ($copiesToBorrow as $copy) {
                    $insertDetail->execute([
                        $idPeminjaman,
                        (int) $copy['id_eksemplar'],
                        'dipinjam',
                    ]);

                    $updateCopy->execute([(int) $copy['id_eksemplar']]);

                    if ($updateCopy->rowCount() !== 1) {
                        throw new RuntimeException(
                            'Status salah satu eksemplar berubah saat transaksi diproses. Tidak ada perubahan yang disimpan; silakan coba kembali.'
                        );
                    }
                }

                $pdo->commit();
                $_SESSION['flash_peminjaman'] = 'Peminjaman berhasil dicatat dengan kode ' . $kodePeminjaman . '.';
                redirectPeminjaman();

            } catch (InvalidArgumentException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $e->getMessage();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Kesalahan simpan peminjaman: ' . $e->getMessage());

                if ($e instanceof RuntimeException && str_starts_with($e->getMessage(), 'Status salah satu eksemplar')) {
                    $error = $e->getMessage();
                } else {
                    $error = 'Transaksi gagal disimpan. Periksa ID admin pada sesi, relasi database, dan konfigurasi tabel.';
                }
            }
        }
    }

    // Daftar siswa beserta jumlah eksemplar terlambat untuk menampilkan status blokir.
    $studentSelect = 'SELECT s.' . ident($studentIdCol) . ' AS id_siswa, '
        . 's.' . ident($studentNameCol) . ' AS nama_siswa'
        . ($studentNisnCol ? ', s.' . ident($studentNisnCol) . ' AS nomor_identitas' : '')
        . ($studentLevelCol ? ', s.' . ident($studentLevelCol) . ' AS tingkat' : '')
        . ($studentClassCol ? ', s.' . ident($studentClassCol) . ' AS kelas' : '')
        . ", (SELECT COUNT(*)
              FROM peminjaman p
              INNER JOIN detail_peminjaman dp ON dp.id_peminjaman = p.id_peminjaman
              WHERE p.id_siswa = s." . ident($studentIdCol) . "
                AND dp.status_detail = 'dipinjam'
                AND p.batas_kembali < CURRENT_DATE()) AS jumlah_terlambat
           FROM siswa s
           ORDER BY s." . ident($studentNameCol) . " ASC";
    $siswaList = $pdo->query($studentSelect)->fetchAll(PDO::FETCH_ASSOC);

    // Daftar guru hanya ditampilkan jika relasi guru pada tabel peminjaman sudah siap.
    if ($teacherSupportReady) {
        $teacherSelect = 'SELECT ' . ident($teacherIdCol) . ' AS id_guru, '
            . ident($teacherNameCol) . ' AS nama_guru
            FROM guru
            ORDER BY ' . ident($teacherNameCol) . ' ASC';
        $guruList = $pdo->query($teacherSelect)->fetchAll(PDO::FETCH_ASSOC);
    }

    // Kolom metadata buku dibuat fleksibel agar tetap cocok dengan variasi struktur database.
    $bukuCols = readColumns($pdo, 'buku');
    $bookAuthorCol = findCol($bukuCols, ['pengarang', 'penulis', 'nama_pengarang']);
    $bookPublisherCol = findCol($bukuCols, ['penerbit', 'nama_penerbit']);
    $authorSelect = $bookAuthorCol ? ', b.' . ident($bookAuthorCol) . ' AS pengarang' : ", '' AS pengarang";
    $publisherSelect = $bookPublisherCol ? ', b.' . ident($bookPublisherCol) . ' AS penerbit' : ", '' AS penerbit";

    // Data semua eksemplar dipakai untuk mengenali nomor induk dan menampilkan statusnya.
    $lookupSql = "SELECT e.id_eksemplar, e.id_buku, e.nomor_induk_buku,
                         e.status_ketersediaan, b.judul_buku"
        . $authorSelect . $publisherSelect . "
                  FROM eksemplar e
                  INNER JOIN buku b ON b.id_buku = e.id_buku
                  ORDER BY e.nomor_induk_buku ASC";
    $eksemplarLookup = $pdo->query($lookupSql)->fetchAll(PDO::FETCH_ASSOC);

    // Pilihan eksemplar yang masih tersedia untuk transaksi peminjaman.
    $eksemplarTersedia = array_values(array_filter(
        $eksemplarLookup,
        static function (array $copy): bool {
            return (string) $copy['status_ketersediaan'] === 'tersedia';
        }
    ));

    // Kelompokkan eksemplar tersedia berdasarkan judul buku.
    $bukuTersediaMap = [];
    foreach ($eksemplarTersedia as $copy) {
        $bookId = (int) $copy['id_buku'];

        if (!isset($bukuTersediaMap[$bookId])) {
            $bukuTersediaMap[$bookId] = [
                'id_buku' => $bookId,
                'judul_buku' => (string) $copy['judul_buku'],
                'pengarang' => (string) ($copy['pengarang'] ?? ''),
                'penerbit' => (string) ($copy['penerbit'] ?? ''),
                'eksemplar' => [],
            ];
        }

        $bukuTersediaMap[$bookId]['eksemplar'][] = [
            'id_eksemplar' => (int) $copy['id_eksemplar'],
            'nomor_induk_buku' => (string) $copy['nomor_induk_buku'],
        ];
    }
    $bukuTersedia = array_values($bukuTersediaMap);

    // Ringkasan seluruh transaksi, transaksi aktif, dan keterlambatan.
    $jumlahTransaksi = (int) $pdo->query(
        'SELECT COUNT(*) FROM peminjaman'
    )->fetchColumn();

    // Hitung transaksi aktif berdasarkan eksemplar yang benar-benar masih dipinjam.
    // COUNT DISTINCT menjaga satu transaksi tetap dihitung satu kali meskipun memuat banyak buku.
    $jumlahAktif = (int) $pdo->query(
        "SELECT COUNT(DISTINCT p.id_peminjaman)
         FROM peminjaman p
         INNER JOIN detail_peminjaman dp ON dp.id_peminjaman = p.id_peminjaman
         WHERE dp.status_detail = 'dipinjam'"
    )->fetchColumn();

    // Transaksi terlambat dihitung hanya jika masih ada eksemplar yang belum dikembalikan.
    $jumlahTerlambat = (int) $pdo->query(
        "SELECT COUNT(DISTINCT p.id_peminjaman)
         FROM peminjaman p
         INNER JOIN detail_peminjaman dp ON dp.id_peminjaman = p.id_peminjaman
         WHERE dp.status_detail = 'dipinjam'
           AND p.batas_kembali < CURRENT_DATE()"
    )->fetchColumn();

    // Daftar transaksi siswa dan guru; satu transaksi dapat berisi beberapa eksemplar.
    if ($teacherSupportReady) {
        $sqlList = '
            SELECT
                p.id_peminjaman,
                p.kode_peminjaman,
                p.tanggal_pinjam,
                p.batas_kembali,
                p.status_transaksi,
                CASE WHEN p.id_guru IS NOT NULL THEN "Guru" ELSE "Siswa" END AS jenis_peminjam,
                COALESCE(g.' . ident($teacherNameCol) . ', s.' . ident($studentNameCol) . ') AS nama_peminjam,
                COUNT(DISTINCT dp.id_eksemplar) AS jumlah_buku,
                GROUP_CONCAT(
                    DISTINCT CONCAT(b.judul_buku, " [", e.nomor_induk_buku, "]")
                    ORDER BY b.judul_buku
                    SEPARATOR ", "
                ) AS daftar_buku
            FROM peminjaman p
            LEFT JOIN siswa s ON s.' . ident($studentIdCol) . ' = p.id_siswa
            LEFT JOIN guru g ON g.' . ident($teacherIdCol) . ' = p.id_guru
            LEFT JOIN detail_peminjaman dp ON dp.id_peminjaman = p.id_peminjaman
            LEFT JOIN eksemplar e ON e.id_eksemplar = dp.id_eksemplar
            LEFT JOIN buku b ON b.id_buku = e.id_buku';
    } else {
        $sqlList = '
            SELECT
                p.id_peminjaman,
                p.kode_peminjaman,
                p.tanggal_pinjam,
                p.batas_kembali,
                p.status_transaksi,
                "Siswa" AS jenis_peminjam,
                s.' . ident($studentNameCol) . ' AS nama_peminjam,
                COUNT(DISTINCT dp.id_eksemplar) AS jumlah_buku,
                GROUP_CONCAT(
                    DISTINCT CONCAT(b.judul_buku, " [", e.nomor_induk_buku, "]")
                    ORDER BY b.judul_buku
                    SEPARATOR ", "
                ) AS daftar_buku
            FROM peminjaman p
            INNER JOIN siswa s ON s.' . ident($studentIdCol) . ' = p.id_siswa
            LEFT JOIN detail_peminjaman dp ON dp.id_peminjaman = p.id_peminjaman
            LEFT JOIN eksemplar e ON e.id_eksemplar = dp.id_eksemplar
            LEFT JOIN buku b ON b.id_buku = e.id_buku';
    }

    $params = [];
    if ($q !== '') {
        $nameSearch = $teacherSupportReady
            ? 'COALESCE(g.' . ident($teacherNameCol) . ', s.' . ident($studentNameCol) . ')'
            : 's.' . ident($studentNameCol);

        $sqlList .= ' WHERE (
            ' . $nameSearch . ' LIKE ?
            OR p.kode_peminjaman LIKE ?
            OR b.judul_buku LIKE ?
        )';
        $like = '%' . $q . '%';
        $params = [$like, $like, $like];
    }

    if ($teacherSupportReady) {
        $sqlList .= '
            GROUP BY p.id_peminjaman, p.kode_peminjaman, p.tanggal_pinjam,
                     p.batas_kembali, p.status_transaksi,
                     p.id_siswa, p.id_guru,
                     s.' . ident($studentNameCol) . ',
                     g.' . ident($teacherNameCol) . '
            ORDER BY p.id_peminjaman DESC
            LIMIT 100';
    } else {
        $sqlList .= '
            GROUP BY p.id_peminjaman, p.kode_peminjaman, p.tanggal_pinjam,
                     p.batas_kembali, p.status_transaksi, s.' . ident($studentNameCol) . '
            ORDER BY p.id_peminjaman DESC
            LIMIT 100';
    }

    $listStmt = $pdo->prepare($sqlList);
    $listStmt->execute($params);
    $transaksiList = $listStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Kesalahan halaman peminjaman: ' . $e->getMessage());
    $dbError = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Data peminjaman belum dapat ditampilkan. Periksa koneksi dan struktur tabel database.';
}

$tanggalDefault = date('Y-m-d');
$tanggalTempoDefault = date('Y-m-d', strtotime('+7 days'));

// Pertahankan input jika server menolak transaksi agar petugas tidak perlu mengisi ulang.
$jenisPeminjamPost = $_POST['jenis_peminjam'] ?? '';
$nilaiJenisPeminjam = (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && is_string($jenisPeminjamPost)
    && in_array($jenisPeminjamPost, ['siswa', 'guru'], true)
) ? $jenisPeminjamPost : 'siswa';

$nilaiIdPeminjam = (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['id_peminjam'])
    && is_scalar($_POST['id_peminjam'])
) ? trim((string) $_POST['id_peminjam']) : '';

$nilaiTanggalPinjam = (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['tanggal_pinjam'])
    && is_scalar($_POST['tanggal_pinjam'])
    && isValidDate((string) $_POST['tanggal_pinjam'])
) ? (string) $_POST['tanggal_pinjam'] : $tanggalDefault;

$nilaiBatasKembali = (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['batas_kembali'])
    && is_scalar($_POST['batas_kembali'])
    && isValidDate((string) $_POST['batas_kembali'])
) ? (string) $_POST['batas_kembali'] : date('Y-m-d', strtotime($nilaiTanggalPinjam . ' +7 days'));

$nilaiEksemplar = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id_eksemplar']) && is_array($_POST['id_eksemplar'])) {
    foreach ($_POST['id_eksemplar'] as $submittedId) {
        if (is_scalar($submittedId) && ctype_digit((string) $submittedId) && (int) $submittedId > 0) {
            $nilaiEksemplar[] = (int) $submittedId;
        }
    }
}
$nilaiEksemplar = array_values(array_unique($nilaiEksemplar));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Peminjaman Buku | Perpustakaan SMPN 1 Trangkil</title>
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/peminjaman.css?v=20261201-2">

</head>
<body class="admin-body">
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
                    <h1>Peminjaman Buku</h1>
                    <p>Pencatatan transaksi sirkulasi perpustakaan</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">Kembali ke Dashboard</a>
        </header>

        <main class="container admin-content loan-page">
            <section class="loan-heading">
                <div>
                    <h1>Peminjaman Buku</h1>
                    <p>Kelola transaksi peminjaman siswa dan guru, serta pantau buku yang masih dipinjam.</p>
                </div>

                <button
                    type="button"
                    class="loan-btn loan-btn-primary loan-add-button"
                    id="openLoanModal"
                    <?= $dbError !== '' ? 'disabled' : '' ?>
                >
                    <span aria-hidden="true">＋</span> Tambah Peminjaman
                </button>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="loan-alert loan-alert-success" role="status"><?= h($flash) ?></div>
            <?php endif; ?>
            <?php if ($dbError !== ''): ?>
                <div class="loan-alert loan-alert-danger" role="alert">
                    <strong>Halaman peminjaman belum dapat digunakan.</strong><br><?= h($dbError) ?>
                </div>
            <?php else: ?>
                <section class="loan-summary" aria-label="Ringkasan peminjaman">
                    <article class="loan-summary-card">
                        <div class="loan-summary-label">Total Transaksi</div>
                        <div class="loan-summary-value"><?= number_format($jumlahTransaksi) ?></div>
                        <div class="loan-summary-note">Seluruh transaksi yang tercatat</div>
                    </article>
                    <article class="loan-summary-card">
                        <div class="loan-summary-label">Transaksi Aktif</div>
                        <div class="loan-summary-value"><?= number_format($jumlahAktif) ?></div>
                        <div class="loan-summary-note">Transaksi dengan buku yang belum seluruhnya dikembalikan</div>
                    </article>
                    <article class="loan-summary-card">
                        <div class="loan-summary-label">Transaksi Terlambat</div>
                        <div class="loan-summary-value"><?= number_format($jumlahTerlambat) ?></div>
                        <div class="loan-summary-note">Transaksi aktif yang melewati batas kembali</div>
                    </article>
                </section>

                <dialog class="loan-modal" id="loanModal" aria-labelledby="loanModalTitle">
                    <section class="loan-panel loan-modal-panel">
                        <div class="loan-modal-heading">
                            <div>
                                <span class="loan-modal-eyebrow">TRANSAKSI SIRKULASI</span>
                                <h2 id="loanModalTitle">Catat Peminjaman Baru</h2>
                                <p class="loan-description">Pilih jenis peminjam, nama peminjam, eksemplar buku, tanggal pinjam, dan batas pengembalian. Batas kembali otomatis diatur tujuh hari setelah tanggal pinjam.</p>
                            </div>

                            <button
                                type="button"
                                class="loan-modal-close"
                                data-close-loan-modal
                                aria-label="Tutup popup"
                            >&times;</button>
                        </div>

                        <?php if ($error !== ''): ?>
                            <div class="loan-alert loan-alert-danger" role="alert" aria-live="assertive"><?= h($error) ?></div>
                        <?php endif; ?>

                        <?php if (!$siswaList && !$guruList): ?>
                        <div class="loan-alert loan-alert-danger">Belum ada data siswa atau guru yang dapat dipilih sebagai peminjam.</div>
                    <?php endif; ?>
                    <?php if (!$teacherSupportReady && $teacherSupportMessage !== ''): ?>
                        <div class="loan-alert loan-alert-danger" role="status"><?= h($teacherSupportMessage) ?></div>
                    <?php elseif ($teacherSupportReady && !$guruList): ?>
                        <div class="loan-alert loan-alert-danger" role="status">Tabel guru sudah terhubung, tetapi belum ada data guru. Tambahkan data melalui menu Data Guru.</div>
                    <?php endif; ?>
                    <?php if (!$eksemplarTersedia): ?>
                        <div class="loan-alert loan-alert-danger">Tidak ada eksemplar yang berstatus tersedia. Periksa data eksemplar atau selesaikan transaksi aktif.</div>
                    <?php endif; ?>

                    <form method="post" action="peminjaman.php" id="loanForm">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_peminjaman']) ?>">
                        <input type="hidden" name="aksi" value="simpan">

                        <div class="loan-form-grid">
                            <div class="loan-field">
                                <label for="jenis_peminjam">Jenis Peminjam <span aria-hidden="true">*</span></label>
                                <select name="jenis_peminjam" id="jenis_peminjam" required>
                                    <option value="siswa" <?= $nilaiJenisPeminjam === 'siswa' ? 'selected' : '' ?>>Siswa</option>
                                    <option value="guru" <?= $teacherSupportReady ? '' : 'disabled' ?> <?= $nilaiJenisPeminjam === 'guru' ? 'selected' : '' ?>>Guru<?= $teacherSupportReady ? '' : ' (migrasi database belum dipasang)' ?></option>
                                </select>
                            </div>

                            <div class="loan-field student-picker-field">
                                <label for="cari_peminjam">Nama Peminjam <span aria-hidden="true">*</span></label>
                                <div class="student-picker" id="borrowerPicker">
                                    <input type="hidden" name="id_peminjam" id="id_peminjam" value="<?= h($nilaiIdPeminjam) ?>">
                                    <input
                                        type="search"
                                        id="cari_peminjam"
                                        class="student-search-input"
                                        placeholder="Ketik nama siswa..."
                                        autocomplete="off"
                                        autocapitalize="off"
                                        spellcheck="false"
                                        aria-autocomplete="list"
                                        aria-controls="borrowerSuggestions"
                                        aria-expanded="false"
                                        required
                                    >
                                    <p class="student-search-help" id="borrowerSearchHelp">Pilih siswa dari hasil pencarian.</p>
                                    <div id="borrowerSuggestions" class="student-suggestions" role="listbox" aria-label="Hasil pencarian peminjam" hidden></div>
                                    <p id="borrowerSelectionStatus" class="student-selection-status" role="status" hidden></p>
                                </div>
                            </div>

                            <div class="loan-field">
                                <label for="tanggal_pinjam">Tanggal Peminjaman <span aria-hidden="true">*</span></label>
                                <input type="date" id="tanggal_pinjam" name="tanggal_pinjam" value="<?= h($nilaiTanggalPinjam) ?>" max="<?= h($tanggalDefault) ?>" required>
                            </div>

                            <div class="loan-field">
                                <label for="batas_kembali">Batas Pengembalian <span aria-hidden="true">*</span></label>
                                <input type="date" id="batas_kembali" name="batas_kembali" value="<?= h($nilaiBatasKembali) ?>" min="<?= h($nilaiTanggalPinjam) ?>" required>
                            </div>

                        </div>

                        <div class="loan-book-selection">
                            <div class="loan-book-selection-heading">
                                <div>
                                    <h3>Buku yang Dipinjam</h3>
                                    <p class="loan-copy-help">
                                        Ketik nomor induk buku atau cari judul buku dengan mengetik sebagian namanya.
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    class="loan-btn loan-btn-secondary"
                                    id="addBookGroup"
                                    <?= !$bukuTersedia ? 'disabled' : '' ?>
                                >+ Tambah Judul Buku</button>
                            </div>

                            <?php if (!$bukuTersedia): ?>
                                <div class="loan-book-empty">
                                    Tidak ada eksemplar yang tersedia untuk dipinjam.
                                </div>
                            <?php else: ?>
                                <div class="loan-book-groups" id="bookGroups"></div>

                                <template id="bookGroupTemplate">
                                    <div class="loan-book-group">
                                        <div class="loan-field">
                                            <label>Nomor Induk Buku</label>
                                            <div class="loan-accession-search">
                                                <input
                                                    type="text"
                                                    class="book-number-input"
                                                    placeholder="Masukkan nomor induk, contoh: 125"
                                                    autocomplete="off"
                                                    inputmode="numeric"
                                                >
                                                <button type="button" class="loan-btn loan-btn-secondary lookup-book-number">Cari Nomor</button>
                                            </div>
                                            <p class="book-lookup-result loan-copy-help" role="status" aria-live="polite"></p>
                                        </div>

                                        <div class="loan-book-group-header">
                                            <div class="loan-field">
                                                <label>Judul Buku <span aria-hidden="true">*</span></label>
                                                <div class="book-title-search-wrap">
                                                    <input type="hidden" class="book-title-select" value="">
                                                    <input
                                                        type="search"
                                                        class="book-title-search"
                                                        placeholder="Ketik judul buku atau nama pengarang..."
                                                        autocomplete="off"
                                                        aria-autocomplete="list"
                                                        aria-expanded="false"
                                                    >
                                                    <div class="book-title-suggestions" role="listbox" hidden></div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="loan-field">
                                            <label>Eksemplar yang Tersedia</label>
                                            <div class="loan-copy-options">
                                                <p class="loan-book-placeholder">
                                                    Pilih judul buku untuk melihat eksemplar yang tersedia.
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            <?php endif; ?>
                        </div>

                        <div class="loan-form-actions">
                            <button type="submit" class="loan-btn loan-btn-primary" <?= ((!$siswaList && !$guruList) || !$eksemplarTersedia) ? 'disabled' : '' ?>>Simpan Peminjaman</button>
                            <button type="reset" class="loan-btn loan-btn-secondary" id="resetLoan">Bersihkan Form</button>
                            <button type="button" class="loan-btn loan-btn-secondary" data-close-loan-modal>Tutup</button>
                        </div>
                    </form>
                    </section>
                </dialog>

                <section class="loan-panel">
                    <div class="loan-toolbar">
                        <div>
                            <h2>Daftar Transaksi Peminjaman</h2>
                            <p class="loan-description loan-list-description">Menampilkan hingga 100 transaksi terbaru.</p>
                        </div>
                        <form method="get" action="peminjaman.php" class="loan-search" role="search">
                            <input type="search" name="q" value="<?= h($q) ?>" placeholder="Cari kode, nama siswa, atau judul buku..." aria-label="Cari transaksi peminjaman">
                            <button type="submit" class="loan-btn loan-btn-primary">Cari</button>
                            <?php if ($q !== ''): ?><a href="peminjaman.php" class="loan-btn loan-btn-secondary">Reset</a><?php endif; ?>
                        </form>
                    </div>

                    <div class="loan-table-wrap">
                        <table class="loan-table">
                            <thead>
                                <tr>
                                    <th>Kode Transaksi</th>
                                    <th>Jenis Peminjam</th>
                                    <th>Nama Peminjam</th>
                                    <th>Buku / Eksemplar</th>
                                    <th>Jumlah Buku</th>
                                    <th>Tanggal Pinjam</th>
                                    <th>Batas Kembali</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$transaksiList): ?>
                                <tr><td colspan="8" class="loan-empty"><?= $q !== '' ? 'Transaksi tidak ditemukan untuk pencarian tersebut.' : 'Belum ada transaksi peminjaman.' ?></td></tr>
                            <?php else: ?>
                                <?php foreach ($transaksiList as $trx): ?>
                                    <?php
                                    $status = (string) $trx['status_transaksi'];
                                    $isClosed = $status === 'selesai';
                                    $isLate = !$isClosed && !empty($trx['batas_kembali']) && $trx['batas_kembali'] < date('Y-m-d');
                                    ?>
                                    <tr>
                                        <td><span class="loan-primary-text"><?= h($trx['kode_peminjaman']) ?></span></td>
                                        <td><?= h($trx['jenis_peminjam']) ?></td>
                                        <td><?= h($trx['nama_peminjam']) ?></td>
                                        <td><?= h($trx['daftar_buku'] ?: 'Belum ada detail buku') ?></td>
                                        <td><?= (int) $trx['jumlah_buku'] ?></td>
                                        <td><?= h($trx['tanggal_pinjam']) ?></td>
                                        <td><?= h($trx['batas_kembali']) ?></td>
                                        <td>
                                            <?php if ($isClosed): ?>
                                                <span class="loan-badge loan-badge-closed">Selesai</span>
                                            <?php elseif ($isLate): ?>
                                                <span class="loan-badge loan-badge-late">Terlambat</span>
                                            <?php elseif ($status === 'sebagian_dikembalikan'): ?>
                                                <span class="loan-badge loan-badge-active">Sebagian Dikembalikan</span>
                                            <?php else: ?>
                                                <span class="loan-badge loan-badge-active">Dipinjam</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="loan-hint">
                        <strong>Catatan:</strong> satu transaksi siswa atau guru dapat mencakup beberapa eksemplar.
                        Jumlah buku dihitung berdasarkan nomor eksemplar yang dipinjam, bukan jumlah baris transaksi.
                    </div>
                </section>
            <?php endif; ?>
        </main>
    </div>
</div>

<script>
(function () {
    const loanModal = document.getElementById('loanModal');
    const openLoanModalButton = document.getElementById('openLoanModal');

    function openLoanDialog() {
        if (loanModal && typeof loanModal.showModal === 'function' && !loanModal.open) {
            loanModal.showModal();
        }
    }

    if (openLoanModalButton) {
        openLoanModalButton.addEventListener('click', openLoanDialog);
    }

    document.querySelectorAll('[data-close-loan-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (loanModal && loanModal.open) loanModal.close();
        });
    });

    if (loanModal) {
        loanModal.addEventListener('click', function (event) {
            if (event.target === loanModal) loanModal.close();
        });
    }

    const shouldOpenLoanModal = <?= ($error !== '' && $dbError === '') ? 'true' : 'false' ?>;
    if (shouldOpenLoanModal) openLoanDialog();

    const sidebar = document.getElementById('adminSidebar');
    const toggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');

    if (sidebar && toggle && overlay) {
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
            sidebar.classList.contains('is-open') ? closeSidebar() : openSidebar();
        });
        overlay.addEventListener('click', closeSidebar);
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') closeSidebar();
        });
        sidebar.querySelectorAll('a.sidebar-link').forEach(function (link) {
            link.addEventListener('click', closeSidebar);
        });
    }

    // Pencarian peminjam: siswa atau guru.
    const borrowerType = document.getElementById('jenis_peminjam');
    const borrowerSearch = document.getElementById('cari_peminjam');
    const borrowerIdInput = document.getElementById('id_peminjam');
    const borrowerSuggestions = document.getElementById('borrowerSuggestions');
    const borrowerSelectionStatus = document.getElementById('borrowerSelectionStatus');
    const borrowerSearchHelp = document.getElementById('borrowerSearchHelp');
    const borrowerPicker = document.getElementById('borrowerPicker');

    const borrowerData = <?= json_encode(
        array_merge(
            array_map(static function (array $siswa): array {
                return [
                    'id' => (string) $siswa['id_siswa'],
                    'jenis' => 'siswa',
                    'nama' => (string) $siswa['nama_siswa'],
                    'nis' => (string) ($siswa['nomor_identitas'] ?? ''),
                    'tingkat' => (string) ($siswa['tingkat'] ?? ''),
                    'kelas' => (string) ($siswa['kelas'] ?? ''),
                    'blocked' => (int) ($siswa['jumlah_terlambat'] ?? 0) > 0,
                    'overdueCount' => (int) ($siswa['jumlah_terlambat'] ?? 0),
                ];
            }, $siswaList),
            array_map(static function (array $guru): array {
                return [
                    'id' => (string) $guru['id_guru'],
                    'jenis' => 'guru',
                    'nama' => (string) $guru['nama_guru'],
                    'nis' => '',
                    'tingkat' => '',
                    'kelas' => 'Guru',
                    'blocked' => false,
                    'overdueCount' => 0,
                ];
            }, $guruList)
        ),
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    ) ?>;

    let activeBorrowerOption = -1;
    let visibleBorrowerResults = [];

    const submittedBorrowerType = <?= json_encode($nilaiJenisPeminjam) ?>;
    const submittedBorrowerId = <?= json_encode($nilaiIdPeminjam) ?>;

    function borrowerLabel(borrower) {
        if (borrower.jenis === 'guru') {
            return borrower.nama + ' — Guru';
        }
        const identity = borrower.nis ? 'NIS ' + borrower.nis : 'ID ' + borrower.id;
        const className = [borrower.tingkat, borrower.kelas].filter(Boolean).join(' ');
        return borrower.nama + ' — ' + identity + (className ? ' — ' + className : '');
    }

    function closeBorrowerSuggestions() {
        if (!borrowerSuggestions || !borrowerSearch) return;
        borrowerSuggestions.hidden = true;
        borrowerSearch.setAttribute('aria-expanded', 'false');
        borrowerSearch.removeAttribute('aria-activedescendant');
        activeBorrowerOption = -1;
    }

    function clearBorrowerSelection() {
        if (borrowerIdInput) borrowerIdInput.value = '';
        if (borrowerSearch) {
            borrowerSearch.value = '';
            borrowerSearch.setCustomValidity('Pilih peminjam dari hasil pencarian.');
        }
        if (borrowerSelectionStatus) {
            borrowerSelectionStatus.hidden = true;
            borrowerSelectionStatus.textContent = '';
            borrowerSelectionStatus.classList.remove('is-blocked');
        }
        closeBorrowerSuggestions();
    }

    function chooseBorrower(borrower) {
        if (!borrowerSearch || !borrowerIdInput || !borrowerSelectionStatus) return;

        borrowerType.value = borrower.jenis;
        borrowerIdInput.value = borrower.id;
        borrowerSearch.value = borrowerLabel(borrower);
        borrowerSearch.setCustomValidity('');

        if (borrower.jenis === 'siswa' && borrower.blocked) {
            borrowerSelectionStatus.textContent = 'Siswa diblokir sementara karena masih memiliki '
                + borrower.overdueCount
                + ' eksemplar yang melewati batas pengembalian. Kembalikan seluruh buku terlambat terlebih dahulu.';
            borrowerSelectionStatus.classList.add('is-blocked');
        } else {
            borrowerSelectionStatus.textContent = (borrower.jenis === 'guru' ? 'Guru terpilih: ' : 'Siswa terpilih: ')
                + borrower.nama;
            borrowerSelectionStatus.classList.remove('is-blocked');
        }

        borrowerSelectionStatus.hidden = false;
        closeBorrowerSuggestions();
    }

    function renderBorrowerSuggestions() {
        if (!borrowerSearch || !borrowerIdInput || !borrowerSuggestions || !borrowerType) return;
        if (borrowerIdInput.value) {
            closeBorrowerSuggestions();
            return;
        }

        const query = borrowerSearch.value.trim().toLocaleLowerCase('id-ID');
        const normalize = value => String(value || '').toLocaleLowerCase('id-ID');
        visibleBorrowerResults = borrowerData.filter(borrower => {
            if (borrower.jenis !== borrowerType.value) return false;
            const haystack = [
                borrower.nama,
                borrower.nis,
                borrower.tingkat,
                borrower.kelas,
                [borrower.tingkat, borrower.kelas].filter(Boolean).join(' ')
            ].map(normalize).join(' ');
            return query === '' || haystack.includes(query);
        }).slice(0, 20);

        borrowerSuggestions.replaceChildren();
        activeBorrowerOption = -1;

        if (visibleBorrowerResults.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'student-suggestion-empty';
            empty.textContent = borrowerType.value === 'guru'
                ? 'Guru tidak ditemukan. Periksa data guru pada menu Data Guru.'
                : 'Siswa tidak ditemukan. Coba nama, NIS, atau kelas lain.';
            borrowerSuggestions.appendChild(empty);
        } else {
            visibleBorrowerResults.forEach((borrower, index) => {
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'student-suggestion-option'
                    + (borrower.blocked ? ' is-blocked' : '');
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                option.id = 'borrower-option-' + index;
                option.dataset.index = String(index);

                const name = document.createElement('span');
                name.className = 'student-suggestion-name';
                name.textContent = borrower.nama;

                const meta = document.createElement('span');
                meta.className = 'student-suggestion-meta';
                const parts = [];

                if (borrower.jenis === 'guru') {
                    parts.push('Guru');
                } else {
                    if (borrower.nis) parts.push('NIS ' + borrower.nis);
                    const className = [borrower.tingkat, borrower.kelas].filter(Boolean).join(' ');
                    if (className) parts.push('Kelas ' + className);
                }

                if (borrower.blocked) {
                    parts.push('DIBLOKIR (' + borrower.overdueCount + ' buku terlambat)');
                }

                meta.textContent = parts.join(' · ') || ('ID ' + borrower.id);
                option.append(name, meta);
                option.addEventListener('click', function () {
                    chooseBorrower(borrower);
                });
                borrowerSuggestions.appendChild(option);
            });
        }

        borrowerSuggestions.hidden = false;
        borrowerSearch.setAttribute('aria-expanded', 'true');
    }

    function setActiveBorrowerOption(nextIndex) {
        if (!borrowerSuggestions) return;
        const options = Array.from(borrowerSuggestions.querySelectorAll('.student-suggestion-option'));
        if (!options.length) return;

        activeBorrowerOption = (nextIndex + options.length) % options.length;
        options.forEach((option, index) => {
            const active = index === activeBorrowerOption;
            option.classList.toggle('is-active', active);
            option.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        const active = options[activeBorrowerOption];
        if (active) {
            borrowerSearch.setAttribute('aria-activedescendant', active.id);
            active.scrollIntoView({ block: 'nearest' });
        }
    }

    if (borrowerType && borrowerSearch && borrowerIdInput && borrowerSuggestions) {
        borrowerSearch.setCustomValidity('Pilih peminjam dari hasil pencarian.');

        borrowerType.addEventListener('change', function () {
            clearBorrowerSelection();
            borrowerSearch.placeholder = borrowerType.value === 'guru'
                ? 'Ketik nama guru...'
                : 'Ketik nama siswa...';
            borrowerSearchHelp.textContent = borrowerType.value === 'guru'
                ? 'Pilih guru dari hasil pencarian.'
                : 'Pilih siswa dari hasil pencarian.';
            borrowerSearch.focus();
            renderBorrowerSuggestions();
        });

        borrowerSearch.addEventListener('input', function () {
            borrowerIdInput.value = '';
            if (borrowerSelectionStatus) {
                borrowerSelectionStatus.hidden = true;
                borrowerSelectionStatus.textContent = '';
                borrowerSelectionStatus.classList.remove('is-blocked');
            }
            borrowerSearch.setCustomValidity('Pilih peminjam dari hasil pencarian.');
            renderBorrowerSuggestions();
        });

        borrowerSearch.addEventListener('focus', function () {
            if (!borrowerIdInput.value) renderBorrowerSuggestions();
        });

        borrowerSearch.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown') {
                if (borrowerSuggestions.hidden) renderBorrowerSuggestions();
                setActiveBorrowerOption(activeBorrowerOption + 1);
                event.preventDefault();
            } else if (event.key === 'ArrowUp') {
                setActiveBorrowerOption(activeBorrowerOption - 1);
                event.preventDefault();
            } else if (event.key === 'Enter' && !borrowerSuggestions.hidden) {
                if (activeBorrowerOption >= 0 && visibleBorrowerResults[activeBorrowerOption]) {
                    chooseBorrower(visibleBorrowerResults[activeBorrowerOption]);
                    event.preventDefault();
                } else if (visibleBorrowerResults.length === 1) {
                    chooseBorrower(visibleBorrowerResults[0]);
                    event.preventDefault();
                }
            } else if (event.key === 'Escape') {
                closeBorrowerSuggestions();
            }
        });

        document.addEventListener('click', function (event) {
            if (borrowerPicker && !borrowerPicker.contains(event.target)) {
                closeBorrowerSuggestions();
            }
        });

        const loanFormForBorrower = document.getElementById('loanForm');
        if (submittedBorrowerId) {
            const previouslySelectedBorrower = borrowerData.find(function (borrower) {
                return borrower.id === submittedBorrowerId
                    && borrower.jenis === submittedBorrowerType;
            });

            if (previouslySelectedBorrower) {
                chooseBorrower(previouslySelectedBorrower);
            } else {
                borrowerIdInput.value = '';
                borrowerSearch.value = '';
            }
        }

        if (loanFormForBorrower) {
            loanFormForBorrower.addEventListener('submit', function (event) {
                if (!borrowerIdInput.value) {
                    borrowerSearch.setCustomValidity('Pilih siswa atau guru dari hasil pencarian sebelum menyimpan.');
                    borrowerSearch.reportValidity();
                    event.preventDefault();
                    return;
                }

                const selectedBorrower = borrowerData.find(borrower =>
                    borrower.id === borrowerIdInput.value && borrower.jenis === borrowerType.value
                );

                if (selectedBorrower && selectedBorrower.jenis === 'siswa' && selectedBorrower.blocked) {
                    event.preventDefault();
                    borrowerSelectionStatus.textContent = 'Peminjaman tidak dapat diproses. Siswa masih memiliki '
                        + selectedBorrower.overdueCount
                        + ' eksemplar yang melewati batas pengembalian. Kembalikan buku tersebut terlebih dahulu.';
                    borrowerSelectionStatus.classList.add('is-blocked');
                    borrowerSelectionStatus.hidden = false;
                }
            });

            loanFormForBorrower.addEventListener('reset', function () {
                window.setTimeout(function () {
                    if (borrowerType) borrowerType.value = 'siswa';
                    clearBorrowerSelection();
                    if (borrowerSearch) borrowerSearch.placeholder = 'Ketik nama siswa...';
                    if (borrowerSearchHelp) borrowerSearchHelp.textContent = 'Pilih siswa dari hasil pencarian.';
                }, 0);
            });
        }
    }

    const bookGroups = document.getElementById('bookGroups');
    const bookGroupTemplate = document.getElementById('bookGroupTemplate');
    const addBookGroupButton = document.getElementById('addBookGroup');
    const loanForm = document.getElementById('loanForm');
    const loanDate = document.getElementById('tanggal_pinjam');
    const dueDate = document.getElementById('batas_kembali');

    const availableBooks = <?= json_encode(
        $bukuTersedia,
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    ) ?>;

    const submittedExemplarIds = <?= json_encode($nilaiEksemplar) ?>;

    const exemplarLookup = <?= json_encode(
        array_map(static function (array $copy): array {
            return [
                'id_eksemplar' => (int) $copy['id_eksemplar'],
                'id_buku' => (int) $copy['id_buku'],
                'nomor_induk_buku' => (string) $copy['nomor_induk_buku'],
                'judul_buku' => (string) $copy['judul_buku'],
                'pengarang' => (string) ($copy['pengarang'] ?? ''),
                'penerbit' => (string) ($copy['penerbit'] ?? ''),
                'status_ketersediaan' => (string) $copy['status_ketersediaan'],
            ];
        }, $eksemplarLookup),
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    ) ?>;

    function setBookLookupMessage(group, message, isError) {
        const result = group.querySelector('.book-lookup-result');
        if (!result) return;
        result.textContent = message;
        result.classList.toggle('loan-alert-danger', Boolean(isError));
    }

    function closeBookTitleSuggestions(group) {
        const input = group.querySelector('.book-title-search');
        const list = group.querySelector('.book-title-suggestions');
        if (input && list) {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
        }
    }

    function chooseBookTitle(group, book) {
        const idInput = group.querySelector('.book-title-select');
        const searchInput = group.querySelector('.book-title-search');
        const numberInput = group.querySelector('.book-number-input');

        idInput.value = String(book.id_buku);
        searchInput.value = book.judul_buku;
        searchInput.setCustomValidity('');
        if (numberInput) numberInput.value = '';
        closeBookTitleSuggestions(group);
        setBookLookupMessage(group, 'Judul dipilih. Pilih nomor eksemplar yang tersedia di bawah.', false);
        renderBookExemplars(group);
    }

    function renderBookTitleSuggestions(group) {
        const input = group.querySelector('.book-title-search');
        const idInput = group.querySelector('.book-title-select');
        const list = group.querySelector('.book-title-suggestions');
        if (!input || !idInput || !list) return;

        const query = input.value.trim().toLocaleLowerCase('id-ID');
        const matches = availableBooks.filter(function (book) {
            const searchable = [
                book.judul_buku,
                book.pengarang,
                book.penerbit
            ].join(' ').toLocaleLowerCase('id-ID');
            return query === '' || searchable.includes(query);
        }).slice(0, 15);

        list.replaceChildren();

        if (!matches.length) {
            const empty = document.createElement('div');
            empty.className = 'book-title-suggestion-empty';
            empty.textContent = 'Judul tidak ditemukan atau tidak memiliki eksemplar tersedia.';
            list.appendChild(empty);
        } else {
            matches.forEach(function (book) {
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'book-title-suggestion';
                option.setAttribute('role', 'option');

                const title = document.createElement('strong');
                title.textContent = book.judul_buku;

                const meta = document.createElement('small');
                const details = [];
                if (book.pengarang) details.push('Pengarang: ' + book.pengarang);
                details.push(book.eksemplar.length + ' eksemplar tersedia');
                meta.textContent = details.join(' · ');

                option.append(title, meta);
                option.addEventListener('click', function () {
                    chooseBookTitle(group, book);
                });
                list.appendChild(option);
            });
        }

        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function renderBookExemplars(group, preselectCopyIds) {
        const preselectedIds = Array.isArray(preselectCopyIds)
            ? preselectCopyIds.map(String)
            : (preselectCopyIds !== undefined && preselectCopyIds !== null
                ? [String(preselectCopyIds)]
                : []);

        const titleSelect = group.querySelector('.book-title-select');
        const copyContainer = group.querySelector('.loan-copy-options');
        const selectedBook = availableBooks.find(function (book) {
            return String(book.id_buku) === titleSelect.value;
        });

        copyContainer.replaceChildren();

        if (!selectedBook) {
            const placeholder = document.createElement('p');
            placeholder.className = 'loan-book-placeholder';
            placeholder.textContent = 'Pilih judul buku untuk melihat eksemplar yang tersedia.';
            copyContainer.appendChild(placeholder);
            updateSelectedExemplars();
            return;
        }

        const count = document.createElement('p');
        count.className = 'loan-book-availability';
        count.textContent = selectedBook.eksemplar.length + ' eksemplar tersedia';
        copyContainer.appendChild(count);

        selectedBook.eksemplar.forEach(function (copy) {
            const label = document.createElement('label');
            label.className = 'loan-copy-option';

            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.name = 'id_eksemplar[]';
            checkbox.value = String(copy.id_eksemplar);
            checkbox.className = 'copy-checkbox';
            checkbox.checked = preselectedIds.includes(String(copy.id_eksemplar));

            const text = document.createElement('span');
            text.className = 'loan-copy-option-text';
            text.textContent = 'Nomor induk: ' + copy.nomor_induk_buku;

            checkbox.addEventListener('change', updateSelectedExemplars);

            label.append(checkbox, text);
            copyContainer.appendChild(label);
        });

        updateSelectedExemplars();
    }

    function lookupBookNumber(group) {
        const numberInput = group.querySelector('.book-number-input');
        const titleSelect = group.querySelector('.book-title-select');
        const number = numberInput.value.trim();

        if (!number) {
            setBookLookupMessage(group, 'Masukkan nomor induk buku terlebih dahulu.', true);
            numberInput.focus();
            return;
        }

        const found = exemplarLookup.find(function (copy) {
            return String(copy.nomor_induk_buku).trim().toLocaleLowerCase('id-ID')
                === number.toLocaleLowerCase('id-ID');
        });

        if (!found) {
            titleSelect.value = '';
            const titleSearch = group.querySelector('.book-title-search');
            if (titleSearch) titleSearch.value = '';
            renderBookExemplars(group);
            setBookLookupMessage(group, 'Nomor induk ' + number + ' tidak ditemukan di database.', true);
            return;
        }

        titleSelect.value = String(found.id_buku);
        const titleSearch = group.querySelector('.book-title-search');
        if (titleSearch) {
            titleSearch.value = found.judul_buku;
            titleSearch.setCustomValidity('');
        }
        closeBookTitleSuggestions(group);

        const metadata = [
            'Judul: ' + (found.judul_buku || '-'),
            'Pengarang: ' + (found.pengarang || '-'),
            'Penerbit: ' + (found.penerbit || '-'),
            'Status: ' + (found.status_ketersediaan || '-')
        ].join(' | ');

        if (found.status_ketersediaan === 'tersedia') {
            const alreadySelected = Array.from(
                bookGroups.querySelectorAll('.copy-checkbox:checked')
            ).some(function (checkbox) {
                return checkbox.value === String(found.id_eksemplar)
                    && !group.contains(checkbox);
            });

            if (alreadySelected) {
                renderBookExemplars(group);
                setBookLookupMessage(
                    group,
                    metadata + ' | Eksemplar ini sudah dipilih pada kelompok lain.',
                    true
                );
                return;
            }

            renderBookExemplars(group, found.id_eksemplar);
            setBookLookupMessage(
                group,
                metadata + ' | Buku berhasil ditemukan dan otomatis dipilih.',
                false
            );
        } else {
            renderBookExemplars(group);
            setBookLookupMessage(
                group,
                metadata + ' | Buku tidak dapat dipinjam karena statusnya bukan tersedia.',
                true
            );
        }
    }

    function updateSelectedExemplars() {
        if (!bookGroups) return;

        const allCheckboxes = Array.from(bookGroups.querySelectorAll('.copy-checkbox'));
        const selectedIds = allCheckboxes
            .filter(function (checkbox) { return checkbox.checked; })
            .map(function (checkbox) { return checkbox.value; });

        if (selectedIds.length > 0) {
            bookGroups.querySelectorAll('.book-title-search').forEach(function (input) {
                input.setCustomValidity('');
            });
        }

        allCheckboxes.forEach(function (checkbox) {
            const isSelectedElsewhere = selectedIds.includes(checkbox.value) && !checkbox.checked;
            checkbox.disabled = isSelectedElsewhere;
            checkbox.closest('.loan-copy-option').classList.toggle('is-selected', checkbox.checked);
            checkbox.closest('.loan-copy-option').classList.toggle('is-disabled', checkbox.disabled);
        });
    }

    function addBookGroup(preselectCopyIds) {
        if (!bookGroups || !bookGroupTemplate) return;

        const group = bookGroupTemplate.content.firstElementChild.cloneNode(true);
        const titleSelect = group.querySelector('.book-title-select');
        const numberInput = group.querySelector('.book-number-input');
        const lookupButton = group.querySelector('.lookup-book-number');

        const titleSearch = group.querySelector('.book-title-search');
        const titleSuggestions = group.querySelector('.book-title-suggestions');

        if (titleSearch) {
            titleSearch.addEventListener('input', function () {
                titleSearch.setCustomValidity('');
                titleSelect.value = '';
                if (numberInput) numberInput.value = '';
                setBookLookupMessage(group, '', false);
                renderBookExemplars(group);
                renderBookTitleSuggestions(group);
            });

            titleSearch.addEventListener('focus', function () {
                renderBookTitleSuggestions(group);
            });

            titleSearch.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    closeBookTitleSuggestions(group);
                } else if (event.key === 'Enter' && titleSuggestions && !titleSuggestions.hidden) {
                    const firstOption = titleSuggestions.querySelector('.book-title-suggestion');
                    if (firstOption) {
                        event.preventDefault();
                        firstOption.click();
                    }
                }
            });

            document.addEventListener('click', function (event) {
                if (!group.contains(event.target)) closeBookTitleSuggestions(group);
            });
        }

        if (lookupButton) {
            lookupButton.addEventListener('click', function () {
                lookupBookNumber(group);
            });
        }

        if (numberInput) {
            numberInput.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    lookupBookNumber(group);
                }
            });
        }

        bookGroups.appendChild(group);

        const idsToRestore = Array.isArray(preselectCopyIds)
            ? preselectCopyIds.map(String)
            : [];

        if (idsToRestore.length > 0) {
            const firstCopy = exemplarLookup.find(function (copy) {
                return idsToRestore.includes(String(copy.id_eksemplar))
                    && copy.status_ketersediaan === 'tersedia';
            });

            const matchingBook = firstCopy
                ? availableBooks.find(function (book) {
                    return String(book.id_buku) === String(firstCopy.id_buku);
                })
                : null;

            if (matchingBook) {
                group.querySelector('.book-title-select').value = String(matchingBook.id_buku);
                group.querySelector('.book-title-search').value = matchingBook.judul_buku;
                renderBookExemplars(group, idsToRestore);
            } else {
                renderBookExemplars(group);
            }
        } else {
            renderBookExemplars(group);
        }

        updateSelectedExemplars();
    }

    if (bookGroups && bookGroupTemplate) {
        const submittedByBook = new Map();

        submittedExemplarIds.forEach(function (copyId) {
            const copy = exemplarLookup.find(function (item) {
                return String(item.id_eksemplar) === String(copyId)
                    && item.status_ketersediaan === 'tersedia';
            });

            if (!copy) return;

            const bookId = String(copy.id_buku);
            if (!submittedByBook.has(bookId)) submittedByBook.set(bookId, []);
            submittedByBook.get(bookId).push(String(copy.id_eksemplar));
        });

        if (submittedByBook.size > 0) {
            submittedByBook.forEach(function (copyIds) {
                addBookGroup(copyIds);
            });
        } else {
            addBookGroup();
        }

        if (addBookGroupButton) {
            addBookGroupButton.addEventListener('click', addBookGroup);
        }
    }

    if (loanDate && dueDate) {
        function addDaysToDate(dateValue, days) {
            if (!dateValue) return '';
            const parts = dateValue.split('-').map(Number);
            const date = new Date(parts[0], parts[1] - 1, parts[2]);
            date.setDate(date.getDate() + days);

            return [
                date.getFullYear(),
                String(date.getMonth() + 1).padStart(2, '0'),
                String(date.getDate()).padStart(2, '0')
            ].join('-');
        }

        function syncDueDate(resetToDefault) {
            if (!loanDate.value) return;

            dueDate.min = loanDate.value;
            if (resetToDefault || !dueDate.value || dueDate.value < loanDate.value) {
                dueDate.value = addDaysToDate(loanDate.value, 7);
            }
        }

        syncDueDate(false);
        loanDate.addEventListener('change', function () {
            syncDueDate(true);
        });
    }

    if (loanForm) {
        loanForm.addEventListener('submit', function (event) {
            if (!bookGroups) return;

            const selectedCopies = bookGroups.querySelectorAll('.copy-checkbox:checked');
            if (selectedCopies.length === 0) {
                event.preventDefault();
                const firstTitleSearch = bookGroups.querySelector('.book-title-search');
                if (firstTitleSearch) {
                    firstTitleSearch.setCustomValidity('Pilih minimal satu eksemplar dari judul buku yang dipilih.');
                    firstTitleSearch.reportValidity();
                }
            }
        });

        loanForm.addEventListener('reset', function () {
            window.setTimeout(function () {
                if (bookGroups && bookGroupTemplate) {
                    bookGroups.replaceChildren();
                    addBookGroup();
                }
                if (loanDate && dueDate && loanDate.value) {
                    dueDate.min = loanDate.value;
                }
            }, 0);
        });
    }
})();
</script>
</body>
</html>
