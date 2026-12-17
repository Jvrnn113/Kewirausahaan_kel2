<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$pdo = get_db();
$ctx = require_active_subscription($pdo);
$kid = (int)$ctx['kedai_id'];

$dari = (string)($_GET['dari'] ?? date('Y-m-01'));
$sampai = (string)($_GET['sampai'] ?? date('Y-m-t'));
if (!valid_date($dari)) {
    $dari = '2000-01-01';
}
if (!valid_date($sampai)) {
    $sampai = '2099-12-31';
}
if ($dari > $sampai) {
    [$dari, $sampai] = [$sampai, $dari];
}

$isSemua = ($dari <= '2000-01-01' && $sampai >= '2099-12-31');
$periodeLabel = $isSemua
    ? 'Semua Periode'
    : (format_tgl_id($dari) . ' s.d. ' . format_tgl_id($sampai));

// 1. Ringkasan transaksi periode terpilih (isolasi kedai_id)
$txSumStmt = $pdo->prepare(
    "SELECT
       COALESCE(SUM(CASE WHEN tipe = 'pemasukan' THEN nominal ELSE 0 END), 0) AS total_masuk,
       COALESCE(SUM(CASE WHEN tipe = 'pengeluaran' THEN nominal ELSE 0 END), 0) AS total_keluar,
       COUNT(CASE WHEN tipe = 'pemasukan' THEN 1 END) AS jml_masuk,
       COUNT(CASE WHEN tipe = 'pengeluaran' THEN 1 END) AS jml_keluar
     FROM transaksi
     WHERE kedai_id = :kid AND tanggal BETWEEN :d AND :s"
);
$txSumStmt->execute([':kid' => $kid, ':d' => $dari, ':s' => $sampai]);
$txSum = $txSumStmt->fetch() ?: ['total_masuk' => 0, 'total_keluar' => 0, 'jml_masuk' => 0, 'jml_keluar' => 0];

// 2. Ringkasan waste & biaya receh
$wSumStmt = $pdo->prepare(
    'SELECT
       COALESCE(SUM(total_kerugian), 0) AS total_waste,
       COALESCE(SUM(CASE WHEN jenis = "bahan_rusak" THEN total_kerugian ELSE 0 END), 0) AS total_rusak,
       COALESCE(SUM(CASE WHEN jenis = "biaya_receh" THEN total_kerugian ELSE 0 END), 0) AS total_receh,
       COUNT(*) AS jml_waste
     FROM pengeluaran_waste
     WHERE kedai_id = :kid AND tanggal BETWEEN :d AND :s'
);
$wSumStmt->execute([':kid' => $kid, ':d' => $dari, ':s' => $sampai]);
$wSum = $wSumStmt->fetch() ?: ['total_waste' => 0, 'total_rusak' => 0, 'total_receh' => 0, 'jml_waste' => 0];

$totalMasuk = (int)$txSum['total_masuk'];
$totalKeluarRutin = (int)$txSum['total_keluar'];
$totalWaste = (int)$wSum['total_waste'];
$totalRusak = (int)$wSum['total_rusak'];
$totalReceh = (int)$wSum['total_receh'];
$totalKeluarGabungan = $totalKeluarRutin + $totalWaste;
$saldoPeriode = $totalMasuk - $totalKeluarGabungan;
$saldoAwal = (int)$ctx['saldo_awal'];
$saldoAkhir = $saldoAwal + $saldoPeriode;

// 3. Rekap per kategori
$catStmt = $pdo->prepare(
    'SELECT kategori, tipe, COUNT(*) AS jml, SUM(nominal) AS total
     FROM transaksi
     WHERE kedai_id = :kid AND tanggal BETWEEN :d AND :s
     GROUP BY kategori, tipe
     ORDER BY tipe ASC, total DESC'
);
$catStmt->execute([':kid' => $kid, ':d' => $dari, ':s' => $sampai]);
$recapRows = $catStmt->fetchAll();
if ($totalWaste > 0) {
    $recapRows[] = [
        'kategori' => 'Bahan Rusak (Waste) & Biaya Receh',
        'tipe' => 'waste',
        'jml' => (int)$wSum['jml_waste'],
        'total' => $totalWaste,
    ];
}

// 4. Rincian item transaksi & waste/receh kronologis
$txListStmt = $pdo->prepare(
    'SELECT id, tanggal, tipe, kategori, keterangan, nominal
     FROM transaksi
     WHERE kedai_id = :kid AND tanggal BETWEEN :d AND :s
     ORDER BY tanggal DESC, id DESC'
);
$txListStmt->execute([':kid' => $kid, ':d' => $dari, ':s' => $sampai]);
$txRows = $txListStmt->fetchAll();

$wListStmt = $pdo->prepare(
    'SELECT id, tanggal, jenis, nama_item, jumlah, satuan, harga_satuan, total_kerugian, alasan
     FROM pengeluaran_waste
     WHERE kedai_id = :kid AND tanggal BETWEEN :d AND :s
     ORDER BY tanggal DESC, id DESC'
);
$wListStmt->execute([':kid' => $kid, ':d' => $dari, ':s' => $sampai]);
$wasteRows = $wListStmt->fetchAll();

$allItems = [];
foreach ($txRows as $r) {
    $allItems[] = [
        'tanggal' => $r['tanggal'],
        'sort_id' => (int)$r['id'],
        'modul' => $r['tipe'] === 'pemasukan' ? 'Masuk' : 'Keluar',
        'judul' => $r['keterangan'] !== '' ? $r['keterangan'] : $r['kategori'],
        'sub' => $r['kategori'],
        'signed' => $r['tipe'] === 'pemasukan' ? (int)$r['nominal'] : -(int)$r['nominal'],
    ];
}
foreach ($wasteRows as $w) {
    $jLabel = $w['jenis'] === 'bahan_rusak' ? 'Waste' : 'Receh';
    $detail = format_qty($w['jumlah']) . ' ' . $w['satuan'] . ' x ' . format_rp((int)$w['harga_satuan']);
    if ($w['alasan'] !== '') {
        $detail .= ' - ' . $w['alasan'];
    }
    $allItems[] = [
        'tanggal' => $w['tanggal'],
        'sort_id' => (int)$w['id'],
        'modul' => $jLabel,
        'judul' => $w['nama_item'],
        'sub' => $detail,
        'signed' => -(int)$w['total_kerugian'],
    ];
}
usort($allItems, static function (array $a, array $b): int {
    $cmp = strcmp($b['tanggal'], $a['tanggal']);
    return $cmp !== 0 ? $cmp : ($b['sort_id'] <=> $a['sort_id']);
});

/**
 * Generator PDF 1.4 murni PHP (tanpa pustaka eksternal) bertema nota keuangan rapi A4.
 */
final class NetTablePdfNota
{
    private const PAGE_W = 595.28;
    private const PAGE_H = 841.89;
    private const MARGIN_L = 42.0;
    private const MARGIN_R = 42.0;
    private const CONTENT_W = 511.28;

    /** @var string[] */
    private array $pages = [];
    private string $cur = '';
    private float $y = 0.0;
    private string $headerTitle = '';

    /** @var array<int,int> */
    private static array $wReg = [
        32=>278,33=>278,34=>355,35=>556,36=>556,37=>889,38=>667,39=>191,40=>333,41=>333,42=>389,43=>584,44=>278,45=>333,46=>278,47=>278,
        48=>556,49=>556,50=>556,51=>556,52=>556,53=>556,54=>556,55=>556,56=>556,57=>556,58=>278,59=>278,60=>584,61=>584,62=>584,63=>556,
        64=>1015,65=>667,66=>667,67=>722,68=>722,69=>667,70=>611,71=>778,72=>722,73=>278,74=>500,75=>667,76=>556,77=>833,78=>722,79=>778,
        80=>667,81=>778,82=>722,83=>667,84=>611,85=>722,86=>667,87=>944,88=>667,89=>667,90=>611,91=>278,92=>278,93=>278,94=>469,95=>556,
        96=>333,97=>556,98=>556,99=>500,100=>556,101=>556,102=>278,103=>556,104=>556,105=>222,106=>222,107=>500,108=>222,109=>833,110=>556,111=>556,
        112=>556,113=>556,114=>333,115=>500,116=>278,117=>556,118=>500,119=>722,120=>500,121=>500,122=>500,123=>334,124=>260,125=>334,126=>584,
    ];
    /** @var array<int,int> */
    private static array $wBold = [
        32=>278,33=>333,34=>474,35=>556,36=>556,37=>889,38=>722,39=>238,40=>333,41=>333,42=>389,43=>584,44=>278,45=>333,46=>278,47=>278,
        48=>556,49=>556,50=>556,51=>556,52=>556,53=>556,54=>556,55=>556,56=>556,57=>556,58=>333,59=>333,60=>584,61=>584,62=>584,63=>611,
        64=>975,65=>722,66=>722,67=>722,68=>722,69=>667,70=>611,71=>778,72=>722,73=>278,74=>556,75=>722,76=>611,77=>833,78=>722,79=>778,
        80=>667,81=>778,82=>722,83=>667,84=>611,85=>722,86=>667,87=>944,88=>667,89=>667,90=>611,91=>333,92=>278,93=>333,94=>584,95=>556,
        96=>333,97=>556,98=>611,99=>556,100=>611,101=>556,102=>333,103=>611,104=>611,105=>278,106=>278,107=>556,108=>278,109=>889,110=>611,111=>611,
        112=>611,113=>611,114=>389,115=>556,116=>333,117=>611,118=>556,119=>778,120=>556,121=>556,122=>500,123=>389,124=>280,125=>389,126=>584,
    ];

    public function __construct(string $headerTitle)
    {
        $this->headerTitle = $headerTitle;
        $this->newPage(true);
    }

    public function getY(): float
    {
        return $this->y;
    }

    public function setY(float $y): void
    {
        $this->y = $y;
    }

    public function cleanText(string $s): string
    {
        $s = str_replace(["\r", "\n", "\t"], [' ', ' ', ' '], $s);
        $conv = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        if ($conv !== false) {
            $s = $conv;
        }
        return trim((string)preg_replace('/\s+/', ' ', $s));
    }

    private function esc(string $s): string
    {
        $s = $this->cleanText($s);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    public function strWidth(string $text, float $size, bool $bold = false): float
    {
        $text = $this->cleanText($text);
        $tbl = $bold ? self::$wBold : self::$wReg;
        $sum = 0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($text[$i]);
            $sum += $tbl[$ord] ?? 556;
        }
        return ($sum * $size) / 1000.0;
    }

    public function fitText(string $text, float $maxWidth, float $size, bool $bold = false): string
    {
        $text = $this->cleanText($text);
        if ($this->strWidth($text, $size, $bold) <= $maxWidth) {
            return $text;
        }
        $ell = '...';
        $ellW = $this->strWidth($ell, $size, $bold);
        $len = strlen($text);
        while ($len > 0 && ($this->strWidth(substr($text, 0, $len), $size, $bold) + $ellW) > $maxWidth) {
            $len--;
        }
        return rtrim(substr($text, 0, $len)) . $ell;
    }

    public function ensureSpace(float $needHeight, ?callable $onNewPage = null): void
    {
        // Jaga batas bawah 64pt agar rapi dan tidak bertabrakan dengan footer
        if (($this->y + $needHeight) > (self::PAGE_H - 64.0)) {
            $this->newPage(false);
            if ($onNewPage !== null) {
                $onNewPage($this);
            }
        }
    }

    private function py(float $topY): float
    {
        return self::PAGE_H - $topY;
    }

    public function newPage(bool $isFirst = false): void
    {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
        }
        $this->cur = '';
        // Garis bingkai nota A4 luar tipis dan rapi
        $this->rect(30.0, 26.0, self::PAGE_W - 60.0, self::PAGE_H - 52.0, null, [0.85, 0.88, 0.91], 0.75);
        if ($isFirst) {
            $this->y = 40.0;
        } else {
            $this->y = 42.0;
            $this->text(self::MARGIN_L, $this->y + 10.0, $this->headerTitle . ' (Lanjutan)', 9.0, true, [0.18, 0.44, 0.34]);
            $this->y += 18.0;
            $this->dashedHLine(self::MARGIN_L, $this->y, self::PAGE_W - self::MARGIN_R);
            $this->y += 12.0;
        }
    }

    public function rect(float $x, float $topY, float $w, float $h, ?array $fillRgb = null, ?array $strokeRgb = null, float $lw = 0.6): void
    {
        $by = self::PAGE_H - $topY - $h;
        $op = '';
        if ($fillRgb !== null && $strokeRgb !== null) {
            $op = 'B';
        } elseif ($fillRgb !== null) {
            $op = 'f';
        } elseif ($strokeRgb !== null) {
            $op = 'S';
        } else {
            return;
        }
        $this->cur .= "q\n";
        if ($fillRgb !== null) {
            $this->cur .= sprintf("%.3F %.3F %.3F rg\n", $fillRgb[0], $fillRgb[1], $fillRgb[2]);
        }
        if ($strokeRgb !== null) {
            $this->cur .= sprintf("%.3F %.3F %.3F RG %.2F w\n", $strokeRgb[0], $strokeRgb[1], $strokeRgb[2], $lw);
        }
        $this->cur .= sprintf("%.2F %.2F %.2F %.2F re %s\nQ\n", $x, $by, $w, $h, $op);
    }

    public function hLine(float $x1, float $topY, float $x2, array $rgb = [0.80, 0.84, 0.88], float $lw = 0.7): void
    {
        $y = $this->py($topY);
        $this->cur .= sprintf(
            "q %.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S Q\n",
            $rgb[0], $rgb[1], $rgb[2], $lw, $x1, $y, $x2, $y
        );
    }

    public function dashedHLine(float $x1, float $topY, float $x2, array $rgb = [0.70, 0.76, 0.82], float $lw = 0.7): void
    {
        $y = $this->py($topY);
        $this->cur .= sprintf(
            "q %.3F %.3F %.3F RG %.2F w [3 2] 0 d %.2F %.2F m %.2F %.2F l S Q\n",
            $rgb[0], $rgb[1], $rgb[2], $lw, $x1, $y, $x2, $y
        );
    }

    public function text(float $x, float $baselineTopY, string $txt, float $size = 10.0, bool $bold = false, array $rgb = [0.09, 0.12, 0.17]): void
    {
        $font = $bold ? '/F2' : '/F1';
        $y = $this->py($baselineTopY);
        $this->cur .= sprintf(
            "BT %s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET\n",
            $font, $size, $rgb[0], $rgb[1], $rgb[2], $x, $y, $this->esc($txt)
        );
    }

    public function textRight(float $rightX, float $baselineTopY, string $txt, float $size = 10.0, bool $bold = false, array $rgb = [0.09, 0.12, 0.17]): void
    {
        $w = $this->strWidth($txt, $size, $bold);
        $this->text($rightX - $w, $baselineTopY, $txt, $size, $bold, $rgb);
    }

    public function textCenter(float $centerX, float $baselineTopY, string $txt, float $size = 10.0, bool $bold = false, array $rgb = [0.09, 0.12, 0.17]): void
    {
        $w = $this->strWidth($txt, $size, $bold);
        $this->text($centerX - ($w / 2.0), $baselineTopY, $txt, $size, $bold, $rgb);
    }

    public function notaLeaderRow(float $x1, float $x2, float $baselineTopY, string $label, string $value, float $size = 10.0, bool $bold = false, array $valRgb = [0.09, 0.12, 0.17]): void
    {
        $lblRgb = $bold ? [0.06, 0.10, 0.16] : [0.22, 0.27, 0.34];
        $this->text($x1, $baselineTopY, $label, $size, $bold, $lblRgb);
        $this->textRight($x2, $baselineTopY, $value, $size, $bold, $valRgb);

        $lw = $this->strWidth($label, $size, $bold);
        $vw = $this->strWidth($value, $size, $bold);
        $dotStart = $x1 + $lw + 6.0;
        $dotEnd = $x2 - $vw - 6.0;
        if ($dotEnd > $dotStart + 10.0) {
            $dots = '';
            $dw = $this->strWidth('.', $size, false);
            $step = max(3.5, $dw + 1.5);
            for ($dx = $dotStart; $dx < $dotEnd; $dx += $step) {
                $this->text($dx, $baselineTopY, '.', $size, false, [0.68, 0.73, 0.79]);
            }
        }
    }

    public function buildBytes(string $footerMeta): string
    {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
            $this->cur = '';
        }
        $totalPages = count($this->pages);
        $pageStreams = [];
        foreach ($this->pages as $idx => $content) {
            $num = $idx + 1;
            $foot = $content;
            $footY = self::PAGE_H - 36.0;
            $lY = self::PAGE_H - ($footY - 12.0);
            $bY = self::PAGE_H - $footY;
            $foot .= sprintf("q 0.85 0.88 0.91 RG 0.60 w 42.00 %.2F m 553.28 %.2F l S Q\n", $lY, $lY);
            $foot .= sprintf("BT /F1 8.00 Tf 0.42 0.47 0.54 rg 42.00 %.2F Td (%s) Tj ET\n", $bY, $this->esc($footerMeta));
            $pgTxt = "Halaman {$num} dari {$totalPages}";
            $pw = $this->strWidth($pgTxt, 8.0, false);
            $foot .= sprintf("BT /F1 8.00 Tf 0.42 0.47 0.54 rg %.2F %.2F Td (%s) Tj ET\n", 553.28 - $pw, $bY, $this->esc($pgTxt));
            $pageStreams[] = $foot;
        }

        // Objects:
        // 1: Catalog, 2: Pages, 3: F1 Helvetica, 4: F2 Helvetica-Bold, then pairs of (Page, ContentStream)
        $objs = [];
        $pageObjIds = [];
        $nextId = 5;
        foreach ($pageStreams as $ps) {
            $pageObjIds[] = $nextId;
            $nextId += 2;
        }

        $kidsStr = implode(' ', array_map(static fn(int $id): string => $id . ' 0 R', $pageObjIds));
        $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objs[2] = "<< /Type /Pages /Kids [ {$kidsStr} ] /Count {$totalPages} >>";
        $objs[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objs[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";

        foreach ($pageStreams as $idx => $stream) {
            $pId = 5 + ($idx * 2);
            $cId = $pId + 1;
            $objs[$pId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$cId} 0 R >>";
            $len = strlen($stream);
            $objs[$cId] = "<< /Length {$len} >>\nstream\n{$stream}endstream";
        }

        ksort($objs);
        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $count = count($objs) + 1;
        $pdf .= "xref\n0 {$count}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
        return $pdf;
    }
}

$noLaporan = 'RKP-' . date('Ymd') . '-' . str_pad((string)$kid, 3, '0', STR_PAD_LEFT);
$tglCetak = format_tgl_panjang(date('Y-m-d'));

$pdf = new NetTablePdfNota('Nota Laporan Keuangan - ' . $ctx['nama_kedai']);
$L = 42.0;
$R = 553.28;
$W = $R - $L;

// Header Banner Nota NetTable
$pdf->rect($L, 40.0, $W, 66.0, [0.94, 0.98, 0.96], [0.75, 0.87, 0.82], 0.8);
// Logo hijau kotak "N"
$pdf->rect($L + 14.0, 54.0, 32.0, 32.0, [0.18, 0.44, 0.34], null);
$pdf->textCenter($L + 30.0, 76.0, 'N', 16.0, true, [1.0, 1.0, 1.0]);

$pdf->text($L + 56.0, 65.0, 'NetTable', 16.0, true, [0.09, 0.14, 0.20]);
$pdf->text($L + 56.0, 81.0, 'NOTA LAPORAN KEUANGAN KEDAI UMKM', 8.5, true, [0.18, 0.44, 0.34]);
$pdf->text($L + 56.0, 93.0, 'Ringkasan kas masuk, keluar, biaya receh & bahan rusak', 8.0, false, [0.35, 0.42, 0.50]);

$pdf->textRight($R - 14.0, 63.0, $noLaporan, 10.5, true, [0.09, 0.14, 0.20]);
$pdf->textRight($R - 14.0, 78.0, 'Cetak: ' . $tglCetak, 8.5, false, [0.35, 0.42, 0.50]);
$pdf->textRight($R - 14.0, 92.0, 'ID Kedai: KED-' . str_pad((string)$kid, 3, '0', STR_PAD_LEFT), 8.5, false, [0.35, 0.42, 0.50]);

$pdf->setY(118.0);

// Identitas Kedai (Gaya Nota 2 Kolom)
$y = $pdf->getY();
$pdf->text($L, $y + 10.0, 'Kedai / UMKM', 8.5, false, [0.40, 0.46, 0.53]);
$pdf->text($L + 78.0, $y + 10.0, ': ' . $pdf->fitText((string)$ctx['nama_kedai'], 190.0, 9.5, true), 9.5, true);
$pdf->text($L, $y + 24.0, 'Pemilik', 8.5, false, [0.40, 0.46, 0.53]);
$pdf->text($L + 78.0, $y + 24.0, ': ' . $pdf->fitText((string)$ctx['nama_pemilik'], 190.0, 9.0, false), 9.0, false);

$pdf->text($L + 265.0, $y + 10.0, 'Periode', 8.5, false, [0.40, 0.46, 0.53]);
$pdf->text($L + 332.0, $y + 10.0, ': ' . $pdf->fitText($periodeLabel, 178.0, 9.0, true), 9.0, true);
$pdf->text($L + 265.0, $y + 24.0, 'Kategori Usaha', 8.5, false, [0.40, 0.46, 0.53]);
$pdf->text($L + 332.0, $y + 24.0, ': ' . $pdf->fitText((string)$ctx['kategori_usaha'], 178.0, 9.0, false), 9.0, false);

$y += 34.0;
if (!empty($ctx['no_whatsapp']) || !empty($ctx['alamat'])) {
    $kontak = trim((string)($ctx['no_whatsapp'] ?? ''));
    $almt = trim((string)($ctx['alamat'] ?? ''));
    $infoBar = trim(($kontak !== '' ? 'WA: ' . $kontak : '') . ($kontak !== '' && $almt !== '' ? '  |  ' : '') . ($almt !== '' ? 'Alamat: ' . $almt : ''));
    $pdf->text($L, $y + 4.0, 'Kontak / Lokasi', 8.5, false, [0.40, 0.46, 0.53]);
    $pdf->text($L + 78.0, $y + 4.0, ': ' . $pdf->fitText($infoBar, $W - 84.0, 8.5, false), 8.5, false);
    $y += 14.0;
}

$pdf->dashedHLine($L, $y + 4.0, $R);
$y += 16.0;

// Kotak Nota Ringkasan Keuangan
$boxH = $saldoAwal !== 0 ? 114.0 : 96.0;
$pdf->rect($L, $y, $W, $boxH, [0.98, 0.99, 0.99], [0.80, 0.85, 0.88], 0.8);
$pdf->text($L + 14.0, $y + 18.0, 'RINGKASAN KEUANGAN PERIODE', 9.5, true, [0.18, 0.44, 0.34]);

$ry = $y + 36.0;
$pdf->notaLeaderRow(
    $L + 14.0, $R - 14.0, $ry,
    'Total Duit Masuk (' . (int)$txSum['jml_masuk'] . ' catatan)',
    '+ ' . format_rp($totalMasuk),
    9.5, false, [0.09, 0.48, 0.33]
);
$ry += 16.0;
$pdf->notaLeaderRow(
    $L + 14.0, $R - 14.0, $ry,
    'Pengeluaran Rutin (' . (int)$txSum['jml_keluar'] . ' catatan)',
    '- ' . format_rp($totalKeluarRutin),
    9.5, false, [0.68, 0.14, 0.22]
);
$ry += 16.0;
$pdf->notaLeaderRow(
    $L + 14.0, $R - 14.0, $ry,
    'Biaya Receh & Bahan Rusak / Waste (' . (int)$wSum['jml_waste'] . ' catatan)',
    '- ' . format_rp($totalWaste),
    9.5, false, [0.71, 0.33, 0.04]
);
$ry += 8.0;
$pdf->dashedHLine($L + 14.0, $ry, $R - 14.0);
$ry += 16.0;

$saldoColor = $saldoPeriode >= 0 ? [0.09, 0.48, 0.33] : [0.68, 0.14, 0.22];
$pdf->notaLeaderRow(
    $L + 14.0, $R - 14.0, $ry,
    'SISA SALDO BERSIH PERIODE INI',
    format_rp($saldoPeriode),
    11.0, true, $saldoColor
);
if ($saldoAwal !== 0) {
    $ry += 16.0;
    $pdf->notaLeaderRow(
        $L + 14.0, $R - 14.0, $ry,
        'Total Kas (Saldo Awal ' . format_rp($saldoAwal) . ' + Saldo Periode)',
        format_rp($saldoAkhir),
        9.0, true, [0.12, 0.18, 0.25]
    );
}

$pdf->setY($y + $boxH + 18.0);

// Bagian 1: Rekap per Kategori
$drawCatHeader = static function (NetTablePdfNota $doc) use ($L, $W): void {
    $hy = $doc->getY();
    $doc->rect($L, $hy, $W, 20.0, [0.18, 0.44, 0.34], null);
    $doc->text($L + 8.0, $hy + 13.5, 'Kategori', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->text($L + 235.0, $hy + 13.5, 'Tipe', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->textRight($L + 335.0, $hy + 13.5, 'Catatan', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->textRight($L + 440.0, $hy + 13.5, 'Nominal', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->textRight($L + $W - 8.0, $hy + 13.5, 'Porsi', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->setY($hy + 20.0);
};

$pdf->ensureSpace(58.0);
$pdf->text($L, $pdf->getY() + 10.0, 'REKAP LAPORAN PER KATEGORI', 10.0, true, [0.09, 0.14, 0.20]);
$pdf->setY($pdf->getY() + 16.0);

if (empty($recapRows)) {
    $pdf->rect($L, $pdf->getY(), $W, 26.0, [0.97, 0.98, 0.99], [0.85, 0.88, 0.91], 0.5);
    $pdf->text($L + 10.0, $pdf->getY() + 16.5, 'Belum ada data transaksi atau waste pada periode ini.', 9.0, false, [0.40, 0.46, 0.53]);
    $pdf->setY($pdf->getY() + 36.0);
} else {
    $drawCatHeader($pdf);
    foreach ($recapRows as $idx => $rc) {
        $pdf->ensureSpace(20.0, static function (NetTablePdfNota $doc) use ($drawCatHeader, $L): void {
            $doc->text($L, $doc->getY() + 8.0, 'REKAP LAPORAN PER KATEGORI (Lanjutan)', 9.5, true, [0.09, 0.14, 0.20]);
            $doc->setY($doc->getY() + 14.0);
            $drawCatHeader($doc);
        });
        $ry = $pdf->getY();
        $rowBg = ($idx % 2 === 1) ? [0.97, 0.98, 0.99] : [1.0, 1.0, 1.0];
        $pdf->rect($L, $ry, $W, 19.0, $rowBg, null);
        $pdf->hLine($L, $ry + 19.0, $R, [0.90, 0.93, 0.95], 0.5);

        $isIn = ($rc['tipe'] === 'pemasukan');
        $isWaste = ($rc['tipe'] === 'waste');
        $tipeTxt = $isIn ? 'Pemasukan' : ($isWaste ? 'Waste/Receh' : 'Pengeluaran');
        $denom = $isIn ? max(1, $totalMasuk) : max(1, $totalKeluarGabungan);
        $pct = number_format(((int)$rc['total'] / $denom) * 100, 1, ',', '.') . '%';

        $pdf->text($L + 8.0, $ry + 13.0, $pdf->fitText((string)$rc['kategori'], 218.0, 8.5, true), 8.5, true, [0.09, 0.14, 0.20]);
        $pdf->text($L + 235.0, $ry + 13.0, $tipeTxt, 8.5, false, [0.35, 0.42, 0.50]);
        $pdf->textRight($L + 335.0, $ry + 13.0, (int)$rc['jml'] . 'x', 8.5, false, [0.35, 0.42, 0.50]);
        $amtCol = $isIn ? [0.09, 0.48, 0.33] : [0.68, 0.14, 0.22];
        $pdf->textRight($L + 440.0, $ry + 13.0, format_rp((int)$rc['total']), 8.5, true, $amtCol);
        $pdf->textRight($L + $W - 8.0, $ry + 13.0, $pct, 8.5, false, [0.35, 0.42, 0.50]);
        $pdf->setY($ry + 19.0);
    }
    $pdf->setY($pdf->getY() + 18.0);
}

// Bagian 2: Rincian Nota Transaksi & Waste/Receh
$drawItemHeader = static function (NetTablePdfNota $doc) use ($L, $W): void {
    $hy = $doc->getY();
    $doc->rect($L, $hy, $W, 20.0, [0.15, 0.22, 0.30], null);
    $doc->text($L + 8.0, $hy + 13.5, 'Tanggal', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->text($L + 80.0, $hy + 13.5, 'Uraian & Keterangan', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->text($L + 355.0, $hy + 13.5, 'Jenis', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->textRight($L + $W - 8.0, $hy + 13.5, 'Nominal (Rp)', 8.5, true, [1.0, 1.0, 1.0]);
    $doc->setY($hy + 20.0);
};

$pdf->ensureSpace(64.0);
$pdf->text($L, $pdf->getY() + 10.0, 'RINCIAN NOTA TRANSAKSI & BIAYA RECEH / WASTE', 10.0, true, [0.09, 0.14, 0.20]);
$pdf->setY($pdf->getY() + 16.0);

if (empty($allItems)) {
    $pdf->rect($L, $pdf->getY(), $W, 26.0, [0.97, 0.98, 0.99], [0.85, 0.88, 0.91], 0.5);
    $pdf->text($L + 10.0, $pdf->getY() + 16.5, 'Belum ada rincian catatan pada rentang tanggal ini.', 9.0, false, [0.40, 0.46, 0.53]);
    $pdf->setY($pdf->getY() + 34.0);
} else {
    $drawItemHeader($pdf);
    foreach ($allItems as $idx => $it) {
        $hasSub = ($it['sub'] !== '' && $it['sub'] !== $it['judul']);
        $rowH = $hasSub ? 28.0 : 20.0;
        $pdf->ensureSpace($rowH + 4.0, static function (NetTablePdfNota $doc) use ($drawItemHeader, $L): void {
            $doc->text($L, $doc->getY() + 8.0, 'RINCIAN NOTA TRANSAKSI & WASTE (Lanjutan)', 9.5, true, [0.09, 0.14, 0.20]);
            $doc->setY($doc->getY() + 14.0);
            $drawItemHeader($doc);
        });
        $ry = $pdf->getY();
        $rowBg = ($idx % 2 === 1) ? [0.97, 0.98, 0.99] : [1.0, 1.0, 1.0];
        $pdf->rect($L, $ry, $W, $rowH, $rowBg, null);
        $pdf->hLine($L, $ry + $rowH, $R, [0.90, 0.93, 0.95], 0.5);

        $pdf->text($L + 8.0, $ry + 12.5, format_tgl_id((string)$it['tanggal']), 8.2, false, [0.35, 0.42, 0.50]);
        $pdf->text($L + 80.0, $ry + 12.5, $pdf->fitText((string)$it['judul'], 265.0, 8.6, true), 8.6, true, [0.09, 0.14, 0.20]);
        if ($hasSub) {
            $pdf->text($L + 80.0, $ry + 23.0, $pdf->fitText((string)$it['sub'], 265.0, 7.6, false), 7.6, false, [0.42, 0.48, 0.55]);
        }

        $mCol = ($it['modul'] === 'Masuk') ? [0.09, 0.48, 0.33] : (($it['modul'] === 'Keluar') ? [0.68, 0.14, 0.22] : [0.71, 0.33, 0.04]);
        $pdf->text($L + 355.0, $ry + 12.5, (string)$it['modul'], 8.2, true, $mCol);

        $signed = (int)$it['signed'];
        $amtStr = ($signed >= 0 ? '+ ' : '- ') . format_rp(abs($signed));
        $pdf->textRight($L + $W - 8.0, $ry + 12.5, $amtStr, 8.6, true, $signed >= 0 ? [0.09, 0.48, 0.33] : [0.68, 0.14, 0.22]);

        $pdf->setY($ry + $rowH);
    }

    // Garis tutup akhir nota
    $pdf->ensureSpace(44.0);
    $ey = $pdf->getY() + 6.0;
    $pdf->dashedHLine($L, $ey, $R);
    $pdf->notaLeaderRow(
        $L + 8.0, $R - 8.0, $ey + 16.0,
        'TOTAL SALDO BERSIH (' . count($allItems) . ' CATATAN)',
        format_rp($saldoPeriode),
        10.0, true, $saldoColor
    );
}

$slugKedai = preg_replace('/[^a-z0-9_-]+/i', '_', strtolower((string)$ctx['nama_kedai'])) ?: 'kedai';
$filename = 'Nota_Laporan_' . $slugKedai . '_' . date('Ymd') . '.pdf';
$disp = isset($_GET['dl']) && $_GET['dl'] === '1' ? 'attachment' : 'inline';
$pdfBytes = $pdf->buildBytes('Dicetak otomatis oleh NetTable UMKM  |  Data khusus akun kedai ' . $ctx['nama_kedai']);

header('Content-Type: application/pdf');
header('Content-Disposition: ' . $disp . '; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdfBytes));
header('Cache-Control: private, max-age=0, must-revalidate');
echo $pdfBytes;
exit;
