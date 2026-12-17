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

$kid = (int)$ctx['kedai_id'];

// Buat tagihan menunggu pembayaran lalu arahkan ke halaman pembayaran (metode dipilih di halaman pembayaran)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'activate' || $action === 'renew') {
        $today = date('Y-m-d');
        $pdo->beginTransaction();
        try {
            $existingPending = $pdo->prepare(
                "SELECT id FROM invoice WHERE kedai_id = :kid AND status = 'menunggu' ORDER BY id DESC LIMIT 1 FOR UPDATE"
            );
            $existingPending->execute([':kid' => $kid]);
            $pendingId = $existingPending->fetchColumn();

            if ($pendingId !== false) {
                $invoiceId = (int)$pendingId;
                $updInv = $pdo->prepare(
                    'UPDATE invoice SET tanggal_bayar = :tgl WHERE id = :id AND kedai_id = :kid'
                );
                $updInv->execute([
                    ':tgl' => $today,
                    ':id' => $invoiceId,
                    ':kid' => $kid,
                ]);
            } else {
                $noInv = 'INV-' . date('Ym') . '-' . str_pad((string)$kid, 3, '0', STR_PAD_LEFT) . '-' . random_int(100, 999);
                $insInv = $pdo->prepare(
                    "INSERT INTO invoice (kedai_id, no_invoice, tanggal_bayar, nama_paket, nominal, metode_bayar, status)
                     VALUES (:kid, :no, :tgl, :np, :nom, 'QRIS', 'menunggu')"
                );
                $insInv->execute([
                    ':kid' => $kid,
                    ':no' => $noInv,
                    ':tgl' => $today,
                    ':np' => SUBSCRIPTION_PLAN_NAME . ' (1 Bln)',
                    ':nom' => SUBSCRIPTION_PRICE,
                ]);
                $invoiceId = (int)$pdo->lastInsertId();
            }

            $pdo->commit();
            header('Location: pembayaran.php?invoice=' . $invoiceId);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'Gagal menyiapkan halaman pembayaran. Silakan coba lagi.');
            header('Location: langganan.php');
            exit;
        }
    }
}

// Ambil riwayat invoice khusus milik kedai yang login (isolasi kedai_id)
$invStmt = $pdo->prepare(
    'SELECT id, no_invoice, tanggal_bayar, nama_paket, nominal, metode_bayar, status
     FROM invoice
     WHERE kedai_id = :kid
     ORDER BY id DESC'
);
$invStmt->execute([':kid' => $kid]);
$invoices = $invStmt->fetchAll();

$pendingInvoice = null;
foreach ($invoices as $rowInv) {
    if ($rowInv['status'] === 'menunggu') {
        $pendingInvoice = $rowInv;
        break;
    }
}

$isLocked = !$ctx['sub_active'];
$isTrial = !$isLocked && !empty($ctx['is_trial']);
$pageTitle = $isLocked ? 'Aktivasi Langganan Premium' : 'Langganan & Tagihan Kedai';

render_layout_start($pageTitle, 'langganan', $ctx);
?>

<?php if ($pendingInvoice): ?>
  <section class="flash flash-info" style="justify-content:space-between;flex-wrap:wrap;" role="status">
    <div style="display:flex;align-items:center;gap:10px;">
      <?= svg_icon('alert', 18) ?>
      <span>
        Tagihan <strong class="tnum"><?= e($pendingInvoice['no_invoice']) ?></strong> (<?= e(format_rp((int)$pendingInvoice['nominal'])) ?>) masih menunggu pembayaran. Selesaikan pembayaran agar akun menjadi Premium.
      </span>
    </div>
    <a href="pembayaran.php?invoice=<?= (int)$pendingInvoice['id'] ?>" class="btn btn-primary btn-sm">Lanjut Bayar Sekarang</a>
  </section>
<?php endif; ?>

<?php if ($isLocked): ?>
  <!-- MODE L2: SUBSCRIPTION GATE (BELUM BERLANGGANAN / KEDALUWARSA) -->
  <section class="glass-card" style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:16px;">
    <div style="flex:1;min-width:260px;">
      <span class="badge badge-crimson" style="margin-bottom:8px;">
        <?= svg_icon('lock', 12) ?>
        <span><?= $ctx['raw_status'] === 'kedaluwarsa' ? 'AKSES TERKUNCI : MASA TRIAL / PAKET HABIS' : 'AKSES TERKUNCI : LANGGANAN BELUM AKTIF' ?></span>
      </span>
      <h2 class="card-title" style="font-size:20px;">Berlangganan untuk membuka seluruh fitur pencatatan kedai</h2>
      <p class="card-sub">
        <?= $ctx['raw_status'] === 'kedaluwarsa'
            ? 'Masa Trial Gratis atau langganan sebelumnya telah berakhir. Lakukan pembayaran Rp 15.000/bulan untuk membuka kembali seluruh fitur.'
            : 'Klik tombol Langganan di bawah untuk masuk ke halaman pembayaran. Akun menjadi Premium begitu pembayaran selesai dilakukan.' ?>
      </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="#modal-riwayat" class="btn btn-secondary">
        <?= svg_icon('card', 15) ?>
        <span>Riwayat Tagihan (<?= count($invoices) ?>)</span>
      </a>
      <a href="#cara-aktivasi" class="btn btn-secondary">Lihat Cara Aktivasi</a>
    </div>
  </section>

  <section class="grid-sub-gate">
    <div class="solid-card card-highlight">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px;">
        <span class="badge badge-emerald">
          <?= svg_icon('check', 12) ?>
          <span>PAKET LANGGANAN NETTABLE</span>
        </span>
        <span style="font-size:12px;font-weight:700;color:var(--emerald);">Semua Modul Terbuka</span>
      </div>
      <div class="metric-hero-val tnum" style="margin-top:4px;"><?= e(format_rp(SUBSCRIPTION_PRICE)) ?> <span style="font-size:16px;font-weight:600;color:var(--ink-sub);">/ bulan</span></div>
      <p class="card-sub" style="margin-bottom:16px;">Satu paket terjangkau untuk mencatat transaksi harian, memantau biaya receh dan bahan rusak, serta melihat laporan bulanan kedai.</p>

      <ul class="check-list" style="margin-bottom:20px;">
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Transaksi Keuangan lengkap (tambah, edit, hapus, kategori, validasi angka)</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Dashboard &amp; Laporan Bulanan dengan grafik statistik dan filter periode</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Modul Pengeluaran Receh &amp; Bahan Rusak (Waste) dengan rumus rugi otomatis</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Identitas Kedai &amp; Riwayat Tagihan Invoice dalam satu akun</span></li>
      </ul>

      <form method="post" action="langganan.php" class="form-stack">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="activate">
        <button type="submit" class="btn btn-primary btn-block">Langganan Sekarang (Rp 15.000/bulan)</button>
      </form>
    </div>

    <div id="cara-aktivasi" class="solid-card">
      <h2 class="card-title" style="margin-bottom:12px;">Rincian Pembayaran &amp; Status Akses</h2>
      <div class="kv-list" style="margin-bottom:14px;">
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Paket Dipilih</span>
          <strong><?= e(SUBSCRIPTION_PLAN_NAME) ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Biaya Bulanan</span>
          <strong class="tnum"><?= e(format_rp(SUBSCRIPTION_PRICE)) ?> / 30 hari</strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Status Saat Ini</span>
          <strong class="text-crimson"><?= $ctx['raw_status'] === 'kedaluwarsa' ? 'Masa Aktif Habis' : 'Belum Premium (Terkunci)' ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Metode Bayar</span>
          <strong>QRIS / Transfer Bank / E-Wallet</strong>
        </div>
      </div>
      <p class="card-sub">Setelah Anda menekan tombol Langganan, sistem membuka halaman pembayaran. Begitu tagihan dibayar pada halaman tersebut, akun langsung berubah menjadi Premium.</p>
    </div>
  </section>

  <div class="solid-card" style="background:var(--bg-sidebar);display:flex;align-items:center;gap:12px;padding:16px 20px;">
    <span class="text-amber"><?= svg_icon('alert', 18) ?></span>
    <span style="font-size:12px;">Proteksi Akses: Halaman Dashboard &amp; Laporan, Transaksi Keuangan, Kategori Transaksi, dan Receh &amp; Bahan Rusak untuk kedai <strong><?= e($ctx['nama_kedai']) ?></strong> otomatis terbuka begitu status berubah menjadi Premium.</span>
  </div>

<?php else: ?>
  <!-- MODE L6: PAKET AKTIF / TRIAL AKTIF (RINGKASAN BERSIH + TOMBOL POP-UP RIWAYAT & PERPANJANG) -->
  <section class="glass-card" style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:16px;">
    <div>
      <span class="badge badge-emerald" style="margin-bottom:8px;">
        <?= svg_icon('check', 12) ?>
        <span><?= $isTrial ? 'TRIAL GRATIS 1 BULAN : AKTIF' : 'AKUN PREMIUM NETTABLE : AKTIF' ?></span>
      </span>
      <h2 class="card-title" style="font-size:20px;">
        <?= $isTrial ? 'Trial Gratis 1 Bulan' : 'Paket NetTable Premium' ?> (Aktif s.d. <?= e(format_tgl_panjang((string)$ctx['berlaku_sampai'])) ?>)
      </h2>
      <p class="card-sub">
        <?= $isTrial
            ? 'Akun baru otomatis mendapat akses penuh seluruh fitur selama 30 hari. Sisa masa trial: '
            : 'Kedai otomatis mendapat akses penuh seluruh fitur. Sisa masa aktif: ' ?><strong><?= (int)$ctx['sisa_hari'] ?> hari</strong>.
      </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="#modal-riwayat" class="btn btn-secondary">
        <?= svg_icon('card', 15) ?>
        <span>Riwayat Tagihan (<?= count($invoices) ?>)</span>
      </a>
      <a href="#modal-perpanjang" class="btn btn-primary"><?= $isTrial ? 'Upgrade ke Paket Premium' : 'Perpanjang Masa Aktif' ?></a>
    </div>
  </section>

  <section class="grid-2-cols">
    <div class="solid-card">
      <h2 class="card-title" style="margin-bottom:14px;">Detail Benefit Paket NetTable (Rp 15.000/bln)</h2>
      <ul class="check-list">
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Transaksi Keuangan (CRUD &amp; validasi angka): Terbuka tanpa batas</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Dashboard &amp; Laporan Bulanan dengan filter periode: Terbuka</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Pengeluaran Receh &amp; Bahan Rusak (Waste): Terbuka + rumus otomatis</span></li>
        <li><span class="ico-em"><?= svg_icon('check', 15) ?></span><span>Proteksi akses halaman: Otomatis mengunci modul jika masa aktif habis</span></li>
      </ul>
    </div>

    <div class="solid-card form-stack">
      <h2 class="card-title">Ringkasan Masa Berlaku &amp; Status</h2>
      <div class="kv-list">
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Status Akses Kedai</span>
          <strong class="text-emerald"><?= $isTrial ? 'Trial Gratis 1 Bulan (Semua fitur terbuka)' : 'Aktif (Seluruh fitur terbuka)' ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Tanggal Mulai Paket</span>
          <strong class="tnum"><?= e(format_tgl_panjang((string)$ctx['mulai_tanggal'])) ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Berlaku Sampai</span>
          <strong class="tnum"><?= e(format_tgl_panjang((string)$ctx['berlaku_sampai'])) ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Tagihan Berikutnya</span>
          <strong class="tnum"><?= e(format_rp((int)$ctx['harga_bulanan'])) ?> / bulan</strong>
        </div>
      </div>
    </div>
  </section>

  <!-- Pop-up Modal Perpanjang +30 Hari -->
  <div id="modal-perpanjang" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modal-renew-title">
    <a href="langganan.php" class="modal-overlay-close" aria-label="Tutup jendela perpanjang paket"></a>
    <div class="glass-card modal-dialog form-stack">
      <div class="modal-header">
        <div style="display:flex;align-items:center;gap:10px;">
          <span class="empty-circle" style="width:38px;height:38px;flex-shrink:0;"><?= svg_icon('card', 17) ?></span>
          <div>
            <h2 id="modal-renew-title" class="card-title" style="font-size:17px;"><?= $isTrial ? 'Upgrade ke Paket Premium' : 'Perpanjang Paket Premium' ?></h2>
            <p class="card-sub" style="margin-top:2px;">Tambah masa aktif +30 hari setelah periode saat ini (Rp 15.000).</p>
          </div>
        </div>
        <a href="langganan.php" class="modal-close-btn" aria-label="Tutup">&times;</a>
      </div>

      <div class="kv-list">
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Aktif Saat Ini s.d.</span>
          <strong class="tnum"><?= e(format_tgl_panjang((string)$ctx['berlaku_sampai'])) ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Tambahan Durasi</span>
          <strong>+30 Hari Premium</strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Biaya Perpanjangan</span>
          <strong class="tnum text-emerald"><?= e(format_rp(SUBSCRIPTION_PRICE)) ?></strong>
        </div>
      </div>

      <form method="post" action="langganan.php" class="form-stack">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="renew">
        <div class="modal-actions">
          <a href="langganan.php" class="btn btn-secondary">Batal</a>
          <button type="submit" class="btn btn-primary">
            <?= svg_icon('check', 15) ?>
            <span>Lanjut Pembayaran (+30 Hari)</span>
          </button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>

<!-- Pop-up Modal Riwayat Tagihan / Invoice Langganan -->
<div id="modal-riwayat" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modal-riwayat-title">
  <a href="langganan.php" class="modal-overlay-close" aria-label="Tutup riwayat tagihan"></a>
  <div class="glass-card modal-dialog modal-dialog-wide form-stack">
    <div class="modal-header">
      <div style="display:flex;align-items:center;gap:10px;">
        <span class="empty-circle" style="width:38px;height:38px;flex-shrink:0;"><?= svg_icon('card', 17) ?></span>
        <div>
          <h2 id="modal-riwayat-title" class="card-title" style="font-size:17px;">Riwayat Tagihan / Invoice Langganan</h2>
          <p class="card-sub" style="margin-top:2px;">Seluruh catatan tagihan langganan kedai <?= e($ctx['nama_kedai']) ?>.</p>
        </div>
      </div>
      <a href="langganan.php" class="modal-close-btn" aria-label="Tutup">&times;</a>
    </div>

    <?php if (empty($invoices)): ?>
      <div class="empty-state" style="padding:26px 16px;">
        <div class="empty-circle"><?= svg_icon('card', 24) ?></div>
        <div class="card-title">Belum ada riwayat invoice langganan</div>
        <p class="card-sub" style="max-width:420px;">Setelah Anda mengaktifkan paket langganan NetTable Rp 15.000/bulan, bukti pembayaran akan tersimpan otomatis di sini.</p>
      </div>
    <?php else: ?>
      <div class="desktop-table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>No. Invoice</th>
              <th>Tanggal</th>
              <th>Metode</th>
              <th>Nominal</th>
              <th>Status</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($invoices as $inv): ?>
              <tr>
                <td class="tnum"><strong><?= e($inv['no_invoice']) ?></strong></td>
                <td class="tnum"><?= e(format_tgl_id($inv['tanggal_bayar'])) ?></td>
                <td><?= e($inv['metode_bayar']) ?></td>
                <td class="tnum"><strong><?= e(format_rp((int)$inv['nominal'])) ?></strong></td>
                <td>
                  <span class="badge <?= $inv['status'] === 'lunas' ? 'badge-emerald' : 'badge-amber' ?>">
                    <?= $inv['status'] === 'lunas' ? 'Lunas' : 'Menunggu' ?>
                  </span>
                </td>
                <td>
                  <div class="row-actions">
                    <?php if ($inv['status'] === 'menunggu'): ?>
                      <a href="pembayaran.php?invoice=<?= (int)$inv['id'] ?>" class="btn btn-primary btn-sm">Bayar</a>
                    <?php endif; ?>
                    <a href="invoice.php?id=<?= (int)$inv['id'] ?>" class="btn btn-secondary btn-sm">Lihat</a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="mobile-cards-list">
        <?php foreach ($invoices as $inv): ?>
          <div class="m-tx-card">
            <div class="m-tx-top">
              <div>
                <div class="tnum" style="font-size:13px;font-weight:700;color:var(--emerald);"><?= e($inv['no_invoice']) ?> (<?= $inv['status'] === 'lunas' ? 'Lunas' : 'Menunggu' ?>)</div>
                <div style="font-size:12px;color:var(--ink-sub);"><?= e(format_tgl_id($inv['tanggal_bayar'])) ?> &middot; <?= e($inv['metode_bayar']) ?></div>
              </div>
              <strong class="tnum"><?= e(format_rp((int)$inv['nominal'])) ?></strong>
            </div>
            <?php if ($inv['status'] === 'menunggu'): ?>
              <div class="m-tx-actions">
                <a href="pembayaran.php?invoice=<?= (int)$inv['id'] ?>" class="btn btn-primary">Bayar Sekarang</a>
                <a href="invoice.php?id=<?= (int)$inv['id'] ?>" class="btn btn-secondary">Lihat Invoice</a>
              </div>
            <?php else: ?>
              <a href="invoice.php?id=<?= (int)$inv['id'] ?>" class="btn btn-secondary btn-block">Lihat / Cetak Invoice</a>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <a href="langganan.php" class="btn btn-secondary btn-block">Tutup</a>
  </div>
</div>

<?php render_layout_end('langganan', $ctx); ?>
