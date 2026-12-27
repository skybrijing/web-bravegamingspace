<?php
session_start();
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../app/config/koneksi.php';

date_default_timezone_set('Asia/Jakarta');
$conn->query("SET time_zone = '+07:00'");

function h($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }

// Ambil data admin yang sedang login
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? null;
$admin = null;

if ($adminId) {
    $stmt = $conn->prepare("SELECT id, username, created_at FROM admin WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if (!$admin) {
    $q = $conn->query("SELECT id, username, created_at FROM admin ORDER BY id ASC LIMIT 1");
    $admin = $q ? $q->fetch_assoc() : null;
}

$pesan = $_SESSION['flash_pesan'] ?? '';
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_pesan'], $_SESSION['flash_error']);

$activePage = 'pengaturan_akun';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pengaturan Akun | Brave Gaming Space</title>
<script src="https://cdn.tailwindcss.com"></script>
<script>
  tailwind.config = {
    theme: { extend: { colors: { brand: { dark: '#14171d', surface: '#1a1a2e', accent: '#ff8a24' } } } }
  }
</script>
</head>
<body class="bg-[#14171d] text-[#f4f4f5] font-sans antialiased min-h-screen">

<?php include 'sidebar.php'; ?>

<header class="md:hidden flex items-center justify-between bg-[#15181e] border-b border-[#303541] p-4 sticky top-0 z-30">
    <div class="text-lg font-black tracking-widest text-white"><span class="text-[#ff8a24]">BRAVE</span> ADMIN</div>
    <button id="btn-toggle-sidebar" class="p-2 text-gray-400 hover:text-white bg-[#252932] rounded-lg focus:outline-none">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
    </button>
</header>

<main class="md:ml-64 p-4 md:p-8 transition-all duration-300 min-h-screen">

    <!-- CENTERED CONTAINER -->
    <div class="max-w-xl mx-auto flex flex-col items-center">

        <!-- HEADER PAGE -->
        <div class="text-center mb-6 md:mb-8 w-full">
            <h1 class="text-2xl md:text-3xl font-bold mb-2">Pengaturan Akun</h1>
            <p class="text-gray-400 text-sm md:text-base">Ubah username dan/atau password administrator.</p>
        </div>

        <!-- FLASH -->
        <?php if ($pesan): ?>
            <div class="w-full mb-6 p-4 rounded-xl bg-green-500/10 border border-green-500/30 text-green-400 text-sm font-medium text-center">
                <?= h($pesan) ?>
            </div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="w-full mb-6 p-4 rounded-xl bg-red-500/10 border border-red-500/30 text-red-400 text-sm font-medium text-center">
                <?= h($error) ?>
            </div>
        <?php endif; ?>

        <?php if (!$admin): ?>
            <div class="w-full p-6 rounded-xl bg-red-500/10 border border-red-500/30 text-red-400 text-sm text-center">
                Data admin tidak ditemukan. Pastikan tabel <code class="bg-black/40 px-1 rounded">admin</code> berisi minimal 1 baris.
            </div>
        <?php else: ?>

        <!-- FORM (CENTER) -->
        <form method="post" action="proses_akun.php" autocomplete="off"
              class="w-full bg-[#1a1d25] border border-[#303541] rounded-2xl p-5 md:p-7 shadow-lg">

            <input type="hidden" name="admin_id" value="<?= (int)$admin['id'] ?>">

            <!-- ICON + TITLE -->
            <div class="flex flex-col items-center mb-6">
                <div class="w-14 h-14 rounded-2xl bg-[#ff8a24]/15 text-[#ff8a24] flex items-center justify-center mb-3">
                    <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
                    </svg>
                </div>
                <h2 class="text-base font-bold text-white text-center">Informasi Akun Admin</h2>
            </div>

            <!-- USERNAME SECTION -->
            <div class="mb-5">
                <label class="block text-xs font-semibold text-gray-400 uppercase tracking-wider mb-1.5">
                    Username Saat Ini
                </label>
                <input type="text" value="<?= h($admin['username']) ?>" disabled
                    class="w-full bg-[#0f1218] border border-[#303541] rounded-lg px-3 py-2.5 text-sm text-gray-500 cursor-not-allowed text-center">
            </div>

            <div class="mb-5">
                <label class="block text-xs font-semibold text-gray-400 uppercase tracking-wider mb-1.5">
                    Username Baru
                    <span class="text-gray-500 normal-case font-normal">(kosongkan jika tidak diubah)</span>
                </label>
                <input type="text" name="username_baru" minlength="3" maxlength="50"
                    placeholder="Masukkan username baru"
                    class="w-full bg-[#0f1218] border border-[#303541] rounded-lg px-3 py-2.5 text-sm text-white text-center focus:outline-none focus:border-[#ff8a24]">
                <p class="text-[11px] text-gray-500 mt-1 text-center">
                    Huruf, angka, underscore (_), titik (.). Minimal 3 karakter.
                </p>
            </div>

            <div class="border-t border-[#303541] my-6"></div>

            <!-- PASSWORD SECTION -->
            <div class="flex flex-col items-center mb-4">
                <div class="w-12 h-12 rounded-2xl bg-[#ff8a24]/15 text-[#ff8a24] flex items-center justify-center mb-3">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path>
                    </svg>
                </div>
                <h2 class="text-base font-bold text-white text-center">Ubah Password</h2>
            </div>

            <div class="mb-5">
                <label class="block text-xs font-semibold text-gray-400 uppercase tracking-wider mb-1.5">
                    Password Lama <span class="text-red-400">*</span>
                </label>
                <input type="password" name="password_lama" required
                    placeholder="Masukkan password saat ini"
                    class="w-full bg-[#0f1218] border border-[#303541] rounded-lg px-3 py-2.5 text-sm text-white text-center focus:outline-none focus:border-[#ff8a24]">
                <p class="text-[11px] text-gray-500 mt-1 text-center">Wajib diisi untuk verifikasi.</p>
            </div>

            <div class="mb-5">
                <label class="block text-xs font-semibold text-gray-400 uppercase tracking-wider mb-1.5">
                    Password Baru
                    <span class="text-gray-500 normal-case font-normal">(kosongkan jika tidak diubah)</span>
                </label>
                <input type="password" name="password_baru" minlength="6"
                    placeholder="Minimal 6 karakter"
                    class="w-full bg-[#0f1218] border border-[#303541] rounded-lg px-3 py-2.5 text-sm text-white text-center focus:outline-none focus:border-[#ff8a24]">
            </div>

            <div class="mb-6">
                <label class="block text-xs font-semibold text-gray-400 uppercase tracking-wider mb-1.5">
                    Ulangi Password Baru
                </label>
                <input type="password" name="password_konfirmasi" minlength="6"
                    placeholder="Ketik ulang password baru"
                    class="w-full bg-[#0f1218] border border-[#303541] rounded-lg px-3 py-2.5 text-sm text-white text-center focus:outline-none focus:border-[#ff8a24]">
            </div>

            <!-- SUBMIT -->
            <button type="submit"
                class="w-full bg-gradient-to-r from-[#f59e0b] to-[#f97316] hover:from-[#fbbf24] hover:to-[#ea580c] text-black font-bold py-3 rounded-xl shadow-lg transition-all">
                💾 Simpan Perubahan
            </button>

            <p class="text-[11px] text-gray-500 mt-3 text-center leading-relaxed">
                Isi <strong>password lama</strong> untuk verifikasi. Cukup isi <strong>username baru</strong> saja untuk ubah username,
                cukup isi <strong>password baru</strong> saja untuk ubah password, atau isi keduanya untuk ubah semuanya.
            </p>
        </form>

        <!-- TIPS -->
        <div class="w-full mt-6 bg-[#1a1d25] border border-yellow-500/30 rounded-xl p-4 text-xs text-yellow-300 leading-relaxed">
            <strong>Tips keamanan:</strong>
            <ul class="mt-2 space-y-1 list-disc list-inside">
                <li>Gunakan password minimal 8 karakter dengan kombinasi huruf, angka, dan simbol.</li>
                <li>Jangan gunakan password yang sama dengan akun lain.</li>
                <li>Setelah mengganti password, logout lalu login kembali dengan password baru.</li>
            </ul>
        </div>

        <?php endif; ?>
    </div>

</main>

</body>
</html>