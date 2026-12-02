-- Migration: 20261202_kia_delivery_and_mandatory_survey.sql
-- Pembaruan Modul KIA SIPRIMA:
-- 1. Pilihan metode pengambilan hasil cetak KIA (Ambil di Kantor / COD Pengantaran) pada tb_cetak_kia
-- 2. Penanda survei_wajib pada tb_pengajuan_kia khusus permohonan baru (tanpa mengubah riwayat data lama)
-- Idempoten & aman dijalankan berulang kali.

SET @db_name = DATABASE();

-- 1. Tambah kolom metode_pengambilan pada tb_cetak_kia
SET @col_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'tb_cetak_kia' AND COLUMN_NAME = 'metode_pengambilan'
);
SET @sql = IF(@col_exists = 0,
  "ALTER TABLE `tb_cetak_kia` ADD COLUMN `metode_pengambilan` VARCHAR(30) NOT NULL DEFAULT 'ambil_di_kantor' AFTER `status_cetak`",
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Tambah kolom alamat_pengantaran pada tb_cetak_kia
SET @col_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'tb_cetak_kia' AND COLUMN_NAME = 'alamat_pengantaran'
);
SET @sql = IF(@col_exists = 0,
  "ALTER TABLE `tb_cetak_kia` ADD COLUMN `alamat_pengantaran` TEXT NULL AFTER `metode_pengambilan`",
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Tambah kolom kontak_pengantaran pada tb_cetak_kia
SET @col_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'tb_cetak_kia' AND COLUMN_NAME = 'kontak_pengantaran'
);
SET @sql = IF(@col_exists = 0,
  "ALTER TABLE `tb_cetak_kia` ADD COLUMN `kontak_pengantaran` VARCHAR(50) NULL AFTER `alamat_pengantaran`",
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Tambah kolom survei_wajib pada tb_pengajuan_kia
-- DEFAULT 0 memastikan permohonan lama tetap dibiarkan apa adanya (tidak dipaksa survei retroaktif)
-- dan tidak pernah mengubah survei_wajib_selesai maupun data survei lama.
SET @col_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'tb_pengajuan_kia' AND COLUMN_NAME = 'survei_wajib'
);
SET @sql = IF(@col_exists = 0,
  "ALTER TABLE `tb_pengajuan_kia` ADD COLUMN `survei_wajib` TINYINT(1) NOT NULL DEFAULT 0 AFTER `alasan_penolakan`",
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
