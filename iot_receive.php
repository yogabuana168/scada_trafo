<?php
// Aktifkan error log untuk debug (matikan di produksi)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Header untuk JSON
header("Content-Type: application/json");

// Validasi token sederhana
$token = $_GET['token'] ?? '';
if ($token !== '12345678') {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Invalid token"]);
    exit;
}

// Ambil body JSON
$input = file_get_contents("php://input");
$data = json_decode($input, true);

// --- Cek field ID (bukan device_id) ---
if (!$data || !isset($data['ID'])) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Invalid data format"]);
    exit;
}

// Koneksi ke Redis via socket
try {
    $redis = new Redis();
    $redis->connect('/home/fixcom/redis.sock');
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Redis connection failed"]);
    exit;
}

// Push ke queue Redis
$redis->lPush("iot_queue", json_encode($data));

// Kirim respon sukses
echo json_encode(["status" => "ok", "message" => "Data queued"]);
