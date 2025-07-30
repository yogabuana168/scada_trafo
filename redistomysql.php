<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Konfigurasi
define('MAX_ITERATIONS', 100); // Batasi jumlah iterasi
define('REDIS_SOCKET', '/home/fixcom/redis.sock');
define('DB_CONFIG', [
    'host' => 'localhost',
    'user' => 'fixcom_yoga',
    'pass' => 'Banjarmasin8901',
    'name' => 'fixcom_scada'
]);

// Fungsi untuk koneksi Redis dengan retry
function connectRedis() {
    try {
        $redis = new Redis();
        if (!$redis->connect(REDIS_SOCKET)) {
            throw new Exception("Gagal terkoneksi ke Redis socket");
        }
        echo "[OK] Terkoneksi ke Redis<br>";
        return $redis;
    } catch (Exception $e) {
        die("[ERROR] Redis: " . $e->getMessage() . "<br>");
    }
}

// Fungsi untuk koneksi MySQL dengan error handling
function connectMySQL() {
    try {
        $mysqli = new mysqli(
            DB_CONFIG['host'],
            DB_CONFIG['user'],
            DB_CONFIG['pass'],
            DB_CONFIG['name']
        );
        
        if ($mysqli->connect_errno) {
            throw new Exception($mysqli->connect_error);
        }
        
        echo "[OK] Terkoneksi ke MySQL<br>";
        $mysqli->set_charset("utf8mb4");
        return $mysqli;
    } catch (Exception $e) {
        die("[ERROR] MySQL: " . $e->getMessage() . "<br>");
    }
}

// Main Process
try {
    // Koneksi ke database
    $redis = connectRedis();
    $mysqli = connectMySQL();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    // Mulai transaksi untuk batch processing
    $mysqli->begin_transaction();
    $successCount = 0;
    $errorCount = 0;

    for ($i = 0; $i < MAX_ITERATIONS; $i++) {
        $json = $redis->lPop('iot_queue');
        if (!$json) {
            echo "Queue kosong atau selesai.<br>";
            break;
        }

        // Decode dan validasi data JSON
        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            echo "[ERROR] Data JSON tidak valid: " . json_last_error_msg() . "<br>";
            $errorCount++;
            continue;
        }

        // Debug data
        echo "<b>Item $i:</b><pre>" . htmlspecialchars(print_r($data, true)) . "</pre>";

        // Set default value jika field kosong
        $data['Keterangan'] = $data['Keterangan'] ?? '';
        
        // Cari trafo_id dengan prepared statement
        $trafo_id = null;
        $stmt = $mysqli->prepare("SELECT id FROM trafo WHERE nama_trafo=? LIMIT 1");
        $stmt->bind_param("s", $data['ID']);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($row = $result->fetch_assoc()) {
            $trafo_id = $row['id'];
        }
        $stmt->close();

        if (!$trafo_id) {
            echo "[ERROR] Tidak ditemukan trafo_id untuk nama_trafo: " . htmlspecialchars($data['ID']) . "<br>";
            $errorCount++;
            continue;
        }

        // Persiapkan data untuk insert
        $insertData = [
            'trafo_id' => $trafo_id,
            'latitude' => $data['Lat'] ?? null,
            'longitude' => $data['Lon'] ?? null,
            'sat' => $data['Sat'] ?? null,
            'arus_r' => $data['R'] ?? null,
            'arus_s' => $data['S'] ?? null,
            'arus_t' => $data['T'] ?? null,
            'sw520' => $data['SW520'] ?? null,
            'utc_time' => $data['UTC'] ?? null,
            'wita_time' => $data['WITA'] ?? null,
            'keterangan' => $data['Keterangan']
        ];

        // Debug data sebelum insert
        echo "[DEBUG] Insert ke MySQL:<br><pre>" . htmlspecialchars(print_r($insertData, true)) . "</pre>";

        // Gunakan backtick untuk kolom yang mungkin reserved word
        $stmt = $mysqli->prepare(
            "INSERT INTO arus_monitoring 
            (trafo_id, latitude, longitude, sat, arus_r, arus_s, arus_t, sw520, `utc_time`, `wita_time`, keterangan)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $stmt->bind_param(
            "iddddddssss",
            $insertData['trafo_id'],
            $insertData['latitude'],
            $insertData['longitude'],
            $insertData['sat'],
            $insertData['arus_r'],
            $insertData['arus_s'],
            $insertData['arus_t'],
            $insertData['sw520'],
            $insertData['utc_time'],
            $insertData['wita_time'],
            $insertData['keterangan']
        );

        if ($stmt->execute()) {
            $successCount++;
            echo "[OK] Data berhasil di-insert ke MySQL.<br>";
        } else {
            $errorCount++;
            echo "[ERROR] MySQL: " . $stmt->error . "<br>";
        }
        $stmt->close();
    }

    // Commit transaksi jika semua berhasil
    $mysqli->commit();
    echo "[SUMMARY] Proses selesai. Berhasil: $successCount, Gagal: $errorCount<br>";

} catch (Exception $e) {
    // Rollback jika ada error
    if (isset($mysqli)) {
        $mysqli->rollback();
    }
    echo "[FATAL ERROR] " . $e->getMessage() . "<br>";
} finally {
    // Tutup koneksi
    if (isset($redis)) $redis->close();
    if (isset($mysqli)) $mysqli->close();
}
