<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$pdo = get_db();
if (is_logged_in()) {
    $ctx = get_account_context($pdo);
    if ($ctx) {
        header('Location: ' . ($ctx['sub_active'] ? 'dashboard.php' : 'langganan.php'));
        exit;
    }
}

$errors = [];
$oldEmail = '';
$flash = pop_flash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $oldEmail = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($oldEmail === '' || !filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Masukkan alamat email pemilik yang valid.';
    }
    if ($password === '') {
        $errors['password'] = 'Kata sandi wajib diisi.';
    }

    if (empty($errors)) {
        $stmt = $pdo->prepare(
            'SELECT u.id AS user_id, u.password_hash, k.id AS kedai_id
             FROM users u
             INNER JOIN kedai k ON k.user_id = u.id
             WHERE u.email = :email
             LIMIT 1'
        );
        $stmt->execute([':email' => $oldEmail]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, (string)$row['password_hash'])) {
            $errors['form'] = 'Email atau kata sandi tidak cocok. Periksa kembali lalu coba masuk lagi.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$row['user_id'];
            $_SESSION['kedai_id'] = (int)$row['kedai_id'];
            $ctx = get_account_context($pdo);
            if ($ctx && $ctx['sub_active']) {
                set_flash('success', 'Selamat datang kembali di ' . $ctx['nama_kedai'] . '.');
                header('Location: dashboard.php');
            } else {
                header('Location: langganan.php');
            }
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Masuk ke Akun Kedai - NetTable</title>
  <link rel="stylesheet" href="<?= e(style_href()) ?>">
</head>
<body<?= theme_body_attr() ?>>
<div class="auth-shell">
  <section class="auth-left">
    <div>
      <div class="brand-row">
        <span class="logo-mark" aria-hidden="true">N</span>
        <span class="brand-title" style="font-size:18px;">NetTable</span>
      </div>
    </div>

    <div>
      <h1 class="auth-h1">Catatan kas, bahan rusak, dan biaya receh kedai dalam satu tempat.</h1>
      <p class="card-sub" style="font-size:14px;margin-bottom:20px;">
        Dirancang untuk pemilik UMKM yang butuh tahu sisa kas bersih dan kebocoran bahan baku setiap hari. Setiap akun terhubung ke data kedainya sendiri.
      </p>
      <ul class="check-list">
        <li><span class="ico-em"><?= svg_icon('check', 16) ?></span><span>Catat pemasukan dan pengeluaran dengan validasi nominal otomatis.</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 16) ?></span><span>Hitung total kerugian bahan busuk dan biaya receh (es batu, galon, bensin).</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 16) ?></span><span>Coba gratis 1 bulan penuh saat daftar, lalu lanjut langganan Rp 15.000/bulan.</span></li>
      </ul>
    </div>

    <div aria-hidden="true"></div>
  </section>

  <main class="auth-right">
    <div class="mist-layer" aria-hidden="true"></div>
    <div class="glass-card auth-card">
      <div class="auth-card-top">
        <div class="brand-row mobile-only-cta">
          <span class="logo-mark" aria-hidden="true">N</span>
          <span class="brand-title" style="font-size:17px;">NetTable</span>
        </div>
        <?= render_theme_toggle('login.php', true) ?>
      </div>

      <div class="seg-tabs" role="tablist" aria-label="Pilih mode autentikasi" style="margin-bottom:18px;">
        <a href="login.php" class="seg-tab is-active" role="tab" aria-selected="true">Masuk</a>
        <a href="register.php" class="seg-tab" role="tab" aria-selected="false">Daftar Kedai</a>
      </div>

      <h2 class="card-title" style="font-size:20px;margin-bottom:14px;">Masuk ke Akun Kedai</h2>

      <?php if ($flash): ?>
        <div class="flash <?= $flash['type'] === 'success' ? 'flash-success' : 'flash-error' ?>" style="margin-bottom:14px;">
          <?= svg_icon($flash['type'] === 'success' ? 'check' : 'alert', 16) ?>
          <span><?= e($flash['message']) ?></span>
        </div>
      <?php endif; ?>

      <?php if (!empty($errors['form'])): ?>
        <div class="flash flash-error" style="margin-bottom:14px;" role="alert">
          <?= svg_icon('alert', 16) ?>
          <span><?= e($errors['form']) ?></span>
        </div>
      <?php endif; ?>

      <form method="post" action="login.php" class="form-stack" novalidate>
        <?= csrf_field() ?>

        <div class="field">
          <label for="email">Email Pemilik</label>
          <input id="email" name="email" type="email" class="input<?= !empty($errors['email']) ? ' is-error' : '' ?>"
                 value="<?= e($oldEmail) ?>" placeholder="email@kedaianda.id" autocomplete="email" required>
          <?php if (!empty($errors['email'])): ?>
            <p class="field-error"><?= e($errors['email']) ?></p>
          <?php endif; ?>
        </div>

        <div class="field">
          <label for="password">Kata Sandi</label>
          <input id="password" name="password" type="password" class="input<?= !empty($errors['password']) ? ' is-error' : '' ?>"
                 placeholder="Minimal 8 karakter" autocomplete="current-password" required>
          <?php if (!empty($errors['password'])): ?>
            <p class="field-error"><?= e($errors['password']) ?></p>
          <?php endif; ?>
        </div>

        <div class="flash flash-success" style="font-size:12px;font-weight:500;">
          <?= svg_icon('lock', 15) ?>
          <span>Akun tanpa langganan aktif akan diarahkan ke halaman aktivasi paket Rp 15.000/bulan terlebih dahulu.</span>
        </div>

        <button type="submit" class="btn btn-primary btn-block">Masuk ke Dashboard Kedai</button>
      </form>
    </div>
  </main>
</div>
</body>
</html>
