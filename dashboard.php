<?php
require_once __DIR__ . '/config/database.php';
requireLogin();

$user = getLoggedInUser();
$db = getDbConnection();

// Otomatis bersihkan sesi 2FA yang melewati batas waktu 20 detik
processExpired2FaSessions($db);

// Ambil daftar unit loker
$stmtLoker = $db->query("SELECT * FROM loker ORDER BY no_loker ASC");
$lockers = $stmtLoker->fetchAll();

// Ambil data pembacaan sensor LDR terbaru dalam Lux
$latestLdr = null;
try {
    $stmtLdr = $db->query("SELECT nilai_adc, estimasi_lux, kategori, waktu FROM log_sensor_ldr ORDER BY id DESC LIMIT 1");
    $latestLdr = $stmtLdr->fetch();
} catch (Exception $e) {}

// Cek apakah user sedang memiliki sesi peminjaman aktif atau menunggu
$stmtActiveRent = $db->prepare("
    SELECT p.*, l.no_loker, l.last_seen 
    FROM peminjaman p 
    JOIN loker l ON p.id_loker = l.id 
    WHERE p.id_user = ? AND p.status IN ('menunggu_scan', 'menunggu_password', 'aktif', 'menunggu_akhiri_scan', 'menunggu_akhiri_password')
    ORDER BY p.id DESC LIMIT 1
");
$stmtActiveRent->execute([$user['id']]);
$activeRental = $stmtActiveRent->fetch();

$isCheckoutPhase = ($activeRental && in_array($activeRental['status'], ['aktif', 'menunggu_akhiri_scan', 'menunggu_akhiri_password'], true));
$isActiveEspOnline = $activeRental ? isEspOnline($activeRental['last_seen']) : false;

// Hitung tarif parkir berjalan jika sudah melewati check-in (termasuk saat proses check-out)
$liveTariff = null;
if ($isCheckoutPhase && !empty($activeRental['rent_start'])) {
    $liveTariff = calculateParkingTariff(
        $activeRental['rent_start'],
        null,
        $activeRental['paused_seconds'] ?? 0,
        $activeRental['last_seen'],
        $isActiveEspOnline
    );
}

// Ambil riwayat peminjaman user
$stmtHistory = $db->prepare("
    SELECT p.*, l.no_loker 
    FROM peminjaman p 
    JOIN loker l ON p.id_loker = l.id 
    WHERE p.id_user = ? 
    ORDER BY p.id DESC LIMIT 10
");
$stmtHistory->execute([$user['id']]);
$history = $stmtHistory->fetchAll();

// Ambil log akses 2FA terbaru untuk user ini
$stmtAkses = $db->prepare("
    SELECT a.*, l.no_loker, q.qr_token 
    FROM akses a 
    JOIN peminjaman p ON a.id_peminjaman = p.id 
    JOIN loker l ON p.id_loker = l.id 
    LEFT JOIN qr_code q ON a.id_qr = q.id 
    WHERE p.id_user = ? 
    ORDER BY a.id DESC LIMIT 8
");
$stmtAkses->execute([$user['id']]);
$accessLogs = $stmtAkses->fetchAll();

$msgSuccess = $_SESSION['flash_success'] ?? '';
$msgError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Smart Locker IoT</title>
    <link rel="stylesheet" href="assets/css/style.css">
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
        <a href="topup.php" class="btn btn-sm btn-success">+ Top Up</a>
        <a href="logout.php" class="btn btn-sm btn-danger">Keluar</a>
    </div>
</header>

<main class="container">

    <?php if ($msgSuccess): ?>
        <div class="alert alert-success">
            <span>✅</span> <div><?= htmlspecialchars($msgSuccess); ?></div>
        </div>
    <?php endif; ?>

    <?php if ($msgError): ?>
        <div class="alert alert-danger">
            <span>⚠️</span> <div><?= htmlspecialchars($msgError); ?></div>
        </div>
    <?php endif; ?>

    <!-- Status Sesi Check-In Berjalan -->
    <?php if ($activeRental): ?>
        <div class="card" id="active-rental-card" style="border-left: 6px solid var(--primary); margin-bottom: 24px;">
            <div class="card-header" style="background: var(--primary-light); flex-wrap: wrap; gap: 12px;">
                <div>
                    <span class="status-badge status-aktif">
                        <?= $isCheckoutPhase ? 'Sesi Penyewaan Berjalan' : 'Menunggu Check-In'; ?>
                    </span>
                    <h2 style="margin-top: 6px;">Unit Loker #<?= $activeRental['no_loker']; ?></h2>
                </div>
                <div id="active-action-container">
                    <?php if ($isCheckoutPhase): ?>
                        <?php if ($isActiveEspOnline): ?>
                            <a href="akhiri_sewa.php?id=<?= $activeRental['id']; ?>" class="btn btn-danger">
                                <?= $activeRental['status'] === 'aktif' ? 'Check-Out / Ambil Barang' : 'Lanjutkan Check-Out (2FA)'; ?>
                            </a>
                        <?php else: ?>
                            <button type="button" class="btn btn-secondary" disabled title="Perangkat ESP32 sedang terputus">
                                ⏸️ ESP32 Terputus (Waktu Dijeda)
                            </button>
                        <?php endif; ?>
                    <?php else: ?>
                        <a href="sewa.php?id=<?= $activeRental['id']; ?>" class="btn btn-primary">
                            Lanjutkan Proses Check-In (2FA)
                        </a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <div id="esp-offline-rental-alert" class="alert alert-warning" style="<?= ($isCheckoutPhase && !$isActiveEspOnline) ? '' : 'display: none;'; ?> margin-bottom: 16px;">
                    <span>⚠️</span>
                    <div>
                        <strong>Perangkat ESP32 sedang terputus!</strong> Waktu penyewaan dan tarif dijeda sementara agar biaya tidak bertambah. Proses Check-Out akan otomatis aktif kembali begitu ESP32 terhubung.
                    </div>
                </div>

                <div style="display: flex; flex-wrap: wrap; gap: 24px; font-size: 0.9rem;">
                    <div>
                        <strong style="color: var(--text-muted); display: block;">Waktu Check-In:</strong>
                        <span><?= $activeRental['rent_start'] ? date('d M Y, H:i:s', strtotime($activeRental['rent_start'])) : 'Menunggu Verifikasi Check-In'; ?></span>
                    </div>
                    <div>
                        <strong style="color: var(--text-muted); display: block;">Durasi Berjalan:</strong>
                        <span id="live-duration-display">
                            <?php if ($liveTariff): ?>
                                <strong><?= $liveTariff['clock_text']; ?></strong>
                                (<?= $liveTariff['duration_text']; ?>)
                                <small>(Jam ke-<?= $liveTariff['hours']; ?>)</small>
                                <?php if ($liveTariff['is_paused']): ?>
                                    <span style="color: #b45309; font-weight: 700;">[DIJEDA]</span>
                                <?php endif; ?>
                            <?php else: ?>
                                Menunggu Check-In
                            <?php endif; ?>
                        </span>
                    </div>
                    <div>
                        <strong style="color: var(--text-muted); display: block;">Tarif Berjalan:</strong>
                        <span id="live-fee-display" style="font-weight: 700; color: var(--primary);">
                            <?= $liveTariff ? formatRupiah($liveTariff['fee']) : formatRupiah(DEFAULT_HOURLY_RATE); ?>
                        </span>
                    </div>
                    <div>
                        <strong style="color: var(--text-muted); display: block;">Status Operasional:</strong>
                        <span id="active-status-badge" class="status-badge status-<?= $activeRental['status']; ?>"><?= str_replace('_', ' ', strtoupper($activeRental['status'])); ?></span>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Bagian Ketersediaan Loker Fisik -->
    <section style="margin-bottom: 30px;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
            <div>
                <h2>Ketersediaan Unit Loker</h2>
                <p style="color: var(--text-muted); font-size: 0.85rem;">Status real-time pintu loker yang terhubung dengan mikrokontroler ESP32</p>
            </div>
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <span id="ldr-lux-badge" style="background: #f8fafc; border: 1px solid var(--border); padding: 6px 12px; border-radius: 8px; font-size: 0.82rem; color: #334155;">
                    <?php if ($latestLdr): ?>
                        💡 Sensor LDR: <strong><?= number_format((float)$latestLdr['estimasi_lux'], 2, ',', '.'); ?> Lux</strong> (<?= htmlspecialchars($latestLdr['kategori']); ?>)
                    <?php else: ?>
                        💡 Sensor LDR: <strong>Menunggu data...</strong>
                    <?php endif; ?>
                </span>
                <a href="dashboard.php" class="btn btn-sm btn-secondary">🔄 Refresh Status</a>
            </div>
        </div>

        <div class="grid-3" id="lockers-grid">
            <?php foreach ($lockers as $l): ?>
                <?php 
                    // ESP32 dianggap online jika ada aktivitas polling/heartbeat dalam 10 detik terakhir
                    $isEspOnline = isEspOnline($l['last_seen']);
                    $isOccupied = ($l['status'] === 'terpakai');
                    $isMaintenance = ($l['status'] === 'maintenance');

                    if (!$isEspOnline && !$isOccupied) {
                        $displayStatus = 'Tidak Tersedia';
                        $badgeClass = 'status-tidak-tersedia';
                        $cardClass = 'offline';
                    } else {
                        $displayStatus = ucfirst($l['status']);
                        $badgeClass = 'status-' . $l['status'];
                        $cardClass = $isOccupied ? 'occupied' : ($isMaintenance ? 'maintenance' : 'available');
                    }
                ?>
                <div class="locker-card <?= $cardClass; ?>" id="locker-card-<?= $l['id']; ?>" data-locker-id="<?= $l['id']; ?>">
                    <span class="status-badge <?= $badgeClass; ?>" id="locker-badge-<?= $l['id']; ?>"><?= $displayStatus; ?></span>
                    <div class="locker-number">L-0<?= $l['no_loker']; ?></div>
                    <p style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 14px;">
                        Tarif: <?= formatRupiah(DEFAULT_HOURLY_RATE); ?> / Jam (Sistem Parkir)
                        <br>
                        <span id="locker-esp-text-<?= $l['id']; ?>">
                            <?php if ($isEspOnline): ?>
                                <small style="color: #10b981; font-size: 0.75rem; font-weight: 600;">● ESP32 Terkoneksi</small>
                            <?php else: ?>
                                <small style="color: #dc2626; font-size: 0.75rem; font-weight: 600;">● ESP32 Terputus / Belum Konek</small>
                            <?php endif; ?>
                        </span>
                    </p>

                    <div id="locker-action-<?= $l['id']; ?>">
                        <?php if (!$isEspOnline && !$isOccupied): ?>
                            <button class="btn btn-sm btn-secondary btn-block" disabled title="Loker tidak tersedia karena ESP32 belum terkoneksi">Tidak Tersedia</button>
                        <?php elseif ($l['status'] === 'tersedia'): ?>
                            <?php if ($activeRental): ?>
                                <button class="btn btn-sm btn-secondary btn-block" disabled title="Selesaikan sesi aktif Anda terlebih dahulu">Sedang Digunakan</button>
                            <?php else: ?>
                                <a href="sewa.php?loker_id=<?= $l['id']; ?>" class="btn btn-sm btn-primary btn-block">Check-In Loker Ini</a>
                            <?php endif; ?>
                        <?php elseif ($l['status'] === 'terpakai'): ?>
                            <span style="font-size: 0.8rem; font-weight: 600; color: #dc2626;">🔒 Terkunci (Sedang Digunakan)</span>
                        <?php else: ?>
                            <span style="font-size: 0.8rem; font-weight: 600; color: #d97706;">🛠️ Dalam Perawatan</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Grid Riwayat Peminjaman & Log Akses 2FA -->
    <div class="grid-2">
        <!-- Riwayat Peminjaman -->
        <div class="card">
            <div class="card-header">
                <h3>Riwayat Peminjaman Terakhir</h3>
            </div>
            <div class="card-body" style="padding: 0;">
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Loker</th>
                                <th>Waktu Mulai</th>
                                <th>Durasi</th>
                                <th>Total</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($history)): ?>
                                <tr>
                                    <td colspan="5" style="text-align: center; color: var(--text-muted); padding: 24px;">Belum ada riwayat transaksi peminjaman.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($history as $h): ?>
                                    <tr>
                                        <td><strong>L-0<?= $h['no_loker']; ?></strong></td>
                                        <td><?= $h['rent_start'] ? date('d/m/y H:i', strtotime($h['rent_start'])) : '-'; ?></td>
                                        <td><?= $h['rent_durasi']; ?> Jam</td>
                                        <td><?= formatRupiah($h['rent_price']); ?></td>
                                        <td><span class="status-badge status-<?= $h['status']; ?>"><?= ucfirst($h['status']); ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Log Akses Autentikasi 2FA (Sesuai Bab 3.4.2 & Bab 3.5) -->
        <div class="card">
            <div class="card-header">
                <h3>Log Validasi Keamanan 2FA (Akses)</h3>
            </div>
            <div class="card-body" style="padding: 0;">
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Waktu</th>
                                <th>QR Token</th>
                                <th>QR Valid</th>
                                <th>Pass Valid</th>
                                <th>Hasil</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($accessLogs)): ?>
                                <tr>
                                    <td colspan="5" style="text-align: center; color: var(--text-muted); padding: 24px;">Belum ada log autentikasi 2FA.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($accessLogs as $al): ?>
                                    <tr>
                                        <td style="font-size: 0.8rem;"><?= date('H:i:s d/m', strtotime($al['waktu'])); ?></td>
                                        <td><code><?= substr($al['qr_token'] ?? '-', 0, 8); ?>...</code></td>
                                        <td>
                                            <?= $al['qr_valid'] ? '<span style="color: green; font-weight: bold;">✔ Valid</span>' : '<span style="color: red;">✖ Gagal</span>'; ?>
                                        </td>
                                        <td>
                                            <?= $al['password_valid'] ? '<span style="color: green; font-weight: bold;">✔ Cocok</span>' : '<span style="color: red;">✖ Salah</span>'; ?>
                                        </td>
                                        <td>
                                            <span style="font-size: 0.78rem; font-weight: 600; color: <?= strpos($al['hasil'], 'berhasil') !== false ? 'green' : 'red'; ?>;">
                                                <?= htmlspecialchars($al['hasil']); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</main>

<footer class="footer">
    <p>Implementasi Sistem Smart Locker Berbasis IoT dengan QR Code dan 2FA &bull; Universitas Pendidikan Indonesia 2026</p>
</footer>

<script>
(function() {
    const HOURLY_RATE = <?= (int)DEFAULT_HOURLY_RATE; ?>;
    let activeRentalState = <?= $activeRental ? json_encode([
        'id' => (int)$activeRental['id'],
        'status' => $activeRental['status'],
        'isCheckoutPhase' => $isCheckoutPhase,
        'espOnline' => $isActiveEspOnline,
        'elapsedSeconds' => $liveTariff ? (int)$liveTariff['seconds'] : 0,
        'hasStarted' => (bool)$liveTariff
    ]) : 'null'; ?>;

    function formatRupiah(num) {
        return 'Rp ' + Number(num).toLocaleString('id-ID');
    }

    function formatDuration(totalSec) {
        totalSec = Math.max(0, Math.floor(totalSec));
        const h = Math.floor(totalSec / 3600);
        const m = Math.floor((totalSec % 3600) / 60);
        const s = totalSec % 60;
        const pad = n => String(n).padStart(2, '0');
        const clock = pad(h) + ':' + pad(m) + ':' + pad(s);

        let text = '';
        if (h > 0) {
            text = `${h} Jam ${m} Menit ${s} Detik`;
        } else if (m > 0) {
            text = `${m} Menit ${s} Detik`;
        } else {
            text = `${s} Detik`;
        }

        const hours = Math.max(1, Math.ceil(totalSec / 3600));
        return { clock, text, hours, fee: hours * HOURLY_RATE };
    }

    function renderLiveTimer() {
        if (!activeRentalState || !activeRentalState.hasStarted) return;

        const durEl = document.getElementById('live-duration-display');
        const feeEl = document.getElementById('live-fee-display');
        const info = formatDuration(activeRentalState.elapsedSeconds);

        if (durEl) {
            const pausedBadge = !activeRentalState.espOnline
                ? ' <span style="color: #b45309; font-weight: 700;">[DIJEDA]</span>'
                : '';
            durEl.innerHTML = `<strong>${info.clock}</strong> (${info.text}) <small>(Jam ke-${info.hours})</small>${pausedBadge}`;
        }
        if (feeEl) {
            feeEl.textContent = formatRupiah(info.fee);
        }
    }

    // Ticker waktu real-time setiap 1 detik (berhenti jika ESP32 terputus)
    setInterval(() => {
        if (activeRentalState && activeRentalState.hasStarted && activeRentalState.espOnline) {
            activeRentalState.elapsedSeconds += 1;
            renderLiveTimer();
        }
    }, 1000);

    // Polling real-time status koneksi ESP32 & status loker setiap 2 detik
    function pollDashboardStatus() {
        fetch('api/check_status.php?mode=dashboard_status', { cache: 'no-store' })
            .then(res => res.json())
            .then(data => {
                if (data.status !== 'success') return;

                // Update indikator Sensor LDR dalam satuan Lux
                const ldrEl = document.getElementById('ldr-lux-badge');
                if (ldrEl && data.latest_ldr) {
                    const luxFmt = Number(data.latest_ldr.lux).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    ldrEl.innerHTML = `💡 Sensor LDR: <strong>${luxFmt} Lux</strong> (${data.latest_ldr.kategori})`;
                }

                const hasActiveRental = Boolean(data.active_rental);

                // 1. Update tampilan semua kartu loker secara real-time
                (data.lockers || []).forEach(l => {
                    const card = document.getElementById('locker-card-' + l.id);
                    const badge = document.getElementById('locker-badge-' + l.id);
                    const espText = document.getElementById('locker-esp-text-' + l.id);
                    const actionBox = document.getElementById('locker-action-' + l.id);
                    if (!card || !badge || !espText || !actionBox) return;

                    const isOccupied = (l.status === 'terpakai');
                    const isMaintenance = (l.status === 'maintenance');

                    card.className = 'locker-card ' + (
                        !l.esp_online && !isOccupied
                            ? 'offline'
                            : (isOccupied ? 'occupied' : (isMaintenance ? 'maintenance' : 'available'))
                    );

                    if (!l.esp_online && !isOccupied) {
                        badge.className = 'status-badge status-tidak-tersedia';
                        badge.textContent = 'Tidak Tersedia';
                    } else {
                        badge.className = 'status-badge status-' + l.status;
                        badge.textContent = l.status.charAt(0).toUpperCase() + l.status.slice(1);
                    }

                    espText.innerHTML = l.esp_online
                        ? '<small style="color: #10b981; font-size: 0.75rem; font-weight: 600;">● ESP32 Terkoneksi</small>'
                        : '<small style="color: #dc2626; font-size: 0.75rem; font-weight: 600;">● ESP32 Terputus / Belum Konek</small>';

                    if (!l.esp_online && !isOccupied) {
                        actionBox.innerHTML = '<button class="btn btn-sm btn-secondary btn-block" disabled title="Loker tidak tersedia karena ESP32 belum terkoneksi">Tidak Tersedia</button>';
                    } else if (l.status === 'tersedia') {
                        if (hasActiveRental) {
                            actionBox.innerHTML = '<button class="btn btn-sm btn-secondary btn-block" disabled title="Selesaikan sesi aktif Anda terlebih dahulu">Sedang Digunakan</button>';
                        } else {
                            actionBox.innerHTML = `<a href="sewa.php?loker_id=${l.id}" class="btn btn-sm btn-primary btn-block">Check-In Loker Ini</a>`;
                        }
                    } else if (isOccupied) {
                        actionBox.innerHTML = '<span style="font-size: 0.8rem; font-weight: 600; color: #dc2626;">🔒 Terkunci (Sedang Digunakan)</span>';
                    } else {
                        actionBox.innerHTML = '<span style="font-size: 0.8rem; font-weight: 600; color: #d97706;">🛠️ Dalam Perawatan</span>';
                    }
                });

                // 2. Sinkronkan status sesi aktif user
                if (data.active_rental && activeRentalState) {
                    const ar = data.active_rental;
                    const checkoutStatuses = ['aktif', 'menunggu_akhiri_scan', 'menunggu_akhiri_password'];
                    const isCheckoutPhase = checkoutStatuses.includes(ar.status);

                    activeRentalState.status = ar.status;
                    activeRentalState.isCheckoutPhase = isCheckoutPhase;
                    activeRentalState.espOnline = Boolean(ar.esp_online);

                    if (ar.tariff) {
                        activeRentalState.hasStarted = true;
                        activeRentalState.elapsedSeconds = Number(ar.tariff.seconds);
                    }

                    const statusBadge = document.getElementById('active-status-badge');
                    if (statusBadge) {
                        statusBadge.className = 'status-badge status-' + ar.status;
                        statusBadge.textContent = ar.status.replace(/_/g, ' ').toUpperCase();
                    }

                    const offlineAlert = document.getElementById('esp-offline-rental-alert');
                    if (offlineAlert) {
                        offlineAlert.style.display = (isCheckoutPhase && !ar.esp_online) ? 'flex' : 'none';
                    }

                    const actionContainer = document.getElementById('active-action-container');
                    if (actionContainer) {
                        if (isCheckoutPhase) {
                            if (ar.esp_online) {
                                const label = ar.status === 'aktif' ? 'Check-Out / Ambil Barang' : 'Lanjutkan Check-Out (2FA)';
                                actionContainer.innerHTML = `<a href="akhiri_sewa.php?id=${ar.id}" class="btn btn-danger">${label}</a>`;
                            } else {
                                actionContainer.innerHTML = '<button type="button" class="btn btn-secondary" disabled title="Perangkat ESP32 sedang terputus">⏸️ ESP32 Terputus (Waktu Dijeda)</button>';
                            }
                        } else {
                            actionContainer.innerHTML = `<a href="sewa.php?id=${ar.id}" class="btn btn-primary">Lanjutkan Proses Check-In (2FA)</a>`;
                        }
                    }

                    renderLiveTimer();
                } else if (!data.active_rental && activeRentalState) {
                    // Sesi selesai di tab lain / perangkat lain
                    window.location.reload();
                }
            })
            .catch(err => console.error('Polling status gagal:', err));
    }

    setInterval(pollDashboardStatus, 2000);
})();
</script>

</body>
</html>
