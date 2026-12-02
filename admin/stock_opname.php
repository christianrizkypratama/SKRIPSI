<?php

declare(strict_types=1);



ob_start();

require_once __DIR__ . '/../config/session.php';



$isAjax = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST'

    && (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'

        || strpos(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json') !== false);



function so_h($value): string

{

    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');

}



function so_json(array $payload, int $status = 200): void

{

    while (ob_get_level() > 0) {

        ob_end_clean();

    }

    http_response_code($status);

    header('Content-Type: application/json; charset=utf-8');

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    header('X-Content-Type-Options: nosniff');

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    exit;

}



if (empty($_SESSION['admin_id']) || (int)$_SESSION['admin_id'] < 1) {

    if ($isAjax) {

        so_json(['ok' => false, 'message' => 'Sesi login berakhir. Silakan login kembali.'], 401);

    }

    header('Location: login.php');

    exit;

}



require_once __DIR__ . '/../config/koneksi.php';

if (!isset($pdo) || !$pdo instanceof PDO) {

    http_response_code(500);

    exit('Koneksi database tidak tersedia.');

}



$endpoint = (string)($_SERVER['SCRIPT_NAME'] ?? 'stock_opname.php');

$adminId = (int)$_SESSION['admin_id'];

$today = date('Y-m-d');



if (empty($_SESSION['csrf_stock_opname'])) {

    $_SESSION['csrf_stock_opname'] = bin2hex(random_bytes(32));

}

$csrf = (string)$_SESSION['csrf_stock_opname'];



function so_valid_date(string $date): bool

{

    $d = DateTime::createFromFormat('!Y-m-d', $date);

    return $d instanceof DateTime && $d->format('Y-m-d') === $date && $date <= date('Y-m-d');

}



function so_borrowed_sql(): string

{

    return "(e.status_ketersediaan = 'dipinjam' OR EXISTS (

        SELECT 1 FROM detail_peminjaman dp_now

        WHERE dp_now.id_eksemplar = e.id_eksemplar

          AND dp_now.status_detail = 'dipinjam'

    ))";

}



function so_latest_join(): string

{

    return "LEFT JOIN (

        SELECT so.id_stock_opname, so.id_eksemplar, so.hasil_pemeriksaan,

               so.catatan, so.tanggal_pemeriksaan, so.id_admin

        FROM stock_opname so

        INNER JOIN (

            SELECT id_eksemplar, MAX(id_stock_opname) AS id_terakhir

            FROM stock_opname

            GROUP BY id_eksemplar

        ) last_row ON last_row.id_terakhir = so.id_stock_opname

    ) hasil ON hasil.id_eksemplar = e.id_eksemplar";

}



/** Nilai cakupan hanya menyaring daftar; tidak membuat pemeriksaan/sesi terpisah. */

function so_scope(PDO $pdo, string $value): array

{

    if ($value === '' || $value === 'semua') {

        return ['value' => 'semua', 'where' => '1=1', 'params' => [], 'label' => 'Semua eksemplar'];

    }



    if (preg_match('/^(rak|kategori)-(\d+)$/', $value, $m)) {

        $type = $m[1];

        $id = (int)$m[2];

        if ($id < 1) {

            return ['value' => 'semua', 'where' => '1=1', 'params' => [], 'label' => 'Semua eksemplar'];

        }

        if ($type === 'rak') {

            $stmt = $pdo->prepare('SELECT kode_rak, nama_rak FROM rak WHERE id_rak = ? LIMIT 1');

            $stmt->execute([$id]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {

                return [

                    'value' => 'rak-' . $id,

                    'where' => 'b.id_rak = ?',

                    'params' => [$id],

                    'label' => 'Rak ' . $row['kode_rak'] . ' - ' . $row['nama_rak'],

                ];

            }

        } else {

            $stmt = $pdo->prepare('SELECT nama_kategori FROM kategori WHERE id_kategori = ? LIMIT 1');

            $stmt->execute([$id]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {

                return [

                    'value' => 'kategori-' . $id,

                    'where' => 'b.id_kategori = ?',

                    'params' => [$id],

                    'label' => 'Kategori ' . $row['nama_kategori'],

                ];

            }

        }

    }



    return ['value' => 'semua', 'where' => '1=1', 'params' => [], 'label' => 'Semua eksemplar'];

}



function so_stats(PDO $pdo, array $scope): array

{

    $borrowed = so_borrowed_sql();

    $sql = "SELECT

        COUNT(*) AS total,

        COALESCE(SUM(CASE WHEN {$borrowed} THEN 1 ELSE 0 END), 0) AS dipinjam,

        COALESCE(SUM(CASE WHEN NOT {$borrowed} AND hasil.hasil_pemeriksaan = 'ditemukan' THEN 1 ELSE 0 END), 0) AS ditemukan,

        COALESCE(SUM(CASE WHEN NOT {$borrowed} AND hasil.hasil_pemeriksaan = 'tidak_ditemukan' THEN 1 ELSE 0 END), 0) AS tidak_ditemukan

      FROM eksemplar e

      INNER JOIN buku b ON b.id_buku = e.id_buku

      " . so_latest_join() . "

      WHERE {$scope['where']}";

    $stmt = $pdo->prepare($sql);

    $stmt->execute($scope['params']);

    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];



    $stats = [

        'total' => (int)($row['total'] ?? 0),

        'dipinjam' => (int)($row['dipinjam'] ?? 0),

        'ditemukan' => (int)($row['ditemukan'] ?? 0),

        'tidak_ditemukan' => (int)($row['tidak_ditemukan'] ?? 0),

    ];

    $stats['bisa_diperiksa'] = max(0, $stats['total'] - $stats['dipinjam']);

    $stats['diperiksa'] = $stats['ditemukan'] + $stats['tidak_ditemukan'];

    $stats['belum'] = max(0, $stats['bisa_diperiksa'] - $stats['diperiksa']);

    $stats['progress'] = $stats['bisa_diperiksa'] > 0

        ? (int)round(($stats['diperiksa'] / $stats['bisa_diperiksa']) * 100)

        : 0;

    return $stats;

}




function so_xlsx_xml(string $value): string
{
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function so_xlsx_column(int $number): string
{
    $letters = '';
    while ($number > 0) {
        $remainder = ($number - 1) % 26;
        $letters = chr(65 + $remainder) . $letters;
        $number = intdiv($number - 1, 26);
    }
    return $letters;
}

function so_xlsx_cell_xml(string $reference, array $cell): string
{
    $style = (int)($cell['style'] ?? 0);
    $value = (string)($cell['value'] ?? '');
    $type = (string)($cell['type'] ?? 'inlineStr');

    if ($type === 'number' && is_numeric($value)) {
        return '<c r="' . $reference . '" s="' . $style . '" t="n"><v>'
            . $value . '</v></c>';
    }

    if ($value === '') {
        return '<c r="' . $reference . '" s="' . $style . '"/>';
    }

    return '<c r="' . $reference . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
        . so_xlsx_xml($value)
        . '</t></is></c>';
}

function so_xlsx_styles_xml(): string
{
    // Format sederhana hitam putih untuk laporan.
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="3">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="16"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="2">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FF808080"/></left><right style="thin"><color rgb="FF808080"/></right><top style="thin"><color rgb="FF808080"/></top><bottom style="thin"><color rgb="FF808080"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="6">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';
}

function so_xlsx_send_report(array $scope, string $date, array $stats, array $rows): void
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Ekstensi PHP ZipArchive belum aktif. Aktifkan extension=zip pada php.ini, lalu restart Apache.');
    }

    // Isi laporan disusun sederhana: identitas, ringkasan, dan daftar eksemplar.
    $sheetRows = [];

    $put = static function (
        int $row,
        int $column,
        $value,
        int $style = 4,
        string $type = 'inlineStr'
    ) use (&$sheetRows): void {
        $sheetRows[$row][$column] = [
            'value' => (string)($value ?? ''),
            'style' => $style,
            'type' => $type,
        ];
    };

    $put(1, 1, 'LAPORAN STOCK OPNAME', 1);
    $put(2, 1, 'PERPUSTAKAAN SMP NEGERI 1 TRANGKIL', 2);

    $put(4, 1, 'Tanggal pemeriksaan', 2);
    $put(4, 2, date('d-m-Y', strtotime($date)));
    $put(4, 4, 'Cakupan pemeriksaan', 2);
    $put(4, 5, (string)$scope['label']);

    $put(5, 1, 'Tanggal laporan', 2);
    $put(5, 2, date('d-m-Y H:i'));
    $put(5, 4, 'Jumlah data', 2);
    $put(5, 5, count($rows), 4, 'number');

    $put(7, 1, 'Ringkasan pemeriksaan', 2);
    $put(8, 1, 'Total eksemplar', 2);
    $put(8, 2, $stats['total'], 2, 'number');
    $put(8, 3, 'Ditemukan', 2);
    $put(8, 4, $stats['ditemukan'], 2, 'number');
    $put(8, 5, 'Tidak ditemukan', 2);
    $put(8, 6, $stats['tidak_ditemukan'], 2, 'number');

    $put(9, 1, 'Belum diperiksa', 2);
    $put(9, 2, $stats['belum'], 2, 'number');
    $put(9, 3, 'Sedang dipinjam', 2);
    $put(9, 4, $stats['dipinjam'], 2, 'number');
    $put(9, 5, 'Progres', 2);
    $put(9, 6, $stats['progress'] . '%', 2);

    $headers = [
        'No.',
        'Nomor Induk',
        'Judul Buku',
        'Lokasi Rak',
        'Status Sistem',
        'Hasil Pemeriksaan',
        'Catatan',
    ];

    foreach ($headers as $index => $header) {
        $put(11, $index + 1, $header, 3);
    }

    $systemLabels = [
        'tersedia' => 'Tersedia',
        'dipinjam' => 'Dipinjam',
        'rusak' => 'Rusak',
        'hilang' => 'Hilang',
    ];

    foreach ($rows as $index => $record) {
        $excelRow = 12 + $index;
        $isBorrowed = (int)$record['sedang_dipinjam'] === 1;

        if ($isBorrowed) {
            $result = 'Sedang dipinjam';
        } elseif (($record['hasil_pemeriksaan'] ?? '') === 'ditemukan') {
            $result = 'Ditemukan';
        } elseif (($record['hasil_pemeriksaan'] ?? '') === 'tidak_ditemukan') {
            $result = 'Tidak ditemukan';
        } else {
            $result = 'Belum diperiksa';
        }

        $status = $isBorrowed
            ? 'Dipinjam'
            : ($systemLabels[(string)$record['status_ketersediaan']] ?? ucfirst((string)$record['status_ketersediaan']));

        $rackParts = array_filter([
            $record['kode_rak'] ?? '',
            $record['nama_rak'] ?? '',
            $record['lokasi_rak'] ?? '',
        ], static function ($value): bool {
            return trim((string)$value) !== '';
        });

        $values = [
            $index + 1,
            $record['nomor_induk_buku'] ?? '',
            $record['judul_buku'] ?? '',
            $rackParts ? implode(' - ', $rackParts) : '-',
            $status,
            $result,
            $record['catatan'] ?? '',
        ];

        foreach ($values as $indexColumn => $value) {
            $column = $indexColumn + 1;
            $style = ($column === 1) ? 5 : 4;
            $type = ($column === 1) ? 'number' : 'inlineStr';
            $put($excelRow, $column, $value, $style, $type);
        }
    }

    $lastDataRow = max(11, 11 + count($rows));
    $lastRow = $lastDataRow + 2;

    $put($lastRow, 1, 'Keterangan: Buku yang sedang dipinjam tidak dihitung sebagai buku yang belum diperiksa.');

    ksort($sheetRows);
    $sheetData = '';

    foreach ($sheetRows as $rowNumber => $cells) {
        ksort($cells);
        $sheetData .= '<row r="' . $rowNumber . '">';

        foreach ($cells as $columnNumber => $cell) {
            $reference = so_xlsx_column((int)$columnNumber) . $rowNumber;
            $sheetData .= so_xlsx_cell_xml($reference, $cell);
        }

        $sheetData .= '</row>';
    }

    $columnWidths = [7, 18, 38, 30, 18, 22, 32];
    $columnsXml = '<cols>';
    foreach ($columnWidths as $index => $width) {
        $number = $index + 1;
        $columnsXml .= '<col min="' . $number . '" max="' . $number
            . '" width="' . $width . '" customWidth="1"/>';
    }
    $columnsXml .= '</cols>';

    $worksheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<dimension ref="A1:G' . $lastRow . '"/>'
        . '<sheetViews><sheetView workbookViewId="0">'
        . '<pane ySplit="11" topLeftCell="A12" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="A12" sqref="A12"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="20"/>'
        . $columnsXml
        . '<sheetData>' . $sheetData . '</sheetData>'
        . '<autoFilter ref="A11:G' . $lastDataRow . '"/>'
        . '<pageMargins left="0.3" right="0.3" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Stock Opname" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $filename = 'laporan-stock-opname-' . $date . '.xlsx';
    $temporaryFile = tempnam(sys_get_temp_dir(), 'stock-opname-');

    if ($temporaryFile === false) {
        throw new RuntimeException('File sementara untuk laporan tidak dapat dibuat.');
    }

    $zip = new ZipArchive();
    if ($zip->open($temporaryFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($temporaryFile);
        throw new RuntimeException('File Excel tidak dapat dibuat.');
    }

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
    $zip->addFromString('xl/styles.xml', so_xlsx_styles_xml());
    $zip->addFromString('xl/worksheets/sheet1.xml', $worksheetXml);
    $zip->close();

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($temporaryFile));
    header('Cache-Control: no-store, no-cache, must-revalidate');

    readfile($temporaryFile);
    @unlink($temporaryFile);
    exit;
}

function so_report(PDO $pdo, array $scope, string $date): void
{
    $savedCount = (int)$pdo->query('SELECT COUNT(*) FROM stock_opname')->fetchColumn();
    if ($savedCount < 1) {
        http_response_code(409);
        exit('Belum ada hasil pemeriksaan yang dapat dilaporkan.');
    }

    $stats = so_stats($pdo, $scope);
    $borrowed = so_borrowed_sql();

    $sql = "SELECT e.id_eksemplar, e.nomor_induk_buku, e.status_ketersediaan, e.kondisi_fisik,
                   b.judul_buku, b.pengarang, k.nama_kategori,
                   r.kode_rak, r.nama_rak, r.lokasi_rak,
                   CASE WHEN {$borrowed} THEN 1 ELSE 0 END AS sedang_dipinjam,
                   hasil.hasil_pemeriksaan, hasil.catatan, hasil.tanggal_pemeriksaan,
                   a.nama_admin
            FROM eksemplar e
            INNER JOIN buku b ON b.id_buku = e.id_buku
            LEFT JOIN kategori k ON k.id_kategori = b.id_kategori
            LEFT JOIN rak r ON r.id_rak = b.id_rak
            " . so_latest_join() . "
            LEFT JOIN admin a ON a.id_admin = hasil.id_admin
            WHERE {$scope['where']}
            ORDER BY b.judul_buku ASC, e.nomor_induk_buku ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($scope['params']);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    so_xlsx_send_report($scope, $date, $stats, $rows);
}


// Tanggal aktif disimpan di session karena tabel stock_opname yang digunakan

// saat ini hanya menyimpan hasil per eksemplar (belum memiliki ID kegiatan).

$jumlahTersimpan = (int)$pdo->query('SELECT COUNT(*) FROM stock_opname')->fetchColumn();

// Jika hasil sudah ada, pemeriksaan dianggap telah dimulai meskipun sesi login berubah.
$stockStarted = !empty($_SESSION['stock_opname_started']) || $jumlahTersimpan > 0;
if ($jumlahTersimpan > 0) {
    $_SESSION['stock_opname_started'] = true;
}

if (empty($_SESSION['stock_opname_tanggal']) || !so_valid_date((string)$_SESSION['stock_opname_tanggal'])) {

    $dateDb = $pdo->query('SELECT MIN(DATE(tanggal_pemeriksaan)) FROM stock_opname')->fetchColumn();

    $_SESSION['stock_opname_tanggal'] = $dateDb ?: $today;

}

$stockDate = (string)$_SESSION['stock_opname_tanggal'];

$flash = (string)($_SESSION['flash_stock_opname_simple'] ?? '');

unset($_SESSION['flash_stock_opname_simple']);

$error = '';



// Pilihan rak/kategori dipakai untuk menyaring daftar di halaman yang sama.

$rakOptions = $pdo->query("SELECT r.id_rak, r.kode_rak, r.nama_rak, COUNT(e.id_eksemplar) AS jumlah

    FROM rak r LEFT JOIN buku b ON b.id_rak = r.id_rak

    LEFT JOIN eksemplar e ON e.id_buku = b.id_buku

    GROUP BY r.id_rak, r.kode_rak, r.nama_rak ORDER BY r.kode_rak")->fetchAll(PDO::FETCH_ASSOC);

$kategoriOptions = $pdo->query("SELECT k.id_kategori, k.nama_kategori, COUNT(e.id_eksemplar) AS jumlah

    FROM kategori k LEFT JOIN buku b ON b.id_kategori = k.id_kategori

    LEFT JOIN eksemplar e ON e.id_buku = b.id_buku

    GROUP BY k.id_kategori, k.nama_kategori ORDER BY k.nama_kategori")->fetchAll(PDO::FETCH_ASSOC);



// Tangani unduhan laporan sebelum output HTML.

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET' && (string)($_GET['download'] ?? '') === '1') {

    try {

        $downloadScope = so_scope($pdo, (string)($_GET['scope'] ?? 'semua'));

        so_report($pdo, $downloadScope, $stockDate);

    } catch (Throwable $e) {

        error_log('Stock Opname report: ' . $e->getMessage());

        http_response_code(500);

        $message = 'Laporan gagal dibuat. Periksa log PHP.';
        if (strpos($e->getMessage(), 'ZipArchive') !== false) {
            $message = $e->getMessage();
        }

        exit(so_h($message));

    }

}



// Proses aksi POST: ubah tanggal, mulai pemeriksaan baru, atau simpan hasil.

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {

    try {

        $token = (string)($_POST['csrf_token'] ?? '');

        if ($token === '' || !hash_equals($csrf, $token)) {

            throw new InvalidArgumentException('Token keamanan tidak valid. Muat ulang halaman.');

        }

        $action = (string)($_POST['action'] ?? '');



        if ($action === 'set_date') {

            $newDate = trim((string)($_POST['tanggal_pemeriksaan'] ?? ''));

            $savedNow = (int)$pdo->query('SELECT COUNT(*) FROM stock_opname')->fetchColumn();

            if ($savedNow > 0) {

                throw new InvalidArgumentException('Tanggal tidak dapat diubah karena pemeriksaan sudah memiliki hasil. Unduh laporan, lalu mulai pemeriksaan baru jika ingin mengganti tanggal.');

            }

            if (!so_valid_date($newDate)) {

                throw new InvalidArgumentException('Tanggal pemeriksaan tidak valid.');

            }

            $_SESSION['stock_opname_tanggal'] = $newDate;
            $_SESSION['stock_opname_started'] = true;

            $_SESSION['flash_stock_opname_simple'] = 'Pemeriksaan dimulai. Silakan cocokkan setiap nomor induk dengan buku fisik.';

            header('Location: ' . $endpoint);

            exit;

        }



        if ($action === 'reset') {

            $pdo->beginTransaction();

            $pdo->exec('DELETE FROM stock_opname');

            $pdo->commit();

            $_SESSION['stock_opname_tanggal'] = $today;
            $_SESSION['stock_opname_started'] = false;

            $_SESSION['flash_stock_opname_simple'] = 'Pemeriksaan baru siap. Pilih tanggal untuk memulai. Data buku, eksemplar, peminjaman, dan pengembalian tidak diubah.';

            header('Location: ' . $endpoint);

            exit;

        }



        if ($action !== 'save') {

            throw new InvalidArgumentException('Aksi Stock Opname tidak dikenali.');

        }

        if (empty($_SESSION['stock_opname_started'])) {
            throw new InvalidArgumentException('Pilih tanggal dan tekan Mulai Pemeriksaan terlebih dahulu.');
        }



        $idRaw = trim((string)($_POST['id_eksemplar'] ?? ''));

        $result = (string)($_POST['hasil_pemeriksaan'] ?? '');

        $note = trim((string)($_POST['catatan'] ?? ''));

        if ($idRaw === '' || !ctype_digit($idRaw) || (int)$idRaw < 1) {

            throw new InvalidArgumentException('Eksemplar yang dipilih tidak valid.');

        }

        if (!in_array($result, ['ditemukan', 'tidak_ditemukan'], true)) {

            throw new InvalidArgumentException('Pilih Ditemukan atau Tidak ditemukan.');

        }

        if ((function_exists('mb_strlen') ? mb_strlen($note, 'UTF-8') : strlen($note)) > 500) {

            throw new InvalidArgumentException('Catatan maksimal 500 karakter.');

        }



        $scopeSave = so_scope($pdo, (string)($_POST['scope'] ?? 'semua'));

        $idEksemplar = (int)$idRaw;

        $pdo->beginTransaction();

        $check = $pdo->prepare("SELECT e.id_eksemplar, e.nomor_induk_buku, e.status_ketersediaan

            FROM eksemplar e INNER JOIN buku b ON b.id_buku = e.id_buku

            WHERE e.id_eksemplar = ? AND {$scopeSave['where']} FOR UPDATE");

        $check->execute(array_merge([$idEksemplar], $scopeSave['params']));

        $copy = $check->fetch(PDO::FETCH_ASSOC);

        if (!$copy) {

            throw new InvalidArgumentException('Eksemplar tidak ditemukan dalam daftar pemeriksaan ini.');

        }



        $borrowCheck = $pdo->prepare("SELECT 1 FROM detail_peminjaman

            WHERE id_eksemplar = ? AND status_detail = 'dipinjam' LIMIT 1");

        $borrowCheck->execute([$idEksemplar]);

        if ((string)$copy['status_ketersediaan'] === 'dipinjam' || $borrowCheck->fetchColumn()) {

            throw new InvalidArgumentException('Buku sedang dipinjam. Buku ini tidak perlu diperiksa di rak.');

        }



        $existing = $pdo->prepare('SELECT id_stock_opname FROM stock_opname WHERE id_eksemplar = ? ORDER BY id_stock_opname DESC LIMIT 1 FOR UPDATE');

        $existing->execute([$idEksemplar]);

        $existingId = $existing->fetchColumn();

        $dateTime = $stockDate . ' ' . date('H:i:s');



        if ($existingId) {

            $save = $pdo->prepare('UPDATE stock_opname SET hasil_pemeriksaan = ?, catatan = ?, id_admin = ?, tanggal_pemeriksaan = ? WHERE id_stock_opname = ?');

            $save->execute([$result, $note !== '' ? $note : null, $adminId, $dateTime, (int)$existingId]);

        } else {

            $save = $pdo->prepare('INSERT INTO stock_opname (id_eksemplar, hasil_pemeriksaan, catatan, id_admin, tanggal_pemeriksaan) VALUES (?, ?, ?, ?, ?)');

            $save->execute([$idEksemplar, $result, $note !== '' ? $note : null, $adminId, $dateTime]);

        }

        $pdo->commit();



        $scopeStats = so_stats($pdo, $scopeSave);

        $label = $result === 'ditemukan' ? 'Ditemukan' : 'Tidak ditemukan';

        if ($isAjax) {

            so_json([

                'ok' => true,

                'message' => 'Nomor induk ' . (string)$copy['nomor_induk_buku'] . ' berhasil disimpan: ' . $label . '.',

                'hasil' => $result,

                'hasil_label' => $label,

                'tanggal' => date('d-m-Y', strtotime($stockDate)),

                'catatan' => $note,

                'stats' => $scopeStats,

                'saved' => true,

            ]);

        }

        $_SESSION['flash_stock_opname_simple'] = 'Pemeriksaan berhasil disimpan.';

        header('Location: ' . $endpoint);

        exit;

    } catch (InvalidArgumentException $e) {

        if ($pdo->inTransaction()) $pdo->rollBack();

        if ($isAjax) so_json(['ok' => false, 'message' => $e->getMessage()], 422);

        $error = $e->getMessage();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) $pdo->rollBack();

        error_log('Stock Opname: ' . $e->getMessage());

        if ($isAjax) so_json(['ok' => false, 'message' => 'Pemeriksaan gagal disimpan. Periksa koneksi database dan struktur tabel.'], 500);

        $error = 'Terjadi kesalahan saat memproses Stock Opname. Periksa log PHP.';

    }

}



// Perbarui jumlah hasil setelah aksi POST.

$jumlahTersimpan = (int)$pdo->query('SELECT COUNT(*) FROM stock_opname')->fetchColumn();

$stockDate = (string)($_SESSION['stock_opname_tanggal'] ?? $today);

if (!so_valid_date($stockDate)) $stockDate = $today;

$stockStarted = !empty($_SESSION['stock_opname_started']) || $jumlahTersimpan > 0;
if ($jumlahTersimpan > 0) {
    $_SESSION['stock_opname_started'] = true;
}



$scope = so_scope($pdo, (string)($_GET['scope'] ?? 'semua'));

$statusFilter = (string)($_GET['status'] ?? 'semua');

$allowedStatus = ['semua', 'belum', 'ditemukan', 'tidak_ditemukan', 'dipinjam'];

if (!in_array($statusFilter, $allowedStatus, true)) $statusFilter = 'semua';

$search = trim((string)($_GET['q'] ?? ''));

$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);

$page = ($page !== false && $page > 0) ? (int)$page : 1;

$perPage = 50;



$stats = so_stats($pdo, $scope);

$borrowedSql = so_borrowed_sql();

$where = [$scope['where']];

$params = $scope['params'];

if ($search !== '') {

    $where[] = '(e.nomor_induk_buku LIKE ? OR b.judul_buku LIKE ? OR b.pengarang LIKE ?)';

    $like = '%' . $search . '%';

    array_push($params, $like, $like, $like);

}

switch ($statusFilter) {

    case 'belum':

        $where[] = "NOT {$borrowedSql} AND hasil.id_stock_opname IS NULL";

        break;

    case 'ditemukan':

        $where[] = "NOT {$borrowedSql} AND hasil.hasil_pemeriksaan = 'ditemukan'";

        break;

    case 'tidak_ditemukan':

        $where[] = "NOT {$borrowedSql} AND hasil.hasil_pemeriksaan = 'tidak_ditemukan'";

        break;

    case 'dipinjam':

        $where[] = $borrowedSql;

        break;

}

$from = 'FROM eksemplar e INNER JOIN buku b ON b.id_buku = e.id_buku

    LEFT JOIN kategori k ON k.id_kategori = b.id_kategori

    LEFT JOIN rak r ON r.id_rak = b.id_rak ' . so_latest_join() . '

    WHERE ' . implode(' AND ', $where);

$countStmt = $pdo->prepare('SELECT COUNT(*) ' . $from);

$countStmt->execute($params);

$totalRows = (int)$countStmt->fetchColumn();

$totalPages = max(1, (int)ceil($totalRows / $perPage));

if ($page > $totalPages) $page = $totalPages;

$offset = ($page - 1) * $perPage;

$rowSql = "SELECT e.id_eksemplar, e.nomor_induk_buku, e.status_ketersediaan, e.kondisi_fisik,

    b.judul_buku, b.pengarang, k.nama_kategori, r.kode_rak, r.nama_rak, r.lokasi_rak,

    hasil.id_stock_opname, hasil.hasil_pemeriksaan, hasil.catatan, hasil.tanggal_pemeriksaan,

    CASE WHEN {$borrowedSql} THEN 1 ELSE 0 END AS sedang_dipinjam

    {$from}

    ORDER BY b.judul_buku ASC, e.nomor_induk_buku ASC

    LIMIT {$perPage} OFFSET {$offset}";

$rowStmt = $pdo->prepare($rowSql);

$rowStmt->execute($params);

$rows = $rowStmt->fetchAll(PDO::FETCH_ASSOC);



$totalAll = (int)$pdo->query('SELECT COUNT(*) FROM eksemplar')->fetchColumn();

$hasAnyResult = $jumlahTersimpan > 0;

$reportUrl = $endpoint . '?' . http_build_query(['download' => 1, 'scope' => $scope['value']]);



function so_page_url(array $changes = []): string

{

    $params = [

        'q' => (string)($_GET['q'] ?? ''),

        'scope' => (string)($_GET['scope'] ?? 'semua'),

        'status' => (string)($_GET['status'] ?? 'semua'),

        'page' => (int)($_GET['page'] ?? 1),

    ];

    foreach ($changes as $key => $value) $params[$key] = $value;

    return (string)($_SERVER['SCRIPT_NAME'] ?? 'stock_opname.php') . '?' . http_build_query($params);

}

?>

<!DOCTYPE html>

<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Stock Opname | Perpustakaan SMPN 1 Trangkil</title>

    <link rel="stylesheet" href="../assets/css/admin-layouts.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/sidebar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/topbar.css?v=20261201-1">
    <link rel="stylesheet" href="../assets/css/stock_opname.css?v=20261201-4">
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
                    <h1>Stock Opname</h1>
                    <p>Pemeriksaan fisik setiap eksemplar buku</p>
                </div>
            </div>

            <a class="topbar-opac-link" href="dashboard.php">Kembali ke Dashboard</a>
        </header>



        <main class="container admin-content stock-page" data-stock-endpoint="<?= so_h($endpoint) ?>" data-status-filter="<?= so_h($statusFilter) ?>" data-stock-started="<?= $stockStarted ? '1' : '0' ?>">

            <div class="stock-toast" id="stockToast" role="status" aria-live="polite"></div>



            <section class="stock-heading">

                <div>

                    <h1>Stock Opname Perpustakaan</h1>

                    <p>Periksa buku fisik, lalu tandai apakah setiap eksemplar ditemukan atau tidak ditemukan.</p>

                    <div class="stock-date-area">

                        <form method="post" class="stock-date-form" data-date-form <?= $stockStarted ? 'hidden' : '' ?>>

                            <input type="hidden" name="csrf_token" value="<?= so_h($csrf) ?>">

                            <input type="hidden" name="action" value="set_date">

                            <label for="tanggal_pemeriksaan">Tanggal pemeriksaan</label>

                            <input type="date" id="tanggal_pemeriksaan" name="tanggal_pemeriksaan" value="<?= so_h($stockDate) ?>" max="<?= so_h($today) ?>" required>

                            <button type="submit" class="stock-btn stock-btn-primary"><?= $stockStarted ? 'Simpan Tanggal' : 'Mulai Pemeriksaan' ?></button>

                        </form>

                        <span class="stock-date-label" data-date-label <?= $stockStarted ? '' : 'hidden' ?>><span aria-hidden="true">▣</span> Tanggal pemeriksaan: <strong data-date-text><?= so_h(date('d-m-Y', strtotime($stockDate))) ?></strong><?php if ($jumlahTersimpan === 0): ?><button type="button" class="stock-date-change" data-change-date>Ubah tanggal</button><?php endif; ?></span>

                    </div>

                </div>

                <div class="stock-heading-actions">

                    <a href="<?= so_h($reportUrl) ?>" class="stock-btn stock-btn-primary" <?= $hasAnyResult ? '' : 'hidden' ?> data-download-report>Unduh Laporan</a>

                    <form method="post" class="stock-reset-form" data-reset-form <?= $hasAnyResult ? '' : 'hidden' ?>>

                        <input type="hidden" name="csrf_token" value="<?= so_h($csrf) ?>">

                        <input type="hidden" name="action" value="reset">

                        <button type="submit" class="stock-btn stock-btn-reset">Pemeriksaan Baru</button>

                    </form>

                </div>

            </section>



            <?php if ($flash !== ''): ?><div class="stock-alert stock-alert-success"><?= so_h($flash) ?></div><?php endif; ?>

            <?php if ($error !== ''): ?><div class="stock-alert stock-alert-error"><?= so_h($error) ?></div><?php endif; ?>



            <section class="stock-stats" aria-label="Ringkasan pemeriksaan">

                <article class="stock-stat-card"><span>Total eksemplar</span><strong data-stat="total"><?= number_format($stats['total'], 0, ',', '.') ?></strong><small>Dalam cakupan yang dipilih</small></article>

                <article class="stock-stat-card"><span>Sedang dipinjam</span><strong data-stat="dipinjam"><?= number_format($stats['dipinjam'], 0, ',', '.') ?></strong><small>Tidak perlu diperiksa di rak</small></article>

                <article class="stock-stat-card"><span>Belum diperiksa</span><strong data-stat="belum"><?= number_format($stats['belum'], 0, ',', '.') ?></strong><small>Menunggu pemeriksaan fisik</small></article>

                <article class="stock-stat-card stock-stat-found"><span>Ditemukan</span><strong data-stat="ditemukan"><?= number_format($stats['ditemukan'], 0, ',', '.') ?></strong><small>Buku ditemukan di perpustakaan</small></article>

                <article class="stock-stat-card stock-stat-missing"><span>Tidak ditemukan</span><strong data-stat="tidak_ditemukan"><?= number_format($stats['tidak_ditemukan'], 0, ',', '.') ?></strong><small>Perlu ditelusuri kembali</small></article>

            </section>



            <section class="stock-progress-panel">

                <div class="stock-progress-top"><strong>Progres pemeriksaan</strong><span data-progress-text><?= $stats['progress'] ?>% (<?= number_format($stats['diperiksa'], 0, ',', '.') ?> dari <?= number_format($stats['bisa_diperiksa'], 0, ',', '.') ?> eksemplar yang dapat diperiksa)</span></div>

                <div class="stock-progress-track"><div class="stock-progress-value" data-progress-bar style="width: <?= (int)$stats['progress'] ?>%"></div></div>

                <p class="stock-progress-note">Buku yang sedang dipinjam tetap dicatat sebagai informasi dan tidak dihitung sebagai belum diperiksa.</p>

                <?php if ($stats['bisa_diperiksa'] > 0 && $stats['belum'] === 0): ?>

                    <div class="stock-complete-note" data-complete-note>Semua eksemplar yang dapat diperiksa sudah memiliki hasil. Laporan dapat diunduh.</div>

                <?php else: ?>

                    <div class="stock-complete-note" data-complete-note hidden></div>

                <?php endif; ?>

            </section>



            <section class="stock-panel">

                <div class="stock-panel-header">

                    <div><h2>Daftar Eksemplar Buku</h2><p>Cocokkan nomor induk pada layar dengan nomor induk pada buku fisik.</p></div>

                    <span class="stock-total-badge" data-stock-total><?= number_format($totalRows, 0, ',', '.') ?> data</span>

                </div>



                <form method="get" class="stock-filters">

                    <div class="stock-filter-field stock-search-field"><label for="stockSearch">Cari buku / nomor induk</label><input type="search" id="stockSearch" name="q" value="<?= so_h($search) ?>" placeholder="Ketik nomor induk, judul, atau pengarang..."></div>

                    <div class="stock-filter-field"><label for="stockScope">Tampilkan koleksi</label><select id="stockScope" name="scope">

                        <option value="semua" <?= $scope['value'] === 'semua' ? 'selected' : '' ?>>Semua buku (<?= number_format($totalAll, 0, ',', '.') ?>)</option>

                        <?php foreach ($rakOptions as $r): if ((int)$r['jumlah'] < 1) continue; $v = 'rak-' . (int)$r['id_rak']; ?>

                            <option value="<?= so_h($v) ?>" <?= $scope['value'] === $v ? 'selected' : '' ?>>Rak <?= so_h($r['kode_rak']) ?> - <?= so_h($r['nama_rak']) ?> (<?= number_format((int)$r['jumlah'], 0, ',', '.') ?>)</option>

                        <?php endforeach; ?>

                        <?php foreach ($kategoriOptions as $k): if ((int)$k['jumlah'] < 1) continue; $v = 'kategori-' . (int)$k['id_kategori']; ?>

                            <option value="<?= so_h($v) ?>" <?= $scope['value'] === $v ? 'selected' : '' ?>>Kategori - <?= so_h($k['nama_kategori']) ?> (<?= number_format((int)$k['jumlah'], 0, ',', '.') ?>)</option>

                        <?php endforeach; ?>

                    </select></div>

                    <div class="stock-filter-field"><label for="stockStatus">Status pemeriksaan</label><select id="stockStatus" name="status">

                        <option value="semua" <?= $statusFilter === 'semua' ? 'selected' : '' ?>>Semua status</option>

                        <option value="belum" <?= $statusFilter === 'belum' ? 'selected' : '' ?>>Belum diperiksa</option>

                        <option value="ditemukan" <?= $statusFilter === 'ditemukan' ? 'selected' : '' ?>>Ditemukan</option>

                        <option value="tidak_ditemukan" <?= $statusFilter === 'tidak_ditemukan' ? 'selected' : '' ?>>Tidak ditemukan</option>

                        <option value="dipinjam" <?= $statusFilter === 'dipinjam' ? 'selected' : '' ?>>Sedang dipinjam</option>

                    </select></div>

                    <button type="submit" class="stock-btn stock-btn-primary">Terapkan</button>

                </form>



                <div class="stock-table-wrap">

                    <table class="stock-table">

                        <thead><tr><th>No.</th><th>Nomor induk</th><th>Informasi buku</th><th>Lokasi rak</th><th>Status sistem</th><th>Hasil pemeriksaan</th><th>Aksi</th></tr></thead>

                        <tbody data-stock-tbody>

                        <?php if (!$rows): ?>

                            <tr><td colspan="7" class="stock-empty">Tidak ada eksemplar yang sesuai dengan pencarian atau filter.</td></tr>

                        <?php else: foreach ($rows as $index => $row):

                            $borrowed = (int)$row['sedang_dipinjam'] === 1;

                            $result = (string)($row['hasil_pemeriksaan'] ?? '');

                            $resultLabel = $borrowed ? 'Sedang dipinjam' : ($result === 'ditemukan' ? 'Ditemukan' : ($result === 'tidak_ditemukan' ? 'Tidak ditemukan' : 'Belum diperiksa'));

                            $resultClass = $borrowed ? 'stock-badge-loaned' : ($result === 'ditemukan' ? 'stock-badge-found' : ($result === 'tidak_ditemukan' ? 'stock-badge-missing' : 'stock-badge-pending'));

                            $systemLabel = $borrowed ? 'Dipinjam' : ucfirst((string)$row['status_ketersediaan']);

                            ?>

                            <tr data-stock-row data-result="<?= so_h($result) ?>" data-borrowed="<?= $borrowed ? '1' : '0' ?>">

                                <td class="stock-row-number"><?= $offset + $index + 1 ?></td>

                                <td><span class="stock-inventory-number"><?= so_h($row['nomor_induk_buku']) ?></span></td>

                                <td><strong class="stock-book-title"><?= so_h($row['judul_buku']) ?></strong><small class="stock-book-meta"><?= so_h($row['pengarang'] ?: 'Pengarang tidak dicantumkan') ?><?= $row['nama_kategori'] ? ' · ' . so_h($row['nama_kategori']) : '' ?></small></td>

                                <td><strong class="stock-rack-name"><?= so_h($row['nama_rak'] ?: 'Belum ditentukan') ?></strong><small class="stock-book-meta"><?= so_h($row['lokasi_rak'] ?: '-') ?></small></td>

                                <td><span class="stock-system-badge stock-system-<?= so_h((string)$row['status_ketersediaan']) ?>"><?= so_h($systemLabel) ?></span><small class="stock-book-meta">Kondisi: <?= so_h($row['kondisi_fisik']) ?></small></td>

                                <td><span class="stock-result-badge <?= so_h($resultClass) ?>" data-result-badge><?= so_h($resultLabel) ?></span><small class="stock-book-meta" data-result-date <?= !empty($row['tanggal_pemeriksaan']) ? '' : 'hidden' ?>><?= !empty($row['tanggal_pemeriksaan']) ? 'Diperiksa: ' . so_h(date('d-m-Y H:i', strtotime((string)$row['tanggal_pemeriksaan']))) : '' ?></small><small class="stock-book-meta" data-result-note <?= !empty($row['catatan']) ? '' : 'hidden' ?>><?= so_h($row['catatan'] ?? '') ?></small></td>

                                <td>

                                    <?php if ($borrowed): ?>

                                        <span class="stock-loaned-note">Tidak perlu diperiksa di rak.</span>

                                    <?php elseif (!$stockStarted): ?>

                                        <span class="stock-start-required">Pilih tanggal dan tekan <strong>Mulai Pemeriksaan</strong> untuk mengaktifkan pemeriksaan.</span>

                                    <?php else: ?>

                                        <form class="stock-check-form" data-stock-form>

                                            <input type="hidden" name="csrf_token" value="<?= so_h($csrf) ?>">

                                            <input type="hidden" name="action" value="save">

                                            <input type="hidden" name="id_eksemplar" value="<?= (int)$row['id_eksemplar'] ?>">

                                            <input type="hidden" name="scope" value="<?= so_h($scope['value']) ?>">

                                            <details class="stock-note-details"><summary>Tambah catatan (opsional)</summary><input type="text" name="catatan" maxlength="500" placeholder="Contoh: dipindahkan ke rak lain" value="<?= so_h($row['catatan'] ?? '') ?>"></details>

                                            <div class="stock-action-buttons"><button type="button" data-stock-result="ditemukan" class="stock-btn stock-btn-found">✓ Ditemukan</button><button type="button" data-stock-result="tidak_ditemukan" class="stock-btn stock-btn-missing">✕ Tidak ditemukan</button></div>

                                        </form>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; endif; ?>

                        </tbody>

                    </table>

                </div>



                <?php if ($totalPages > 1): ?>

                    <nav class="stock-pagination" aria-label="Halaman daftar eksemplar">

                        <span>Halaman <?= $page ?> dari <?= $totalPages ?></span>

                        <div><?php if ($page > 1): ?><a href="<?= so_h(so_page_url(['page' => $page - 1])) ?>">← Sebelumnya</a><?php endif; ?><?php if ($page < $totalPages): ?><a href="<?= so_h(so_page_url(['page' => $page + 1])) ?>">Berikutnya →</a><?php endif; ?></div>

                    </nav>

                <?php endif; ?>

            </section>



            <div class="stock-help"><strong>Cara menggunakan:</strong> cari nomor induk atau judul buku, cocokkan dengan buku fisik, lalu tekan <strong>Ditemukan</strong> atau <strong>Tidak ditemukan</strong>. Hasil langsung tersimpan tanpa memuat ulang halaman. Laporan dapat diunduh kapan saja setelah ada hasil pemeriksaan.</div>

        </main>

    </div>

</div>



<script>

(function () {

    const sidebar = document.getElementById('adminSidebar');

    const toggle = document.getElementById('sidebarToggle');

    const overlay = document.getElementById('sidebarOverlay');

    if (sidebar && toggle && overlay) {

        const closeSidebar = () => {

            sidebar.classList.remove('is-open');

            overlay.classList.remove('is-visible');

            toggle.setAttribute('aria-expanded', 'false');

        };

        toggle.addEventListener('click', () => {

            const open = !sidebar.classList.contains('is-open');

            sidebar.classList.toggle('is-open', open);

            overlay.classList.toggle('is-visible', open);

            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');

        });

        overlay.addEventListener('click', closeSidebar);

        document.addEventListener('keydown', event => {

            if (event.key === 'Escape') closeSidebar();

        });

        sidebar.querySelectorAll('a.sidebar-link').forEach(link => {

            link.addEventListener('click', closeSidebar);

        });

    }



    const page = document.querySelector('.stock-page');

    const toast = document.getElementById('stockToast');

    if (!page || !toast) return;

    const numberFormat = new Intl.NumberFormat('id-ID');

    let toastTimer = null;



    function showToast(message, isError) {

        toast.textContent = message;

        toast.className = 'stock-toast is-visible ' + (isError ? 'is-error' : 'is-success');

        if (toastTimer) clearTimeout(toastTimer);

        toastTimer = setTimeout(() => toast.classList.remove('is-visible'), 4000);

    }



    function updateStats(stats) {

        ['total', 'dipinjam', 'belum', 'ditemukan', 'tidak_ditemukan'].forEach(key => {

            const node = page.querySelector('[data-stat="' + key + '"]');

            if (node && stats[key] !== undefined) node.textContent = numberFormat.format(Number(stats[key]));

        });

        const progressText = page.querySelector('[data-progress-text]');

        const progressBar = page.querySelector('[data-progress-bar]');

        if (progressText) progressText.textContent = Number(stats.progress) + '% (' + numberFormat.format(Number(stats.diperiksa)) + ' dari ' + numberFormat.format(Number(stats.bisa_diperiksa)) + ' eksemplar yang dapat diperiksa)';

        if (progressBar) progressBar.style.width = Number(stats.progress) + '%';

        const complete = page.querySelector('[data-complete-note]');

        if (complete) {

            const isComplete = Number(stats.bisa_diperiksa) > 0 && Number(stats.belum) === 0;

            complete.hidden = !isComplete;

            complete.textContent = isComplete ? 'Semua eksemplar yang dapat diperiksa sudah memiliki hasil. Laporan dapat diunduh.' : '';

        }

    }



    async function saveResult(form, result, button) {

        if (form.dataset.saving === '1') return;

        form.dataset.saving = '1';

        const buttons = Array.from(form.querySelectorAll('button[data-stock-result]'));

        const original = button.textContent;

        buttons.forEach(b => b.disabled = true);

        button.textContent = 'Menyimpan...';

        const body = new FormData(form);

        body.set('hasil_pemeriksaan', result);

        try {

            const response = await fetch(page.dataset.stockEndpoint || window.location.pathname, {

                method: 'POST', body,

                headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'},

                credentials: 'same-origin'

            });

            const raw = await response.text();

            let data;

            try { data = JSON.parse(raw); }

            catch (e) { throw new Error('Server tidak mengirim respons yang valid. Muat ulang halaman dan coba kembali.'); }

            if (!response.ok || !data.ok) throw new Error(data.message || 'Hasil pemeriksaan gagal disimpan.');



            const row = form.closest('[data-stock-row]');

            if (row) {

                row.dataset.result = result;

                const badge = row.querySelector('[data-result-badge]');

                const date = row.querySelector('[data-result-date]');

                const note = row.querySelector('[data-result-note]');

                if (badge) {

                    badge.textContent = data.hasil_label;

                    badge.className = 'stock-result-badge ' + (result === 'ditemukan' ? 'stock-badge-found' : 'stock-badge-missing');

                }

                if (date) { date.textContent = 'Diperiksa: ' + data.tanggal; date.hidden = false; }

                if (note) { note.textContent = data.catatan || ''; note.hidden = !data.catatan; }

            }

            updateStats(data.stats);

            if (row) {
                row.classList.add('stock-row-saved');
                window.setTimeout(() => row.classList.remove('stock-row-saved'), 1200);
            }

            const report = page.querySelector('[data-download-report]');

            if (report) report.hidden = false;

            const reset = page.querySelector('[data-reset-form]');

            if (reset) reset.hidden = false;

            const dateForm = page.querySelector('[data-date-form]');

            const dateLabel = page.querySelector('[data-date-label]');

            const dateText = page.querySelector('[data-date-text]');

            if (dateForm) dateForm.hidden = true;

            if (dateLabel) dateLabel.hidden = false;

            if (dateText) dateText.textContent = data.tanggal;

            showToast(data.message, false);

            const noteInput = form.querySelector('input[name="catatan"]');

            if (noteInput) noteInput.value = '';

        } catch (error) {

            showToast(error.message || 'Terjadi kesalahan.', true);

        } finally {

            form.dataset.saving = '0';

            buttons.forEach(b => b.disabled = false);

            button.textContent = original;

        }

    }



    page.addEventListener('click', event => {

        const button = event.target.closest('button[data-stock-result]');

        if (!button) return;

        const form = button.closest('[data-stock-form]');

        if (form) saveResult(form, button.dataset.stockResult, button);

    });



    const dateForm = page.querySelector('[data-date-form]');
    const dateLabel = page.querySelector('[data-date-label]');
    const changeDateButton = page.querySelector('[data-change-date]');

    if (changeDateButton && dateForm && dateLabel) {
        changeDateButton.addEventListener('click', () => {
            dateLabel.hidden = true;
            dateForm.hidden = false;
            const dateInput = dateForm.querySelector('input[type="date"]');
            if (dateInput) dateInput.focus();
        });
    }

    const resetForm = page.querySelector('.stock-reset-form');

    if (resetForm) resetForm.addEventListener('submit', event => {

        if (!confirm('Mulai pemeriksaan baru? Hasil pemeriksaan saat ini akan dihapus dari tabel stock_opname. Unduh laporan terlebih dahulu jika masih diperlukan. Data buku, eksemplar, peminjaman, dan pengembalian tidak akan dihapus.')) event.preventDefault();

    });

})();

</script>

</body>

</html>
