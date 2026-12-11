<?php
/**
 * Konfigurasi Database dan Utilitas Sistem Smart Locker
 * Sesuai Perancangan Bab 3 Proposal Smart Locker IoT
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Samakan zona waktu PHP ke WIB (Asia/Jakarta) agar sinkron dengan MySQL NOW()
date_default_timezone_set('Asia/Jakarta');

// Konfigurasi Database MySQL
define('DB_HOST', '192.168.2.2');
define('DB_USER', 'web');
define('DB_PASS', '');
define('DB_NAME', 'smart_locker');
define('DB_PORT', 3306);

// Tarif Sewa Dasar (Rp per jam)
define('DEFAULT_HOURLY_RATE', 5000);

// Batas waktu penginputan password 2FA setelah scan QR (detik)
define('TWO_FA_PASSWORD_TIMEOUT', 20);

/**
 * Mendapatkan koneksi PDO ke MySQL / MariaDB
 * Otomatis membuat database dan tabel jika belum ada di server
 * @return PDO
 */
function getDbConnection() {
    static $pdo = null;
    if ($pdo === null) {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ];

        $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            // Jika database belum ada, coba buat database smart_locker secara otomatis
            try {
                $dsnServer = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";charset=utf8mb4";
                $tempPdo = new PDO($dsnServer, DB_USER, DB_PASS, $options);
                $tempPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
                $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            } catch (PDOException $e2) {
                die("Koneksi Database Gagal: " . $e->getMessage() . "<br>Pastikan MariaDB aktif dan user '" . DB_USER . "' diizinkan mengakses dari container.");
            }
        }

        // Samakan time_zone sesi MySQL dengan PHP (+07:00 WIB)
        try {
            $pdo->exec("SET time_zone = '+07:00'");
        } catch (Exception $ignored) {}

        // Cek dan buat otomatis tabel jika belum ada
        initDatabaseIfNeeded($pdo);
    }
    return $pdo;
}

/**
 * Otomatis membuat tabel dan data awal dari database.sql jika tabel belum ada
 */
function initDatabaseIfNeeded($pdo) {
    try {
        $check = $pdo->query("SHOW TABLES LIKE 'users'");
        if ($check->rowCount() === 0) {
            $sqlFile = __DIR__ . '/../database.sql';
            if (file_exists($sqlFile)) {
                $sqlContent = file_get_contents($sqlFile);
                try {
                    $pdo->exec($sqlContent);
                } catch (Exception $ex) {
                    // Jika multi-statement gagal, jalankan baris per baris
                    $queries = explode(';', $sqlContent);
                    foreach ($queries as $q) {
                        $q = trim($q);
                        if (!empty($q)) {
                            try { $pdo->exec($q); } catch (Exception $ignored) {}
                        }
                    }
                }
            }
        }

        // Pastikan kolom last_seen & lcd_alert ada di tabel loker (Heartbeat & Notifikasi LCD ESP32)
        try {
            $colCheck = $pdo->query("SHOW COLUMNS FROM loker LIKE 'last_seen'");
            if ($colCheck->rowCount() === 0) {
                $pdo->exec("ALTER TABLE loker ADD COLUMN last_seen DATETIME NULL DEFAULT NULL");
            }
            $colAlert1 = $pdo->query("SHOW COLUMNS FROM loker LIKE 'lcd_alert_line1'");
            if ($colAlert1->rowCount() === 0) {
                $pdo->exec("ALTER TABLE loker ADD COLUMN lcd_alert_line1 VARCHAR(32) NULL DEFAULT NULL");
            }
            $colAlert2 = $pdo->query("SHOW COLUMNS FROM loker LIKE 'lcd_alert_line2'");
            if ($colAlert2->rowCount() === 0) {
                $pdo->exec("ALTER TABLE loker ADD COLUMN lcd_alert_line2 VARCHAR(32) NULL DEFAULT NULL");
            }
        } catch (Exception $e) {}

        // Pastikan kolom paused_seconds ada di tabel peminjaman (Jeda waktu saat ESP32 offline)
        try {
            $colPause = $pdo->query("SHOW COLUMNS FROM peminjaman LIKE 'paused_seconds'");
            if ($colPause->rowCount() === 0) {
                $pdo->exec("ALTER TABLE peminjaman ADD COLUMN paused_seconds INT NOT NULL DEFAULT 0");
            }
        } catch (Exception $e) {}

        // Pastikan kolom password_deadline ada di tabel peminjaman (Batas waktu 20 detik 2FA)
        try {
            $colDeadline = $pdo->query("SHOW COLUMNS FROM peminjaman LIKE 'password_deadline'");
            if ($colDeadline->rowCount() === 0) {
                $pdo->exec("ALTER TABLE peminjaman ADD COLUMN password_deadline DATETIME NULL DEFAULT NULL");
            }
        } catch (Exception $e) {}
    } catch (Exception $e) {
        // Abaikan jika ada permission error non-fatal
    }
}

/**
 * Cek apakah user telah login
 * @return bool
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

/**
 * Dapatkan data user yang sedang login
 * @return array|null
 */
function getLoggedInUser() {
    if (!isLoggedIn()) return null;
    $db = getDbConnection();
    $stmt = $db->prepare("SELECT id, username, email, telepon, saldo, dibuat FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch();
}

/**
 * Memastikan halaman hanya bisa diakses oleh user yang login
 */
function requireLogin() {
    if (!isLoggedIn()) {
        header("Location: login.php");
        exit;
    }
}

/**
 * Format mata uang Rupiah
 */
function formatRupiah($angka) {
    return 'Rp ' . number_format($angka, 0, ',', '.');
}

/**
 * Cek apakah perangkat ESP32 sedang terkoneksi (heartbeat <= 10 detik)
 */
function isEspOnline($lastSeen, $timeoutSeconds = 10) {
    if (empty($lastSeen)) {
        return false;
    }
    $lastTs = strtotime($lastSeen);
    if ($lastTs === false) {
        return false;
    }
    return (time() - $lastTs) <= $timeoutSeconds;
}

/**
 * Menghitung tarif loker berbasis waktu per jam (sistem tarif seperti parkir)
 * Dihitung setelah check-in, jam pertama Rp 5.000, setiap kelebihan jam bertambah Rp 5.000.
 * Jika ESP32 terputus saat penyewaan berjalan, perhitungan waktu dibekukan di last_seen.
 */
function calculateParkingTariff($rentStart, $rentEnd = null, $pausedSeconds = 0, $lastSeen = null, $isEspOnline = true) {
    if (empty($rentStart)) {
        return [
            'seconds' => 0,
            'hours' => 1,
            'fee' => DEFAULT_HOURLY_RATE,
            'duration_text' => '0 Detik',
            'clock_text' => '00:00:00',
            'is_paused' => false
        ];
    }

    $startTime = strtotime($rentStart);
    $isPaused = false;

    if ($rentEnd !== null) {
        $endTime = strtotime($rentEnd);
    } elseif (!$isEspOnline && !empty($lastSeen)) {
        $endTime = strtotime($lastSeen);
        $isPaused = true;
    } else {
        $endTime = time();
    }

    $diffSeconds = max(0, ($endTime - $startTime) - max(0, (int)$pausedSeconds));

    // Sistem parkir: Minimal 1 jam, setiap masuk jam berikutnya dihitung +1 jam
    $hours = max(1, (int)ceil($diffSeconds / 3600.0));
    $fee = $hours * DEFAULT_HOURLY_RATE;

    $h = floor($diffSeconds / 3600);
    $m = floor(($diffSeconds % 3600) / 60);
    $s = $diffSeconds % 60;

    if ($h > 0) {
        $durationText = "{$h} Jam {$m} Menit {$s} Detik";
    } elseif ($m > 0) {
        $durationText = "{$m} Menit {$s} Detik";
    } else {
        $durationText = "{$s} Detik";
    }

    $clockText = sprintf('%02d:%02d:%02d', $h, $m, $s);

    return [
        'seconds' => $diffSeconds,
        'hours' => $hours,
        'fee' => $fee,
        'duration_text' => $durationText,
        'clock_text' => $clockText,
        'is_paused' => $isPaused
    ];
}

/**
 * Simpan pesan alert 16x2 sementara untuk ditampilkan di LCD ESP32 pada polling berikutnya
 */
function setLockerLcdAlert($pdo, $lokerId, $line1, $line2) {
    try {
        if ($lokerId) {
            $stmt = $pdo->prepare("UPDATE loker SET lcd_alert_line1 = ?, lcd_alert_line2 = ? WHERE id = ?");
            $stmt->execute([substr($line1, 0, 16), substr($line2, 0, 16), $lokerId]);
        } else {
            $stmt = $pdo->prepare("UPDATE loker SET lcd_alert_line1 = ?, lcd_alert_line2 = ?");
            $stmt->execute([substr($line1, 0, 16), substr($line2, 0, 16)]);
        }
    } catch (Exception $e) {}
}

/**
 * Reset sesi 2FA ke tahap awal ketika waktu input password 20 detik habis:
 * - Check-In ('sewa'): dibatalkan agar user kembali ke ketersediaan unit loker
 * - Check-Out ('akhiri'): dikembalikan ke status 'aktif' agar user klik Check-Out & scan QR ulang
 */
function handle2FaPasswordTimeout($pdo, $peminjamanId, $qrId, $tipe, $lokerId = null, $setSessionFlash = true) {
    $nextStatus = ($tipe === 'sewa') ? 'dibatalkan' : 'aktif';
    $hasilLog   = ($tipe === 'sewa') ? 'gagal_timeout_2fa_checkin' : 'gagal_timeout_2fa_checkout';

    $stmtExpireQr = $pdo->prepare("UPDATE qr_code SET status = 'kadaluarsa' WHERE id_peminjaman = ? AND tipe = ? AND status = 'aktif'");
    $stmtExpireQr->execute([$peminjamanId, $tipe]);

    $stmtReset = $pdo->prepare("UPDATE peminjaman SET status = ?, password_deadline = NULL WHERE id = ?");
    $stmtReset->execute([$nextStatus, $peminjamanId]);

    if ($lokerId === null) {
        $stmtGetLoker = $pdo->prepare("SELECT id_loker FROM peminjaman WHERE id = ?");
        $stmtGetLoker->execute([$peminjamanId]);
        $rowLoker = $stmtGetLoker->fetch();
        $lokerId = $rowLoker['id_loker'] ?? null;
    }

    setLockerLcdAlert($pdo, $lokerId, 'Waktu 2FA Habis!', 'Scan QR Ulang');

    $stmtLog = $pdo->prepare("
        INSERT INTO akses (id_peminjaman, id_qr, qr_valid, password_valid, hasil, waktu) 
        VALUES (?, ?, 1, 0, ?, NOW())
    ");
    $stmtLog->execute([$peminjamanId, $qrId, $hasilLog]);

    if ($setSessionFlash) {
        if ($tipe === 'sewa') {
            $_SESSION['flash_error'] = 'Waktu penginputan password 2FA (' . TWO_FA_PASSWORD_TIMEOUT . ' detik) telah habis! Sesi check-in dibatalkan, silakan pilih unit loker dan lakukan scan QR ulang.';
        } else {
            $_SESSION['flash_error'] = 'Waktu penginputan password 2FA (' . TWO_FA_PASSWORD_TIMEOUT . ' detik) telah habis! Silakan klik Check-Out dan lakukan scan QR ulang.';
        }
    }
}

/**
 * Bersihkan otomatis sesi 2FA yang melewati batas waktu 20 detik di server
 */
function processExpired2FaSessions($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, id_loker, status 
            FROM peminjaman 
            WHERE status IN ('menunggu_password', 'menunggu_akhiri_password') 
              AND password_deadline IS NOT NULL 
              AND password_deadline <= NOW()
        ");
        $expiredRows = $stmt->fetchAll();

        foreach ($expiredRows as $row) {
            $tipe = ($row['status'] === 'menunggu_password') ? 'sewa' : 'akhiri';
            $stmtQr = $pdo->prepare("SELECT id FROM qr_code WHERE id_peminjaman = ? AND tipe = ? ORDER BY id DESC LIMIT 1");
            $stmtQr->execute([$row['id'], $tipe]);
            $qr = $stmtQr->fetch();

            handle2FaPasswordTimeout($pdo, $row['id'], $qr['id'] ?? null, $tipe, $row['id_loker'], false);
        }
    } catch (Exception $e) {}
}

/**
 * Response JSON standar untuk API
 */
function jsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/**
 * Menghitung estimasi intensitas cahaya (Lux) dari nilai ADC sensor LDR
 * Berdasarkan Tabel 2.1 Kategori Intensitas Cahaya (Bab 2 & Bab 3)
 */
function classifyLdrLux($adcValue) {
    // ESP32 ADC: 0 - 4095 (12-bit)
    // Sensor LDR pull-up module: nilai analog makin kecil = makin terang (atau sebaliknya tergantung wiring)
    // Estimasi regresi linier / logaritmik sederhana untuk simulasi pengujian
    $lux = max(1.0, round((4095 - $adcValue) / 4.0, 2));

    if ($lux < 15) {
        $kategori = 'Gelap';
    } elseif ($lux <= 100) {
        $kategori = 'Redup';
    } elseif ($lux <= 300) {
        $kategori = 'Standar';
    } elseif ($lux <= 750) {
        $kategori = 'Terang';
    } else {
        $kategori = 'Sangat Terang';
    }

    return [
        'lux' => $lux,
        'kategori' => $kategori
    ];
}
