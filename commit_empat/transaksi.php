<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/layout.php';

$pdo = get_db();
$ctx = require_active_subscription($pdo);
$kid = (int)$ctx['kedai_id'];

$pemasukanCategories = kategori_pemasukan($pdo, $kid);
$pengeluaranCategories = kategori_pengeluaran($pdo, $kid);
$allCategories = array_values(array_unique(array_merge($pemasukanCategories, $pengeluaranCategories)));

// Sertakan kategori lama yang ada di histori transaksi untuk filter riwayat
$histInStmt = $pdo->prepare("SELECT DISTINCT kategori FROM transaksi WHERE kedai_id = :kid AND tipe = 'pemasukan' ORDER BY kategori ASC");
$histInStmt->execute([':kid' => $kid]);
$histInCats = array_values(array_filter(array_map('strval', $histInStmt->fetchAll(PDO::FETCH_COLUMN))));

$histOutStmt = $pdo->prepare("SELECT DISTINCT kategori FROM transaksi WHERE kedai_id = :kid AND tipe = 'pengeluaran' ORDER BY kategori ASC");
$histOutStmt->execute([':kid' => $kid]);
$histOutCats = array_values(array_filter(array_map('strval', $histOutStmt->fetchAll(PDO::FETCH_COLUMN))));

$filterInCategories = array_values(array_unique(array_merge(
    $pemasukanCategories,
    array_diff($histInCats, $pengeluaranCategories)
)));
$filterOutCategories = array_values(array_unique(array_merge(
    $pengeluaranCategories,
    array_diff($histOutCats, $pemasukanCategories)
)));
$filterCategories = array_values(array_unique(array_merge($filterInCategories, $filterOutCategories)));

$errors = [];
$selectedKatIn = $pemasukanCategories[0] ?? '';
$selectedKatOut = $pengeluaranCategories[0] ?? '';
$form = [
    'id' => 0,
    'tipe' => 'pemasukan',
    'nominal' => '',
    'kategori' => $selectedKatIn,
    'tanggal' => date('Y-m-d'),
    'keterangan' => '',
];

// Handle POST: Create, Update, Delete (semua dikunci ke kedai_id milik sesi)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'delete') {
        $delId = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM transaksi WHERE id = :id AND kedai_id = :kid');
        $stmt->execute([':id' => $delId, ':kid' => $kid]);
        if ($stmt->rowCount() > 0) {
            set_flash('success', 'Data transaksi berhasil dihapus.');
        } else {
            set_flash('error', 'Transaksi tidak ditemukan pada kedai Anda.');
        }
        header('Location: transaksi.php');
        exit;
    }

    $form['id'] = (int)($_POST['id'] ?? 0);
    $form['tipe'] = (string)($_POST['tipe'] ?? 'pemasukan');
    $form['nominal'] = trim((string)($_POST['nominal'] ?? ''));
    $postedIn = trim((string)($_POST['kategori_pemasukan'] ?? ''));
    $postedOut = trim((string)($_POST['kategori_pengeluaran'] ?? ''));
    if ($postedIn !== '') {
        $selectedKatIn = $postedIn;
    }
    if ($postedOut !== '') {
        $selectedKatOut = $postedOut;
    }
    $form['kategori'] = $form['tipe'] === 'pemasukan' ? $postedIn : $postedOut;
    $form['tanggal'] = trim((string)($_POST['tanggal'] ?? ''));
    $form['keterangan'] = trim((string)($_POST['keterangan'] ?? ''));

    if (!in_array($form['tipe'], ['pemasukan', 'pengeluaran'], true)) {
        $errors['tipe'] = 'Pilih tipe transaksi Pemasukan atau Pengeluaran.';
    }

    $parsedNominal = parse_nominal($form['nominal']);
    if ($parsedNominal === null || $parsedNominal <= 0) {
        $errors['nominal'] = 'Nominal wajib angka positif lebih dari Rp 0.';
    }

    $validChoices = ($form['tipe'] === 'pemasukan') ? $pemasukanCategories : $pengeluaranCategories;
    if ($form['id'] > 0) {
        $chkOld = $pdo->prepare('SELECT tipe, kategori FROM transaksi WHERE id = :id AND kedai_id = :kid LIMIT 1');
        $chkOld->execute([':id' => $form['id'], ':kid' => $kid]);
        $oldRow = $chkOld->fetch();
        if ($oldRow && $oldRow['tipe'] === $form['tipe'] && !in_array((string)$oldRow['kategori'], $validChoices, true)) {
            $validChoices[] = (string)$oldRow['kategori'];
        }
    }
    if ($form['kategori'] === '' || !in_array($form['kategori'], $validChoices, true)) {
        $tipeLabel = ($form['tipe'] === 'pemasukan') ? 'Pemasukan' : 'Pengeluaran';
        $errors['kategori'] = 'Pilih kategori ' . $tipeLabel . ' yang sesuai. Tambahkan di menu Kategori Transaksi jika belum tersedia.';
    }
    $kategoriFinal = $form['kategori'];

    if (!valid_date($form['tanggal'])) {
        $errors['tanggal'] = 'Tanggal transaksi tidak valid.';
    }

    if (mb_strlen($form['keterangan']) > 255) {
        $errors['keterangan'] = 'Catatan maksimal 255 karakter.';
    }

    if (empty($errors)) {
        if ($form['id'] > 0) {
            $upd = $pdo->prepare(
                'UPDATE transaksi
                 SET tipe = :tp, kategori = :kt, nominal = :nm, tanggal = :tg, keterangan = :kr
                 WHERE id = :id AND kedai_id = :kid'
            );
            $upd->execute([
                ':tp' => $form['tipe'],
                ':kt' => $kategoriFinal,
                ':nm' => $parsedNominal,
                ':tg' => $form['tanggal'],
                ':kr' => $form['keterangan'],
                ':id' => $form['id'],
                ':kid' => $kid,
            ]);
            set_flash('success', 'Transaksi berhasil diperbarui.');
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO transaksi (kedai_id, tipe, kategori, nominal, tanggal, keterangan)
                 VALUES (:kid, :tp, :kt, :nm, :tg, :kr)'
            );
            $ins->execute([
                ':kid' => $kid,
                ':tp' => $form['tipe'],
                ':kt' => $kategoriFinal,
                ':nm' => $parsedNominal,
                ':tg' => $form['tanggal'],
                ':kr' => $form['keterangan'],
            ]);
            set_flash('success', 'Transaksi baru (' . format_rp($parsedNominal) . ') berhasil disimpan.');
        }
        header('Location: transaksi.php');
        exit;
    }
}

// Mode Edit via GET
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $edStmt = $pdo->prepare('SELECT * FROM transaksi WHERE id = :id AND kedai_id = :kid LIMIT 1');
    $edStmt->execute([':id' => $editId, ':kid' => $kid]);
    $edRow = $edStmt->fetch();
    if ($edRow) {
        $form = [
            'id' => (int)$edRow['id'],
            'tipe' => $edRow['tipe'],
            'nominal' => (string)$edRow['nominal'],
            'kategori' => (string)$edRow['kategori'],
            'tanggal' => $edRow['tanggal'],
            'keterangan' => $edRow['keterangan'],
        ];
        if ($edRow['tipe'] === 'pemasukan') {
            $selectedKatIn = (string)$edRow['kategori'];
        } else {
            $selectedKatOut = (string)$edRow['kategori'];
        }
    }
}

// Konfirmasi hapus via GET
$confirmDeleteRow = null;
if (isset($_GET['hapus'])) {
    $hId = (int)$_GET['hapus'];
    $hStmt = $pdo->prepare('SELECT * FROM transaksi WHERE id = :id AND kedai_id = :kid LIMIT 1');
    $hStmt->execute([':id' => $hId, ':kid' => $kid]);
    $confirmDeleteRow = $hStmt->fetch() ?: null;
}

$openModal = ($form['id'] > 0)
    || (isset($_GET['mode']) && $_GET['mode'] === 'form')
    || !empty($errors);

// Filter & Pencarian daftar transaksi milik kedai ini
$fltTipe = (string)($_GET['tipe'] ?? 'semua');
if (!in_array($fltTipe, ['semua', 'pemasukan', 'pengeluaran'], true)) {
    $fltTipe = 'semua';
}
$fltKat = (string)($_GET['kategori'] ?? 'semua');
$searchQ = trim((string)($_GET['q'] ?? ''));

$activeFilterChoices = $fltTipe === 'pemasukan'
    ? $filterInCategories
    : ($fltTipe === 'pengeluaran' ? $filterOutCategories : $filterCategories);
if ($fltKat !== 'semua' && !in_array($fltKat, $activeFilterChoices, true)) {
    $fltKat = 'semua';
}

$where = ['kedai_id = :kid'];
$params = [':kid' => $kid];

if (in_array($fltTipe, ['pemasukan', 'pengeluaran'], true)) {
    $where[] = 'tipe = :tipe';
    $params[':tipe'] = $fltTipe;
}
if ($fltKat !== 'semua') {
    $where[] = 'kategori = :kat';
    $params[':kat'] = $fltKat;
}
if ($searchQ !== '') {
    $where[] = '(keterangan LIKE :q OR kategori LIKE :q2)';
    $params[':q'] = '%' . $searchQ . '%';
    $params[':q2'] = '%' . $searchQ . '%';
}

$sql = 'SELECT * FROM transaksi WHERE ' . implode(' AND ', $where) . ' ORDER BY tanggal DESC, id DESC LIMIT 200';
$listStmt = $pdo->prepare($sql);
$listStmt->execute($params);
$rows = $listStmt->fetchAll();

render_layout_start('Transaksi Keuangan', 'transaksi', $ctx);
?>

<?php if ($confirmDeleteRow): ?>
  <div class="flash flash-error" style="justify-content:space-between;flex-wrap:wrap;" role="alert">
    <div style="display:flex;align-items:center;gap:10px;">
      <?= svg_icon('alert', 18) ?>
      <span>
        Konfirmasi hapus transaksi <strong><?= e($confirmDeleteRow['kategori']) ?></strong>
        (<?= e(format_rp((int)$confirmDeleteRow['nominal'])) ?>, <?= e(format_tgl_id($confirmDeleteRow['tanggal'])) ?>)?
      </span>
    </div>
    <div style="display:flex;gap:8px;">
      <a href="transaksi.php" class="btn btn-secondary btn-sm">Batal</a>
      <form method="post" action="transaksi.php" style="margin:0;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= (int)$confirmDeleteRow['id'] ?>">
        <button type="submit" class="btn btn-danger btn-sm">Ya, Hapus Permanen</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<section class="solid-card">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap;">
    <div>
      <h2 class="card-title">Daftar Transaksi Kedai</h2>
      <p class="card-sub">Catat pemasukan dan pengeluaran harian kedai dengan template atau kategori bebas.</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="kategori.php" class="btn btn-secondary">
        <?= svg_icon('tag', 15) ?>
        <span>Kelola Kategori</span>
      </a>
      <a href="#modal-transaksi" class="btn btn-primary">
        <?= svg_icon('plus', 15) ?>
        <span>Tambah Transaksi</span>
      </a>
    </div>
  </div>

    <div class="tx-toolbar">
      <?php
        $katInHref = ($fltKat === 'semua' || in_array($fltKat, $filterInCategories, true)) ? $fltKat : 'semua';
        $katOutHref = ($fltKat === 'semua' || in_array($fltKat, $filterOutCategories, true)) ? $fltKat : 'semua';
      ?>
      <div class="seg-tabs">
        <a href="transaksi.php?tipe=semua&amp;kategori=<?= urlencode($fltKat) ?>&amp;q=<?= urlencode($searchQ) ?>" class="seg-tab<?= $fltTipe === 'semua' ? ' is-active' : '' ?>">Semua</a>
        <a href="transaksi.php?tipe=pemasukan&amp;kategori=<?= urlencode($katInHref) ?>&amp;q=<?= urlencode($searchQ) ?>" class="seg-tab<?= $fltTipe === 'pemasukan' ? ' is-active' : '' ?>">Masuk</a>
        <a href="transaksi.php?tipe=pengeluaran&amp;kategori=<?= urlencode($katOutHref) ?>&amp;q=<?= urlencode($searchQ) ?>" class="seg-tab<?= $fltTipe === 'pengeluaran' ? ' is-active' : '' ?>">Keluar</a>
      </div>

      <div class="tx-filter-controls">
        <details class="cat-dropdown">
          <summary class="select cat-dd-trigger<?= $fltKat !== 'semua' ? ' is-filtered' : '' ?>" aria-label="Filter kategori">
            <span class="cat-dd-label"><?= e($fltKat === 'semua' ? 'Semua Kategori' : $fltKat) ?></span>
            <span class="cat-dd-caret" aria-hidden="true">&#9662;</span>
          </summary>
          <div class="cat-dd-menu" role="menu">
            <a href="transaksi.php?tipe=<?= urlencode($fltTipe) ?>&amp;kategori=semua&amp;q=<?= urlencode($searchQ) ?>"
               class="cat-dd-item<?= $fltKat === 'semua' ? ' is-active' : '' ?>">Semua Kategori</a>

            <?php if ($fltTipe === 'pemasukan'): ?>
              <?php foreach ($filterInCategories as $cat): ?>
                <a href="transaksi.php?tipe=pemasukan&amp;kategori=<?= urlencode($cat) ?>&amp;q=<?= urlencode($searchQ) ?>"
                   class="cat-dd-item<?= $fltKat === $cat ? ' is-active' : '' ?>"><?= e($cat) ?></a>
              <?php endforeach; ?>
            <?php elseif ($fltTipe === 'pengeluaran'): ?>
              <?php foreach ($filterOutCategories as $cat): ?>
                <a href="transaksi.php?tipe=pengeluaran&amp;kategori=<?= urlencode($cat) ?>&amp;q=<?= urlencode($searchQ) ?>"
                   class="cat-dd-item<?= $fltKat === $cat ? ' is-active' : '' ?>"><?= e($cat) ?></a>
              <?php endforeach; ?>
            <?php else: ?>
              <?php if (!empty($filterInCategories)): ?>
                <div class="cat-dd-group">Kategori Pemasukan</div>
                <?php foreach ($filterInCategories as $cat): ?>
                  <a href="transaksi.php?tipe=semua&amp;kategori=<?= urlencode($cat) ?>&amp;q=<?= urlencode($searchQ) ?>"
                     class="cat-dd-item<?= $fltKat === $cat ? ' is-active' : '' ?>"><?= e($cat) ?></a>
                <?php endforeach; ?>
              <?php endif; ?>
              <?php if (!empty($filterOutCategories)): ?>
                <div class="cat-dd-group">Kategori Pengeluaran</div>
                <?php foreach ($filterOutCategories as $cat): ?>
                  <a href="transaksi.php?tipe=semua&amp;kategori=<?= urlencode($cat) ?>&amp;q=<?= urlencode($searchQ) ?>"
                     class="cat-dd-item<?= $fltKat === $cat ? ' is-active' : '' ?>"><?= e($cat) ?></a>
                <?php endforeach; ?>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </details>

        <form method="get" action="transaksi.php" class="tx-search-form">
          <input type="hidden" name="tipe" value="<?= e($fltTipe) ?>">
          <input type="hidden" name="kategori" value="<?= e($fltKat) ?>">
          <input type="search" name="q" aria-label="Cari transaksi" class="input" value="<?= e($searchQ) ?>" placeholder="Cari catatan...">
          <button type="submit" class="btn btn-secondary btn-sm" style="min-height:40px;">Cari</button>
        </form>
      </div>
    </div>

    <?php if (empty($rows)): ?>
      <?php $hasActiveFilter = ($fltTipe !== 'semua' || $fltKat !== 'semua' || $searchQ !== ''); ?>
      <div class="empty-state">
        <div class="empty-circle"><?= svg_icon('wallet', 24) ?></div>
        <div class="card-title"><?= $hasActiveFilter ? 'Tidak ada transaksi yang cocok dengan filter ini' : 'Belum ada transaksi tercatat' ?></div>
        <p class="card-sub" style="max-width:400px;">
          <?= $hasActiveFilter
              ? 'Coba pilih kategori atau kata kunci lain, atau reset filter untuk melihat seluruh catatan.'
              : 'Klik tombol <strong>Tambah Transaksi</strong> untuk mulai mencatat pemasukan atau pengeluaran pertama Anda.' ?>
        </p>
        <?php if ($hasActiveFilter): ?>
          <a href="transaksi.php" class="btn btn-secondary">Reset Filter</a>
        <?php else: ?>
          <a href="#modal-transaksi" class="btn btn-primary">
            <?= svg_icon('plus', 15) ?>
            <span>Tambah Transaksi Pertama</span>
          </a>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="desktop-table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Tanggal</th>
              <th>Keterangan &amp; Kategori</th>
              <th>Nominal (Rp)</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r): ?>
              <?php $isIn = ($r['tipe'] === 'pemasukan'); ?>
              <tr>
                <td class="tnum" style="white-space:nowrap;"><?= e(format_tgl_id($r['tanggal'])) ?></td>
                <td>
                  <strong><?= e($r['keterangan'] !== '' ? $r['keterangan'] : $r['kategori']) ?></strong>
                  <div style="font-size:11px;color:var(--ink-sub);"><?= e($r['kategori']) ?></div>
                </td>
                <td class="tnum <?= $isIn ? 'text-emerald' : 'text-crimson' ?>" style="white-space:nowrap;">
                  <strong><?= $isIn ? '+ ' : '- ' ?><?= e(format_rp((int)$r['nominal'])) ?></strong>
                </td>
                <td>
                  <div class="row-actions">
                    <a href="transaksi.php?edit=<?= (int)$r['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                    <a href="transaksi.php?hapus=<?= (int)$r['id'] ?>" class="btn btn-danger btn-sm">Hapus</a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="mobile-cards-list">
        <?php foreach ($rows as $r): ?>
          <?php $isIn = ($r['tipe'] === 'pemasukan'); ?>
          <div class="m-tx-card">
            <div class="m-tx-top">
              <div>
                <strong style="font-size:13px;"><?= e($r['keterangan'] !== '' ? $r['keterangan'] : $r['kategori']) ?></strong>
                <div style="font-size:11px;color:var(--ink-sub);"><?= e($r['kategori']) ?> &middot; <?= e(format_tgl_id($r['tanggal'])) ?></div>
              </div>
              <strong class="tnum <?= $isIn ? 'text-emerald' : 'text-crimson' ?>" style="white-space:nowrap;">
                <?= $isIn ? '+ ' : '- ' ?><?= e(format_rp((int)$r['nominal'])) ?>
              </strong>
            </div>
            <div class="m-tx-actions">
              <a href="transaksi.php?edit=<?= (int)$r['id'] ?>" class="btn btn-secondary">Edit</a>
              <a href="transaksi.php?hapus=<?= (int)$r['id'] ?>" class="btn btn-danger">Hapus</a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
</section>

<!-- Pop-up Modal Tambah / Edit Transaksi -->
<div id="modal-transaksi"
     class="modal-backdrop<?= $openModal ? ' is-open' : '' ?>"
     role="dialog"
     aria-modal="true"
     aria-labelledby="modal-tx-title">
  <a href="transaksi.php" class="modal-overlay-close" aria-label="Tutup jendela transaksi"></a>
  <div class="glass-card modal-dialog modal-dialog-wide form-stack">
    <div class="modal-header">
      <div style="display:flex;align-items:center;gap:10px;">
        <span class="empty-circle" style="width:38px;height:38px;flex-shrink:0;"><?= svg_icon($form['id'] > 0 ? 'edit' : 'wallet', 17) ?></span>
        <div>
          <h2 id="modal-tx-title" class="card-title" style="font-size:17px;">
            <?= $form['id'] > 0 ? 'Edit Transaksi #' . (int)$form['id'] : 'Tambah Transaksi Baru' ?>
          </h2>
          <p class="card-sub" style="margin-top:2px;">Catat pemasukan atau pengeluaran kedai dengan nominal valid.</p>
        </div>
      </div>
      <a href="transaksi.php" class="modal-close-btn" aria-label="Tutup">&times;</a>
    </div>

    <form method="post" action="transaksi.php" class="form-stack tx-type-switch" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

      <input type="radio" id="tipe_masuk" name="tipe" value="pemasukan"
             style="position:absolute;opacity:0;width:1px;height:1px;pointer-events:none;margin:0;-webkit-appearance:none;appearance:none;"
             class="tx-radio tx-radio-in"<?= $form['tipe'] !== 'pengeluaran' ? ' checked' : '' ?>>
      <input type="radio" id="tipe_keluar" name="tipe" value="pengeluaran"
             style="position:absolute;opacity:0;width:1px;height:1px;pointer-events:none;margin:0;-webkit-appearance:none;appearance:none;"
             class="tx-radio tx-radio-out"<?= $form['tipe'] === 'pengeluaran' ? ' checked' : '' ?>>

      <div class="field">
        <span style="font-size:12px;font-weight:600;">Tipe Transaksi</span>
        <div class="tx-tab-bar">
          <label for="tipe_masuk" class="tx-tab tx-tab-in">Pemasukan</label>
          <label for="tipe_keluar" class="tx-tab tx-tab-out">Pengeluaran</label>
        </div>
      </div>

      <div class="field">
        <div class="field-label-row">
          <label for="nominal">Nominal (Rp)</label>
          <span class="field-hint">Wajib &gt; Rp 0</span>
        </div>
        <input id="nominal" name="nominal" type="text" inputmode="numeric"
               class="input tnum<?= !empty($errors['nominal']) ? ' is-error' : '' ?>"
               value="<?= e($form['nominal']) ?>" placeholder="Contoh: 125000 atau 125.000" required>
        <?php if (!empty($errors['nominal'])): ?>
          <p class="field-error"><?= e($errors['nominal']) ?></p>
        <?php endif; ?>
      </div>

      <div class="field tx-cat-panel tx-cat-in">
        <div class="field-label-row">
          <label for="kategori_in">Kategori Pemasukan</label>
          <a href="kategori.php" class="field-hint" style="color:var(--emerald);font-weight:700;text-decoration:underline;">+ Kelola Kategori</a>
        </div>
        <select id="kategori_in" name="kategori_pemasukan" class="select<?= !empty($errors['kategori']) && $form['tipe'] === 'pemasukan' ? ' is-error' : '' ?>">
          <?php if (empty($pemasukanCategories) && $selectedKatIn === ''): ?>
            <option value="">Belum ada kategori pemasukan</option>
          <?php endif; ?>
          <?php foreach ($pemasukanCategories as $kat): ?>
            <option value="<?= e($kat) ?>"<?= $selectedKatIn === $kat ? ' selected' : '' ?>><?= e($kat) ?></option>
          <?php endforeach; ?>
          <?php if ($selectedKatIn !== '' && !in_array($selectedKatIn, $pemasukanCategories, true) && $form['id'] > 0 && $form['tipe'] === 'pemasukan'): ?>
            <option value="<?= e($selectedKatIn) ?>" selected><?= e($selectedKatIn) ?></option>
          <?php endif; ?>
        </select>
        <?php if (!empty($errors['kategori']) && $form['tipe'] === 'pemasukan'): ?>
          <p class="field-error"><?= e($errors['kategori']) ?></p>
        <?php endif; ?>
      </div>

      <div class="field tx-cat-panel tx-cat-out">
        <div class="field-label-row">
          <label for="kategori_out">Kategori Pengeluaran</label>
          <a href="kategori.php" class="field-hint" style="color:var(--emerald);font-weight:700;text-decoration:underline;">+ Kelola Kategori</a>
        </div>
        <select id="kategori_out" name="kategori_pengeluaran" class="select<?= !empty($errors['kategori']) && $form['tipe'] === 'pengeluaran' ? ' is-error' : '' ?>">
          <?php if (empty($pengeluaranCategories) && $selectedKatOut === ''): ?>
            <option value="">Belum ada kategori pengeluaran</option>
          <?php endif; ?>
          <?php foreach ($pengeluaranCategories as $kat): ?>
            <option value="<?= e($kat) ?>"<?= $selectedKatOut === $kat ? ' selected' : '' ?>><?= e($kat) ?></option>
          <?php endforeach; ?>
          <?php if ($selectedKatOut !== '' && !in_array($selectedKatOut, $pengeluaranCategories, true) && $form['id'] > 0 && $form['tipe'] === 'pengeluaran'): ?>
            <option value="<?= e($selectedKatOut) ?>" selected><?= e($selectedKatOut) ?></option>
          <?php endif; ?>
        </select>
        <?php if (!empty($errors['kategori']) && $form['tipe'] === 'pengeluaran'): ?>
          <p class="field-error"><?= e($errors['kategori']) ?></p>
        <?php endif; ?>
      </div>

      <div class="field">
        <label for="tanggal">Tanggal Transaksi</label>
        <input id="tanggal" name="tanggal" type="date"
               class="input<?= !empty($errors['tanggal']) ? ' is-error' : '' ?>"
               value="<?= e($form['tanggal']) ?>" required>
        <?php if (!empty($errors['tanggal'])): ?>
          <p class="field-error"><?= e($errors['tanggal']) ?></p>
        <?php endif; ?>
      </div>

      <div class="field">
        <label for="keterangan">Keterangan / Catatan</label>
        <input id="keterangan" name="keterangan" type="text"
               class="input<?= !empty($errors['keterangan']) ? ' is-error' : '' ?>"
               value="<?= e($form['keterangan']) ?>" placeholder="Contoh: Penjualan shift pagi">
        <?php if (!empty($errors['keterangan'])): ?>
          <p class="field-error"><?= e($errors['keterangan']) ?></p>
        <?php endif; ?>
      </div>

      <div class="modal-actions">
        <a href="transaksi.php" class="btn btn-secondary">Batal</a>
        <button type="submit" class="btn btn-primary">
          <?= svg_icon('check', 15) ?>
          <span><?= $form['id'] > 0 ? 'Simpan Perubahan' : 'Simpan Transaksi' ?></span>
        </button>
      </div>
    </form>
  </div>
</div>

<?php render_layout_end('transaksi', $ctx); ?>
