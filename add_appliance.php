<?php
require __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$room_id = post_int('room_id');
$appliance_name = post_str('appliance_name', 50);
$appliance_id = post_int('appliance_id');
$brand = post_str('brand', 50);
$ipaddress = post_str('ipaddress', 15);
$power = post_float('power');
$hp = post_float('hp');
$current = post_float('current');
$status = post_str('status', 2);

if ($room_id <= 0 || $appliance_name === '' || $appliance_id <= 0 || $status === '') {
    error_redirect('Please fill out all required appliance fields.');
}
if ($ipaddress !== '' && !is_valid_ip($ipaddress)) {
    error_redirect('Invalid IP address.');
}
if (!in_array($status, ['ON', 'OF'], true)) {
    error_redirect('Status must be ON or OF.');
}

$brand = trim($brand);
if ($brand === '') $brand = '-';

$stmt = $conn->prepare('SELECT room_id FROM roomdeployment WHERE room_id = ?');
$stmt->bind_param('i', $room_id);
$stmt->execute();
$room = db_fetch_all($stmt);
if (!$room) {
    error_redirect('Room not found.');
}

try {
    $stmt = $conn->prepare('INSERT INTO PLCdeployment (room_id, appliance_name, appliance_id, brand, ipaddress, power, hp, current, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('isissddds', $room_id, $appliance_name, $appliance_id, $brand, $ipaddress, $power, $hp, $current, $status);
    $stmt->execute();
} catch (mysqli_sql_exception $e) {
    error_redirect('Failed to add appliance.');
}

ok_redirect('Appliance added.');
