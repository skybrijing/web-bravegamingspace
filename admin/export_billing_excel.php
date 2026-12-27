<?php
session_start();
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../app/config/koneksi.php';
require_once __DIR__ . '/harga.php';


date_default_timezone_set('Asia/Jakarta');
$conn->query("SET time_zone = '+07:00'");

$download = isset($_GET['download']) ? (string)$_GET['download'] : '';
if ($download !== '1') {
    http_response_code(403);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<h3>Akses ditolak</h3><p>Gunakan tombol Download Excel di halaman billing.</p>';
    exit;
}

$batasSatuBulan = date('Y-m-d H:i:s', strtotime('-1 month'));

$stmt = $conn->prepare("
    SELECT b.id,
        COALESCE(p.kode, '—') AS kode,
        COALESCE(p.nama, 'Perangkat Dihapus') AS nama,
        COALESCE(p.jenis, 'PC') AS jenis,
        b.waktu_mulai, b.waktu_selesai,
        b.durasi_jam, b.durasi_menit, b.tarif_per_jam, b.total_biaya
    FROM billing_sesi b
    LEFT JOIN perangkat p ON p.id = b.perangkat_id
    WHERE b.status = 'Selesai' AND b.waktu_mulai >= ?
    ORDER BY b.id DESC
");
$stmt->bind_param('s', $batasSatuBulan);
$stmt->execute();
$res = $stmt->get_result();

$namaFile = 'riwayat_billing_1bulan_' . date('Ymd_His') . '.xls';

header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $namaFile . '"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html><head><meta charset="UTF-8">
<style>
table { border-collapse: collapse; font-family: Arial; font-size: 12px; }
th,td { border: 1px solid #999; padding: 6px 10px; }
th { background: #ff8a24; color: #fff; text-align: center; }
td.num { text-align: right; }
td.center { text-align: center; }
</style></head><body>
<div style="font-size:16px;font-weight:bold;margin-bottom:6px;">Riwayat Billing — Brave Gaming Space</div>
<div style="font-size:11px;color:#555;margin-bottom:10px;">1 bulan terakhir · Dicetak: <?= date('d-m-Y H:i:s') ?></div>
<table>
<thead><tr>
    <th>No</th><th>Kode</th><th>Perangkat</th><th>Kategori</th>
    <th>Mulai</th><th>Selesai</th><th>Durasi</th><th>Tarif/Jam</th><th>Total Biaya</th>
</tr></thead>
<tbody>
<?php $no = 1; $total = 0; while ($row = $res->fetch_assoc()):
    $rj = (int)($row['durasi_jam'] ?? 0); $rm = (int)($row['durasi_menit'] ?? 0);
    $labelDurasi = ($rj>0?"{$rj} jam ":'').($rm>0?"{$rm} menit":'');
    $labelDurasi = trim($labelDurasi) ?: '—';
    $total += (float)$row['total_biaya'];
    $kat = function_exists('kategoriPerangkat') ? kategoriPerangkat($row['jenis'], $row['nama']) : $row['jenis'];
    $labelKat = function_exists('labelKategori') ? labelKategori($kat) : $kat;
?>
<tr>
    <td class="center"><?= $no++ ?></td>
    <td><?= e($row['kode']) ?></td>
    <td><?= e($row['nama']) ?></td>
    <td><?= e($labelKat) ?></td>
    <td class="center"><?= e($row['waktu_mulai']) ?></td>
    <td class="center"><?= e($row['waktu_selesai']) ?></td>
    <td class="center"><?= e($labelDurasi) ?></td>
    <td class="num"><?= number_format((float)$row['tarif_per_jam'], 0, ',', '.') ?></td>
    <td class="num"><?= number_format((float)$row['total_biaya'], 0, ',', '.') ?></td>
</tr>
<?php endwhile; ?>
<?php if ($no === 1): ?>
<tr><td colspan="9" class="center">Belum ada data.</td></tr>
<?php else: ?>
<tr style="background:#f0f0f0;font-weight:bold;">
    <td colspan="8" class="num">TOTAL</td>
    <td class="num"><?= number_format($total, 0, ',', '.') ?></td>
</tr>
<?php endif; ?>
</tbody></table>
</body></html>
<?php $stmt->close(); exit;