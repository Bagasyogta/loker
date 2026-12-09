<?php
/**
 * REST API: api/check_status.php
 * Digunakan oleh:
 * 1. Web browser: mode=user_polling&peminjaman_id=X (Cek status sewa real-time)
 * 2. Mikrokontroler ESP32: mode=esp32 (Polling instruksi buka solenoid lock)
 */
require_once __DIR__ . '/../config/database.php';

$mode = $_GET['mode'] ?? 'esp32';
$db = getDbConnection();

if ($mode === 'user_polling') {
    $peminjamanId = intval($_GET['peminjaman_id'] ?? 0);
    $stmt = $db->prepare("
        SELECT p.id, p.status, p.door_unlock_trigger, p.rent_start, p.paused_seconds, p.password_deadline, l.last_seen 
        FROM peminjaman p 
        JOIN loker l ON p.id_loker = l.id 
        WHERE p.id = ?
    ");
    $stmt->execute([$peminjamanId]);
    $rent = $stmt->fetch();

    if (!$rent) {
        jsonResponse(['status' => 'not_found'], 404);
    }

    $espOnline = isEspOnline($rent['last_seen']);
    $tariff = !empty($rent['rent_start'])
        ? calculateParkingTariff($rent['rent_start'], null, $rent['paused_seconds'] ?? 0, $rent['last_seen'], $espOnline)
        : null;

    jsonResponse([
        'status' => $rent['status'],
        'door_unlock_trigger' => (int)$rent['door_unlock_trigger'],
        'esp_online' => $espOnline,
        'tariff' => $tariff,
        'server_time' => date('d M Y, H:i:s')
    ]);
}

// Mode Polling Real-Time Dashboard Web
if ($mode === 'dashboard_status') {
    $stmtLoker = $db->query("SELECT * FROM loker ORDER BY no_loker ASC");
    $lockersRaw = $stmtLoker->fetchAll();

    $lockersData = [];
    foreach ($lockersRaw as $l) {
        $online = isEspOnline($l['last_seen']);
        $lockersData[] = [
            'id' => (int)$l['id'],
            'no_loker' => (int)$l['no_loker'],
            'status' => $l['status'],
            'esp_online' => $online
        ];
    }

    $activeData = null;
    if (isLoggedIn()) {
        $stmtActive = $db->prepare("
            SELECT p.*, l.no_loker, l.last_seen 
            FROM peminjaman p 
            JOIN loker l ON p.id_loker = l.id 
            WHERE p.id_user = ? AND p.status IN ('menunggu_scan', 'menunggu_password', 'aktif', 'menunggu_akhiri_scan', 'menunggu_akhiri_password')
            ORDER BY p.id DESC LIMIT 1
        ");
        $stmtActive->execute([$_SESSION['user_id']]);
        $active = $stmtActive->fetch();

        if ($active) {
            $espOnline = isEspOnline($active['last_seen']);
            $tariff = !empty($active['rent_start'])
                ? calculateParkingTariff($active['rent_start'], null, $active['paused_seconds'] ?? 0, $active['last_seen'], $espOnline)
                : null;
            $activeData = [
                'id' => (int)$active['id'],
                'id_loker' => (int)$active['id_loker'],
                'no_loker' => (int)$active['no_loker'],
                'status' => $active['status'],
                'esp_online' => $espOnline,
                'tariff' => $tariff
            ];
        }
    }

    jsonResponse([
        'status' => 'success',
        'lockers' => $lockersData,
        'active_rental' => $activeData,
        'hourly_rate' => DEFAULT_HOURLY_RATE
    ]);
}

// Mode Mikrokontroler ESP32 Utama
if ($mode === 'esp32') {
    // Jika ESP32 baru tersambung kembali setelah terputus (> 10 detik),
    // tambahkan durasi terputus ke paused_seconds agar waktu sewa tidak ikut berjalan saat offline
    $db->beginTransaction();
    try {
        $stmtLockers = $db->query("SELECT id, last_seen FROM loker FOR UPDATE");
        $allLockers = $stmtLockers->fetchAll();
        $nowTs = time();

        foreach ($allLockers as $lk) {
            if (!empty($lk['last_seen'])) {
                $lastTs = strtotime($lk['last_seen']);
                $gap = $nowTs - $lastTs;
                if ($gap > 10) {
                    $stmtPause = $db->prepare("
                        UPDATE peminjaman 
                        SET paused_seconds = paused_seconds + LEAST(?, GREATEST(0, TIMESTAMPDIFF(SECOND, rent_start, NOW()) - paused_seconds))
                        WHERE id_loker = ? 
                          AND rent_start IS NOT NULL 
                          AND status IN ('aktif', 'menunggu_akhiri_scan', 'menunggu_akhiri_password')
                    ");
                    $stmtPause->execute([$gap, $lk['id']]);
                }
            }
        }

        // Perbarui waktu aktif ESP32 (Heartbeat status koneksi)
        $db->exec("UPDATE loker SET last_seen = NOW()");
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $db->exec("UPDATE loker SET last_seen = NOW()");
    }

    // Cari apakah ada peminjaman dengan trigger buka solenoid aktif
    $stmt = $db->query("
        SELECT p.id, p.id_loker, p.status, l.no_loker 
        FROM peminjaman p 
        JOIN loker l ON p.id_loker = l.id 
        WHERE p.door_unlock_trigger = 1 
        ORDER BY p.id DESC LIMIT 1
    ");
    $trigger = $stmt->fetch();

    if ($trigger) {
        // Reset trigger agar solenoid tidak terbuka berulang
        $stmtReset = $db->prepare("UPDATE peminjaman SET door_unlock_trigger = 0 WHERE id = ?");
        $stmtReset->execute([$trigger['id']]);

        jsonResponse([
            'status' => 'success',
            'command' => 'unlock',
            'locker_no' => (int)$trigger['no_loker'],
            'duration_sec' => 5, // Durasi solenoid terbuka
            'lcd_line1' => 'Akses Diterima!',
            'lcd_line2' => 'Loker ' . $trigger['no_loker'] . ' Terbuka'
        ]);
    } else {
        // Tidak ada perintah pembukaan pintu, status standby
        jsonResponse([
            'status' => 'idle',
            'command' => 'none',
            'lcd_line1' => 'Smart Locker IoT',
            'lcd_line2' => 'Siap Digunakan'
        ]);
    }
}

jsonResponse(['status' => 'invalid_mode'], 400);
