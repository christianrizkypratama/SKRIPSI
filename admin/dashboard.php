<?php
declare(strict_types=1);
/*
 * Dashboard operasional Perpustakaan SMPN 1 Trangkil.
 * Sumber data tetap menggunakan tabel pada sistem yang sudah ada.
 */
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/koneksi.php';
// Fungsi escape HTML mandiri agar dashboard tidak bergantung pada
// admin/includes/functions.php yang tidak tersedia pada struktur proyek.
if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars(
            (string) ($value ?? ''),
            ENT_QUOTES,
            'UTF-8'
        );
    }
}
if (empty($_SESSION['admin_id']) || (int) $_SESSION['admin_id'] <= 0) {
    header('Location: login.php');
    exit;
}
if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Koneksi PDO tidak ditemukan. Periksa config/koneksi.php.');
}
// Fingerprint transaksi identik hanya digunakan untuk perhitungan dashboard.
// Data pada tabel transaksi tidak diubah atau dihapus.
$pdo->exec('SET SESSION group_concat_max_len = 1000000');
if (empty($_SESSION['csrf_logout'])) {
    $_SESSION['csrf_logout'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['csrf_kpi_target'])) {
    $_SESSION['csrf_kpi_target'] = bin2hex(random_bytes(32));
}

if (empty($_SESSION['csrf_catatan_dashboard'])) {
    $_SESSION['csrf_catatan_dashboard'] = bin2hex(random_bytes(32));
}

/* --------------------------------------------------------------------------
 * CATATAN PETUGAS DASHBOARD
 * Satu catatan bersama yang dapat dilihat, diedit, dan disimpan oleh admin.
 * ----------------------------------------------------------------------- */
$catatanDashboard = [
    'isi_catatan' => '',
    'diperbarui_oleh' => null,
    'diperbarui_pada' => null,
];
$catatanDashboardStorageReady = false;
$catatanDashboardError = '';
$catatanDashboardFlash = $_SESSION['flash_catatan_dashboard'] ?? '';
unset($_SESSION['flash_catatan_dashboard']);

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS catatan_dashboard (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        isi_catatan TEXT NOT NULL,
        diperbarui_oleh VARCHAR(100) NULL DEFAULT NULL,
        diperbarui_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Pastikan satu baris catatan tersedia.
    $pdo->exec("INSERT IGNORE INTO catatan_dashboard (id, isi_catatan) VALUES (1, '')");
    $catatanDashboardStorageReady = true;

    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_POST['aksi'] ?? '') === 'simpan_catatan_dashboard'
    ) {
        $tokenCatatan = (string) ($_POST['csrf_catatan_dashboard'] ?? '');
        if (!hash_equals((string) $_SESSION['csrf_catatan_dashboard'], $tokenCatatan)) {
            throw new RuntimeException('Permintaan tidak valid. Muat ulang halaman, lalu coba kembali.');
        }

        $isiCatatanBaru = $_POST['isi_catatan'] ?? '';
        if (!is_string($isiCatatanBaru)) {
            throw new RuntimeException('Isi catatan tidak valid.');
        }
        $isiCatatanBaru = trim($isiCatatanBaru);
        $jumlahKarakterCatatan = function_exists('mb_strlen')
            ? mb_strlen($isiCatatanBaru, 'UTF-8')
            : strlen($isiCatatanBaru);

        if ($jumlahKarakterCatatan > 5000) {
            throw new RuntimeException('Catatan maksimal 5.000 karakter.');
        }

        $namaAdminCatatan = trim((string) (
            $_SESSION['admin_name']
            ?? $_SESSION['nama_admin']
            ?? 'Administrator'
        ));
        $namaAdminCatatan = function_exists('mb_substr')
            ? mb_substr($namaAdminCatatan, 0, 100, 'UTF-8')
            : substr($namaAdminCatatan, 0, 100);

        $stmtSimpanCatatan = $pdo->prepare(
            "INSERT INTO catatan_dashboard
                (id, isi_catatan, diperbarui_oleh)
             VALUES
                (1, :isi_baru, :oleh_baru)
             ON DUPLICATE KEY UPDATE
                isi_catatan = :isi_update,
                diperbarui_oleh = :oleh_update,
                diperbarui_pada = CURRENT_TIMESTAMP"
        );
        $stmtSimpanCatatan->execute([
            ':isi_baru' => $isiCatatanBaru,
            ':oleh_baru' => $namaAdminCatatan,
            ':isi_update' => $isiCatatanBaru,
            ':oleh_update' => $namaAdminCatatan,
        ]);

        $_SESSION['flash_catatan_dashboard'] = $isiCatatanBaru === ''
            ? 'Catatan berhasil dikosongkan.'
            : 'Catatan berhasil disimpan.';

        $parameterKembali = $_GET;
        $urlKembali = 'dashboard.php';
        if ($parameterKembali) {
            $urlKembali .= '?' . http_build_query($parameterKembali);
        }
        header('Location: ' . $urlKembali);
        exit;
    }

    $stmtAmbilCatatan = $pdo->query(
        'SELECT isi_catatan, diperbarui_oleh, diperbarui_pada '
        . 'FROM catatan_dashboard WHERE id = 1 LIMIT 1'
    );
    $barisCatatan = $stmtAmbilCatatan->fetch(PDO::FETCH_ASSOC);
    if ($barisCatatan) {
        $catatanDashboard = $barisCatatan;
    }
} catch (Throwable $e) {
    error_log('[Dashboard Catatan] ' . $e->getMessage());
    $catatanDashboardStorageReady = false;

    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_POST['aksi'] ?? '') === 'simpan_catatan_dashboard'
    ) {
        $_SESSION['flash_catatan_dashboard'] = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Catatan gagal disimpan. Periksa konfigurasi database.';

        $parameterKembali = $_GET;
        $urlKembali = 'dashboard.php';
        if ($parameterKembali) {
            $urlKembali .= '?' . http_build_query($parameterKembali);
        }
        header('Location: ' . $urlKembali);
        exit;
    }

    $catatanDashboardError = 'Fitur catatan belum dapat diakses. Periksa izin database atau struktur tabel catatan_dashboard.';
}


/* --------------------------------------------------------------------------
 * PENGATURAN TARGET KPI
 * Nilai aktual selalu dihitung dari transaksi. Target dapat diubah Admin,
 * sedangkan nilai target awal disimpan terpisah agar dapat dipulihkan.
 * ----------------------------------------------------------------------- */
$targetKpiDefault = [
    'pengembalian_tepat_waktu' => 80.00,
    'kunjungan_per_kapita' => null,
    'peminjaman_aktif_terlambat' => 0.00,
    'jumlah_peminjaman_buku' => null,
];
$targetKpi = $targetKpiDefault;
$targetKpiStorageReady = false;
$targetKpiStorageError = '';
$targetKpiFlash = $_SESSION['flash_kpi_target'] ?? '';
unset($_SESSION['flash_kpi_target']);

try {
    // Buat tabel apabila belum tersedia.
    $pdo->exec("CREATE TABLE IF NOT EXISTS pengaturan_dashboard_kpi (
        kode VARCHAR(64) NOT NULL PRIMARY KEY,
        nilai_target DECIMAL(12,2) NULL DEFAULT NULL,
        nilai_target_default DECIMAL(12,2) NULL DEFAULT NULL,
        updated_by INT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Migrasi aman untuk tabel lama yang belum memiliki kolom target awal.
    $kolomTargetDefault = $pdo->query(
        "SHOW COLUMNS FROM pengaturan_dashboard_kpi LIKE 'nilai_target_default'"
    )->fetch(PDO::FETCH_ASSOC);
    if (!$kolomTargetDefault) {
        $pdo->exec(
            'ALTER TABLE pengaturan_dashboard_kpi '
            . 'ADD COLUMN nilai_target_default DECIMAL(12,2) NULL DEFAULT NULL AFTER nilai_target'
        );
    }

    // Untuk data yang sudah ada, target tersimpan saat ini menjadi baseline awal
    // pada migrasi pertama. Nilai ini tidak akan ditimpa saat Admin mengubah target.
    $pdo->exec(
        'UPDATE pengaturan_dashboard_kpi '
        . 'SET nilai_target_default = nilai_target '
        . 'WHERE nilai_target_default IS NULL AND nilai_target IS NOT NULL'
    );

    // Hitung baseline otomatis dari 12 bulan kalender lengkap sebelum bulan ini.
    // Fungsi ringkasan dideklarasikan di bawah; PHP mengenali deklarasi fungsi global.
    $tanggalBaselineKpi = new DateTimeImmutable('today');
    $awalBulanBaselineKpi = (new DateTimeImmutable($tanggalBaselineKpi->format('Y-m-01')))
        ->modify('-12 months');
    $baselineKunjunganKpi = ringkasanPengunjungBulanan(
        $pdo,
        $awalBulanBaselineKpi,
        12
    );
    $baselinePeminjamanKpi = ringkasanPeminjamanBulanan(
        $pdo,
        $awalBulanBaselineKpi,
        12
    );

    $targetAwalKpi = [
        'pengembalian_tepat_waktu' => 80.00,
        'kunjungan_per_kapita' => max(1, (int) $baselineKunjunganKpi['rata_rata']),
        'peminjaman_aktif_terlambat' => 0.00,
        'jumlah_peminjaman_buku' => max(1, (int) $baselinePeminjamanKpi['rata_rata_target']),
    ];

    // Isi nilai awal hanya untuk KPI yang belum memiliki baseline.
    // Nilai target yang sudah tersimpan tidak diubah oleh proses inisialisasi ini.
    $stmtSeedTargetKpi = $pdo->prepare(
        "INSERT INTO pengaturan_dashboard_kpi
            (kode, nilai_target, nilai_target_default, updated_by)
         VALUES
            (:kode, :nilai_target, :nilai_target_default, :updated_by)
         ON DUPLICATE KEY UPDATE
            nilai_target = COALESCE(nilai_target, nilai_target_default, VALUES(nilai_target)),
            nilai_target_default = COALESCE(nilai_target_default, nilai_target, VALUES(nilai_target_default))"
    );
    foreach ($targetAwalKpi as $kodeAwal => $nilaiAwal) {
        $stmtSeedTargetKpi->execute([
            ':kode' => $kodeAwal,
            ':nilai_target' => (string) $nilaiAwal,
            ':nilai_target_default' => (string) $nilaiAwal,
            ':updated_by' => isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null,
        ]);
    }

    $targetKpiStorageReady = true;

    // Simpan perubahan target yang dimasukkan Admin.
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_POST['aksi'] ?? '') === 'simpan_target_kpi'
    ) {
        $csrfSubmitted = (string) ($_POST['csrf_kpi_target'] ?? '');
        if (!hash_equals((string) $_SESSION['csrf_kpi_target'], $csrfSubmitted)) {
            throw new RuntimeException('Permintaan tidak valid. Muat ulang halaman, lalu coba kembali.');
        }

        $rawReturn = trim((string) ($_POST['target_pengembalian_tepat_waktu'] ?? ''));
        $rawVisit = trim((string) ($_POST['target_kunjungan_per_kapita'] ?? ''));
        $rawOverdue = trim((string) ($_POST['target_peminjaman_terlambat'] ?? ''));
        $rawMonthlyLoans = trim((string) ($_POST['target_jumlah_peminjaman_buku'] ?? ''));

        $validNumber = static function (string $value, float $min, float $max, string $label): float {
            if ($value === '' || !is_numeric($value)) {
                throw new RuntimeException($label . ' harus diisi dengan angka yang valid.');
            }
            $number = (float) $value;
            if (!is_finite($number) || $number < $min || $number > $max) {
                throw new RuntimeException($label . ' harus berada antara ' . $min . ' dan ' . $max . '.');
            }
            return $number;
        };

        $newTargets = [
            'pengembalian_tepat_waktu' => $validNumber($rawReturn, 0, 100, 'Target pengembalian tepat waktu'),
            'kunjungan_per_kapita' => $validNumber($rawVisit, 1, 1000000, 'Target kunjungan per bulan'),
            'peminjaman_aktif_terlambat' => $validNumber($rawOverdue, 0, 1000000, 'Target peminjaman terlambat'),
            'jumlah_peminjaman_buku' => $validNumber($rawMonthlyLoans, 1, 1000000, 'Target jumlah peminjaman buku per bulan'),
        ];

        if (floor($newTargets['kunjungan_per_kapita']) !== $newTargets['kunjungan_per_kapita']) {
            throw new RuntimeException('Target kunjungan per bulan harus berupa bilangan bulat.');
        }
        if (floor($newTargets['peminjaman_aktif_terlambat']) !== $newTargets['peminjaman_aktif_terlambat']) {
            throw new RuntimeException('Target peminjaman terlambat harus berupa bilangan bulat.');
        }
        if (floor($newTargets['jumlah_peminjaman_buku']) !== $newTargets['jumlah_peminjaman_buku']) {
            throw new RuntimeException('Target jumlah peminjaman buku per bulan harus berupa bilangan bulat.');
        }

        $adminIdUntukTarget = isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
        $stmtSimpanTarget = $pdo->prepare(
            "INSERT INTO pengaturan_dashboard_kpi
                (kode, nilai_target, nilai_target_default, updated_by)
             VALUES (:kode, :nilai_target, :nilai_target_default, :updated_by)
             ON DUPLICATE KEY UPDATE
                nilai_target = VALUES(nilai_target),
                nilai_target_default = COALESCE(nilai_target_default, VALUES(nilai_target_default)),
                updated_by = VALUES(updated_by)"
        );

        $pdo->beginTransaction();
        try {
            foreach ($newTargets as $kodeTarget => $nilaiTarget) {
                $stmtSimpanTarget->execute([
                    ':kode' => $kodeTarget,
                    ':nilai_target' => (string) $nilaiTarget,
                    ':nilai_target_default' => (string) $nilaiTarget,
                    ':updated_by' => $adminIdUntukTarget,
                ]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $_SESSION['flash_kpi_target'] = 'Target KPI berhasil disimpan. Perhitungan aktual tetap menggunakan data transaksi.';
        $queryParams = $_GET;
        $queryParams['buka_target'] = 1;
        header('Location: dashboard.php?' . http_build_query($queryParams));
        exit;
    }

    // Pulihkan target ke baseline awal tanpa mengubah data transaksi maupun rumus KPI.
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_POST['aksi'] ?? '') === 'reset_target_kpi'
    ) {
        $csrfSubmitted = (string) ($_POST['csrf_kpi_target'] ?? '');
        if (!hash_equals((string) $_SESSION['csrf_kpi_target'], $csrfSubmitted)) {
            throw new RuntimeException('Permintaan tidak valid. Muat ulang halaman, lalu coba kembali.');
        }

        $kodeTargetYangDipulihkan = array_keys($targetAwalKpi);
        $placeholderKode = implode(',', array_fill(0, count($kodeTargetYangDipulihkan), '?'));
        $sqlResetTarget = "UPDATE pengaturan_dashboard_kpi
                           SET nilai_target = nilai_target_default,
                               updated_by = ?
                           WHERE kode IN ($placeholderKode)
                             AND nilai_target_default IS NOT NULL";
        $parameterReset = array_merge(
            [isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null],
            $kodeTargetYangDipulihkan
        );

        $pdo->beginTransaction();
        try {
            $stmtResetTarget = $pdo->prepare($sqlResetTarget);
            $stmtResetTarget->execute($parameterReset);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $_SESSION['flash_kpi_target'] = 'Target KPI berhasil dikembalikan ke nilai awal.';
        $queryParams = $_GET;
        $queryParams['buka_target'] = 1;
        header('Location: dashboard.php?' . http_build_query($queryParams));
        exit;
    }

    // Ambil target aktif setelah proses inisialisasi/migrasi.
    $stmtAmbilTarget = $pdo->query(
        'SELECT kode, nilai_target FROM pengaturan_dashboard_kpi'
    );
    foreach ($stmtAmbilTarget->fetchAll(PDO::FETCH_ASSOC) as $rowTarget) {
        $kodeTarget = (string) ($rowTarget['kode'] ?? '');
        if (!array_key_exists($kodeTarget, $targetKpiDefault)) {
            continue;
        }
        $targetKpi[$kodeTarget] = $rowTarget['nilai_target'] === null
            ? null
            : (float) $rowTarget['nilai_target'];
    }
} catch (Throwable $e) {
    $targetKpiStorageReady = false;
    error_log('[Dashboard KPI] ' . $e->getMessage());
    $targetKpiStorageError = 'Pengaturan target belum dapat diproses. Periksa konfigurasi database atau struktur tabel pengaturan KPI.';
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && in_array((string) ($_POST['aksi'] ?? ''), ['simpan_target_kpi', 'reset_target_kpi'], true)
    ) {
        $_SESSION['flash_kpi_target'] = 'Pengaturan target gagal diproses. Silakan periksa konfigurasi database atau hubungi pengelola sistem.';
        $queryParams = $_GET;
        $queryParams['buka_target'] = 1;
        header('Location: dashboard.php?' . http_build_query($queryParams));
        exit;
    }
}

/* Fungsi h() didefinisikan di bagian awal dashboard.php. */

/**
 * CTE untuk mengambil transaksi unik tanpa mengubah data sumber.
 *
 * Database saat ini memuat beberapa transaksi yang seluruh atribut bisnisnya
 * identik. Fingerprint dibuat dari siswa, admin, tanggal, status, serta daftar
 * eksemplar dan hasil pengembaliannya. Jika fingerprint sama, hanya transaksi
 * dengan id_peminjaman terkecil yang dihitung pada dashboard.
 */

function sqlCTETransaksiUnik(): string
{
    return "
        WITH signature_transaksi AS (
            SELECT
                p.id_peminjaman,
                p.id_siswa,
                p.id_admin,
                p.tanggal_pinjam,
                p.batas_kembali,
                p.status_transaksi,
                SHA2(
                    GROUP_CONCAT(
                        CONCAT_WS(
                            ':',
                            d.id_eksemplar,
                            d.status_detail,
                            COALESCE(
                                DATE_FORMAT(COALESCE(r.tanggal_kembali, d.tanggal_kembali), '%Y-%m-%d'),
                                'NULL'
                            ),
                            COALESCE(r.kondisi_buku, '-')
                        )
                        ORDER BY d.id_eksemplar, d.id_detail_peminjaman
                        SEPARATOR '|'
                    ),
                    256
                ) AS signature_detail
            FROM peminjaman p
            LEFT JOIN detail_peminjaman d
                ON d.id_peminjaman = p.id_peminjaman
            LEFT JOIN pengembalian r
                ON r.id_detail_peminjaman = d.id_detail_peminjaman
            GROUP BY
                p.id_peminjaman,
                p.id_siswa,
                p.id_admin,
                p.tanggal_pinjam,
                p.batas_kembali,
                p.status_transaksi
        ),
        transaksi_bernomor AS (
            SELECT
                signature_transaksi.*,
                ROW_NUMBER() OVER (
                    PARTITION BY
                        id_siswa,
                        id_admin,
                        tanggal_pinjam,
                        batas_kembali,
                        status_transaksi,
                        signature_detail
                    ORDER BY id_peminjaman
                ) AS nomor_duplikat
            FROM signature_transaksi
        ),
        transaksi_unik AS (
            SELECT
                id_peminjaman,
                id_siswa,
                id_admin,
                tanggal_pinjam,
                batas_kembali,
                status_transaksi
            FROM transaksi_bernomor
            WHERE nomor_duplikat = 1
        ),
        detail_unik AS (
            SELECT
                tu.id_peminjaman,
                tu.id_siswa,
                tu.id_admin,
                tu.tanggal_pinjam,
                tu.batas_kembali,
                tu.status_transaksi,
                d.id_detail_peminjaman,
                d.id_eksemplar,
                d.status_detail,
                COALESCE(r.tanggal_kembali, d.tanggal_kembali) AS tanggal_kembali_aktual,
                r.kondisi_buku
            FROM transaksi_unik tu
            INNER JOIN detail_peminjaman d
                ON d.id_peminjaman = tu.id_peminjaman
            LEFT JOIN pengembalian r
                ON r.id_detail_peminjaman = d.id_detail_peminjaman
        )
    ";
}

/**
 * Menghitung jumlah baris pada tabel berdasarkan rentang tanggal [mulai, akhir).
 * Peminjaman dihitung dari transaksi unik; tabel lain dihitung langsung.
 */

function hitungRentang(PDO $pdo, string $tabel, string $kolomTanggal, string $mulai, string $akhir): int
{
    $kolomDiizinkan = [
        'peminjaman' => ['tanggal_pinjam'],
        'pengembalian' => ['tanggal_kembali'],
        'kunjungan' => ['tanggal_kunjungan'],
    ];
    if (!isset($kolomDiizinkan[$tabel]) || !in_array($kolomTanggal, $kolomDiizinkan[$tabel], true)) {
        throw new InvalidArgumentException('Tabel atau kolom tanggal tidak diizinkan.');
    }
    if ($tabel === 'peminjaman') {
        $sql = sqlCTETransaksiUnik() . "
            SELECT COUNT(*)
            FROM transaksi_unik
            WHERE tanggal_pinjam >= ? AND tanggal_pinjam < ?
        ";
    } else {
        $sql = "SELECT COUNT(*) FROM {$tabel} WHERE {$kolomTanggal} >= ? AND {$kolomTanggal} < ?";
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$mulai, $akhir]);
    return (int) $stmt->fetchColumn();
}

/**
 * Menghitung rata-rata seluruh aktivitas kunjungan per bulan.
 * Setiap baris pada tabel kunjungan dihitung sebagai satu aktivitas, termasuk kunjungan berulang oleh siswa atau guru yang sama.
 * Siswa yang berkunjung pada bulan berbeda tetap dihitung pada masing-masing bulan.
 */

function ringkasanPengunjungBulanan(PDO $pdo, DateTimeImmutable $awalBulan, int $jumlahBulan): array
{
    if ($jumlahBulan <= 0) {
        return [
            'jumlah_bulan' => 0,
            'total_kunjungan_bulanan' => 0,
            'rata_rata' => 0,
            'ada_data' => false,
        ];
    }
    $akhirBulan = $awalBulan->modify('+' . $jumlahBulan . ' months');
    $stmt = $pdo->prepare("
        SELECT
            DATE_FORMAT(tanggal_kunjungan, '%Y-%m') AS bulan,
            COUNT(*) AS jumlah_kunjungan
        FROM kunjungan
        WHERE tanggal_kunjungan >= ?
          AND tanggal_kunjungan < ?
        GROUP BY DATE_FORMAT(tanggal_kunjungan, '%Y-%m')
    ");
    $stmt->execute([
        $awalBulan->format('Y-m-d'),
        $akhirBulan->format('Y-m-d'),
    ]);
    $pengunjungPerBulan = [];
    $cursor = $awalBulan;
    for ($i = 0; $i < $jumlahBulan; $i++) {
        $pengunjungPerBulan[$cursor->format('Y-m')] = 0;
        $cursor = $cursor->modify('+1 month');
    }
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $bulan = (string) ($row['bulan'] ?? '');
        if (array_key_exists($bulan, $pengunjungPerBulan)) {
            $pengunjungPerBulan[$bulan] = (int) $row['jumlah_kunjungan'];
        }
    }
    $totalPengunjungBulanan = array_sum($pengunjungPerBulan);
    return [
        'jumlah_bulan' => $jumlahBulan,
        'total_kunjungan_bulanan' => $totalPengunjungBulanan,
        'rata_rata' => (int) round($totalPengunjungBulanan / $jumlahBulan),
        'ada_data' => $totalPengunjungBulanan > 0,
    ];
}

/**
 * Menghitung jumlah eksemplar yang dipinjam setiap bulan.
 * Setiap baris detail mewakili satu eksemplar; transaksi duplikat sudah disaring CTE.
 */

function ringkasanPeminjamanBulanan(PDO $pdo, DateTimeImmutable $awalBulan, int $jumlahBulan): array
{
    if ($jumlahBulan <= 0) {
        return [
            'jumlah_bulan' => 0,
            'total_eksemplar' => 0,
            'rata_rata' => 0,
            'rata_rata_target' => 0,
            'ada_data' => false,
        ];
    }
    $akhirBulan = $awalBulan->modify('+' . $jumlahBulan . ' months');
    $stmt = $pdo->prepare(sqlCTETransaksiUnik() . "
        SELECT DATE_FORMAT(tanggal_pinjam, '%Y-%m') AS bulan, COUNT(*) AS jumlah_eksemplar
        FROM detail_unik
        WHERE tanggal_pinjam >= ? AND tanggal_pinjam < ?
        GROUP BY DATE_FORMAT(tanggal_pinjam, '%Y-%m')
    ");
    $stmt->execute([$awalBulan->format('Y-m-d'), $akhirBulan->format('Y-m-d')]);
    $perBulan = [];
    $cursor = $awalBulan;
    for ($i = 0; $i < $jumlahBulan; $i++) {
        $perBulan[$cursor->format('Y-m')] = 0;
        $cursor = $cursor->modify('+1 month');
    }
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $bulan = (string) ($row['bulan'] ?? '');
        if (array_key_exists($bulan, $perBulan)) {
            $perBulan[$bulan] = (int) $row['jumlah_eksemplar'];
        }
    }
    $totalEksemplar = array_sum($perBulan);
    return [
        'jumlah_bulan' => $jumlahBulan,
        'total_eksemplar' => $totalEksemplar,
        'rata_rata' => $totalEksemplar / $jumlahBulan,
        'rata_rata_target' => (int) ceil($totalEksemplar / $jumlahBulan),
        'ada_data' => $totalEksemplar > 0,
    ];
}

/**
 * Menghitung eksemplar yang dikembalikan berdasarkan transaksi unik.
 * Tanggal pada detail_peminjaman tetap menjadi fallback untuk data lama.
 */

function hitungPengembalianRentang(PDO $pdo, string $mulai, string $akhir): int
{
    $sql = sqlCTETransaksiUnik() . "
        SELECT COUNT(*)
        FROM detail_unik
        WHERE tanggal_kembali_aktual IS NOT NULL
          AND DATE(tanggal_kembali_aktual) >= ?
          AND DATE(tanggal_kembali_aktual) < ?
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$mulai, $akhir]);
    return (int) $stmt->fetchColumn();
}

/** Mengelompokkan jumlah eksemplar unik yang dikembalikan ke bucket grafik. */

function ambilPengembalianAktivitas(
    PDO $pdo,
    string $mulai,
    string $akhir,
    array $bucket
): array {
    $sql = sqlCTETransaksiUnik() . "
        SELECT
            DATE(tanggal_kembali_aktual) AS tanggal,
            COUNT(*) AS jumlah
        FROM detail_unik
        WHERE tanggal_kembali_aktual IS NOT NULL
          AND DATE(tanggal_kembali_aktual) >= ?
          AND DATE(tanggal_kembali_aktual) < ?
        GROUP BY DATE(tanggal_kembali_aktual)
        ORDER BY DATE(tanggal_kembali_aktual)
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$mulai, $akhir]);
    $perTanggal = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $perTanggal[(string) $row['tanggal']] = (int) $row['jumlah'];
    }
    $hasil = [];
    foreach ($bucket as $periodeBucket) {
        $jumlah = 0;
        $tanggal = $periodeBucket['mulai'];
        while ($tanggal < $periodeBucket['akhir']) {
            $jumlah += $perTanggal[$tanggal->format('Y-m-d')] ?? 0;
            $tanggal = $tanggal->modify('+1 day');
        }
        $hasil[] = [
            'label' => $periodeBucket['label'],
            'label_pendek' => $periodeBucket['label_pendek'],
            'jumlah' => $jumlah,
        ];
    }
    return $hasil;
}

/** Membuat kelompok waktu untuk grafik. */

function buatBucketPeriode(DateTimeImmutable $awal, DateTimeImmutable $akhir, string $mode): array
{
    $bucket = [];
    $bulanPendek = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $hariPendek = [
        1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam',
        5 => 'Jum', 6 => 'Sab', 7 => 'Min',
    ];
    $cursor = $awal;
    while ($cursor < $akhir) {
        if ($mode === 'tahunan') {
            $akhirBucket = $cursor->modify('first day of next month');
            if ($akhirBucket > $akhir) {
                $akhirBucket = $akhir;
            }
            $labelPendek = $bulanPendek[(int) $cursor->format('n')];
            $label = $labelPendek . ' ' . $cursor->format('Y');
        } elseif ($mode === 'mingguan') {
            // Kelompok mingguan mengikuti kalender Minggu-Sabtu,
            // sama dengan pilihan minggu di dalam bulan pada filter dashboard.
            $hariSampaiSabtu = 6 - (int) $cursor->format('w');
            $akhirBucket = $cursor->modify('+' . ($hariSampaiSabtu + 1) . ' days');
            if ($akhirBucket > $akhir) {
                $akhirBucket = $akhir;
            }
            $hariTerakhir = $akhirBucket->modify('-1 day');
            $label = $cursor->format('d/m') . '–' . $hariTerakhir->format('d/m');
            $labelPendek = $cursor->format('d') . '–' . $hariTerakhir->format('d');
        } else {
            $akhirBucket = $cursor->modify('+1 day');
            if ($akhirBucket > $akhir) {
                $akhirBucket = $akhir;
            }
            $labelPendek = $hariPendek[(int) $cursor->format('N')] . ' ' . $cursor->format('d');
            $label = $hariPendek[(int) $cursor->format('N')] . ', ' . $cursor->format('d-m-Y');
        }
        $bucket[] = [
            'mulai' => $cursor,
            'akhir' => $akhirBucket,
            'label' => $label,
            'label_pendek' => $labelPendek,
        ];
        $cursor = $akhirBucket;
    }
    return $bucket;
}

/**
 * Mengambil aktivitas harian dan menggabungkannya ke kelompok grafik.
 * Peminjaman memakai transaksi unik agar salinan transaksi tidak menggandakan grafik.
 */

function ambilAktivitas(
    PDO $pdo,
    string $tabel,
    string $kolomTanggal,
    string $mulai,
    string $akhir,
    array $bucket
): array {
    $kolomDiizinkan = [
        'peminjaman' => ['tanggal_pinjam'],
        'pengembalian' => ['tanggal_kembali'],
        'kunjungan' => ['tanggal_kunjungan'],
    ];
    if (!isset($kolomDiizinkan[$tabel]) || !in_array($kolomTanggal, $kolomDiizinkan[$tabel], true)) {
        throw new InvalidArgumentException('Tabel atau kolom tanggal tidak diizinkan.');
    }
    if ($tabel === 'peminjaman') {
        $sql = sqlCTETransaksiUnik() . "
            SELECT
                DATE(tanggal_pinjam) AS tanggal,
                COUNT(DISTINCT id_peminjaman) AS jumlah
            FROM transaksi_unik
            WHERE tanggal_pinjam >= ? AND tanggal_pinjam < ?
            GROUP BY DATE(tanggal_pinjam)
            ORDER BY DATE(tanggal_pinjam)
        ";
    } else {
        $sql = "
            SELECT DATE({$kolomTanggal}) AS tanggal, COUNT(*) AS jumlah
            FROM {$tabel}
            WHERE {$kolomTanggal} >= ? AND {$kolomTanggal} < ?
            GROUP BY DATE({$kolomTanggal})
            ORDER BY DATE({$kolomTanggal})
        ";
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$mulai, $akhir]);
    $perTanggal = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $perTanggal[(string) $row['tanggal']] = (int) $row['jumlah'];
    }
    $hasil = [];
    foreach ($bucket as $periodeBucket) {
        $jumlah = 0;
        $tanggal = $periodeBucket['mulai'];
        while ($tanggal < $periodeBucket['akhir']) {
            $jumlah += $perTanggal[$tanggal->format('Y-m-d')] ?? 0;
            $tanggal = $tanggal->modify('+1 day');
        }
        $hasil[] = [
            'label' => $periodeBucket['label'],
            'label_pendek' => $periodeBucket['label_pendek'],
            'jumlah' => $jumlah,
        ];
    }
    return $hasil;
}

/**
 * Membuat daftar minggu kalender di dalam satu bulan.
 * Minggu mengikuti tampilan kalender Minggu-Sabtu dan dipotong pada batas bulan.
 * Contoh November 2026: 1-7, 8-14, 15-21, 22-28, 29-30.
 */
function buatPilihanMingguDalamBulan(DateTimeImmutable $awalBulan): array
{
    $awalBulan = $awalBulan->modify('first day of this month')->setTime(0, 0);
    $akhirBulan = $awalBulan->modify('+1 month');
    $namaBulanPendek = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    $pilihan = [];
    $cursor = $awalBulan;
    $nomorMinggu = 1;

    while ($cursor < $akhirBulan) {
        // format('w'): Minggu = 0, Senin = 1, ..., Sabtu = 6.
        $hariSampaiSabtu = 6 - (int) $cursor->format('w');
        $akhirMinggu = $cursor->modify('+' . ($hariSampaiSabtu + 1) . ' days');

        if ($akhirMinggu > $akhirBulan) {
            $akhirMinggu = $akhirBulan;
        }

        $hariTerakhir = $akhirMinggu->modify('-1 day');
        $rentangTanggal = $cursor->format('j');
        $rentangLabel = $cursor->format('d');
        if ($hariTerakhir->format('j') !== $cursor->format('j')) {
            $rentangTanggal .= '–' . $hariTerakhir->format('j');
            $rentangLabel .= '–' . $hariTerakhir->format('d');
        }

        $pilihan[] = [
            'nomor' => $nomorMinggu,
            'mulai' => $cursor,
            'akhir' => $akhirMinggu,
            'label' => 'Minggu ' . $nomorMinggu . ' (' . $rentangTanggal . ' ' .
                $namaBulanPendek[(int) $awalBulan->format('n')] . ')',
            'label_periode' => 'Minggu ' . $nomorMinggu . ' (' .
                $rentangLabel . ' ' .
                $namaBulanPendek[(int) $awalBulan->format('n')] . ' ' .
                $awalBulan->format('Y') . ')',
        ];

        $cursor = $akhirMinggu;
        $nomorMinggu++;
    }

    return $pilihan;
}

/* --------------------------------------------------------------------------
 * FILTER PERIODE
 * Filter mingguan menggunakan pilihan bulan + minggu dalam bulan, bukan
 * nomor minggu ISO bawaan browser, agar lebih mudah dipahami pengguna.
 * ----------------------------------------------------------------------- */
$hariIni = new DateTimeImmutable('today');
$besok = $hariIni->modify('+1 day');
$periode = (string) ($_GET['periode'] ?? 'bulanan');
if (!in_array($periode, ['tahunan', 'bulanan', 'mingguan'], true)) {
    $periode = 'bulanan';
}
$tahunDefault = $hariIni->format('Y');
$bulanDefault = $hariIni->format('Y-m');
$tahun = (string) ($_GET['tahun'] ?? $tahunDefault);
if (!preg_match('/^\d{4}$/', $tahun) || (int) $tahun < 2000 || (int) $tahun > 2100) {
    $tahun = $tahunDefault;
}
$bulan = (string) ($_GET['bulan'] ?? $bulanDefault);
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
    $bulan = $bulanDefault;
}
$bulanMinggu = (string) ($_GET['bulan_minggu'] ?? $bulanDefault);
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulanMinggu)) {
    $bulanMinggu = $bulanDefault;
}

$namaBulanIndonesia = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
];

$awalBulanMinggu = new DateTimeImmutable($bulanMinggu . '-01');
$pilihanMingguBulan = buatPilihanMingguDalamBulan($awalBulanMinggu);

// Tentukan minggu default yang memuat tanggal hari ini pada bulan berjalan.
$mingguBulanDefault = 1;
foreach ($pilihanMingguBulan as $opsiMinggu) {
    if ($hariIni >= $opsiMinggu['mulai'] && $hariIni < $opsiMinggu['akhir']) {
        $mingguBulanDefault = (int) $opsiMinggu['nomor'];
        break;
    }
}
$mingguBulan = filter_var($_GET['minggu_bulan'] ?? $mingguBulanDefault, FILTER_VALIDATE_INT);
if ($mingguBulan === false || $mingguBulan < 1 || $mingguBulan > count($pilihanMingguBulan)) {
    $mingguBulan = $mingguBulanDefault;
}

if ($periode === 'tahunan') {
    $awalPeriode = new DateTimeImmutable($tahun . '-01-01');
    $akhirPeriode = $awalPeriode->modify('+1 year');
    $labelPeriode = 'Tahun ' . $tahun;
    $modeGrafik = 'tahunan';
    $labelRincian = 'Bulanan';
} elseif ($periode === 'mingguan') {
    $opsiMingguTerpilih = $pilihanMingguBulan[$mingguBulan - 1];
    $awalPeriode = $opsiMingguTerpilih['mulai'];
    $akhirPeriode = $opsiMingguTerpilih['akhir'];
    $labelPeriode = $opsiMingguTerpilih['label_periode'];
    $modeGrafik = 'harian';
    $labelRincian = 'Harian';
} else {
    $awalPeriode = new DateTimeImmutable($bulan . '-01');
    $akhirPeriode = $awalPeriode->modify('+1 month');
    $labelPeriode = $namaBulanIndonesia[(int) $awalPeriode->format('n')] . ' ' . $awalPeriode->format('Y');
    $modeGrafik = 'mingguan';
    $labelRincian = 'Mingguan';
}
$mulaiPeriode = $awalPeriode->format('Y-m-d');
$akhirPeriodeSql = $akhirPeriode->format('Y-m-d');
/* Rentang hari ini dan minggu berjalan untuk kartu ringkasan. */
$awalMingguIni = $hariIni->modify('monday this week');
$akhirMingguIni = $awalMingguIni->modify('+7 days');
$mulaiHariIni = $hariIni->format('Y-m-d');
$akhirHariIni = $besok->format('Y-m-d');
$mulaiMingguIni = $awalMingguIni->format('Y-m-d');
$akhirMingguIni = $akhirMingguIni->format('Y-m-d');

/* --------------------------------------------------------------------------
 * RINGKASAN KOLEKSI
 * Status eksemplar dibaca dari tabel eksemplar sebagai kondisi fisik terkini.
 * ----------------------------------------------------------------------- */
$totalJudul = (int) $pdo->query('SELECT COUNT(*) FROM buku')->fetchColumn();
$totalEksemplar = (int) $pdo->query('SELECT COUNT(*) FROM eksemplar')->fetchColumn();
$totalTersedia = (int) $pdo->query(
    "SELECT COUNT(*) FROM eksemplar WHERE status_ketersediaan = 'tersedia'"
)->fetchColumn();
$totalDipinjamSaatIni = (int) $pdo->query(
    "SELECT COUNT(*) FROM eksemplar WHERE status_ketersediaan = 'dipinjam'"
)->fetchColumn();
$totalRusak = (int) $pdo->query(
    "SELECT COUNT(*) FROM eksemplar WHERE status_ketersediaan = 'rusak'"
)->fetchColumn();
$totalHilang = (int) $pdo->query(
    "SELECT COUNT(*) FROM eksemplar WHERE status_ketersediaan = 'hilang'"
)->fetchColumn();
$totalEksemplarAktif = $totalTersedia + $totalDipinjamSaatIni;
$persentasePemanfaatan = $totalEksemplarAktif > 0
    ? round(($totalDipinjamSaatIni / $totalEksemplarAktif) * 100, 1)
    : 0;
$lebarPemanfaatan = max(0, min(100, $persentasePemanfaatan));
$sudutPemanfaatan = $lebarPemanfaatan * 3.6;

/* --------------------------------------------------------------------------
 * KPI TRANSAKSI DAN KUNJUNGAN
 * Peminjaman dihitung per transaksi; pengembalian dihitung per baris eksemplar.
 * ----------------------------------------------------------------------- */
$peminjamanHariIni = hitungRentang(
    $pdo, 'peminjaman', 'tanggal_pinjam', $mulaiHariIni, $akhirHariIni
);
$peminjamanMingguIni = hitungRentang(
    $pdo, 'peminjaman', 'tanggal_pinjam', $mulaiMingguIni, $akhirMingguIni
);
$peminjamanPeriodeTerpilih = hitungRentang(
    $pdo, 'peminjaman', 'tanggal_pinjam', $mulaiPeriode, $akhirPeriodeSql
);
$pengembalianHariIni = hitungPengembalianRentang(
    $pdo, $mulaiHariIni, $akhirHariIni
);
$kunjunganHariIni = hitungRentang(
    $pdo, 'kunjungan', 'tanggal_kunjungan', $mulaiHariIni, $akhirHariIni
);
$kunjunganPeriodeTerpilih = hitungRentang(
    $pdo, 'kunjungan', 'tanggal_kunjungan', $mulaiPeriode, $akhirPeriodeSql
);
$stmtKelasTeraktif = $pdo->prepare(
    "SELECT
        COALESCE(
            NULLIF(TRIM(s.kelas), ''),
            'Tidak diketahui'
        ) AS nama_kelas,
        COUNT(k.id_kunjungan) AS jumlah_kunjungan
     FROM kunjungan k
     INNER JOIN siswa s ON s.id_siswa = k.id_siswa
     WHERE k.tanggal_kunjungan >= ? AND k.tanggal_kunjungan < ?
     GROUP BY s.kelas
     ORDER BY jumlah_kunjungan DESC, s.kelas ASC
     LIMIT 1"
);
$stmtKelasTeraktif->execute([$mulaiPeriode, $akhirPeriodeSql]);
$dataKelasTeraktif = $stmtKelasTeraktif->fetch(PDO::FETCH_ASSOC) ?: [];
$kelasTeraktif = $dataKelasTeraktif['nama_kelas'] ?? '-';
$jumlahKunjunganKelasTeraktif = (int) ($dataKelasTeraktif['jumlah_kunjungan'] ?? 0);

/* --------------------------------------------------------------------------
 * KPI 5: KELAS DENGAN PEMINJAMAN BUKU TERBANYAK
 * Menghitung jumlah eksemplar yang dipinjam oleh siswa pada setiap kelas.
 * Data transaksi duplikat disaring menggunakan CTE transaksi unik.
 * ----------------------------------------------------------------------- */
$stmtKelasPeminjamanTerbanyak = $pdo->prepare(
    sqlCTETransaksiUnik() . "
        SELECT
            COALESCE(
                NULLIF(TRIM(s.kelas), ''),
                'Tidak diketahui'
            ) AS nama_kelas,
            COUNT(DISTINCT d.id_detail_peminjaman) AS jumlah_eksemplar,
            COUNT(DISTINCT d.id_peminjaman) AS jumlah_transaksi
        FROM detail_unik d
        INNER JOIN siswa s
            ON s.id_siswa = d.id_siswa
        WHERE d.tanggal_pinjam >= ?
          AND d.tanggal_pinjam < ?
        GROUP BY
            COALESCE(
                NULLIF(TRIM(s.kelas), ''),
                'Tidak diketahui'
            )
        ORDER BY
            jumlah_eksemplar DESC,
            nama_kelas ASC
        LIMIT 1
    "
);
$stmtKelasPeminjamanTerbanyak->execute([$mulaiPeriode, $akhirPeriodeSql]);
$dataKelasPeminjamanTerbanyak =
    $stmtKelasPeminjamanTerbanyak->fetch(PDO::FETCH_ASSOC) ?: [];
$kelasPeminjamanTerbanyak = $dataKelasPeminjamanTerbanyak['nama_kelas'] ?? '-';
$jumlahEksemplarKelasPeminjaman = (int) ($dataKelasPeminjamanTerbanyak['jumlah_eksemplar'] ?? 0);
$jumlahTransaksiKelasPeminjaman = (int) ($dataKelasPeminjamanTerbanyak['jumlah_transaksi'] ?? 0);
$adaDataKelasPeminjaman = $jumlahEksemplarKelasPeminjaman > 0;

/* --------------------------------------------------------------------------
 * PENGAWASAN KETERLAMBATAN
 * ----------------------------------------------------------------------- */
// Keterlambatan aktif: detail unik yang masih dipinjam dan telah melewati jatuh tempo.
$stmtTerlambat = $pdo->prepare(
    sqlCTETransaksiUnik() . "
        SELECT
            COUNT(*) AS jumlah_eksemplar,
            COUNT(DISTINCT id_peminjaman) AS jumlah_transaksi
        FROM detail_unik
        WHERE status_detail = 'dipinjam'
          AND tanggal_kembali_aktual IS NULL
          AND DATE(batas_kembali) < ?
    "
);
$stmtTerlambat->execute([$hariIni->format('Y-m-d')]);
$dataTerlambat = $stmtTerlambat->fetch(PDO::FETCH_ASSOC) ?: [];
$jumlahTerlambat = (int) ($dataTerlambat['jumlah_eksemplar'] ?? 0);
$transaksiTerlambat = (int) ($dataTerlambat['jumlah_transaksi'] ?? 0);
// Riwayat terlambat: tanggal pengembalian aktual melewati batas kembali.
$stmtRiwayatTerlambat = $pdo->prepare(
    sqlCTETransaksiUnik() . "
        SELECT
            COUNT(*) AS jumlah_eksemplar,
            COUNT(DISTINCT id_peminjaman) AS jumlah_transaksi
        FROM detail_unik
        WHERE tanggal_kembali_aktual IS NOT NULL
          AND DATE(tanggal_kembali_aktual) > DATE(batas_kembali)
    "
);
$stmtRiwayatTerlambat->execute();
$dataRiwayatTerlambat = $stmtRiwayatTerlambat->fetch(PDO::FETCH_ASSOC) ?: [];
$jumlahRiwayatTerlambat = (int) ($dataRiwayatTerlambat['jumlah_eksemplar'] ?? 0);
$transaksiRiwayatTerlambat = (int) ($dataRiwayatTerlambat['jumlah_transaksi'] ?? 0);
// Batas tanggal evaluasi untuk KPI peminjaman aktif.
// Periode lampau dinilai pada hari terakhir periode; periode berjalan dinilai sampai hari ini.
// Periode mendatang belum dapat dinilai.
$periodeKpiMasaDepan = $awalPeriode > $hariIni;
$tanggalAcuanKpi = $akhirPeriode->modify('-1 day');
if ($tanggalAcuanKpi > $hariIni) {
    $tanggalAcuanKpi = $hariIni;
}
$tanggalAcuanKpiSql = $tanggalAcuanKpi->format('Y-m-d');
// KPI 1: tingkat pengembalian tepat waktu.
// Pembilang: eksemplar yang dikembalikan pada atau sebelum batas pengembalian.
// Penyebut: seluruh eksemplar yang dikembalikan pada periode terpilih.
$targetPengembalianTepatWaktu = (float) $targetKpi['pengembalian_tepat_waktu'];
$stmtPengembalianTepatWaktu = $pdo->prepare(
    sqlCTETransaksiUnik() . "
        SELECT
            COUNT(*) AS total_dikembalikan,
            COALESCE(
                SUM(
                    CASE
                        WHEN DATE(tanggal_kembali_aktual) <= DATE(batas_kembali) THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS tepat_waktu
        FROM detail_unik
        WHERE tanggal_kembali_aktual IS NOT NULL
          AND DATE(tanggal_kembali_aktual) >= ?
          AND DATE(tanggal_kembali_aktual) < ?
    "
);
$stmtPengembalianTepatWaktu->execute([$mulaiPeriode, $akhirPeriodeSql]);
$dataPengembalianTepatWaktu = $stmtPengembalianTepatWaktu->fetch(PDO::FETCH_ASSOC) ?: [];
$totalPengembalianPeriode = (int) ($dataPengembalianTepatWaktu['total_dikembalikan'] ?? 0);
$jumlahPengembalianTepatWaktu = (int) ($dataPengembalianTepatWaktu['tepat_waktu'] ?? 0);
$persentasePengembalianTepatWaktu = $totalPengembalianPeriode > 0
    ? round(($jumlahPengembalianTepatWaktu / $totalPengembalianPeriode) * 100, 1)
    : 0;
$lebarPengembalianTepatWaktu = max(0, min(100, $persentasePengembalianTepatWaktu));
$statusKpiPengembalianTepatWaktu = $totalPengembalianPeriode === 0
    ? 'Belum ada data'
    : ($persentasePengembalianTepatWaktu >= $targetPengembalianTepatWaktu
        ? 'Tercapai'
        : 'Belum tercapai');
// KPI 2: rata-rata seluruh aktivitas kunjungan per bulan.
// Filter tahunan menghitung rata-rata dari bulan yang sudah berjalan;
// filter bulanan/mingguan menggunakan bulan yang memuat periode terpilih.
if ($periode === 'tahunan') {
    $awalBulanKpiPengunjung = new DateTimeImmutable($tahun . '-01-01');
    $tahunDipilih = (int) $tahun;
    $tahunSekarang = (int) $hariIni->format('Y');
    if ($tahunDipilih < $tahunSekarang) {
        $jumlahBulanKpiPengunjung = 12;
    } elseif ($tahunDipilih === $tahunSekarang) {
        $jumlahBulanKpiPengunjung = (int) $hariIni->format('n');
    } else {
        $jumlahBulanKpiPengunjung = 0;
    }
} else {
    $awalBulanKpiPengunjung = new DateTimeImmutable($awalPeriode->format('Y-m-01'));
    $jumlahBulanKpiPengunjung = 1;
}
$ringkasanPengunjungKpi = ringkasanPengunjungBulanan(
    $pdo,
    $awalBulanKpiPengunjung,
    $jumlahBulanKpiPengunjung
);
$rataRataPengunjungPerBulan = (int) $ringkasanPengunjungKpi['rata_rata'];
$totalKunjunganBulanan = (int) $ringkasanPengunjungKpi['total_kunjungan_bulanan'];
$adaDataPengunjungKpi = (bool) $ringkasanPengunjungKpi['ada_data'];
// Target kunjungan bersifat tetap untuk semua bulan yang dipilih.
// Jika belum pernah diatur atau masih berupa nilai rasio lama (misalnya 0,20 atau 1,11),
// sistem menetapkan target awal satu kali dari rata-rata pengunjung unik selama 12 bulan
// kalender lengkap sebelum bulan berjalan, lalu menyimpannya ke database.
$targetKunjunganPerBulanTersimpan = (float) ($targetKpi['kunjungan_per_kapita'] ?? 0);
$targetKunjunganTersimpanBilanganBulat = abs(
    $targetKunjunganPerBulanTersimpan - round($targetKunjunganPerBulanTersimpan)
) < 0.00001;
$targetKunjunganTersimpanValid =
    $targetKunjunganPerBulanTersimpan >= 1 && $targetKunjunganTersimpanBilanganBulat;
if (!$targetKunjunganTersimpanValid) {
    // Gunakan 12 bulan lengkap sebelum bulan saat ini agar baseline tidak bergantung
    // pada filter Januari/Februari/Maret yang sedang dipilih staf.
    $awalBulanBaselineTarget = (new DateTimeImmutable($hariIni->format('Y-m-01')))
        ->modify('-12 months');
    $ringkasanBaselineTarget = ringkasanPengunjungBulanan(
        $pdo,
        $awalBulanBaselineTarget,
        12
    );
    // Jika belum ada riwayat kunjungan, gunakan nilai awal minimum 1 kunjungan/bulan.
    $targetKunjunganPerBulanTersimpan = max(
        1,
        (int) $ringkasanBaselineTarget['rata_rata']
    );
    // Simpan baseline hanya saat target belum tersedia/nilai lama tidak valid.
    // Setelah tersimpan, semua bulan akan memakai angka yang sama sampai admin mengubahnya.
    if ($targetKpiStorageReady) {
        $stmtInisialisasiTargetKunjungan = $pdo->prepare(
            "INSERT INTO pengaturan_dashboard_kpi (kode, nilai_target, nilai_target_default, updated_by)
             VALUES ('kunjungan_per_kapita', :nilai_target, :nilai_target_default, :updated_by)
             ON DUPLICATE KEY UPDATE
                nilai_target = COALESCE(nilai_target, VALUES(nilai_target)),
                nilai_target_default = COALESCE(nilai_target_default, VALUES(nilai_target_default)),
                updated_by = VALUES(updated_by)"
        );
        $stmtInisialisasiTargetKunjungan->execute([
            ':nilai_target' => (string) $targetKunjunganPerBulanTersimpan,
            ':nilai_target_default' => (string) $targetKunjunganPerBulanTersimpan,
            ':updated_by' => isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null,
        ]);
        $targetKpi['kunjungan_per_kapita'] = $targetKunjunganPerBulanTersimpan;
    }
}
$targetKunjunganPerBulan = max(1, (int) round($targetKunjunganPerBulanTersimpan));
$statusKpiKunjungan = !$adaDataPengunjungKpi
    ? 'Belum ada data'
    : ($rataRataPengunjungPerBulan >= $targetKunjunganPerBulan ? 'Tercapai' : 'Belum tercapai');
// KPI 4: jumlah eksemplar yang dipinjam per bulan.
// Filter bulanan memakai bulan terpilih; filter tahunan memakai rata-rata per bulan;
// filter mingguan memakai bulan yang memuat minggu terpilih agar satuannya konsisten.
$ringkasanPeminjamanKpi = ringkasanPeminjamanBulanan(
    $pdo,
    $awalBulanKpiPengunjung,
    $jumlahBulanKpiPengunjung
);
$jumlahPeminjamanBukuPerBulan = (int) round((float) $ringkasanPeminjamanKpi['rata_rata']);
$totalEksemplarDipinjamDalamPengamatan = (int) $ringkasanPeminjamanKpi['total_eksemplar'];
$adaDataPeminjamanBukuKpi = (bool) $ringkasanPeminjamanKpi['ada_data'];
// Target awal diambil dari rata-rata 12 bulan lengkap sebelum bulan berjalan,
// lalu disimpan agar target tidak berubah saat staf mengganti filter bulan.
$targetPeminjamanBukuTersimpan = (float) ($targetKpi['jumlah_peminjaman_buku'] ?? 0);
$targetPeminjamanBukuValid = $targetPeminjamanBukuTersimpan >= 1
    && abs($targetPeminjamanBukuTersimpan - round($targetPeminjamanBukuTersimpan)) < 0.00001;
if (!$targetPeminjamanBukuValid) {
    $awalBulanBaselinePeminjaman = (new DateTimeImmutable($hariIni->format('Y-m-01')))->modify('-12 months');
    $baselinePeminjaman = ringkasanPeminjamanBulanan($pdo, $awalBulanBaselinePeminjaman, 12);
    $targetPeminjamanBukuTersimpan = max(1, (int) $baselinePeminjaman['rata_rata_target']);
    if ($targetKpiStorageReady) {
        $stmtInisialisasiTargetPeminjaman = $pdo->prepare(
            "INSERT INTO pengaturan_dashboard_kpi (kode, nilai_target, nilai_target_default, updated_by)
             VALUES ('jumlah_peminjaman_buku', :nilai_target, :nilai_target_default, :updated_by)
             ON DUPLICATE KEY UPDATE
                nilai_target = COALESCE(nilai_target, VALUES(nilai_target)),
                nilai_target_default = COALESCE(nilai_target_default, VALUES(nilai_target_default)),
                updated_by = VALUES(updated_by)"
        );
        $stmtInisialisasiTargetPeminjaman->execute([
            ':nilai_target' => (string) $targetPeminjamanBukuTersimpan,
            ':nilai_target_default' => (string) $targetPeminjamanBukuTersimpan,
            ':updated_by' => isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null,
        ]);
        $targetKpi['jumlah_peminjaman_buku'] = $targetPeminjamanBukuTersimpan;
    }
}
$targetPeminjamanBukuPerBulan = max(1, (int) round($targetPeminjamanBukuTersimpan));
$statusKpiPeminjamanBuku = !$adaDataPeminjamanBukuKpi
    ? 'Belum ada data'
    : ($jumlahPeminjamanBukuPerBulan >= $targetPeminjamanBukuPerBulan ? 'Tercapai' : 'Belum tercapai');
$skalaPeminjamanBukuKpi = max(1, $targetPeminjamanBukuPerBulan) * 1.25;
$lebarPeminjamanBukuKpi = max(0, min(100, ($jumlahPeminjamanBukuPerBulan / $skalaPeminjamanBukuKpi) * 100));
$posisiTargetPeminjamanBukuKpi = max(0, min(100, ($targetPeminjamanBukuPerBulan / $skalaPeminjamanBukuKpi) * 100));
$kekuranganPeminjamanBukuKpi = max(0, $targetPeminjamanBukuPerBulan - $jumlahPeminjamanBukuPerBulan);
$kelebihanPeminjamanBukuKpi = max(0, $jumlahPeminjamanBukuPerBulan - $targetPeminjamanBukuPerBulan);
$persentasePencapaianPeminjamanBukuKpi = $targetPeminjamanBukuPerBulan > 0
    ? round(($jumlahPeminjamanBukuPerBulan / $targetPeminjamanBukuPerBulan) * 100, 1)
    : 0;

// KPI 3: peminjaman aktif yang melewati jatuh tempo pada tanggal acuan.
// Periode lampau dinilai pada hari terakhir periode; periode berjalan sampai hari ini.
$periodeKpiMasaDepan = $awalPeriode > $hariIni;
$tanggalAcuanKpi = $akhirPeriode->modify('-1 day');
if ($tanggalAcuanKpi > $hariIni) {
    $tanggalAcuanKpi = $hariIni;
}
$tanggalAcuanKpiSql = $tanggalAcuanKpi->format('Y-m-d');
$targetPeminjamanTerlambatAktif = (int) $targetKpi['peminjaman_aktif_terlambat'];
$jumlahTerlambatPeriode = 0;
$jumlahPeminjamTerlambatPeriode = 0;
$totalTransaksiSampaiAcuan = 0;
if (!$periodeKpiMasaDepan) {
    $stmtTerlambatPeriode = $pdo->prepare(
        sqlCTETransaksiUnik() . "
            SELECT
                COUNT(*) AS jumlah_eksemplar,
                COUNT(DISTINCT id_siswa) AS jumlah_peminjam
            FROM detail_unik
            WHERE DATE(tanggal_pinjam) <= ?
              AND (
                    tanggal_kembali_aktual IS NULL
                    OR DATE(tanggal_kembali_aktual) > ?
                  )
              AND DATE(batas_kembali) < ?
        "
    );
    $stmtTerlambatPeriode->execute([
        $tanggalAcuanKpiSql,
        $tanggalAcuanKpiSql,
        $tanggalAcuanKpiSql
    ]);
    $dataTerlambatPeriode = $stmtTerlambatPeriode->fetch(PDO::FETCH_ASSOC) ?: [];
    $jumlahTerlambatPeriode = (int) ($dataTerlambatPeriode['jumlah_eksemplar'] ?? 0);
    $jumlahPeminjamTerlambatPeriode = (int) ($dataTerlambatPeriode['jumlah_peminjam'] ?? 0);
    $stmtTransaksiSampaiAcuan = $pdo->prepare(
        sqlCTETransaksiUnik() . "
            SELECT COUNT(*)
            FROM transaksi_unik
            WHERE DATE(tanggal_pinjam) <= ?
        "
    );
    $stmtTransaksiSampaiAcuan->execute([$tanggalAcuanKpiSql]);
    $totalTransaksiSampaiAcuan = (int) $stmtTransaksiSampaiAcuan->fetchColumn();
}
$statusKpiAktifTerlambat = $periodeKpiMasaDepan
    ? 'Belum ada data'
    : ($totalTransaksiSampaiAcuan === 0
        ? 'Belum ada data'
        : ($jumlahTerlambatPeriode <= $targetPeminjamanTerlambatAktif
            ? 'Tercapai'
            : 'Belum tercapai'));
// Angka keterlambatan ringkasan saat ini tetap digunakan pada panel pengawasan di bawah.
$persentaseTerlambat = $totalDipinjamSaatIni > 0
    ? round(($jumlahTerlambat / $totalDipinjamSaatIni) * 100, 1)
    : 0;
$lebarTerlambat = max(0, min(100, $persentaseTerlambat));
$sudutTerlambat = $lebarTerlambat * 3.6;
// Skala visual dibuat proporsional untuk jumlah kunjungan per bulan.
// Skala meter ditentukan dari target tetap, bukan nilai aktual per bulan,
// sehingga posisi garis target tidak ikut berubah ketika filter bulan diganti.
$skalaKunjunganKpi = max(1, $targetKunjunganPerBulan) * 1.25;
$lebarRataRataPengunjung = max(0, min(100, ($rataRataPengunjungPerBulan / $skalaKunjunganKpi) * 100));
$posisiTargetPengunjung = max(0, min(100, ($targetKunjunganPerBulan / $skalaKunjunganKpi) * 100));
// Fungsi kelas status digunakan oleh seluruh kartu KPI.
$kelasStatusKpi = static function (string $status): string {
    if ($status === 'Tercapai') {
        return 'is-achieved';
    }
    if ($status === 'Belum tercapai') {
        return 'is-not-achieved';
    }
    return 'is-no-data';
};

/* --------------------------------------------------------------------------
 * DATA GRAFIK DAN BUKU POPULER
 * ----------------------------------------------------------------------- */
$bucketPeriode = buatBucketPeriode($awalPeriode, $akhirPeriode, $modeGrafik);
$dataPeminjaman = ambilAktivitas(
    $pdo, 'peminjaman', 'tanggal_pinjam', $mulaiPeriode, $akhirPeriodeSql, $bucketPeriode
);
$dataPengembalian = ambilPengembalianAktivitas(
    $pdo, $mulaiPeriode, $akhirPeriodeSql, $bucketPeriode
);
$dataKunjungan = ambilAktivitas(
    $pdo, 'kunjungan', 'tanggal_kunjungan', $mulaiPeriode, $akhirPeriodeSql, $bucketPeriode
);
$jumlahGrafikPeminjaman = array_map('intval', array_column($dataPeminjaman, 'jumlah'));
$jumlahGrafikPengembalian = array_map('intval', array_column($dataPengembalian, 'jumlah'));
$jumlahGrafikKunjungan = array_map('intval', array_column($dataKunjungan, 'jumlah'));
$maksGrafik = max(array_merge([1], $jumlahGrafikPeminjaman, $jumlahGrafikPengembalian));
// Gunakan batas sumbu kelipatan 4 agar label skala tidak berulang (misalnya 0, 1, 1, 2, 2).
$maksGrafik = max(4, (int) (ceil($maksGrafik / 4) * 4));
$maksGrafikKunjungan = max(array_merge([1], $jumlahGrafikKunjungan));
$stmtPopuler = $pdo->query(
    sqlCTETransaksiUnik() . "
        SELECT
            b.id_buku,
            b.judul_buku,
            b.pengarang,
            COUNT(*) AS frekuensi
        FROM detail_unik d
        INNER JOIN eksemplar e ON e.id_eksemplar = d.id_eksemplar
        INNER JOIN buku b ON b.id_buku = e.id_buku
        GROUP BY b.id_buku, b.judul_buku, b.pengarang
        ORDER BY frekuensi DESC, b.judul_buku ASC
        LIMIT 5
    "
);
$bukuPopuler = $stmtPopuler->fetchAll(PDO::FETCH_ASSOC);
$maksPopuler = 1;
if ($bukuPopuler) {
    $maksPopuler = max(1, (int) $bukuPopuler[0]['frekuensi']);
}
/* Koordinat grafik garis SVG. */
$chartWidth = 960;
$chartHeight = 310;
$plotLeft = 62;
$plotRight = 930;
$plotTop = 28;
$plotBottom = 238;
$jumlahTitik = count($dataPeminjaman);
$jarakX = $jumlahTitik > 1
    ? ($plotRight - $plotLeft) / ($jumlahTitik - 1)
    : 0;
$pointsPinjam = [];
$pointsKembali = [];
$koordinatGrafik = [];
foreach ($dataPeminjaman as $i => $item) {
    $x = $jumlahTitik > 1
        ? $plotLeft + ($i * $jarakX)
        : ($plotLeft + $plotRight) / 2;
    $jumlahKembali = (int) ($dataPengembalian[$i]['jumlah'] ?? 0);
    $yPinjam = $plotBottom - (((int) $item['jumlah'] / $maksGrafik) * ($plotBottom - $plotTop));
    $yKembali = $plotBottom - (($jumlahKembali / $maksGrafik) * ($plotBottom - $plotTop));
    $pointsPinjam[] = round($x, 1) . ',' . round($yPinjam, 1);
    $pointsKembali[] = round($x, 1) . ',' . round($yKembali, 1);
    $koordinatGrafik[] = [
        'x' => round($x, 1),
        'y_pinjam' => round($yPinjam, 1),
        'y_kembali' => round($yKembali, 1),
        'label' => $item['label'],
        'label_pendek' => $item['label_pendek'],
        'peminjaman' => (int) $item['jumlah'],
        'pengembalian' => $jumlahKembali,
    ];
}
$namaAdmin = (string) ($_SESSION['admin_name'] ?? $_SESSION['nama_admin'] ?? 'Administrator');
?>
<?php
// Layout bersama: header memuat sidebar, topbar, stylesheet, dan membuka main.
$pageTitle = 'Dashboard Operasional';
$pageSubtitle = 'Monitoring layanan perpustakaan SMPN 1 Trangkil';
$pageCss = 'dashboard.css';
$pageContentClass = 'container dashboard-content';
require_once __DIR__ . '/layouts/admin_header.php';
?>
            <section class="dashboard-heading">
                <div>
                    <span class="dashboard-eyebrow">PUSAT MONITORING PERPUSTAKAAN</span>
                    <h1>Dashboard Perpustakaan</h1>
                    <p>Monitoring KPI, aktivitas sirkulasi, kondisi koleksi, dan kunjungan perpustakaan.</p>
                </div>
                <div class="dashboard-heading-date">
                    <span>Periode grafik</span>
                    <strong><?= h($labelPeriode) ?></strong>
                </div>
            </section>
            <form method="get" action="dashboard.php" class="dashboard-filter" aria-label="Filter periode dashboard">
                <div class="dashboard-filter-group">
                    <label for="periode">Tampilkan berdasarkan</label>
                    <select id="periode" name="periode" class="dashboard-control">
                        <option value="tahunan" <?= $periode === 'tahunan' ? 'selected' : '' ?>>Per tahun</option>
                        <option value="bulanan" <?= $periode === 'bulanan' ? 'selected' : '' ?>>Per bulan</option>
                        <option value="mingguan" <?= $periode === 'mingguan' ? 'selected' : '' ?>>Per minggu</option>
                    </select>
                </div>
                <div class="dashboard-filter-group period-filter-field"
                     data-period-field="tahunan" <?= $periode !== 'tahunan' ? 'hidden' : '' ?>>
                    <label for="tahun">Pilih tahun</label>
                    <input id="tahun" name="tahun" type="number" min="2000" max="2100"
                           class="dashboard-control" value="<?= h($tahun) ?>">
                </div>
                <div class="dashboard-filter-group period-filter-field"
                     data-period-field="bulanan" <?= $periode !== 'bulanan' ? 'hidden' : '' ?>>
                    <label for="bulan">Pilih bulan</label>
                    <input id="bulan" name="bulan" type="month"
                           class="dashboard-control" value="<?= h($bulan) ?>">
                </div>
                <div class="dashboard-filter-group period-filter-field"
                     data-period-field="mingguan" <?= $periode !== 'mingguan' ? 'hidden' : '' ?>>
                    <label for="bulan_minggu">Pilih bulan</label>
                    <input id="bulan_minggu" name="bulan_minggu" type="month"
                           class="dashboard-control" value="<?= h($bulanMinggu) ?>">
                </div>
                <div class="dashboard-filter-group period-filter-field"
                     data-period-field="mingguan" <?= $periode !== 'mingguan' ? 'hidden' : '' ?>>
                    <label for="minggu_bulan">Pilih minggu dalam bulan</label>
                    <select id="minggu_bulan" name="minggu_bulan" class="dashboard-control">
                        <?php foreach ($pilihanMingguBulan as $opsiMinggu): ?>
                            <option value="<?= (int) $opsiMinggu['nomor'] ?>"
                                <?= (int) $mingguBulan === (int) $opsiMinggu['nomor'] ? 'selected' : '' ?>>
                                <?= h($opsiMinggu['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="dashboard-filter-button">Terapkan Filter</button>
            </form>
            <section class="dashboard-kpi-section" aria-labelledby="dashboard-kpi-title">
                <div class="dashboard-section-heading">
                    <div>
                        <span class="dashboard-eyebrow">PENGUKURAN KINERJA</span>
                        <h2 id="dashboard-kpi-title">Indikator Kinerja Utama (KPI)</h2>
                        <p>Lima indikator untuk memantau ketepatan pengembalian, kunjungan, keterlambatan, jumlah peminjaman buku per bulan, dan kelas dengan peminjaman terbanyak.</p>
                    </div>
                    <span class="dashboard-card-tag">5 KPI utama</span>
                </div>
                <details class="dashboard-kpi-settings" <?= isset($_GET['buka_target']) ? 'open' : '' ?>>
                    <summary><span>Pengaturan target KPI</span><small>Ubah target tanpa mengedit kode</small></summary>
                    <form method="post" action="dashboard.php<?= !empty($_GET) ? '?' . h(http_build_query($_GET)) : '' ?>" class="dashboard-kpi-settings-form">
                        <input type="hidden" name="aksi" value="simpan_target_kpi">
                        <input type="hidden" name="csrf_kpi_target" value="<?= h($_SESSION['csrf_kpi_target']) ?>">
                        <div class="dashboard-kpi-settings-grid">
                            <div class="dashboard-kpi-setting-field" data-kpi-slider-control data-kpi-key="return">
                                <div class="dashboard-kpi-setting-heading">
                                    <label for="target_pengembalian_tepat_waktu_slider">Target pengembalian tepat waktu</label>
                                    <output class="dashboard-kpi-slider-value" id="target_pengembalian_tepat_waktu_value" for="target_pengembalian_tepat_waktu_slider"><?= h(number_format((float) $targetKpi['pengembalian_tepat_waktu'], 1, ',', '.')) ?>%</output>
                                </div>
                                <input class="dashboard-kpi-range" id="target_pengembalian_tepat_waktu_slider" type="range" min="0" max="100" step="0.5" value="<?= h(number_format((float) $targetKpi['pengembalian_tepat_waktu'], 1, '.', '')) ?>" data-sync-input="target_pengembalian_tepat_waktu" aria-label="Geser target pengembalian tepat waktu">
                                <div class="dashboard-kpi-setting-input"><input id="target_pengembalian_tepat_waktu" name="target_pengembalian_tepat_waktu" type="number" min="0" max="100" step="0.1" required value="<?= h(number_format((float) $targetKpi['pengembalian_tepat_waktu'], 1, '.', '')) ?>"><span>%</span></div>
                            </div>
                            <div class="dashboard-kpi-setting-field" data-kpi-slider-control data-kpi-key="visits">
                                <div class="dashboard-kpi-setting-heading">
                                    <label for="target_kunjungan_per_kapita_slider">Target rata-rata kunjungan per bulan</label>
                                    <output class="dashboard-kpi-slider-value" id="target_kunjungan_per_kapita_value" for="target_kunjungan_per_kapita_slider"><?= number_format($targetKunjunganPerBulan, 0, ',', '.') ?> kunjungan/bulan</output>
                                </div>
                                <input class="dashboard-kpi-range" id="target_kunjungan_per_kapita_slider" type="range" min="1" max="<?= h((string) min(1000000, max(100, $targetKunjunganPerBulan * 2))) ?>" step="1" value="<?= h((string) $targetKunjunganPerBulan) ?>" data-sync-input="target_kunjungan_per_kapita" aria-label="Geser target rata-rata kunjungan per bulan">
                                <div class="dashboard-kpi-setting-input"><input id="target_kunjungan_per_kapita" name="target_kunjungan_per_kapita" type="number" min="1" max="1000000" step="1" required value="<?= h((string) $targetKunjunganPerBulan) ?>"><span>kunjungan/bulan</span></div>
                                <small>Target dihitung dalam jumlah seluruh aktivitas kunjungan per bulan. Geser slider atau ketik jumlah kunjungan yang ditargetkan.</small>
                            </div>
                            <div class="dashboard-kpi-setting-field" data-kpi-slider-control data-kpi-key="overdue">
                                <div class="dashboard-kpi-setting-heading">
                                    <label for="target_peminjaman_terlambat_slider">Batas peminjaman aktif melewati jatuh tempo</label>
                                    <output class="dashboard-kpi-slider-value" id="target_peminjaman_terlambat_value" for="target_peminjaman_terlambat_slider"><?= number_format((int) $targetKpi['peminjaman_aktif_terlambat'], 0, ',', '.') ?> eksemplar</output>
                                </div>
                                <input class="dashboard-kpi-range" id="target_peminjaman_terlambat_slider" type="range" min="0" max="<?= max(1000, min(1000000, (int) $targetKpi['peminjaman_aktif_terlambat'])) ?>" step="1" value="<?= (int) $targetKpi['peminjaman_aktif_terlambat'] ?>" data-sync-input="target_peminjaman_terlambat" aria-label="Geser batas peminjaman aktif melewati jatuh tempo">
                                <div class="dashboard-kpi-setting-input"><input id="target_peminjaman_terlambat" name="target_peminjaman_terlambat" type="number" min="0" max="1000000" step="1" required value="<?= h((string) (int) $targetKpi['peminjaman_aktif_terlambat']) ?>"><span>eksemplar</span></div>
                            </div>
                            <div class="dashboard-kpi-setting-field" data-kpi-slider-control data-kpi-key="loans">
                                <div class="dashboard-kpi-setting-heading">
                                    <label for="target_jumlah_peminjaman_buku_slider">Target jumlah peminjaman buku per bulan</label>
                                    <output class="dashboard-kpi-slider-value" id="target_jumlah_peminjaman_buku_value" for="target_jumlah_peminjaman_buku_slider"><?= number_format($targetPeminjamanBukuPerBulan, 0, ',', '.') ?> eksemplar/bulan</output>
                                </div>
                                <input class="dashboard-kpi-range" id="target_jumlah_peminjaman_buku_slider" type="range" min="1" max="<?= h((string) min(1000000, max(100, $targetPeminjamanBukuPerBulan * 2))) ?>" step="1" value="<?= h((string) $targetPeminjamanBukuPerBulan) ?>" data-sync-input="target_jumlah_peminjaman_buku" aria-label="Geser target jumlah peminjaman buku per bulan">
                                <div class="dashboard-kpi-setting-input"><input id="target_jumlah_peminjaman_buku" name="target_jumlah_peminjaman_buku" type="number" min="1" max="1000000" step="1" required value="<?= h((string) $targetPeminjamanBukuPerBulan) ?>"><span>eksemplar/bulan</span></div>
                                <small>Target dihitung dari jumlah eksemplar yang dipinjam setiap bulan. Pada filter tahunan, nilai yang ditampilkan adalah rata-rata per bulan.</small>
                            </div>
                        </div>
                        <div class="dashboard-kpi-settings-actions">
                            <span id="dashboard-kpi-save-state" role="status">Perubahan slider hanya pratinjau. Tekan Simpan Perubahan untuk menerapkannya.</span>
                            <div class="dashboard-kpi-settings-action-buttons">
                                <button type="button" class="dashboard-kpi-cancel-button" id="dashboard-kpi-cancel-changes">Batalkan</button>
                                <button type="submit" class="dashboard-filter-button" id="dashboard-kpi-save-button" disabled data-storage-ready="<?= $targetKpiStorageReady ? '1' : '0' ?>">Simpan Perubahan</button>
                            </div>
                        </div>
                    </form>
                    <form method="post" action="dashboard.php<?= !empty($_GET) ? '?' . h(http_build_query($_GET)) : '' ?>" class="dashboard-kpi-reset-form" id="dashboard-kpi-reset-form">
                        <input type="hidden" name="aksi" value="reset_target_kpi">
                        <input type="hidden" name="csrf_kpi_target" value="<?= h($_SESSION['csrf_kpi_target']) ?>">
                        <span>Target awal disimpan terpisah dan dapat dipulihkan kapan saja.</span>
                        <button type="submit" class="dashboard-kpi-cancel-button" <?= !$targetKpiStorageReady ? 'disabled' : '' ?>>Kembalikan ke Target Awal</button>
                    </form>
                </details>
                <?php if ($targetKpiFlash !== ''): ?>
                    <div class="dashboard-kpi-settings-message <?= strpos($targetKpiFlash, 'gagal') !== false ? 'is-error' : 'is-success' ?>" role="status"><?= h($targetKpiFlash) ?></div>
                <?php elseif (!$targetKpiStorageReady && $targetKpiStorageError !== ''): ?>
                    <div class="dashboard-kpi-settings-message is-error" role="alert"><?= h($targetKpiStorageError) ?></div>
                <?php endif; ?>
                <div class="dashboard-kpi-grid">
                    <article class="dashboard-kpi-card <?= $kelasStatusKpi($statusKpiPengembalianTepatWaktu) ?>">
                        <div class="dashboard-kpi-card-top">
                            <span class="dashboard-kpi-label">Tingkat pengembalian tepat waktu</span>
                            <span class="dashboard-kpi-unit">Persentase</span>
                        </div>
                        <strong class="dashboard-kpi-value">
                            <?= $totalPengembalianPeriode > 0 ? number_format($persentasePengembalianTepatWaktu, 1, ',', '.') . '%' : '—' ?>
                        </strong>
                        <div class="dashboard-kpi-target-row">
                            <span data-target-label="return">Target ≥ <?= number_format($targetPengembalianTepatWaktu, 1, ',', '.') ?>%</span>
                            <span class="dashboard-kpi-status <?= $kelasStatusKpi($statusKpiPengembalianTepatWaktu) ?>"><?= h($statusKpiPengembalianTepatWaktu) ?></span>
                        </div>
                        <div class="dashboard-kpi-meter" data-target-draggable="return"
                             role="group"
                             aria-label="Geser garis target pengembalian tepat waktu. Pengembalian tepat waktu <?= h(number_format($persentasePengembalianTepatWaktu, 1, ',', '.')) ?> persen, target <?= h(number_format($targetPengembalianTepatWaktu, 0, ',', '.')) ?> persen">
                            <span class="dashboard-kpi-meter-fill" style="width: <?= $lebarPengembalianTepatWaktu ?>%"></span>
                            <i class="dashboard-kpi-meter-target" data-target-marker="return" role="slider" tabindex="0" aria-label="Target pengembalian tepat waktu" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= h((string) $targetPengembalianTepatWaktu) ?>" style="left: <?= $targetPengembalianTepatWaktu ?>%"></i>
                        </div>
                        <p>
                            <?= number_format($jumlahPengembalianTepatWaktu) ?> dari
                            <?= number_format($totalPengembalianPeriode) ?> eksemplar dikembalikan tepat waktu.
                        </p>
                    </article>
                    <article class="dashboard-kpi-card <?= $kelasStatusKpi($statusKpiKunjungan) ?>">
                        <div class="dashboard-kpi-card-top">
                            <span class="dashboard-kpi-label">Rata-rata kunjungan per bulan</span>
                            <span class="dashboard-kpi-unit">Orang/bulan</span>
                        </div>
                        <strong class="dashboard-kpi-value">
                            <?= $adaDataPengunjungKpi ? number_format($rataRataPengunjungPerBulan, 0, ',', '.') : '—' ?>
                        </strong>
                        <div class="dashboard-kpi-target-row">
                            <span data-target-label="visits">Target ≥ <?= number_format($targetKunjunganPerBulan, 0, ',', '.') ?> kunjungan/bulan</span>
                            <span class="dashboard-kpi-status <?= $kelasStatusKpi($statusKpiKunjungan) ?>"><?= h($statusKpiKunjungan) ?></span>
                        </div>
                        <div class="dashboard-kpi-meter" data-target-draggable="visits"
                             role="group"
                             aria-label="Geser garis target rata-rata kunjungan per bulan. Rata-rata aktual <?= h(number_format($rataRataPengunjungPerBulan, 0, ',', '.')) ?> kunjungan per bulan, target <?= h(number_format($targetKunjunganPerBulan, 0, ',', '.')) ?> kunjungan per bulan">
                            <span class="dashboard-kpi-meter-fill" style="width: <?= $lebarRataRataPengunjung ?>%"></span>
                            <i class="dashboard-kpi-meter-target" data-target-marker="visits" data-actual="<?= h((string) $rataRataPengunjungPerBulan) ?>" role="slider" tabindex="0" aria-label="Target rata-rata kunjungan per bulan" aria-valuemin="1" aria-valuemax="<?= h((string) max(1, $skalaKunjunganKpi)) ?>" aria-valuenow="<?= h((string) $targetKunjunganPerBulan) ?>" style="left: <?= $posisiTargetPengunjung ?>%"></i>
                        </div>
                        <p>Rata-rata seluruh aktivitas kunjungan siswa dan guru setiap bulan, termasuk kunjungan berulang.</p>
                    </article>
                    <article class="dashboard-kpi-card <?= $kelasStatusKpi($statusKpiAktifTerlambat) ?>">
                        <div class="dashboard-kpi-card-top">
                            <span class="dashboard-kpi-label">Peminjaman aktif melewati jatuh tempo</span>
                            <span class="dashboard-kpi-unit">Eksemplar</span>
                        </div>
                        <strong class="dashboard-kpi-value">
                            <?= $periodeKpiMasaDepan ? '—' : number_format($jumlahTerlambatPeriode) ?>
                        </strong>
                        <div class="dashboard-kpi-target-row">
                            <span data-target-label="overdue">Target <?= number_format($targetPeminjamanTerlambatAktif) ?> eksemplar</span>
                            <span class="dashboard-kpi-status <?= $kelasStatusKpi($statusKpiAktifTerlambat) ?>"><?= h($statusKpiAktifTerlambat) ?></span>
                        </div>
                        <div class="dashboard-kpi-no-meter">
                            <?= $periodeKpiMasaDepan
                                ? 'Belum dapat dinilai untuk periode mendatang.'
                                : number_format($jumlahTerlambatPeriode) . ' eksemplar berasal dari ' . number_format($jumlahPeminjamTerlambatPeriode) . ' peminjam.' ?>
                        </div>
                        <p>
                            <?= $periodeKpiMasaDepan
                                ? 'Belum tersedia untuk periode mendatang.'
                                : 'Buku belum dikembalikan setelah batas waktu.' ?>
                        </p>
                    </article>
                    <article class="dashboard-kpi-card <?= $kelasStatusKpi($statusKpiPeminjamanBuku) ?>">
                        <div class="dashboard-kpi-card-top">
                            <span class="dashboard-kpi-label"><?= $periode === 'tahunan' ? 'Rata-rata peminjaman buku per bulan' : 'Jumlah peminjaman buku per bulan' ?></span>
                            <span class="dashboard-kpi-unit">Eksemplar/bulan</span>
                        </div>
                        <strong class="dashboard-kpi-value">
                            <?= $adaDataPeminjamanBukuKpi ? number_format($jumlahPeminjamanBukuPerBulan, 0, ',', '.') : '—' ?>
                        </strong>
                        <div class="dashboard-kpi-target-row">
                            <span data-target-label="loans">Target ≥ <?= number_format($targetPeminjamanBukuPerBulan) ?> eksemplar/bulan</span>
                            <span class="dashboard-kpi-status <?= $kelasStatusKpi($statusKpiPeminjamanBuku) ?>"><?= h($statusKpiPeminjamanBuku) ?></span>
                        </div>
                        <div class="dashboard-kpi-meter" data-target-draggable="loans"
                             role="group"
                             aria-label="Geser garis target jumlah peminjaman buku per bulan">
                            <span class="dashboard-kpi-meter-fill" style="width: <?= $lebarPeminjamanBukuKpi ?>%"></span>
                            <i class="dashboard-kpi-meter-target" data-target-marker="loans"
                               data-actual="<?= h((string) $jumlahPeminjamanBukuPerBulan) ?>"
                               role="slider" tabindex="0"
                               aria-label="Target jumlah peminjaman buku per bulan"
                               aria-valuemin="1"
                               aria-valuemax="<?= h((string) max(1, $skalaPeminjamanBukuKpi)) ?>"
                               aria-valuenow="<?= h((string) $targetPeminjamanBukuPerBulan) ?>"
                               style="left: <?= $posisiTargetPeminjamanBukuKpi ?>%"></i>
                        </div>
                        <p>
                            <?php if (!$adaDataPeminjamanBukuKpi): ?>
                                Belum ada data peminjaman.
                            <?php elseif ($kekuranganPeminjamanBukuKpi > 0): ?>
                                Kurang <?= number_format($kekuranganPeminjamanBukuKpi, 0, ',', '.') ?> eksemplar dari target.
                            <?php elseif ($kelebihanPeminjamanBukuKpi > 0): ?>
                                Melebihi target sebanyak <?= number_format($kelebihanPeminjamanBukuKpi, 0, ',', '.') ?> eksemplar.
                            <?php else: ?>
                                Target bulanan tercapai.
                            <?php endif; ?>
                        </p>
                    </article>
                    <article class="dashboard-kpi-card">
                        <div class="dashboard-kpi-card-top">
                            <span class="dashboard-kpi-label">Kelas dengan peminjaman terbanyak</span>
                            <span class="dashboard-kpi-unit">Kelas</span>
                        </div>
                        <strong class="dashboard-kpi-value visit-class-value">
                            <?= $adaDataKelasPeminjaman ? h($kelasPeminjamanTerbanyak) : '—' ?>
                        </strong>
                        <div class="dashboard-kpi-target-row">
                            <span><?= number_format($jumlahEksemplarKelasPeminjaman) ?> eksemplar dipinjam</span>
                            <span class="dashboard-kpi-status <?= $adaDataKelasPeminjaman ? 'is-achieved' : 'is-no-data' ?>">
                                <?= $adaDataKelasPeminjaman ? 'Terbanyak' : 'Belum ada data' ?>
                            </span>
                        </div>
                        <p>
                            <?= $adaDataKelasPeminjaman
                                ? 'Peminjaman terbanyak pada periode terpilih.'
                                : 'Belum ada data peminjaman.' ?>
                        </p>
                    </article>
                </div>
            </section>
            <section class="dashboard-mini-kpis" aria-label="Ringkasan aktivitas layanan">
                <article class="dashboard-mini-kpi">
                    <span class="kpi-icon" aria-hidden="true">↗</span>
                    <div class="kpi-copy">
                        <span>Peminjaman hari ini</span>
                        <strong><?= number_format($peminjamanHariIni) ?></strong>
                        <small>Transaksi hari ini</small>
                    </div>
                </article>
                <article class="dashboard-mini-kpi">
                    <span class="kpi-icon" aria-hidden="true">↙</span>
                    <div class="kpi-copy">
                        <span>Pengembalian hari ini</span>
                        <strong><?= number_format($pengembalianHariIni) ?></strong>
                        <small>Eksemplar dikembalikan</small>
                    </div>
                </article>
                <article class="dashboard-mini-kpi">
                    <span class="kpi-icon" aria-hidden="true">▦</span>
                    <div class="kpi-copy">
                        <span>Peminjaman minggu ini</span>
                        <strong><?= number_format($peminjamanMingguIni) ?></strong>
                        <small>Senin–Minggu berjalan</small>
                    </div>
                </article>
                <article class="dashboard-mini-kpi">
                    <span class="kpi-icon" aria-hidden="true">▥</span>
                    <div class="kpi-copy">
                        <span>Peminjaman periode terpilih</span>
                        <strong><?= number_format($peminjamanPeriodeTerpilih) ?></strong>
                        <small><?= h($labelPeriode) ?></small>
                    </div>
                </article>
            </section>

            <section class="dashboard-primary-grid">
                <article class="dashboard-card dashboard-activity-card">
                    <div class="dashboard-card-heading">
                        <div>
                            <h2>Aktivitas Sirkulasi</h2>
                            <p>Perbandingan transaksi peminjaman dan eksemplar yang dikembalikan.</p>
                        </div>
                        <span class="dashboard-card-tag"><?= h($labelRincian) ?></span>
                    </div>
                    <?php if (array_sum($jumlahGrafikPeminjaman) === 0 && array_sum($jumlahGrafikPengembalian) === 0): ?>
                        <div class="dashboard-empty">
                            <span class="empty-icon" aria-hidden="true">▤</span>
                            <strong>Belum ada aktivitas sirkulasi</strong>
                            <span>Belum ada transaksi pada <?= h($labelPeriode) ?>.</span>
                        </div>
                    <?php else: ?>
                        <div class="dashboard-line-chart-wrap">
                            <svg class="dashboard-line-chart" viewBox="0 0 <?= $chartWidth ?> <?= $chartHeight ?>"
                                 role="img" aria-label="Grafik aktivitas peminjaman dan pengembalian">
                                <?php for ($g = 0; $g <= 4; $g++): ?>
                                    <?php
                                    $yGrid = $plotBottom - ($g / 4) * ($plotBottom - $plotTop);
                                    $nilaiGrid = (int) round($maksGrafik * $g / 4);
                                    ?>
                                    <line x1="<?= $plotLeft ?>" y1="<?= round($yGrid, 1) ?>"
                                          x2="<?= $plotRight ?>" y2="<?= round($yGrid, 1) ?>"
                                          class="chart-grid-line"></line>
                                    <text x="<?= $plotLeft - 12 ?>" y="<?= round($yGrid + 4, 1) ?>"
                                          text-anchor="end" class="chart-axis-label"><?= $nilaiGrid ?></text>
                                <?php endfor; ?>
                                <polyline points="<?= h(implode(' ', $pointsPinjam)) ?>"
                                          class="chart-line chart-line-loan"></polyline>
                                <polyline points="<?= h(implode(' ', $pointsKembali)) ?>"
                                          class="chart-line chart-line-return"></polyline>
                                <?php foreach ($koordinatGrafik as $titik): ?>
                                    <circle cx="<?= $titik['x'] ?>" cy="<?= $titik['y_pinjam'] ?>"
                                            r="5" class="chart-point-loan">
                                        <title><?= h($titik['label']) ?>: <?= number_format($titik['peminjaman']) ?> transaksi peminjaman</title>
                                    </circle>
                                    <circle cx="<?= $titik['x'] ?>" cy="<?= $titik['y_kembali'] ?>"
                                            r="5" class="chart-point-return">
                                        <title><?= h($titik['label']) ?>: <?= number_format($titik['pengembalian']) ?> eksemplar dikembalikan</title>
                                    </circle>
                                    <text x="<?= $titik['x'] ?>" y="270" text-anchor="middle"
                                          class="chart-period-label"><?= h($titik['label_pendek']) ?></text>
                                <?php endforeach; ?>
                            </svg>
                        </div>
                    <?php endif; ?>
                    <div class="dashboard-chart-legend">
                        <span><i class="legend-dot legend-loan"></i> Transaksi peminjaman</span>
                        <span><i class="legend-dot legend-return"></i> Eksemplar dikembalikan</span>
                    </div>
                </article>
                <article class="dashboard-card dashboard-utilization-card">
                    <div class="dashboard-card-heading">
                        <div>
                            <h2>Proporsi Eksemplar Dipinjam</h2>
                            <p>Bagian dari seluruh eksemplar aktif yang sedang dipinjam saat ini.</p>
                        </div>
                    </div>
                    <div class="dashboard-gauge"
                         style="--gauge-angle: <?= $sudutPemanfaatan ?>deg"
                         role="img"
                         aria-label="<?= h(number_format($persentasePemanfaatan, 1, ',', '.')) ?> persen eksemplar aktif sedang dipinjam">
                        <div class="dashboard-gauge-inner">
                            <strong><?= number_format($persentasePemanfaatan, 1, ',', '.') ?>%</strong>
                            <span>sedang dipinjam</span>
                        </div>
                    </div>
                    <p class="dashboard-gauge-caption">
                        <strong><?= number_format($totalDipinjamSaatIni) ?></strong> dari
                        <strong><?= number_format($totalEksemplarAktif) ?></strong>
                        eksemplar aktif sedang dipinjam.
                    </p>
                    <p class="dashboard-helper-note">Eksemplar aktif adalah buku berstatus tersedia atau dipinjam.</p>
                </article>
            </section>
            <section class="dashboard-secondary-grid">
                <article class="dashboard-card dashboard-collection-card">
                    <div class="dashboard-card-heading">
                        <div>
                            <h2>Ringkasan Koleksi</h2>
                            <p>Kondisi koleksi fisik yang tercatat di sistem.</p>
                        </div>
                        <a href="buku.php" class="dashboard-text-link">Kelola buku ↗</a>
                    </div>
                    <div class="collection-headline-grid">
                        <div class="collection-highlight">
                            <span>Total judul buku</span>
                            <strong><?= number_format($totalJudul) ?></strong>
                        </div>
                        <div class="collection-highlight">
                            <span>Total eksemplar fisik</span>
                            <strong><?= number_format($totalEksemplar) ?></strong>
                        </div>
                    </div>
                    <div class="collection-status-list">
                        <div class="collection-status-row">
                            <span><i class="status-dot status-available"></i> Tersedia</span>
                            <strong><?= number_format($totalTersedia) ?></strong>
                        </div>
                        <div class="collection-status-row">
                            <span><i class="status-dot status-borrowed"></i> Sedang dipinjam</span>
                            <strong><?= number_format($totalDipinjamSaatIni) ?></strong>
                        </div>
                        <div class="collection-status-row">
                            <span><i class="status-dot status-damaged"></i> Rusak</span>
                            <strong><?= number_format($totalRusak) ?></strong>
                        </div>
                        <div class="collection-status-row">
                            <span><i class="status-dot status-lost"></i> Hilang</span>
                            <strong><?= number_format($totalHilang) ?></strong>
                        </div>
                    </div>
                    <div class="collection-total-active">
                        <span>Total eksemplar aktif</span>
                        <strong><?= number_format($totalEksemplarAktif) ?></strong>
                        <small>Tersedia + sedang dipinjam</small>
                    </div>
                </article>
                <article class="dashboard-card dashboard-late-card">
                    <div class="dashboard-card-heading">
                        <div>
                            <h2>Pengawasan Keterlambatan</h2>
                            <p>Memantau keterlambatan yang masih aktif dan riwayat buku yang sudah dikembalikan.</p>
                        </div>
                        <span class="dashboard-card-tag <?= $jumlahTerlambat > 0 ? 'tag-warning' : 'tag-success' ?>">
                            <?= $jumlahTerlambat > 0 ? 'Perlu diperiksa' : 'Aman' ?>
                        </span>
                    </div>
                    <div class="late-summary">
                        <div class="late-count">
                            <strong><?= number_format($jumlahTerlambat) ?></strong>
                            <span>Belum kembali dan terlambat</span>
                        </div>
                        <div class="late-ring"
                             style="--gauge-angle: <?= $sudutTerlambat ?>deg"
                             role="img"
                             aria-label="<?= h(number_format($persentaseTerlambat, 1, ',', '.')) ?> persen dari eksemplar yang sedang dipinjam terlambat">
                            <div class="late-ring-inner">
                                <strong><?= number_format($persentaseTerlambat, 1, ',', '.') ?>%</strong>
                                <span>dari masih dipinjam</span>
                            </div>
                        </div>
                    </div>
                    <div class="late-detail">
                        <span>Transaksi yang perlu diperiksa sekarang</span>
                        <strong><?= number_format($transaksiTerlambat) ?></strong>
                    </div>
                    <div class="late-detail">
                        <span>Eksemplar sudah kembali terlambat</span>
                        <strong><?= number_format($jumlahRiwayatTerlambat) ?></strong>
                    </div>
                    <div class="late-detail">
                        <span>Transaksi dalam riwayat terlambat</span>
                        <strong><?= number_format($transaksiRiwayatTerlambat) ?></strong>
                    </div>
                    <p class="dashboard-helper-note">Keterlambatan aktif dihitung dari buku yang masih dipinjam. Riwayat terlambat dihitung dari tanggal kembali aktual yang melewati batas pengembalian.</p>
                    <a href="peminjaman.php" class="dashboard-action-link">Periksa data peminjaman ↗</a>
                </article>
                <article class="dashboard-card dashboard-popular-card">
                    <div class="dashboard-card-heading">
                        <div>
                            <h2>Buku Sering Dipinjam</h2>
                            <p>Lima judul dengan frekuensi peminjaman tertinggi.</p>
                        </div>
                    </div>
                    <?php if (!$bukuPopuler): ?>
                        <div class="dashboard-empty dashboard-empty-compact">
                            <strong>Belum ada data peminjaman</strong>
                            <span>Buku populer akan muncul setelah transaksi tercatat.</span>
                        </div>
                    <?php else: ?>
                        <div class="popular-book-list">
                            <?php foreach ($bukuPopuler as $index => $buku): ?>
                                <?php
                                $frekuensi = (int) $buku['frekuensi'];
                                $lebarPopuler = max(3, (int) round(($frekuensi / $maksPopuler) * 100));
                                ?>
                                <div class="popular-book-item">
                                    <div class="popular-book-title-row">
                                        <span class="popular-book-rank"><?= $index + 1 ?></span>
                                        <div class="popular-book-name">
                                            <strong><?= h($buku['judul_buku']) ?></strong>
                                            <small><?= h($buku['pengarang'] ?: 'Pengarang tidak dicantumkan') ?></small>
                                        </div>
                                        <b><?= number_format($frekuensi) ?></b>
                                    </div>
                                    <div class="popular-book-track">
                                        <span style="width: <?= $lebarPopuler ?>%"></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </article>
            </section>
            <section class="dashboard-visits-section">
                <div class="dashboard-section-heading">
                    <div>
                        <span class="dashboard-eyebrow">AKTIVITAS PENGUNJUNG</span>
                        <h2>Statistik Kunjungan Perpustakaan</h2>
                        <p>Ringkasan kunjungan siswa dan guru pada <?= h($labelPeriode) ?>.</p>
                    </div>
                    <a href="kunjungan.php" class="dashboard-text-link">Kelola kunjungan ↗</a>
                </div>
                <div class="dashboard-visit-kpis">
                    <article class="dashboard-mini-kpi visit-kpi">
                        <div class="kpi-copy">
                            <span>Kunjungan hari ini</span>
                            <strong><?= number_format($kunjunganHariIni) ?></strong>
                            <small>Total catatan kunjungan hari ini</small>
                        </div>
                    </article>
                    <article class="dashboard-mini-kpi visit-kpi">
                        <div class="kpi-copy">
                            <span>Kunjungan periode terpilih</span>
                            <strong><?= number_format($kunjunganPeriodeTerpilih) ?></strong>
                            <small><?= h($labelPeriode) ?></small>
                        </div>
                    </article>
                    <article class="dashboard-mini-kpi visit-kpi">
                        <div class="kpi-copy">
                            <span>Kelas siswa dengan kunjungan terbanyak</span>
                            <strong class="visit-class-value"><?= h($kelasTeraktif) ?></strong>
                            <small>
                                <?php if ($jumlahKunjunganKelasTeraktif > 0): ?>
                                    <?= number_format($jumlahKunjunganKelasTeraktif) ?> kunjungan
                                <?php else: ?>
                                    Belum ada kunjungan
                                <?php endif; ?>
                            </small>
                        </div>
                    </article>
                </div>
                <article class="dashboard-card dashboard-visits-chart-card">
                    <div class="dashboard-card-heading">
                        <div>
                            <h3>Grafik Kunjungan Perpustakaan</h3>
                            <p>Jumlah kunjungan berdasarkan periode <?= strtolower($labelRincian) ?>.</p>
                        </div>
                        <span class="dashboard-card-tag"><?= h($labelRincian) ?></span>
                    </div>
                    <?php if (array_sum($jumlahGrafikKunjungan) === 0): ?>
                        <div class="dashboard-empty dashboard-empty-compact">
                            <strong>Belum ada data kunjungan</strong>
                            <span>Belum ada kunjungan pada <?= h($labelPeriode) ?>.</span>
                        </div>
                    <?php else: ?>
                        <div class="visit-chart-scroll">
                            <div class="visit-chart-bars">
                                <?php foreach ($dataKunjungan as $item): ?>
                                    <?php
                                    $jumlahKunjungan = (int) $item['jumlah'];
                                    $tinggiKunjungan = $jumlahKunjungan > 0
                                        ? max(3, (int) round(($jumlahKunjungan / $maksGrafikKunjungan) * 100))
                                        : 1;
                                    ?>
                                    <div class="visit-chart-column"
                                         title="<?= h($item['label']) ?>: <?= number_format($jumlahKunjungan) ?> kunjungan">
                                        <b class="visit-chart-count"><?= number_format($jumlahKunjungan) ?></b>
                                        <div class="visit-chart-bar-area">
                                            <span class="visit-chart-bar" style="height: <?= $tinggiKunjungan ?>%"></span>
                                        </div>
                                        <small><?= h($item['label_pendek']) ?></small>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </article>
            </section>

            <!-- =========================================
                 CATATAN PETUGAS
            ========================================== -->
            <section class="dashboard-note-section" aria-labelledby="dashboard-note-title">
                <article class="dashboard-card dashboard-note-card">
                    <div class="dashboard-note-heading">
                        <div class="dashboard-note-heading-main">
                            <span class="dashboard-note-icon" aria-hidden="true">✎</span>
                            <div>
                                <h2 id="dashboard-note-title">Catatan Petugas</h2>
                                <p>Informasi dan pengingat operasional perpustakaan.</p>
                            </div>
                        </div>
                        <span class="dashboard-card-tag">Catatan bersama</span>
                    </div>

                    <?php if ($catatanDashboardFlash !== ''): ?>
                        <div class="dashboard-note-alert <?= strpos($catatanDashboardFlash, 'gagal') !== false || strpos($catatanDashboardFlash, 'tidak valid') !== false ? 'is-error' : 'is-success' ?>" role="status">
                            <?= h($catatanDashboardFlash) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($catatanDashboardError !== ''): ?>
                        <div class="dashboard-note-alert is-error" role="alert">
                            <?= h($catatanDashboardError) ?>
                        </div>
                    <?php endif; ?>

                    <form
                        method="post"
                        action="dashboard.php<?= !empty($_GET) ? '?' . h(http_build_query($_GET)) : '' ?>"
                        class="dashboard-note-form"
                    >
                        <input type="hidden" name="aksi" value="simpan_catatan_dashboard">
                        <input type="hidden" name="csrf_catatan_dashboard" value="<?= h($_SESSION['csrf_catatan_dashboard']) ?>">

                        <label class="dashboard-note-label" for="isi_catatan_dashboard">
                            Isi catatan
                        </label>
                        <textarea
                            id="isi_catatan_dashboard"
                            name="isi_catatan"
                            class="dashboard-note-textarea"
                            rows="4"
                            maxlength="5000"
                            placeholder="Tuliskan catatan, pengumuman, atau pengingat untuk petugas perpustakaan..."
                            <?= !$catatanDashboardStorageReady ? 'disabled' : '' ?>
                        ><?= h($catatanDashboard['isi_catatan'] ?? '') ?></textarea>

                        <div class="dashboard-note-footer">
                            <div class="dashboard-note-meta">
                                <?php if (!empty($catatanDashboard['diperbarui_oleh']) && !empty($catatanDashboard['diperbarui_pada'])): ?>
                                    Terakhir diperbarui oleh <strong><?= h($catatanDashboard['diperbarui_oleh']) ?></strong>
                                    pada <?= h(date('d/m/Y H:i', strtotime((string) $catatanDashboard['diperbarui_pada']))) ?>
                                <?php else: ?>
                                    Belum ada catatan yang disimpan.
                                <?php endif; ?>
                                <span>Maksimal 5.000 karakter.</span>
                            </div>

                            <button
                                type="submit"
                                class="dashboard-note-save"
                                <?= !$catatanDashboardStorageReady ? 'disabled' : '' ?>
                            >
                                <span aria-hidden="true">✓</span>
                                Simpan Catatan
                            </button>
                        </div>
                    </form>
                </article>
            </section>
<script>
(function () {
    const periodeSelect = document.getElementById('periode');
    const fieldGroups = document.querySelectorAll('[data-period-field]');
    if (!periodeSelect || !fieldGroups.length) return;
    function aturFieldPeriode() {
        const pilihan = periodeSelect.value;
        fieldGroups.forEach(function (field) {
            const aktif = field.getAttribute('data-period-field') === pilihan;
            field.hidden = !aktif;
            field.querySelectorAll('input, select').forEach(function (control) {
                control.disabled = !aktif;
            });
        });
    }
    periodeSelect.addEventListener('change', aturFieldPeriode);
    aturFieldPeriode();
})();
(function () {
    // Perbarui daftar minggu saat bulan pada filter mingguan diganti.
    const monthInput = document.getElementById('bulan_minggu');
    const weekSelect = document.getElementById('minggu_bulan');
    if (!monthInput || !weekSelect) return;

    const namaBulanPendek = [
        'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun',
        'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'
    ];

    function perbaruiPilihanMinggu() {
        const cocok = /^(\d{4})-(\d{2})$/.exec(monthInput.value);
        if (!cocok) return;

        const tahun = Number(cocok[1]);
        const bulan = Number(cocok[2]);
        const jumlahHari = new Date(tahun, bulan, 0).getDate();
        const pilihanSebelumnya = Number(weekSelect.value) || 1;
        let hariMulai = 1;
        let nomorMinggu = 1;

        weekSelect.innerHTML = '';
        while (hariMulai <= jumlahHari) {
            const hariDalamPekan = new Date(tahun, bulan - 1, hariMulai).getDay();
            const hariSampaiSabtu = 6 - hariDalamPekan;
            const hariAkhir = Math.min(jumlahHari, hariMulai + hariSampaiSabtu);
            const rentang = hariMulai === hariAkhir
                ? String(hariMulai)
                : hariMulai + '–' + hariAkhir;
            const label = 'Minggu ' + nomorMinggu + ' (' +
                rentang + ' ' + namaBulanPendek[bulan - 1] + ')';

            weekSelect.add(new Option(label, String(nomorMinggu)));
            hariMulai = hariAkhir + 1;
            nomorMinggu++;
        }

        const mingguTerakhir = nomorMinggu - 1;
        weekSelect.value = String(Math.min(pilihanSebelumnya, mingguTerakhir));
    }

    monthInput.addEventListener('change', perbaruiPilihanMinggu);
})();
(function () {
    const settingsForm = document.querySelector('.dashboard-kpi-settings-form');
    if (!settingsForm) return;
    const formatNumber = function (value, decimals) {
        return Number(value).toLocaleString('id-ID', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        });
    };
    const formatValue = function (key, value) {
        if (key === 'return') {
            return formatNumber(value, 1) + '%';
        }
        if (key === 'visits') {
            return formatNumber(value, 0) + ' kunjungan/bulan';
        }
        if (key === 'loans') {
            return formatNumber(value, 0) + ' eksemplar/bulan';
        }
        return formatNumber(value, 0) + ' eksemplar';
    };
    const setRangeProgress = function (range) {
        const min = Number(range.min || 0);
        const max = Number(range.max || 100);
        const value = Number(range.value || 0);
        const percentage = max > min ? ((value - min) / (max - min)) * 100 : 0;
        range.style.setProperty('--range-progress', Math.max(0, Math.min(100, percentage)) + '%');
    };
    const updateTargetPreview = function (key, value) {
        document.querySelectorAll('[data-target-label="' + key + '"]').forEach(function (label) {
            if (key === 'return') label.textContent = 'Target ≥ ' + formatNumber(value, 1) + '%';
            if (key === 'visits') label.textContent = 'Target ≥ ' + formatNumber(value, 0) + ' kunjungan/bulan';
            if (key === 'loans') label.textContent = 'Target ≥ ' + formatNumber(value, 0) + ' eksemplar/bulan';
            if (key === 'overdue') label.textContent = 'Target ' + formatNumber(value, 0) + ' eksemplar';
        });
        document.querySelectorAll('[data-target-marker="' + key + '"]').forEach(function (marker) {
            let position = Number(value);
            if (key === 'visits' || key === 'loans') {
                const actual = Number(marker.getAttribute('data-actual') || 0);
                const scale = Math.max(1, actual, Number(value)) * 1.25;
                position = (Number(value) / scale) * 100;
            }
            marker.style.left = Math.max(0, Math.min(100, position)) + '%';
            marker.setAttribute('aria-valuenow', String(value));
        });
    };
    settingsForm.querySelectorAll('[data-kpi-slider-control]').forEach(function (field) {
        const key = field.getAttribute('data-kpi-key');
        const range = field.querySelector('input[type="range"]');
        const number = field.querySelector('input[type="number"]');
        const output = field.querySelector('output');
        if (!range || !number || !output) return;
        const updateFromRange = function () {
            number.value = range.value;
            output.textContent = formatValue(key, range.value);
            setRangeProgress(range);
            updateTargetPreview(key, range.value);
        };
        const updateFromNumber = function () {
            if (number.value === '') {
                output.textContent = 'Masukkan target';
                return;
            }
            const min = Number(number.min || 0);
            const max = Number(number.max || range.max || 100);
            let value = Number(number.value);
            if (!Number.isFinite(value)) return;
            value = Math.max(min, Math.min(max, value));
            const rangeMax = Number(range.max || max);
            range.value = Math.max(Number(range.min || 0), Math.min(rangeMax, value));
            output.textContent = formatValue(key, value);
            setRangeProgress(range);
            updateTargetPreview(key, value);
        };
        range.addEventListener('input', updateFromRange);
        number.addEventListener('input', updateFromNumber);
        setRangeProgress(range);
        if (!range.disabled && number.value !== '') {
            output.textContent = formatValue(key, number.value);
        }
    });
    // Garis target pada meter KPI juga dapat digeser langsung dengan mouse atau sentuhan.
    // Perubahan ini menyinkronkan slider dan kotak angka pada panel pengaturan.
    document.querySelectorAll('[data-target-draggable]').forEach(function (meter) {
        const key = meter.getAttribute('data-target-draggable');
        const marker = meter.querySelector('[data-target-marker="' + key + '"]');
        const field = settingsForm.querySelector('[data-kpi-key="' + key + '"]');
        if (!marker || !field) return;
        const range = field.querySelector('input[type="range"]');
        const number = field.querySelector('input[type="number"]');
        if (!range || !number) return;
        let dragging = false;
        let dragScale = 1;
        const setValueFromPointer = function (event) {
            const rect = meter.getBoundingClientRect();
            if (!rect.width) return;
            const ratio = Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width));
            let value = ratio * 100;
            if (key === 'visits' || key === 'loans') {
                value = ratio * dragScale;
            }
            const min = Number(range.min || 0);
            const max = Number(number.max || range.max || 100);
            value = Math.max(min, Math.min(max, value));
            if (key === 'visits' || key === 'loans' || key === 'overdue') {
                value = Math.round(value);
            }
            if (value > Number(range.max)) {
                range.max = String(Math.min(max, Math.ceil(value * 100) / 100));
            }
            range.value = String(value);
            range.dispatchEvent(new Event('input', { bubbles: true }));
        };
        meter.addEventListener('pointerdown', function (event) {
            if (event.button !== undefined && event.button !== 0) return;
            dragging = true;
            if (key === 'visits' || key === 'loans') {
                const actual = Number(marker.getAttribute('data-actual') || 0);
                const currentTarget = Number(number.value || range.value || 0);
                dragScale = Math.max(1, actual, currentTarget) * 1.25;
                range.max = String(Math.min(Number(number.max || 1000000), Math.max(Number(range.max), dragScale)));
            }
            if (typeof meter.setPointerCapture === 'function') {
                meter.setPointerCapture(event.pointerId);
            }
            setValueFromPointer(event);
            event.preventDefault();
        });
        meter.addEventListener('pointermove', function (event) {
            if (!dragging) return;
            setValueFromPointer(event);
            event.preventDefault();
        });
        const stopDragging = function () {
            dragging = false;
        };
        meter.addEventListener('pointerup', stopDragging);
        meter.addEventListener('pointercancel', stopDragging);
        meter.addEventListener('lostpointercapture', stopDragging);
        marker.addEventListener('keydown', function (event) {
            if (!['ArrowLeft', 'ArrowDown', 'ArrowRight', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            let value = Number(range.value || 0);
            const step = Number(range.step || 1);
            if (event.key === 'ArrowLeft' || event.key === 'ArrowDown') value -= step;
            if (event.key === 'ArrowRight' || event.key === 'ArrowUp') value += step;
            if (event.key === 'Home') value = Number(range.min || 0);
            if (event.key === 'End') value = Number(range.max || 100);
            value = Math.max(Number(range.min || 0), Math.min(Number(number.max || range.max || 100), value));
            range.value = String(value);
            range.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });
    // Perubahan target hanya menjadi pratinjau sampai tombol Simpan Perubahan ditekan.
    // Tombol Batalkan mengembalikan semua nilai ke kondisi yang terakhir tersimpan.
    const saveButton = document.getElementById('dashboard-kpi-save-button');
    const storageReady = !!saveButton && saveButton.dataset.storageReady === '1';
    const cancelButton = document.getElementById('dashboard-kpi-cancel-changes');
    const saveState = document.getElementById('dashboard-kpi-save-state');
    const resetTargetForm = document.getElementById('dashboard-kpi-reset-form');
    if (resetTargetForm) {
        resetTargetForm.addEventListener('submit', function (event) {
            const confirmed = window.confirm('Kembalikan seluruh target KPI ke nilai awal yang tersimpan? Perhitungan aktual dan data transaksi tidak akan diubah.');
            if (!confirmed) event.preventDefault();
        });
    }
    const readFormState = function () {
        return JSON.stringify(Array.from(settingsForm.querySelectorAll('input[type="range"], input[type="number"], input[type="checkbox"]')).map(function (input) {
            return { id: input.id, value: input.value, checked: input.type === 'checkbox' ? input.checked : null };
        }));
    };
    let savedFormState = readFormState();
    const refreshSaveState = function () {
        const hasChanges = readFormState() !== savedFormState;
        if (saveButton) saveButton.disabled = !storageReady || !hasChanges;
        if (cancelButton) cancelButton.disabled = !hasChanges;
        if (saveState) {
            saveState.textContent = hasChanges
                ? 'Ada perubahan target yang belum disimpan. Perubahan belum berlaku pada dashboard.'
                : 'Belum ada perubahan. Geser target, lalu tekan Simpan Perubahan.';
            saveState.classList.toggle('has-unsaved-changes', hasChanges);
        }
        return hasChanges;
    };
    settingsForm.addEventListener('input', refreshSaveState);
    settingsForm.addEventListener('change', refreshSaveState);
    if (cancelButton) {
        cancelButton.addEventListener('click', function () {
            if (!refreshSaveState()) return;
            const confirmed = window.confirm('Batalkan semua perubahan target dan kembalikan ke nilai yang terakhir tersimpan?');
            if (!confirmed) return;
            settingsForm.reset();
            settingsForm.querySelectorAll('input[type="range"], input[type="number"]').forEach(function (input) {
                input.dispatchEvent(new Event('input', { bubbles: true }));
            });
            savedFormState = readFormState();
            refreshSaveState();
        });
    }
    settingsForm.addEventListener('submit', function (event) {
        if (!refreshSaveState()) {
            event.preventDefault();
            return;
        }
        const confirmed = window.confirm('Simpan perubahan target KPI? Target baru akan langsung digunakan pada dashboard setelah disimpan.');
        if (!confirmed) {
            event.preventDefault();
            return;
        }
        if (saveButton) {
            saveButton.disabled = true;
            saveButton.textContent = 'Menyimpan...';
        }
    });
    window.addEventListener('beforeunload', function (event) {
        if (!refreshSaveState()) return;
        event.preventDefault();
        event.returnValue = '';
    });
    refreshSaveState();
})();
</script>
<?php require_once __DIR__ . '/layouts/admin_footer.php'; ?>
