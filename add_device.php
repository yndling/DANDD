<?php
require __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$name = post_str('name', 50);
$ip = post_str('IP_address', 15);
$fw = post_str('fw', 20);
$switch_count = post_int('switch_count');
$power = post_float('power');
$status = post_str('status', 2);

if ($name === '' || $ip === '' || $fw === '' || $switch_count <= 0 || $status === '') {
    error_redirect('Please fill out all required device fields.');
}
if (!is_valid_ip($ip)) {
    error_redirect('Invalid IP address.');
}
if (!in_array($switch_count, [1, 2, 4], true)) {
    error_redirect('Switch count must be 1, 2, or 4.');
}
if (!in_array($status, ['ON', 'OF'], true)) {
    error_redirect('Status must be ON or OF.');
}

try {
    $stmt = $conn->prepare('INSERT INTO PLCdevices (name, IP_address, fw, switch_count, power, status) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('sssids', $name, $ip, $fw, $switch_count, $power, $status);
    $stmt->execute();
} catch (mysqli_sql_exception $e) {
    error_redirect('Failed to add device (maybe duplicate IP).');
}

ok_redirect('Device added.');
