<?php
session_start();

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../app/config/koneksi.php';
require_once __DIR__ . '/harga.php';
require_once __DIR__ . '/../app/config/pengaturan_perawatan.php';

date_default_timezone_set('Asia/Jakarta');
$conn->query("SET time_zone = '+07:00'");

// ===================== SETUP TABEL =====================
$conn->query("
    CREATE TABLE IF NOT EXISTS billing_sesi (
        id INT AUTO_INCREMENT PRIMARY KEY,
        perangkat_id INT NOT NULL,
        waktu_mulai DATETIME NOT NULL,
        waktu_selesai DATETIME DEFAULT NULL,
        tarif_per_jam DECIMAL(12,2) NOT NULL,
        durasi_jam INT DEFAULT NULL,
        durasi_menit INT DEFAULT 0,
        total_biaya DECIMAL(12,2) DEFAULT NULL,
        status ENUM('Berjalan','Selesai') DEFAULT 'Berjalan',
        INDEX (perangkat_id),
        INDEX (status)
    ) ENGINE=InnoDB
");

if ($conn->query("SHOW COLUMNS FROM billing_sesi LIKE 'durasi_jam'")->num_rows === 0) {
    $conn->query("ALTER TABLE billing_sesi ADD COLUMN durasi_jam INT DEFAULT NULL AFTER tarif_per_jam");
}
if ($conn->query("SHOW COLUMNS FROM billing_sesi LIKE 'durasi_menit'")->num_rows === 0) {
    $conn->query("ALTER TABLE billing_sesi ADD COLUMN durasi_menit INT DEFAULT 0 AFTER durasi_jam");
}

siapkanTabelPengaturanPerawatan($conn);

$pesan = $_SESSION['flash_pesan'] ?? '';
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_pesan'], $_SESSION['flash_error']);

const JENIS_PERANGKAT_VALID = ['PC', 'PS4', 'VIP PS5'];
const DURASI_MAX_MENIT = 1440;

function postInt($key, $default = 0) {
    $v = filter_input(INPUT_POST, $key, FILTER_VALIDATE_INT);
    if ($v === false || $v === null) return $default;
    return (int)$v;
}

function jsonResponse($ok, $msg, $extra = []) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array_merge(['ok' => $ok, 'msg' => $msg], $extra));
    exit;
}

// ===================== PROSES POST =====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';
    $perangkatId = filter_input(INPUT_POST, 'perangkat_id', FILTER_VALIDATE_INT);
    $isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
           || (isset($_POST['ajax']) && $_POST['ajax'] === '1');

    if ($aksi === 'simpan_catatan_perawatan') {
        try {
            $catatanBaru = trim($_POST['catatan_perawatan'] ?? '');
            if (mb_strlen($catatanBaru) > 500) throw new Exception('Catatan maksimal 500 karakter.');
            setCatatanPerawatan($conn, $catatanBaru);
            $msg = $catatanBaru === '' ? 'Catatan perawatan berhasil dihapus.' : 'Catatan perawatan berhasil disimpan.';
            if ($isAjax) jsonResponse(true, $msg);
            $_SESSION['flash_pesan'] = $msg;
        } catch (Throwable $e) {
            if ($isAjax) jsonResponse(false, $e->getMessage());
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . $_SERVER['PHP_SELF']); exit;
    }

    if ($aksi === 'tambah_perangkat') {
        try {
            $kode  = trim($_POST['kode'] ?? '');
            $nama  = trim($_POST['nama'] ?? '');
            $jenis = trim($_POST['jenis'] ?? '');
            $tarif = (float)($_POST['tarif_per_jam'] ?? 0);
            if ($kode === '') throw new Exception('Kode perangkat wajib diisi.');
            if (!in_array($jenis, JENIS_PERANGKAT_VALID, true)) throw new Exception('Jenis perangkat tidak valid.');
            if ($tarif < 0) throw new Exception('Tarif tidak boleh negatif.');

            $stmt = $conn->prepare("SELECT id FROM perangkat WHERE kode = ? LIMIT 1");
            $stmt->bind_param('s', $kode); $stmt->execute();
            if ($stmt->get_result()->fetch_assoc()) { $stmt->close(); throw new Exception('Kode perangkat "' . $kode . '" sudah digunakan.'); }
            $stmt->close();

            $status = 'Tersedia';
            $stmt = $conn->prepare("INSERT INTO perangkat (kode, nama, jenis, status, tarif_per_jam) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param('ssssd', $kode, $nama, $jenis, $status, $tarif);
            $stmt->execute(); $stmt->close();

            $msg = 'Perangkat "' . $kode . '" berhasil ditambahkan.';
            if ($isAjax) jsonResponse(true, $msg);
            $_SESSION['flash_pesan'] = $msg;
        } catch (Throwable $e) {
            if ($isAjax) jsonResponse(false, $e->getMessage());
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . $_SERVER['PHP_SELF']); exit;
    }

    if ($aksi === 'hapus_perangkat') {
        try {
            if (!$perangkatId) throw new Exception('Perangkat tidak valid.');
            $conn->begin_transaction();
            $stmt = $conn->prepare("SELECT id, kode, nama, status FROM perangkat WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $perangkatId); $stmt->execute();
            $p = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$p) throw new Exception('Perangkat tidak ditemukan.');

            $stmt = $conn->prepare("SELECT id FROM billing_sesi WHERE perangkat_id = ? AND status = 'Berjalan' LIMIT 1");
            $stmt->bind_param('i', $perangkatId); $stmt->execute();
            $aktif = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($aktif) throw new Exception('Tidak bisa menghapus: perangkat masih memiliki billing berjalan.');
            if ($p['status'] === 'Digunakan') throw new Exception('Tidak bisa menghapus: perangkat sedang digunakan.');

            $stmt = $conn->prepare("DELETE FROM billing_sesi WHERE perangkat_id = ?");
            $stmt->bind_param('i', $perangkatId); $stmt->execute(); $stmt->close();

            $checkBooking = $conn->query("SHOW TABLES LIKE 'booking_vip'");
            if ($checkBooking && $checkBooking->num_rows > 0) {
                $stmt = $conn->prepare("DELETE FROM booking_vip WHERE perangkat_id = ?");
                $stmt->bind_param('i', $perangkatId); $stmt->execute(); $stmt->close();
            }

            $stmt = $conn->prepare("DELETE FROM perangkat WHERE id = ?");
            $stmt->bind_param('i', $perangkatId); $stmt->execute(); $stmt->close();

            $conn->commit();
            $namaTampil = $p['nama'] ?: $p['kode'];
            $msg = "Perangkat \"{$namaTampil}\" berhasil dihapus.";
            if ($isAjax) jsonResponse(true, $msg);
            $_SESSION['flash_pesan'] = $msg;
        } catch (Throwable $e) {
            $conn->rollback();
            if ($isAjax) jsonResponse(false, $e->getMessage());
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . $_SERVER['PHP_SELF']); exit;
    }

    if ($aksi === 'mulai_banyak') {
        try {
            $items = $_POST['items'] ?? [];
            if (!is_array($items) || count($items) === 0) throw new Exception('Pilih minimal satu perangkat dan isi durasinya.');

            $sekarang = date('Y-m-d H:i:s');
            $conn->begin_transaction();
            $berhasil = 0; $gagalList = [];

            foreach ($items as $pidStr => $it) {
                $pid = (int)$pidStr; if ($pid <= 0) continue;
                $jamInput = (int)($it['jam'] ?? 0); $menitInput = (int)($it['menit'] ?? 0);
                if ($jamInput < 0 || $menitInput < 0 || $menitInput > 59) { $gagalList[] = "ID {$pid}: jam/menit tidak valid"; continue; }
                $totalMenit = ($jamInput * 60) + $menitInput;
                if ($totalMenit < 1 || $totalMenit > DURASI_MAX_MENIT) { $gagalList[] = "ID {$pid}: durasi harus 1–1440 menit"; continue; }
                $durasiJamSimpan = intdiv($totalMenit, 60); $durasiMenitSimpan = $totalMenit % 60;

                $stmt = $conn->prepare("SELECT id, jenis, nama, status, tarif_per_jam FROM perangkat WHERE id = ? FOR UPDATE");
                $stmt->bind_param('i', $pid); $stmt->execute();
                $p = $stmt->get_result()->fetch_assoc(); $stmt->close();
                if (!$p) { $gagalList[] = "ID {$pid}: tidak ditemukan"; continue; }
                $labelP = $p['nama'] ?: ('ID '.$pid);
                if ($p['status'] !== 'Tersedia') { $gagalList[] = "{$labelP}: status {$p['status']}"; continue; }

                $stmt = $conn->prepare("SELECT id FROM billing_sesi WHERE perangkat_id = ? AND status = 'Berjalan' LIMIT 1");
                $stmt->bind_param('i', $pid); $stmt->execute();
                $aktif = $stmt->get_result()->fetch_assoc(); $stmt->close();
                if ($aktif) { $gagalList[] = "{$labelP}: sudah ada sesi aktif"; continue; }

                $kategori = kategoriPerangkat($p['jenis'], $p['nama']);
                $tarif = (float)$p['tarif_per_jam'];
                if ($kategori === null && $tarif <= 0) { $gagalList[] = "{$labelP}: tarif belum diatur"; continue; }

                $stmt = $conn->prepare("INSERT INTO billing_sesi (perangkat_id, waktu_mulai, tarif_per_jam, durasi_jam, durasi_menit, status) VALUES (?, ?, ?, ?, ?, 'Berjalan')");
                $stmt->bind_param('isdii', $pid, $sekarang, $tarif, $durasiJamSimpan, $durasiMenitSimpan);
                $stmt->execute(); $stmt->close();

                $stmt = $conn->prepare("UPDATE perangkat SET status = 'Digunakan' WHERE id = ? AND status = 'Tersedia'");
                $stmt->bind_param('i', $pid); $stmt->execute();
                if ($stmt->affected_rows !== 1) { $stmt->close(); $gagalList[] = "{$labelP}: status berubah saat proses"; continue; }
                $stmt->close();

                if (preg_match('/VIP/i', $p['jenis'] . ' ' . $p['nama'])) {
                    $waktuSelesaiAwal = date('Y-m-d H:i:s', strtotime($sekarang) + $totalMenit * 60);
                    $durasiBookingJam = max(1, (int) ceil($totalMenit / 60));
                    $stmtBook = $conn->prepare("SELECT id FROM booking_vip WHERE perangkat_id = ? AND status IN ('Menunggu', 'Dipesan') AND waktu_selesai >= ? ORDER BY waktu_mulai ASC LIMIT 1 FOR UPDATE");
                    $stmtBook->bind_param('is', $pid, $sekarang); $stmtBook->execute();
                    $bookingAda = $stmtBook->get_result()->fetch_assoc(); $stmtBook->close();
                    if ($bookingAda) {
                        $stmtUpdateB = $conn->prepare("UPDATE booking_vip SET waktu_mulai = ?, waktu_selesai = ?, durasi_jam = ?, status = 'Dipesan' WHERE id = ?");
                        $stmtUpdateB->bind_param('ssii', $sekarang, $waktuSelesaiAwal, $durasiBookingJam, $bookingAda['id']);
                        $stmtUpdateB->execute(); $stmtUpdateB->close();
                    } else {
                        $estimasiAwal = hitungBiayaSesi('PS5', $sekarang, $waktuSelesaiAwal, 0);
                        $stmtInsertB = $conn->prepare("INSERT INTO booking_vip (perangkat_id, nama_pelanggan, no_hp, waktu_mulai, waktu_selesai, durasi_jam, estimasi_biaya, status) VALUES (?, 'Walk-in (Admin)', '-', ?, ?, ?, ?, 'Dipesan')");
                        $stmtInsertB->bind_param('issid', $pid, $sekarang, $waktuSelesaiAwal, $durasiBookingJam, $estimasiAwal);
                        $stmtInsertB->execute(); $stmtInsertB->close();
                    }
                }
                $berhasil++;
            }
            $conn->commit();

            $msg = $berhasil > 0 ? "{$berhasil} perangkat berhasil mulai billing." : '';
            if (count($gagalList) > 0) {
                if ($isAjax) jsonResponse($berhasil > 0, $msg, ['error' => 'Sebagian gagal: ' . implode('; ', $gagalList), 'berhasil' => $berhasil]);
                $_SESSION['flash_error'] = 'Sebagian gagal: ' . implode('; ', $gagalList);
            }
            if ($berhasil === 0 && count($gagalList) === 0) {
                if ($isAjax) jsonResponse(false, 'Tidak ada perangkat yang diproses.');
                $_SESSION['flash_error'] = 'Tidak ada perangkat yang diproses.';
            }
            if ($isAjax) jsonResponse(true, $msg, ['berhasil' => $berhasil]);
            $_SESSION['flash_pesan'] = $msg;
        } catch (Throwable $e) {
            $conn->rollback();
            if ($isAjax) jsonResponse(false, $e->getMessage());
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . $_SERVER['PHP_SELF']); exit;
    }

    if ($aksi === 'perawatan_jenis' || $aksi === 'selesai_perawatan_jenis') {
        $jenisTarget = trim($_POST['jenis'] ?? '');
        if (!in_array($jenisTarget, JENIS_PERANGKAT_VALID, true)) {
            if ($isAjax) jsonResponse(false, 'Jenis perangkat tidak valid.');
            $_SESSION['flash_error'] = 'Jenis perangkat tidak valid.';
            header('Location: ' . $_SERVER['PHP_SELF']); exit;
        }
        try {
            $conn->begin_transaction();
            if ($aksi === 'perawatan_jenis') {
                $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM billing_sesi b JOIN perangkat p ON p.id = b.perangkat_id WHERE b.status = 'Berjalan' AND p.jenis = ?");
                $stmt->bind_param('s', $jenisTarget); $stmt->execute();
                $aktifCount = (int) $stmt->get_result()->fetch_assoc()['n']; $stmt->close();
                if ($aktifCount > 0) throw new Exception("Masih ada {$aktifCount} sesi billing berjalan di kategori {$jenisTarget}.");
                $stmt = $conn->prepare("UPDATE perangkat SET status = 'Perawatan' WHERE jenis = ? AND status = 'Tersedia'");
                $stmt->bind_param('s', $jenisTarget); $stmt->execute();
                $affected = $stmt->affected_rows; $stmt->close();
                if ($affected === 0) throw new Exception("Tidak ada perangkat {$jenisTarget} berstatus Tersedia.");
                $msg = "{$affected} perangkat {$jenisTarget} masuk perawatan.";
            } else {
                $stmt = $conn->prepare("UPDATE perangkat SET status = 'Tersedia' WHERE jenis = ? AND status = 'Perawatan'");
                $stmt->bind_param('s', $jenisTarget); $stmt->execute();
                $affected = $stmt->affected_rows; $stmt->close();
                if ($affected === 0) throw new Exception("Tidak ada perangkat {$jenisTarget} berstatus Perawatan.");
                $msg = "{$affected} perangkat {$jenisTarget} selesai perawatan.";
            }
            $conn->commit();
            if ($isAjax) jsonResponse(true, $msg);
            $_SESSION['flash_pesan'] = $msg;
        } catch (Throwable $e) {
            $conn->rollback();
            if ($isAjax) jsonResponse(false, $e->getMessage());
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . $_SERVER['PHP_SELF']); exit;
    }

    if (!in_array($aksi, ['mulai', 'berhenti', 'perawatan', 'selesai_perawatan', 'tambah_waktu'], true) || !$perangkatId) {
        if ($isAjax) jsonResponse(false, 'Permintaan tidak valid.');
        $_SESSION['flash_error'] = 'Permintaan tidak valid.';
    } else {
        try {
            $conn->begin_transaction();
            $stmt = $conn->prepare("SELECT id, jenis, nama, status, tarif_per_jam FROM perangkat WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $perangkatId); $stmt->execute();
            $perangkat = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$perangkat) throw new Exception('Perangkat tidak ditemukan.');

            $kategori = kategoriPerangkat($perangkat['jenis'], $perangkat['nama']);
            $sekarang = date('Y-m-d H:i:s');
            $msgOut = '';

            if ($aksi === 'perawatan' || $aksi === 'selesai_perawatan') {
                if ($aksi === 'perawatan') {
                    $stmt = $conn->prepare("SELECT id FROM billing_sesi WHERE perangkat_id = ? AND status = 'Berjalan' LIMIT 1");
                    $stmt->bind_param('i', $perangkatId); $stmt->execute();
                    $sesiAktif = $stmt->get_result()->fetch_assoc(); $stmt->close();
                    if ($sesiAktif) throw new Exception('Hentikan billing sebelum perangkat masuk perawatan.');
                    if ($perangkat['status'] !== 'Tersedia') throw new Exception('Hanya perangkat Tersedia yang dapat masuk perawatan.');
                    $statusBaru = 'Perawatan'; $msgOut = 'Perangkat berhasil masuk perawatan.';
                } else {
                    if ($perangkat['status'] !== 'Perawatan') throw new Exception('Perangkat tidak sedang dalam perawatan.');
                    $statusBaru = 'Tersedia'; $msgOut = 'Perangkat tersedia kembali.';
                }
                $stmt = $conn->prepare("UPDATE perangkat SET status = ? WHERE id = ?");
                $stmt->bind_param('si', $statusBaru, $perangkatId); $stmt->execute(); $stmt->close();

            } elseif ($aksi === 'mulai') {
                $jamInput = postInt('durasi_jam'); $menitInput = postInt('durasi_menit');
                if ($jamInput < 0 || $menitInput < 0 || $menitInput > 59) throw new Exception('Jam harus ≥ 0 dan menit antara 0–59.');
                $totalMenit = ($jamInput * 60) + $menitInput;
                if ($totalMenit < 1 || $totalMenit > DURASI_MAX_MENIT) throw new Exception('Durasi harus antara 1 menit sampai 24 jam.');
                $durasiJamSimpan = intdiv($totalMenit, 60); $durasiMenitSimpan = $totalMenit % 60;

                if ($perangkat['status'] !== 'Tersedia') throw new Exception('Perangkat tidak tersedia untuk memulai billing.');

                $stmt = $conn->prepare("SELECT id FROM billing_sesi WHERE perangkat_id = ? AND status = 'Berjalan' LIMIT 1");
                $stmt->bind_param('i', $perangkatId); $stmt->execute();
                if ($stmt->get_result()->fetch_assoc()) { $stmt->close(); throw new Exception('Perangkat masih memiliki sesi aktif.'); }
                $stmt->close();

                $tarif = (float)$perangkat['tarif_per_jam'];
                if ($kategori === null && $tarif <= 0) throw new Exception('Tarif dasar belum diatur.');

                $stmt = $conn->prepare("INSERT INTO billing_sesi (perangkat_id, waktu_mulai, tarif_per_jam, durasi_jam, durasi_menit, status) VALUES (?, ?, ?, ?, ?, 'Berjalan')");
                $stmt->bind_param('isdii', $perangkatId, $sekarang, $tarif, $durasiJamSimpan, $durasiMenitSimpan);
                $stmt->execute(); $stmt->close();

                $stmt = $conn->prepare("UPDATE perangkat SET status = 'Digunakan' WHERE id = ? AND status = 'Tersedia'");
                $stmt->bind_param('i', $perangkatId); $stmt->execute();
                if ($stmt->affected_rows !== 1) { $stmt->close(); throw new Exception('Status perangkat berubah. Coba lagi.'); }
                $stmt->close();

                if (preg_match('/VIP/i', $perangkat['jenis'] . ' ' . $perangkat['nama'])) {
                    $waktuSelesaiAwal = date('Y-m-d H:i:s', strtotime($sekarang) + $totalMenit * 60);
                    $durasiBookingJam = max(1, (int) ceil($totalMenit / 60));
                    $stmtBook = $conn->prepare("SELECT id FROM booking_vip WHERE perangkat_id = ? AND status IN ('Menunggu', 'Dipesan') AND waktu_selesai >= ? ORDER BY waktu_mulai ASC LIMIT 1 FOR UPDATE");
                    $stmtBook->bind_param('is', $perangkatId, $sekarang); $stmtBook->execute();
                    $bookingAda = $stmtBook->get_result()->fetch_assoc(); $stmtBook->close();
                    if ($bookingAda) {
                        $stmtUpdateB = $conn->prepare("UPDATE booking_vip SET waktu_mulai = ?, waktu_selesai = ?, durasi_jam = ?, status = 'Dipesan' WHERE id = ?");
                        $stmtUpdateB->bind_param('ssii', $sekarang, $waktuSelesaiAwal, $durasiBookingJam, $bookingAda['id']);
                        $stmtUpdateB->execute(); $stmtUpdateB->close();
                    } else {
                        $estimasiAwal = hitungBiayaSesi('PS5', $sekarang, $waktuSelesaiAwal, 0);
                        $stmtInsertB = $conn->prepare("INSERT INTO booking_vip (perangkat_id, nama_pelanggan, no_hp, waktu_mulai, waktu_selesai, durasi_jam, estimasi_biaya, status) VALUES (?, 'Walk-in (Admin)', '-', ?, ?, ?, ?, 'Dipesan')");
                        $stmtInsertB->bind_param('issid', $perangkatId, $sekarang, $waktuSelesaiAwal, $durasiBookingJam, $estimasiAwal);
                        $stmtInsertB->execute(); $stmtInsertB->close();
                    }
                }

                $jamSelesai = date('H:i', strtotime($sekarang) + $totalMenit * 60);
                $label = $jamInput > 0 && $menitInput > 0 ? "{$jamInput} jam {$menitInput} menit" : ($jamInput > 0 ? "{$jamInput} jam" : "{$menitInput} menit");
                $msgOut = "Billing dimulai · {$label} · selesai jam {$jamSelesai}.";

            } elseif ($aksi === 'tambah_waktu') {
                $tambahJam = postInt('tambahan_jam'); $tambahMenit = postInt('tambahan_menit');
                if ($tambahJam < 0 || $tambahMenit < 0 || $tambahMenit > 59) throw new Exception('Tambahan jam ≥ 0 dan menit 0–59.');
                $tambahTotalMenit = ($tambahJam * 60) + $tambahMenit;
                if ($tambahTotalMenit < 1) throw new Exception('Tambahan minimal 1 menit.');

                $stmt = $conn->prepare("SELECT id, waktu_mulai, durasi_jam, durasi_menit FROM billing_sesi WHERE perangkat_id = ? AND status = 'Berjalan' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $stmt->bind_param('i', $perangkatId); $stmt->execute();
                $sesiAktif = $stmt->get_result()->fetch_assoc(); $stmt->close();
                if (!$sesiAktif) throw new Exception('Tidak ada sesi aktif.');

                $durasiLamaMenit = ((int)($sesiAktif['durasi_jam'] ?? 0)) * 60 + ((int)($sesiAktif['durasi_menit'] ?? 0));
                $durasiBaruMenit = $durasiLamaMenit + $tambahTotalMenit;
                if ($durasiBaruMenit > DURASI_MAX_MENIT) {
                    $sisa = DURASI_MAX_MENIT - $durasiLamaMenit;
                    throw new Exception('Total durasi tidak boleh melebihi 24 jam. Sisa kuota: ' . floor($sisa/60) . ' jam ' . ($sisa%60) . ' menit.');
                }

                if (preg_match('/VIP/i', $perangkat['jenis'] . ' ' . $perangkat['nama'])) {
                    $stmtBook = $conn->prepare("SELECT id, waktu_mulai, waktu_selesai, durasi_jam, nama_pelanggan FROM booking_vip WHERE perangkat_id = ? AND status = 'Dipesan' AND waktu_selesai >= ? ORDER BY waktu_mulai ASC LIMIT 1 FOR UPDATE");
                    $stmtBook->bind_param('is', $perangkatId, $sesiAktif['waktu_mulai']); $stmtBook->execute();
                    $bookingAktif = $stmtBook->get_result()->fetch_assoc(); $stmtBook->close();
                    if ($bookingAktif) {
                        $waktuSelesaiLama = $bookingAktif['waktu_selesai'];
                        $waktuSelesaiBaru = date('Y-m-d H:i:s', strtotime($waktuSelesaiLama) + $tambahTotalMenit * 60);
                        $durasiBaruBooking = (int)$bookingAktif['durasi_jam'] + (int) ceil($tambahTotalMenit / 60);

                        $stmtNext = $conn->prepare("SELECT waktu_mulai, nama_pelanggan FROM booking_vip WHERE perangkat_id = ? AND status IN ('Menunggu', 'Dipesan') AND waktu_mulai >= ? AND id != ? ORDER BY waktu_mulai ASC LIMIT 1 FOR UPDATE");
                        $stmtNext->bind_param('isi', $perangkatId, $waktuSelesaiLama, $bookingAktif['id']); $stmtNext->execute();
                        $nextBooking = $stmtNext->get_result()->fetch_assoc(); $stmtNext->close();

                        if ($nextBooking && $waktuSelesaiBaru > $nextBooking['waktu_mulai']) {
                            $jamBentrok = date('H:i', strtotime($nextBooking['waktu_mulai']));
                            throw new Exception("Bentrok dengan booking berikutnya (a.n. {$nextBooking['nama_pelanggan']}) jam $jamBentrok.");
                        }

                        $estimasiBaru = hitungBiayaSesi('PS5', $bookingAktif['waktu_mulai'], $waktuSelesaiBaru, 0);
                        $stmtUpdateBook = $conn->prepare("UPDATE booking_vip SET waktu_selesai = ?, durasi_jam = ?, estimasi_biaya = ? WHERE id = ?");
                        $stmtUpdateBook->bind_param('sidi', $waktuSelesaiBaru, $durasiBaruBooking, $estimasiBaru, $bookingAktif['id']);
                        $stmtUpdateBook->execute(); $stmtUpdateBook->close();
                    }
                }

                $durasiJamBaru = intdiv($durasiBaruMenit, 60); $durasiMenitBaru = $durasiBaruMenit % 60;
                $stmt = $conn->prepare("UPDATE billing_sesi SET durasi_jam = ?, durasi_menit = ? WHERE id = ?");
                $stmt->bind_param('iii', $durasiJamBaru, $durasiMenitBaru, $sesiAktif['id']);
                $stmt->execute(); $stmt->close();

                $jamSelesai = date('H:i', strtotime($sesiAktif['waktu_mulai']) + $durasiBaruMenit * 60);
                $label = $tambahJam > 0 && $tambahMenit > 0 ? "{$tambahJam} jam {$tambahMenit} menit" : ($tambahJam > 0 ? "{$tambahJam} jam" : "{$tambahMenit} menit");
                $msgOut = "Waktu ditambah {$label}. Total {$durasiJamBaru} jam {$durasiMenitBaru} menit · selesai jam {$jamSelesai}.";

            } else { // berhenti
                $stmt = $conn->prepare("SELECT id, waktu_mulai, tarif_per_jam FROM billing_sesi WHERE perangkat_id = ? AND status = 'Berjalan' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $stmt->bind_param('i', $perangkatId); $stmt->execute();
                $sesi = $stmt->get_result()->fetch_assoc(); $stmt->close();
                if (!$sesi) throw new Exception('Tidak ditemukan sesi billing aktif.');

                $biaya = 0;
                try { $biaya = hitungBiayaSesi($kategori, $sesi['waktu_mulai'], $sekarang, $sesi['tarif_per_jam']); }
                catch (Throwable $e) {
                    $mulaiTs = strtotime($sesi['waktu_mulai']); $nowTs = strtotime($sekarang);
                    $detik = max(0, $nowTs - $mulaiTs); $jam = max(1, (int)ceil($detik / 3600));
                    $biaya = (float)$sesi['tarif_per_jam'] * $jam;
                }

                $stmt = $conn->prepare("UPDATE billing_sesi SET waktu_selesai = ?, total_biaya = ?, status = 'Selesai' WHERE id = ? AND status = 'Berjalan'");
                $stmt->bind_param('sdi', $sekarang, $biaya, $sesi['id']); $stmt->execute();
                if ($stmt->affected_rows !== 1) { $stmt->close(); throw new Exception('Gagal update billing_sesi ke status Selesai.'); }
                $stmt->close();

                $stmt = $conn->prepare("UPDATE perangkat SET status = 'Tersedia' WHERE id = ? AND status = 'Digunakan'");
                $stmt->bind_param('i', $perangkatId); $stmt->execute(); $stmt->close();

                if (preg_match('/VIP/i', $perangkat['jenis'] . ' ' . $perangkat['nama'])) {
                    $stmtBookDone = $conn->prepare("UPDATE booking_vip SET status = 'Selesai', waktu_selesai = ? WHERE perangkat_id = ? AND status = 'Dipesan' AND waktu_mulai <= ?");
                    $stmtBookDone->bind_param('sis', $sekarang, $perangkatId, $sekarang);
                    $stmtBookDone->execute(); $stmtBookDone->close();
                }
                $msgOut = 'Billing selesai. Total biaya: ' . rupiah($biaya);
            }

            $conn->commit();
            if ($isAjax) jsonResponse(true, $msgOut, ['perangkat_id' => $perangkatId, 'aksi' => $aksi]);
            $_SESSION['flash_pesan'] = $msgOut;
        } catch (Throwable $e) {
            $conn->rollback();
            if ($isAjax) jsonResponse(false, $e->getMessage(), ['perangkat_id' => $perangkatId, 'aksi' => $aksi]);
            $_SESSION['flash_pesan'] = '';
            $_SESSION['flash_error'] = $e->getMessage();
        }
    }

    $riwayatPageRedirect = filter_input(INPUT_POST, 'riwayat_page', FILTER_VALIDATE_INT);
    $redirect = $_SERVER['PHP_SELF'];
    if ($riwayatPageRedirect && $riwayatPageRedirect > 1) $redirect .= '?riwayat_page=' . $riwayatPageRedirect;
    header('Location: ' . $redirect);
    exit;
}

// ===================== AMBIL DATA =====================
$sql = "
    SELECT p.id, p.kode, p.nama, p.jenis, p.status, p.tarif_per_jam,
        b.id AS sesi_id, b.waktu_mulai, b.tarif_per_jam AS tarif_sesi,
        b.durasi_jam, b.durasi_menit
    FROM perangkat p
    LEFT JOIN billing_sesi b ON b.perangkat_id = p.id AND b.status = 'Berjalan'
    ORDER BY p.jenis, p.kode, p.id
";
$result = $conn->query($sql);
$perangkatList = [];
while ($row = $result->fetch_assoc()) $perangkatList[] = $row;

$perJenis = [];
foreach (JENIS_PERANGKAT_VALID as $j) $perJenis[$j] = [];
foreach ($perangkatList as $p) {
    $j = $p['jenis'];
    if (!isset($perJenis[$j])) $perJenis[$j] = [];
    $perJenis[$j][] = $p;
}

$ringkasJenis = [];
foreach ($perJenis as $jenis => $list) {
    $total = $dipakai = $tersedia = $perawatan = 0;
    foreach ($list as $p) {
        $total++;
        if (!empty($p['sesi_id'])) { $dipakai++; continue; }
        if ($p['status'] === 'Tersedia') $tersedia++;
        elseif ($p['status'] === 'Perawatan') $perawatan++;
        else $dipakai++;
    }
    $ringkasJenis[$jenis] = compact('total', 'tersedia', 'dipakai', 'perawatan');
}

$dataCatatan = getCatatanPerawatan($conn);
$catatanPerawatan = trim((string)($dataCatatan['catatan'] ?? ''));
$diperbaruiPada = $dataCatatan['diperbarui_pada'] ?? null;

// ===================== RIWAYAT 1 BULAN + PAGINATION =====================
$batasSatuBulan = date('Y-m-d H:i:s', strtotime('-1 month'));
$stmtCount = $conn->prepare("SELECT COUNT(*) AS n FROM billing_sesi b WHERE b.status = 'Selesai' AND b.waktu_mulai >= ?");
$stmtCount->bind_param('s', $batasSatuBulan); $stmtCount->execute();
$totalRiwayat = (int)$stmtCount->get_result()->fetch_assoc()['n']; $stmtCount->close();

$perPageRiwayat = 10;
$totalHalamanRiwayat = max(1, (int)ceil($totalRiwayat / $perPageRiwayat));
$riwayatPage = filter_input(INPUT_GET, 'riwayat_page', FILTER_VALIDATE_INT);
if (!$riwayatPage || $riwayatPage < 1) $riwayatPage = 1;
if ($riwayatPage > $totalHalamanRiwayat) $riwayatPage = $totalHalamanRiwayat;
$offsetRiwayat = ($riwayatPage - 1) * $perPageRiwayat;

$stmtRiwayat = $conn->prepare("
    SELECT b.id, COALESCE(p.kode, '—') AS kode, COALESCE(p.nama, 'Perangkat Dihapus') AS nama,
           COALESCE(p.jenis, 'PC') AS jenis, b.waktu_mulai, b.waktu_selesai,
           b.durasi_jam, b.durasi_menit, b.total_biaya
    FROM billing_sesi b
    LEFT JOIN perangkat p ON p.id = b.perangkat_id
    WHERE b.status = 'Selesai' AND b.waktu_mulai >= ?
    ORDER BY b.id DESC LIMIT ? OFFSET ?
");
$stmtRiwayat->bind_param('sii', $batasSatuBulan, $perPageRiwayat, $offsetRiwayat);
$stmtRiwayat->execute();
$riwayat = $stmtRiwayat->get_result();

$activePage = 'billing';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Billing Perangkat | Brave Gaming Space</title>
<script src="https://cdn.tailwindcss.com"></script>
<script>
  tailwind.config = {
    theme: { extend: { colors: { brand: { dark: '#14171d', surface: '#1a1a2e', accent: '#ff8a24' } } } }
  }
</script>
<style>
/* ====== DROPDOWN KATEGORI ====== */
.kt-kategori-head { cursor: pointer; user-select: none; transition: background .2s; }
.kt-kategori-head:hover { background: rgba(255,255,255,0.03); }
.kt-kategori-head .kt-chevron { transition: transform .25s ease; }
.kt-kategori.is-collapsed .kt-kategori-body { display: none; }
.kt-kategori.is-collapsed .kt-chevron { transform: rotate(-90deg); }
.kt-kategori { transition: border-color .2s; }
</style>
</head>
<body class="bg-[#14171d] text-[#f4f4f5] font-sans antialiased min-h-screen">

<?php include 'sidebar.php'; ?>

<header class="md:hidden flex items-center justify-between bg-[#15181e] border-b border-[#303541] p-4 sticky top-0 z-30">
    <div class="text-lg font-black tracking-widest text-white"><span class="text-[#ff8a24]">BRAVE</span> BILLING</div>
    <button id="btn-toggle-sidebar" class="p-2 text-gray-400 hover:text-white bg-[#252932] rounded-lg focus:outline-none">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
    </button>
</header>

<main class="md:ml-64 p-4 md:p-8 transition-all duration-300">


    <div id="toastArea" class="fixed top-4 right-4 z-[9999] flex flex-col gap-2 pointer-events-none"></div>

    <div class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4 mb-8">
        <div>
            <h1 class="text-2xl md:text-3xl font-bold text-white mb-1">Billing Perangkat</h1>
            <p class="text-gray-400 text-sm md:text-base">Timer realtime, tanpa perlu refresh.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="edit_billing.php" class="inline-flex items-center gap-2 bg-[#252932] hover:bg-[#303541] border border-[#303541] text-white font-semibold py-2.5 px-4 rounded-xl transition-all text-sm shadow-lg">Edit Perangkat</a>
            <a href="booking_vip.php" class="inline-flex items-center gap-2 bg-gradient-to-r from-[#f59e0b] to-[#f97316] hover:from-[#fbbf24] hover:to-[#ea580c] text-black font-bold py-2.5 px-4 rounded-xl shadow-lg shadow-brand-accent/20 transition-all text-sm">Booking VIP</a>
        </div>
    </div>

    <?php if ($pesan): ?>
        <div class="mb-6 p-4 rounded-xl bg-green-500/10 border border-green-500/30 text-green-400 text-sm font-medium"><?= htmlspecialchars($pesan) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="mb-6 p-4 rounded-xl bg-red-500/10 border border-red-500/30 text-red-400 text-sm font-medium"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="bg-gradient-to-r from-yellow-500/10 to-[#1a1d25] border border-yellow-500/30 rounded-2xl p-4 md:p-5 mb-6 shadow-lg">
        <h3 class="font-bold text-white text-sm md:text-base mb-1">📌 Panduan Singkat</h3>
        <ul class="text-xs md:text-sm text-gray-300 space-y-1.5 leading-relaxed">
            <li>• Klik <strong>header kategori (PC / PS4 / VIP PS5)</strong> untuk buka/tutup dropdown daftar perangkat.</li>
            <li>• Warna kartu: <strong class="text-green-400">Hijau Tersedia</strong>, <strong class="text-blue-400">Biru Digunakan</strong>, <strong class="text-red-400">Merah Waktu Habis</strong>, <strong class="text-yellow-400">Kuning Perawatan</strong>.</li>
            <li>• <strong>Timer berjalan realtime</strong> — tidak perlu refresh untuk melihat sisa waktu.</li>
        </ul>
    </div>

    <!-- ============ BAR AKSI MULAI BANYAK ============ -->
    <div class="bg-gradient-to-r from-green-500/10 to-[#1a1d25] border-2 border-green-600/40 rounded-2xl p-4 md:p-5 mb-6 shadow-lg sticky top-16 md:top-4 z-20">
        <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-3">
            <div class="flex items-center gap-3">
                <span class="w-9 h-9 rounded-lg bg-green-500/20 text-green-400 flex items-center justify-center text-lg">⚡</span>
                <div>
                    <div class="text-sm md:text-base font-bold text-white">Mulai Billing Terpilih</div>
                    <div class="text-xs text-gray-400"><strong id="jumlahDipilih" class="text-green-400">0</strong> perangkat dipilih</div>
                </div>
            </div>
            <div class="flex gap-2 w-full md:w-auto">
                <button type="button" onclick="pilihSemua(true)" class="flex-1 md:flex-none px-3 py-1.5 rounded-lg bg-[#252932] hover:bg-[#303541] border border-[#303541] text-xs font-semibold text-white">Pilih Semua</button>
                <button type="button" onclick="pilihSemua(false)" class="flex-1 md:flex-none px-3 py-1.5 rounded-lg bg-[#252932] hover:bg-[#303541] border border-[#303541] text-xs font-semibold text-white">Kosongkan</button>
                <button type="button" onclick="mulaiBanyak()" class="flex-1 md:flex-none px-4 py-2 rounded-lg bg-gradient-to-r from-green-600 to-green-500 hover:from-green-500 hover:to-green-400 text-white font-bold text-xs whitespace-nowrap shadow-lg shadow-green-900/40 cursor-pointer">⚡ Mulai Billing Terpilih</button>
            </div>
        </div>
    </div>

    <!-- Tambah Perangkat -->
    <details class="group bg-[#1a1d25] border border-[#303541] rounded-2xl mb-8 overflow-hidden shadow-lg">
        <summary class="flex items-center justify-between p-4 md:p-5 cursor-pointer hover:bg-[#252932]/50 transition-colors font-bold text-white list-none">
            <div class="flex items-center gap-3">
                <span class="w-8 h-8 rounded-lg bg-green-500/20 text-green-400 flex items-center justify-center">+</span>
                Tambah Perangkat Baru
            </div>
            <svg class="w-5 h-5 text-gray-400 group-open:rotate-180 transition-transform duration-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
        </summary>
        <div class="p-4 md:p-5 border-t border-[#303541] bg-[#15181e]">
            <form id="formTambahPerangkat" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4 items-end">
                <input type="hidden" name="aksi" value="tambah_perangkat">
                <div>
                    <label class="block text-xs font-semibold text-gray-400 mb-1.5 uppercase">Kode Perangkat</label>
                    <input type="text" name="kode" required maxlength="20" placeholder="PC-06" class="w-full px-3 py-2.5 bg-[#111318] border border-[#303541] rounded-lg text-white text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-400 mb-1.5 uppercase">Nama Tampilan</label>
                    <input type="text" name="nama" maxlength="100" placeholder="PC Gaming 6" class="w-full px-3 py-2.5 bg-[#111318] border border-[#303541] rounded-lg text-white text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-400 mb-1.5 uppercase">Jenis</label>
                    <select name="jenis" required class="w-full px-3 py-2.5 bg-[#111318] border border-[#303541] rounded-lg text-white text-sm">
                        <option value="">— Pilih —</option>
                        <?php foreach (JENIS_PERANGKAT_VALID as $jenisOpt): ?>
                            <option value="<?= htmlspecialchars($jenisOpt) ?>"><?= htmlspecialchars($jenisOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-400 mb-1.5 uppercase">Tarif Dasar (Rp/jam)</label>
                    <input type="number" name="tarif_per_jam" min="0" step="500" placeholder="8000" value="0" class="w-full px-3 py-2.5 bg-[#111318] border border-[#303541] rounded-lg text-white text-sm">
                </div>
                <button type="submit" class="w-full bg-green-600 hover:bg-green-500 text-white font-bold py-2.5 rounded-lg transition-colors text-sm">Tambah</button>
            </form>
        </div>
    </details>

    <?php foreach ($perJenis as $jenis => $list): if (empty($list)) continue; $r = $ringkasJenis[$jenis]; $uid = 'kat_' . preg_replace('/[^a-z0-9]/i', '_', strtolower($jenis)); ?>
    <section class="kt-kategori mb-6 bg-[#1a1d25] border border-[#303541] rounded-2xl overflow-hidden shadow-lg" data-kategori="<?= htmlspecialchars($jenis) ?>">

        <!-- HEADER (klik untuk buka/tutup) -->
        <div class="kt-kategori-head flex flex-col md:flex-row justify-between items-start md:items-center p-4 md:p-5 gap-3 md:gap-4 border-b border-[#252932]">
            <div class="flex items-center gap-3">
                <span class="kt-title-icon inline-flex items-center justify-center w-9 h-9 rounded-lg text-white text-xs font-bold shadow-md
                    <?php if ($jenis === 'PC'): ?>bg-[#2563eb]
                    <?php elseif ($jenis === 'PS4'): ?>bg-[#16834a]
                    <?php else: ?>bg-[#a855f7]<?php endif; ?>">
                    <?= htmlspecialchars(strtoupper(substr($jenis, 0, 2))) ?>
                </span>
                <h2 class="text-lg md:text-xl font-bold text-white"><?= htmlspecialchars($jenis) ?></h2>
                <svg class="kt-chevron w-5 h-5 text-gray-400 transition-transform duration-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                </svg>
            </div>
            <div class="flex flex-wrap gap-2 items-center">
                <span class="px-3 py-1 rounded-full bg-[#1a1d25] border border-[#303541] text-xs font-semibold text-gray-300">Total: <?= (int)$r['total'] ?></span>
                <span class="px-3 py-1 rounded-full bg-green-500/10 border border-green-500/30 text-xs font-semibold text-green-400">Tersedia: <?= (int)$r['tersedia'] ?></span>
                <span class="px-3 py-1 rounded-full bg-blue-500/10 border border-blue-500/30 text-xs font-semibold text-blue-400">Digunakan: <?= (int)$r['dipakai'] ?></span>
                <?php if ($r['perawatan'] > 0): ?>
                    <span class="px-3 py-1 rounded-full bg-red-500/10 border border-red-500/30 text-xs font-semibold text-red-400">maintenance: <?= (int)$r['perawatan'] ?></span>
                <?php endif; ?>
                <?php if ($r['tersedia'] > 0): ?>
                    <button type="button" onclick="event.stopPropagation(); perawatanJenis('<?= htmlspecialchars(addslashes($jenis)) ?>', <?= (int)$r['tersedia'] ?>)" class="px-3 py-1.5 rounded-lg bg-[#f0a52b] hover:bg-yellow-500 text-black text-xs font-bold whitespace-nowrap">⚙ Perawatan Semua (<?= (int)$r['tersedia'] ?>)</button>
                <?php endif; ?>
                <?php if ($r['perawatan'] > 0): ?>
                    <button type="button" onclick="event.stopPropagation(); selesaiPerawatanJenis('<?= htmlspecialchars(addslashes($jenis)) ?>', <?= (int)$r['perawatan'] ?>)" class="px-3 py-1.5 rounded-lg bg-green-600 hover:bg-green-500 text-white text-xs font-bold whitespace-nowrap">✓ Selesai Semua (<?= (int)$r['perawatan'] ?>)</button>
                <?php endif; ?>
            </div>
        </div>

        <!-- BODY (bisa disembunyikan) -->
        <div class="kt-kategori-body p-4 md:p-5">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                <?php foreach ($list as $p):
                    $kategori = kategoriPerangkat($p['jenis'], $p['nama']);
                    $aktif = !empty($p['sesi_id']);
                    $biaya = 0;
                    if ($aktif) { try { $biaya = hitungBiayaSesi($kategori, $p['waktu_mulai'], null, $p['tarif_sesi']); } catch (Throwable $e) { $biaya = 0; } }

                    $durasiJam = (int)($p['durasi_jam'] ?? 0);
                    $durasiMenit = (int)($p['durasi_menit'] ?? 0);
                    $durasiTotalMenit = $durasiJam * 60 + $durasiMenit;

                    $mulaiTs = $aktif ? strtotime($p['waktu_mulai']) : 0;
                    $selesaiTs = ($aktif && $durasiTotalMenit > 0) ? $mulaiTs + ($durasiTotalMenit * 60) : 0;
                    $sudahHabis = ($aktif && $durasiTotalMenit > 0 && time() >= $selesaiTs);

                    $cardClass = 'bg-[#1a1d25] border-[#303541]';
                    if ($aktif) {
                        $cardClass = $sudahHabis ? 'bg-[#2b1216] border-[#c93636]' : 'bg-[#0e1b2e] border-[#2563eb]';
                    } elseif ($p['status'] === 'Tersedia') $cardClass = 'bg-[#0e1f15] border-[#2c7a45]';
                    elseif ($p['status'] === 'Perawatan') $cardClass = 'bg-[#2b2414] border-[#f0a52b]';

                    $badgeClass = 'bg-orange-500/20 text-orange-400';
                    $badgeText = $aktif ? 'Digunakan' : $p['status'];
                    if ($aktif) {
                        if ($sudahHabis) { $badgeClass = 'bg-red-500/20 text-red-400'; $badgeText = 'Waktu Habis'; }
                        else { $badgeClass = 'bg-blue-500/20 text-blue-400'; $badgeText = 'Digunakan'; }
                    } elseif ($p['status'] === 'Tersedia') { $badgeClass = 'bg-green-500/20 text-green-400'; $badgeText = 'Tersedia'; }
                    elseif ($p['status'] === 'Perawatan') { $badgeClass = 'bg-yellow-500/20 text-yellow-400'; $badgeText = 'Perawatan'; }

                    $bisaDipilih = (!$aktif && $p['status'] === 'Tersedia');
                ?>
                <article class="border-2 <?= $cardClass ?> rounded-2xl p-5 flex flex-col relative" data-pid="<?= (int)$p['id'] ?>" data-status="<?= htmlspecialchars($p['status']) ?>" data-aktif="<?= $aktif ? '1' : '0' ?>" <?php if ($aktif): ?>data-start="<?= htmlspecialchars($p['waktu_mulai']) ?>" data-durasi="<?= $durasiTotalMenit ?>"<?php endif; ?>>

                    <?php if ($bisaDipilih): ?>
                        <label class="absolute top-2 left-2 z-10 flex items-center justify-center w-7 h-7 rounded-lg bg-black/50 border-2 border-green-500/50 cursor-pointer hover:border-green-400 transition-colors">
                            <input type="checkbox" class="cb-massal w-4 h-4 accent-green-500 cursor-pointer" data-pid="<?= (int)$p['id'] ?>" onchange="updateJumlah()">
                        </label>
                    <?php endif; ?>

                    <button type="button" onclick="hapusPerangkat(<?= (int)$p['id'] ?>)" class="absolute top-2 right-2 z-10 w-7 h-7 rounded-lg flex items-center justify-center bg-black/40 hover:bg-red-500 text-red-400 hover:text-white border border-red-500/30 hover:border-red-500 transition-colors disabled:opacity-40 disabled:cursor-not-allowed" <?= ($aktif || $p['status'] === 'Digunakan') ? 'disabled' : '' ?>>
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M1 7h22M9 7V4a1 1 0 011-1h4a1 1 0 011 1v3"></path></svg>
                    </button>

                    <div class="flex justify-between items-start mb-2 pr-10 <?= $bisaDipilih ? 'pl-9' : '' ?>">
                        <h3 class="text-base font-bold text-white truncate pr-2"><?= htmlspecialchars($p['nama'] ?: $p['kode']) ?></h3>
                        <span class="text-[10px] px-2 py-1 rounded bg-black/40 text-gray-300 font-mono border border-white/10"><?= htmlspecialchars($p['kode']) ?></span>
                    </div>
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold self-start mb-4 <?= $badgeClass ?>">
                        <span class="w-1.5 h-1.5 rounded-full bg-current"></span><?= htmlspecialchars($badgeText) ?>
                    </span>

                    <?php if ($aktif): ?>
                        <div class="bg-black/20 rounded-xl p-3 mb-4 mt-auto border border-white/5">
                            <div class="flex justify-between text-xs text-gray-400 mb-1">
                                <span>Mulai: <strong class="text-white"><?= date('H:i', $mulaiTs) ?></strong></span>
                                <?php if ($durasiTotalMenit > 0): ?>
                                    <span>Durasi: <strong class="text-white"><?= $durasiJam ?>j <?= $durasiMenit ?>m</strong></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($durasiTotalMenit > 0): ?>
                                <div class="text-center mt-2 pb-2 border-b border-white/5">
                                    <div class="text-[10px] text-gray-400 uppercase tracking-widest mb-0.5" data-label-timer>Waktu</div>
                                    <div class="font-mono text-xl font-bold text-white" data-timer><?= max(0, $selesaiTs - time()) > 0 ? floor(max(0, $selesaiTs - time()) / 3600) . 'j ' . floor((max(0, $selesaiTs - time()) % 3600) / 60) . 'm' : '0j 0m' ?></div>
                                </div>
                            <?php endif; ?>
                            <div class="text-center mt-2">
                                <span class="text-[10px] text-gray-400 uppercase tracking-widest">Estimasi Biaya</span>
                                <div class="text-lg font-bold text-[#ff8a24]"><?= rupiah($biaya) ?></div>
                            </div>
                        </div>

                        <?php $sisaKuotaMenit = DURASI_MAX_MENIT - $durasiTotalMenit; ?>
                        <?php if ($sisaKuotaMenit > 0): ?>
                            <div class="mb-2">
                                <div class="flex items-center gap-1 bg-[#0e1f15] p-1.5 rounded-lg border border-[#2c7a45]/50 flex-wrap">
                                    <span class="text-[10px] font-bold text-green-400 pl-1 uppercase whitespace-nowrap">+ Waktu:</span>
                                    <input type="number" id="tj-<?= (int)$p['id'] ?>" min="0" max="<?= floor($sisaKuotaMenit / 60) ?>" value="" placeholder="0" class="w-12 bg-[#111318] text-center text-white border border-green-600/50 rounded py-1 text-sm font-bold">
                                    <span class="text-[10px] text-gray-400">j</span>
                                    <input type="number" id="tm-<?= (int)$p['id'] ?>" min="0" max="59" value="" placeholder="0" class="w-12 bg-[#111318] text-center text-white border border-green-600/50 rounded py-1 text-sm font-bold">
                                    <span class="text-[10px] text-gray-400">m</span>
                                    <button type="button" onclick="tambahWaktu(<?= (int)$p['id'] ?>)" class="ml-auto bg-[#16834a] hover:bg-green-500 text-white font-bold px-2.5 py-1 rounded-md text-[11px] whitespace-nowrap">+ Tambah</button>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="mb-2 text-center text-[11px] text-yellow-500 font-semibold py-1.5 bg-yellow-500/10 border border-yellow-500/30 rounded-lg">⚠ Maksimal 24 jam</div>
                        <?php endif; ?>

                        <button type="button" onclick="hentikanBilling(<?= (int)$p['id'] ?>)" class="mt-auto w-full bg-[#c93636] hover:bg-red-500 text-white font-bold py-2.5 rounded-xl transition-colors text-sm">Hentikan Billing</button>

                    <?php elseif ($p['status'] === 'Tersedia'): ?>
                        <div class="bg-black/20 rounded-xl p-3 mb-4 mt-auto text-center flex flex-col items-center justify-center min-h-[80px] border border-white/5">
                            <svg class="w-7 h-7 text-green-400 mb-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                            <span class="text-sm font-bold text-green-400">Siap Digunakan</span>
                        </div>

                        <div class="bg-black/30 p-2 rounded-lg border border-white/10 mb-2">
                            <div class="text-[10px] text-gray-400 uppercase tracking-widest mb-1.5 font-bold text-center">⏱ Durasi Bermain</div>
                            <div class="grid grid-cols-2 gap-2 mb-2">
                                <div>
                                    <input type="number" min="0" max="24" value="" placeholder="0" oninput="updPreview(<?= (int)$p['id'] ?>)" data-jam="<?= (int)$p['id'] ?>" class="inp-jam w-full bg-[#111318] text-center text-white border-2 border-green-600/50 rounded py-2 text-base font-bold focus:outline-none focus:border-green-400">
                                    <div class="text-[9px] text-green-400 text-center mt-0.5 font-bold">⏱ JAM</div>
                                </div>
                                <div>
                                    <input type="number" min="0" max="59" value="" placeholder="0" oninput="updPreview(<?= (int)$p['id'] ?>)" data-menit="<?= (int)$p['id'] ?>" class="inp-menit w-full bg-[#111318] text-center text-white border-2 border-green-600/50 rounded py-2 text-base font-bold focus:outline-none focus:border-green-400">
                                    <div class="text-[9px] text-green-400 text-center mt-0.5 font-bold">⏱ MENIT</div>
                                </div>
                            </div>
                            <div class="text-[11px] text-green-400 font-bold text-center" id="prev-<?= (int)$p['id'] ?>"></div>
                        </div>

                        <button type="button" onclick="mulaiSingle(<?= (int)$p['id'] ?>)" class="w-full bg-green-600 hover:bg-green-500 text-white font-bold py-2.5 rounded-xl transition-colors text-sm mb-2">Mulai Billing</button>
                        <button type="button" onclick="setPerawatan(<?= (int)$p['id'] ?>)" class="w-full bg-[#f0a52b] hover:bg-yellow-500 text-black font-bold py-2 rounded-xl transition-colors text-xs">Set Perawatan</button>

                    <?php elseif ($p['status'] === 'Perawatan'): ?>
                        <div class="bg-black/20 rounded-xl p-3 mb-4 mt-auto text-center flex flex-col items-center justify-center min-h-[80px] border border-white/5">
                            <span class="text-sm font-bold text-yellow-500">Sedang Diperbaiki</span>
                        </div>
                        <button type="button" onclick="selesaiPerawatan(<?= (int)$p['id'] ?>)" class="mt-auto w-full bg-green-600 hover:bg-green-500 text-white font-bold py-2.5 rounded-xl transition-colors text-sm">Selesai Perawatan</button>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endforeach; ?>

    <!-- ===================== RIWAYAT ===================== -->
    <div class="mt-8" id="riwayat-section">
        <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-3 mb-4">
            <div>
                <h2 class="text-xl font-bold text-white">Riwayat Billing Terakhir</h2>
                <p class="text-xs text-gray-400 mt-0.5">1 bulan terakhir · Total <strong class="text-white"><?= $totalRiwayat ?></strong> transaksi</p>
            </div>
            <a href="export_billing_excel.php?download=1" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-gradient-to-r from-emerald-600 to-emerald-500 hover:from-emerald-500 hover:to-emerald-400 text-white font-bold text-xs whitespace-nowrap shadow-lg shadow-emerald-900/40 transition-colors">📥 Download Excel</a>
        </div>
        <div class="overflow-x-auto rounded-xl border border-[#303541] bg-[#1a1d25] shadow-lg">
            <table class="w-full text-left border-collapse min-w-[900px]">
                <thead class="bg-[#252932] text-gray-400 text-xs uppercase tracking-wider font-bold">
                    <tr>
                        <th class="p-4">Kode</th><th class="p-4">Perangkat</th><th class="p-4">Kategori</th>
                        <th class="p-4">Mulai</th><th class="p-4">Selesai</th><th class="p-4">Durasi</th><th class="p-4 text-right">Total Biaya</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#303541]">
                    <?php if ($riwayat && $riwayat->num_rows > 0): ?>
                        <?php while ($r = $riwayat->fetch_assoc()):
                            $rj = (int)($r['durasi_jam'] ?? 0); $rm = (int)($r['durasi_menit'] ?? 0);
                            $labelDurasi = trim(($rj > 0 ? "{$rj} jam " : '') . ($rm > 0 ? "{$rm} menit" : '')) ?: '—';
                        ?>
                        <tr class="hover:bg-[#252932]/50 transition-colors">
                            <td class="p-4 text-sm font-mono text-gray-300"><?= htmlspecialchars($r['kode']) ?></td>
                            <td class="p-4 text-sm font-bold text-white"><?= htmlspecialchars($r['nama']) ?></td>
                            <td class="p-4 text-sm text-gray-400"><?= htmlspecialchars(labelKategori(kategoriPerangkat($r['jenis'], $r['nama']))) ?></td>
                            <td class="p-4 text-sm text-gray-300"><?= htmlspecialchars($r['waktu_mulai']) ?></td>
                            <td class="p-4 text-sm text-gray-300"><?= htmlspecialchars($r['waktu_selesai']) ?></td>
                            <td class="p-4 text-sm text-gray-400"><?= htmlspecialchars($labelDurasi) ?></td>
                            <td class="p-4 text-sm font-bold text-[#ff8a24] text-right"><?= rupiah($r['total_biaya']) ?></td>
                        </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="7" class="p-8 text-center text-gray-500 italic text-sm">Belum ada riwayat.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</main>

<script>
/* ====== TOAST ====== */
function showToast(msg, ok) {
    var area = document.getElementById('toastArea'); if (!area) return;
    var div = document.createElement('div');
    div.className = 'px-4 py-3 rounded-xl shadow-xl border text-sm font-medium pointer-events-auto ' +
        (ok ? 'bg-green-500/20 border-green-500/50 text-green-300' : 'bg-red-500/20 border-red-500/50 text-red-300');
    div.textContent = msg; area.appendChild(div);
    setTimeout(function(){ div.style.transition='opacity .3s,transform .3s'; div.style.opacity='0'; div.style.transform='translateX(20px)'; setTimeout(function(){ div.remove(); }, 300); }, 3000);
}

/* ====== AJAX ====== */
function buildFormData(obj, formData, prefix) {
    formData = formData || new FormData(); prefix = prefix || '';
    if (obj === null || obj === undefined) { formData.append(prefix, ''); return formData; }
    if (Array.isArray(obj)) { obj.forEach(function(v, i){ buildFormData(v, formData, prefix + '[' + i + ']'); }); return formData; }
    if (typeof obj === 'object') { Object.keys(obj).forEach(function(k){ buildFormData(obj[k], formData, prefix ? prefix + '[' + k + ']' : k); }); return formData; }
    formData.append(prefix, obj); return formData;
}
function ajaxPost(data) {
    var fd = buildFormData(data); fd.append('ajax', '1');
    return fetch(window.location.href, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(function(r){ return r.text().then(function(txt){ try { return JSON.parse(txt); } catch(e){ throw new Error('Response bukan JSON: ' + txt.slice(0,200)); } }); });
}

/* ====== PILIH & PREVIEW ====== */
function pilihSemua(checked){ document.querySelectorAll('.cb-massal').forEach(function(cb){ cb.checked = checked; }); updateJumlah(); }
function updateJumlah(){ var n = document.querySelectorAll('.cb-massal:checked').length; var el = document.getElementById('jumlahDipilih'); if (el) el.textContent = n; }
function updPreview(pid){
    var jEl = document.querySelector('input.inp-jam[data-jam="'+pid+'"]'); var mEl = document.querySelector('input.inp-menit[data-menit="'+pid+'"]');
    if (!jEl || !mEl) return;
    var j = parseInt(jEl.value, 10) || 0; var m = parseInt(mEl.value, 10) || 0; var total = j * 60 + m;
    var el = document.getElementById('prev-'+pid); if (!el) return;
    if (total > 0) { var end = new Date(Date.now() + total * 60 * 1000); var label = (j>0?j+'j ':'') + (m>0?m+'m':''); el.textContent = '→ ' + label.trim() + ' · selesai ' + String(end.getHours()).padStart(2,'0') + ':' + String(end.getMinutes()).padStart(2,'0'); }
    else el.textContent = '';
}

/* ====== MULAI SINGLE ====== */
function mulaiSingle(pid) {
    var jEl = document.querySelector('input.inp-jam[data-jam="'+pid+'"]'); var mEl = document.querySelector('input.inp-menit[data-menit="'+pid+'"]');
    if (!jEl || !mEl) { alert('Input jam/menit tidak ditemukan.'); return; }
    var j = parseInt(jEl.value, 10) || 0; var m = parseInt(mEl.value, 10) || 0;
    if ((j*60 + m) < 1) { alert('Durasi minimal 1 menit.'); return; }
    var label = (j>0?j+' jam ':'') + (m>0?m+' menit':'');
    if (!confirm('Mulai billing ' + label.trim() + '?')) return;
    ajaxPost({ aksi: 'mulai', perangkat_id: pid, durasi_jam: j, durasi_menit: m }).then(function(res){
        if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); }
        else showToast(res.msg || 'Gagal', false);
    }).catch(function(err){ showToast('Error: ' + err.message, false); });
}

/* ====== MULAI BANYAK ====== */
function mulaiBanyak() {
    var checked = document.querySelectorAll('.cb-massal:checked');
    if (checked.length === 0) { alert('Centang minimal satu perangkat.'); return; }
    var items = {}; var kosongList = []; var detailText = []; var pids = [];
    checked.forEach(function(cb){
        var pid = cb.getAttribute('data-pid'); if (!pid) return;
        var jEl = document.querySelector('input.inp-jam[data-jam="'+pid+'"]'); var mEl = document.querySelector('input.inp-menit[data-menit="'+pid+'"]');
        if (!jEl || !mEl) { var card = cb.closest('article'); if (card) { jEl = card.querySelector('input.inp-jam'); mEl = card.querySelector('input.inp-menit'); } }
        if (!jEl || !mEl) return;
        var j = parseInt(jEl.value, 10) || 0; var m = parseInt(mEl.value, 10) || 0;
        if ((j*60 + m) < 1) { kosongList.push(pid); return; }
        items[pid] = { jam: j, menit: m }; pids.push(pid);
        var card = cb.closest('article'); var namaEl = card ? card.querySelector('h3') : null;
        var nama = namaEl ? namaEl.textContent.trim() : ('ID '+pid);
        var lbl = (j>0?j+'j ':'') + (m>0?m+'m':'');
        detailText.push('• ' + nama + ' → ' + lbl.trim());
    });
    if (kosongList.length > 0) { alert('Ada ' + kosongList.length + ' perangkat belum diisi durasinya.'); return; }
    if (pids.length === 0) { alert('Tidak ada perangkat valid.'); return; }
    if (!confirm('Mulai billing untuk ' + pids.length + ' perangkat?\n\n' + detailText.join('\n'))) return;

    var fd = new FormData(); fd.append('ajax', '1'); fd.append('aksi', 'mulai_banyak');
    pids.forEach(function(pid){ fd.append('items[' + pid + '][jam]', items[pid].jam); fd.append('items[' + pid + '][menit]', items[pid].menit); });
    fetch(window.location.href, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(function(r){ return r.text().then(function(txt){ try { return JSON.parse(txt); } catch(e){ throw new Error('Response bukan JSON: ' + txt.slice(0,200)); } }); })
    .then(function(res){
        if (res.ok) { showToast(res.msg || (pids.length + ' perangkat mulai billing.'), true); if (res.error) showToast(res.error, false); setTimeout(function(){ location.reload(); }, 800); }
        else { showToast(res.msg || 'Gagal', false); if (res.error) showToast(res.error, false); }
    }).catch(function(err){ showToast('Error: ' + err.message, false); });
}

/* ====== HENTIKAN / TAMBAH WAKTU / PERAWATAN / HAPUS ====== */
function hentikanBilling(pid){ if (!confirm('Akhiri billing?')) return; ajaxPost({ aksi: 'berhenti', perangkat_id: pid }).then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); }).catch(function(err){ showToast('Error: ' + err.message, false); }); }
function tambahWaktu(pid){
    var j = parseInt((document.getElementById('tj-'+pid)||{}).value, 10) || 0; var m = parseInt((document.getElementById('tm-'+pid)||{}).value, 10) || 0;
    if ((j*60 + m) < 1) { alert('Tambahan minimal 1 menit.'); return; }
    if (!confirm('Tambah waktu ' + ((j>0?j+' jam ':'') + (m>0?m+' menit':'')).trim() + '?')) return;
    ajaxPost({ aksi: 'tambah_waktu', perangkat_id: pid, tambahan_jam: j, tambahan_menit: m }).then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); }).catch(function(err){ showToast('Error: ' + err.message, false); });
}
function setPerawatan(pid){ if (!confirm('Set perangkat ke perawatan?')) return; ajaxPost({ aksi: 'perawatan', perangkat_id: pid }).then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); }).catch(function(err){ showToast('Error: ' + err.message, false); }); }
function selesaiPerawatan(pid){ if (!confirm('Tandai selesai perawatan?')) return; ajaxPost({ aksi: 'selesai_perawatan', perangkat_id: pid }).then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); }).catch(function(err){ showToast('Error: ' + err.message, false); }); }
function perawatanJenis(jenis, jumlah){ if (!confirm('Perawatan semua ' + jenis + ' (' + jumlah + ' unit)?')) return; ajaxPost({ aksi: 'perawatan_jenis', jenis: jenis }).then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); }).catch(function(err){ showToast('Error: ' + err.message, false); }); }
function selesaiPerawatanJenis(jenis, jumlah){ if (!confirm('Selesaikan perawatan semua ' + jenis + ' (' + jumlah + ' unit)?')) return; ajaxPost({ aksi: 'selesai_perawatan_jenis', jenis: jenis }).then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); }).catch(function(err){ showToast('Error: ' + err.message, false); }); }
function hapusPerangkat(pid){ if (!confirm('Yakin ingin menghapus perangkat ini?\n\nSemua riwayat billing perangkat ini akan IKUT TERHAPUS.')) return; ajaxPost({ aksi: 'hapus_perangkat', perangkat_id: pid }).then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); }).catch(function(err){ showToast('Error: ' + err.message, false); }); }

document.getElementById('formTambahPerangkat').addEventListener('submit', function(e){
    e.preventDefault(); if (!confirm('Tambahkan perangkat baru?')) return;
    var fd = new FormData(this); fd.append('ajax', '1');
    fetch(window.location.href, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(function(r){ return r.text().then(function(t){ try { return JSON.parse(t); } catch(e){ throw new Error('Response bukan JSON: ' + t.slice(0,200)); } }); })
    .then(function(res){ if (res.ok) { showToast(res.msg, true); setTimeout(function(){ location.reload(); }, 400); } else showToast(res.msg || 'Gagal', false); })
    .catch(function(err){ showToast('Error: ' + err.message, false); });
});

/* ====== ⏱️ TIMER REALTIME ====== */
(function() {
    function updateAllTimers() {
        var now = Date.now();
        document.querySelectorAll('article[data-start]').forEach(function(card) {
            var startStr = card.getAttribute('data-start');
            var durasiMenit = parseInt(card.getAttribute('data-durasi') || '0', 10);
            if (!startStr || durasiMenit <= 0) return;
            var start = new Date(startStr.replace(' ', 'T') + '+07:00').getTime();
            if (isNaN(start)) return;
            var elapsed = Math.max(0, Math.floor((now - start) / 1000));
            var totalSec = durasiMenit * 60;
            var remaining = totalSec - elapsed;
            var timerEl = card.querySelector('[data-timer]');
            var labelEl = card.querySelector('[data-label-timer]');
            if (!timerEl) return;

            if (remaining <= 0) {
                card.classList.add('is-habis');
                card.style.background = '#2b1216';
                card.style.borderColor = '#c93636';
                timerEl.textContent = '0j 0m';
                timerEl.className = 'font-mono text-xl font-bold text-red-500 animate-pulse';
                if (labelEl) { labelEl.textContent = '⚠ Waktu Habis'; labelEl.className = 'text-[10px] text-red-400 uppercase tracking-widest mb-0.5'; }
                var badge = card.querySelector('span.inline-flex.items-center.gap-1\\.5');
                if (badge) { badge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold self-start mb-4 bg-red-500/20 text-red-400'; badge.innerHTML = '<span class="w-1.5 h-1.5 rounded-full bg-current"></span>Waktu Habis'; }
            } else {
                card.classList.remove('is-habis');
                var h = Math.floor(remaining / 3600);
                var m = Math.floor((remaining % 3600) / 60);
                timerEl.textContent = h + 'j ' + m + 'm';
                timerEl.className = 'font-mono text-xl font-bold text-white';
                if (labelEl) { labelEl.textContent = 'Sisa Waktu'; labelEl.className = 'text-[10px] text-blue-300 uppercase tracking-widest mb-0.5'; }
            }
        });
    }
    updateAllTimers();
    setInterval(updateAllTimers, 1000);
})();

/* ====== 🔽 DROPDOWN KATEGORI + LOCALSTORAGE ====== */
(function() {
    document.querySelectorAll('.kt-kategori').forEach(function(section) {
        var head = section.querySelector('.kt-kategori-head');
        var jenis = section.getAttribute('data-kategori') || 'kategori';
        var key = 'billing_kat_collapsed_' + jenis.replace(/\s+/g, '_').toLowerCase();
        if (!head) return;

        // Restore status dari localStorage
        if (localStorage.getItem(key) === 'true') {
            section.classList.add('is-collapsed');
        }

        // Toggle saat klik
        head.addEventListener('click', function(e) {
            // Jangan toggle jika klik tombol aksi di dalam header
            if (e.target.closest('button')) return;
            section.classList.toggle('is-collapsed');
            localStorage.setItem(key, section.classList.contains('is-collapsed'));
        });
    });
})();

document.addEventListener('DOMContentLoaded', updateJumlah);
</script>

</body>
</html>