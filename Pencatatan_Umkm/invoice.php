<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

require_login();
$pdo = get_db();
$ctx = get_account_context($pdo);
if (!$ctx) {
    header('Location: login.php');
    exit;
}

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare(
    'SELECT * FROM invoice WHERE id = :id AND kedai_id = :kid LIMIT 1'
);
$stmt->execute([':id' => $id, ':kid' => (int)$ctx['kedai_id']]);
$inv = $stmt->fetch();

if (!$inv) {
    set_flash('error', 'Invoice tidak ditemukan pada akun kedai Anda.');
    header('Location: langganan.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Invoice <?= e($inv['no_invoice']) ?> - NetTable</title>
  <link rel="stylesheet" href="<?= e(style_href()) ?>">
</head>
<body<?= theme_body_attr() ?> style="background:var(--bg-canvas);padding:28px 16px;">
  <div style="max-width:720px;margin:0 auto;">
    <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;gap:12px;flex-wrap:wrap;">
      <a href="langganan.php" class="btn btn-secondary">Kembali ke Langganan</a>
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <?= render_theme_toggle() ?>
        <?php if ($inv['status'] === 'menunggu'): ?>
          <a href="pembayaran.php?invoice=<?= (int)$inv['id'] ?>" class="btn btn-primary">Lanjut ke Halaman Pembayaran</a>
        <?php else: ?>
          <span style="font-size:12px;color:var(--ink-sub);">Gunakan Ctrl+P di browser untuk menyimpan sebagai PDF</span>
        <?php endif; ?>
      </div>
    </div>

    <div class="solid-card" style="padding:32px;">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;border-bottom:1px solid var(--border);padding-bottom:20px;margin-bottom:20px;">
        <div class="brand-row">
          <span class="logo-mark" aria-hidden="true">N</span>
          <div>
            <div class="brand-title" style="font-size:18px;">NetTable</div>
            <div class="brand-sub">Invoice Langganan Resmi Kedai UMKM</div>
          </div>
        </div>
        <div style="text-align:right;">
          <div class="tnum" style="font-size:16px;font-weight:700;"><?= e($inv['no_invoice']) ?></div>
          <span class="badge <?= $inv['status'] === 'lunas' ? 'badge-emerald' : 'badge-amber' ?>" style="margin-top:6px;">
            <?= $inv['status'] === 'lunas' ? 'LUNAS' : 'MENUNGGU PEMBAYARAN' ?>
          </span>
        </div>
      </div>

      <div class="grid-2-cols" style="margin-bottom:24px;">
        <div>
          <div style="font-size:11px;font-weight:700;color:var(--ink-sub);text-transform:uppercase;">Ditagihkan Kepada</div>
          <div style="font-size:15px;font-weight:700;margin-top:4px;"><?= e($ctx['nama_kedai']) ?></div>
          <div style="font-size:13px;color:var(--ink-sub);"><?= e($ctx['nama_pemilik']) ?> (<?= e($ctx['email']) ?>)</div>
          <?php if (!empty($ctx['alamat'])): ?>
            <div style="font-size:12px;color:var(--ink-sub);margin-top:2px;"><?= e($ctx['alamat']) ?></div>
          <?php endif; ?>
        </div>
        <div>
          <div style="font-size:11px;font-weight:700;color:var(--ink-sub);text-transform:uppercase;">Detail Pembayaran</div>
          <div style="font-size:13px;margin-top:4px;">Tanggal Bayar: <strong class="tnum"><?= e(format_tgl_panjang($inv['tanggal_bayar'])) ?></strong></div>
          <div style="font-size:13px;">Metode: <strong><?= e($inv['metode_bayar']) ?></strong></div>
          <div style="font-size:13px;">ID Kedai: <strong class="tnum">KED-<?= str_pad((string)$ctx['kedai_id'], 3, '0', STR_PAD_LEFT) ?></strong></div>
        </div>
      </div>

      <table class="data-table">
        <thead>
          <tr>
            <th>Deskripsi Paket</th>
            <th>Durasi</th>
            <th style="text-align:right;">Nominal</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><strong><?= e($inv['nama_paket']) ?></strong></td>
            <td>30 Hari</td>
            <td class="tnum" style="text-align:right;"><strong><?= e(format_rp((int)$inv['nominal'])) ?></strong></td>
          </tr>
        </tbody>
      </table>

      <div style="display:flex;justify-content:flex-end;margin-top:18px;padding-top:14px;border-top:1px solid var(--border);">
        <div style="text-align:right;">
          <span style="font-size:12px;color:var(--ink-sub);">Total Dibayar:</span>
          <div class="tnum text-emerald" style="font-family:var(--font-head);font-size:22px;font-weight:700;"><?= e(format_rp((int)$inv['nominal'])) ?></div>
        </div>
      </div>
    </div>
  </div>
</body>
</html>
