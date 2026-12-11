<?php
require_once __DIR__ . '/config/database.php';
requireLogin();

$user = getLoggedInUser();
$db = getDbConnection();
$error = '';

$peminjamanId = isset($_GET['id']) ? intval($_GET['id']) : 0;

// Bersihkan sesi 2FA yang sudah melewati batas waktu 20 detik sebelum membaca status
processExpired2FaSessions($db);

// Cari data sesi check-in aktif milik user
$stmtRent = $db->prepare("
    SELECT p.*, l.no_loker, l.last_seen 
    FROM peminjaman p 
    JOIN loker l ON p.id_loker = l.id 
    WHERE p.id = ? AND p.id_user = ? AND p.status IN ('aktif', 'menunggu_akhiri_scan', 'menunggu_akhiri_password')
");
$stmtRent->execute([$peminjamanId, $user['id']]);
$peminjaman = $stmtRent->fetch();

if (!$peminjaman) {
    $_SESSION['flash_error'] = 'Tidak ditemukan sesi peminjaman aktif untuk unit loker ini.';
    header("Location: dashboard.php");
    exit;
}

// Jika diarahkan karena timeout (termasuk jika sudah dibersihkan di background oleh processExpired2FaSessions)
if (isset($_GET['timeout'])) {
    if ($peminjaman['status'] === 'menunggu_akhiri_password') {
        $stmtQrTmp = $db->prepare("SELECT id FROM qr_code WHERE id_peminjaman = ? AND tipe = 'akhiri' ORDER BY id DESC LIMIT 1");
        $stmtQrTmp->execute([$peminjamanId]);
        $qrTmp = $stmtQrTmp->fetch();
        handle2FaPasswordTimeout($db, $peminjamanId, $qrTmp['id'] ?? null, 'akhiri', $peminjaman['id_loker']);
    } else {
        $_SESSION['flash_error'] = 'Waktu penginputan password 2FA (' . TWO_FA_PASSWORD_TIMEOUT . ' detik) telah habis! Silakan klik Check-Out dan lakukan scan QR ulang.';
    }
    header("Location: dashboard.php");
    exit;
}

$isEspOnline = isEspOnline($peminjaman['last_seen']);
$passwordWrong = false;
$saldoKurang = false;
$remaining2faSeconds = TWO_FA_PASSWORD_TIMEOUT;

// Inisialisasi token QR Check-Out jika status masih 'aktif'
if ($peminjaman['status'] === 'aktif') {
    $token = 'SL-OUT-' . strtoupper(bin2hex(random_bytes(6))) . '-' . $peminjamanId;
    $expired = date('Y-m-d H:i:s', strtotime('+15 minutes'));

    $stmtInsertQr = $db->prepare("
        INSERT INTO qr_code (id_peminjaman, qr_token, expired, status, tipe, dibuat) 
        VALUES (?, ?, ?, 'aktif', 'akhiri', NOW())
    ");
    $stmtInsertQr->execute([$peminjamanId, $token, $expired]);

    $stmtUpdateStatus = $db->prepare("UPDATE peminjaman SET status = 'menunggu_akhiri_scan' WHERE id = ?");
    $stmtUpdateStatus->execute([$peminjamanId]);
    $peminjaman['status'] = 'menunggu_akhiri_scan';
}

// Ambil QR code aktif tipe 'akhiri' (check-out)
$stmtQr = $db->prepare("
    SELECT * FROM qr_code 
    WHERE id_peminjaman = ? AND tipe = 'akhiri' 
    ORDER BY id DESC LIMIT 1
");
$stmtQr->execute([$peminjamanId]);
$qrRecord = $stmtQr->fetch();

// Cek batas waktu 20 detik penginputan password 2FA saat check-out
if ($peminjaman['status'] === 'menunggu_akhiri_password') {
    if (empty($peminjaman['password_deadline'])) {
        $stmtSetDeadline = $db->prepare("UPDATE peminjaman SET password_deadline = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?");
        $stmtSetDeadline->execute([TWO_FA_PASSWORD_TIMEOUT, $peminjamanId]);
    } else {
        $remaining2faSeconds = strtotime($peminjaman['password_deadline']) - time();
    }

    if (isset($_GET['timeout']) || $remaining2faSeconds <= 0) {
        handle2FaPasswordTimeout($db, $peminjamanId, $qrRecord['id'] ?? null, 'akhiri', $peminjaman['id_loker']);
        header("Location: dashboard.php");
        exit;
    }
}

// Auto-perbarui QR Check-Out jika kadaluarsa atau tidak aktif saat menunggu scan
if ($peminjaman['status'] === 'menunggu_akhiri_scan' && (!$qrRecord || $qrRecord['status'] !== 'aktif' || $qrRecord['expired'] < date('Y-m-d H:i:s'))) {
    $token = 'SL-OUT-' . strtoupper(bin2hex(random_bytes(6))) . '-' . $peminjamanId;
    $expired = date('Y-m-d H:i:s', strtotime('+15 minutes'));
    $stmtInsertQr = $db->prepare("
        INSERT INTO qr_code (id_peminjaman, qr_token, expired, status, tipe, dibuat) 
        VALUES (?, ?, ?, 'aktif', 'akhiri', NOW())
    ");
    $stmtInsertQr->execute([$peminjamanId, $token, $expired]);
    $stmtQr->execute([$peminjamanId]);
    $qrRecord = $stmtQr->fetch();
}

// Hitung tarif parkir berjalan (dibekukan sementara di last_seen jika ESP32 terputus)
$tariff = calculateParkingTariff(
    $peminjaman['rent_start'],
    null,
    $peminjaman['paused_seconds'] ?? 0,
    $peminjaman['last_seen'],
    $isEspOnline
);
$totalBiaya = $tariff['fee'];
$totalJam = $tariff['hours'];
$durasiText = $tariff['duration_text'];

// Proses Verifikasi Password (2FA) & Pembayaran
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'konfirmasi_checkout') {
    $password = $_POST['password'] ?? '';

    if (!$isEspOnline) {
        $error = 'Perangkat ESP32 sedang terputus! Waktu pemakaian dijeda sementara. Silakan tunggu hingga ESP32 terhubung kembali untuk melakukan Check-Out.';
    } elseif (empty($password)) {
        $error = 'Kata sandi wajib diisi untuk konfirmasi check-out!';
    } else {
        $stmtUserDb = $db->prepare("SELECT password, saldo FROM users WHERE id = ?");
        $stmtUserDb->execute([$user['id']]);
        $currentUser = $stmtUserDb->fetch();

        // 1. Cek Password (Faktor 2 - 2FA)
        if (!password_verify($password, $currentUser['password'])) {
            $passwordWrong = true;
            $error = 'Password salah! Verifikasi tahap kedua (2FA) gagal, silakan coba lagi.';
            setLockerLcdAlert($db, $peminjaman['id_loker'], 'Password Salah!', 'Coba Lagi di Web');
            $stmtLog = $db->prepare("
                INSERT INTO akses (id_peminjaman, id_qr, qr_valid, password_valid, hasil, waktu) 
                VALUES (?, ?, 1, 0, 'gagal_password_checkout', NOW())
            ");
            $stmtLog->execute([$peminjamanId, $qrRecord['id'] ?? null]);
        } else {
            // 2. Cek Kecukupan Saldo
            if ($currentUser['saldo'] < $totalBiaya) {
                $saldoKurang = true;
                $error = 'Saldo kurang! Total Tagihan: ' . formatRupiah($totalBiaya) . ' (Durasi: ' . $durasiText . '), Saldo Anda: ' . formatRupiah($currentUser['saldo']) . '. Silakan lakukan Top Up terlebih dahulu.';
                setLockerLcdAlert($db, $peminjaman['id_loker'], 'Saldo Kurang!', 'Top Up Saldo Web');
                
                $stmtLog = $db->prepare("
                    INSERT INTO akses (id_peminjaman, id_qr, qr_valid, password_valid, hasil, waktu) 
                    VALUES (?, ?, 1, 1, 'gagal_saldo_checkout', NOW())
                ");
                $stmtLog->execute([$peminjamanId, $qrRecord['id'] ?? null]);
            } else {
                // Saldo Cukup & Password Benar -> Potong Saldo & Buka Loker Pengambilan
                $db->beginTransaction();
                try {
                    // Potong Saldo
                    $stmtPotong = $db->prepare("UPDATE users SET saldo = saldo - ? WHERE id = ?");
                    $stmtPotong->execute([$totalBiaya, $user['id']]);

                    // Update Sesi Peminjaman -> Selesai
                    $stmtUpdatePeminjaman = $db->prepare("
                        UPDATE peminjaman 
                        SET status = 'selesai', rent_end = NOW(), rent_durasi = ?, rent_price = ?, password_deadline = NULL, door_unlock_trigger = 1, door_unlocked_at = NOW() 
                        WHERE id = ?
                    ");
                    $stmtUpdatePeminjaman->execute([$totalJam, $totalBiaya, $peminjamanId]);

                    // Reset Status Loker -> Tersedia
                    $stmtResetLoker = $db->prepare("UPDATE loker SET status = 'tersedia' WHERE id = ?");
                    $stmtResetLoker->execute([$peminjaman['id_loker']]);

                    // Update QR -> Digunakan
                    if ($qrRecord) {
                        $stmtUpdateQr = $db->prepare("UPDATE qr_code SET status = 'digunakan' WHERE id = ?");
                        $stmtUpdateQr->execute([$qrRecord['id']]);
                    }

                    // Catat Log Sukses ke Tabel AKSES
                    $stmtLogSuccess = $db->prepare("
                        INSERT INTO akses (id_peminjaman, id_qr, qr_valid, password_valid, hasil, waktu) 
                        VALUES (?, ?, 1, 1, 'berhasil_checkout', NOW())
                    ");
                    $stmtLogSuccess->execute([$peminjamanId, $qrRecord['id'] ?? null]);

                    $db->commit();

                    $_SESSION['flash_success'] = "Pembayaran " . formatRupiah($totalBiaya) . " Berhasil! Solenoid Door Lock Loker #{$peminjaman['no_loker']} terbuka untuk pengambilan barang. Terima kasih!";
                    header("Location: dashboard.php");
                    exit;
                } catch (Exception $e) {
                    $db->rollBack();
                    $error = 'Terjadi kesalahan sistem saat memproses transaksi: ' . $e->getMessage();
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Check-Out Loker - Smart Locker IoT</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <script src="assets/js/qrcode.min.js"></script>
</head>
<body>

<header class="navbar">
    <a href="dashboard.php" class="navbar-brand">
        <span class="brand-badge">IoT</span>
        <span>Smart Locker System</span>
    </a>
    <div class="navbar-user">
        <div class="user-badge">
            <span>👤 <?= htmlspecialchars($user['username']); ?></span>
            <span class="saldo-chip">Saldo: <?= formatRupiah($user['saldo']); ?></span>
        </div>
        <a href="dashboard.php" class="btn btn-sm btn-secondary">&larr; Dashboard</a>
    </div>
</header>

<main class="container" style="max-width: 680px;">

    <?php if (!empty($error)): ?>
        <div class="alert alert-danger" style="margin-top: 16px;">
            <span>⚠️</span> <div><?= htmlspecialchars($error); ?></div>
        </div>
    <?php endif; ?>

    <div class="card" style="margin-top: 20px;">
        <div class="card-header">
            <h2>Prosedur Check-Out &bull; Unit Loker #<?= $peminjaman['no_loker']; ?></h2>
            <span class="status-badge status-<?= $peminjaman['status']; ?>">
                <?= str_replace('_', ' ', strtoupper($peminjaman['status'])); ?>
            </span>
        </div>
        <div class="card-body">

            <?php if (!$isEspOnline): ?>
                <div class="alert alert-warning" style="margin-bottom: 18px;">
                    <span>⚠️</span>
                    <div>
                        <strong>Perangkat ESP32 Sedang Terputus!</strong> Waktu pemakaian & tarif saat ini <strong>dijeda sementara</strong>. Anda dapat melanjutkan Check-Out otomatis setelah ESP32 terhubung kembali.
                    </div>
                </div>
            <?php endif; ?>

            <!-- Rincian Biaya Sistem Parkir Berjalan -->
            <div style="background: #f8fafc; border: 1px solid var(--border); border-radius: 8px; padding: 16px; margin-bottom: 20px;">
                <h4 style="margin-bottom: 10px; color: var(--primary);">Perhitungan Tarif Pemakaian (Sistem Parkir)</h4>
                
                <div style="display: flex; justify-content: space-between; font-size: 0.88rem; margin-bottom: 4px;">
                    <span style="color: var(--text-muted);">Waktu Check-In:</span>
                    <span><?= date('d M Y, H:i:s', strtotime($peminjaman['rent_start'])); ?></span>
                </div>
                <div style="display: flex; justify-content: space-between; font-size: 0.88rem; margin-bottom: 4px;">
                    <span style="color: var(--text-muted);">Waktu Check-Out (Saat Ini):</span>
                    <span id="checkout-now-display"><?= $isEspOnline ? date('d M Y, H:i:s') : 'Dijeda (ESP32 Offline)'; ?></span>
                </div>
                <div style="display: flex; justify-content: space-between; font-size: 0.88rem; margin-bottom: 4px;">
                    <span style="color: var(--text-muted);">Durasi Pemakaian:</span>
                    <strong id="checkout-duration-display">
                        <?= $tariff['clock_text']; ?> (<?= $durasiText; ?> &bull; Dihitung <?= $totalJam; ?> Jam)
                        <?= $tariff['is_paused'] ? ' [DIJEDA]' : ''; ?>
                    </strong>
                </div>
                
                <div style="display: flex; justify-content: space-between; font-size: 0.95rem; border-top: 1px dashed var(--border); padding-top: 8px; margin-top: 8px;">
                    <span>Tarif per Jam:</span>
                    <span><?= formatRupiah(DEFAULT_HOURLY_RATE); ?> / Jam</span>
                </div>
                <div style="display: flex; justify-content: space-between; font-size: 1.05rem; margin-top: 4px;">
                    <span><strong>Total Tagihan:</strong></span>
                    <strong id="checkout-fee-display" style="color: var(--danger); font-size: 1.15rem;"><?= formatRupiah($totalBiaya); ?></strong>
                </div>

                <div style="display: flex; justify-content: space-between; font-size: 0.9rem; border-top: 1px solid var(--border); padding-top: 8px; margin-top: 8px;">
                    <span>Saldo Akun Anda:</span>
                    <strong id="checkout-saldo-display" style="color: <?= $user['saldo'] >= $totalBiaya ? 'green' : 'red'; ?>;">
                        <?= formatRupiah($user['saldo']); ?>
                    </strong>
                </div>
                <div id="checkout-saldo-warning" class="alert alert-danger" style="<?= $user['saldo'] < $totalBiaya ? '' : 'display: none;'; ?> margin-top: 12px; margin-bottom: 0; flex-direction: column; align-items: stretch; gap: 10px;">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span>⚠️</span>
                        <div><strong>Saldo kurang!</strong> Saldo Anda (<span id="checkout-saldo-kurang-nominal"><?= formatRupiah($user['saldo']); ?></span>) tidak mencukupi untuk membayar total tagihan (<span id="checkout-tagihan-kurang-nominal"><?= formatRupiah($totalBiaya); ?></span>).</div>
                    </div>
                    <a href="topup.php" class="btn btn-sm btn-success btn-block">+ Top Up Saldo Sekarang</a>
                </div>
            </div>

            <!-- STEP 1: SCAN QR CODE CHECK-OUT -->
            <div class="step-box" style="<?= $peminjaman['status'] === 'menunggu_akhiri_scan' ? 'border-color: var(--primary); background: #eff6ff;' : 'opacity: 0.7;'; ?>">
                <div class="step-number" style="<?= $peminjaman['status'] === 'menunggu_akhiri_password' ? 'background: #10b981;' : ''; ?>">
                    <?= $peminjaman['status'] === 'menunggu_akhiri_password' ? '✔' : '1'; ?>
                </div>
                <div class="step-text">
                    <h4>Tahap 1: Pindai QR Code Check-Out (Faktor 1 Kepemilikan)</h4>
                    <p>Arahkan kode QR Check-Out di bawah ke modul kamera ESP32-CAM pada loker.</p>
                </div>
            </div>

            <?php if ($peminjaman['status'] === 'menunggu_akhiri_scan' && $isEspOnline): ?>
                <div class="qr-container">
                    <div class="qr-box" id="qrcode"></div>
                    <div style="margin-top: 12px;">
                        <span style="font-size: 0.85rem; color: var(--text-muted);">Token Check-Out Anda:</span><br>
                        <code style="font-size: 1.05rem; font-weight: bold; color: var(--primary);"><?= htmlspecialchars($qrRecord['qr_token'] ?? ''); ?></code>
                    </div>
                    <div class="qr-timer">
                        Masa berlaku s/d: <strong><?= date('H:i:s', strtotime($qrRecord['expired'] ?? '+15 min')); ?></strong>
                    </div>

                    <div style="margin-top: 16px; display: flex; gap: 8px; align-items: center; justify-content: center; font-size: 0.85rem; color: #0284c7;">
                        <span style="display:inline-block; animation: spin 1s linear infinite;">⏳</span>
                        <span>Menunggu kamera ESP32-CAM membaca kode check-out...</span>
                    </div>
                </div>
            <?php elseif ($peminjaman['status'] === 'menunggu_akhiri_scan' && !$isEspOnline): ?>
                <div class="qr-container" style="border-color: #cbd5e1; background: #f8fafc;">
                    <p style="color: var(--text-muted); font-size: 0.9rem;">
                        ⏸️ Pemindaian QR Check-Out ditunda sementara karena ESP32 sedang terputus.<br>
                        Kode QR akan otomatis muncul kembali begitu perangkat terhubung.
                    </p>
                </div>
            <?php endif; ?>

            <!-- STEP 2: VERIFIKASI PASSWORD & PEMBAYARAN -->
            <div class="step-box" style="<?= $peminjaman['status'] === 'menunggu_akhiri_password' ? 'border-color: var(--primary); background: #eff6ff;' : ($peminjaman['status'] === 'menunggu_akhiri_scan' ? 'opacity: 0.5;' : ''); ?>">
                <div class="step-number">2</div>
                <div class="step-text">
                    <h4>Tahap 2: Konfirmasi Password Akun (Faktor 2 Knowledge) & Pembayaran</h4>
                    <p>Masukkan kata sandi akun Anda sebagai konfirmasi kedua untuk membuka pintu pengambilan barang.</p>
                </div>
            </div>

            <?php if ($peminjaman['status'] === 'menunggu_akhiri_password'): ?>
                <div style="background: #ffffff; border: 2px solid #93c5fd; border-radius: 12px; padding: 20px;">
                    <div class="alert alert-success" style="margin-bottom: 14px;">
                        <span>✅</span> <div><strong>QR Code Check-Out Berhasil Terbaca!</strong> Masukkan kata sandi akun Anda untuk konfirmasi kedua dan membuka pintu loker.</div>
                    </div>

                    <div id="twofa-timer-box" class="alert <?= $remaining2faSeconds <= 5 ? 'alert-danger' : 'alert-info'; ?>" style="margin-bottom: 14px; justify-content: space-between;">
                        <span>⏱️ <strong>Batas Waktu Input Password 2FA:</strong></span>
                        <strong style="font-size: 1.05rem;"><span id="twofa-countdown"><?= max(0, (int)$remaining2faSeconds); ?></span> detik</strong>
                    </div>

                    <?php if (!empty($error)): ?>
                        <div class="alert alert-danger" style="margin-bottom: 14px;">
                            <span>❌</span> <div><strong><?= htmlspecialchars($error); ?></strong></div>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="akhiri_sewa.php?id=<?= $peminjamanId; ?>">
                        <input type="hidden" name="action" value="konfirmasi_checkout">

                        <div class="form-group">
                            <label for="password">Kata Sandi Akun Pengguna</label>
                            <input type="password" id="password" name="password" class="form-control" style="<?= $passwordWrong ? 'border-color: var(--danger); box-shadow: 0 0 0 3px rgba(239,68,68,0.15);' : ''; ?>" placeholder="Masukkan password Anda" <?= !$isEspOnline ? 'disabled' : 'required autofocus'; ?>>
                            <small style="color: var(--text-muted); font-size: 0.8rem; margin-top: 4px; display: block;">
                                Jika waktu <?= TWO_FA_PASSWORD_TIMEOUT; ?> detik habis, Anda akan diarahkan kembali ke dashboard untuk scan QR ulang.
                            </small>
                        </div>

                        <button type="submit" id="checkout-submit-btn" class="btn btn-danger btn-block" style="padding: 12px; font-size: 1rem;" <?= !$isEspOnline ? 'disabled' : ''; ?>>
                            <?= $isEspOnline ? '💰 Bayar (' . formatRupiah($totalBiaya) . ') & Buka Pintu Pengambilan' : '⏸️ Menunggu ESP32 Terhubung...'; ?>
                        </button>
                    </form>
                </div>
            <?php endif; ?>

        </div>
    </div>

</main>

<script>
(function() {
    const HOURLY_RATE = <?= (int)DEFAULT_HOURLY_RATE; ?>;
    const USER_SALDO = <?= (float)$user['saldo']; ?>;
    const initialStatus = "<?= $peminjaman['status']; ?>";
    let espOnline = <?= $isEspOnline ? 'true' : 'false'; ?>;
    let elapsedSeconds = <?= (int)$tariff['seconds']; ?>;
    let serverNowMs = <?= time() * 1000; ?>;

    function formatRupiah(num) {
        return 'Rp ' + Number(num).toLocaleString('id-ID');
    }

    function formatClockDate(ms) {
        const d = new Date(ms);
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        const pad = n => String(n).padStart(2, '0');
        return `${pad(d.getDate())} ${months[d.getMonth()]} ${d.getFullYear()}, ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
    }

    function renderCheckoutTimer() {
        const totalSec = Math.max(0, Math.floor(elapsedSeconds));
        const h = Math.floor(totalSec / 3600);
        const m = Math.floor((totalSec % 3600) / 60);
        const s = totalSec % 60;
        const pad = n => String(n).padStart(2, '0');
        const clock = `${pad(h)}:${pad(m)}:${pad(s)}`;

        let text = '';
        if (h > 0) text = `${h} Jam ${m} Menit ${s} Detik`;
        else if (m > 0) text = `${m} Menit ${s} Detik`;
        else text = `${s} Detik`;

        const hours = Math.max(1, Math.ceil(totalSec / 3600));
        const fee = hours * HOURLY_RATE;

        const nowEl = document.getElementById('checkout-now-display');
        const durEl = document.getElementById('checkout-duration-display');
        const feeEl = document.getElementById('checkout-fee-display');
        const btnEl = document.getElementById('checkout-submit-btn');
        const saldoEl = document.getElementById('checkout-saldo-display');
        const saldoWarnEl = document.getElementById('checkout-saldo-warning');
        const tagihanKurangEl = document.getElementById('checkout-tagihan-kurang-nominal');

        if (nowEl) {
            nowEl.textContent = espOnline ? formatClockDate(serverNowMs) : 'Dijeda (ESP32 Offline)';
        }
        if (durEl) {
            durEl.textContent = `${clock} (${text} • Dihitung ${hours} Jam)` + (espOnline ? '' : ' [DIJEDA]');
        }
        if (feeEl) {
            feeEl.textContent = formatRupiah(fee);
        }
        if (btnEl && espOnline) {
            btnEl.textContent = `💰 Bayar (${formatRupiah(fee)}) & Buka Pintu Pengambilan`;
        }
        if (saldoEl) {
            saldoEl.style.color = USER_SALDO >= fee ? 'green' : 'red';
        }
        if (saldoWarnEl) {
            saldoWarnEl.style.display = USER_SALDO < fee ? 'flex' : 'none';
        }
        if (tagihanKurangEl) {
            tagihanKurangEl.textContent = formatRupiah(fee);
        }
    }

    setInterval(() => {
        if (espOnline) {
            elapsedSeconds += 1;
            serverNowMs += 1000;
            renderCheckoutTimer();
        }
    }, 1000);

    <?php if ($peminjaman['status'] === 'menunggu_akhiri_password'): ?>
        let remaining2fa = <?= max(0, (int)$remaining2faSeconds); ?>;
        const countdownEl = document.getElementById('twofa-countdown');
        const timerBoxEl = document.getElementById('twofa-timer-box');

        const twofaInterval = setInterval(() => {
            remaining2fa -= 1;
            if (remaining2fa <= 0) {
                clearInterval(twofaInterval);
                if (countdownEl) countdownEl.textContent = '0';
                window.location.href = 'akhiri_sewa.php?id=<?= $peminjamanId; ?>&timeout=1';
                return;
            }
            if (countdownEl) countdownEl.textContent = String(remaining2fa);
            if (timerBoxEl && remaining2fa <= 5) {
                timerBoxEl.className = 'alert alert-danger';
            }
        }, 1000);
    <?php endif; ?>

    <?php if ($peminjaman['status'] === 'menunggu_akhiri_scan' && $qrRecord && $isEspOnline): ?>
        new QRCode(document.getElementById("qrcode"), {
            text: "<?= $qrRecord['qr_token']; ?>",
            width: 200,
            height: 200,
            colorDark : "#0f172a",
            colorLight : "#ffffff",
            correctLevel : QRCode.CorrectLevel.H
        });
    <?php endif; ?>

    const pollingInterval = setInterval(() => {
        fetch('api/check_status.php?mode=user_polling&peminjaman_id=<?= $peminjamanId; ?>', { cache: 'no-store' })
            .then(res => res.json())
            .then(data => {
                if (initialStatus === 'menunggu_akhiri_password' && data.status === 'aktif') {
                    clearInterval(pollingInterval);
                    window.location.href = 'akhiri_sewa.php?id=<?= $peminjamanId; ?>&timeout=1';
                    return;
                }
                if (data.status !== initialStatus || Boolean(data.esp_online) !== espOnline) {
                    clearInterval(pollingInterval);
                    window.location.reload();
                    return;
                }
                if (data.tariff) {
                    elapsedSeconds = Number(data.tariff.seconds);
                    renderCheckoutTimer();
                }
            })
            .catch(err => console.error(err));
    }, 2000);
})();
</script>

<style>
@keyframes spin { 100% { transform: rotate(360deg); } }
</style>

</body>
</html>
