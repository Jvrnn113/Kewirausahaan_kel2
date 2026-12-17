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

$jenisUsahaOptions = [
    'Kedai Minuman & Kopi',
    'Warung Makan & Kuliner',
    'Bakery & Kue',
    'Toko Kelontong / Retail',
    'Lainnya',
];

$errors = [];
$old = [
    'nama' => '',
    'nama_kedai' => '',
    'kategori_usaha' => 'Kedai Minuman & Kopi',
    'kategori_usaha_lainnya' => '',
    'no_whatsapp' => '',
    'email' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $old['nama'] = trim((string)($_POST['nama'] ?? ''));
    $old['nama_kedai'] = trim((string)($_POST['nama_kedai'] ?? ''));
    $old['kategori_usaha'] = trim((string)($_POST['kategori_usaha'] ?? ''));
    $old['kategori_usaha_lainnya'] = trim((string)($_POST['kategori_usaha_lainnya'] ?? ''));
    $old['no_whatsapp'] = trim((string)($_POST['no_whatsapp'] ?? ''));
    $old['email'] = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['password_confirm'] ?? '');

    if ($old['nama'] === '' || mb_strlen($old['nama']) < 2) {
        $errors['nama'] = 'Nama pemilik minimal 2 karakter.';
    }
    if ($old['nama_kedai'] === '' || mb_strlen($old['nama_kedai']) < 2) {
        $errors['nama_kedai'] = 'Nama kedai / UMKM wajib diisi.';
    }

    $finalKategoriUsaha = $old['kategori_usaha'];
    if ($old['kategori_usaha'] === '' || !in_array($old['kategori_usaha'], $jenisUsahaOptions, true)) {
        $errors['kategori_usaha'] = 'Pilih jenis usaha kedai Anda.';
    } elseif ($old['kategori_usaha'] === 'Lainnya') {
        if ($old['kategori_usaha_lainnya'] === '' || mb_strlen($old['kategori_usaha_lainnya']) < 2) {
            $errors['kategori_usaha_lainnya'] = 'Masukkan nama jenis toko Anda minimal 2 karakter.';
        } elseif (mb_strlen($old['kategori_usaha_lainnya']) > 100) {
            $errors['kategori_usaha_lainnya'] = 'Nama jenis toko maksimal 100 karakter.';
        } else {
            $finalKategoriUsaha = $old['kategori_usaha_lainnya'];
        }
    }
    if ($old['email'] === '' || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Masukkan alamat email yang valid.';
    }
    if (mb_strlen($password) < 8) {
        $errors['password'] = 'Kata sandi minimal 8 karakter.';
    }
    if ($password !== $confirm) {
        $errors['password_confirm'] = 'Konfirmasi kata sandi tidak cocok.';
    }

    if (empty($errors)) {
        $chk = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $chk->execute([':email' => $old['email']]);
        if ($chk->fetch()) {
            $errors['email'] = 'Email ini sudah terdaftar. Silakan gunakan tab Masuk atau email lain.';
        }
    }

    if (empty($errors)) {
        $pdo->beginTransaction();
        try {
            $insUser = $pdo->prepare(
                'INSERT INTO users (nama, email, password_hash, peran) VALUES (:nama, :email, :hash, :peran)'
            );
            $insUser->execute([
                ':nama' => $old['nama'],
                ':email' => $old['email'],
                ':hash' => password_hash($password, PASSWORD_DEFAULT),
                ':peran' => 'Pemilik Kedai',
            ]);
            $userId = (int)$pdo->lastInsertId();

            $insKedai = $pdo->prepare(
                'INSERT INTO kedai (user_id, nama_kedai, kategori_usaha, no_whatsapp, alamat, saldo_awal)
                 VALUES (:uid, :nk, :ku, :wa, :al, 0)'
            );
            $insKedai->execute([
                ':uid' => $userId,
                ':nk' => $old['nama_kedai'],
                ':ku' => $finalKategoriUsaha,
                ':wa' => $old['no_whatsapp'],
                ':al' => '',
            ]);
            $kedaiId = (int)$pdo->lastInsertId();

            $today = date('Y-m-d');
            $trialEnd = date('Y-m-d', strtotime($today . ' +' . TRIAL_DAYS . ' days'));
            $insSub = $pdo->prepare(
                "INSERT INTO langganan (kedai_id, nama_paket, harga_bulanan, status, is_trial, mulai_tanggal, berlaku_sampai)
                 VALUES (:kid, :np, :hb, 'aktif', 1, :ml, :sp)"
            );
            $insSub->execute([
                ':kid' => $kedaiId,
                ':np' => TRIAL_PLAN_NAME,
                ':hb' => SUBSCRIPTION_PRICE,
                ':ml' => $today,
                ':sp' => $trialEnd,
            ]);

            ensure_kedai_templates($pdo, $kedaiId);

            $pdo->commit();

            session_regenerate_id(true);
            $_SESSION['user_id'] = $userId;
            $_SESSION['kedai_id'] = $kedaiId;
            set_flash('success', 'Selamat datang! Akun ' . $old['nama_kedai'] . ' otomatis mendapat Trial Gratis 1 Bulan (aktif s.d. ' . format_tgl_panjang($trialEnd) . ').');
            header('Location: dashboard.php');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors['form'] = 'Terjadi kendala saat menyimpan pendaftaran. Silakan coba lagi.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Daftar Akun &amp; Kedai Baru - NetTable</title>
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
      <h1 class="auth-h1">Daftarkan akun dan identitas kedai Anda</h1>
      <p class="card-sub" style="font-size:14px;margin-bottom:20px;">
        Satu akun pemilik terhubung langsung ke satu ruang data kedai UMKM sendiri beserta status paket langganannya.
      </p>
      <div class="solid-card" style="background:var(--bg-sidebar);padding:16px;">
        <div style="font-size:12px;font-weight:700;margin-bottom:6px;">Alur Pendaftaran Sistem:</div>
        <div style="font-size:13px;color:var(--ink-sub);">
          1. Buat akun pemilik dan profil kedai, 2. Otomatis aktif Trial Gratis 1 Bulan penuh, 3. Lanjut langganan Rp 15.000/bulan setelah masa trial selesai.
        </div>
      </div>
    </div>

    <div class="brand-sub">Sudah punya akun? Pilih tab Masuk pada formulir di samping.</div>
  </section>

  <main class="auth-right">
    <div class="mist-layer" aria-hidden="true"></div>
    <div class="glass-card auth-card" style="max-width:560px;">
      <div class="auth-card-top">
        <div class="brand-row mobile-only-cta">
          <span class="logo-mark" aria-hidden="true">N</span>
          <span class="brand-title" style="font-size:17px;">NetTable: Daftar Kedai</span>
        </div>
        <?= render_theme_toggle('register.php', true) ?>
      </div>

      <div class="seg-tabs" role="tablist" aria-label="Pilih mode autentikasi" style="margin-bottom:18px;">
        <a href="login.php" class="seg-tab" role="tab" aria-selected="false">Masuk</a>
        <a href="register.php" class="seg-tab is-active" role="tab" aria-selected="true">Daftar Kedai Baru</a>
      </div>

      <?php if (!empty($errors['form'])): ?>
        <div class="flash flash-error" style="margin-bottom:14px;" role="alert">
          <?= svg_icon('alert', 16) ?>
          <span><?= e($errors['form']) ?></span>
        </div>
      <?php endif; ?>

      <form method="post" action="register.php" class="form-stack" novalidate>
        <?= csrf_field() ?>

        <div class="form-grid-2">
          <div class="field">
            <label for="nama">Nama Pemilik</label>
            <input id="nama" name="nama" type="text" class="input<?= !empty($errors['nama']) ? ' is-error' : '' ?>"
                   value="<?= e($old['nama']) ?>" placeholder="Nama lengkap Anda" required>
            <?php if (!empty($errors['nama'])): ?><p class="field-error"><?= e($errors['nama']) ?></p><?php endif; ?>
          </div>

          <div class="field">
            <label for="nama_kedai">Nama Kedai / UMKM</label>
            <input id="nama_kedai" name="nama_kedai" type="text" class="input<?= !empty($errors['nama_kedai']) ? ' is-error' : '' ?>"
                   value="<?= e($old['nama_kedai']) ?>" placeholder="Contoh: Warung Kopi Jaya" required>
            <?php if (!empty($errors['nama_kedai'])): ?><p class="field-error"><?= e($errors['nama_kedai']) ?></p><?php endif; ?>
          </div>
        </div>

        <div class="shop-type-group form-stack">
          <div class="form-grid-2">
            <div class="field">
              <label for="kategori_usaha">Jenis Usaha</label>
              <select id="kategori_usaha" name="kategori_usaha" class="select<?= !empty($errors['kategori_usaha']) ? ' is-error' : '' ?>">
                <?php foreach ($jenisUsahaOptions as $opt): ?>
                  <option value="<?= e($opt) ?>"<?= $old['kategori_usaha'] === $opt ? ' selected' : '' ?>><?= e($opt) ?></option>
                <?php endforeach; ?>
              </select>
              <?php if (!empty($errors['kategori_usaha'])): ?><p class="field-error"><?= e($errors['kategori_usaha']) ?></p><?php endif; ?>
            </div>

            <div class="field">
              <label for="no_whatsapp">No. WhatsApp Usaha</label>
              <input id="no_whatsapp" name="no_whatsapp" type="text" class="input"
                     value="<?= e($old['no_whatsapp']) ?>" placeholder="08xxxxxxxxxx">
            </div>
          </div>

          <?php $showCustomJenis = ($old['kategori_usaha'] === 'Lainnya' || !empty($errors['kategori_usaha_lainnya'])); ?>
          <div class="field custom-shop-type<?= $showCustomJenis ? ' is-visible' : '' ?>">
            <div class="field-label-row">
              <label for="kategori_usaha_lainnya">Nama Jenis Toko / Usaha</label>
              <span class="field-hint">Isi jika memilih Lainnya</span>
            </div>
            <input id="kategori_usaha_lainnya" name="kategori_usaha_lainnya" type="text"
                   class="input<?= !empty($errors['kategori_usaha_lainnya']) ? ' is-error' : '' ?>"
                   value="<?= e($old['kategori_usaha_lainnya']) ?>" placeholder="Contoh: Laundry Kiloan, Barbershop, Toko Baju">
            <?php if (!empty($errors['kategori_usaha_lainnya'])): ?><p class="field-error"><?= e($errors['kategori_usaha_lainnya']) ?></p><?php endif; ?>
          </div>
        </div>

        <div class="field">
          <label for="email">Email Login</label>
          <input id="email" name="email" type="email" class="input<?= !empty($errors['email']) ? ' is-error' : '' ?>"
                 value="<?= e($old['email']) ?>" placeholder="email@kedaianda.id" autocomplete="email" required>
          <?php if (!empty($errors['email'])): ?><p class="field-error"><?= e($errors['email']) ?></p><?php endif; ?>
        </div>

        <div class="form-grid-2">
          <div class="field">
            <label for="password">Kata Sandi</label>
            <input id="password" name="password" type="password" class="input<?= !empty($errors['password']) ? ' is-error' : '' ?>"
                   placeholder="Minimal 8 karakter" autocomplete="new-password" required>
            <?php if (!empty($errors['password'])): ?><p class="field-error"><?= e($errors['password']) ?></p><?php endif; ?>
          </div>

          <div class="field">
            <label for="password_confirm">Ulangi Kata Sandi</label>
            <input id="password_confirm" name="password_confirm" type="password" class="input<?= !empty($errors['password_confirm']) ? ' is-error' : '' ?>"
                   placeholder="Ketik ulang kata sandi" autocomplete="new-password" required>
            <?php if (!empty($errors['password_confirm'])): ?><p class="field-error"><?= e($errors['password_confirm']) ?></p><?php endif; ?>
          </div>
        </div>

        <button type="submit" class="btn btn-primary btn-block">Daftar &amp; Lanjut Pilih Paket Langganan</button>
      </form>
    </div>
  </main>
</div>
</body>
</html>
