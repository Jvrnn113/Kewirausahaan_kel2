<?php
declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function format_rp(int|float|string $amount, bool $withPrefix = true): string
{
    $num = (int)round((float)$amount);
    $formatted = number_format(abs($num), 0, ',', '.');
    $prefix = $withPrefix ? 'Rp ' : '';
    return ($num < 0 ? '-' : '') . $prefix . $formatted;
}

/**
 * Mengubah input string uang (misal "125.000", "Rp 50.000") menjadi integer bersih.
 * Mengembalikan null bila format tidak valid.
 */
function parse_nominal(string $raw): ?int
{
    $clean = trim($raw);
    if ($clean === '') {
        return null;
    }
    $clean = str_ireplace(['rp', ' '], '', $clean);
    // Jika user mengetik tanda minus
    if (str_starts_with($clean, '-')) {
        return -1;
    }
    // Hapus pemisah ribuan titik atau koma bila murni format ribuan Indonesia
    if (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean)) {
        $clean = str_replace('.', '', $clean);
    } elseif (preg_match('/^\d{1,3}(,\d{3})+$/', $clean)) {
        $clean = str_replace(',', '', $clean);
    }
    if (!preg_match('/^\d+$/', $clean)) {
        return null;
    }
    $val = (int)$clean;
    if ($val > 9999999999) {
        return null;
    }
    return $val;
}

function parse_qty(string $raw): ?float
{
    $clean = str_replace(',', '.', trim($raw));
    if ($clean === '' || !is_numeric($clean)) {
        return null;
    }
    $val = (float)$clean;
    if ($val <= 0 || $val > 999999) {
        return null;
    }
    return round($val, 2);
}

function format_qty(float|string $qty): string
{
    $f = (float)$qty;
    if (abs($f - round($f)) < 0.001) {
        return (string)(int)round($f);
    }
    return rtrim(rtrim(number_format($f, 2, ',', '.'), '0'), ',');
}

function format_tgl_id(string $ymd): string
{
    $bulan = [
        '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
        '05' => 'Mei', '06' => 'Jun', '07' => 'Jul', '08' => 'Agu',
        '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des',
    ];
    $parts = explode('-', $ymd);
    if (count($parts) !== 3) {
        return $ymd;
    }
    return ltrim($parts[2], '0') . ' ' . ($bulan[$parts[1]] ?? $parts[1]) . ' ' . $parts[0];
}

function format_tgl_panjang(string $ymd): string
{
    $bulan = [
        '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
        '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
        '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember',
    ];
    $parts = explode('-', $ymd);
    if (count($parts) !== 3) {
        return $ymd;
    }
    return ltrim($parts[2], '0') . ' ' . ($bulan[$parts[1]] ?? $parts[1]) . ' ' . $parts[0];
}

function valid_date(string $ymd): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return false;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $ymd));
    return checkdate($m, $d, $y);
}

function kategori_pemasukan_default(): array
{
    return [
        'Penjualan Tunai',
        'QRIS & Transfer',
        'Pesanan / Katering',
        'Pemasukan Lainnya',
    ];
}

function kategori_pengeluaran_default(): array
{
    return [
        'Belanja Bahan Baku',
        'Operasional Rutin',
        'Gaji Karyawan',
        'Perlengkapan Kedai',
        'Pengeluaran Lainnya',
    ];
}

function satuan_waste_default(): array
{
    return ['pcs', 'kotak', 'liter', 'kg', 'gram', 'karung', 'galon', 'bungkus'];
}

function ensure_kedai_templates(PDO $pdo, int $kedaiId): void
{
    static $done = [];
    if ($kedaiId <= 0 || isset($done[$kedaiId])) {
        return;
    }
    $done[$kedaiId] = true;

    $stmt = $pdo->prepare('SELECT kategori_seeded FROM kedai WHERE id = :kid LIMIT 1');
    $stmt->execute([':kid' => $kedaiId]);
    $row = $stmt->fetch();
    if (!$row) {
        return;
    }

    if ((int)$row['kategori_seeded'] === 0) {
        $insKat = $pdo->prepare(
            'INSERT IGNORE INTO kategori_transaksi (kedai_id, tipe, nama_kategori, is_template)
             VALUES (:kid, :tp, :nm, 1)'
        );
        foreach (kategori_pemasukan_default() as $nm) {
            $insKat->execute([':kid' => $kedaiId, ':tp' => 'pemasukan', ':nm' => $nm]);
        }
        foreach (kategori_pengeluaran_default() as $nm) {
            $insKat->execute([':kid' => $kedaiId, ':tp' => 'pengeluaran', ':nm' => $nm]);
        }
        $updK = $pdo->prepare('UPDATE kedai SET kategori_seeded = 1 WHERE id = :kid');
        $updK->execute([':kid' => $kedaiId]);
    }
}

function get_kedai_categories(PDO $pdo, int $kedaiId, ?string $tipe = null): array
{
    if ($kedaiId <= 0) {
        return [];
    }
    ensure_kedai_templates($pdo, $kedaiId);

    if ($tipe !== null && in_array($tipe, ['pemasukan', 'pengeluaran'], true)) {
        $stmt = $pdo->prepare(
            'SELECT id, tipe, nama_kategori, is_template, created_at
             FROM kategori_transaksi
             WHERE kedai_id = :kid AND tipe = :tp
             ORDER BY is_template DESC, nama_kategori ASC, id ASC'
        );
        $stmt->execute([':kid' => $kedaiId, ':tp' => $tipe]);
        return $stmt->fetchAll();
    }

    $stmt = $pdo->prepare(
        'SELECT id, tipe, nama_kategori, is_template, created_at
         FROM kategori_transaksi
         WHERE kedai_id = :kid
         ORDER BY tipe ASC, is_template DESC, nama_kategori ASC, id ASC'
    );
    $stmt->execute([':kid' => $kedaiId]);
    return $stmt->fetchAll();
}

function kategori_pemasukan(?PDO $pdo = null, int $kedaiId = 0): array
{
    if ($pdo instanceof PDO && $kedaiId > 0) {
        $rows = get_kedai_categories($pdo, $kedaiId, 'pemasukan');
        return array_values(array_map(static fn(array $r): string => (string)$r['nama_kategori'], $rows));
    }
    return kategori_pemasukan_default();
}

function kategori_pengeluaran(?PDO $pdo = null, int $kedaiId = 0): array
{
    if ($pdo instanceof PDO && $kedaiId > 0) {
        $rows = get_kedai_categories($pdo, $kedaiId, 'pengeluaran');
        return array_values(array_map(static fn(array $r): string => (string)$r['nama_kategori'], $rows));
    }
    return kategori_pengeluaran_default();
}

function satuan_waste(?PDO $pdo = null, int $kedaiId = 0): array
{
    $list = satuan_waste_default();
    if ($pdo instanceof PDO && $kedaiId > 0) {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT satuan
             FROM pengeluaran_waste
             WHERE kedai_id = :kid
             ORDER BY satuan ASC'
        );
        $stmt->execute([':kid' => $kedaiId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $st) {
            $val = trim((string)$st);
            if ($val !== '' && !in_array($val, $list, true)) {
                $list[] = $val;
            }
        }
    }
    return $list;
}

function style_href(): string
{
    $cssFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'style.css';
    $ver = is_file($cssFile) ? (string)filemtime($cssFile) : '1';
    return 'assets/style.css?v=' . $ver;
}

function current_theme(): string
{
    $raw = $_COOKIE['nettable_theme'] ?? $_SESSION['nettable_theme'] ?? 'light';
    return $raw === 'dark' ? 'dark' : 'light';
}

function theme_body_attr(string $extraClass = ''): string
{
    $classes = [];
    if (current_theme() === 'dark') {
        $classes[] = 'theme-dark';
    }
    $extra = trim($extraClass);
    if ($extra !== '') {
        $classes[] = $extra;
    }
    if (empty($classes)) {
        return '';
    }
    return ' class="' . e(implode(' ', $classes)) . '"';
}

function safe_return_path(string $raw): string
{
    $clean = str_replace(["\r", "\n"], '', trim($raw));
    if ($clean === '' || str_starts_with($clean, '//') || str_contains($clean, '://')) {
        return 'index.php';
    }
    $parts = parse_url($clean);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
        return 'index.php';
    }
    $path = ltrim((string)($parts['path'] ?? ''), '/');
    $base = basename($path);
    $allowed = [
        'index.php',
        'dashboard.php',
        'transaksi.php',
        'kategori.php',
        'waste.php',
        'langganan.php',
        'pembayaran.php',
        'profil.php',
        'invoice.php',
        'login.php',
        'register.php',
    ];
    if (!in_array($base, $allowed, true)) {
        return 'index.php';
    }
    $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
    return $base . $query;
}

function current_relative_url(): string
{
    $script = basename((string)($_SERVER['PHP_SELF'] ?? 'index.php'));
    $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    return safe_return_path($script . ($qs !== '' ? '?' . $qs : ''));
}

function render_theme_toggle(string $returnTo = '', bool $compact = false): string
{
    $isDark = (current_theme() === 'dark');
    $nextTheme = $isDark ? 'light' : 'dark';
    $icon = $isDark ? 'sun' : 'moon';
    $label = $compact
        ? ($isDark ? 'Terang' : 'Gelap')
        : ($isDark ? 'Mode Terang' : 'Mode Gelap');
    $title = $isDark ? 'Ganti ke Mode Terang' : 'Ganti ke Mode Gelap';
    $target = safe_return_path($returnTo !== '' ? $returnTo : current_relative_url());
    $csrf = function_exists('csrf_field') ? csrf_field() : '';

    return '<form method="post" action="tema.php" class="theme-toggle-form">'
        . $csrf
        . '<input type="hidden" name="theme" value="' . e($nextTheme) . '">'
        . '<input type="hidden" name="return_to" value="' . e($target) . '">'
        . '<button type="submit" class="btn btn-secondary btn-sm theme-toggle-btn" title="' . e($title) . '">'
        . svg_icon($icon, 15)
        . '<span>' . e($label) . '</span>'
        . '</button>'
        . '</form>';
}

function svg_icon(string $name, int $size = 16): string
{
    $paths = [
        'grid' => 'M3 3h8v8H3V3zm10 0h8v8h-8V3zM3 13h8v8H3v-8zm10 0h8v8h-8v-8z',
        'wallet' => 'M3 6c0-1.1.9-2 2-2h14v3H5v10h14v3H5c-1.1 0-2-.9-2-2V6zm13 4h5v4h-5c-1.1 0-2-.9-2-2s.9-2 2-2z',
        'trash' => 'M6 7h12v13c0 1.1-.9 2-2 2H8c-1.1 0-2-.9-2-2V7zm3-4h6l1 2h4v2H4V5h4l1-2z',
        'card' => 'M2 6c0-1.1.9-2 2-2h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6zm2 3h16V7H4v2zm0 7h6v-2H4v2z',
        'store' => 'M4 4h16v3H4V4zm-1 5h18l-1 4h-2v7H6v-7H4L3 9zm7 5v4h4v-4h-4z',
        'tag' => 'M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82zM7 6a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z',
        'moon' => 'M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z',
        'sun' => 'M12 7a5 5 0 1 0 0 10 5 5 0 0 0 0-10zm-1-5h2v3h-2V2zm0 17h2v3h-2v-3zM2 11h3v2H2v-2zm17 0h3v2h-3v-2zM4.93 6.34l1.41-1.41 2.12 2.12-1.41 1.41-2.12-2.12zm10.61 10.61l1.41-1.41 2.12 2.12-1.41 1.41-2.12-2.12zM4.93 17.66l2.12-2.12 1.41 1.41-2.12 2.12-1.41-1.41zm10.61-10.61l2.12-2.12 1.41 1.41-2.12 2.12-1.41-1.41z',
        'lock' => 'M6 10V8c0-3.3 2.7-6 6-6s6 2.7 6 6v2h1c1.1 0 2 .9 2 2v8c0 1.1-.9 2-2 2H5c-1.1 0-2-.9-2-2v-8c0-1.1.9-2 2-2h1zm2 0h8V8c0-2.2-1.8-4-4-4S8 5.8 8 8v2z',
        'plus' => 'M11 4h2v7h7v2h-7v7h-2v-7H4v-2h7V4z',
        'check' => 'M9 16.2L4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4L9 16.2z',
        'alert' => 'M12 2L2 20h20L12 2zm1 14h-2v-2h2v2zm0-4h-2V8h2v4z',
        'calendar' => 'M7 2h2v2h6V2h2v2h3v16H4V4h3V2zm-1 7v9h12V9H6z',
        'edit' => 'M3 17.25V21h3.75L17.8 9.95l-3.75-3.75L3 17.25zM20.7 7.05c.4-.4.4-1.05 0-1.45l-2.3-2.3c-.4-.4-1.05-.4-1.45 0l-1.8 1.8 3.75 3.75 1.8-1.8z',
        'logout' => 'M10 3H4v18h6v-2H6V5h4V3zm5.5 4.5l-1.4 1.4 2.1 2.1H9v2h7.2l-2.1 2.1 1.4 1.4L20 12l-4.5-4.5z',
        'arrow_up' => 'M12 4l-7 7h4v9h6v-9h4l-7-7z',
        'arrow_down' => 'M12 20l7-7h-4V4H9v9H5l7 7z',
        'download' => 'M11 3h2v9.2l3.1-3.1 1.4 1.4L12 16l-5.5-5.5 1.4-1.4L11 12.2V3zM4 18h16v2H4v-2z',
        'search' => 'M10 2c4.4 0 8 3.6 8 8 0 1.8-.6 3.5-1.6 4.9l4.3 4.3-1.4 1.4-4.3-4.3C13.5 17.4 11.8 18 10 18c-4.4 0-8-3.6-8-8s3.6-8 8-8zm0 2c-3.3 0-6 2.7-6 6s2.7 6 6 6 6-2.7 6-6-2.7-6-6-6z',
    ];
    $d = $paths[$name] ?? '';
    if ($d === '') {
        return '';
    }
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="' . $d . '"/></svg>';
}
