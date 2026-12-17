<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/layout.php';

$pdo = get_db();
$ctx = require_active_subscription($pdo);
$kid = (int)$ctx['kedai_id'];

ensure_kedai_templates($pdo, $kid);

$errors = [];
$form = [
    'id' => 0,
    'tipe' => 'pemasukan',
    'nama_kategori' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'delete') {
        $delId = (int)($_POST['id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $findStmt = $pdo->prepare(
                'SELECT id, tipe, nama_kategori FROM kategori_transaksi WHERE id = :id AND kedai_id = :kid LIMIT 1 FOR UPDATE'
            );
            $findStmt->execute([':id' => $delId, ':kid' => $kid]);
            $delCat = $findStmt->fetch();

            if (!$delCat) {
                $pdo->rollBack();
                set_flash('error', 'Kategori tidak ditemukan pada akun kedai Anda.');
                header('Location: kategori.php');
                exit;
            }

            $delTx = $pdo->prepare(
                'DELETE FROM transaksi WHERE kedai_id = :kid AND tipe = :tp AND kategori = :kat'
            );
            $delTx->execute([
                ':kid' => $kid,
                ':tp' => $delCat['tipe'],
                ':kat' => $delCat['nama_kategori'],
            ]);
            $deletedTxCount = $delTx->rowCount();

            $stmt = $pdo->prepare('DELETE FROM kategori_transaksi WHERE id = :id AND kedai_id = :kid');
            $stmt->execute([':id' => $delId, ':kid' => $kid]);

            $pdo->commit();
            if ($deletedTxCount > 0) {
                set_flash(
                    'success',
                    'Kategori "' . $delCat['nama_kategori'] . '" beserta ' . $deletedTxCount . ' transaksi di dalamnya berhasil dihapus.'
                );
            } else {
                set_flash('success', 'Kategori "' . $delCat['nama_kategori'] . '" berhasil dihapus dari daftar kedai.');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'Gagal menghapus kategori. Silakan coba lagi.');
        }
        header('Location: kategori.php');
        exit;
    } elseif ($action === 'restore_templates') {
        $insKat = $pdo->prepare(
            'INSERT IGNORE INTO kategori_transaksi (kedai_id, tipe, nama_kategori, is_template)
             VALUES (:kid, :tp, :nm, 1)'
        );
        $added = 0;
        foreach (kategori_pemasukan_default() as $nm) {
            $insKat->execute([':kid' => $kid, ':tp' => 'pemasukan', ':nm' => $nm]);
            $added += $insKat->rowCount();
        }
        foreach (kategori_pengeluaran_default() as $nm) {
            $insKat->execute([':kid' => $kid, ':tp' => 'pengeluaran', ':nm' => $nm]);
            $added += $insKat->rowCount();
        }
        if ($added > 0) {
            set_flash('success', $added . ' kategori template berhasil dipulihkan.');
        } else {
            set_flash('info', 'Semua kategori template sudah lengkap.');
        }
        header('Location: kategori.php');
        exit;
    } else {
        $form['id'] = (int)($_POST['id'] ?? 0);
        $form['tipe'] = (string)($_POST['tipe'] ?? 'pemasukan');
        $form['nama_kategori'] = trim((string)($_POST['nama_kategori'] ?? ''));

        if (!in_array($form['tipe'], ['pemasukan', 'pengeluaran'], true)) {
            $errors['tipe'] = 'Pilih tipe kategori Pemasukan atau Pengeluaran.';
        }

        if ($form['nama_kategori'] === '' || mb_strlen($form['nama_kategori']) < 2) {
            $errors['nama_kategori'] = 'Nama kategori minimal 2 karakter.';
        } elseif (mb_strlen($form['nama_kategori']) > 80) {
            $errors['nama_kategori'] = 'Nama kategori maksimal 80 karakter.';
        }

        if (empty($errors)) {
            $dupStmt = $pdo->prepare(
                'SELECT id FROM kategori_transaksi
                 WHERE kedai_id = :kid AND tipe = :tp AND LOWER(nama_kategori) = LOWER(:nm) AND id <> :id
                 LIMIT 1'
            );
            $dupStmt->execute([
                ':kid' => $kid,
                ':tp' => $form['tipe'],
                ':nm' => $form['nama_kategori'],
                ':id' => $form['id'],
            ]);
            if ($dupStmt->fetch()) {
                $errors['nama_kategori'] = 'Kategori dengan nama ini sudah ada di tipe yang dipilih.';
            }
        }

        if (empty($errors)) {
            if ($form['id'] > 0) {
                $oldStmt = $pdo->prepare(
                    'SELECT id, tipe, nama_kategori FROM kategori_transaksi WHERE id = :id AND kedai_id = :kid LIMIT 1'
                );
                $oldStmt->execute([':id' => $form['id'], ':kid' => $kid]);
                $oldRow = $oldStmt->fetch();

                if (!$oldRow) {
                    set_flash('error', 'Kategori yang dipilih tidak ditemukan.');
                    header('Location: kategori.php');
                    exit;
                }

                $pdo->beginTransaction();
                try {
                    $upd = $pdo->prepare(
                        'UPDATE kategori_transaksi SET tipe = :tp, nama_kategori = :nm WHERE id = :id AND kedai_id = :kid'
                    );
                    $upd->execute([
                        ':tp' => $form['tipe'],
                        ':nm' => $form['nama_kategori'],
                        ':id' => $form['id'],
                        ':kid' => $kid,
                    ]);

                    if ($oldRow['tipe'] !== $form['tipe'] || $oldRow['nama_kategori'] !== $form['nama_kategori']) {
                        $syncTx = $pdo->prepare(
                            'UPDATE transaksi SET tipe = :newTp, kategori = :newKat WHERE kedai_id = :kid AND tipe = :oldTp AND kategori = :oldKat'
                        );
                        $syncTx->execute([
                            ':newTp' => $form['tipe'],
                            ':newKat' => $form['nama_kategori'],
                            ':kid' => $kid,
                            ':oldTp' => $oldRow['tipe'],
                            ':oldKat' => $oldRow['nama_kategori'],
                        ]);
                    }

                    $pdo->commit();
                    set_flash('success', 'Kategori "' . $form['nama_kategori'] . '" berhasil diperbarui.');
                    header('Location: kategori.php');
                    exit;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $errors['nama_kategori'] = 'Gagal menyimpan perubahan kategori.';
                }
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO kategori_transaksi (kedai_id, tipe, nama_kategori, is_template) VALUES (:kid, :tp, :nm, 0)'
                );
                $ins->execute([
                    ':kid' => $kid,
                    ':tp' => $form['tipe'],
                    ':nm' => $form['nama_kategori'],
                ]);
                set_flash('success', 'Kategori baru "' . $form['nama_kategori'] . '" berhasil ditambahkan.');
                header('Location: kategori.php');
                exit;
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $edStmt = $pdo->prepare('SELECT id, tipe, nama_kategori FROM kategori_transaksi WHERE id = :id AND kedai_id = :kid LIMIT 1');
    $edStmt->execute([':id' => $editId, ':kid' => $kid]);
    $edRow = $edStmt->fetch();
    if ($edRow) {
        $form = [
            'id' => (int)$edRow['id'],
            'tipe' => (string)$edRow['tipe'],
            'nama_kategori' => (string)$edRow['nama_kategori'],
        ];
    }
}

$confirmDeleteRow = null;
if (isset($_GET['hapus'])) {
    $hId = (int)$_GET['hapus'];
    $hStmt = $pdo->prepare('SELECT id, tipe, nama_kategori FROM kategori_transaksi WHERE id = :id AND kedai_id = :kid LIMIT 1');
    $hStmt->execute([':id' => $hId, ':kid' => $kid]);
    $confirmDeleteRow = $hStmt->fetch() ?: null;
}

$fltTipe = (string)($_GET['tipe'] ?? 'semua');
if (!in_array($fltTipe, ['semua', 'pemasukan', 'pengeluaran'], true)) {
    $fltTipe = 'semua';
}

$allKedaiCategories = get_kedai_categories($pdo, $kid);
$kedaiCategories = $fltTipe === 'semua'
    ? $allKedaiCategories
    : array_values(array_filter($allKedaiCategories, static fn(array $c): bool => $c['tipe'] === $fltTipe));

// Cek apakah ada template kategori bawaan yang belum ada/terhapus
$existingPairs = [];
foreach ($allKedaiCategories as $c) {
    $existingPairs[mb_strtolower($c['tipe'] . '|' . $c['nama_kategori'])] = true;
}
$hasMissingCatTemplates = false;
foreach (kategori_pemasukan_default() as $nm) {
    if (!isset($existingPairs[mb_strtolower('pemasukan|' . $nm)])) {
        $hasMissingCatTemplates = true;
        break;
    }
}
if (!$hasMissingCatTemplates) {
    foreach (kategori_pengeluaran_default() as $nm) {
        if (!isset($existingPairs[mb_strtolower('pengeluaran|' . $nm)])) {
            $hasMissingCatTemplates = true;
            break;
        }
    }
}

// Hitung jumlah pemakaian kategori pada transaksi kedai
$usageMap = [];
$uStmt = $pdo->prepare(
    'SELECT tipe, kategori, COUNT(*) AS jml FROM transaksi WHERE kedai_id = :kid GROUP BY tipe, kategori'
);
$uStmt->execute([':kid' => $kid]);
foreach ($uStmt->fetchAll() as $uRow) {
    $usageMap[$uRow['tipe'] . '|' . $uRow['kategori']] = (int)$uRow['jml'];
}

$openModal = ($form['id'] > 0)
    || (isset($_GET['mode']) && $_GET['mode'] === 'form')
    || !empty($errors);

render_layout_start('Kategori Transaksi', 'kategori', $ctx);
?>

<?php if ($confirmDeleteRow): ?>
  <?php $delUsedCount = $usageMap[$confirmDeleteRow['tipe'] . '|' . $confirmDeleteRow['nama_kategori']] ?? 0; ?>
  <div class="flash flash-error" style="justify-content:space-between;flex-wrap:wrap;" role="alert">
    <div style="display:flex;align-items:center;gap:10px;">
      <?= svg_icon('alert', 18) ?>
      <span>
        Konfirmasi hapus kategori <strong><?= e($confirmDeleteRow['nama_kategori']) ?></strong>
        (<?= $confirmDeleteRow['tipe'] === 'pemasukan' ? 'Pemasukan' : 'Pengeluaran' ?>)?
        <?php if ($delUsedCount > 0): ?>
          Semua <strong><?= (int)$delUsedCount ?> transaksi</strong> pada kategori ini juga akan ikut dihapus.
        <?php endif; ?>
      </span>
    </div>
    <div style="display:flex;gap:8px;">
      <a href="kategori.php" class="btn btn-secondary btn-sm">Batal</a>
      <form method="post" action="kategori.php" style="margin:0;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= (int)$confirmDeleteRow['id'] ?>">
        <button type="submit" class="btn btn-danger btn-sm">Ya, Hapus Kategori</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<section class="solid-card form-stack">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
    <h2 class="card-title">Daftar Kategori Kedai</h2>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <?php if ($hasMissingCatTemplates): ?>
        <form method="post" action="kategori.php" style="margin:0;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="restore_templates">
          <button type="submit" class="btn btn-secondary">Pulihkan Template</button>
        </form>
      <?php endif; ?>
      <a href="transaksi.php" class="btn btn-secondary">
        <?= svg_icon('wallet', 15) ?>
        <span>Ke Transaksi</span>
      </a>
      <a href="#modal-kategori" class="btn btn-primary">
        <?= svg_icon('plus', 15) ?>
        <span>Tambah Kategori</span>
      </a>
    </div>
  </div>

  <div class="seg-tabs">
    <a href="kategori.php?tipe=semua" class="seg-tab<?= $fltTipe === 'semua' ? ' is-active' : '' ?>">Semua</a>
    <a href="kategori.php?tipe=pemasukan" class="seg-tab<?= $fltTipe === 'pemasukan' ? ' is-active' : '' ?>">Pemasukan</a>
    <a href="kategori.php?tipe=pengeluaran" class="seg-tab<?= $fltTipe === 'pengeluaran' ? ' is-active' : '' ?>">Pengeluaran</a>
  </div>

  <?php if (empty($kedaiCategories)): ?>
    <div class="empty-state" style="padding:32px 16px;">
      <div class="empty-circle"><?= svg_icon('tag', 24) ?></div>
      <div class="card-title">Belum ada kategori aktif</div>
      <p class="card-sub" style="max-width:400px;">Klik tombol <strong>Tambah Kategori</strong> untuk membuat kategori baru atau klik <strong>Pulihkan Template</strong> untuk mengembalikan daftar contoh.</p>
      <a href="#modal-kategori" class="btn btn-primary">
        <?= svg_icon('plus', 15) ?>
        <span>Tambah Kategori Pertama</span>
      </a>
    </div>
  <?php else: ?>
    <div class="desktop-table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Tipe</th>
            <th>Nama Kategori</th>
            <th>Pemakaian</th>
            <th>Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($kedaiCategories as $cat): ?>
            <?php
              $isIn = ($cat['tipe'] === 'pemasukan');
              $isTpl = ((int)$cat['is_template'] === 1);
              $used = $usageMap[$cat['tipe'] . '|' . $cat['nama_kategori']] ?? 0;
            ?>
            <tr>
              <td>
                <span class="badge <?= $isIn ? 'badge-emerald' : 'badge-crimson' ?>">
                  <?= $isIn ? 'Pemasukan' : 'Pengeluaran' ?>
                </span>
              </td>
              <td>
                <strong><?= e($cat['nama_kategori']) ?></strong>
                <div style="margin-top:3px;">
                  <span class="badge <?= $isTpl ? 'badge-slate' : 'badge-amber' ?>" style="padding:2px 6px;font-size:10px;">
                    <?= $isTpl ? 'Template' : 'Tambahan' ?>
                  </span>
                </div>
              </td>
              <td class="tnum" style="color:var(--ink-sub);"><?= $used ?> transaksi</td>
              <td>
                <div class="row-actions">
                  <a href="kategori.php?edit=<?= (int)$cat['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                  <a href="kategori.php?hapus=<?= (int)$cat['id'] ?>" class="btn btn-danger btn-sm">Hapus</a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="mobile-cards-list">
      <?php foreach ($kedaiCategories as $cat): ?>
        <?php
          $isIn = ($cat['tipe'] === 'pemasukan');
          $isTpl = ((int)$cat['is_template'] === 1);
          $used = $usageMap[$cat['tipe'] . '|' . $cat['nama_kategori']] ?? 0;
        ?>
        <div class="m-tx-card">
          <div class="m-tx-top">
            <div>
              <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                <span class="badge <?= $isIn ? 'badge-emerald' : 'badge-crimson' ?>">
                  <?= $isIn ? 'Pemasukan' : 'Pengeluaran' ?>
                </span>
                <span class="badge <?= $isTpl ? 'badge-slate' : 'badge-amber' ?>">
                  <?= $isTpl ? 'Template' : 'Tambahan' ?>
                </span>
              </div>
              <div style="font-size:14px;font-weight:700;"><?= e($cat['nama_kategori']) ?></div>
            </div>
            <span class="tnum" style="font-size:12px;color:var(--ink-sub);"><?= $used ?> transaksi</span>
          </div>
          <div class="m-tx-actions">
            <a href="kategori.php?edit=<?= (int)$cat['id'] ?>" class="btn btn-secondary">Edit</a>
            <a href="kategori.php?hapus=<?= (int)$cat['id'] ?>" class="btn btn-danger">Hapus</a>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<!-- Pop-up Modal Tambah / Edit Kategori -->
<div id="modal-kategori"
     class="modal-backdrop<?= $openModal ? ' is-open' : '' ?>"
     role="dialog"
     aria-modal="true"
     aria-labelledby="modal-kat-title">
  <a href="kategori.php" class="modal-overlay-close" aria-label="Tutup jendela kategori"></a>
  <div class="glass-card modal-dialog form-stack">
    <div class="modal-header">
      <div style="display:flex;align-items:center;gap:10px;">
        <span class="empty-circle" style="width:38px;height:38px;flex-shrink:0;"><?= svg_icon($form['id'] > 0 ? 'edit' : 'tag', 17) ?></span>
        <div>
          <h2 id="modal-kat-title" class="card-title" style="font-size:17px;">
            <?= $form['id'] > 0 ? 'Edit Kategori #' . (int)$form['id'] : 'Tambah Kategori Baru' ?>
          </h2>
          <p class="card-sub" style="margin-top:2px;">Kategori langsung tersedia pada pencatatan pemasukan dan pengeluaran.</p>
        </div>
      </div>
      <a href="kategori.php" class="modal-close-btn" aria-label="Tutup">&times;</a>
    </div>

    <form method="post" action="kategori.php" class="form-stack" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

      <div class="field">
        <span style="font-size:12px;font-weight:600;">Kelompok Transaksi</span>
        <div class="radio-seg">
          <input type="radio" id="kat_masuk" name="tipe" value="pemasukan"<?= $form['tipe'] === 'pemasukan' ? ' checked' : '' ?>>
          <label for="kat_masuk" class="opt-emerald">Pemasukan</label>

          <input type="radio" id="kat_keluar" name="tipe" value="pengeluaran"<?= $form['tipe'] === 'pengeluaran' ? ' checked' : '' ?>>
          <label for="kat_keluar" class="opt-crimson">Pengeluaran</label>
        </div>
        <?php if (!empty($errors['tipe'])): ?>
          <p class="field-error"><?= e($errors['tipe']) ?></p>
        <?php endif; ?>
      </div>

      <div class="field">
        <div class="field-label-row">
          <label for="nama_kategori">Nama Kategori</label>
          <span class="field-hint">Maks. 80 karakter</span>
        </div>
        <input id="nama_kategori" name="nama_kategori" type="text"
               class="input<?= !empty($errors['nama_kategori']) ? ' is-error' : '' ?>"
               value="<?= e($form['nama_kategori']) ?>"
               placeholder="Contoh: Penjualan GoFood, Listrik &amp; WiFi" required>
        <?php if (!empty($errors['nama_kategori'])): ?>
          <p class="field-error"><?= e($errors['nama_kategori']) ?></p>
        <?php endif; ?>
      </div>

      <div class="modal-actions">
        <a href="kategori.php" class="btn btn-secondary">Batal</a>
        <button type="submit" class="btn btn-primary">
          <?= svg_icon('check', 15) ?>
          <span><?= $form['id'] > 0 ? 'Simpan Perubahan' : 'Simpan Kategori' ?></span>
        </button>
      </div>
    </form>
  </div>
</div>

<?php render_layout_end('kategori', $ctx); ?>
