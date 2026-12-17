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
$allowedMethods = ['QRIS', 'Transfer Bank', 'E-Wallet'];
$invoiceId = (int)($_GET['invoice'] ?? $_POST['invoice_id'] ?? 0);

// Jika parameter ?invoice tidak dikirim, cek invoice menunggu terbaru milik kedai
if ($invoiceId <= 0) {
    $latestPending = $pdo->prepare(
        "SELECT id FROM invoice WHERE kedai_id = :kid AND status = 'menunggu' ORDER BY id DESC LIMIT 1"
    );
    $latestPending->execute([':kid' => $kid]);
    $foundId = $latestPending->fetchColumn();
    if ($foundId !== false) {
        header('Location: pembayaran.php?invoice=' . (int)$foundId);
        exit;
    }
    set_flash('info', 'Pilih paket langganan terlebih dahulu untuk melanjutkan pembayaran.');
    header('Location: langganan.php');
    exit;
}

$invStmt = $pdo->prepare('SELECT * FROM invoice WHERE id = :id AND kedai_id = :kid LIMIT 1');
$invStmt->execute([':id' => $invoiceId, ':kid' => $kid]);
$inv = $invStmt->fetch();

if (!$inv) {
    set_flash('error', 'Tagihan pembayaran tidak ditemukan pada akun kedai Anda.');
    header('Location: langganan.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'cancel_invoice' && $inv['status'] === 'menunggu') {
        $del = $pdo->prepare("DELETE FROM invoice WHERE id = :id AND kedai_id = :kid AND status = 'menunggu'");
        $del->execute([':id' => $invoiceId, ':kid' => $kid]);
        set_flash(
            'info',
            $ctx['sub_active']
                ? 'Tagihan perpanjangan dibatalkan. Masa aktif Premium Anda tetap berjalan.'
                : 'Tagihan dibatalkan. Status akun Anda belum berubah menjadi Premium.'
        );
        header('Location: langganan.php');
        exit;
    }

    if ($action === 'confirm_payment') {
        if ($inv['status'] !== 'menunggu') {
            set_flash('info', 'Tagihan ini sudah dibayar dan akun sudah diperbarui.');
            header('Location: pembayaran.php?invoice=' . $invoiceId);
            exit;
        }

        $chosenMethod = trim((string)($_POST['metode_bayar'] ?? $inv['metode_bayar']));
        if (!in_array($chosenMethod, $allowedMethods, true)) {
            $chosenMethod = 'QRIS';
        }

        $pdo->beginTransaction();
        try {
            $today = date('Y-m-d');
            $markPaid = $pdo->prepare(
                "UPDATE invoice
                 SET status = 'lunas', tanggal_bayar = :tgl, metode_bayar = :met
                 WHERE id = :id AND kedai_id = :kid AND status = 'menunggu'"
            );
            $markPaid->execute([
                ':tgl' => $today,
                ':met' => $chosenMethod,
                ':id' => $invoiceId,
                ':kid' => $kid,
            ]);

            if ($markPaid->rowCount() !== 1) {
                $pdo->rollBack();
                set_flash('info', 'Tagihan sudah diproses sebelumnya.');
                header('Location: pembayaran.php?invoice=' . $invoiceId);
                exit;
            }

            $lockSub = $pdo->prepare(
                'SELECT status, mulai_tanggal, berlaku_sampai FROM langganan WHERE kedai_id = :kid FOR UPDATE'
            );
            $lockSub->execute([':kid' => $kid]);
            $curSub = $lockSub->fetch();

            $currentlyActive = ($curSub && $curSub['status'] === 'aktif' && !empty($curSub['berlaku_sampai']) && $curSub['berlaku_sampai'] >= $today);
            $baseDate = $currentlyActive ? $curSub['berlaku_sampai'] : $today;
            $mulai = ($currentlyActive && !empty($curSub['mulai_tanggal'])) ? $curSub['mulai_tanggal'] : $today;
            $sampai = date('Y-m-d', strtotime($baseDate . ' +' . SUBSCRIPTION_DAYS . ' days'));

            $updSub = $pdo->prepare(
                "INSERT INTO langganan (kedai_id, nama_paket, harga_bulanan, status, is_trial, mulai_tanggal, berlaku_sampai)
                 VALUES (:kid, :np, :hb, 'aktif', 0, :ml, :sp)
                 ON DUPLICATE KEY UPDATE
                   nama_paket = VALUES(nama_paket),
                   harga_bulanan = VALUES(harga_bulanan),
                   status = 'aktif',
                   is_trial = 0,
                   mulai_tanggal = IF(status = 'aktif' AND berlaku_sampai >= CURDATE(), mulai_tanggal, VALUES(mulai_tanggal)),
                   berlaku_sampai = VALUES(berlaku_sampai)"
            );
            $updSub->execute([
                ':kid' => $kid,
                ':np' => SUBSCRIPTION_PLAN_NAME,
                ':hb' => SUBSCRIPTION_PRICE,
                ':ml' => $mulai,
                ':sp' => $sampai,
            ]);

            $pdo->commit();
            set_flash('success', 'Pembayaran berhasil dikonfirmasi! Akun ' . $ctx['nama_kedai'] . ' resmi menjadi Premium sampai ' . format_tgl_panjang($sampai) . '.');
            header('Location: pembayaran.php?invoice=' . $invoiceId);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'Gagal memproses konfirmasi pembayaran. Silakan coba lagi.');
            header('Location: pembayaran.php?invoice=' . $invoiceId);
            exit;
        }
    }
}

/**
 * Menghasilkan visual matriks QR SVG statis deterministik tanpa library eksternal atau JS.
 */
function render_qris_svg(string $seed): string
{
    $hash = sha1($seed);
    $size = 21;
    $rects = [];
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            $inTL = ($x < 7 && $y < 7);
            $inTR = ($x >= $size - 7 && $y < 7);
            $inBL = ($x < 7 && $y >= $size - 7);
            $fill = false;

            if ($inTL || $inTR || $inBL) {
                $lx = $x >= $size - 7 ? $x - ($size - 7) : $x;
                $ly = $y >= $size - 7 ? $y - ($size - 7) : $y;
                $isBorder = ($lx === 0 || $lx === 6 || $ly === 0 || $ly === 6);
                $isCenter = ($lx >= 2 && $lx <= 4 && $ly >= 2 && $ly <= 4);
                $fill = $isBorder || $isCenter;
            } elseif (($x === 7 && $y < 8) || ($y === 7 && $x < 8) || ($x === $size - 8 && $y < 8) || ($y === 7 && $x >= $size - 8) || ($x === 7 && $y >= $size - 8) || ($y === $size - 8 && $x < 8)) {
                $fill = false;
            } else {
                $idx = ($y * $size + $x) % strlen($hash);
                $val = hexdec($hash[$idx]);
                $fill = (($val + $x + $y) % 2 === 0);
            }

            if ($fill) {
                $px = ($x + 1) * 8;
                $py = ($y + 1) * 8;
                $rects[] = '<rect x="' . $px . '" y="' . $py . '" width="8" height="8" rx="1"/>';
            }
        }
    }

    $vb = ($size + 2) * 8;
    return '<svg width="184" height="184" viewBox="0 0 ' . $vb . ' ' . $vb . '" fill="#0f172a" aria-label="Kode QRIS Pembayaran" role="img">'
        . '<rect width="' . $vb . '" height="' . $vb . '" fill="#ffffff"/>'
        . implode('', $rects)
        . '</svg>';
}

$isPaid = ($inv['status'] === 'lunas');
$vaNumber = '8808 ' . str_pad((string)$kid, 4, '0', STR_PAD_LEFT) . ' ' . str_pad((string)$invoiceId, 6, '0', STR_PAD_LEFT);
$ewalletCode = 'NT-' . str_pad((string)$kid, 3, '0', STR_PAD_LEFT) . '-' . str_pad((string)$invoiceId, 4, '0', STR_PAD_LEFT);

$pageTitle = $isPaid ? 'Pembayaran Lunas (Akun Premium)' : 'Pembayaran Langganan Premium';
render_layout_start($pageTitle, 'langganan', $ctx);
?>

<section class="step-track" aria-label="Tahapan aktivasi langganan">
  <div class="step-pill is-done">
    <span class="step-num">1</span>
    <span>Pilih Paket Langganan</span>
  </div>
  <div class="step-pill <?= $isPaid ? 'is-done' : 'is-current' ?>">
    <span class="step-num">2</span>
    <span>Pembayaran Tagihan</span>
  </div>
  <div class="step-pill <?= $isPaid ? 'is-done' : '' ?>">
    <span class="step-num">3</span>
    <span>Akun Jadi Premium</span>
  </div>
</section>

<?php if ($isPaid): ?>
  <section class="glass-card card-highlight form-stack">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:14px;">
      <div>
        <span class="badge badge-emerald" style="margin-bottom:8px;">
          <?= svg_icon('check', 12) ?>
          <span>PEMBAYARAN BERHASIL &middot; AKUN PREMIUM AKTIF</span>
        </span>
        <h2 class="card-title" style="font-size:21px;">Selamat, <?= e($ctx['nama_kedai']) ?> sudah berstatus Premium</h2>
        <p class="card-sub">
          Seluruh fitur Dashboard &amp; Laporan, Transaksi Keuangan, Kategori Transaksi, dan Receh &amp; Waste kini sudah terbuka sampai
          <strong><?= e(format_tgl_panjang((string)$ctx['berlaku_sampai'])) ?></strong>.
        </p>
      </div>
      <div class="tnum text-emerald" style="font-family:var(--font-head);font-size:26px;font-weight:700;">
        <?= e(format_rp((int)$inv['nominal'])) ?>
      </div>
    </div>

    <div class="kv-list" style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-card);padding:6px 16px;">
      <div class="kv-row">
        <span style="color:var(--ink-sub);">No. Invoice</span>
        <strong class="tnum"><?= e($inv['no_invoice']) ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Status Tagihan</span>
        <span class="badge badge-emerald">LUNAS</span>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Metode Pembayaran</span>
        <strong><?= e($inv['metode_bayar']) ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Tanggal Dibayar</span>
        <strong class="tnum"><?= e(format_tgl_panjang((string)$inv['tanggal_bayar'])) ?></strong>
      </div>
      <div class="kv-row">
        <span style="color:var(--ink-sub);">Masa Aktif Premium</span>
        <strong class="text-emerald tnum">Aktif (<?= (int)$ctx['sisa_hari'] ?> hari tersisa)</strong>
      </div>
    </div>

    <div style="display:flex;flex-wrap:wrap;gap:10px;">
      <a href="dashboard.php" class="btn btn-primary">
        <?= svg_icon('grid', 15) ?>
        <span>Masuk ke Dashboard Premium</span>
      </a>
      <a href="invoice.php?id=<?= (int)$inv['id'] ?>" class="btn btn-secondary">
        <span>Lihat / Cetak Invoice</span>
      </a>
      <a href="langganan.php" class="btn btn-secondary">
        <span>Kembali ke Halaman Langganan</span>
      </a>
    </div>
  </section>

<?php else: ?>
  <section class="glass-card" style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:14px;">
    <div>
      <span class="badge badge-amber" style="margin-bottom:8px;">
        <?= svg_icon('alert', 12) ?>
        <span>MENUNGGU PEMBAYARAN &middot; BELUM PREMIUM</span>
      </span>
      <h2 class="card-title" style="font-size:20px;">Selesaikan pembayaran untuk mengaktifkan Premium</h2>
      <p class="card-sub">Sebelum tagihan ini dibayar, fitur operasional kedai belum terbuka.</p>
    </div>
    <div style="text-align:right;">
      <div style="font-size:11px;color:var(--ink-sub);font-weight:700;">TOTAL TAGIHAN</div>
      <div class="tnum text-emerald" style="font-family:var(--font-head);font-size:24px;font-weight:700;"><?= e(format_rp((int)$inv['nominal'])) ?></div>
    </div>
  </section>

  <section class="grid-sub-gate">
    <!-- Kiri: Panel Pembayaran (Langsung Tampil Instan per Metode) -->
    <div class="glass-card form-stack">
      <h3 class="card-title" style="font-size:16px;">Instruksi Pembayaran</h3>

      <form method="post" action="pembayaran.php?invoice=<?= (int)$inv['id'] ?>" class="form-stack pay-method-switch">
        <?= csrf_field() ?>
        <input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
        <input type="hidden" name="action" value="confirm_payment">

        <input type="radio" id="m_qris" name="metode_bayar" value="QRIS"
               style="position:absolute;opacity:0;width:1px;height:1px;pointer-events:none;margin:0;-webkit-appearance:none;appearance:none;"
               class="pay-radio pay-radio-qris"<?= !in_array($inv['metode_bayar'], ['Transfer Bank', 'E-Wallet'], true) ? ' checked' : '' ?>>
        <input type="radio" id="m_va" name="metode_bayar" value="Transfer Bank"
               style="position:absolute;opacity:0;width:1px;height:1px;pointer-events:none;margin:0;-webkit-appearance:none;appearance:none;"
               class="pay-radio pay-radio-va"<?= $inv['metode_bayar'] === 'Transfer Bank' ? ' checked' : '' ?>>
        <input type="radio" id="m_ew" name="metode_bayar" value="E-Wallet"
               style="position:absolute;opacity:0;width:1px;height:1px;pointer-events:none;margin:0;-webkit-appearance:none;appearance:none;"
               class="pay-radio pay-radio-ew"<?= $inv['metode_bayar'] === 'E-Wallet' ? ' checked' : '' ?>>

        <div class="field">
          <span style="font-size:12px;font-weight:600;">Metode Pembayaran</span>
          <div class="pay-tab-bar">
            <label for="m_qris" class="pay-tab pay-tab-qris">QRIS</label>
            <label for="m_va" class="pay-tab pay-tab-va">Transfer Bank</label>
            <label for="m_ew" class="pay-tab pay-tab-ew">E-Wallet</label>
          </div>
        </div>

        <div class="pay-panel pay-panel-qris pay-qr-box">
          <div style="font-size:12px;font-weight:700;color:var(--ink);">QRIS NetTable UMKM</div>
          <?= render_qris_svg($inv['no_invoice'] . '|' . $kid) ?>
          <div style="font-size:12px;color:var(--ink-sub);">
            ID Tagihan: <strong class="tnum"><?= e($inv['no_invoice']) ?></strong> &middot; Total: <strong class="tnum"><?= e(format_rp((int)$inv['nominal'])) ?></strong>
          </div>
        </div>

        <div class="pay-panel pay-panel-va pay-code-box">
          <div style="font-size:12px;font-weight:700;color:var(--ink);">Nomor Virtual Account (BCA / Mandiri)</div>
          <div class="pay-code-val tnum"><?= e($vaNumber) ?></div>
          <div style="font-size:12px;color:var(--ink-sub);">
            Atas Nama: <strong>NetTable &middot; <?= e($ctx['nama_kedai']) ?></strong> &middot; Nominal tepat: <strong class="tnum"><?= e(format_rp((int)$inv['nominal'])) ?></strong>
          </div>
        </div>

        <div class="pay-panel pay-panel-ew pay-code-box">
          <div style="font-size:12px;font-weight:700;color:var(--ink);">Kode Pembayaran E-Wallet (GoPay / DANA / OVO)</div>
          <div class="pay-code-val tnum"><?= e($ewalletCode) ?></div>
          <div style="font-size:12px;color:var(--ink-sub);">
            Selesaikan transfer menggunakan kode pembayaran di atas, lalu klik tombol konfirmasi di bawah.
          </div>
        </div>

        <button type="submit" class="btn btn-primary btn-block">
          <?= svg_icon('check', 16) ?>
          <span>Bayar Sekarang &amp; Aktifkan Premium (<?= e(format_rp((int)$inv['nominal'])) ?>)</span>
        </button>
      </form>

      <form method="post" action="pembayaran.php?invoice=<?= (int)$inv['id'] ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
        <input type="hidden" name="action" value="cancel_invoice">
        <button type="submit" class="btn btn-danger btn-block">
          <span>Batalkan Tagihan &amp; Kembali ke Langganan</span>
        </button>
      </form>
    </div>

    <!-- Kanan: Ringkasan Tagihan -->
    <div class="solid-card form-stack">
      <h3 class="card-title" style="font-size:16px;">Rincian Tagihan Kedai</h3>
      <div class="kv-list">
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Kedai / UMKM</span>
          <strong><?= e($ctx['nama_kedai']) ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">No. Invoice</span>
          <strong class="tnum"><?= e($inv['no_invoice']) ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Paket</span>
          <strong><?= e($inv['nama_paket']) ?></strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Masa Berlaku Baru</span>
          <strong>+30 Hari Premium</strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Opsi Pembayaran</span>
          <strong>QRIS / Transfer Bank / E-Wallet</strong>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Status Tagihan</span>
          <span class="badge badge-amber">Menunggu Pembayaran</span>
        </div>
        <div class="kv-row">
          <span style="color:var(--ink-sub);">Status Akun Sekarang</span>
          <strong class="<?= $ctx['sub_active'] ? 'text-emerald' : 'text-crimson' ?>">
            <?= !empty($ctx['is_trial']) ? 'Trial Gratis Aktif (Upgrade +30 Hari)' : ($ctx['sub_active'] ? 'Premium Aktif (Perpanjangan)' : 'Belum Premium (Terkunci)') ?>
          </strong>
        </div>
      </div>

      <p class="card-sub">Setelah tombol pembayaran dikonfirmasi, tagihan otomatis berubah menjadi Lunas dan seluruh menu Operasional Kedai langsung dapat digunakan.</p>
    </div>
  </section>
<?php endif; ?>

<?php render_layout_end('langganan', $ctx); ?>
