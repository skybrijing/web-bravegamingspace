<?php
session_start();
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../app/config/koneksi.php';

date_default_timezone_set('Asia/Jakarta');
$conn->query("SET time_zone = '+07:00'");

function redirectWith($type, $msg) {
    $_SESSION['flash_' . $type] = $msg;
    header('Location: pengaturan_akun.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectWith('error', 'Permintaan tidak valid.');
}

$adminId = filter_input(INPUT_POST, 'admin_id', FILTER_VALIDATE_INT);
if (!$adminId) {
    redirectWith('error', 'ID admin tidak valid.');
}

// Ambil data admin
$stmt = $conn->prepare("SELECT id, username, password_hash FROM admin WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $adminId);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$admin) {
    redirectWith('error', 'Admin tidak ditemukan.');
}

// ===================== AMBIL INPUT =====================
$usernameBaru = trim($_POST['username_baru'] ?? '');
$passLama     = $_POST['password_lama'] ?? '';
$passBaru     = $_POST['password_baru'] ?? '';
$passKonfir   = $_POST['password_konfirmasi'] ?? '';

// ===================== VALIDASI DASAR =====================
if ($passLama === '') {
    redirectWith('error', 'Password lama wajib diisi untuk verifikasi.');
}

// Verifikasi password lama
if (!password_verify($passLama, $admin['password_hash'])) {
    redirectWith('error', 'Password lama salah.');
}

// Tentukan apakah user mengubah username atau password
$ubahUsername = ($usernameBaru !== '' && $usernameBaru !== $admin['username']);
$ubahPassword = ($passBaru !== '' || $passKonfir !== '');

if (!$ubahUsername && !$ubahPassword) {
    redirectWith('error', 'Tidak ada perubahan. Isi username baru atau password baru.');
}

// ===================== VALIDASI USERNAME =====================
if ($ubahUsername) {
    if (strlen($usernameBaru) < 3) redirectWith('error', 'Username minimal 3 karakter.');
    if (strlen($usernameBaru) > 50) redirectWith('error', 'Username maksimal 50 karakter.');
    if (!preg_match('/^[a-zA-Z0-9_.]+$/', $usernameBaru)) {
        redirectWith('error', 'Username hanya boleh huruf, angka, underscore (_), dan titik (.).');
    }

    // Cek duplikat username
    $stmt = $conn->prepare("SELECT id FROM admin WHERE username = ? AND id != ? LIMIT 1");
    $stmt->bind_param('si', $usernameBaru, $adminId);
    $stmt->execute();
    if ($stmt->get_result()->fetch_assoc()) {
        $stmt->close();
        redirectWith('error', 'Username "' . $usernameBaru . '" sudah digunakan.');
    }
    $stmt->close();
}

// ===================== VALIDASI PASSWORD =====================
if ($ubahPassword) {
    if ($passBaru === '' || $passKonfir === '') {
        redirectWith('error', 'Password baru dan konfirmasi wajib diisi.');
    }
    if (strlen($passBaru) < 6) {
        redirectWith('error', 'Password baru minimal 6 karakter.');
    }
    if ($passBaru !== $passKonfir) {
        redirectWith('error', 'Konfirmasi password baru tidak cocok.');
    }
    if ($passBaru === $passLama) {
        redirectWith('error', 'Password baru tidak boleh sama dengan password lama.');
    }
}

// ===================== PROSES UPDATE =====================
$conn->begin_transaction();
try {
    $pesanList = [];

    if ($ubahUsername) {
        $stmt = $conn->prepare("UPDATE admin SET username = ? WHERE id = ?");
        $stmt->bind_param('si', $usernameBaru, $adminId);
        $stmt->execute();
        $stmt->close();
        $_SESSION['admin_username'] = $usernameBaru;
        $pesanList[] = 'username berhasil diubah menjadi "' . $usernameBaru . '"';
    }

    if ($ubahPassword) {
        $hashBaru = password_hash($passBaru, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE admin SET password_hash = ? WHERE id = ?");
        $stmt->bind_param('si', $hashBaru, $adminId);
        $stmt->execute();
        $stmt->close();
        $pesanList[] = 'password berhasil diubah';
    }

    $conn->commit();

    $msg = 'Berhasil: ' . implode(' & ', $pesanList) . '.';
    if ($ubahPassword) {
        $msg .= ' Silakan logout lalu login kembali dengan password baru.';
    }
    redirectWith('pesan', $msg);

} catch (Throwable $e) {
    $conn->rollback();
    redirectWith('error', 'Gagal menyimpan perubahan: ' . $e->getMessage());
}