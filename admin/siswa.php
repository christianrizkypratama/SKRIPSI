<?php

if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}



if (empty($_SESSION['admin_id'])) {

    header('Location: login.php');

    exit;

}



require_once __DIR__ . '/../config/koneksi.php';



function h($value): string

{

    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');

}



function sqlIdentifier(string $name): string

{

    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {

        throw new RuntimeException('Nama kolom database tidak valid.');

    }



    return '`' . $name . '`';

}



function labelKolom(string $name): string

{

    $labels = [

        'id_siswa' => 'ID Siswa',

        'nisn' => 'NISN',

        'nis' => 'NIS',

        'nama' => 'Nama Siswa',

        'nama_siswa' => 'Nama Siswa',

        'nama_lengkap' => 'Nama Lengkap',

        'tingkat' => 'Tingkat',
        'kelas' => 'Kelas',

        'jenis_kelamin' => 'Jenis Kelamin',

        'jk' => 'Jenis Kelamin',

        'alamat' => 'Alamat',

        'no_hp' => 'Nomor HP',

        'no_telepon' => 'Nomor Telepon',

        'telepon' => 'Nomor Telepon',

        'email' => 'Email',

        'tanggal_lahir' => 'Tanggal Lahir',

        'tempat_lahir' => 'Tempat Lahir',

    ];



    $key = strtolower($name);

    return $labels[$key] ?? ucwords(str_replace('_', ' ', $name));

}



function isTechnicalColumn(array $column): bool

{

    $name = strtolower((string) ($column['Field'] ?? ''));

    $extra = strtolower((string) ($column['Extra'] ?? ''));



    return in_array($name, ['id_siswa', 'created_at', 'updated_at', 'created_on', 'updated_on'], true)

        || str_contains($extra, 'auto_increment')

        || str_contains($extra, 'generated');

}



function enumValues(string $type): array

{

    if (stripos($type, 'enum(') !== 0) {

        return [];

    }



    $inside = substr($type, 5, -1);

    $values = str_getcsv($inside, ',', "'", '\\\\');



    return array_map(

        static fn($value) => str_replace("\\\\'", "'", (string) $value),

        $values

    );

}



function redirectSiswa(): void

{

    header('Location: siswa.php');

    exit;

}



if (empty($_SESSION['csrf_siswa'])) {

    $_SESSION['csrf_siswa'] = bin2hex(random_bytes(32));

}



$error = '';

$flash = (string) ($_SESSION['flash_siswa'] ?? '');

unset($_SESSION['flash_siswa']);



$dbError = '';

$columns = [];

$columnByName = [];

$idColumn = 'id_siswa';

$nameColumn = null;

$editableColumns = [];

$listColumns = [];

$formValues = [];
$formIdSiswa = 0;

$siswaList = [];

$ringkasan = ['total_siswa' => 0, 'total_kelas' => 0, 'siswa_beridentitas' => 0];

$q = trim((string) ($_GET['q'] ?? ''));

// Mode tambah harus terpisah dari mode edit (?edit=ID).
$modeTambahSiswa = (string) ($_GET['aksi'] ?? '') === 'tambah';

$halaman = max(1, (int) ($_GET['page'] ?? 1));

$perHalaman = 10;

$totalData = 0;

$totalHalaman = 1;

$dataEdit = null;

$sedangEdit = false;



try {

    if (!isset($pdo) || !($pdo instanceof PDO)) {

        throw new RuntimeException('Koneksi PDO tidak ditemukan. Periksa config/koneksi.php.');

    }



    $columns = $pdo->query('SHOW COLUMNS FROM `siswa`')->fetchAll(PDO::FETCH_ASSOC);



    if (!$columns) {

        throw new RuntimeException('Tabel siswa belum tersedia atau tidak memiliki kolom.');

    }



    foreach ($columns as $column) {

        $columnByName[strtolower((string) $column['Field'])] = $column;

    }



    if (!isset($columnByName['id_siswa'])) {

        foreach ($columns as $column) {

            if (($column['Key'] ?? '') === 'PRI') {

                $idColumn = (string) $column['Field'];

                break;

            }

        }

    }



    if (!isset($columnByName[strtolower($idColumn)])) {

        throw new RuntimeException('Kolom ID utama pada tabel siswa tidak ditemukan.');

    }



    foreach (['nama', 'nama_siswa', 'nama_lengkap'] as $candidate) {

        if (isset($columnByName[$candidate])) {

            $nameColumn = (string) $columnByName[$candidate]['Field'];

            break;

        }

    }



    if ($nameColumn === null) {

        throw new RuntimeException('Kolom nama siswa tidak ditemukan. Kolom yang didukung: nama, nama_siswa, atau nama_lengkap.');

    }



    foreach ($columns as $column) {

        if (!isTechnicalColumn($column)) {

            $editableColumns[] = $column;

        }

    }



    $preferred = [

        'nisn', 'nis', 'nama', 'nama_siswa', 'nama_lengkap',

        'tingkat', 'kelas', 'jenis_kelamin', 'jk', 'no_hp', 'no_telepon',

        'telepon', 'email', 'alamat', 'tanggal_lahir', 'tempat_lahir'

    ];



    foreach ($preferred as $candidate) {

        if (isset($columnByName[$candidate])) {

            $actualName = (string) $columnByName[$candidate]['Field'];

            if (!in_array($actualName, $listColumns, true)) {

                $listColumns[] = $actualName;

            }

        }

    }



    if (!$listColumns) {

        foreach ($editableColumns as $column) {

            $listColumns[] = (string) $column['Field'];

        }

    }



    // Tambah, edit, dan hapus menggunakan POST + token CSRF.

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $token = $_POST['csrf_token'] ?? '';



        if (

            !is_string($token)

            || empty($_SESSION['csrf_siswa'])

            || !hash_equals($_SESSION['csrf_siswa'], $token)

        ) {

            $error = 'Sesi keamanan tidak valid. Muat ulang halaman, lalu coba kembali.';

        } else {

            $aksi = (string) ($_POST['aksi'] ?? '');



            try {

                if ($aksi === 'simpan') {

                    $idRaw = trim((string) ($_POST['id_siswa'] ?? ''));

                    $idSiswa = ($idRaw !== '' && ctype_digit($idRaw)) ? (int) $idRaw : 0;
                    $formIdSiswa = $idSiswa;
                    $sedangEdit = $idSiswa > 0;

                    $values = [];
                    $formValues = [];

                    // Simpan seluruh isian terlebih dahulu agar tidak hilang
                    // jika validasi berhenti pada salah satu kolom.
                    foreach ($editableColumns as $columnForm) {
                        $fieldForm = (string) $columnForm['Field'];
                        $formValues[$fieldForm] = trim((string) ($_POST['data'][$fieldForm] ?? ''));
                    }



                    foreach ($editableColumns as $column) {

                        $field = (string) $column['Field'];

                        $key = strtolower($field);

                        $value = trim((string) ($_POST['data'][$field] ?? ''));

                        $formValues[$field] = $value;



                        $isRequired = ($column['Null'] ?? 'YES') === 'NO'

                            && ($column['Default'] ?? null) === null

                            && !str_contains(strtolower((string) ($column['Extra'] ?? '')), 'auto_increment');



                        if ($isRequired && $value === '') {

                            throw new InvalidArgumentException(labelKolom($field) . ' wajib diisi.');

                        }



                        if ($value === '') {

                            // Jika kolom memiliki nilai default, biarkan database

                            // memakai default saat insert atau pertahankan saat update.

                            if (($column['Default'] ?? null) !== null) {

                                continue;

                            }



                            $values[$field] = (($column['Null'] ?? 'YES') === 'YES') ? null : $value;

                            continue;

                        }



                        $type = strtolower((string) ($column['Type'] ?? ''));



                        if (

                            preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double)/', $type)

                            && !is_numeric($value)

                        ) {

                            throw new InvalidArgumentException(labelKolom($field) . ' harus berupa angka.');

                        }



                        if ($key === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {

                            throw new InvalidArgumentException('Format email tidak valid.');

                        }



                        $values[$field] = $value;

                    }



                    if (trim((string) ($values[$nameColumn] ?? '')) === '') {

                        throw new InvalidArgumentException('Nama siswa wajib diisi.');

                    }



                    if ($idSiswa > 0) {

                        $cek = $pdo->prepare(

                            'SELECT ' . sqlIdentifier($idColumn) . ' FROM `siswa` WHERE '

                            . sqlIdentifier($idColumn) . ' = ?'

                        );

                        $cek->execute([$idSiswa]);



                        if (!$cek->fetchColumn()) {

                            throw new InvalidArgumentException('Data siswa yang akan diedit tidak ditemukan.');

                        }



                        $set = [];

                        $params = [];



                        foreach ($values as $field => $value) {

                            $set[] = sqlIdentifier($field) . ' = ?';

                            $params[] = $value;

                        }



                        if (!$set) {

                            throw new InvalidArgumentException('Tidak ada kolom yang dapat diperbarui.');

                        }



                        $params[] = $idSiswa;

                        $sql = 'UPDATE `siswa` SET ' . implode(', ', $set)

                            . ' WHERE ' . sqlIdentifier($idColumn) . ' = ?';

                        $stmt = $pdo->prepare($sql);

                        $stmt->execute($params);



                        $_SESSION['flash_siswa'] = 'Data siswa berhasil diperbarui.';

                    } else {

                        $fieldNames = array_keys($values);

                        $placeholders = array_fill(0, count($fieldNames), '?');



                        $sql = 'INSERT INTO `siswa` ('

                            . implode(', ', array_map('sqlIdentifier', $fieldNames))

                            . ') VALUES (' . implode(', ', $placeholders) . ')';



                        $stmt = $pdo->prepare($sql);

                        $stmt->execute(array_values($values));



                        $_SESSION['flash_siswa'] = 'Data siswa berhasil ditambahkan.';

                    }



                    redirectSiswa();

                }



                if ($aksi === 'hapus') {

                    $idRaw = (string) ($_POST['id_siswa'] ?? '');



                    if ($idRaw === '' || !ctype_digit($idRaw) || (int) $idRaw < 1) {

                        throw new InvalidArgumentException('ID siswa tidak valid.');

                    }



                    $stmt = $pdo->prepare(

                        'DELETE FROM `siswa` WHERE ' . sqlIdentifier($idColumn) . ' = ?'

                    );

                    $stmt->execute([(int) $idRaw]);



                    $_SESSION['flash_siswa'] = 'Data siswa berhasil dihapus.';

                    redirectSiswa();

                }



                throw new InvalidArgumentException('Aksi tidak dikenali.');

            } catch (InvalidArgumentException $e) {

                $error = $e->getMessage();

            } catch (PDOException $e) {

                if ($e->getCode() === '23000') {

                    $error = 'Data tidak dapat disimpan atau dihapus karena ada nilai duplikat atau siswa masih terkait dengan transaksi perpustakaan. Periksa NISN/NIS dan riwayat peminjaman atau kunjungan.';

                } else {

                    error_log('Kesalahan CRUD siswa: ' . $e->getMessage());

                    $error = 'Data siswa gagal diproses. Periksa struktur database dan coba kembali.';

                }

            }

        }

    }



    $idEdit = $modeTambahSiswa ? false : filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);



    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $idEdit && $idEdit > 0) {

        $stmtEdit = $pdo->prepare(

            'SELECT * FROM `siswa` WHERE ' . sqlIdentifier($idColumn) . ' = ?'

        );

        $stmtEdit->execute([$idEdit]);

        $dataEdit = $stmtEdit->fetch(PDO::FETCH_ASSOC);



        if (!$dataEdit) {

            $_SESSION['flash_siswa'] = 'Data siswa yang dipilih tidak ditemukan.';

            redirectSiswa();

        }



        $formIdSiswa = (int) ($dataEdit[$idColumn] ?? 0);

        foreach ($editableColumns as $column) {

            $field = (string) $column['Field'];

            $formValues[$field] = (string) ($dataEdit[$field] ?? '');

        }



        $sedangEdit = true;

    }



    // Ringkasan data.

    $ringkasan['total_siswa'] = (int) $pdo->query('SELECT COUNT(*) FROM `siswa`')->fetchColumn();



    if (isset($columnByName['kelas'])) {

        $kelasCol = sqlIdentifier((string) $columnByName['kelas']['Field']);

        $ringkasan['total_kelas'] = (int) $pdo->query(

            'SELECT COUNT(DISTINCT ' . $kelasCol . ') FROM `siswa` WHERE '

            . $kelasCol . ' IS NOT NULL AND TRIM(' . $kelasCol . ') <> ""'

        )->fetchColumn();

    }



    $nisnCol = $columnByName['nisn']['Field'] ?? ($columnByName['nis']['Field'] ?? null);

    if ($nisnCol !== null) {

        $identitasCol = sqlIdentifier((string) $nisnCol);

        $ringkasan['siswa_beridentitas'] = (int) $pdo->query(

            'SELECT COUNT(*) FROM `siswa` WHERE ' . $identitasCol

            . ' IS NOT NULL AND TRIM(' . $identitasCol . ') <> ""'

        )->fetchColumn();

    }



    // Pencarian di kolom yang dapat dibaca sebagai teks.

    $where = '';

    $params = [];



    if ($q !== '') {

        $searchable = [];

        foreach ($columns as $column) {

            $field = (string) $column['Field'];

            $type = strtolower((string) ($column['Type'] ?? ''));



            if (

                preg_match('/char|text|enum|date|year/', $type)

                || strtolower($field) === strtolower($idColumn)

            ) {

                if (strtolower($field) === strtolower($idColumn)) {

                    $searchable[] = 'CAST(' . sqlIdentifier($field) . ' AS CHAR) LIKE ?';

                } else {

                    $searchable[] = sqlIdentifier($field) . ' LIKE ?';

                }

                $params[] = '%' . $q . '%';

            }

        }



        if ($searchable) {

            $where = ' WHERE (' . implode(' OR ', $searchable) . ')';

        }

    }



    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM `siswa`' . $where);

    $countStmt->execute($params);

    $totalData = (int) $countStmt->fetchColumn();

    $totalHalaman = max(1, (int) ceil($totalData / $perHalaman));

    $halaman = min($halaman, $totalHalaman);

    $offset = ($halaman - 1) * $perHalaman;



    $orderColumn = sqlIdentifier($idColumn);

    $sqlList = 'SELECT * FROM `siswa`' . $where

        . ' ORDER BY ' . $orderColumn . ' DESC LIMIT ? OFFSET ?';



    $listStmt = $pdo->prepare($sqlList);

    foreach ($params as $i => $param) {

        $listStmt->bindValue($i + 1, $param, PDO::PARAM_STR);

    }

    $listStmt->bindValue(count($params) + 1, $perHalaman, PDO::PARAM_INT);

    $listStmt->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);

    $listStmt->execute();

    $siswaList = $listStmt->fetchAll(PDO::FETCH_ASSOC);



} catch (Throwable $e) {

    error_log('Kesalahan halaman data siswa: ' . $e->getMessage());

    $dbError = $e instanceof RuntimeException

        ? $e->getMessage()

        : 'Halaman Data Siswa tidak dapat mengambil data. Pastikan tabel siswa dan koneksi database tersedia.';

}



$displayColumns = [];

foreach ($listColumns as $field) {

    if (isset($columnByName[strtolower($field)])) {

        $displayColumns[] = $field;

    }

}

if (!$displayColumns && $columns) {

    foreach ($editableColumns as $column) {

        $displayColumns[] = (string) $column['Field'];

    }

}

?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Data Siswa | Perpustakaan SMPN 1 Trangkil</title>
    <!-- Layout bersama: disamakan dengan halaman Data Buku dan Rak Buku -->
    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">

    <!-- CSS khusus halaman Data Siswa -->
    <link rel="stylesheet" href="../assets/css/siswa.css?v=20261201-3">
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
                    <h1>Data Siswa</h1>
                    <p>Pengelolaan data anggota perpustakaan SMPN 1 Trangkil</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">
                Kembali ke Dashboard
            </a>
        </header>

        <main class="container admin-content students-page">

            <section class="students-heading">
                <div>
                    <h1>Data Siswa</h1>
                    <p>
                        Kelola identitas siswa untuk mendukung administrasi perpustakaan
                        dan pencatatan transaksi peminjaman.
                    </p>
                </div>

                <?php if ($dbError === ''): ?>
                    <a
                        class="students-btn students-btn-primary students-add-button"
                        id="openAddStudentModal"
                        href="siswa.php?aksi=tambah<?= $q !== '' ? '&amp;q=' . rawurlencode($q) : '' ?>&amp;page=<?= (int) $halaman ?>"
                    >
                        <span aria-hidden="true">＋</span> Tambah Siswa
                    </a>
                <?php endif; ?>
            </section>

            <?php if ($flash !== ''): ?>
                <div class="students-alert students-alert-success" role="status" aria-live="polite">
                    <?= h($flash) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="students-alert students-alert-danger" role="alert" aria-live="assertive">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($dbError !== ''): ?>
                <div class="students-alert students-alert-danger" role="alert">
                    <strong>Data siswa belum dapat ditampilkan.</strong>
                    <p><?= h($dbError) ?></p>
                </div>
            <?php else: ?>

                <section class="students-summary" aria-label="Ringkasan data siswa">
                    <article class="students-summary-card">
                        <div class="students-summary-label">Total Siswa</div>
                        <div class="students-summary-value"><?= number_format((int) $ringkasan['total_siswa'], 0, ',', '.') ?></div>
                        <div class="students-summary-note">Jumlah siswa yang tercatat dalam database</div>
                    </article>

                    <article class="students-summary-card">
                        <div class="students-summary-label">Jumlah Kelas</div>
                        <div class="students-summary-value"><?= number_format((int) $ringkasan['total_kelas'], 0, ',', '.') ?></div>
                        <div class="students-summary-note">
                            <?= isset($columnByName['kelas'])
                                ? 'Jumlah kelas berbeda yang tercatat'
                                : 'Kolom kelas belum tersedia pada tabel siswa' ?>
                        </div>
                    </article>
                </section>

                <section class="students-panel students-list-panel">
                    <div class="students-toolbar">
                        <div class="students-toolbar-title">
                            <h2>Daftar Siswa</h2>
                            <p class="students-description">
                                Menampilkan
                                <?= $totalData ? min($perHalaman, $totalData - $offset) : 0 ?>
                                dari <?= number_format($totalData, 0, ',', '.') ?> data siswa
                                <?= $q !== '' ? 'untuk pencarian "' . h($q) . '"' : '' ?>.
                            </p>
                        </div>

                        <form method="get" action="siswa.php" class="students-search" role="search">
                            <input
                                type="search"
                                name="q"
                                value="<?= h($q) ?>"
                                placeholder="Cari nama, NISN, atau kelas..."
                                aria-label="Cari data siswa"
                            >
                            <button type="submit" class="students-btn students-btn-primary">Cari</button>
                            <?php if ($q !== ''): ?>
                                <a href="siswa.php" class="students-btn students-btn-secondary">Reset</a>
                            <?php endif; ?>
                        </form>
                    </div>

                    <div class="students-table-wrap">
                        <table class="students-table">
                            <thead>
                                <tr>
                                    <th class="students-number-col">No.</th>
                                    <th>ID</th>
                                    <?php foreach ($displayColumns as $field): ?>
                                        <th><?= h(labelKolom($field)) ?></th>
                                    <?php endforeach; ?>
                                    <th class="students-action-col">Aksi</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (!$siswaList): ?>
                                    <tr>
                                        <td colspan="<?= count($displayColumns) + 3 ?>" class="students-empty">
                                            <strong><?= $q !== '' ? 'Data siswa tidak ditemukan.' : 'Belum ada data siswa.' ?></strong>
                                            <span>
                                                <?= $q !== ''
                                                    ? 'Coba gunakan kata kunci pencarian yang berbeda.'
                                                    : 'Gunakan tombol Tambah Siswa untuk memasukkan data.' ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($siswaList as $index => $siswa): ?>
                                        <?php
                                        $idBaris = (int) ($siswa[$idColumn] ?? 0);
                                        $namaBaris = (string) ($siswa[$nameColumn] ?? 'Siswa');
                                        $editUrl = 'siswa.php?edit=' . $idBaris
                                            . ($q !== '' ? '&q=' . rawurlencode($q) : '')
                                            . '&page=' . $halaman;
                                        ?>
                                        <tr>
                                            <td><?= $offset + $index + 1 ?></td>
                                            <td class="students-id"><?= h($idBaris) ?></td>

                                            <?php foreach ($displayColumns as $field): ?>
                                                <?php $cell = $siswa[$field] ?? ''; ?>
                                                <td>
                                                    <?php if (strtolower($field) === strtolower((string) $nameColumn)): ?>
                                                        <span class="students-name"><?= h($cell) ?></span>
                                                    <?php elseif (strtolower($field) === 'tingkat' && trim((string) $cell) !== ''): ?>
                                                        <span class="students-level"><?= h($cell) ?></span>
                                                    <?php elseif (strtolower($field) === 'kelas' && trim((string) $cell) !== ''): ?>
                                                        <span class="students-class"><?= h($cell) ?></span>
                                                    <?php elseif (trim((string) $cell) === ''): ?>
                                                        <span class="students-muted">—</span>
                                                    <?php else: ?>
                                                        <?= h($cell) ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>

                                            <td>
                                                <div class="students-actions">
                                                    <a class="students-btn students-btn-edit" href="<?= h($editUrl) ?>">Edit</a>

                                                    <button
                                                        type="button"
                                                        class="students-btn students-btn-delete"
                                                        data-delete-student
                                                        data-student-id="<?= $idBaris ?>"
                                                        data-student-name="<?= h($namaBaris) ?>"
                                                    >Hapus</button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="students-pagination">
                        <span>Halaman <?= $halaman ?> dari <?= $totalHalaman ?></span>

                        <div class="students-pagination-links">
                            <a
                                class="students-page-link <?= $halaman <= 1 ? 'disabled' : '' ?>"
                                href="siswa.php?page=<?= max(1, $halaman - 1) ?><?= $q !== '' ? '&q=' . rawurlencode($q) : '' ?>"
                                <?= $halaman <= 1 ? 'aria-disabled="true"' : '' ?>
                            >Sebelumnya</a>

                            <a
                                class="students-page-link <?= $halaman >= $totalHalaman ? 'disabled' : '' ?>"
                                href="siswa.php?page=<?= min($totalHalaman, $halaman + 1) ?><?= $q !== '' ? '&q=' . rawurlencode($q) : '' ?>"
                                <?= $halaman >= $totalHalaman ? 'aria-disabled="true"' : '' ?>
                            >Berikutnya</a>
                        </div>
                    </div>

                    <div class="students-hint">
                        <strong>Catatan pengelolaan:</strong>
                        siswa yang masih terkait dengan peminjaman, pengembalian, atau kunjungan
                        mungkin tidak dapat dihapus agar riwayat transaksi tetap terjaga.
                    </div>
                </section>

                <!-- POPUP TAMBAH DAN EDIT SISWA -->
                <dialog class="students-modal" id="studentModal" aria-labelledby="studentModalTitle">
                    <div class="students-modal-shell">
                        <div class="students-modal-header">
                            <div>
                                <span class="students-modal-eyebrow">PENGELOLAAN ANGGOTA</span>
                                <h2 id="studentModalTitle"><?= $sedangEdit ? 'Edit Data Siswa' : 'Tambah Siswa' ?></h2>
                                <p>
                                    <?= $sedangEdit
                                        ? 'Perbarui identitas siswa pada formulir berikut.'
                                        : 'Masukkan identitas siswa sesuai data administrasi sekolah.' ?>
                                </p>
                            </div>

                            <button
                                type="button"
                                class="students-modal-close"
                                data-close-student-modal
                                aria-label="Tutup popup"
                            >&times;</button>
                        </div>

                        <form method="post" action="siswa.php" class="students-modal-form">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_siswa']) ?>">
                            <input type="hidden" name="aksi" value="simpan">
                            <input type="hidden" name="id_siswa" value="<?= $sedangEdit ? $formIdSiswa : '' ?>">

                            <div class="students-modal-body">
                                <div class="students-form-grid">
                                    <?php foreach ($editableColumns as $column): ?>
                                        <?php
                                        $field = (string) $column['Field'];
                                        $type = strtolower((string) ($column['Type'] ?? ''));
                                        $value = (string) ($formValues[$field] ?? '');

                                        $isRequired = ($column['Null'] ?? 'YES') === 'NO'
                                            && ($column['Default'] ?? null) === null
                                            && !str_contains(strtolower((string) ($column['Extra'] ?? '')), 'auto_increment');

                                        $isName = strtolower($field) === strtolower((string) $nameColumn);
                                        $required = $isRequired || $isName;
                                        $enum = enumValues($type);
                                        $maxLength = null;

                                        if (preg_match('/^(?:var)?char\((\d+)\)/', $type, $m)) {
                                            $maxLength = (int) $m[1];
                                        }

                                        $isAddress = in_array(strtolower($field), ['alamat', 'keterangan'], true)
                                            || str_contains($type, 'text');

                                        $inputType = str_contains($type, 'date') ? 'date'
                                            : (str_contains($type, 'email') || strtolower($field) === 'email' ? 'email'
                                            : (preg_match('/^(tinyint|smallint|mediumint|int|bigint)/', $type) ? 'number' : 'text'));

                                        $fieldId = 'student_field_' . $field;
                                        ?>

                                        <div class="students-field <?= $isAddress ? 'students-field-wide' : '' ?>">
                                            <label for="<?= h($fieldId) ?>">
                                                <?= h(labelKolom($field)) ?>
                                                <?= $required ? '<span class="students-required">*</span>' : '' ?>
                                            </label>

                                            <?php if ($enum): ?>
                                                <select
                                                    id="<?= h($fieldId) ?>"
                                                    name="data[<?= h($field) ?>]"
                                                    <?= $required ? 'required' : '' ?>
                                                >
                                                    <?php if (!$required): ?>
                                                        <option value="">-- Pilih --</option>
                                                    <?php endif; ?>

                                                    <?php foreach ($enum as $option): ?>
                                                        <option value="<?= h($option) ?>" <?= $value === $option ? 'selected' : '' ?>>
                                                            <?= h($option) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>

                                            <?php elseif ($isAddress): ?>
                                                <textarea
                                                    id="<?= h($fieldId) ?>"
                                                    name="data[<?= h($field) ?>]"
                                                    <?= $required ? 'required' : '' ?>
                                                    placeholder="Masukkan <?= h(strtolower(labelKolom($field))) ?>"
                                                ><?= h($value) ?></textarea>

                                            <?php else: ?>
                                                <input
                                                    type="<?= h($inputType) ?>"
                                                    id="<?= h($fieldId) ?>"
                                                    name="data[<?= h($field) ?>]"
                                                    value="<?= h($value) ?>"
                                                    <?= $required ? 'required' : '' ?>
                                                    <?= $maxLength ? 'maxlength="' . $maxLength . '"' : '' ?>
                                                    <?= $inputType === 'number' ? 'step="1"' : '' ?>
                                                    placeholder="Masukkan <?= h(strtolower(labelKolom($field))) ?>"
                                                >
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="students-form-note">
                                    Kolom bertanda <span class="students-required">*</span> wajib diisi.
                                    Data yang ditampilkan mengikuti struktur tabel siswa pada database.
                                </div>
                            </div>

                            <div class="students-modal-footer">
                                <button type="submit" class="students-btn students-btn-primary">
                                    <?= $sedangEdit ? 'Simpan Perubahan' : 'Simpan Siswa' ?>
                                </button>
                                <button type="button" class="students-btn students-btn-secondary" data-close-student-modal>
                                    Batal
                                </button>
                            </div>
                        </form>
                    </div>
                </dialog>

                <!-- POPUP KONFIRMASI HAPUS -->
                <dialog class="students-modal students-modal-small" id="deleteStudentModal" aria-labelledby="deleteStudentModalTitle">
                    <div class="students-modal-shell">
                        <div class="students-modal-header">
                            <div>
                                <span class="students-modal-eyebrow">KONFIRMASI</span>
                                <h2 id="deleteStudentModalTitle">Hapus Data Siswa?</h2>
                                <p>Periksa kembali siswa yang akan dihapus.</p>
                            </div>

                            <button
                                type="button"
                                class="students-modal-close"
                                data-close-student-modal
                                aria-label="Tutup popup"
                            >&times;</button>
                        </div>

                        <form method="post" action="siswa.php">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_siswa']) ?>">
                            <input type="hidden" name="aksi" value="hapus">
                            <input type="hidden" name="id_siswa" id="deleteStudentId" value="">

                            <div class="students-modal-body">
                                <p class="students-delete-message">
                                    Anda akan menghapus data siswa:
                                    <strong id="deleteStudentName">-</strong>
                                </p>

                                <div class="students-form-note students-form-note-warning">
                                    Jika siswa masih memiliki riwayat peminjaman, pengembalian,
                                    atau kunjungan, database dapat menolak penghapusan.
                                </div>
                            </div>

                            <div class="students-modal-footer">
                                <button type="submit" class="students-btn students-btn-danger-solid">Ya, Hapus</button>
                                <button type="button" class="students-btn students-btn-secondary" data-close-student-modal>
                                    Batal
                                </button>
                            </div>
                        </form>
                    </div>
                </dialog>

            <?php endif; ?>
        </main>
    </div>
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
    const studentModal = document.getElementById('studentModal');
    const deleteModal = document.getElementById('deleteStudentModal');
    const deleteIdInput = document.getElementById('deleteStudentId');
    const deleteNameText = document.getElementById('deleteStudentName');

    function openDialog(dialog) {
        if (dialog && typeof dialog.showModal === 'function' && !dialog.open) {
            dialog.showModal();
        }
    }

    document.querySelectorAll('[data-close-student-modal]').forEach(function (button) {
        button.addEventListener('click', function () {
            const dialog = button.closest('dialog');
            if (dialog && dialog.open) dialog.close();
        });
    });

    document.querySelectorAll('dialog.students-modal').forEach(function (dialog) {
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) dialog.close();
        });
    });
document.querySelectorAll('[data-delete-student]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (deleteIdInput) {
                deleteIdInput.value = button.getAttribute('data-student-id') || '';
            }

            if (deleteNameText) {
                deleteNameText.textContent = button.getAttribute('data-student-name') || '-';
            }

            openDialog(deleteModal);
        });
    });

    const bukaPopupOtomatis = <?= ($modeTambahSiswa || $sedangEdit || (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && (string) ($_POST['aksi'] ?? '') === 'simpan'
        && isset($_POST['data'])
        && $error !== ''
    )) ? 'true' : 'false' ?>;

    if (bukaPopupOtomatis) {
        openDialog(studentModal);
    }
})();
</script>

</body>
</html>
