<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/layout.php';

$pdo = get_db();
$ctx = require_active_subscription($pdo);
$kid = (int)$ctx['kedai_id'];
$defaultUnits = satuan_waste_default();
$unitOptions = satuan_waste($pdo, $kid);
$extraUnits = array_values(array_diff($unitOptions, $defaultUnits));

$action = '';
$errors = [];
$previewTotal = null;
$form = [
    'id' => 0,
    'jenis' => 'bahan_rusak',
    'nama_item' => '',
    'jumlah' => '',
    'satuan' => 'pcs',
    'pakai_satuan_lainnya' => false,
    'satuan_lainnya' => '',
    'harga_satuan' => '',
    'tanggal' => date('Y-m-d'),
    'alasan' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'delete') {
        $delId = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM pengeluaran_waste WHERE id = :id AND kedai_id = :kid');
        $stmt->execute([':id' => $delId, ':kid' => $kid]);
        if ($stmt->rowCount() > 0) {
            set_flash('success', 'Catatan pengeluaran kecil / waste berhasil dihapus.');
        } else {
            set_flash('error', 'Catatan tidak ditemukan pada akun kedai Anda.');
        }
        header('Location: waste.php');
        exit;
    }

    $form['id'] = (int)($_POST['id'] ?? 0);
    $form['jenis'] = (string)($_POST['jenis'] ?? 'bahan_rusak');
    $form['nama_item'] = trim((string)($_POST['nama_item'] ?? ''));
    $form['jumlah'] = trim((string)($_POST['jumlah'] ?? ''));
    $form['satuan'] = trim((string)($_POST['satuan'] ?? 'pcs'));
    $form['pakai_satuan_lainnya'] = isset($_POST['pakai_satuan_lainnya']);
    $form['satuan_lainnya'] = trim((string)($_POST['satuan_lainnya'] ?? ''));
    $form['harga_satuan'] = trim((string)($_POST['harga_satuan'] ?? ''));
    $form['tanggal'] = trim((string)($_POST['tanggal'] ?? ''));
    $form['alasan'] = trim((string)($_POST['alasan'] ?? ''));

    if (!in_array($form['jenis'], ['bahan_rusak', 'biaya_receh'], true)) {
        $errors['jenis'] = 'Pilih jenis catatan.';
    }
    if ($form['nama_item'] === '') {
        $errors['nama_item'] = 'Nama item / bahan wajib diisi.';
    }

    $satuanFinal = $form['satuan'];
    if ($form['pakai_satuan_lainnya']) {
        if ($form['satuan_lainnya'] === '') {
            $errors['satuan_lainnya'] = 'Tuliskan nama satuan yang digunakan.';
        } elseif (mb_strlen($form['satuan_lainnya']) > 30) {
            $errors['satuan_lainnya'] = 'Nama satuan maksimal 30 karakter.';
        } else {
            $satuanFinal = $form['satuan_lainnya'];
        }
    } else {
        $validUnits = $unitOptions;
        if ($form['id'] > 0) {
            $chkOldU = $pdo->prepare('SELECT satuan FROM pengeluaran_waste WHERE id = :id AND kedai_id = :kid LIMIT 1');
            $chkOldU->execute([':id' => $form['id'], ':kid' => $kid]);
            $oldUVal = $chkOldU->fetchColumn();
            if ($oldUVal !== false && !in_array((string)$oldUVal, $validUnits, true)) {
                $validUnits[] = (string)$oldUVal;
            }
        }
        if ($form['satuan'] === '' || mb_strlen($form['satuan']) > 30 || !in_array($form['satuan'], $validUnits, true)) {
            $errors['satuan'] = 'Pilih satuan template atau tekan tombol Lainnya.';
        }
    }

    $qty = parse_qty($form['jumlah']);
    if ($qty === null) {
        $errors['jumlah'] = 'Jumlah harus angka lebih dari 0.';
    }

    $harga = parse_nominal($form['harga_satuan']);
    if ($harga === null || $harga <= 0) {
        $errors['harga_satuan'] = 'Harga satuan wajib lebih dari Rp 0.';
    }

    if (!valid_date($form['tanggal'])) {
        $errors['tanggal'] = 'Tanggal tidak valid.';
    }

    // Rumus otomatis kerugian: Jumlah x Harga Satuan
    if ($qty !== null && $harga !== null && $harga > 0) {
        $previewTotal = (int)round($qty * $harga);
    }

    if ($action === 'preview') {
        // Saat Hitung Preview, cukup tampilkan angka tanpa memunculkan error kolom lain yang belum diisi
        $errors = array_intersect_key($errors, ['jumlah' => true, 'harga_satuan' => true]);
    } elseif (empty($errors) && $previewTotal !== null) {
        if ($form['id'] > 0) {
            $upd = $pdo->prepare(
                'UPDATE pengeluaran_waste
                 SET jenis = :jn, nama_item = :ni, jumlah = :jm, satuan = :st, harga_satuan = :hs, total_kerugian = :tot, tanggal = :tg, alasan = :al
                 WHERE id = :id AND kedai_id = :kid'
            );
            $upd->execute([
                ':jn' => $form['jenis'],
                ':ni' => $form['nama_item'],
                ':jm' => $qty,
                ':st' => $satuanFinal !== '' ? $satuanFinal : 'pcs',
                ':hs' => $harga,
                ':tot' => $previewTotal,
                ':tg' => $form['tanggal'],
                ':al' => $form['alasan'],
                ':id' => $form['id'],
                ':kid' => $kid,
            ]);
            set_flash('success', 'Catatan kerugian berhasil diperbarui (Total: ' . format_rp($previewTotal) . ').');
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO pengeluaran_waste (kedai_id, jenis, nama_item, jumlah, satuan, harga_satuan, total_kerugian, tanggal, alasan)
                 VALUES (:kid, :jn, :ni, :jm, :st, :hs, :tot, :tg, :al)'
            );
            $ins->execute([
                ':kid' => $kid,
                ':jn' => $form['jenis'],
                ':ni' => $form['nama_item'],
                ':jm' => $qty,
                ':st' => $satuanFinal !== '' ? $satuanFinal : 'pcs',
                ':hs' => $harga,
                ':tot' => $previewTotal,
                ':tg' => $form['tanggal'],
                ':al' => $form['alasan'],
            ]);
            set_flash('success', 'Catatan tersimpan. Total kerugian dihitung otomatis: ' . format_rp($previewTotal) . '.');
        }
        header('Location: waste.php');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $ed = $pdo->prepare('SELECT * FROM pengeluaran_waste WHERE id = :id AND kedai_id = :kid LIMIT 1');
    $ed->execute([':id' => $editId, ':kid' => $kid]);
    $edRow = $ed->fetch();
    if ($edRow) {
        $edSat = (string)$edRow['satuan'];
        $isCustomSat = !in_array($edSat, $unitOptions, true);
        $form = [
            'id' => (int)$edRow['id'],
            'jenis' => $edRow['jenis'],
            'nama_item' => $edRow['nama_item'],
            'jumlah' => format_qty($edRow['jumlah']),
            'satuan' => $isCustomSat ? 'pcs' : $edSat,
            'pakai_satuan_lainnya' => $isCustomSat,
            'satuan_lainnya' => $isCustomSat ? $edSat : '',
            'harga_satuan' => (string)$edRow['harga_satuan'],
            'tanggal' => $edRow['tanggal'],
            'alasan' => $edRow['alasan'],
        ];
        $previewTotal = (int)$edRow['total_kerugian'];
    }
}

$confirmDeleteRow = null;
if (isset($_GET['hapus'])) {
    $hId = (int)$_GET['hapus'];
    $hStmt = $pdo->prepare('SELECT * FROM pengeluaran_waste WHERE id = :id AND kedai_id = :kid LIMIT 1');
    $hStmt->execute([':id' => $hId, ':kid' => $kid]);
    $confirmDeleteRow = $hStmt->fetch() ?: null;
}

// Ringkasan total otomatis per kedai_id
$sumStmt = $pdo->prepare(
    "SELECT
       COALESCE(SUM(CASE WHEN jenis = 'bahan_rusak' THEN total_kerugian ELSE 0 END), 0) AS total_rusak,
       COALESCE(SUM(CASE WHEN jenis = 'biaya_receh' THEN total_kerugian ELSE 0 END), 0) AS total_receh,
       COUNT(CASE WHEN jenis = 'bahan_rusak' THEN 1 END) AS jml_rusak,
       COUNT(CASE WHEN jenis = 'biaya_receh' THEN 1 END) AS jml_receh
     FROM pengeluaran_waste
     WHERE kedai_id = :kid"
);
$sumStmt->execute([':kid' => $kid]);
$sums = $sumStmt->fetch() ?: ['total_rusak' => 0, 'total_receh' => 0, 'jml_rusak' => 0, 'jml_receh' => 0];
$totalRusak = (int)$sums['total_rusak'];
$totalReceh = (int)$sums['total_receh'];
$totalGabungan = $totalRusak + $totalReceh;

$listStmt = $pdo->prepare(
    'SELECT * FROM pengeluaran_waste WHERE kedai_id = :kid ORDER BY tanggal DESC, id DESC LIMIT 200'
);
$listStmt->execute([':kid' => $kid]);
$rows = $listStmt->fetchAll();

$openModal = ($action === 'preview')
    || ($form['id'] > 0)
    || (isset($_GET['mode']) && $_GET['mode'] === 'form')
    || !empty($errors);

render_layout_start('Pengeluaran Receh & Bahan Rusak', 'waste', $ctx);
?>

<?php if ($confirmDeleteRow): ?>
  <div class="flash flash-error" style="justify-content:space-between;flex-wrap:wrap;" role="alert">
    <div style="display:flex;align-items:center;gap:10px;">
      <?= svg_icon('alert', 18) ?>
      <span>Hapus catatan <strong><?= e($confirmDeleteRow['nama_item']) ?></strong> (<?= e(format_rp((int)$confirmDeleteRow['total_kerugian'])) ?>)?</span>
    </div>
    <div style="display:flex;gap:8px;">
      <a href="waste.php" class="btn btn-secondary btn-sm">Batal</a>
      <form method="post" action="waste.php" style="margin:0;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= (int)$confirmDeleteRow['id'] ?>">
        <button type="submit" class="btn btn-danger btn-sm">Ya, Hapus</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<section class="grid-3-cols">
  <div class="solid-card">
    <div style="font-size:12px;font-weight:600;color:var(--ink-sub);">Kerugian Bahan Rusak / Busuk</div>
    <div class="metric-val text-crimson tnum"><?= e(format_rp($totalRusak)) ?></div>
    <p class="card-sub"><?= (int)$sums['jml_rusak'] ?> catatan bahan kedaluwarsa/tumpah</p>
  </div>

  <div class="solid-card">
    <div style="font-size:12px;font-weight:600;color:var(--ink-sub);">Biaya Operasional Receh</div>
    <div class="metric-val text-amber tnum"><?= e(format_rp($totalReceh)) ?></div>
    <p class="card-sub"><?= (int)$sums['jml_receh'] ?> catatan (es batu, galon, bensin, dll.)</p>
  </div>

  <div class="glass-card">
    <div style="font-size:12px;font-weight:600;color:var(--ink-sub);">Total Kerugian Otomatis (Rumus)</div>
    <div class="metric-val tnum"><?= e(format_rp($totalGabungan)) ?></div>
    <p class="card-sub text-emerald" style="font-weight:600;">Akumulasi = SUM(Jumlah x Harga Satuan)</p>
  </div>
</section>

<section class="solid-card">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap;">
    <div>
      <h2 class="card-title">Riwayat Biaya Receh &amp; Bahan Rusak</h2>
      <p class="card-sub">Catat bahan baku terbuang atau biaya receh agar perhitungan kerugian otomatis tercatat.</p>
    </div>
    <a href="#modal-waste" class="btn btn-primary">
      <?= svg_icon('plus', 15) ?>
      <span>Catat Receh / Waste</span>
    </a>
  </div>

  <?php if (empty($rows)): ?>
    <div class="empty-state">
      <div class="empty-circle"><?= svg_icon('trash', 24) ?></div>
      <div class="card-title">Belum ada catatan waste atau biaya receh</div>
      <p class="card-sub" style="max-width:420px;">Klik tombol <strong>Catat Receh / Waste</strong> untuk mencatat bahan baku rusak atau pengeluaran kecil seperti es batu, galon, dan bensin.</p>
    </div>
  <?php else: ?>
    <div class="desktop-table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Tanggal</th>
            <th>Item &amp; Jenis</th>
            <th>Qty x Harga</th>
            <th>Total Rugi</th>
            <th>Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $w): ?>
            <?php $isRusak = ($w['jenis'] === 'bahan_rusak'); ?>
            <tr>
              <td class="tnum" style="white-space:nowrap;"><?= e(format_tgl_id($w['tanggal'])) ?></td>
              <td>
                <strong><?= e($w['nama_item']) ?></strong>
                <div style="font-size:11px;color:var(--ink-sub);">
                  <span class="badge <?= $isRusak ? 'badge-crimson' : 'badge-amber' ?>" style="padding:2px 6px;font-size:10px;">
                    <?= $isRusak ? 'Bahan Rusak' : 'Biaya Receh' ?>
                  </span>
                  <?php if ($w['alasan'] !== ''): ?>
                    <span>&middot; <?= e($w['alasan']) ?></span>
                  <?php endif; ?>
                </div>
              </td>
              <td class="tnum" style="white-space:nowrap;"><?= e(format_qty($w['jumlah'])) ?> <?= e($w['satuan']) ?> x <?= e(format_rp((int)$w['harga_satuan'])) ?></td>
              <td class="tnum <?= $isRusak ? 'text-crimson' : 'text-amber' ?>" style="white-space:nowrap;"><strong><?= e(format_rp((int)$w['total_kerugian'])) ?></strong></td>
              <td>
                <div class="row-actions">
                  <a href="waste.php?edit=<?= (int)$w['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                  <a href="waste.php?hapus=<?= (int)$w['id'] ?>" class="btn btn-danger btn-sm">Hapus</a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="mobile-cards-list">
      <?php foreach ($rows as $w): ?>
        <?php $isRusak = ($w['jenis'] === 'bahan_rusak'); ?>
        <div class="m-tx-card">
          <div class="m-tx-top">
            <div>
              <strong style="font-size:13px;"><?= e($w['nama_item']) ?> (<?= $isRusak ? 'Rusak' : 'Receh' ?>)</strong>
              <div class="tnum" style="font-size:11px;color:var(--ink-sub);"><?= e(format_qty($w['jumlah'])) ?> <?= e($w['satuan']) ?> x <?= e(format_rp((int)$w['harga_satuan'])) ?> &middot; <?= e(format_tgl_id($w['tanggal'])) ?></div>
            </div>
            <strong class="tnum <?= $isRusak ? 'text-crimson' : 'text-amber' ?>"><?= e(format_rp((int)$w['total_kerugian'])) ?></strong>
          </div>
          <div class="m-tx-actions">
            <a href="waste.php?edit=<?= (int)$w['id'] ?>" class="btn btn-secondary">Edit</a>
            <a href="waste.php?hapus=<?= (int)$w['id'] ?>" class="btn btn-danger">Hapus</a>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<!-- Pop-up Modal Catat / Edit Biaya Receh & Bahan Rusak -->
<div id="modal-waste"
     class="modal-backdrop<?= $openModal ? ' is-open' : '' ?>"
     role="dialog"
     aria-modal="true"
     aria-labelledby="modal-waste-title">
  <a href="waste.php" class="modal-overlay-close" aria-label="Tutup jendela pencatatan"></a>
  <div class="glass-card modal-dialog modal-dialog-wide form-stack">
    <div class="modal-header">
      <div style="display:flex;align-items:center;gap:10px;">
        <span class="empty-circle" style="width:38px;height:38px;flex-shrink:0;"><?= svg_icon($form['id'] > 0 ? 'edit' : 'trash', 17) ?></span>
        <div>
          <h2 id="modal-waste-title" class="card-title" style="font-size:17px;">
            <?= $form['id'] > 0 ? 'Edit Catatan Kerugian #' . (int)$form['id'] : 'Catat Bahan Rusak atau Biaya Receh' ?>
          </h2>
          <p class="card-sub" style="margin-top:2px;">Total kerugian dihitung otomatis dari Jumlah x Harga Satuan.</p>
        </div>
      </div>
      <a href="waste.php" class="modal-close-btn" aria-label="Tutup">&times;</a>
    </div>

    <form method="post" action="waste.php" class="form-stack" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

      <div class="field">
        <span style="font-size:12px;font-weight:600;">Jenis Catatan</span>
        <div class="radio-seg">
          <input type="radio" id="j_rusak" name="jenis" value="bahan_rusak"<?= $form['jenis'] === 'bahan_rusak' ? ' checked' : '' ?>>
          <label for="j_rusak" class="opt-crimson">Bahan Rusak</label>

          <input type="radio" id="j_receh" name="jenis" value="biaya_receh"<?= $form['jenis'] === 'biaya_receh' ? ' checked' : '' ?>>
          <label for="j_receh" class="opt-amber">Biaya Receh</label>
        </div>
      </div>

      <div class="field">
        <label for="nama_item">Nama Item / Bahan</label>
        <input id="nama_item" name="nama_item" type="text"
               class="input<?= !empty($errors['nama_item']) ? ' is-error' : '' ?>"
               value="<?= e($form['nama_item']) ?>" placeholder="Contoh: Susu UHT 1L, Es Batu Kristal, Galon" required>
        <?php if (!empty($errors['nama_item'])): ?><p class="field-error"><?= e($errors['nama_item']) ?></p><?php endif; ?>
      </div>

      <div class="form-grid-2">
        <div class="field">
          <label for="jumlah">Jumlah</label>
          <input id="jumlah" name="jumlah" type="text" inputmode="decimal"
                 class="input tnum<?= !empty($errors['jumlah']) ? ' is-error' : '' ?>"
                 value="<?= e($form['jumlah']) ?>" placeholder="Contoh: 4" required>
          <?php if (!empty($errors['jumlah'])): ?><p class="field-error"><?= e($errors['jumlah']) ?></p><?php endif; ?>
        </div>

        <div class="field">
          <label for="harga_satuan">Harga Satuan (Rp)</label>
          <input id="harga_satuan" name="harga_satuan" type="text" inputmode="numeric"
                 class="input tnum<?= !empty($errors['harga_satuan']) ? ' is-error' : '' ?>"
                 value="<?= e($form['harga_satuan']) ?>" placeholder="Contoh: 18500" required>
          <?php if (!empty($errors['harga_satuan'])): ?><p class="field-error"><?= e($errors['harga_satuan']) ?></p><?php endif; ?>
        </div>
      </div>

      <div class="field custom-toggle-group">
        <div class="field-label-row">
          <label for="satuan">Satuan</label>
          <span class="field-hint">Pilih template atau tekan Lainnya</span>
        </div>

        <input type="checkbox" id="sat_lainnya_toggle" name="pakai_satuan_lainnya" value="1"
               class="sr-toggle"<?= $form['pakai_satuan_lainnya'] ? ' checked' : '' ?>>

        <div class="select-with-other">
          <select id="satuan" name="satuan" class="select template-select<?= !empty($errors['satuan']) ? ' is-error' : '' ?>">
            <optgroup label="Template Satuan">
              <?php foreach ($defaultUnits as $st): ?>
                <option value="<?= e($st) ?>"<?= $form['satuan'] === $st ? ' selected' : '' ?>><?= e($st) ?></option>
              <?php endforeach; ?>
            </optgroup>
            <?php if (!empty($extraUnits)): ?>
              <optgroup label="Satuan Kustom Sebelumnya">
                <?php foreach ($extraUnits as $st): ?>
                  <option value="<?= e($st) ?>"<?= $form['satuan'] === $st ? ' selected' : '' ?>><?= e($st) ?></option>
                <?php endforeach; ?>
              </optgroup>
            <?php endif; ?>
          </select>

          <label for="sat_lainnya_toggle" class="btn btn-secondary other-toggle-btn">
            <span>Lainnya</span>
          </label>
        </div>

        <?php if (!empty($errors['satuan'])): ?><p class="field-error"><?= e($errors['satuan']) ?></p><?php endif; ?>

        <div class="field custom-other-panel">
          <div class="field-label-row">
            <label for="satuan_lainnya">Tulis Nama Satuan Sendiri</label>
            <span class="field-hint">Bebas, maks. 30 karakter</span>
          </div>
          <input id="satuan_lainnya" name="satuan_lainnya" type="text"
                 class="input<?= !empty($errors['satuan_lainnya']) ? ' is-error' : '' ?>"
                 value="<?= e($form['satuan_lainnya']) ?>" placeholder="Contoh: cup, botol, porsi, dus, ikat">
          <?php if (!empty($errors['satuan_lainnya'])): ?>
            <p class="field-error"><?= e($errors['satuan_lainnya']) ?></p>
          <?php endif; ?>
        </div>
      </div>

      <div class="form-grid-2">
        <div class="field">
          <label for="tanggal_waste">Tanggal</label>
          <input id="tanggal_waste" name="tanggal" type="date"
                 class="input<?= !empty($errors['tanggal']) ? ' is-error' : '' ?>"
                 value="<?= e($form['tanggal']) ?>" required>
        </div>

        <div class="field">
          <label for="alasan">Alasan / Keterangan</label>
          <input id="alasan" name="alasan" type="text" class="input"
                 value="<?= e($form['alasan']) ?>" placeholder="Contoh: Kemasan bocor atau dadakan">
        </div>
      </div>

      <div class="auto-calc-box">
        <div class="auto-calc-label">Total Kerugian</div>
        <div class="auto-calc-value tnum"><?= e(format_rp($previewTotal ?? 0)) ?></div>
      </div>

      <div style="display:flex;gap:8px;flex-wrap:wrap;padding-top:4px;">
        <a href="waste.php" class="btn btn-secondary">Batal</a>
        <button type="submit" name="action" value="preview" class="btn btn-secondary" style="flex:1;">Hitung Preview</button>
        <button type="submit" name="action" value="save" class="btn btn-primary" style="flex:1.4;">
          <?= svg_icon('check', 15) ?>
          <span><?= $form['id'] > 0 ? 'Simpan Perubahan' : 'Simpan Catatan' ?></span>
        </button>
      </div>
    </form>
  </div>
</div>

<?php render_layout_end('waste', $ctx); ?>
