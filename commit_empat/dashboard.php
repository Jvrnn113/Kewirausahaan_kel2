<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/layout.php';

$pdo = get_db();
$ctx = require_active_subscription($pdo);
$kid = (int)$ctx['kedai_id'];

// Filter periode laporan
$preset = (string)($_GET['preset'] ?? 'bulan_ini');
$today = date('Y-m-d');
$dari = (string)($_GET['dari'] ?? '');
$sampai = (string)($_GET['sampai'] ?? '');

if ($preset === 'hari_ini') {
    $dari = $today;
    $sampai = $today;
} elseif ($preset === '7_hari') {
    $dari = date('Y-m-d', strtotime('-6 days'));
    $sampai = $today;
} elseif ($preset === 'semua') {
    $dari = '2000-01-01';
    $sampai = '2099-12-31';
} elseif ($preset === 'custom' && valid_date($dari) && valid_date($sampai)) {
    if ($dari > $sampai) {
        [$dari, $sampai] = [$sampai, $dari];
    }
} else {
    $preset = 'bulan_ini';
    $dari = date('Y-m-01');
    $sampai = date('Y-m-t');
}

$periodBadge = $preset === 'semua'
    ? 'Semua Periode'
    : (format_tgl_id($dari) . ' - ' . format_tgl_id($sampai));

// 1. Ringkasan transaksi per kedai_id
$txStmt = $pdo->prepare(
    "SELECT
       COALESCE(SUM(CASE WHEN tipe = 'pemasukan' THEN nominal ELSE 0 END), 0) AS total_masuk,
       COALESCE(SUM(CASE WHEN tipe = 'pengeluaran' THEN nominal ELSE 0 END), 0) AS total_keluar,
       COUNT(CASE WHEN tipe = 'pemasukan' THEN 1 END) AS jml_masuk,
       COUNT(CASE WHEN tipe = 'pengeluaran' THEN 1 END) AS jml_keluar
     FROM transaksi
     WHERE kedai_id = :kid AND tanggal BETWEEN :dari AND :sampai"
);
$txStmt->execute([':kid' => $kid, ':dari' => $dari, ':sampai' => $sampai]);
$txSum = $txStmt->fetch() ?: ['total_masuk' => 0, 'total_keluar' => 0, 'jml_masuk' => 0, 'jml_keluar' => 0];

// 2. Ringkasan waste & biaya receh per kedai_id
$wStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(total_kerugian), 0) AS total_waste, COUNT(*) AS jml_waste
     FROM pengeluaran_waste
     WHERE kedai_id = :kid AND tanggal BETWEEN :dari AND :sampai'
);
$wStmt->execute([':kid' => $kid, ':dari' => $dari, ':sampai' => $sampai]);
$wSum = $wStmt->fetch() ?: ['total_waste' => 0, 'jml_waste' => 0];

$totalMasuk = (int)$txSum['total_masuk'];
$totalKeluarRutin = (int)$txSum['total_keluar'];
$totalWaste = (int)$wSum['total_waste'];
$totalKeluarGabungan = $totalKeluarRutin + $totalWaste;
$saldoPeriode = $totalMasuk - $totalKeluarGabungan;
$saldoKasTotal = (int)$ctx['saldo_awal'] + $saldoPeriode;

// 3. Data grafik statistik (4 periode dalam rentang tanggal, atau 4 minggu bulan berjalan)
$chartStart = ($preset === 'semua') ? date('Y-m-01') : $dari;
$chartEnd = ($preset === 'semua') ? date('Y-m-t') : $sampai;
$tsStart = strtotime($chartStart);
$tsEnd = strtotime($chartEnd);
$totalDays = max(1, (int)(($tsEnd - $tsStart) / 86400) + 1);
$step = max(1, (int)ceil($totalDays / 4));

$buckets = [];
for ($i = 0; $i < 4; $i++) {
    $bStartTs = $tsStart + ($i * $step * 86400);
    $bEndTs = ($i === 3) ? $tsEnd : min($tsEnd, $bStartTs + (($step - 1) * 86400));
    if ($bStartTs > $tsEnd) {
        $bStartTs = $tsEnd;
        $bEndTs = $tsEnd;
    }
    $bStart = date('Y-m-d', $bStartTs);
    $bEnd = date('Y-m-d', $bEndTs);

    $qInOut = $pdo->prepare(
        "SELECT
           COALESCE(SUM(CASE WHEN tipe = 'pemasukan' THEN nominal ELSE 0 END), 0) AS masuk,
           COALESCE(SUM(CASE WHEN tipe = 'pengeluaran' THEN nominal ELSE 0 END), 0) AS keluar
         FROM transaksi
         WHERE kedai_id = :kid AND tanggal BETWEEN :s AND :e"
    );
    $qInOut->execute([':kid' => $kid, ':s' => $bStart, ':e' => $bEnd]);
    $r1 = $qInOut->fetch() ?: ['masuk' => 0, 'keluar' => 0];

    $qW = $pdo->prepare(
        'SELECT COALESCE(SUM(total_kerugian), 0) AS waste
         FROM pengeluaran_waste
         WHERE kedai_id = :kid AND tanggal BETWEEN :s AND :e'
    );
    $qW->execute([':kid' => $kid, ':s' => $bStart, ':e' => $bEnd]);
    $r2 = $qW->fetch() ?: ['waste' => 0];

    $label = ($totalDays <= 1)
        ? ('Slot ' . ($i + 1))
        : (date('j', $bStartTs) . '-' . date('j M', $bEndTs));
    $buckets[] = [
        'label' => $label,
        'masuk' => (int)$r1['masuk'],
        'keluar' => (int)$r1['keluar'] + (int)$r2['waste'],
    ];
}

$maxVal = 0;
foreach ($buckets as $bk) {
    $maxVal = max($maxVal, $bk['masuk'], $bk['keluar']);
}
$chartScale = $maxVal > 0 ? $maxVal : 1;

// 4. Rekap per kategori
$catStmt = $pdo->prepare(
    'SELECT kategori, tipe, COUNT(*) AS jml, SUM(nominal) AS total
     FROM transaksi
     WHERE kedai_id = :kid AND tanggal BETWEEN :dari AND :sampai
     GROUP BY kategori, tipe
     ORDER BY tipe ASC, total DESC'
);
$catStmt->execute([':kid' => $kid, ':dari' => $dari, ':sampai' => $sampai]);
$recapRows = $catStmt->fetchAll();

if ($totalWaste > 0) {
    $recapRows[] = [
        'kategori' => 'Bahan Rusak (Waste) & Biaya Receh',
        'tipe' => 'waste',
        'jml' => (int)$wSum['jml_waste'],
        'total' => $totalWaste,
    ];
}

render_layout_start('Dashboard & Laporan', 'dashboard', $ctx, $periodBadge);
?>

<section class="filter-bar">
  <div class="chip-row">
    <a href="dashboard.php?preset=hari_ini" class="chip<?= $preset === 'hari_ini' ? ' is-active' : '' ?>">Hari Ini</a>
    <a href="dashboard.php?preset=7_hari" class="chip<?= $preset === '7_hari' ? ' is-active' : '' ?>">7 Hari</a>
    <a href="dashboard.php?preset=bulan_ini" class="chip<?= $preset === 'bulan_ini' ? ' is-active' : '' ?>">Bulan Ini</a>
    <a href="dashboard.php?preset=semua" class="chip<?= $preset === 'semua' ? ' is-active' : '' ?>">Semua</a>

    <form method="get" action="dashboard.php" class="date-range-form">
      <input type="hidden" name="preset" value="custom">
      <input type="date" name="dari" aria-label="Tanggal mulai" class="input" value="<?= e($preset === 'semua' ? date('Y-m-01') : $dari) ?>" required>
      <span style="font-size:12px;color:var(--ink-sub);">s.d.</span>
      <input type="date" name="sampai" aria-label="Tanggal selesai" class="input" value="<?= e($preset === 'semua' ? date('Y-m-t') : $sampai) ?>" required>
      <button type="submit" class="btn btn-secondary btn-sm">Terapkan</button>
    </form>
  </div>

  <a href="transaksi.php?mode=form" class="btn btn-primary">
    <?= svg_icon('plus', 15) ?>
    <span>Catat Transaksi Baru</span>
  </a>
</section>

<section class="summary-asymmetric">
  <div class="glass-card">
    <div style="font-size:13px;font-weight:600;color:var(--ink-sub);">Sisa Saldo Bersih (<?= e($periodBadge) ?>)</div>
    <div class="metric-hero-val tnum"><?= e(format_rp($saldoPeriode)) ?></div>
    <p class="card-sub">
      Selisih uang masuk dikurangi pengeluaran rutin dan waste periode ini.
      <?php if ((int)$ctx['saldo_awal'] !== 0): ?>
        Total kas termasuk saldo awal (<?= e(format_rp((int)$ctx['saldo_awal'])) ?>): <strong class="tnum"><?= e(format_rp($saldoKasTotal)) ?></strong>.
      <?php endif; ?>
    </p>
  </div>

  <div class="solid-card">
    <span class="badge badge-emerald">
      <?= svg_icon('arrow_up', 12) ?>
      <span>Total Duit Masuk</span>
    </span>
    <div class="metric-val text-emerald tnum"><?= e(format_rp($totalMasuk)) ?></div>
    <p class="card-sub"><?= (int)$txSum['jml_masuk'] ?> transaksi pemasukan tercatat</p>
  </div>

  <div class="solid-card">
    <span class="badge badge-crimson">
      <?= svg_icon('arrow_down', 12) ?>
      <span>Total Keluar &amp; Waste</span>
    </span>
    <div class="metric-val text-crimson tnum"><?= e(format_rp($totalKeluarGabungan)) ?></div>
    <p class="card-sub">
      <?= (int)$txSum['jml_keluar'] ?> keluar rutin + <strong class="tnum"><?= e(format_rp($totalWaste)) ?></strong> waste/receh
    </p>
  </div>
</section>

<section class="solid-card">
  <div class="chart-header">
    <h2 class="card-title" style="font-size:15px;">Bagaimana perbandingan uang masuk dan keluar pada periode <?= e($periodBadge) ?>?</h2>
    <div class="chart-legend">
      <span class="legend-item"><span class="legend-dot" style="background:var(--emerald);"></span>Masuk</span>
      <span class="legend-item"><span class="legend-dot" style="background:var(--crimson);"></span>Keluar + Waste</span>
    </div>
  </div>

  <?php if ($maxVal === 0): ?>
    <div class="empty-state">
      <div class="empty-circle"><?= svg_icon('grid', 24) ?></div>
      <div class="card-title">Belum ada data grafik pada periode ini</div>
      <p class="card-sub">Catat pemasukan, pengeluaran, atau waste agar grafik perbandingan muncul otomatis.</p>
    </div>
  <?php else: ?>
    <div class="bar-chart">
      <div class="chart-yaxis tnum">
        <span><?= e(format_rp($chartScale)) ?></span>
        <span><?= e(format_rp((int)round($chartScale * 0.5))) ?></span>
        <span>Rp 0</span>
      </div>
      <div class="chart-plot">
        <?php foreach ($buckets as $bk): ?>
          <?php
            $hIn = $bk['masuk'] > 0 ? max(4, (int)round(($bk['masuk'] / $chartScale) * 130)) : 2;
            $hOut = $bk['keluar'] > 0 ? max(4, (int)round(($bk['keluar'] / $chartScale) * 130)) : 2;
          ?>
          <div class="bar-cluster">
            <div class="bar-pair">
              <div class="bar-col">
                <?php if ($bk['masuk'] > 0): ?>
                  <span class="bar-val text-emerald tnum"><?= e(number_format($bk['masuk'] / 1000, 0, ',', '.')) ?>rb</span>
                <?php endif; ?>
                <div class="bar-fill bar-in" style="height:<?= $hIn ?>px;" title="Masuk: <?= e(format_rp($bk['masuk'])) ?>"></div>
              </div>
              <div class="bar-col">
                <?php if ($bk['keluar'] > 0): ?>
                  <span class="bar-val text-crimson tnum"><?= e(number_format($bk['keluar'] / 1000, 0, ',', '.')) ?>rb</span>
                <?php endif; ?>
                <div class="bar-fill bar-out" style="height:<?= $hOut ?>px;" title="Keluar + Waste: <?= e(format_rp($bk['keluar'])) ?>"></div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="chart-xlabels">
        <?php foreach ($buckets as $bk): ?>
          <span><?= e($bk['label']) ?></span>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>
</section>

<section class="solid-card">
  <div class="chart-header" style="margin-bottom:12px;">
    <h2 class="card-title" style="font-size:15px;">Rekap Laporan per Kategori (<?= e($periodBadge) ?>)</h2>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="laporan_pdf.php?dari=<?= urlencode($dari) ?>&amp;sampai=<?= urlencode($sampai) ?>" target="_blank" class="btn btn-secondary btn-sm">
        <?= svg_icon('card', 14) ?>
        <span>Lihat Nota PDF</span>
      </a>
      <a href="laporan_pdf.php?dari=<?= urlencode($dari) ?>&amp;sampai=<?= urlencode($sampai) ?>&amp;dl=1" class="btn btn-primary btn-sm">
        <?= svg_icon('download', 14) ?>
        <span>Unduh PDF</span>
      </a>
    </div>
  </div>

  <?php if (empty($recapRows)): ?>
    <div class="empty-state">
      <div class="empty-circle"><?= svg_icon('wallet', 24) ?></div>
      <div class="card-title">Belum ada transaksi di periode ini</div>
      <p class="card-sub">Catatan pemasukan, pengeluaran, dan waste yang Anda input akan dirangkum otomatis berdasarkan kategori di sini.</p>
    </div>
  <?php else: ?>
    <div class="desktop-table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Kategori</th>
            <th>Tipe</th>
            <th>Jumlah Catatan</th>
            <th>Total Nominal</th>
            <th>Porsi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recapRows as $rc): ?>
            <?php
              $isIn = ($rc['tipe'] === 'pemasukan');
              $isWaste = ($rc['tipe'] === 'waste');
              $denom = $isIn ? max(1, $totalMasuk) : max(1, $totalKeluarGabungan);
              $pct = number_format(((int)$rc['total'] / $denom) * 100, 1, ',', '.') . '% ' . ($isIn ? 'Masuk' : 'Keluar');
            ?>
            <tr>
              <td><strong><?= e($rc['kategori']) ?></strong></td>
              <td>
                <span class="badge <?= $isIn ? 'badge-emerald' : ($isWaste ? 'badge-amber' : 'badge-crimson') ?>">
                  <?= $isIn ? 'Pemasukan' : ($isWaste ? 'Waste / Receh' : 'Pengeluaran') ?>
                </span>
              </td>
              <td class="tnum"><?= (int)$rc['jml'] ?> catatan</td>
              <td class="tnum <?= $isIn ? 'text-emerald' : ($isWaste ? 'text-amber' : 'text-crimson') ?>">
                <strong><?= $isIn ? '+ ' : '- ' ?><?= e(format_rp((int)$rc['total'])) ?></strong>
              </td>
              <td class="tnum"><?= e($pct) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="mobile-cards-list">
      <?php foreach ($recapRows as $rc): ?>
        <?php $isIn = ($rc['tipe'] === 'pemasukan'); ?>
        <div class="m-tx-card">
          <div class="m-tx-top">
            <div>
              <strong style="font-size:13px;"><?= e($rc['kategori']) ?></strong>
              <div style="font-size:11px;color:var(--ink-sub);"><?= (int)$rc['jml'] ?> catatan</div>
            </div>
            <strong class="tnum <?= $isIn ? 'text-emerald' : 'text-crimson' ?>"><?= $isIn ? '+ ' : '- ' ?><?= e(format_rp((int)$rc['total'])) ?></strong>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php render_layout_end('dashboard', $ctx); ?>
