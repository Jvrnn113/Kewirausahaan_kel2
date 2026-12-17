<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/layout.php';

require_login();
$pdo = get_db();
$ctx = get_account_context($pdo);
if (!$ctx) {
    header('Location: login.php');
    exit;
}

$errors = [];
$kedaiForm = [
    'nama_kedai' => (string)$ctx['nama_kedai'],
    'kategori_usaha' => (string)$ctx['kategori_usaha'],
    'no_whatsapp' => (string)$ctx['no_whatsapp'],
    'alamat' => (string)($ctx['alamat'] ?? ''),
    'saldo_awal' => (string)$ctx['saldo_awal'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_kedai') {
        $kedaiForm['nama_kedai'] = trim((string)($_POST['nama_kedai'] ?? ''));
        $kedaiForm['kategori_usaha'] = trim((string)($_POST['kategori_usaha'] ?? ''));
        $kedaiForm['no_whatsapp'] = trim((string)($_POST['no_whatsapp'] ?? ''));
        $kedaiForm['alamat'] = trim((string)($_POST['alamat'] ?? ''));
        $kedaiForm['saldo_awal'] = trim((string)($_POST['saldo_awal'] ?? '0'));

        if ($kedaiForm['nama_kedai'] === '') {
            $errors['nama_kedai'] = 'Nama kedai wajib diisi.';
        }
        if ($kedaiForm['kategori_usaha'] === '') {
            $errors['kategori_usaha'] = 'Jenis / kategori usaha wajib diisi.';
        } elseif (mb_strlen($kedaiForm['kategori_usaha']) > 100) {
            $errors['kategori_usaha'] = 'Jenis usaha maksimal 100 karakter.';
        }
        $saldoParsed = parse_nominal($kedaiForm['saldo_awal']);
        if ($saldoParsed === null || $saldoParsed < 0) {
            $errors['saldo_awal'] = 'Saldo awal harus angka 0 atau lebih.';
        }

        if (empty($errors)) {
            $upd = $pdo->prepare(
                'UPDATE kedai
                 SET nama_kedai = :nk, kategori_usaha = :ku, no_whatsapp = :wa, alamat = :al, saldo_awal = :sa
                 WHERE id = :kid AND user_id = :uid'
            );
            $upd->execute([
                ':nk' => $kedaiForm['nama_kedai'],
                ':ku' => $kedaiForm['kategori_usaha'],
                ':wa' => $kedaiForm['no_whatsapp'],
                ':al' => $kedaiForm['alamat'],
                ':sa' => $saldoParsed,
                ':kid' => (int)$ctx['kedai_id'],
                ':uid' => (int)$ctx['user_id'],
            ]);
            set_flash('success', 'Identitas kedai berhasil diperbarui.');
            header('Location: profil.php');
            exit;
        }
    } elseif ($action === 'change_password') {
        $pwLama = (string)($_POST['password_lama'] ?? '');
        $pwBaru = (string)($_POST['password_baru'] ?? '');
        $pwKonf = (string)($_POST['password_konfirmasi'] ?? '');

        $uStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :uid LIMIT 1');
        $uStmt->execute([':uid' => (int)$ctx['user_id']]);
        $uRow = $uStmt->fetch();

        if (!$uRow || !password_verify($pwLama, (string)$uRow['password_hash'])) {
            $errors['password_lama'] = 'Kata sandi saat ini tidak cocok.';
        }
        if (mb_strlen($pwBaru) < 8) {
            $errors['password_baru'] = 'Kata sandi baru minimal 8 karakter.';
        }
        if ($pwBaru !== $pwKonf) {
            $errors['password_konfirmasi'] = 'Konfirmasi kata sandi baru tidak cocok.';
        }

        if (empty($errors)) {
            $updPw = $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = :uid');
            $updPw->execute([
                ':h' => password_hash($pwBaru, PASSWORD_DEFAULT),
                ':uid' => (int)$ctx['user_id'],
            ]);
            set_flash('success', 'Kata sandi akun berhasil diubah.');
            header('Location: profil.php');
            exit;
        }
    }
}

$initial = strtoupper(substr(trim((string)$ctx['nama_pemilik']), 0, 1)) ?: 'U';
$openPasswordModal = isset($_GET['ubah_sandi'])
    || !empty($errors['password_lama'])
    || !empty($errors['password_baru'])
    || !empty($errors['password_konfirmasi']);
$openEditKedaiModal = isset($_GET['edit_kedai'])
    || !empty($errors['nama_kedai'])
    || !empty($errors['kategori_usaha'])
    || !empty($errors['saldo_awal']);

render_layout_start('Profil Akun & Identitas Kedai', 'profil', $ctx);
?>

<div class="grid-2-cols" style="align-items:start;">
  <!-- Kiri: Profil Akun, Tombol Ubah Sandi (Modal), & Logout -->
  <section class="glass-card form-stack">
    <div style="display:flex;align-items:center;gap:14px;">
      <span class="avatar-lg" aria-hidden="true"><?= e($initial) ?></span>
      <div>
        <h2 class="card-title" style="font-size:17px;"><?= e($ctx['nama_pemilik']) ?></h2>
        <div style="font-size:13px;color:var(--ink-sub);"><?= e($ctx['email']) ?></div>
        <div style="font-size:12px;color:var(--ink-sub);"><?= e($ctx['peran']) ?></div>
      </div>
    </div>

    <div class="kv-list" style="padding-top:6px;border-top:1px solid var(--border);">
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Kedai Terhubung</span>
        <strong><?= e($ctx['nama_kedai']) ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Jenis Usaha</span>
        <strong><?= e($ctx['kategori_usaha']) ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Status Langganan</span>
        <span class="badge <?= $ctx['sub_active'] ? 'badge-emerald' : 'badge-crimson' ?>">
          <?= !empty($ctx['is_trial']) ? 'Trial Gratis 1 Bulan' : ($ctx['sub_active'] ? 'Akun Premium Aktif' : 'Belum Aktif') ?>
        </span>
      </div>
    </div>

    <div style="display:flex;flex-direction:column;gap:10px;padding-top:6px;border-top:1px solid var(--border);">
      <a href="#modal-ubah-sandi" class="btn btn-secondary btn-block">
        <?= svg_icon('lock', 15) ?>
        <span>Ubah Kata Sandi</span>
      </a>

      <form method="post" action="logout.php">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-danger btn-block">
          <?= svg_icon('logout', 15) ?>
          <span>Keluar dari Akun (Logout)</span>
        </button>
      </form>
    </div>
  </section>

  <!-- Kanan: Ringkasan Identitas Kedai / UMKM (Baca Saja + Tombol Edit Pop-up) -->
  <section class="solid-card form-stack">
    <div>
      <h2 class="card-title" style="font-size:17px;">Identitas Kedai / UMKM</h2>
      <p class="card-sub">Informasi ini tampil pada kop laporan dan invoice langganan kedai Anda.</p>
    </div>

    <div class="kv-list">
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Nama Kedai / Usaha</span>
        <strong><?= e($ctx['nama_kedai']) ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Jenis / Kategori Usaha</span>
        <strong><?= e($ctx['kategori_usaha']) ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">No. WhatsApp Kedai</span>
        <strong class="tnum"><?= $ctx['no_whatsapp'] !== '' ? e($ctx['no_whatsapp']) : 'Belum diisi' ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Alamat Lengkap Usaha</span>
        <strong><?= !empty($ctx['alamat']) ? e($ctx['alamat']) : 'Belum diisi' ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Saldo Kas Awal Periode</span>
        <strong class="tnum"><?= e(format_rp((int)$ctx['saldo_awal'])) ?></strong>
      </div>
    </div>

    <a href="#modal-edit-kedai" class="btn btn-primary btn-block">
      <?= svg_icon('edit', 15) ?>
      <span>Edit Identitas Kedai</span>
    </a>
  </section>
</div>

<!-- Pop-up Modal Edit Identitas Kedai / UMKM -->
<div id="modal-edit-kedai"
     class="modal-backdrop<?= $openEditKedaiModal ? ' is-open' : '' ?>"
     role="dialog"
     aria-modal="true"
     aria-labelledby="modal-edit-kedai-title">
  <a href="profil.php" class="modal-overlay-close" aria-label="Tutup jendela edit identitas kedai"></a>
  <div class="glass-card modal-dialog modal-dialog-wide form-stack">
    <div class="modal-header">
      <div style="display:flex;align-items:center;gap:10px;">
        <span class="empty-circle" style="width:38px;height:38px;flex-shrink:0;"><?= svg_icon('store', 17) ?></span>
        <div>
          <h2 id="modal-edit-kedai-title" class="card-title" style="font-size:17px;">Edit Identitas Kedai / UMKM</h2>
          <p class="card-sub" style="margin-top:2px;">Perbarui profil kedai yang tampil pada laporan dan invoice.</p>
        </div>
      </div>
      <a href="profil.php" class="modal-close-btn" aria-label="Tutup">&times;</a>
    </div>

    <form method="post" action="profil.php" class="form-stack" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_kedai">

      <div class="field">
        <label for="nama_kedai">Nama Kedai / Usaha</label>
        <input id="nama_kedai" name="nama_kedai" type="text"
               class="input<?= !empty($errors['nama_kedai']) ? ' is-error' : '' ?>"
               value="<?= e($kedaiForm['nama_kedai']) ?>" required>
        <?php if (!empty($errors['nama_kedai'])): ?><p class="field-error"><?= e($errors['nama_kedai']) ?></p><?php endif; ?>
      </div>

      <div class="form-grid-2">
        <div class="field">
          <label for="kategori_usaha">Jenis / Kategori Usaha</label>
          <input id="kategori_usaha" name="kategori_usaha" type="text"
                 class="input<?= !empty($errors['kategori_usaha']) ? ' is-error' : '' ?>"
                 value="<?= e($kedaiForm['kategori_usaha']) ?>">
          <?php if (!empty($errors['kategori_usaha'])): ?><p class="field-error"><?= e($errors['kategori_usaha']) ?></p><?php endif; ?>
        </div>

        <div class="field">
          <label for="no_whatsapp">No. WhatsApp Kedai</label>
          <input id="no_whatsapp" name="no_whatsapp" type="text" class="input" value="<?= e($kedaiForm['no_whatsapp']) ?>" placeholder="08xxxxxxxxxx">
        </div>
      </div>

      <div class="field">
        <label for="alamat">Alamat Lengkap Usaha</label>
        <textarea id="alamat" name="alamat" class="textarea" placeholder="Alamat lengkap kedai..."><?= e($kedaiForm['alamat']) ?></textarea>
      </div>

      <div class="field">
        <label for="saldo_awal">Saldo Kas Awal Periode (Rp)</label>
        <input id="saldo_awal" name="saldo_awal" type="text" inputmode="numeric"
               class="input tnum<?= !empty($errors['saldo_awal']) ? ' is-error' : '' ?>"
               value="<?= e($kedaiForm['saldo_awal']) ?>">
        <?php if (!empty($errors['saldo_awal'])): ?><p class="field-error"><?= e($errors['saldo_awal']) ?></p><?php endif; ?>
      </div>

      <div class="modal-actions">
        <a href="profil.php" class="btn btn-secondary">Batal</a>
        <button type="submit" class="btn btn-primary">
          <?= svg_icon('check', 15) ?>
          <span>Simpan Identitas Kedai</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Pop-up Ubah Kata Sandi (CSS :target & validasi server) -->
<div id="modal-ubah-sandi"
     class="modal-backdrop<?= $openPasswordModal ? ' is-open' : '' ?>"
     role="dialog"
     aria-modal="true"
     aria-labelledby="modal-ubah-sandi-title">
  <a href="profil.php" class="modal-overlay-close" aria-label="Tutup jendela ubah kata sandi"></a>
  <div class="glass-card modal-dialog form-stack">
    <div class="modal-header">
      <div style="display:flex;align-items:center;gap:10px;">
        <span class="empty-circle" style="width:38px;height:38px;flex-shrink:0;"><?= svg_icon('lock', 17) ?></span>
        <div>
          <h2 id="modal-ubah-sandi-title" class="card-title" style="font-size:17px;">Ubah Kata Sandi</h2>
          <p class="card-sub" style="margin-top:2px;">Akun: <?= e($ctx['email']) ?></p>
        </div>
      </div>
      <a href="profil.php" class="modal-close-btn" aria-label="Tutup">&times;</a>
    </div>

    <form method="post" action="profil.php" class="form-stack" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="change_password">

      <div class="field">
        <label for="password_lama">Kata Sandi Saat Ini</label>
        <input id="password_lama" name="password_lama" type="password"
               class="input<?= !empty($errors['password_lama']) ? ' is-error' : '' ?>"
               placeholder="Masukkan kata sandi saat ini" autocomplete="current-password" required>
        <?php if (!empty($errors['password_lama'])): ?><p class="field-error"><?= e($errors['password_lama']) ?></p><?php endif; ?>
      </div>

      <div class="field">
        <label for="password_baru">Kata Sandi Baru</label>
        <input id="password_baru" name="password_baru" type="password"
               class="input<?= !empty($errors['password_baru']) ? ' is-error' : '' ?>"
               placeholder="Minimal 8 karakter" autocomplete="new-password" required>
        <?php if (!empty($errors['password_baru'])): ?><p class="field-error"><?= e($errors['password_baru']) ?></p><?php endif; ?>
      </div>

      <div class="field">
        <label for="password_konfirmasi">Ulangi Kata Sandi Baru</label>
        <input id="password_konfirmasi" name="password_konfirmasi" type="password"
               class="input<?= !empty($errors['password_konfirmasi']) ? ' is-error' : '' ?>"
               placeholder="Ketik ulang kata sandi baru" autocomplete="new-password" required>
        <?php if (!empty($errors['password_konfirmasi'])): ?><p class="field-error"><?= e($errors['password_konfirmasi']) ?></p><?php endif; ?>
      </div>

      <div class="modal-actions">
        <a href="profil.php" class="btn btn-secondary">Batal</a>
        <button type="submit" class="btn btn-primary">
          <?= svg_icon('check', 15) ?>
          <span>Simpan Kata Sandi</span>
        </button>
      </div>
    </form>
  </div>
</div>

<?php render_layout_end('profil', $ctx); ?>
