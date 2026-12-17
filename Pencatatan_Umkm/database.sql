-- Database: nettable_umkm
-- Skema SQL Multi-Tenant (1 Akun Pemilik = 1 Kedai UMKM, data terisolasi per kedai_id)

CREATE DATABASE IF NOT EXISTS `nettable_umkm`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `nettable_umkm`;

-- 1. Tabel Akun Pengguna
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nama` VARCHAR(120) NOT NULL,
  `email` VARCHAR(160) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `peran` VARCHAR(50) NOT NULL DEFAULT 'Pemilik Kedai',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Tabel Identitas Kedai / UMKM (berelasi 1:1 ke users.id)
CREATE TABLE IF NOT EXISTS `kedai` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `nama_kedai` VARCHAR(150) NOT NULL,
  `kategori_usaha` VARCHAR(100) NOT NULL DEFAULT 'Kedai Minuman & Makanan',
  `no_whatsapp` VARCHAR(30) NOT NULL DEFAULT '',
  `alamat` TEXT NULL,
  `saldo_awal` BIGINT NOT NULL DEFAULT 0,
  `kategori_seeded` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_kedai_user` (`user_id`),
  CONSTRAINT `fk_kedai_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Tabel Langganan Kedai (Trial Gratis 1 Bulan + Paket NetTable Rp 15.000/bulan)
CREATE TABLE IF NOT EXISTS `langganan` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kedai_id` INT UNSIGNED NOT NULL,
  `nama_paket` VARCHAR(80) NOT NULL DEFAULT 'Paket Langganan NetTable',
  `harga_bulanan` INT UNSIGNED NOT NULL DEFAULT 15000,
  `status` ENUM('belum_aktif', 'aktif', 'kedaluwarsa') NOT NULL DEFAULT 'belum_aktif',
  `is_trial` TINYINT(1) NOT NULL DEFAULT 0,
  `mulai_tanggal` DATE NULL,
  `berlaku_sampai` DATE NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_langganan_kedai` (`kedai_id`),
  CONSTRAINT `fk_langganan_kedai` FOREIGN KEY (`kedai_id`) REFERENCES `kedai` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Tabel Riwayat Invoice / Tagihan Langganan
CREATE TABLE IF NOT EXISTS `invoice` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kedai_id` INT UNSIGNED NOT NULL,
  `no_invoice` VARCHAR(40) NOT NULL,
  `tanggal_bayar` DATE NOT NULL,
  `nama_paket` VARCHAR(100) NOT NULL,
  `nominal` INT UNSIGNED NOT NULL DEFAULT 15000,
  `metode_bayar` VARCHAR(50) NOT NULL DEFAULT 'QRIS',
  `status` ENUM('lunas', 'menunggu') NOT NULL DEFAULT 'lunas',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_nomor` (`no_invoice`),
  KEY `idx_invoice_kedai` (`kedai_id`),
  CONSTRAINT `fk_invoice_kedai` FOREIGN KEY (`kedai_id`) REFERENCES `kedai` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Tabel Transaksi Keuangan (Pemasukan & Pengeluaran per kedai_id)
CREATE TABLE IF NOT EXISTS `transaksi` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kedai_id` INT UNSIGNED NOT NULL,
  `tipe` ENUM('pemasukan', 'pengeluaran') NOT NULL,
  `kategori` VARCHAR(80) NOT NULL,
  `nominal` BIGINT UNSIGNED NOT NULL,
  `tanggal` DATE NOT NULL,
  `keterangan` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_transaksi_kedai_tgl` (`kedai_id`, `tanggal`),
  CONSTRAINT `fk_transaksi_kedai` FOREIGN KEY (`kedai_id`) REFERENCES `kedai` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Tabel Pengeluaran Kecil & Bahan Rusak / Waste (per kedai_id)
CREATE TABLE IF NOT EXISTS `pengeluaran_waste` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kedai_id` INT UNSIGNED NOT NULL,
  `jenis` ENUM('bahan_rusak', 'biaya_receh') NOT NULL,
  `nama_item` VARCHAR(150) NOT NULL,
  `jumlah` DECIMAL(10,2) NOT NULL,
  `satuan` VARCHAR(30) NOT NULL DEFAULT 'pcs',
  `harga_satuan` INT UNSIGNED NOT NULL,
  `total_kerugian` BIGINT UNSIGNED NOT NULL,
  `tanggal` DATE NOT NULL,
  `alasan` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_waste_kedai_tgl` (`kedai_id`, `tanggal`),
  CONSTRAINT `fk_waste_kedai` FOREIGN KEY (`kedai_id`) REFERENCES `kedai` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Tabel Kategori Transaksi (Template awal & kategori tambahan, bisa ditambah/edit/hapus per kedai_id)
CREATE TABLE IF NOT EXISTS `kategori_transaksi` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
