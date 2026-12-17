<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Mengembalikan koneksi PDO ke MySQL dan membuat skema tabel secara otomatis bila belum tersedia.
 */
function get_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $opts);
        ensure_schema_exists($pdo);
        return $pdo;
    } catch (PDOException $e) {
        // Jika database belum dibuat di XAMPP, buat dulu lalu jalankan skema
        if (str_contains($e->getMessage(), 'Unknown database') || (int)$e->getCode() === 1049) {
            $dsnBase = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', DB_HOST, DB_PORT);
            $pdoTmp = new PDO($dsnBase, DB_USER, DB_PASS, $opts);
            $dbSafe = str_replace('`', '', DB_NAME);
            $pdoTmp->exec("CREATE DATABASE IF NOT EXISTS `{$dbSafe}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $opts);
            ensure_schema_exists($pdo);
            return $pdo;
        }
        throw $e;
    }
}

/**
 * Memastikan seluruh tabel inti ada tanpa menimpa data yang sudah tersimpan.
 */
function ensure_schema_exists(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $check = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
    if ($check !== false) {
        ensure_incremental_migrations($pdo);
        return;
    }

    $sqlFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database.sql';
    if (!is_file($sqlFile)) {
        return;
    }

    $raw = file_get_contents($sqlFile);
    if ($raw === false) {
        return;
    }

    // Pisahkan pernyataan DDL yang aman (abaikan CREATE DATABASE & USE)
    $statements = array_filter(array_map('trim', explode(';', $raw)));
    foreach ($statements as $stmt) {
        $clean = preg_replace('/^\s*--.*$/m', '', $stmt);
        $clean = trim((string)$clean);
        if ($clean === '' || stripos($clean, 'CREATE DATABASE') === 0 || stripos($clean, 'USE ') === 0) {
            continue;
        }
        $pdo->exec($clean);
    }
    ensure_incremental_migrations($pdo);
}

/**
 * Menambahkan tabel/kolom baru secara aman untuk database yang sudah ada sebelumnya.
 */
function ensure_incremental_migrations(PDO $pdo): void
{
    static $migrated = false;
    if ($migrated) {
        return;
    }
    $migrated = true;

    $hasKat = $pdo->query("SHOW TABLES LIKE 'kategori_transaksi'")->fetchColumn();
    if ($hasKat === false) {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `kategori_transaksi` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `kedai_id` INT UNSIGNED NOT NULL,
              `tipe` ENUM('pemasukan', 'pengeluaran') NOT NULL,
              `nama_kategori` VARCHAR(80) NOT NULL,
              `is_template` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_kedai_tipe_kategori` (`kedai_id`, `tipe`, `nama_kategori`),
              KEY `idx_kat_kedai_tipe` (`kedai_id`, `tipe`),
              CONSTRAINT `fk_kat_kedai` FOREIGN KEY (`kedai_id`) REFERENCES `kedai` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } else {
        $hasIsTplKat = $pdo->query("SHOW COLUMNS FROM `kategori_transaksi` LIKE 'is_template'")->fetchColumn();
        if ($hasIsTplKat === false) {
            $pdo->exec("ALTER TABLE `kategori_transaksi` ADD COLUMN `is_template` TINYINT(1) NOT NULL DEFAULT 0 AFTER `nama_kategori`");
        }
    }

    $hasKatSeeded = $pdo->query("SHOW COLUMNS FROM `kedai` LIKE 'kategori_seeded'")->fetchColumn();
    if ($hasKatSeeded === false) {
        $pdo->exec("ALTER TABLE `kedai` ADD COLUMN `kategori_seeded` TINYINT(1) NOT NULL DEFAULT 0 AFTER `saldo_awal`");
    }

    $hasIsTrial = $pdo->query("SHOW COLUMNS FROM `langganan` LIKE 'is_trial'")->fetchColumn();
    if ($hasIsTrial === false) {
        $pdo->exec("ALTER TABLE `langganan` ADD COLUMN `is_trial` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`");
    }
}
