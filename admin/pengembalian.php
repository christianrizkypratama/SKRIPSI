<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

date_default_timezone_set('Asia/Jakarta');

if (empty($_SESSION['admin_id']) || (int) $_SESSION['admin_id'] < 1) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/../config/koneksi.php';

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ident(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Nama kolom database tidak valid.');
    }

    return '`' . $name . '`';
}

function readColumns(PDO $pdo, string $table): array
{
    return $pdo->query('SHOW COLUMNS FROM ' . ident($table))->fetchAll(PDO::FETCH_ASSOC);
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

function validDate(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();

    if (
        !$date
        || $date->format('Y-m-d') !== $value
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
    ) {
        return null;
    }

    return $date;
}

function redirectPengembalian(string $query = ''): void
{
    $url = 'pengembalian.php';

    if ($query !== '') {
        $url .= '?q=' . rawurlencode($query);
    }

    header('Location: ' . $url);
    exit;
}

function enumValues(string $type): array
{
    if (!preg_match('/^enum\((.*)\)$/i', trim($type), $matches)) {
        return [];
    }

    preg_match_all("/'((?:\\\\'|[^'])*)'/", $matches[1], $values);

    return array_map(
        static function ($value): string {
            return str_replace("\\'", "'", $value);
        },
        $values[1] ?? []
    );
}

function determineLoanStatus(int $remaining, int $returned, array $allowedStatuses): ?string
{
    if ($remaining === 0) {
        $candidates = ['selesai', 'dikembalikan'];
    } elseif ($returned > 0) {
        $candidates = ['sebagian_dikembalikan', 'dipinjam'];
    } else {
        $candidates = ['dipinjam'];
    }

    foreach ($candidates as $candidate) {
        if (!$allowedStatuses || in_array($candidate, $allowedStatuses, true)) {
            return $candidate;
        }
    }

    return null;
}

function borrowerKey(array $row): string
{
    if (!empty($row['id_siswa'])) {
        return 'siswa:' . (string) $row['id_siswa'];
    }

    if (!empty($row['id_guru'])) {
        return 'guru:' . (string) $row['id_guru'];
    }

    return 'peminjaman:' . (string) $row['id_peminjaman'];
}

/**
 * Satu peminjam dapat memiliki beberapa transaksi.
 * Kelompok dibuat berdasarkan ID siswa/guru, bukan nama atau kode transaksi.
 * Setiap detail_peminjaman tetap ditampilkan sebagai satu eksemplar.
 */
function groupBorrowerRows(array $rows, string $today, bool $includeLateCount = false): array
{
    $groups = [];
    $seenDetails = [];

    foreach ($rows as $row) {
        $detailId = (int) ($row['id_detail_peminjaman'] ?? 0);

        // Mencegah satu detail tampil dua kali akibat hasil JOIN.
        if ($detailId > 0 && isset($seenDetails[$detailId])) {
            continue;
        }

        if ($detailId > 0) {
            $seenDetails[$detailId] = true;
        }

        $key = borrowerKey($row);

        if (!isset($groups[$key])) {
            $groups[$key] = [
                'key' => $key,
                'nama_peminjam' => (string) ($row['nama_peminjam'] ?? 'Peminjam tidak diketahui'),
                'jenis_peminjam' => (string) ($row['jenis_peminjam'] ?? 'Peminjam'),
                'jumlah_buku' => 0,
                'jumlah_terlambat' => 0,
                'buku' => []
            ];
        }

        $groups[$key]['jumlah_buku']++;
        $due = substr((string) ($row['batas_kembali'] ?? ''), 0, 10);

        if ($includeLateCount && $due !== '' && $due < $today) {
            $groups[$key]['jumlah_terlambat']++;
        }

        $groups[$key]['buku'][] = $row;
    }

    return $groups;
}

if (empty($_SESSION['csrf_pengembalian'])) {
    $_SESSION['csrf_pengembalian'] = bin2hex(random_bytes(32));
}

$error = '';
$dbError = '';
$flash = (string) ($_SESSION['flash_pengembalian'] ?? '');
unset($_SESSION['flash_pengembalian']);

$q = trim((string) ($_GET['q'] ?? ''));
$today = date('Y-m-d');

$jumlahBukuAktif = 0;
$jumlahPeminjamAktif = 0;
$jumlahTerlambat = 0;
$jumlahKembaliHariIni = 0;
$peminjamAktif = [];
$riwayatPengembalian = [];

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Koneksi PDO tidak ditemukan. Periksa config/koneksi.php.');
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $peminjamanCols = readColumns($pdo, 'peminjaman');
    $detailCols = readColumns($pdo, 'detail_peminjaman');
    $eksemplarCols = readColumns($pdo, 'eksemplar');
    $bukuCols = readColumns($pdo, 'buku');

    foreach (
        ['id_peminjaman', 'kode_peminjaman', 'tanggal_pinjam', 'batas_kembali', 'status_transaksi']
        as $field
    ) {
        if (!findCol($peminjamanCols, [$field])) {
            throw new RuntimeException('Kolom ' . $field . ' belum tersedia pada tabel peminjaman.');
        }
    }

    foreach (
        ['id_detail_peminjaman', 'id_peminjaman', 'id_eksemplar', 'status_detail', 'tanggal_kembali']
        as $field
    ) {
        if (!findCol($detailCols, [$field])) {
            throw new RuntimeException('Kolom ' . $field . ' belum tersedia pada tabel detail_peminjaman.');
        }
    }

    foreach (
        ['id_eksemplar', 'id_buku', 'nomor_induk_buku', 'status_ketersediaan', 'kondisi_fisik']
        as $field
    ) {
        if (!findCol($eksemplarCols, [$field])) {
            throw new RuntimeException('Kolom ' . $field . ' belum tersedia pada tabel eksemplar.');
        }
    }

    foreach (['id_buku', 'judul_buku'] as $field) {
        if (!findCol($bukuCols, [$field])) {
            throw new RuntimeException('Kolom ' . $field . ' belum tersedia pada tabel buku.');
        }
    }

    /*
     * Relasi siswa/guru dibuat dinamis agar tetap mendukung database
     * yang hanya memiliki salah satu jenis peminjam.
     */
    $joinPeminjam = [];
    $namaPeminjamParts = [];

    $idSiswaCol = findCol($peminjamanCols, ['id_siswa']);
    $idGuruCol = findCol($peminjamanCols, ['id_guru']);

    if ($idSiswaCol) {
        $siswaCols = readColumns($pdo, 'siswa');
        $siswaIdCol = findCol($siswaCols, ['id_siswa']);
        $siswaNameCol = findCol($siswaCols, ['nama_siswa', 'nama', 'nama_lengkap']);

        if (!$siswaIdCol || !$siswaNameCol) {
            throw new RuntimeException('Tabel siswa harus memiliki id_siswa dan kolom nama_siswa/nama/nama_lengkap.');
        }

        $joinPeminjam[] = 'LEFT JOIN siswa s ON s.' . ident($siswaIdCol) . ' = p.' . ident($idSiswaCol);
        $namaPeminjamParts[] = "NULLIF(TRIM(s." . ident($siswaNameCol) . "), '')";
    }

    if ($idGuruCol) {
        $guruCols = readColumns($pdo, 'guru');
        $guruIdCol = findCol($guruCols, ['id_guru']);
        $guruNameCol = findCol($guruCols, ['nama_guru', 'nama', 'nama_lengkap']);

        if (!$guruIdCol || !$guruNameCol) {
            throw new RuntimeException('Tabel guru harus memiliki id_guru dan kolom nama_guru/nama/nama_lengkap.');
        }

        $joinPeminjam[] = 'LEFT JOIN guru g ON g.' . ident($guruIdCol) . ' = p.' . ident($idGuruCol);
        $namaPeminjamParts[] = "NULLIF(TRIM(g." . ident($guruNameCol) . "), '')";
    }

    if (!$namaPeminjamParts) {
        throw new RuntimeException('Relasi peminjam tidak ditemukan. Tabel peminjaman harus memiliki id_siswa atau id_guru.');
    }

    $namaPeminjamSql = 'COALESCE(' . implode(', ', $namaPeminjamParts) . ", 'Peminjam tidak diketahui')";
    $jenisPeminjamSql = [];

    if ($idSiswaCol) {
        $jenisPeminjamSql[] = 'WHEN p.' . ident($idSiswaCol) . ' IS NOT NULL THEN \'Siswa\'';
    }
    if ($idGuruCol) {
        $jenisPeminjamSql[] = 'WHEN p.' . ident($idGuruCol) . ' IS NOT NULL THEN \'Guru\'';
    }
    $jenisPeminjamSql = 'CASE ' . implode(' ', $jenisPeminjamSql) . ' ELSE \'Peminjam\' END';

    $selectSiswa = $idSiswaCol
        ? 'p.' . ident($idSiswaCol) . ' AS id_siswa'
        : 'NULL AS id_siswa';
    $selectGuru = $idGuruCol
        ? 'p.' . ident($idGuruCol) . ' AS id_guru'
        : 'NULL AS id_guru';

    $baseSelect = '
        SELECT
            dp.id_detail_peminjaman,
            dp.id_peminjaman,
            dp.id_eksemplar,
            dp.status_detail,
            dp.tanggal_kembali,
            p.kode_peminjaman,
            p.tanggal_pinjam,
            p.batas_kembali,
            ' . $selectSiswa . ',
            ' . $selectGuru . ',
            ' . $namaPeminjamSql . ' AS nama_peminjam,
            ' . $jenisPeminjamSql . ' AS jenis_peminjam,
            b.judul_buku,
            e.nomor_induk_buku,
            e.kondisi_fisik
        FROM detail_peminjaman dp
        INNER JOIN peminjaman p ON p.id_peminjaman = dp.id_peminjaman
        ' . implode("\n        ", $joinPeminjam) . '
        INNER JOIN eksemplar e ON e.id_eksemplar = dp.id_eksemplar
        INNER JOIN buku b ON b.id_buku = e.id_buku
    ';

    /*
     * Proses pengembalian satu eksemplar.
     * Status buku lain dalam transaksi yang sama tidak ikut berubah.
     */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        $queryKembali = trim((string) ($_POST['q'] ?? ''));

        if (
            !is_string($token)
            || empty($_SESSION['csrf_pengembalian'])
            || !hash_equals($_SESSION['csrf_pengembalian'], $token)
        ) {
            $error = 'Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.';
        } else {
            try {
                if ((string) ($_POST['aksi'] ?? '') !== 'kembalikan') {
                    throw new InvalidArgumentException('Aksi pengembalian tidak dikenali.');
                }

                $idDetailRaw = trim((string) ($_POST['id_detail_peminjaman'] ?? ''));
                $kondisi = trim((string) ($_POST['kondisi_fisik'] ?? ''));
                $tanggalKembaliRaw = trim((string) ($_POST['tanggal_kembali'] ?? ''));

                if ($idDetailRaw === '' || !ctype_digit($idDetailRaw) || (int) $idDetailRaw < 1) {
                    throw new InvalidArgumentException('Data buku yang akan dikembalikan tidak valid.');
                }

                $tanggalKembaliObj = validDate($tanggalKembaliRaw);

                if (!$tanggalKembaliObj) {
                    throw new InvalidArgumentException('Masukkan tanggal pengembalian yang valid.');
                }

                if ($tanggalKembaliRaw > $today) {
                    throw new InvalidArgumentException('Tanggal pengembalian tidak boleh melebihi tanggal hari ini.');
                }

                if (!in_array($kondisi, ['baik', 'rusak ringan', 'rusak berat'], true)) {
                    throw new InvalidArgumentException('Pilih kondisi fisik buku saat dikembalikan.');
                }

                $idDetail = (int) $idDetailRaw;

                $pdo->beginTransaction();

                $findParent = $pdo->prepare(
                    'SELECT id_peminjaman
                     FROM detail_peminjaman
                     WHERE id_detail_peminjaman = ?'
                );
                $findParent->execute([$idDetail]);
                $idPeminjaman = $findParent->fetchColumn();

                if (!$idPeminjaman) {
                    throw new InvalidArgumentException('Detail peminjaman tidak ditemukan.');
                }

                $lockLoan = $pdo->prepare(
                    'SELECT id_peminjaman, kode_peminjaman, status_transaksi,
                            tanggal_pinjam, batas_kembali
                     FROM peminjaman
                     WHERE id_peminjaman = ?
                     FOR UPDATE'
                );
                $lockLoan->execute([(int) $idPeminjaman]);
                $loan = $lockLoan->fetch();

                if (!$loan) {
                    throw new InvalidArgumentException('Transaksi peminjaman tidak ditemukan.');
                }

                $tanggalPinjamDb = substr((string) $loan['tanggal_pinjam'], 0, 10);
                $tanggalPinjamObj = validDate($tanggalPinjamDb);

                if (!$tanggalPinjamObj) {
                    throw new RuntimeException('Tanggal peminjaman pada database tidak valid.');
                }

                if ($tanggalKembaliRaw < $tanggalPinjamDb) {
                    throw new InvalidArgumentException('Tanggal pengembalian tidak boleh lebih awal dari tanggal peminjaman.');
                }

                $batasKembaliDb = substr((string) ($loan['batas_kembali'] ?? ''), 0, 10);
                $batasKembaliObj = validDate($batasKembaliDb);

                $lockDetails = $pdo->prepare(
                    'SELECT id_detail_peminjaman, id_eksemplar, status_detail
                     FROM detail_peminjaman
                     WHERE id_peminjaman = ?
                     FOR UPDATE'
                );
                $lockDetails->execute([(int) $idPeminjaman]);
                $details = $lockDetails->fetchAll();

                $targetDetail = null;
                foreach ($details as $detail) {
                    if ((int) $detail['id_detail_peminjaman'] === $idDetail) {
                        $targetDetail = $detail;
                        break;
                    }
                }

                if (!$targetDetail) {
                    throw new InvalidArgumentException('Detail buku tidak ditemukan pada transaksi tersebut.');
                }

                if ((string) $targetDetail['status_detail'] !== 'dipinjam') {
                    throw new InvalidArgumentException('Buku ini sudah dikembalikan atau sudah diproses sebelumnya.');
                }

                $idEksemplar = (int) $targetDetail['id_eksemplar'];

                $lockCopy = $pdo->prepare(
                    'SELECT id_eksemplar, status_ketersediaan
                     FROM eksemplar
                     WHERE id_eksemplar = ?
                     FOR UPDATE'
                );
                $lockCopy->execute([$idEksemplar]);
                $copy = $lockCopy->fetch();

                if (!$copy) {
                    throw new RuntimeException('Eksemplar tidak ditemukan. Periksa relasi data eksemplar.');
                }

                if ((string) $copy['status_ketersediaan'] !== 'dipinjam') {
                    throw new RuntimeException(
                        'Status eksemplar bukan "dipinjam". Pengembalian dibatalkan agar status koleksi tidak tertimpa. Periksa data eksemplar terlebih dahulu.'
                    );
                }

                $updateDetail = $pdo->prepare(
                    "UPDATE detail_peminjaman
                     SET status_detail = 'dikembalikan',
                         tanggal_kembali = ?
                     WHERE id_detail_peminjaman = ?
                       AND status_detail = 'dipinjam'"
                );
                $updateDetail->execute([$tanggalKembaliRaw, $idDetail]);

                if ($updateDetail->rowCount() !== 1) {
                    throw new RuntimeException('Status buku berubah saat diproses. Muat ulang halaman dan periksa transaksi.');
                }

                if ($kondisi === 'baik') {
                    $updateCopy = $pdo->prepare(
                        "UPDATE eksemplar
                         SET status_ketersediaan = 'tersedia',
                             kondisi_fisik = 'baik'
                         WHERE id_eksemplar = ?"
                    );
                    $updateCopy->execute([$idEksemplar]);
                } else {
                    $updateCopy = $pdo->prepare(
                        "UPDATE eksemplar
                         SET status_ketersediaan = 'rusak',
                             kondisi_fisik = ?
                         WHERE id_eksemplar = ?"
                    );
                    $updateCopy->execute([$kondisi, $idEksemplar]);
                }

                if ($updateCopy->rowCount() !== 1) {
                    throw new RuntimeException('Status eksemplar gagal diperbarui. Pengembalian dibatalkan.');
                }

                $countDetails = $pdo->prepare(
                    "SELECT
                        COUNT(*) AS total_detail,
                        SUM(CASE WHEN status_detail = 'dipinjam' THEN 1 ELSE 0 END) AS masih_dipinjam,
                        SUM(CASE WHEN status_detail = 'dikembalikan' THEN 1 ELSE 0 END) AS sudah_dikembalikan
                     FROM detail_peminjaman
                     WHERE id_peminjaman = ?"
                );
                $countDetails->execute([(int) $idPeminjaman]);
                $detailCount = $countDetails->fetch();

                $remaining = (int) ($detailCount['masih_dipinjam'] ?? 0);
                $returned = (int) ($detailCount['sudah_dikembalikan'] ?? 0);

                $statusCol = findCol($peminjamanCols, ['status_transaksi']);
                $statusType = '';

                foreach ($peminjamanCols as $column) {
                    if (strtolower((string) $column['Field']) === 'status_transaksi') {
                        $statusType = (string) $column['Type'];
                        break;
                    }
                }

                $newLoanStatus = determineLoanStatus($remaining, $returned, enumValues($statusType));

                // Status detail dan eksemplar adalah acuan pengembalian.
                // Perbarui status transaksi jika nilai tersebut didukung kolom database.
                // Jika ENUM lama tidak menyediakan status parsial/selesai, proses
                // pengembalian detail tetap dapat disimpan tanpa membatalkan transaksi.
                if ($statusCol && $newLoanStatus !== null) {
                    $updateLoan = $pdo->prepare(
                        'UPDATE peminjaman
                         SET ' . ident($statusCol) . ' = ?
                         WHERE id_peminjaman = ?'
                    );
                    $updateLoan->execute([$newLoanStatus, (int) $idPeminjaman]);
                }

                $pdo->commit();

                $hariTerlambat = 0;
                if ($batasKembaliObj && $tanggalKembaliObj > $batasKembaliObj) {
                    $hariTerlambat = (int) $batasKembaliObj->diff($tanggalKembaliObj)->days;
                }

                $ketepatan = $hariTerlambat > 0
                    ? 'terlambat ' . $hariTerlambat . ' hari'
                    : 'tepat waktu';

                $statusKondisi = $kondisi === 'baik'
                    ? 'status eksemplar menjadi tersedia'
                    : 'status eksemplar menjadi rusak';

                $_SESSION['flash_pengembalian'] =
                    'Pengembalian berhasil dicatat untuk transaksi ' . (string) $loan['kode_peminjaman']
                    . '. Buku dikembalikan ' . $ketepatan . '; ' . $statusKondisi . '.';

                $_SESSION['csrf_pengembalian'] = bin2hex(random_bytes(32));
                redirectPengembalian($queryKembali);
            } catch (InvalidArgumentException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $e->getMessage();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Kesalahan proses pengembalian: ' . $e->getMessage());
                $error = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Pengembalian gagal disimpan. Periksa koneksi dan relasi database.';
            }
        }
    }

    /*
     * Ringkasan dihitung dari detail yang masih dipinjam.
     * COUNT(DISTINCT id_detail_peminjaman) mencegah duplikasi hasil JOIN.
     */
    $stmtAktif = $pdo->prepare(
        "SELECT COUNT(DISTINCT dp.id_detail_peminjaman)
         FROM detail_peminjaman dp
         WHERE dp.status_detail = 'dipinjam'"
    );
    $stmtAktif->execute();
    $jumlahBukuAktif = (int) $stmtAktif->fetchColumn();

    $stmtTerlambat = $pdo->prepare(
        "SELECT COUNT(DISTINCT dp.id_detail_peminjaman)
         FROM detail_peminjaman dp
         INNER JOIN peminjaman p ON p.id_peminjaman = dp.id_peminjaman
         WHERE dp.status_detail = 'dipinjam'
           AND DATE(p.batas_kembali) < ?"
    );
    $stmtTerlambat->execute([$today]);
    $jumlahTerlambat = (int) $stmtTerlambat->fetchColumn();

    $stmtKembaliHariIni = $pdo->prepare(
        "SELECT COUNT(DISTINCT id_detail_peminjaman)
         FROM detail_peminjaman
         WHERE status_detail = 'dikembalikan'
           AND DATE(tanggal_kembali) = ?"
    );
    $stmtKembaliHariIni->execute([$today]);
    $jumlahKembaliHariIni = (int) $stmtKembaliHariIni->fetchColumn();

    /*
     * Ambil seluruh eksemplar aktif. Satu peminjam dapat memiliki banyak
     * transaksi, sehingga pengelompokan dilakukan di PHP berdasarkan ID orang.
     */
    $sqlAktif = $baseSelect . " WHERE dp.status_detail = 'dipinjam'";
    $paramsAktif = [];

    if ($q !== '') {
        $sqlAktif .= '
            AND (
                ' . $namaPeminjamSql . ' LIKE ?
                OR p.kode_peminjaman LIKE ?
                OR b.judul_buku LIKE ?
                OR e.nomor_induk_buku LIKE ?
            )';
        $like = '%' . $q . '%';
        $paramsAktif = [$like, $like, $like, $like];
    }

    $sqlAktif .= '
        ORDER BY
            CASE
                WHEN DATE(p.batas_kembali) < ' . $pdo->quote($today) . ' THEN 0
                WHEN DATE(p.batas_kembali) = ' . $pdo->quote($today) . ' THEN 1
                ELSE 2
            END,
            p.batas_kembali ASC,
            nama_peminjam ASC,
            p.id_peminjaman DESC,
            dp.id_detail_peminjaman ASC';

    $stmtDaftarAktif = $pdo->prepare($sqlAktif);
    $stmtDaftarAktif->execute($paramsAktif);
    $rowsAktif = $stmtDaftarAktif->fetchAll();

    $peminjamAktif = groupBorrowerRows($rowsAktif, $today, true);
    $jumlahPeminjamAktif = count($peminjamAktif);

    /*
     * Riwayat hanya mengambil 100 detail terakhir agar halaman tetap ringan.
     * Setiap detail tetap satu baris dan tidak digabung berdasarkan judul buku.
     */
    $sqlRiwayat = $baseSelect . " WHERE dp.status_detail = 'dikembalikan'";
    $paramsRiwayat = [];

    if ($q !== '') {
        $sqlRiwayat .= '
            AND (
                ' . $namaPeminjamSql . ' LIKE ?
                OR p.kode_peminjaman LIKE ?
                OR b.judul_buku LIKE ?
                OR e.nomor_induk_buku LIKE ?
            )';
        $like = '%' . $q . '%';
        $paramsRiwayat = [$like, $like, $like, $like];
    }

    $sqlRiwayat .= '
        ORDER BY dp.tanggal_kembali DESC, dp.id_detail_peminjaman DESC
        LIMIT 100';

    $stmtRiwayat = $pdo->prepare($sqlRiwayat);
    $stmtRiwayat->execute($paramsRiwayat);
    $riwayatPengembalian = $stmtRiwayat->fetchAll();
} catch (Throwable $e) {
    error_log('Kesalahan halaman pengembalian: ' . $e->getMessage());
    $dbError = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Data pengembalian belum dapat ditampilkan. Periksa koneksi dan struktur tabel database.';
}

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pengembalian Buku | Perpustakaan SMPN 1 Trangkil</title>
    <!-- Gunakan layout bersama yang sama dengan halaman Peminjaman, Siswa, dan Guru -->
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/pengembalian.css?v=20261201-2">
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
                    <h1>Pengembalian Buku</h1>
                    <p>Pencatatan pengembalian dan pemantauan status buku</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">Kembali ke Dashboard</a>
        </header>

        <main class="container admin-content return-page">
            <section class="return-heading">
                <div>
                    <h1>Pengembalian Buku</h1>
                    <p>Kelola pengembalian berdasarkan peminjam. Setiap eksemplar diproses secara terpisah.</p>
                </div>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="return-alert return-alert-success" id="returnNotice" role="status">
                    <strong>Berhasil.</strong> <?= h($flash) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="return-alert return-alert-danger" id="returnNotice" role="alert">
                    <strong>Belum berhasil.</strong> <?= h($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($dbError !== ''): ?>
                <div class="return-alert return-alert-danger" role="alert">
                    <strong>Halaman pengembalian belum dapat digunakan.</strong><br>
                    <?= h($dbError) ?>
                </div>
            <?php else: ?>
                <section class="return-summary" aria-label="Ringkasan pengembalian">
                    <article class="return-summary-card">
                        <div class="return-summary-label">Peminjam Aktif</div>
                        <div class="return-summary-value"><?= number_format($jumlahPeminjamAktif) ?></div>
                        <div class="return-summary-note">Siswa atau guru yang masih memiliki pinjaman</div>
                    </article>

                    <article class="return-summary-card">
                        <div class="return-summary-label">Buku Belum Kembali</div>
                        <div class="return-summary-value"><?= number_format($jumlahBukuAktif) ?></div>
                        <div class="return-summary-note">Jumlah detail eksemplar berstatus dipinjam</div>
                    </article>

                    <article class="return-summary-card">
                        <div class="return-summary-label">Terlambat</div>
                        <div class="return-summary-value"><?= number_format($jumlahTerlambat) ?></div>
                        <div class="return-summary-note">Eksemplar melewati batas pengembalian</div>
                    </article>

                    <article class="return-summary-card">
                        <div class="return-summary-label">Dikembalikan Hari Ini</div>
                        <div class="return-summary-value"><?= number_format($jumlahKembaliHariIni) ?></div>
                        <div class="return-summary-note">Pengembalian yang dicatat hari ini</div>
                    </article>
                </section>

                <section class="return-panel">
                    <div class="return-toolbar">
                        <div>
                            <h2>Daftar Peminjam Aktif</h2>
                            <p class="return-description">
                                Satu peminjam hanya ditampilkan dalam satu kelompok, meskipun memiliki beberapa transaksi.
                                Buka nama peminjam untuk melihat buku yang masih dipinjam.
                            </p>
                        </div>

                        <form method="get" action="pengembalian.php" class="return-search" role="search">
                            <input
                                type="search"
                                name="q"
                                value="<?= h($q) ?>"
                                placeholder="Cari nama, kode transaksi, judul, atau nomor induk..."
                                aria-label="Cari peminjam atau buku"
                            >
                            <button type="submit" class="return-btn return-btn-primary">Cari</button>
                            <?php if ($q !== ''): ?>
                                <a href="pengembalian.php" class="return-btn return-btn-secondary">Reset</a>
                            <?php endif; ?>
                        </form>
                    </div>

                    <div class="return-borrower-list">
                        <?php if (!$peminjamAktif): ?>
                            <div class="return-empty">
                                <?= $q !== ''
                                    ? 'Tidak ada peminjam aktif atau buku yang cocok dengan pencarian.'
                                    : 'Tidak ada peminjam yang masih memiliki buku.' ?>
                            </div>
                        <?php else: ?>
                            <?php foreach ($peminjamAktif as $peminjam): ?>
                                <details class="return-borrower-card">
                                    <summary class="return-borrower-summary">
                                        <div class="return-borrower-identity">
                                            <span class="return-borrower-type"><?= h($peminjam['jenis_peminjam']) ?></span>
                                            <h3><?= h($peminjam['nama_peminjam']) ?></h3>
                                        </div>

                                        <div class="return-borrower-count">
                                            <strong><?= number_format($peminjam['jumlah_buku']) ?></strong>
                                            <span>buku belum kembali</span>
                                        </div>

                                        <div class="return-borrower-status">
                                            <?php if ($peminjam['jumlah_terlambat'] > 0): ?>
                                                <span class="return-badge return-badge-late">
                                                    <?= number_format($peminjam['jumlah_terlambat']) ?> terlambat
                                                </span>
                                            <?php else: ?>
                                                <span class="return-badge return-badge-active">Pinjaman aktif</span>
                                            <?php endif; ?>
                                        </div>

                                        <span class="return-expand-label">
                                            <span class="return-expand-open">Lihat buku</span>
                                            <span class="return-expand-close">Tutup</span>
                                            <span class="return-expand-icon" aria-hidden="true"></span>
                                        </span>
                                    </summary>

                                    <div class="return-borrower-content">
                                        <div class="return-book-table-wrap">
                                            <table class="return-book-table">
                                                <thead>
                                                    <tr>
                                                        <th>Buku dan Eksemplar</th>
                                                        <th>Kode Transaksi</th>
                                                        <th>Tanggal Pinjam</th>
                                                        <th>Batas Kembali</th>
                                                        <th>Status</th>
                                                        <th>Aksi</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($peminjam['buku'] as $item): ?>
                                                        <?php
                                                        $tanggalBatasItem = substr((string) ($item['batas_kembali'] ?? ''), 0, 10);
                                                        $tanggalPinjamItem = substr((string) ($item['tanggal_pinjam'] ?? ''), 0, 10);
                                                        $terlambat = $tanggalBatasItem !== '' && $tanggalBatasItem < $today;
                                                        $jatuhTempo = $tanggalBatasItem !== '' && $tanggalBatasItem === $today;

                                                        $hariTerlambat = 0;
                                                        if ($terlambat) {
                                                            $batasObj = validDate($tanggalBatasItem);
                                                            $todayObj = validDate($today);
                                                            if ($batasObj && $todayObj) {
                                                                $hariTerlambat = (int) $batasObj->diff($todayObj)->days;
                                                            }
                                                        }
                                                        ?>
                                                        <tr>
                                                            <td data-label="Buku dan Eksemplar">
                                                                <strong class="return-book-title"><?= h($item['judul_buku']) ?></strong>
                                                                <span class="return-book-number">Nomor induk: <?= h($item['nomor_induk_buku']) ?></span>
                                                            </td>
                                                            <td data-label="Kode Transaksi"><?= h($item['kode_peminjaman']) ?></td>
                                                            <td data-label="Tanggal Pinjam"><?= h($tanggalPinjamItem) ?></td>
                                                            <td data-label="Batas Kembali"><?= h($tanggalBatasItem) ?></td>
                                                            <td data-label="Status">
                                                                <?php if ($terlambat): ?>
                                                                    <span class="return-badge return-badge-late">Terlambat <?= number_format($hariTerlambat) ?> hari</span>
                                                                <?php elseif ($jatuhTempo): ?>
                                                                    <span class="return-badge return-badge-due">Jatuh tempo hari ini</span>
                                                                <?php else: ?>
                                                                    <span class="return-badge return-badge-active">Dipinjam</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td data-label="Aksi">
                                                                <button
                                                                    type="button"
                                                                    class="return-btn return-btn-primary return-open-modal"
                                                                    data-detail-id="<?= (int) $item['id_detail_peminjaman'] ?>"
                                                                    data-book-title="<?= h($item['judul_buku']) ?>"
                                                                    data-book-number="<?= h($item['nomor_induk_buku']) ?>"
                                                                    data-loan-code="<?= h($item['kode_peminjaman']) ?>"
                                                                    data-loan-date="<?= h($tanggalPinjamItem) ?>"
                                                                    data-due-date="<?= h($tanggalBatasItem) ?>"
                                                                >Kembalikan</button>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </details>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>

                <details class="return-panel return-history-panel">
                    <summary class="return-history-summary">
                        <div class="return-history-heading">
                            <div>
                                <h2>Riwayat Pengembalian</h2>
                                <p class="return-description">
                                    Buku yang sudah dikembalikan tetap tercatat di sini dan tidak lagi dihitung sebagai pinjaman aktif.
                                </p>
                            </div>
                            <span class="return-history-count">Maksimal 100 data terbaru</span>
                        </div>
                        <span class="return-expand-label">
                            <span class="return-expand-open">Lihat riwayat</span>
                            <span class="return-expand-close">Tutup riwayat</span>
                            <span class="return-expand-icon" aria-hidden="true"></span>
                        </span>
                    </summary>

                    <div class="return-history-content">
                        <?php if (!$riwayatPengembalian): ?>
                            <div class="return-empty">Belum ada riwayat pengembalian<?= $q !== '' ? ' yang cocok dengan pencarian' : '' ?>.</div>
                        <?php else: ?>
                            <div class="return-history-table-wrap">
                                <table class="return-history-table">
                                    <thead>
                                        <tr>
                                            <th>Peminjam</th>
                                            <th>Buku dan Eksemplar</th>
                                            <th>Kode Transaksi</th>
                                            <th>Tanggal Kembali</th>
                                            <th>Kondisi</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($riwayatPengembalian as $item): ?>
                                            <tr>
                                                <td data-label="Peminjam">
                                                    <strong><?= h($item['nama_peminjam']) ?></strong>
                                                    <span class="return-history-type"><?= h($item['jenis_peminjam']) ?></span>
                                                </td>
                                                <td data-label="Buku dan Eksemplar">
                                                    <strong class="return-book-title"><?= h($item['judul_buku']) ?></strong>
                                                    <span class="return-book-number">Nomor induk: <?= h($item['nomor_induk_buku']) ?></span>
                                                </td>
                                                <td data-label="Kode Transaksi"><?= h($item['kode_peminjaman']) ?></td>
                                                <td data-label="Tanggal Kembali"><?= h(substr((string) ($item['tanggal_kembali'] ?? ''), 0, 10)) ?></td>
                                                <td data-label="Kondisi"><?= h($item['kondisi_fisik']) ?></td>
                                                <td data-label="Status"><span class="return-badge return-badge-returned">Dikembalikan</span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </details>

                <div class="return-hint">
                    <strong>Aturan pengembalian:</strong>
                    hanya eksemplar yang dipilih yang akan berubah menjadi <code>Dikembalikan</code>.
                    Buku lain milik peminjam tetap berstatus <code>Dipinjam</code> sampai diproses satu per satu.
                    Jika kondisi buku <em>Baik</em>, eksemplar menjadi <code>Tersedia</code>. Jika <em>Rusak ringan</em>
                    atau <em>Rusak berat</em>, eksemplar menjadi <code>Rusak</code>.
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<!-- Popup pengembalian satu eksemplar -->
<div class="return-modal" id="returnModal" aria-hidden="true">
    <div class="return-modal-backdrop" data-close-return-modal></div>
    <section
        class="return-modal-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="returnModalTitle"
        aria-describedby="returnModalDescription"
    >
        <div class="return-modal-header">
            <div>
                <span class="return-modal-eyebrow">Proses pengembalian</span>
                <h2 id="returnModalTitle">Kembalikan Buku</h2>
                <p id="returnModalDescription">Pastikan buku dan kondisi fisiknya sudah diperiksa.</p>
            </div>
            <button type="button" class="return-modal-close" data-close-return-modal aria-label="Tutup popup">×</button>
        </div>

        <div class="return-modal-book">
            <strong id="returnModalBookTitle">-</strong>
            <span id="returnModalBookNumber">Nomor induk: -</span>
            <span id="returnModalLoanCode">Kode transaksi: -</span>
        </div>

        <form method="post" action="pengembalian.php" id="returnModalForm" class="return-modal-form">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_pengembalian']) ?>">
            <input type="hidden" name="aksi" value="kembalikan">
            <input type="hidden" name="id_detail_peminjaman" id="returnModalDetailId" value="">
            <input type="hidden" name="q" value="<?= h($q) ?>">

            <label class="return-field-group" for="returnModalDate">
                <span class="return-field-label">Tanggal kembali aktual</span>
                <input
                    type="date"
                    name="tanggal_kembali"
                    id="returnModalDate"
                    class="return-field-date"
                    value="<?= h($today) ?>"
                    max="<?= h($today) ?>"
                    required
                >
                <small class="return-date-feedback" id="returnModalDateFeedback" aria-live="polite">
                    Status ketepatan waktu dihitung dari tanggal yang dipilih.
                </small>
            </label>

            <label class="return-field-group" for="returnModalCondition">
                <span class="return-field-label">Kondisi fisik buku</span>
                <select name="kondisi_fisik" id="returnModalCondition" class="return-field-select" required>
                    <option value="" selected disabled>Pilih kondisi fisik</option>
                    <option value="baik">Baik</option>
                    <option value="rusak ringan">Rusak ringan</option>
                    <option value="rusak berat">Rusak berat</option>
                </select>
            </label>

            <div class="return-modal-actions">
                <button type="button" class="return-btn return-btn-secondary" data-close-return-modal>Batal</button>
                <button type="submit" class="return-btn return-btn-primary" id="returnModalSubmit">Simpan Pengembalian</button>
            </div>
        </form>
    </section>
</div>

<script>
(function () {
    const sidebar = document.getElementById('adminSidebar');
    const toggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');

    if (!sidebar || !toggle || !overlay) return;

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
})();

(function () {
    const modal = document.getElementById('returnModal');
    const form = document.getElementById('returnModalForm');

    if (!modal || !form) return;

    const dateInput = document.getElementById('returnModalDate');
    const conditionInput = document.getElementById('returnModalCondition');
    const detailInput = document.getElementById('returnModalDetailId');
    const dateFeedback = document.getElementById('returnModalDateFeedback');
    const submitButton = document.getElementById('returnModalSubmit');
    const closeButtons = modal.querySelectorAll('[data-close-return-modal]');
    const today = <?= json_encode($today, JSON_UNESCAPED_SLASHES) ?>;

    let previousFocus = null;

    function utcDate(value) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
        const parts = value.split('-').map(Number);
        return Date.UTC(parts[0], parts[1] - 1, parts[2]);
    }

    function updateDatePreview() {
        const selected = utcDate(dateInput.value);
        const due = utcDate(dateInput.dataset.dueDate || '');

        dateFeedback.classList.remove('is-late', 'is-on-time');

        if (selected === null || due === null) {
            dateFeedback.textContent = 'Status belum dapat dihitung karena tanggal belum lengkap.';
            return;
        }

        if (selected > due) {
            const days = Math.round((selected - due) / 86400000);
            dateFeedback.textContent = 'Pengembalian terlambat ' + days + ' hari.';
            dateFeedback.classList.add('is-late');
        } else {
            dateFeedback.textContent = 'Pengembalian tepat waktu.';
            dateFeedback.classList.add('is-on-time');
        }
    }

    function openModal(button) {
        previousFocus = button;
        detailInput.value = button.dataset.detailId || '';
        dateInput.value = today;
        dateInput.min = button.dataset.loanDate || '';
        dateInput.max = today;
        dateInput.dataset.dueDate = button.dataset.dueDate || '';
        conditionInput.value = '';

        document.getElementById('returnModalBookTitle').textContent = button.dataset.bookTitle || '-';
        document.getElementById('returnModalBookNumber').textContent =
            'Nomor induk: ' + (button.dataset.bookNumber || '-');
        document.getElementById('returnModalLoanCode').textContent =
            'Kode transaksi: ' + (button.dataset.loanCode || '-');

        updateDatePreview();
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('return-modal-open');
        dateInput.focus();
    }

    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('return-modal-open');

        if (previousFocus) previousFocus.focus();
    }

    document.querySelectorAll('.return-open-modal').forEach(function (button) {
        button.addEventListener('click', function () {
            openModal(button);
        });
    });

    closeButtons.forEach(function (button) {
        button.addEventListener('click', closeModal);
    });

    dateInput.addEventListener('change', updateDatePreview);

    form.addEventListener('submit', function (event) {
        if (!detailInput.value || !dateInput.value || !conditionInput.value) {
            event.preventDefault();
            return;
        }

        if (!window.confirm('Simpan pengembalian untuk buku ini?')) {
            event.preventDefault();
            return;
        }

        submitButton.disabled = true;
        submitButton.textContent = 'Menyimpan...';
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal.classList.contains('is-open')) {
            closeModal();
        }
    });
})();
</script>
</body>
</html>
