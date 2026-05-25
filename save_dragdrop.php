<?php
require __DIR__ . '/db.php';
require __DIR__ . '/plc_control.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Invalid request method'], 405);
}

$action = $_POST['action'] ?? '';
if (!is_string($action) || $action === '') {
    json_response(['ok' => false, 'error' => 'Missing action'], 400);
}

function get_plc_limits(mysqli $conn, string $plcIp): array {
    $stmt = $conn->prepare('SELECT switch_count FROM PLCdevices WHERE IP_address = ?');
    $stmt->bind_param('s', $plcIp);
    $stmt->execute();
    $rows = db_fetch_all($stmt);
    if (!$rows) {
        return ['ok' => false, 'error' => 'PLC not found'];
    }

    $switch_count = (int)$rows[0]['switch_count'];
    return ['ok' => true, 'switch_count' => $switch_count, 'maxRooms' => $switch_count];
}

function plc_counts(mysqli $conn, string $plcIp): array {
    $stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM roomdeployment WHERE ipaddress = ?');
    $stmt->bind_param('s', $plcIp);
    $stmt->execute();
    $roomCount = (int)db_fetch_all($stmt)[0]['cnt'];

    $stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM PLCdeployment pd JOIN roomdeployment rd ON rd.room_id = pd.room_id WHERE rd.ipaddress = ?');
    $stmt->bind_param('s', $plcIp);
    $stmt->execute();
    $applianceCount = (int)db_fetch_all($stmt)[0]['cnt'];

    return ['rooms' => $roomCount, 'appliances' => $applianceCount];
}

function validate_switch_rules_for_appliance_drop(mysqli $conn, int $room_id, int $appliance_deployment_id): array {
    // Appliances are unlimited per room/PLC (no switch-count enforcement).
    // Keep room-related switch rules enforced elsewhere.
    return ['ok' => true];
}

if ($action === 'assign_room_to_device') {
    $room_id = (int)($_POST['room_id'] ?? 0);
    $plc_ip = (string)($_POST['plc_ip'] ?? '');

    if ($room_id <= 0 || !is_valid_ip($plc_ip)) {
        json_response(['ok' => false, 'error' => 'Invalid room or PLC IP'], 400);
    }

    $limits = get_plc_limits($conn, $plc_ip);
    if (!$limits['ok']) {
        json_response(['ok' => false, 'error' => $limits['error']], 400);
    }

    // Current PLC of this room (for counts adjustments)
    $stmt = $conn->prepare('SELECT ipaddress FROM roomdeployment WHERE room_id = ?');
    $stmt->bind_param('i', $room_id);
    $stmt->execute();
    $roomRows = db_fetch_all($stmt);
    if (!$roomRows) {
        json_response(['ok' => false, 'error' => 'Room not found'], 404);
    }

    // Room count check (excluding this room if it already belongs to same PLC)
    $stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM roomdeployment WHERE ipaddress = ? AND room_id <> ?');
    $stmt->bind_param('si', $plc_ip, $room_id);
    $stmt->execute();
    $roomsExcluding = (int)db_fetch_all($stmt)[0]['cnt'];
    if ($roomsExcluding + 1 > (int)$limits['maxRooms']) {
        json_response(['ok' => false, 'error' => 'Switch rule: PLC max rooms is ' . $limits['maxRooms']], 400);
    }

    $stmt = $conn->prepare('UPDATE roomdeployment SET ipaddress = ? WHERE room_id = ?');
    $stmt->bind_param('si', $plc_ip, $room_id);
    $stmt->execute();

    json_response(['ok' => true]);
}

if ($action === 'assign_appliance_to_room') {
    $deployment_id = (int)($_POST['deployment_id'] ?? 0);
    $room_id = (int)($_POST['room_id'] ?? 0);

    if ($deployment_id <= 0 || $room_id <= 0) {
        json_response(['ok' => false, 'error' => 'Invalid appliance or room'], 400);
    }

    $stmt = $conn->prepare('UPDATE PLCdeployment SET room_id = ? WHERE deployment_id = ?');
    $stmt->bind_param('ii', $room_id, $deployment_id);
    $stmt->execute();

    json_response(['ok' => true]);
}

if ($action === 'toggle_appliance') {
    $deployment_id = (int)($_POST['deployment_id'] ?? 0);
    if ($deployment_id <= 0) {
        json_response(['ok' => false, 'error' => 'Invalid appliance'], 400);
    }

    $stmt = $conn->prepare('SELECT status FROM PLCdeployment WHERE deployment_id = ?');
    $stmt->bind_param('i', $deployment_id);
    $stmt->execute();
    $rows = db_fetch_all($stmt);
    if (!$rows) {
        json_response(['ok' => false, 'error' => 'Appliance not found'], 404);
    }

    $current = plc_normalize_appliance_status((string)$rows[0]['status']);
    $next = $current === 'ON' ? 'OF' : 'ON';

    if (!plc_set_deployment_status($conn, $deployment_id, $next, true)) {
        json_response(['ok' => false, 'error' => 'Appliance not found'], 404);
    }

    json_response(['ok' => true, 'status' => plc_normalize_appliance_status($next)]);
}

if ($action === 'set_appliance_status') {
    $deployment_id = (int)($_POST['deployment_id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    $status = strtoupper(trim($status));

    if ($deployment_id <= 0) {
        json_response(['ok' => false, 'error' => 'Invalid appliance'], 400);
    }
    if ($status !== 'ON' && $status !== 'OFF' && $status !== 'OF') {
        json_response(['ok' => false, 'error' => 'Invalid status'], 400);
    }

    if (!plc_set_deployment_status($conn, $deployment_id, $status, true)) {
        json_response(['ok' => false, 'error' => 'Appliance not found'], 404);
    }

    $stored = plc_normalize_appliance_status($status);
    json_response(['ok' => true, 'status' => $stored]);
}

if ($action === 'list_appliance_statuses') {
    $plcIp = trim((string)($_POST['plc_ip'] ?? ''));
    if ($plcIp === '' || !is_valid_ip($plcIp)) {
        json_response(['ok' => false, 'error' => 'Invalid PLC IP'], 400);
    }

    json_response([
        'ok' => true,
        'statuses' => plc_list_appliance_statuses($conn, $plcIp),
    ]);
}

if ($action === 'update_appliance_details') {
    $deployment_id = (int)($_POST['deployment_id'] ?? 0);
    $appliance_id = (int)($_POST['appliance_id'] ?? 0);
    $brand = (string)($_POST['brand'] ?? '');
    $ipaddress = (string)($_POST['ipaddress'] ?? '');
    $power = (float)($_POST['power'] ?? 0);
    $hp = (float)($_POST['hp'] ?? 0);
    $current = (float)($_POST['current'] ?? 0);
    $status = (string)($_POST['status'] ?? '');

    $brand = trim($brand);
    if ($brand === '') $brand = '-';
    $ipaddress = trim($ipaddress);
    $status = strtoupper(trim($status));

    if ($deployment_id <= 0) {
        json_response(['ok' => false, 'error' => 'Invalid appliance'], 400);
    }
    if ($appliance_id <= 0) {
        json_response(['ok' => false, 'error' => 'Invalid appliance id'], 400);
    }
    if ($ipaddress !== '' && !is_valid_ip($ipaddress)) {
        json_response(['ok' => false, 'error' => 'Invalid IP address'], 400);
    }
    if ($status !== 'ON' && $status !== 'OF') {
        json_response(['ok' => false, 'error' => 'Invalid status'], 400);
    }
    if ($power < 0) $power = 0;
    if ($hp < 0) $hp = 0;
    if ($current < 0) $current = 0;

    $stmt = $conn->prepare('UPDATE PLCdeployment SET appliance_id = ?, brand = ?, ipaddress = ?, power = ?, hp = ?, current = ?, status = ? WHERE deployment_id = ?');
    $stmt->bind_param('issdddsi', $appliance_id, $brand, $ipaddress, $power, $hp, $current, $status, $deployment_id);
    $stmt->execute();

    json_response(['ok' => true]);
}

if ($action === 'delete_appliance') {
    $deployment_id = (int)($_POST['deployment_id'] ?? 0);
    if ($deployment_id <= 0) {
        json_response(['ok' => false, 'error' => 'Invalid appliance'], 400);
    }

    $stmt = $conn->prepare('DELETE FROM PLCdeployment WHERE deployment_id = ?');
    $stmt->bind_param('i', $deployment_id);
    $stmt->execute();

    json_response(['ok' => true]);
}

if ($action === 'create_room_from_palette') {
    $plc_ip = (string)($_POST['plc_ip'] ?? '');
    $room_name = (string)($_POST['room_name'] ?? '');
    $bldgno = (string)($_POST['bldgno'] ?? 'B1');

    if (!is_string($room_name)) {
        $room_name = '';
    }
    $room_name = trim($room_name);
    if ($room_name === '') {
        $room_name = 'ROOM-' . date('His');
    }
    if (strlen($room_name) > 20) {
        $room_name = substr($room_name, 0, 20);
    }
    if (!is_string($bldgno)) {
        $bldgno = 'B1';
    }
    $bldgno = trim($bldgno);
    if ($bldgno === '') {
        $bldgno = 'B1';
    }
    if (strlen($bldgno) > 20) {
        $bldgno = substr($bldgno, 0, 20);
    }

    if (!is_valid_ip($plc_ip)) {
        json_response(['ok' => false, 'error' => 'Invalid PLC IP'], 400);
    }

    $limits = get_plc_limits($conn, $plc_ip);
    if (!$limits['ok']) {
        json_response(['ok' => false, 'error' => $limits['error']], 400);
    }

    $counts = plc_counts($conn, $plc_ip);
    if ((int)$counts['rooms'] + 1 > (int)$limits['maxRooms']) {
        json_response(['ok' => false, 'error' => 'Switch rule: PLC max rooms is ' . $limits['maxRooms']], 400);
    }

    $stmt = $conn->prepare('INSERT INTO roomdeployment (roomnoname, bldgno, appliances, ipaddress) VALUES (?, ?, 0, ?)');
    $stmt->bind_param('sss', $room_name, $bldgno, $plc_ip);
    $stmt->execute();

    json_response(['ok' => true, 'room_id' => $conn->insert_id]);
}

if ($action === 'create_appliance_from_palette') {
    $room_id = (int)($_POST['room_id'] ?? 0);
    $kind = (string)($_POST['kind'] ?? '');

    if ($room_id <= 0) {
        json_response(['ok' => false, 'error' => 'Invalid room'], 400);
    }
    if (!is_string($kind)) {
        $kind = '';
    }
    $kind = strtoupper(trim($kind));

    $allowed = ['AIRCON', 'FAN', 'LIGHT'];
    if (!in_array($kind, $allowed, true)) {
        json_response(['ok' => false, 'error' => 'Invalid appliance kind'], 400);
    }

    $stmt = $conn->prepare('SELECT IFNULL(MAX(appliance_id), 0) AS mx FROM PLCdeployment');
    $stmt->execute();
    $mx = (int)db_fetch_all($stmt)[0]['mx'];
    $nextId = $mx + 1;

    $appliance_name = $kind;
    $brand = '-';
    $power = 0.0;
    $hp = 0.0;
    $current = 0.0;
    $status = 'ON';
    $ipaddress = null;

    $stmt = $conn->prepare('INSERT INTO PLCdeployment (room_id, appliance_name, appliance_id, brand, ipaddress, power, hp, current, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('isissddds', $room_id, $appliance_name, $nextId, $brand, $ipaddress, $power, $hp, $current, $status);
    $stmt->execute();

    json_response(['ok' => true, 'deployment_id' => $conn->insert_id, 'appliance_id' => $nextId]);
}

if ($action === 'check_ip_status') {
    $ips_json = (string)($_POST['ips_json'] ?? '');
    $ips = [];
    if ($ips_json !== '') {
        $decoded = json_decode($ips_json, true);
        if (is_array($decoded)) {
            $ips = $decoded;
        }
    }

    $clean = [];
    foreach ($ips as $ip) {
        if (!is_string($ip)) continue;
        $ip = trim($ip);
        if ($ip === '') continue;
        if (!is_valid_ip($ip)) continue;
        $clean[] = $ip;
        if (count($clean) >= 50) break;
    }

    $statuses = [];
    foreach ($clean as $ip) {
        $up = false;

        $connOk = @fsockopen($ip, 80, $errno, $errstr, 0.7);
        if ($connOk) {
            $up = true;
            fclose($connOk);
        } else {
            $connOk = @fsockopen($ip, 443, $errno, $errstr, 0.7);
            if ($connOk) {
                $up = true;
                fclose($connOk);
            }
        }

        $statuses[$ip] = $up;
    }

    json_response(['ok' => true, 'statuses' => $statuses]);
}

json_response(['ok' => false, 'error' => 'Unknown action'], 400);
