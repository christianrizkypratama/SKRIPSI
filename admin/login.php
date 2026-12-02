
<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/koneksi.php';

// Jika sudah login, arahkan ke dashboard
if (!empty($_SESSION['admin_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$usernameValue = '';

// Membuat token CSRF
if (
    empty($_SESSION['csrf_login']) ||
    !is_string($_SESSION['csrf_login'])
) {
    $_SESSION['csrf_login'] = bin2hex(random_bytes(32));
}

// Proses login
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tokenInput = $_POST['csrf_token'] ?? '';
    $usernameInput = $_POST['username'] ?? '';
    $passwordInput = $_POST['password'] ?? '';

    $username = is_string($usernameInput)
        ? trim($usernameInput)
        : '';

    $password = is_string($passwordInput)
        ? $passwordInput
        : '';

    $usernameValue = $username;

    // Validasi CSRF
    if (
        !is_string($tokenInput) ||
        !hash_equals($_SESSION['csrf_login'], $tokenInput)
    ) {
        $error = 'Sesi tidak valid. Silakan muat ulang halaman.';

    } elseif ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';

    } else {

        // Mengambil data admin
        $stmt = $pdo->prepare(
            "SELECT
                id_admin,
                nama_admin,
                username,
                `password`
             FROM admin
             WHERE username = ?
             LIMIT 1"
        );

        $stmt->execute([$username]);

        $admin = $stmt->fetch(PDO::FETCH_ASSOC);

        // Verifikasi password
        if (
            $admin &&
            isset($admin['password']) &&
            password_verify($password, $admin['password'])
        ) {

            // Regenerasi session ID
            session_regenerate_id(true);

            $_SESSION['admin_id'] = (int) $admin['id_admin'];
            $_SESSION['admin_name'] = $admin['nama_admin'];

            // Menghapus token lama
            unset($_SESSION['csrf_login']);

            header('Location: dashboard.php');
            exit;

        } else {
            $error = 'Username atau password salah.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <meta
        name="description"
        content="Login Admin Perpustakaan SMPN 1 Trangkil"
    >

    <title>Login Admin | Perpustakaan SMPN 1 Trangkil</title>

    <link
        rel="stylesheet"
        href="../assets/css/login.css?v=20261130-3"
    >
</head>

<body class="login-page">

<main class="login-container">

    <section class="login-card">

        <!-- LOGO PERPUSTAKAAN -->
        <div class="login-brand">

            <img
                src="../assets/images/logo-perpustakaan.png"
                alt="Logo Perpustakaan SMPN 1 Trangkil"
                class="login-logo"
            >

            <h2>Perpustakaan</h2>

            <p>SMPN 1 Trangkil</p>

        </div>


        <!-- JUDUL LOGIN -->
        <div class="login-heading">

            <span class="login-eyebrow">
                PORTAL ADMINISTRASI
            </span>

            <h1>Login Admin/Petugas</h1>

            <p>
                Silakan masuk menggunakan akun
                yang telah terdaftar.
            </p>

        </div>


        <!-- NOTIFIKASI ERROR -->
        <?php if ($error !== ''): ?>

            <div class="login-alert" role="alert">

                <span class="alert-icon">!</span>

                <span>
                    <?= htmlspecialchars(
                        $error,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>

            </div>

        <?php endif; ?>


        <!-- FORM LOGIN -->
        <form method="POST" class="login-form">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(
                    $_SESSION['csrf_login'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
            >

            <!-- USERNAME -->
            <div class="form-group">

                <label for="username">
                    Username
                </label>

                <input
                    type="text"
                    id="username"
                    name="username"
                    class="form-control"
                    placeholder="Masukkan username"
                    value="<?= htmlspecialchars(
                        $usernameValue,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    autocomplete="username"
                    autocapitalize="none"
                    maxlength="50"
                    required
                >

            </div>


            <!-- PASSWORD -->
            <div class="form-group">

                <label for="password">
                    Password
                </label>

                <div class="password-wrapper">

                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-control"
                        placeholder="Masukkan password"
                        autocomplete="current-password"
                        required
                    >

                    <button
                        type="button"
                        class="toggle-password"
                        id="togglePassword"
                        aria-label="Tampilkan password"
                    >
                        Lihat
                    </button>

                </div>

            </div>


            <!-- TOMBOL LOGIN -->
            <button type="submit" class="login-button">

                <span>Masuk ke Dashboard</span>

            </button>

        </form>


        <!-- KETERANGAN -->
        <div class="login-note">

            <span class="note-dot"></span>

            Halaman khusus Admin/Petugas perpustakaan.

        </div>

    </section>


    <!-- FOOTER -->
    <footer class="login-footer">

        © <?= date('Y') ?> SMPN 1 Trangkil
        <span>·</span>
        Perpustakaan Sekolah

    </footer>

</main>


<script>
document.addEventListener('DOMContentLoaded', function () {

    const passwordInput = document.getElementById('password');
    const toggleButton = document.getElementById('togglePassword');

    toggleButton.addEventListener('click', function () {

        const isPassword = passwordInput.type === 'password';

        passwordInput.type = isPassword ? 'text' : 'password';

        toggleButton.textContent = isPassword
            ? 'Sembunyikan'
            : 'Lihat';

        toggleButton.setAttribute(
            'aria-label',
            isPassword ? 'Sembunyikan password' : 'Tampilkan password'
        );

    });

});
</script>

</body>
</html>
