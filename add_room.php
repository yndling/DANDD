<?php
require __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$roomnoname = post_str('roomnoname', 20);
$bldgno = post_str('bldgno', 20);
$appliances = post_int('appliances');
$ipaddress = post_str('ipaddress', 15);

if ($roomnoname === '' || $bldgno === '' || $ipaddress === '') {
    error_redirect('Please fill out all required room fields.');
}
if (!is_valid_ip($ipaddress)) {
    error_redirect('Invalid PLC IP.');
}

$stmt = $conn->prepare('SELECT switch_count FROM PLCdevices WHERE IP_address = ?');
$stmt->bind_param('s', $ipaddress);
$stmt->execute();
$dev = db_fetch_all($stmt);
if (!$dev) {
    error_redirect('PLC device not found.');
}

$switch_count = (int)$dev[0]['switch_count'];

$stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM roomdeployment WHERE ipaddress = ?');
$stmt->bind_param('s', $ipaddress);
$stmt->execute();
$roomCount = (int)db_fetch_all($stmt)[0]['cnt'];

if ($roomCount + 1 > $switch_count) {
    error_redirect('Switch rule: PLC max rooms is ' . $switch_count);
}

if ($appliances < 0) $appliances = 0;

try {
    $stmt = $conn->prepare('INSERT INTO roomdeployment (roomnoname, bldgno, appliances, ipaddress) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('ssis', $roomnoname, $bldgno, $appliances, $ipaddress);
    $stmt->execute();
} catch (mysqli_sql_exception $e) {
    error_redirect('Failed to add room.');
}

ok_redirect('Room added.');
