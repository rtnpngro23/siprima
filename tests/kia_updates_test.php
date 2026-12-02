<?php
declare(strict_types=1);

/**
 * Automated Integration & Unit Test Suite: Pembaruan Modul KIA SIPRIMA
 * 1. Petunjuk warna latar belakang pasfoto anak (ganjil = merah, genap = biru, per anak)
 * 2. Pilihan metode pengambilan hasil cetak KIA (Ambil di Kantor & COD / Pengantaran)
 * 3. Survei wajib (SKM, SPKP, SPAK) untuk permohonan KIA baru tanpa memaksa data lama / edit / resubmit
 * 4. Kompatibilitas unggah & unduh PDF per anak
 */

require_once __DIR__ . '/../app/config/koneksi.php';
require_once __DIR__ . '/../app/Models/KiaModel.php';
require_once __DIR__ . '/../app/Controllers/KiaController.php';
require_once __DIR__ . '/../app/Routes/KiaRouter.php';

use Siprima\Models\KiaModel;
use Siprima\Controllers\KiaController;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label} (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    }
}

function createTempJpeg(string $prefix, int $w = 480, int $h = 600): string
{
    $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $img = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($img, 200, 30, 30);
    imagefilledrectangle($img, 0, 0, $w, $h, $bg);
    imagejpeg($img, $tmpPath, 90);
    imagedestroy($img);
    return $tmpPath;
}

function createTempPdf(string $prefix): string
{
    $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '_' . bin2hex(random_bytes(4)) . '.pdf';
    $pdfBytes = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >> endobj\nxref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \n0000000115 00000 n \ntrailer << /Size 4 /Root 1 0 R >>\nstartxref\n190\n%%EOF\n";
    file_put_contents($tmpPath, $pdfBytes);
    return $tmpPath;
}

function buildValidSurveyPayload(): array
{
    return [
        'responden' => [
            'nama_lengkap' => 'Pemohon Uji KIA',
            'no_hp' => '081234567890',
            'email' => 'uji.kia@example.invalid',
            'jenis_kelamin' => 'L',
            'usia' => 31,
            'pendidikan' => 'S1',
            'pekerjaan' => 'Pegawai Swasta',
            'alamat' => 'Desa Limboto, Kec. Limboto',
        ],
        'skm' => [
            'jawaban' => ['U1' => 4, 'U2' => 4, 'U3' => 3, 'U4' => 4, 'U5' => 4, 'U6' => 4, 'U7' => 4, 'U8' => 3, 'U9' => 4],
            'saran' => 'Pelayanan cepat dan jelas.',
        ],
        'spkp' => [
            'jawaban' => ['P1' => 6, 'P2' => 5, 'P3' => 6, 'P4' => 5, 'P5' => 6, 'P6' => 6, 'P7' => 5, 'P8' => 6],
            'saran' => 'Pertahankan kualitas layanan.',
        ],
        'spak' => [
            'jawaban' => ['A1' => 6, 'A2' => 6, 'A3' => 6, 'A4' => 6, 'A5' => 6],
            'saran' => 'Bebas pungli.',
        ],
    ];
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    if ($items === false) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $full = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($full)) removeDirRecursive($full);
        else @unlink($full);
    }
    @rmdir($dir);
}

$model = new KiaModel($koneksi);
$tmpUploadDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siprima_kia_test_' . bin2hex(random_bytes(4)) . DIRECTORY_SEPARATOR;
$tmpBaseRoot = $tmpUploadDir . 'kia' . DIRECTORY_SEPARATOR;
mkdir($tmpBaseRoot, 0777, true);

$controller = new KiaController($model, $koneksi, $tmpBaseRoot);

// Cari 1 user, 1 operator, dan 1 pasangan kecamatan+desa valid dari DB
$userRow = $koneksi->query("SELECT id, nama, nik FROM tb_users WHERE role = 'user' ORDER BY id ASC LIMIT 1")->fetch_assoc();
$opRow = $koneksi->query("SELECT id, nama FROM tb_users WHERE role IN ('operator','admin') ORDER BY id ASC LIMIT 1")->fetch_assoc();
$wilRow = $koneksi->query("SELECT d.id AS id_desa, d.kecamatan_id AS id_kecamatan FROM tb_desa d INNER JOIN tb_kecamatan k ON k.id = d.kecamatan_id LIMIT 1")->fetch_assoc();

if (!$userRow || !$opRow || !$wilRow) {
    fwrite(STDERR, "Data referensi tb_users / tb_desa tidak ditemukan untuk pengujian.\n");
    exit(1);
}

$actorUser = ['id' => (int)$userRow['id'], 'role' => 'user', 'nama' => (string)$userRow['nama'], 'nik' => (string)$userRow['nik']];
$actorOp = ['id' => (int)$opRow['id'], 'role' => 'operator', 'nama' => (string)$opRow['nama']];
$idKec = (int)$wilRow['id_kecamatan'];
$idDesa = (int)$wilRow['id_desa'];

$createdPengajuanIds = [];
$tempFiles = [];

// Pastikan bahan cetak aktif sementara untuk tes cetak, lalu kembalikan nilai aslinya di finally
$origPengaturan = $koneksi->query("SELECT blangko_tersedia, tinta_tersedia, ribbon_tersedia FROM tb_pengaturan_cetak_kia WHERE id = 1")->fetch_assoc();
$koneksi->query("UPDATE tb_pengaturan_cetak_kia SET blangko_tersedia = 1, tinta_tersedia = 1, ribbon_tersedia = 1 WHERE id = 1");

try {
    echo "=== 1. TEST KETENTUAN WARNA LATAR PASFOTO ANAK ===\n";
    $g2021 = KiaModel::getPasfotoBackgroundRequirement('2021-05-14');
    $g2022 = KiaModel::getPasfotoBackgroundRequirement('2022-08-20');
    $g2023 = KiaModel::getPasfotoBackgroundRequirement('2023-01-03');
    $g2024 = KiaModel::getPasfotoBackgroundRequirement('2024-11-30');
    $gInvalid = KiaModel::getPasfotoBackgroundRequirement('2023-02-30');

    assertSame('merah', $g2021['warna'] ?? null, 'Tahun lahir 2021 (ganjil) -> latar merah');
    assertSame('biru', $g2022['warna'] ?? null, 'Tahun lahir 2022 (genap) -> latar biru');
    assertSame('merah', $g2023['warna'] ?? null, 'Tahun lahir 2023 (ganjil) -> latar merah');
    assertSame('biru', $g2024['warna'] ?? null, 'Tahun lahir 2024 (genap) -> latar biru');
    assertSame(null, $gInvalid, 'Tanggal tidak valid -> null');

    // Siapkan berkas unggahan sementara
    $fcKk = createTempJpeg('fc_kk', 600, 400);
    $fotoPemohon = createTempJpeg('foto_pemohon', 600, 600);
    $akta0 = createTempJpeg('akta_0', 600, 800);
    $akta1 = createTempJpeg('akta_1', 600, 800);
    $pasfoto0 = createTempJpeg('pasfoto_0', 480, 600);
    $pasfoto1 = createTempJpeg('pasfoto_1', 480, 600);
    $pdf0 = createTempPdf('hasil_anak_0');
    $pdf1 = createTempPdf('hasil_anak_1');
    $tempFiles = [$fcKk, $fotoPemohon, $akta0, $akta1, $pasfoto0, $pasfoto1, $pdf0, $pdf1];

    $makeFilesPayload = static function () use ($fcKk, $fotoPemohon, $akta0, $akta1, $pasfoto0, $pasfoto1): array {
        return [
            'fc_kk' => ['name' => 'kk.jpg', 'type' => 'image/jpeg', 'tmp_name' => $fcKk, 'error' => UPLOAD_ERR_OK, 'size' => filesize($fcKk)],
            'foto_pemohon' => ['name' => 'selfie.jpg', 'type' => 'image/jpeg', 'tmp_name' => $fotoPemohon, 'error' => UPLOAD_ERR_OK, 'size' => filesize($fotoPemohon)],
            'akta_kelahiran_0' => ['name' => 'akta1.jpg', 'type' => 'image/jpeg', 'tmp_name' => $akta0, 'error' => UPLOAD_ERR_OK, 'size' => filesize($akta0)],
            'akta_kelahiran_1' => ['name' => 'akta2.jpg', 'type' => 'image/jpeg', 'tmp_name' => $akta1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($akta1)],
            'pasfoto_anak_0' => ['name' => 'foto1.jpg', 'type' => 'image/jpeg', 'tmp_name' => $pasfoto0, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pasfoto0)],
            'pasfoto_anak_1' => ['name' => 'foto2.jpg', 'type' => 'image/jpeg', 'tmp_name' => $pasfoto1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pasfoto1)],
        ];
    };

    $baseInputMulti = [
        'id_kecamatan' => $idKec,
        'id_desa' => $idDesa,
        'no_kk' => '7501011234567890',
        'keterangan_permohonan' => 'Pengujian otomatis multi anak KIA',
        'anak' => [
            ['nama_anak' => 'Anak Uji Ganjil', 'nik_anak' => '7501010101210001', 'tanggal_lahir' => '2021-03-10'],
            ['nama_anak' => 'Anak Uji Genap',  'nik_anak' => '7501010101220002', 'tanggal_lahir' => '2022-07-15'],
        ],
    ];

    echo "\n=== 2. TEST SURVEI WAJIB UNTUK PERMOHONAN KIA BARU ===\n";
    // 2a. Tanpa survei wajib -> harus ditolak 422
    $resNoSurvey = $controller->handleCreate('POST', $baseInputMulti, $makeFilesPayload(), $actorUser);
    assertSame(422, $resNoSurvey['status'], 'Permohonan KIA baru tanpa survei wajib ditolak (HTTP 422)');
    assertTrue(!empty($resNoSurvey['data']['fields']['survei']), 'Response mencantumkan error validasi field survei');

    // 2b. Survei tidak lengkap (SPAK kurang 1 item) -> harus ditolak 422
    $incompleteSurvey = buildValidSurveyPayload();
    unset($incompleteSurvey['spak']['jawaban']['A5']);
    $inputIncomplete = array_merge($baseInputMulti, ['survei_wajib' => json_encode($incompleteSurvey)]);
    $resIncomplete = $controller->handleCreate('POST', $inputIncomplete, $makeFilesPayload(), $actorUser);
    assertSame(422, $resIncomplete['status'], 'Permohonan KIA baru dengan survei SPAK tidak lengkap ditolak (HTTP 422)');

    // 2c. Survei lengkap (SKM + SPKP + SPAK) -> berhasil 201 & tersimpan atomik
    $inputValid = array_merge($baseInputMulti, ['survei_wajib' => json_encode(buildValidSurveyPayload())]);
    $resCreated1 = $controller->handleCreate('POST', $inputValid, $makeFilesPayload(), $actorUser);
    assertSame(201, $resCreated1['status'], 'Permohonan KIA baru dengan survei lengkap berhasil dikirim (HTTP 201)');
    $idPengajuan1 = (int)($resCreated1['data']['data']['id_pengajuan'] ?? 0);
    assertTrue($idPengajuan1 > 0, 'ID permohonan KIA baru #1 terbentuk');
    if ($idPengajuan1 > 0) $createdPengajuanIds[] = $idPengajuan1;

    // Verifikasi 3 kategori survei (SKM, SPKP, SPAK) & 22 jawaban tersimpan
    $prog1 = $model->getSurveiProgress($idPengajuan1, $actorUser['id']);
    assertTrue($prog1['is_lengkap'] === true && $prog1['jumlah_selesai'] === 3, 'Survei SKM, SPKP, SPAK (3/3) tersimpan untuk permohonan baru #1');
    $detail1 = $model->getPengajuanById($idPengajuan1, $actorUser['id']);
    assertSame(1, (int)($detail1['pengajuan']['survei_wajib'] ?? 0), 'Kolom survei_wajib = 1 pada permohonan baru');
    assertSame(1, (int)($detail1['pengajuan']['survei_wajib_selesai'] ?? 0), 'Kolom survei_wajib_selesai = 1 pada permohonan baru');

    // Verifikasi multi-anak mendapatkan petunjuk warna latar belakang masing-masing
    assertSame(2, count($detail1['anak'] ?? []), 'Permohonan #1 berisi 2 anak');
    assertSame('merah', $detail1['anak'][0]['pasfoto_background']['warna'] ?? null, 'Anak 1 (2021) mendapat petunjuk latar merah');
    assertSame('biru', $detail1['anak'][1]['pasfoto_background']['warna'] ?? null, 'Anak 2 (2022) mendapat petunjuk latar biru');

    // 2d. Akun yang sama mengajukan permohonan baru #2 TANPA survei -> TETAP DITOLAK (per permohonan baru, bukan per akun)
    $resSecondNoSurvey = $controller->handleCreate('POST', $baseInputMulti, $makeFilesPayload(), $actorUser);
    assertSame(422, $resSecondNoSurvey['status'], 'Akun yang sama mengajukan permohonan baru ke-2 tanpa survei tetap ditolak (HTTP 422)');

    // Buat permohonan baru #2 lengkap dengan survei untuk tes pilihan COD & Ambil di Kantor terpisah
    $resCreated2 = $controller->handleCreate('POST', $inputValid, $makeFilesPayload(), $actorUser);
    assertSame(201, $resCreated2['status'], 'Permohonan KIA baru #2 dengan survei lengkap berhasil (HTTP 201)');
    $idPengajuan2 = (int)($resCreated2['data']['data']['id_pengajuan'] ?? 0);
    if ($idPengajuan2 > 0) $createdPengajuanIds[] = $idPengajuan2;

    echo "\n=== 3. TEST EDIT / RESUBMIT TIDAK MEMAKSA SURVEI ULANG ===\n";
    // Tolak permohonan #1 oleh operator
    $resTolak = $controller->handleUpdateStatus('POST', ['id' => $idPengajuan1, 'status' => 'ditolak', 'alasan' => 'Perbaiki nama anak uji'], $actorOp);
    assertSame(200, $resTolak['status'], 'Operator menolak permohonan #1 untuk uji pengajuan ulang');

    // Pemohon mengajukan ulang (resubmit) TANPA parameter survei_wajib -> HARUS BERHASIL (200)
    $resResubmit = $controller->handleResubmit('POST', [
        'id' => $idPengajuan1,
        'keterangan_permohonan' => 'Perbaikan berkas KIA uji',
        'id_kecamatan' => $idKec,
        'id_desa' => $idDesa,
    ], [], $actorUser);
    assertSame(200, $resResubmit['status'], 'Edit & resubmit setelah penolakan berhasil tanpa memaksa survei ulang (HTTP 200)');

    echo "\n=== 4. TEST DATA LAMA TANPA SURVEI TETAP DAPAT DIAKSES ===\n";
    $legacyRow = $koneksi->query("SELECT id, id_user, survei_wajib, survei_wajib_selesai FROM tb_pengajuan_kia WHERE survei_wajib = 0 AND survei_wajib_selesai = 0 ORDER BY id ASC LIMIT 1")->fetch_assoc();
    if ($legacyRow) {
        $legacyId = (int)$legacyRow['id'];
        $legacyUserId = (int)$legacyRow['id_user'];
        $resLegacyDetail = $controller->handleDetail('GET', ['id' => $legacyId], ['id' => $legacyUserId, 'role' => 'user']);
        assertSame(200, $resLegacyDetail['status'], "Permohonan lama #{$legacyId} tanpa survei tetap dapat diakses (HTTP 200)");
        assertSame(0, (int)($resLegacyDetail['data']['data']['pengajuan']['survei_wajib_selesai'] ?? -1), "Data lama #{$legacyId} tetap survei_wajib_selesai = 0 (tidak dimodifikasi)");
        $pendingLegacy = $model->getPendingMandatorySurvei($legacyUserId);
        assertSame(null, $pendingLegacy, "getPendingMandatorySurvei() tidak memaksa pemohon lama #{$legacyId} mengisi survei retroaktif");
    } else {
        echo "[INFO] Tidak ada baris lama tanpa survei di DB (dilewati).\n";
    }

    echo "\n=== 5. TEST UNGGAH & UNDUH PDF KIA PER ANAK TETAP BERFUNGSI ===\n";
    $anak1Id = (int)$detail1['anak'][0]['id'];
    $anak2Id = (int)$detail1['anak'][1]['id'];
    $upPdf1 = $controller->handleUploadPdfHasil('POST', ['id_pengajuan' => $idPengajuan1, 'id_anak' => $anak1Id], [
        'dokumen_kia_pdf' => ['name' => 'kia_anak1.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdf0, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdf0)]
    ], $actorOp);
    $upPdf2 = $controller->handleUploadPdfHasil('POST', ['id_pengajuan' => $idPengajuan1, 'id_anak' => $anak2Id], [
        'dokumen_kia_pdf' => ['name' => 'kia_anak2.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdf1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdf1)]
    ], $actorOp);
    assertSame(200, $upPdf1['status'], 'Unggah PDF hasil KIA anak 1 berhasil');
    assertSame(200, $upPdf2['status'], 'Unggah PDF hasil KIA anak 2 berhasil');

    $pdfStatus1 = $model->getHasilPdfStatusByPengajuan($idPengajuan1);
    assertTrue($pdfStatus1['complete'] === true && $pdfStatus1['uploaded_count'] === 2, 'Status kelengkapan PDF per anak lengkap (2/2 anak)');

    // Selesaikan permohonan #1 & #2 agar bisa menguji unduh PDF + pengajuan cetak fisik
    $resDone1 = $controller->handleUpdateStatus('POST', ['id' => $idPengajuan1, 'status' => 'selesai', 'alasan' => ''], $actorOp);
    assertSame(200, $resDone1['status'], 'Permohonan #1 diselesaikan oleh operator');
    $resDl1 = $controller->handleDownloadPdfHasil('GET', ['id_pengajuan' => $idPengajuan1], $actorUser);
    assertSame(200, $resDl1['status'], 'Pemohon dapat mengunduh PDF hasil KIA pada permohonan #1');

    // Upload PDF & selesaikan permohonan #2
    $detail2 = $model->getPengajuanById($idPengajuan2, $actorUser['id']);
    $controller->handleUploadPdfHasil('POST', ['id_pengajuan' => $idPengajuan2, 'id_anak' => (int)$detail2['anak'][0]['id']], [
        'dokumen_kia_pdf' => ['name' => 'kia2_anak1.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdf0, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdf0)]
    ], $actorOp);
    $controller->handleUploadPdfHasil('POST', ['id_pengajuan' => $idPengajuan2, 'id_anak' => (int)$detail2['anak'][1]['id']], [
        'dokumen_kia_pdf' => ['name' => 'kia2_anak2.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdf1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pdf1)]
    ], $actorOp);
    $resDone2 = $controller->handleUpdateStatus('POST', ['id' => $idPengajuan2, 'status' => 'selesai', 'alasan' => ''], $actorOp);
    assertSame(200, $resDone2['status'], 'Permohonan #2 diselesaikan oleh operator');

    echo "\n=== 6. TEST PILIHAN PENGAMBILAN HASIL CETAK KIA (AMBIL DI KANTOR & COD) ===\n";
    // 6a. Tanpa metode pengambilan -> ditolak 422
    $resCetakNoMethod = $controller->handleAjukanCetakKia('POST', ['id_pengajuan' => $idPengajuan1], $actorUser);
    assertSame(422, $resCetakNoMethod['status'], 'Pengajuan cetak KIA tanpa metode pengambilan ditolak (HTTP 422)');

    // 6b. Ambil di Kantor -> berhasil 201 & terlihat oleh operator
    $resCetakKantor = $controller->handleAjukanCetakKia('POST', [
        'id_pengajuan' => $idPengajuan1,
        'metode_pengambilan' => 'ambil_di_kantor',
        'catatan_pemohon' => 'Diambil hari kerja jam 10',
    ], $actorUser);
    assertSame(201, $resCetakKantor['status'], 'Pengajuan cetak KIA metode Ambil di Kantor berhasil (HTTP 201)');
    assertSame('ambil_di_kantor', $resCetakKantor['data']['data']['metode_pengambilan'] ?? null, 'Metode ambil_di_kantor tersimpan di DB');
    assertSame(null, $resCetakKantor['data']['data']['alamat_pengantaran'] ?? null, 'Alamat pengantaran NULL untuk Ambil di Kantor');

    // 6c. COD / Pengantaran Mandiri TANPA alamat & kontak -> HARUS BERHASIL (201) karena pemesanan kurir dilakukan mandiri via Maxim/Grab
    $resCetakCod = $controller->handleAjukanCetakKia('POST', [
        'id_pengajuan' => $idPengajuan2,
        'metode_pengambilan' => 'cod',
        'catatan_pemohon' => 'Akan dipesankan kurir Maxim setelah selesai dicetak',
    ], $actorUser);
    assertSame(201, $resCetakCod['status'], 'Pengajuan cetak KIA metode COD / Pengantaran Mandiri tanpa alamat/kontak berhasil (HTTP 201)');
    assertSame('cod', $resCetakCod['data']['data']['metode_pengambilan'] ?? null, 'Metode cod tersimpan di DB');
    assertSame(null, $resCetakCod['data']['data']['alamat_pengantaran'] ?? null, 'Alamat pengantaran NULL saat tidak diisi (tidak diwajibkan untuk COD mandiri)');
    assertSame(null, $resCetakCod['data']['data']['kontak_pengantaran'] ?? null, 'Kontak penerima NULL saat tidak diisi (tidak diwajibkan untuk COD mandiri)');
    assertTrue(str_contains((string)($resCetakCod['data']['data']['label_metode_pengambilan'] ?? ''), 'Maxim / Grab'), 'Label metode COD mencantumkan Pengantaran Mandiri (Maxim / Grab)');

    // Operator memeriksa antrean cetak KIA & detail keduanya
    $resListCetakOp = $controller->handleListCetakKia('GET', [], $actorOp);
    assertSame(200, $resListCetakOp['status'], 'Operator dapat melihat daftar antrean cetak KIA');
    $itemsOp = $resListCetakOp['data']['data']['items'] ?? [];
    $foundKantorOp = null;
    $foundCodOp = null;
    foreach ($itemsOp as $it) {
        if ((int)$it['id_pengajuan'] === $idPengajuan1) $foundKantorOp = $it;
        if ((int)$it['id_pengajuan'] === $idPengajuan2) $foundCodOp = $it;
    }
    assertTrue($foundKantorOp !== null && $foundKantorOp['metode_pengambilan'] === 'ambil_di_kantor', 'Operator melihat pilihan Ambil di Kantor pada antrean cetak');
    assertTrue($foundCodOp !== null && $foundCodOp['metode_pengambilan'] === 'cod', 'Operator melihat pilihan COD / Pengantaran Mandiri pada antrean cetak');

    echo "\n=== 6b. TEST DOKUMEN OPSIONAL: TANPA KK, DENGAN KK OPSIONAL, DAN DENGAN SURAT KUASA ===\n";
    // Pengajuan tanpa KK dan tanpa dokumen opsional -> HARUS BERHASIL (201)
    $filesNoOptional = [
        'foto_pemohon' => ['name' => 'selfie.jpg', 'type' => 'image/jpeg', 'tmp_name' => $fotoPemohon, 'error' => UPLOAD_ERR_OK, 'size' => filesize($fotoPemohon)],
        'akta_kelahiran_0' => ['name' => 'akta1.jpg', 'type' => 'image/jpeg', 'tmp_name' => $akta0, 'error' => UPLOAD_ERR_OK, 'size' => filesize($akta0)],
        'akta_kelahiran_1' => ['name' => 'akta2.jpg', 'type' => 'image/jpeg', 'tmp_name' => $akta1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($akta1)],
        'pasfoto_anak_0' => ['name' => 'foto1.jpg', 'type' => 'image/jpeg', 'tmp_name' => $pasfoto0, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pasfoto0)],
        'pasfoto_anak_1' => ['name' => 'foto2.jpg', 'type' => 'image/jpeg', 'tmp_name' => $pasfoto1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pasfoto1)],
    ];
    $resNoKk = $controller->handleCreate('POST', $inputValid, $filesNoOptional, $actorUser);
    assertSame(201, $resNoKk['status'], 'Pengajuan KIA baru TANPA KK dan tanpa dokumen opsional berhasil (HTTP 201)');
    $idNoKk = (int)($resNoKk['data']['data']['id_pengajuan'] ?? 0);
    if ($idNoKk > 0) $createdPengajuanIds[] = $idNoKk;

    // Pengajuan dengan Surat Kuasa (tanpa KK) -> HARUS BERHASIL (201), tersimpan jenis_dokumen = surat_kuasa, tidak menimpa dokumen wajib
    $suratKuasaFile = createTempJpeg('surat_kuasa', 600, 800);
    $tempFiles[] = $suratKuasaFile;
    $filesWithSuratKuasa = array_merge($filesNoOptional, [
        'surat_kuasa' => ['name' => 'surat_kuasa_wali.jpg', 'type' => 'image/jpeg', 'tmp_name' => $suratKuasaFile, 'error' => UPLOAD_ERR_OK, 'size' => filesize($suratKuasaFile)],
    ]);
    $resSuratKuasa = $controller->handleCreate('POST', $inputValid, $filesWithSuratKuasa, $actorUser);
    assertSame(201, $resSuratKuasa['status'], 'Pengajuan KIA baru dengan Surat Kuasa (tanpa KK) berhasil (HTTP 201)');
    $idSuratKuasa = (int)($resSuratKuasa['data']['data']['id_pengajuan'] ?? 0);
    if ($idSuratKuasa > 0) $createdPengajuanIds[] = $idSuratKuasa;

    $detailSkOp = $model->getPengajuanById($idSuratKuasa);
    $docTypesSk = array_column($detailSkOp['dokumen'] ?? [], 'jenis_dokumen');
    assertTrue(in_array('surat_kuasa', $docTypesSk, true), 'Dokumen surat_kuasa tersimpan dan dapat dilihat Operator');
    assertTrue(in_array('foto_pemohon', $docTypesSk, true) && in_array('akta_kelahiran', $docTypesSk, true), 'Dokumen wajib (foto_pemohon & akta_kelahiran) tetap utuh saat surat_kuasa diunggah');
    assertTrue(!in_array('fc_kk', $docTypesSk, true), 'Tidak ada dokumen fc_kk palsu ketika hanya surat_kuasa yang diunggah');

    // Pengajuan #1 tadi memakai KK opsional -> pastikan fc_kk tersimpan & terlihat oleh Operator
    $detailKkOp = $model->getPengajuanById($idPengajuan1);
    $docTypesKk = array_column($detailKkOp['dokumen'] ?? [], 'jenis_dokumen');
    assertTrue(in_array('fc_kk', $docTypesKk, true), 'Dokumen KK opsional (fc_kk) tersimpan dan dapat dilihat Operator');

    echo "\n=== 7. TEST KONSISTENSI UI FRONTEND ===\n";
    $kiaPhp = (string)file_get_contents(__DIR__ . '/../public/user/kia.php');
    $statusPhp = (string)file_get_contents(__DIR__ . '/../public/user/status_permohonan.php');
    $prosesPhp = (string)file_get_contents(__DIR__ . '/../public/user/proses_pengajuan.php');
    assertTrue(str_contains($kiaPhp, 'getPasfotoBackgroundGuidance') && str_contains($kiaPhp, 'Wajib Latar Belakang MERAH') && str_contains($kiaPhp, 'Wajib Latar Belakang BIRU'), 'UI kia.php menampilkan petunjuk warna latar merah (ganjil) dan biru (genap) per anak');
    assertTrue(str_contains($kiaPhp, '480 &times; 600 piksel (rasio 4:5)') && str_contains($kiaPhp, 'sistem tidak mengganti warna latar secara otomatis'), 'UI kia.php mempertahankan ukuran 480x600 rasio 4:5 dan menegaskan tidak ada pengubahan warna latar otomatis');
    assertTrue(str_contains($kiaPhp, '5. Survei Kepuasan Pelayanan Wajib (SKM, SPKP, SPAK)') && str_contains($kiaPhp, 'openKiaSurveiModalForNewSubmission'), 'UI kia.php menampilkan survei wajib SKM, SPKP, SPAK untuk permohonan baru');
    assertTrue(str_contains($kiaPhp, 'Dokumen Pendukung (Opsional)') && str_contains($kiaPhp, 'selectOptionalDocType') && str_contains($kiaPhp, 'Kartu Keluarga (KK)') && str_contains($kiaPhp, 'Surat Kuasa'), 'UI kia.php memiliki accordion Dokumen Pendukung (Opsional) dengan pilihan KK atau Surat Kuasa');
    assertTrue(str_contains($statusPhp, 'cetakMetodeKantor') && str_contains($statusPhp, 'cetakMetodeCod') && str_contains($statusPhp, 'Pemesanan dan biaya pengantaran menjadi tanggung jawab pemohon.') && !str_contains($statusPhp, 'cetakKiaAlamatPengantaran'), 'UI status_permohonan.php menampilkan modal pilihan Ambil di Kantor & COD Mandiri (Maxim/Grab) tanpa kolom alamat/kontak wajib');
    assertTrue(str_contains($prosesPhp, "'Pengambilan di Kantor'") && str_contains($prosesPhp, "'COD'") && !str_contains($prosesPhp, 'Maxim atau Grab') && str_contains($prosesPhp, "'surat_kuasa' => 'Surat Kuasa'"), 'UI operator proses_pengajuan.php menampilkan label ringkas Pengambilan di Kantor / COD tanpa deskripsi panjang serta label Surat Kuasa');

} finally {
    // Bersihkan seluruh data uji agar database asli tetap bersih 100%
    if (!empty($createdPengajuanIds)) {
        $idList = implode(',', array_map('intval', $createdPengajuanIds));
        @$koneksi->query("DELETE FROM tb_cetak_kia WHERE id_pengajuan IN ({$idList})");
        @$koneksi->query("DELETE FROM tb_permohonan_status_history WHERE source_table = 'tb_pengajuan_kia' AND permohonan_id IN ({$idList})");
        @$koneksi->query("DELETE FROM tb_notifikasi WHERE source_table = 'tb_pengajuan_kia' AND permohonan_id IN ({$idList})");
        @$koneksi->query("DELETE FROM tb_whatsapp_log WHERE source_table = 'tb_pengajuan_kia' AND permohonan_id IN ({$idList})");
        @$koneksi->query("DELETE FROM tb_pengajuan_kia WHERE id IN ({$idList})");
    }
    if ($origPengaturan) {
        $b = (int)$origPengaturan['blangko_tersedia'];
        $t = (int)$origPengaturan['tinta_tersedia'];
        $r = (int)$origPengaturan['ribbon_tersedia'];
        @$koneksi->query("UPDATE tb_pengaturan_cetak_kia SET blangko_tersedia = {$b}, tinta_tersedia = {$t}, ribbon_tersedia = {$r} WHERE id = 1");
    }
    foreach ($tempFiles as $tf) {
        if (is_file($tf)) @unlink($tf);
    }
    removeDirRecursive($tmpUploadDir);
}

echo "\n====================================\n";
echo "TOTAL PASS: {$passed}, TOTAL FAIL: {$failed}\n";
exit($failed > 0 ? 1 : 0);
