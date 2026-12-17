<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $posted = (string)($_POST['csrf_token'] ?? '');
    $stored = (string)($_SESSION['csrf_token'] ?? '');
    if ($posted === '' || $stored === '' || !hash_equals($stored, $posted)) {
        http_response_code(403);
        exit('Permintaan ditolak: token keamanan tidak valid. Silakan muat ulang halaman.');
    }
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function pop_flash(): ?array
{
    if (empty($_SESSION['flash'])) {
        return null;
    }
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']) && !empty($_SESSION['kedai_id']);
}

function current_user_id(): int
{
    return (int)($_SESSION['user_id'] ?? 0);
}

function current_kedai_id(): int
{
    return (int)($_SESSION['kedai_id'] ?? 0);
}

/**
 * Memastikan pengguna sudah login. Jika belum, alihkan ke login.php.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        set_flash('error', 'Silakan masuk terlebih dahulu untuk mengakses halaman kedai Anda.');
        header('Location: login.php');
        exit;
    }
}

/**
 * Mengambil profil user, kedai, dan status langganan terkini langsung dari database
 * berdasarkan sesi (user_id & kedai_id).
 */
function get_account_context(PDO $pdo): ?array
{
    if (!is_logged_in()) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT u.id AS user_id, u.nama AS nama_pemilik, u.email, u.peran,
                k.id AS kedai_id, k.nama_kedai, k.kategori_usaha, k.no_whatsapp, k.alamat, k.saldo_awal,
                l.id AS langganan_id, l.nama_paket, l.harga_bulanan, l.status AS raw_status,
                l.is_trial AS raw_is_trial, l.mulai_tanggal, l.berlaku_sampai
         FROM users u
         INNER JOIN kedai k ON k.user_id = u.id
         LEFT JOIN langganan l ON l.kedai_id = k.id
         WHERE u.id = :uid AND k.id = :kid
         LIMIT 1'
    );
    $stmt->execute([
        ':uid' => current_user_id(),
        ':kid' => current_kedai_id(),
    ]);
    $row = $stmt->fetch();
    if (!$row) {
        // Sesi tidak lagi cocok dengan data database -> bersihkan sesi
        $_SESSION = [];
        return null;
    }

    $today = date('Y-m-d');
    $berlaku = $row['berlaku_sampai'] ?? null;
    $isActive = ($row['raw_status'] === 'aktif' && $berlaku !== null && $berlaku >= $today);

    // Jika melewati tanggal berlaku, turunkan status secara otomatis di database
    if ($row['raw_status'] === 'aktif' && ($berlaku === null || $berlaku < $today)) {
        $upd = $pdo->prepare("UPDATE langganan SET status = 'kedaluwarsa' WHERE kedai_id = :kid");
        $upd->execute([':kid' => (int)$row['kedai_id']]);
        $row['raw_status'] = 'kedaluwarsa';
        $isActive = false;
    }

    $sisaHari = 0;
    if ($isActive && $berlaku !== null) {
        $diff = (strtotime($berlaku) - strtotime($today)) / 86400;
        $sisaHari = max(0, (int)$diff);
    }

    $isTrial = $isActive && ((int)($row['raw_is_trial'] ?? 0) === 1 || ($row['nama_paket'] ?? '') === TRIAL_PLAN_NAME);

    $row['sub_active'] = $isActive;
    $row['is_trial'] = $isTrial;
    $row['sisa_hari'] = $sisaHari;
    return $row;
}

/**
 * Memastikan akun memiliki sesi valid DAN langganan/trial berstatus aktif.
 * Jika masa trial / langganan belum aktif atau kedaluwarsa, arahkan ke langganan.php.
 */
function require_active_subscription(PDO $pdo): array
{
    require_login();
    $ctx = get_account_context($pdo);
    if (!$ctx) {
        header('Location: login.php');
        exit;
    }
    if (!$ctx['sub_active']) {
        set_flash('error', 'Akses fitur terkunci. Masa trial atau langganan Anda telah habis. Aktifkan paket NetTable (Rp 15.000/bulan) untuk membuka halaman ini.');
        header('Location: langganan.php?locked=1');
        exit;
    }
    return $ctx;
}
