<?php

function plc_normalize_appliance_status(string $status): string {
    return strtoupper(trim($status)) === 'ON' ? 'ON' : 'OF';
}

function plc_send_switch_command(string $plcIp, int $switchNo, string $targetStatus): bool {
    if ($plcIp === '' || !is_valid_ip($plcIp) || $switchNo <= 0) {
        return false;
    }

    $sw = (string)$switchNo;
    $st = strtoupper(trim($targetStatus)) === 'ON' ? 'ON' : 'OFF';
    $msg = null;
    if ($sw === '1' && $st === 'ON') {
        $msg = '11';
    } elseif ($sw === '1' && $st === 'OFF') {
        $msg = '21';
    } elseif ($sw === '2' && $st === 'ON') {
        $msg = '12';
    } elseif ($sw === '2' && $st === 'OFF') {
        $msg = '22';
    }

    if ($msg === null) {
        return false;
    }

    $fp = @fsockopen($plcIp, 6722, $errno, $errstr, 5);
    if (!$fp) {
        return false;
    }

    fwrite($fp, $msg);
    fwrite($fp, '00');
    fread($fp, 2);
    fclose($fp);

    return true;
}

function plc_customer_has_power_on(mysqli $conn, int $customerId): bool {
    foreach (plc_customer_deployments($conn, $customerId) as $deployment) {
        if (plc_normalize_appliance_status((string)($deployment['status'] ?? '')) === 'ON') {
            return true;
        }
    }

    return false;
}

function plc_customer_id_for_deployment(mysqli $conn, int $deploymentId): int {
    if ($deploymentId <= 0) {
        return 0;
    }

    $stmt = $conn->prepare(
        'SELECT ra.customer_id
         FROM erp_room_assignments ra
         JOIN PLCdeployment pd ON pd.room_id = ra.room_id
         WHERE pd.deployment_id = ? AND ra.active = 1
         LIMIT 1'
    );
    $stmt->bind_param('i', $deploymentId);
    $stmt->execute();
    $rows = db_fetch_all($stmt);

    return (int)($rows[0]['customer_id'] ?? 0);
}

function plc_sync_disconnection_notice_for_customer(mysqli $conn, int $customerId): void {
    if ($customerId <= 0) {
        return;
    }

    if (!plc_customer_has_power_on($conn, $customerId)) {
        $stmt = $conn->prepare(
            'UPDATE erp_disconnection_notices
             SET status = "DISCONNECTED", resolved_at = COALESCE(resolved_at, NOW())
             WHERE customer_id = ? AND status = "RECONNECTED"'
        );
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
    }
}

function plc_customer_deployments(mysqli $conn, int $customerId): array {
    if ($customerId <= 0) {
        return [];
    }

    $stmt = $conn->prepare(
        'SELECT pd.deployment_id, pd.appliance_id, pd.status, COALESCE(NULLIF(pd.ipaddress, ""), rd.ipaddress) AS plc_ip
         FROM PLCdeployment pd
         JOIN roomdeployment rd ON rd.room_id = pd.room_id
         JOIN erp_room_assignments ra ON ra.room_id = rd.room_id AND ra.active = 1
         WHERE ra.customer_id = ?'
    );
    $stmt->bind_param('i', $customerId);
    $stmt->execute();

    return db_fetch_all($stmt);
}

function plc_set_deployment_status(mysqli $conn, int $deploymentId, string $targetStatus, bool $sendHardware = true): bool {
    if ($deploymentId <= 0) {
        return false;
    }

    $storeStatus = plc_normalize_appliance_status($targetStatus);

    $stmt = $conn->prepare(
        'SELECT pd.deployment_id, pd.appliance_id, COALESCE(NULLIF(pd.ipaddress, ""), rd.ipaddress) AS plc_ip
         FROM PLCdeployment pd
         JOIN roomdeployment rd ON rd.room_id = pd.room_id
         WHERE pd.deployment_id = ?'
    );
    $stmt->bind_param('i', $deploymentId);
    $stmt->execute();
    $rows = db_fetch_all($stmt);
    if (!$rows) {
        return false;
    }

    $row = $rows[0];
    $stmt = $conn->prepare('UPDATE PLCdeployment SET status = ? WHERE deployment_id = ?');
    $stmt->bind_param('si', $storeStatus, $deploymentId);
    $stmt->execute();

    $customerId = plc_customer_id_for_deployment($conn, $deploymentId);
    if ($customerId > 0) {
        plc_sync_disconnection_notice_for_customer($conn, $customerId);
    }

    if ($sendHardware) {
        $plcIp = trim((string)($row['plc_ip'] ?? ''));
        $switchNo = (int)($row['appliance_id'] ?? 0);
        if ($plcIp !== '' && $switchNo > 0) {
            plc_send_switch_command($plcIp, $switchNo, $storeStatus);
        }
    }

    return true;
}

function plc_set_customer_power(mysqli $conn, int $customerId, bool $powerOn): int {
    $targetStatus = $powerOn ? 'ON' : 'OF';
    $updated = 0;

    foreach (plc_customer_deployments($conn, $customerId) as $deployment) {
        $deploymentId = (int)($deployment['deployment_id'] ?? 0);
        $current = plc_normalize_appliance_status((string)($deployment['status'] ?? ''));
        if ($deploymentId <= 0 || $current === $targetStatus) {
            continue;
        }

        if ($powerOn && $current !== 'OF') {
            continue;
        }
        if (!$powerOn && $current !== 'ON') {
            continue;
        }

        if (plc_set_deployment_status($conn, $deploymentId, $targetStatus, true)) {
            $updated++;
        }
    }

    return $updated;
}

function plc_list_appliance_statuses(mysqli $conn, string $plcIp): array {
    if ($plcIp === '' || !is_valid_ip($plcIp)) {
        return [];
    }

    $stmt = $conn->prepare(
        'SELECT pd.deployment_id, pd.status
         FROM PLCdeployment pd
         JOIN roomdeployment rd ON rd.room_id = pd.room_id
         WHERE rd.ipaddress = ?'
    );
    $stmt->bind_param('s', $plcIp);
    $stmt->execute();
    $rows = db_fetch_all($stmt);
    $statuses = [];
    foreach ($rows as $row) {
        $statuses[(string)(int)$row['deployment_id']] = plc_normalize_appliance_status((string)($row['status'] ?? ''));
    }

    return $statuses;
}
