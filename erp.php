<?php
require __DIR__ . '/db.php';
require __DIR__ . '/plc_control.php';

function erp_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function erp_redirect(string $type, string $message, array $extra = []): void {
    $params = array_merge(['type' => $type, 'msg' => $message], $extra);
    $qs = http_build_query($params);
    header('Location: erp.php?' . $qs);
    exit;
}

function erp_query_all(mysqli $conn, string $sql): array {
    $result = $conn->query($sql);
    if (!$result) {
        return [];
    }
    return $result->fetch_all(MYSQLI_ASSOC) ?: [];
}

function erp_ensure_schema(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS erp_customers (
        customer_id INT AUTO_INCREMENT PRIMARY KEY,
        full_name VARCHAR(120) NOT NULL,
        customer_type VARCHAR(20) NOT NULL DEFAULT 'HOMEOWNER',
        contact_no VARCHAR(30) NOT NULL DEFAULT '',
        email VARCHAR(120) NOT NULL DEFAULT '',
        address VARCHAR(255) NOT NULL DEFAULT '',
        registration_status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        approved_at DATETIME NULL,
        notes TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS erp_room_assignments (
        assignment_id INT AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        room_id INT NOT NULL,
        assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ended_at DATETIME NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        notes VARCHAR(255) NOT NULL DEFAULT '',
        CONSTRAINT fk_erp_assignment_customer
            FOREIGN KEY (customer_id) REFERENCES erp_customers(customer_id)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_erp_assignment_room
            FOREIGN KEY (room_id) REFERENCES roomdeployment(room_id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS erp_bills (
        bill_id INT AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        room_id INT NOT NULL,
        billing_period VARCHAR(7) NOT NULL,
        previous_reading DECIMAL(12,2) NOT NULL DEFAULT 0,
        current_reading DECIMAL(12,2) NOT NULL DEFAULT 0,
        consumption_kwh DECIMAL(12,2) NOT NULL DEFAULT 0,
        rate_per_kwh DECIMAL(12,2) NOT NULL DEFAULT 0,
        amount_due DECIMAL(12,2) NOT NULL DEFAULT 0,
        amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
        due_date DATE NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'UNPAID',
        notification_level VARCHAR(20) NOT NULL DEFAULT 'GREEN',
        cashier_name VARCHAR(120) NOT NULL DEFAULT '',
        paid_at DATETIME NULL,
        notes VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_erp_bill_period (customer_id, room_id, billing_period),
        CONSTRAINT fk_erp_bill_customer
            FOREIGN KEY (customer_id) REFERENCES erp_customers(customer_id)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_erp_bill_room
            FOREIGN KEY (room_id) REFERENCES roomdeployment(room_id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS erp_payments (
        payment_id INT AUTO_INCREMENT PRIMARY KEY,
        bill_id INT NOT NULL,
        amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
        cashier_name VARCHAR(120) NOT NULL DEFAULT '',
        receipt_no VARCHAR(60) NOT NULL DEFAULT '',
        remarks VARCHAR(255) NOT NULL DEFAULT '',
        paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_erp_payment_bill
            FOREIGN KEY (bill_id) REFERENCES erp_bills(bill_id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS erp_disconnection_notices (
        notice_id INT AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        reason VARCHAR(255) NOT NULL DEFAULT '',
        status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        approved_at DATETIME NULL,
        resolved_at DATETIME NULL,
        CONSTRAINT fk_erp_notice_customer
            FOREIGN KEY (customer_id) REFERENCES erp_customers(customer_id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $noticeColumns = erp_query_all($conn, "SHOW COLUMNS FROM erp_disconnection_notices LIKE 'approved_at'");
    if (!$noticeColumns) {
        $conn->query('ALTER TABLE erp_disconnection_notices ADD COLUMN approved_at DATETIME NULL AFTER created_at');
    }
    $noticeColumns = erp_query_all($conn, "SHOW COLUMNS FROM erp_disconnection_notices LIKE 'resolved_at'");
    if (!$noticeColumns) {
        $conn->query('ALTER TABLE erp_disconnection_notices ADD COLUMN resolved_at DATETIME NULL AFTER approved_at');
    }

    $conn->query("UPDATE erp_disconnection_notices SET status = 'APPROVED' WHERE status = 'SENT'");
}

function erp_customer_can_queue_disconnection_notice(mysqli $conn, int $customerId): bool {
    if ($customerId <= 0) {
        return false;
    }

    $stmt = $conn->prepare(
        'SELECT c.customer_id
         FROM erp_customers c
         JOIN erp_room_assignments ra ON ra.customer_id = c.customer_id AND ra.active = 1
         WHERE c.customer_id = ?
           AND UPPER(c.registration_status) = "APPROVED"
           AND NOT EXISTS (
               SELECT 1 FROM erp_disconnection_notices dn
               WHERE dn.customer_id = c.customer_id
               AND dn.status IN ("PENDING", "APPROVED", "DISCONNECTED")
           )
         LIMIT 1'
    );
    $stmt->bind_param('i', $customerId);
    $stmt->execute();

    return (bool)db_fetch_all($stmt);
}

function erp_delete_disconnection_notice_ids(mysqli $conn, array $noticeIds): void {
    $noticeIds = array_values(array_unique(array_filter(array_map('intval', $noticeIds), static function ($id): bool {
        return (int)$id > 0;
    })));

    if (!$noticeIds) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($noticeIds), '?'));
    $stmt = $conn->prepare('DELETE FROM erp_disconnection_notices WHERE notice_id IN (' . $placeholders . ')');
    $stmt->bind_param(str_repeat('i', count($noticeIds)), ...$noticeIds);
    $stmt->execute();
}

function erp_cleanup_disconnection_notices(mysqli $conn): void {
    $staleTerminalRows = erp_query_all(
        $conn,
        "SELECT dn.notice_id
         FROM erp_disconnection_notices dn
         WHERE dn.status IN ('DISMISSED', 'RECONNECTED')
         AND EXISTS (
             SELECT 1 FROM erp_disconnection_notices active
             WHERE active.customer_id = dn.customer_id
             AND active.status IN ('PENDING', 'APPROVED', 'DISCONNECTED')
         )"
    );
    erp_delete_disconnection_notice_ids($conn, array_column($staleTerminalRows, 'notice_id'));

    $activeRows = erp_query_all(
        $conn,
        "SELECT notice_id, customer_id, status
         FROM erp_disconnection_notices
         WHERE status IN ('PENDING', 'APPROVED', 'DISCONNECTED')
         ORDER BY customer_id, FIELD(status, 'DISCONNECTED', 'APPROVED', 'PENDING'), notice_id DESC"
    );

    $keepIds = [];
    foreach ($activeRows as $row) {
        $customerId = (int)$row['customer_id'];
        if (!isset($keepIds[$customerId])) {
            $keepIds[$customerId] = (int)$row['notice_id'];
        }
    }

    $duplicateActiveIds = [];
    foreach ($activeRows as $row) {
        $noticeId = (int)$row['notice_id'];
        $customerId = (int)$row['customer_id'];
        if ($noticeId !== ($keepIds[$customerId] ?? 0)) {
            $duplicateActiveIds[] = $noticeId;
        }
    }
    erp_delete_disconnection_notice_ids($conn, $duplicateActiveIds);

    $duplicateTerminalRows = erp_query_all(
        $conn,
        "SELECT dn.notice_id
         FROM erp_disconnection_notices dn
         INNER JOIN (
             SELECT customer_id, MAX(notice_id) AS keep_id
             FROM erp_disconnection_notices
             WHERE status IN ('DISMISSED', 'RECONNECTED')
             GROUP BY customer_id
             HAVING COUNT(*) > 1
         ) keep_rows ON dn.customer_id = keep_rows.customer_id
         WHERE dn.status IN ('DISMISSED', 'RECONNECTED')
         AND dn.notice_id <> keep_rows.keep_id"
    );
    erp_delete_disconnection_notice_ids($conn, array_column($duplicateTerminalRows, 'notice_id'));
}

function erp_queue_disconnection_notice_for_customer(mysqli $conn, int $customerId, string $reason = ''): bool {
    if (!erp_customer_can_queue_disconnection_notice($conn, $customerId)) {
        return false;
    }

    if ($reason === '') {
        $reason = 'Room assigned: customer linked to an active room.';
    }

    $stmt = $conn->prepare('INSERT INTO erp_disconnection_notices (customer_id, reason, status) VALUES (?, ?, "PENDING")');
    $stmt->bind_param('is', $customerId, $reason);

    return $stmt->execute();
}

function erp_notice_pay_bill_button(array $notice): string {
    $billId = (int)($notice['latest_bill_id'] ?? 0);
    $balance = max(0, (float)($notice['open_amount'] ?? 0));
    if ($billId <= 0 || $balance <= 0.005) {
        return '';
    }

    $amount = number_format($balance, 2, '.', '');
    ob_start();
    ?>
    <form method="post" onsubmit="return confirm('Post payment of PHP <?= erp_h($amount) ?> for this bill?');">
        <input type="hidden" name="action" value="record_payment">
        <input type="hidden" name="bill_id" value="<?= $billId ?>">
        <input type="hidden" name="amount_paid" value="<?= erp_h($amount) ?>">
        <button class="small-btn safe" type="submit">Pay Bill (<?= erp_h(number_format($balance, 2)) ?>)</button>
    </form>
    <?php
    return (string)ob_get_clean();
}

function erp_get_unpaid_bills(mysqli $conn): array {
    return erp_query_all(
        $conn,
        "SELECT b.bill_id, b.customer_id, b.amount_due, b.amount_paid, b.billing_period, b.status, b.due_date,
                c.full_name, c.customer_type, r.roomnoname, r.bldgno,
                GREATEST(b.amount_due - b.amount_paid, 0) AS balance,
                DATEDIFF(CURDATE(), b.due_date) AS overdue_days
         FROM erp_bills b
         INNER JOIN erp_customers c ON c.customer_id = b.customer_id
         INNER JOIN roomdeployment r ON r.room_id = b.room_id
         WHERE UPPER(b.status) <> 'PAID'
         ORDER BY c.full_name ASC, b.created_at DESC"
    );
}

/**
 * @return array{customer_id: int, receipt_no: string, paid_in_full: bool}
 */
function erp_process_bill_payment(
    mysqli $conn,
    int $billId,
    float $amountPaid,
    string $cashierName = '',
    string $receiptNo = '',
    string $remarks = ''
): array {
    if ($billId <= 0 || $amountPaid <= 0) {
        throw new InvalidArgumentException('Select a bill and enter a valid payment amount.');
    }

    if ($receiptNo === '') {
        try {
            $receiptNo = 'RCPT-' . date('YmdHis') . '-' . random_int(1000, 9999);
        } catch (Throwable $e) {
            $receiptNo = 'RCPT-' . date('YmdHis');
        }
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT bill_id, customer_id, amount_due, amount_paid, due_date, status FROM erp_bills WHERE bill_id = ? FOR UPDATE');
        $stmt->bind_param('i', $billId);
        $stmt->execute();
        $billRows = db_fetch_all($stmt);
        if (!$billRows) {
            throw new RuntimeException('Bill not found.');
        }

        $bill = $billRows[0];
        $customerId = (int)$bill['customer_id'];
        $newAmountPaid = round(((float)$bill['amount_paid']) + $amountPaid, 2);
        $statusData = erp_bill_notification(erp_days_overdue((string)$bill['due_date']), $newAmountPaid);
        $paidInFull = false;
        if ($newAmountPaid + 0.005 >= (float)$bill['amount_due']) {
            $statusData = ['status' => 'PAID', 'level' => 'GREEN'];
            $paidInFull = true;
        }

        $paidAt = $statusData['status'] === 'PAID' ? date('Y-m-d H:i:s') : null;
        $stmt = $conn->prepare('UPDATE erp_bills SET amount_paid = ?, status = ?, notification_level = ?, cashier_name = ?, paid_at = COALESCE(?, paid_at), notes = ? WHERE bill_id = ?');
        $stmt->bind_param('dsssssi', $newAmountPaid, $statusData['status'], $statusData['level'], $cashierName, $paidAt, $remarks, $billId);
        $stmt->execute();

        $stmt = $conn->prepare('INSERT INTO erp_payments (bill_id, amount_paid, cashier_name, receipt_no, remarks) VALUES (?, ?, ?, ?, ?)');
        $stmt->bind_param('idsss', $billId, $amountPaid, $cashierName, $receiptNo, $remarks);
        $stmt->execute();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    return [
        'customer_id' => $customerId,
        'receipt_no' => $receiptNo,
        'paid_in_full' => $paidInFull,
    ];
}

function erp_disconnection_notice_actions(array $notice): string {
    $noticeId = (int)($notice['notice_id'] ?? 0);
    $status = strtoupper(trim((string)($notice['status'] ?? '')));
    if ($noticeId <= 0) {
        return '<span class="badge gray">No notice</span>';
    }

    $payBillButton = erp_notice_pay_bill_button($notice);

    ob_start();
    if ($status === 'PENDING') {
        ?>
        <div class="row-actions">
            <?php if ($payBillButton !== ''): ?>
                <?= $payBillButton ?>
            <?php endif; ?>
            <form method="post" onsubmit="return confirm('Approve this disconnection notice?');">
                <input type="hidden" name="action" value="approve_disconnection_notice">
                <input type="hidden" name="notice_id" value="<?= $noticeId ?>">
                <button class="small-btn safe" type="submit">Approve</button>
            </form>
            <form method="post" onsubmit="return confirm('Decline this disconnection notice?');">
                <input type="hidden" name="action" value="decline_disconnection_notice">
                <input type="hidden" name="notice_id" value="<?= $noticeId ?>">
                <button class="small-btn danger" type="submit">Decline</button>
            </form>
        </div>
        <?php
    } elseif ($status === 'APPROVED') {
        ?>
        <div class="row-actions">
            <?php if ($payBillButton !== ''): ?>
                <?= $payBillButton ?>
            <?php endif; ?>
            <form method="post" onsubmit="return confirm('Disconnect power for this customer? All ON appliances in assigned rooms will be switched off.');">
                <input type="hidden" name="action" value="execute_disconnection">
                <input type="hidden" name="notice_id" value="<?= $noticeId ?>">
                <button class="small-btn danger" type="submit">Disconnect</button>
            </form>
            <form method="post" onsubmit="return confirm('Keep this account connected?');">
                <input type="hidden" name="action" value="dismiss_disconnection">
                <input type="hidden" name="notice_id" value="<?= $noticeId ?>">
                <button class="small-btn" type="submit">Keep Connected</button>
            </form>
        </div>
        <?php
    } elseif ($status === 'DISMISSED') {
        $declinedEarly = trim((string)($notice['approved_at'] ?? '')) === '';
        echo $declinedEarly
            ? '<span class="badge gray">Declined</span>'
            : '<span class="badge gray">Kept On</span>';
    } else {
        $canDisconnect = erp_notice_can_disconnect($notice);
        $canReconnect = erp_notice_can_reconnect($notice);
        if ($canDisconnect || $canReconnect || $payBillButton !== '') {
            echo '<div class="row-actions">';
            if ($payBillButton !== '') {
                echo $payBillButton;
            }
            if ($canDisconnect) {
                ?>
                <form method="post" onsubmit="return confirm('Disconnect power for this customer?');">
                    <input type="hidden" name="action" value="execute_disconnection">
                    <input type="hidden" name="notice_id" value="<?= $noticeId ?>">
                    <button class="small-btn danger" type="submit">Disconnect</button>
                </form>
                <?php
            }
            if ($canReconnect) {
                ?>
                <form method="post" onsubmit="return confirm('Reconnect power for this customer?');">
                    <input type="hidden" name="action" value="execute_reconnection">
                    <input type="hidden" name="notice_id" value="<?= $noticeId ?>">
                    <button class="small-btn safe" type="submit">Reconnect</button>
                </form>
                <?php
            }
            echo '</div>';
        } elseif (in_array($status, ['DISCONNECTED', 'RECONNECTED'], true)) {
            if ($payBillButton !== '') {
                echo '<div class="row-actions">' . $payBillButton . '</div>';
            } else {
                echo '<span class="badge disconnected">Power Off — awaiting payment</span>';
            }
        } else {
            echo '<span class="badge gray">' . erp_h($status) . '</span>';
        }
    }

    return (string)ob_get_clean();
}

function erp_customer_open_balance(mysqli $conn, int $customerId): float {
    if ($customerId <= 0) {
        return 0.0;
    }

    $stmt = $conn->prepare('SELECT COALESCE(SUM(GREATEST(amount_due - amount_paid, 0)), 0) AS open_amount FROM erp_bills WHERE customer_id = ? AND status <> "PAID"');
    $stmt->bind_param('i', $customerId);
    $stmt->execute();
    $rows = db_fetch_all($stmt);

    return (float)($rows[0]['open_amount'] ?? 0);
}

function erp_customer_is_fully_paid(mysqli $conn, int $customerId): bool {
    return erp_customer_open_balance($conn, $customerId) <= 0.005;
}

function erp_notice_balance_display(array $notice): string {
    $billCount = (int)($notice['bill_count'] ?? 0);
    $openAmount = (float)($notice['open_amount'] ?? 0);

    if ($billCount === 0) {
        return '<span class="badge gray">No bill</span>';
    }
    if ($openAmount <= 0.005) {
        return '<span class="badge green">Paid</span>';
    }

    return number_format($openAmount, 2);
}

function erp_notice_overdue_display(array $notice): string {
    $billCount = (int)($notice['bill_count'] ?? 0);
    $openAmount = (float)($notice['open_amount'] ?? 0);
    $maxOverdue = max(0, (int)($notice['max_overdue'] ?? 0));

    if ($billCount === 0) {
        return '<span class="badge gray">No bill</span>';
    }
    if ($openAmount <= 0.005) {
        return '<span class="badge green">Paid</span>';
    }
    if ($maxOverdue > 0) {
        return '<span class="badge red">' . $maxOverdue . ' days</span>';
    }

    return '<span class="badge yellow">Current</span>';
}

function erp_notice_power_on(array $notice): bool {
    return (int)($notice['power_on'] ?? 0) === 1;
}

function erp_notice_can_disconnect(array $notice): bool {
    $status = strtoupper(trim((string)($notice['status'] ?? '')));
    if ($status === 'APPROVED') {
        return true;
    }

    return in_array($status, ['DISCONNECTED', 'RECONNECTED'], true) && erp_notice_power_on($notice);
}

function erp_notice_can_reconnect(array $notice): bool {
    if ((float)($notice['open_amount'] ?? 0) > 0.005) {
        return false;
    }

    $status = strtoupper(trim((string)($notice['status'] ?? '')));
    if ($status !== 'DISCONNECTED') {
        return false;
    }

    return !erp_notice_power_on($notice);
}

function erp_sync_notice_power_states(mysqli $conn): void {
    $rows = erp_query_all($conn, "SELECT customer_id FROM erp_disconnection_notices WHERE status = 'RECONNECTED'");
    foreach ($rows as $row) {
        plc_sync_disconnection_notice_for_customer($conn, (int)$row['customer_id']);
    }
}

function erp_notice_status_badge(array $notice): array {
    $status = strtoupper(trim((string)($notice['status'] ?? '')));
    if (in_array($status, ['DISCONNECTED', 'RECONNECTED'], true)) {
        if (erp_notice_power_on($notice)) {
            return ['label' => 'POWER ON', 'class' => 'approved'];
        }

        return ['label' => 'POWER OFF', 'class' => 'disconnected'];
    }

    if ($status === 'PENDING') {
        return ['label' => 'PENDING', 'class' => 'pending'];
    }
    if ($status === 'APPROVED') {
        return ['label' => 'APPROVED', 'class' => 'approved'];
    }
    if ($status === 'DISMISSED') {
        if (trim((string)($notice['approved_at'] ?? '')) === '') {
            return ['label' => 'DECLINED', 'class' => 'gray'];
        }

        return ['label' => 'DISMISSED', 'class' => 'gray'];
    }

    return ['label' => $status, 'class' => 'gray'];
}

function erp_reconnect_customer_power(mysqli $conn, int $customerId): int {
    return plc_set_customer_power($conn, $customerId, true);
}

function erp_disconnect_customer_power(mysqli $conn, int $customerId): int {
    return plc_set_customer_power($conn, $customerId, false);
}

/**
 * @return array{reconnected: bool, switched: int}
 */
function erp_reconnect_customer_if_fully_paid(mysqli $conn, int $customerId, int $noticeId = 0): array {
    $empty = ['reconnected' => false, 'switched' => 0];
    if ($customerId <= 0 || !erp_customer_is_fully_paid($conn, $customerId)) {
        return $empty;
    }

    if ($noticeId > 0) {
        $stmt = $conn->prepare(
            'SELECT notice_id, customer_id, status
             FROM erp_disconnection_notices
             WHERE notice_id = ? AND customer_id = ? AND status = "DISCONNECTED"'
        );
        $stmt->bind_param('ii', $noticeId, $customerId);
    } else {
        $stmt = $conn->prepare(
            'SELECT notice_id, customer_id, status
             FROM erp_disconnection_notices
             WHERE customer_id = ? AND status = "DISCONNECTED"
             LIMIT 1'
        );
        $stmt->bind_param('i', $customerId);
    }
    $stmt->execute();
    $noticeRows = db_fetch_all($stmt);
    $notice = $noticeRows[0] ?? null;
    if (!$notice) {
        return $empty;
    }

    $resolvedNoticeId = (int)$notice['notice_id'];
    if (plc_customer_has_power_on($conn, $customerId)) {
        $stmt = $conn->prepare(
            'UPDATE erp_disconnection_notices
             SET status = "RECONNECTED", resolved_at = NOW()
             WHERE notice_id = ? AND status = "DISCONNECTED"'
        );
        $stmt->bind_param('i', $resolvedNoticeId);
        $stmt->execute();

        return ['reconnected' => $stmt->affected_rows > 0, 'switched' => 0];
    }

    $conn->begin_transaction();
    try {
        $switched = erp_reconnect_customer_power($conn, $customerId);
        $stmt = $conn->prepare(
            'UPDATE erp_disconnection_notices
             SET status = "RECONNECTED", resolved_at = NOW()
             WHERE notice_id = ? AND status = "DISCONNECTED"'
        );
        $stmt->bind_param('i', $resolvedNoticeId);
        $stmt->execute();
        if ($stmt->affected_rows <= 0) {
            throw new RuntimeException('Notice could not be marked reconnected.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    return ['reconnected' => true, 'switched' => $switched];
}

function erp_refresh_bill_statuses(mysqli $conn): void {
    $rows = erp_query_all($conn, "SELECT bill_id, due_date, status, amount_due, amount_paid FROM erp_bills");
    $todayTs = strtotime('today');

    foreach ($rows as $row) {
        $billId = (int)$row['bill_id'];
        $status = strtoupper(trim((string)$row['status']));
        $dueTs = strtotime((string)$row['due_date']);
        $daysOverdue = $dueTs !== false ? max(0, (int)floor(($todayTs - $dueTs) / 86400)) : 0;

        $nextStatus = $status;
        $nextNotification = 'GREEN';
        if ($status !== 'PAID') {
            if ($daysOverdue >= 60) {
                $nextStatus = 'DISCONNECTED';
                $nextNotification = 'RED';
            } elseif ($daysOverdue >= 30) {
                $nextStatus = 'UNPAID';
                $nextNotification = 'YELLOW';
            } else {
                $nextStatus = ((float)$row['amount_paid'] > 0) ? 'PARTIAL' : 'UNPAID';
                $nextNotification = ((float)$row['amount_paid'] > 0) ? 'YELLOW' : 'GREEN';
            }
        }

        if ($nextStatus !== $status || $nextNotification !== (string)($row['notification_level'] ?? 'GREEN')) {
            $stmt = $conn->prepare('UPDATE erp_bills SET status = ?, notification_level = ? WHERE bill_id = ?');
            $stmt->bind_param('ssi', $nextStatus, $nextNotification, $billId);
            $stmt->execute();
        }
    }
}

function erp_flash_class(string $type): string {
    $type = strtolower(trim($type));
    return $type === 'error' ? 'bad' : 'ok';
}

function erp_days_overdue(string $dueDate): int {
    $dueTs = strtotime($dueDate);
    if ($dueTs === false) {
        return 0;
    }

    $todayTs = strtotime('today');
    $days = (int)floor(($todayTs - $dueTs) / 86400);
    return $days > 0 ? $days : 0;
}

function erp_room_power_watts(mysqli $conn, int $roomId): float {
    if ($roomId <= 0) {
        return 0.0;
    }

    $stmt = $conn->prepare('SELECT COALESCE(SUM(CASE WHEN UPPER(status) = "ON" THEN COALESCE(power, 0) ELSE 0 END), 0) AS total_power FROM PLCdeployment WHERE room_id = ?');
    $stmt->bind_param('i', $roomId);
    $stmt->execute();
    $rows = db_fetch_all($stmt);

    if (!$rows) {
        return 0.0;
    }

    return (float)($rows[0]['total_power'] ?? 0);
}

function erp_ensure_bill_for_assignment(
    mysqli $conn,
    int $customerId,
    int $roomId,
    float $rate = 12.0,
    float $usageHours = 240.0,
    int $dueDays = 30
): bool {
    if ($customerId <= 0 || $roomId <= 0) {
        return false;
    }

    $billingPeriod = date('Y-m');
    $dueDate = date('Y-m-d', strtotime('+' . $dueDays . ' days'));

    $stmt = $conn->prepare('SELECT bill_id FROM erp_bills WHERE customer_id = ? AND room_id = ? AND billing_period = ?');
    $stmt->bind_param('iis', $customerId, $roomId, $billingPeriod);
    $stmt->execute();
    if (db_fetch_all($stmt)) {
        return false;
    }

    $watts = erp_room_power_watts($conn, $roomId);
    $consumption = round(($watts / 1000.0) * $usageHours, 2);
    $amountDue = round($consumption * $rate, 2);
    if ($amountDue <= 0) {
        $amountDue = round($rate * 10, 2);
    }

    $previousReading = 0.00;
    $currentReading = $consumption;
    $amountPaid = 0.00;
    $status = 'UNPAID';
    $notification = 'GREEN';
    $stmt = $conn->prepare(
        'INSERT INTO erp_bills (
            customer_id, room_id, billing_period, previous_reading, current_reading,
            consumption_kwh, rate_per_kwh, amount_due, amount_paid, due_date, status, notification_level
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param(
        'iissddddssss',
        $customerId,
        $roomId,
        $billingPeriod,
        $previousReading,
        $currentReading,
        $consumption,
        $rate,
        $amountDue,
        $amountPaid,
        $dueDate,
        $status,
        $notification
    );
    $stmt->execute();

    return true;
}

function erp_ensure_bills_for_active_assignments(mysqli $conn): void {
    $assignments = erp_query_all(
        $conn,
        'SELECT ra.customer_id, ra.room_id
         FROM erp_room_assignments ra
         JOIN erp_customers c ON c.customer_id = ra.customer_id
         WHERE ra.active = 1 AND c.registration_status = "APPROVED"'
    );

    foreach ($assignments as $assignment) {
        erp_ensure_bill_for_assignment($conn, (int)$assignment['customer_id'], (int)$assignment['room_id']);
    }
}

function erp_bill_notification(int $daysOverdue, float $amountPaid): array {
    if ($daysOverdue >= 60) {
        return ['status' => 'DISCONNECTED', 'level' => 'RED'];
    }
    if ($daysOverdue >= 30) {
        return ['status' => 'UNPAID', 'level' => 'YELLOW'];
    }
    if ($amountPaid > 0) {
        return ['status' => 'PARTIAL', 'level' => 'YELLOW'];
    }
    return ['status' => 'UNPAID', 'level' => 'GREEN'];
}

erp_ensure_schema($conn);

$flashType = (string)($_GET['type'] ?? '');
$flashMsg = (string)($_GET['msg'] ?? '');
$receipt = (string)($_GET['receipt'] ?? '');
$receiptData = null;

if ($receipt !== '') {
    $stmt = $conn->prepare('SELECT p.receipt_no, p.amount_paid AS payment_amount, p.cashier_name, p.remarks, p.paid_at, b.bill_id, b.billing_period, b.amount_due, b.amount_paid AS bill_amount_paid, b.status, b.due_date, b.rate_per_kwh, b.consumption_kwh, c.full_name, c.customer_type, r.roomnoname, r.bldgno FROM erp_payments p JOIN erp_bills b ON b.bill_id = p.bill_id JOIN erp_customers c ON c.customer_id = b.customer_id JOIN roomdeployment r ON r.room_id = b.room_id WHERE p.receipt_no = ? ORDER BY p.paid_at DESC LIMIT 1');
    $stmt->bind_param('s', $receipt);
    $stmt->execute();
    $receiptRows = db_fetch_all($stmt);
    $receiptData = $receiptRows[0] ?? null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post_str('action', 40);

    if ($action === 'register_customer') {
        $fullName = post_str('full_name', 120);
        $customerType = strtoupper(post_str('customer_type', 20));
        $contactNo = post_str('contact_no', 30);
        $email = post_str('email', 120);
        $address = post_str('address', 255);
        $notes = post_str('notes', 255);

        if ($fullName === '') {
            erp_redirect('error', 'Customer name is required.');
        }
        if (!in_array($customerType, ['HOMEOWNER', 'ROOM_OWNER'], true)) {
            $customerType = 'HOMEOWNER';
        }

        $stmt = $conn->prepare('INSERT INTO erp_customers (full_name, customer_type, contact_no, email, address, registration_status, notes) VALUES (?, ?, ?, ?, ?, "PENDING", ?)');
        $stmt->bind_param('ssssss', $fullName, $customerType, $contactNo, $email, $address, $notes);
        $stmt->execute();
        erp_redirect('ok', 'Customer registered and set to pending approval.');
    }

    if ($action === 'approve_customer') {
        $customerId = post_int('customer_id');
        if ($customerId <= 0) {
            erp_redirect('error', 'Invalid customer.');
        }
        $stmt = $conn->prepare('UPDATE erp_customers SET registration_status = "APPROVED", approved_at = NOW() WHERE customer_id = ?');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        erp_redirect('ok', 'Customer approved.');
    }

    if ($action === 'reject_customer') {
        $customerId = post_int('customer_id');
        if ($customerId <= 0) {
            erp_redirect('error', 'Invalid customer.');
        }
        $stmt = $conn->prepare('UPDATE erp_customers SET registration_status = "REJECTED" WHERE customer_id = ?');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        erp_redirect('ok', 'Customer rejected.');
    }

    if ($action === 'delete_customer') {
        $customerId = post_int('customer_id');
        if ($customerId <= 0) {
            erp_redirect('error', 'Invalid customer.');
        }

        $stmt = $conn->prepare('SELECT assignment_id FROM erp_room_assignments WHERE customer_id = ? AND active = 1 LIMIT 1');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $activeRoomRows = db_fetch_all($stmt);
        if ($activeRoomRows) {
            erp_redirect('error', 'Unassign the room first before deleting the customer.');
        }

        $stmt = $conn->prepare('SELECT bill_id FROM erp_bills WHERE customer_id = ? LIMIT 1');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $billRows = db_fetch_all($stmt);
        if ($billRows) {
            erp_redirect('error', 'This customer has billing records, so deletion is blocked.');
        }

        $stmt = $conn->prepare('DELETE FROM erp_customers WHERE customer_id = ?');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();

        erp_redirect('ok', 'Customer deleted.');
    }

    if ($action === 'assign_room') {
        $customerId = post_int('customer_id');
        $roomId = post_int('room_id');
        $notes = post_str('notes', 255);

        if ($customerId <= 0 || $roomId <= 0) {
            erp_redirect('error', 'Choose a customer and a room.');
        }

        $stmt = $conn->prepare('SELECT registration_status FROM erp_customers WHERE customer_id = ?');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $customerRows = db_fetch_all($stmt);
        if (!$customerRows) {
            erp_redirect('error', 'Customer not found.');
        }
        if (strtoupper((string)$customerRows[0]['registration_status']) !== 'APPROVED') {
            erp_redirect('error', 'Customer must be approved before room assignment.');
        }

        $stmt = $conn->prepare('SELECT room_id FROM roomdeployment WHERE room_id = ?');
        $stmt->bind_param('i', $roomId);
        $stmt->execute();
        $roomRows = db_fetch_all($stmt);
        if (!$roomRows) {
            erp_redirect('error', 'Room not found.');
        }

        $stmt = $conn->prepare('SELECT assignment_id FROM erp_room_assignments WHERE customer_id = ? AND active = 1 LIMIT 1');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $activeCustomerRows = db_fetch_all($stmt);
        if ($activeCustomerRows) {
            erp_redirect('error', 'That customer already has an active room assignment.');
        }

        $stmt = $conn->prepare('SELECT assignment_id FROM erp_room_assignments WHERE room_id = ? AND active = 1 LIMIT 1');
        $stmt->bind_param('i', $roomId);
        $stmt->execute();
        $activeRoomRows = db_fetch_all($stmt);
        if ($activeRoomRows) {
            erp_redirect('error', 'That room is already assigned. Please choose another room.');
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare('INSERT INTO erp_room_assignments (customer_id, room_id, notes, active) VALUES (?, ?, ?, 1)');
            $stmt->bind_param('iis', $customerId, $roomId, $notes);
            $stmt->execute();

            $stmt = $conn->prepare('DELETE FROM erp_disconnection_notices WHERE customer_id = ?');
            $stmt->bind_param('i', $customerId);
            $stmt->execute();

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            erp_redirect('error', 'Room assignment failed.');
        }

        erp_queue_disconnection_notice_for_customer($conn, $customerId);
        erp_ensure_bill_for_assignment($conn, $customerId, $roomId);

        erp_redirect('ok', 'Room assigned to customer. Bill created and they appear in Disconnection Notice Manager.');
    }

    if ($action === 'unassign_room') {
        $roomId = post_int('room_id');

        if ($roomId <= 0) {
            erp_redirect('error', 'Choose a valid room.');
        }

        $stmt = $conn->prepare('SELECT assignment_id FROM erp_room_assignments WHERE room_id = ? AND active = 1 LIMIT 1');
        $stmt->bind_param('i', $roomId);
        $stmt->execute();
        $activeRows = db_fetch_all($stmt);
        if (!$activeRows) {
            erp_redirect('error', 'That room is already unassigned.');
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare('UPDATE erp_room_assignments SET active = 0, ended_at = NOW() WHERE room_id = ? AND active = 1');
            $stmt->bind_param('i', $roomId);
            $stmt->execute();

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            erp_redirect('error', 'Room could not be unassigned.');
        }

        erp_redirect('ok', 'Room unassigned successfully.');
    }

    if ($action === 'generate_bills') {
        $roomId = post_int('room_id');
        $rate = post_float('rate_per_kwh');
        $usageHours = post_float('usage_hours');
        $dueDays = post_int('due_days');

        if ($rate <= 0) {
            $rate = 12.00;
        }
        if ($usageHours <= 0) {
            $usageHours = 240.0;
        }
        if ($dueDays <= 0) {
            $dueDays = 30;
        }

        $billingPeriod = date('Y-m');
        $dueDate = date('Y-m-d', strtotime('+' . $dueDays . ' days'));

        $sql = 'SELECT ra.customer_id, ra.room_id, c.full_name, r.roomnoname, r.bldgno
                FROM erp_room_assignments ra
                JOIN erp_customers c ON c.customer_id = ra.customer_id
                JOIN roomdeployment r ON r.room_id = ra.room_id
                WHERE ra.active = 1 AND c.registration_status = "APPROVED"';
        $params = [];
        if ($roomId > 0) {
            $sql .= ' AND ra.room_id = ?';
            $params[] = $roomId;
        }
        $stmt = $conn->prepare($sql . ' ORDER BY ra.customer_id, ra.room_id');
        if ($roomId > 0) {
            $stmt->bind_param('i', $roomId);
        }
        $stmt->execute();
        $assignments = db_fetch_all($stmt);

        if (!$assignments) {
            if ($roomId > 0) {
                erp_redirect('error', 'No active approved assignment found for the selected room. Assign the room to an approved customer first.');
            }
            erp_redirect('error', 'No active approved room assignments were found. Approve a customer and assign at least one room before generating bills.');
        }

        $created = 0;
        $skipped = 0;
        foreach ($assignments as $assignment) {
            $customerId = (int)$assignment['customer_id'];
            $roomIdRow = (int)$assignment['room_id'];

            $stmt = $conn->prepare('SELECT bill_id FROM erp_bills WHERE customer_id = ? AND room_id = ? AND billing_period = ?');
            $stmt->bind_param('iis', $customerId, $roomIdRow, $billingPeriod);
            $stmt->execute();
            if (db_fetch_all($stmt)) {
                $skipped++;
                continue;
            }

            $watts = erp_room_power_watts($conn, $roomIdRow);
            $consumption = round(($watts / 1000.0) * $usageHours, 2);
            $amountDue = round($consumption * $rate, 2);

            $previousReading = 0.00;
            $currentReading = $consumption;
            $amountPaid = 0.00;
            $status = 'UNPAID';
            $notification = 'GREEN';
            $stmt = $conn->prepare('INSERT INTO erp_bills (customer_id, room_id, billing_period, previous_reading, current_reading, consumption_kwh, rate_per_kwh, amount_due, amount_paid, due_date, status, notification_level) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('iissddddssss', $customerId, $roomIdRow, $billingPeriod, $previousReading, $currentReading, $consumption, $rate, $amountDue, $amountPaid, $dueDate, $status, $notification);
            $stmt->execute();
            $created++;
        }

        erp_redirect('ok', 'Bills generated: ' . $created . ' created, ' . $skipped . ' skipped.');
    }

    if ($action === 'record_payment') {
        $billId = post_int('bill_id');
        $amountPaid = post_float('amount_paid');
        $cashierName = post_str('cashier_name', 120);
        $receiptNo = post_str('receipt_no', 60);
        $remarks = post_str('remarks', 255);

        try {
            $paymentResult = erp_process_bill_payment($conn, $billId, $amountPaid, $cashierName, $receiptNo, $remarks);
        } catch (Throwable $e) {
            @file_put_contents(__DIR__ . '/erp_error.log', date('c') . ' ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL, FILE_APPEND);
            erp_redirect('error', 'Payment could not be saved: ' . $e->getMessage());
        }

        $customerId = (int)$paymentResult['customer_id'];
        $receiptNo = (string)$paymentResult['receipt_no'];
        $paymentMsg = 'Payment saved and account updated.';
        if ($customerId > 0) {
            try {
                $reconnectResult = erp_reconnect_customer_if_fully_paid($conn, $customerId);
                if ($reconnectResult['reconnected']) {
                    $switched = (int)$reconnectResult['switched'];
                    if ($switched > 0) {
                        $paymentMsg .= ' All bills paid — power restored automatically (' . $switched . ' appliance(s) on).';
                    } else {
                        $paymentMsg .= ' All bills paid — account marked reconnected.';
                    }
                }
            } catch (Throwable $e) {
                @file_put_contents(__DIR__ . '/erp_error.log', date('c') . ' auto-reconnect ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
                $paymentMsg .= ' Payment saved, but automatic reconnection failed. Use Reconnect in Disconnection Notices.';
            }
        }

        erp_redirect('ok', $paymentMsg, ['receipt' => $receiptNo]);
    }

    if ($action === 'approve_disconnection_notice') {
        $noticeId = post_int('notice_id');
        if ($noticeId <= 0) {
            erp_redirect('error', 'Invalid disconnection notice.');
        }

        $stmt = $conn->prepare('UPDATE erp_disconnection_notices SET status = "APPROVED", approved_at = NOW() WHERE notice_id = ? AND status = "PENDING"');
        $stmt->bind_param('i', $noticeId);
        $stmt->execute();

        if ($stmt->affected_rows <= 0) {
            erp_redirect('error', 'That notice is already approved or not found.');
        }

        erp_redirect('ok', 'Disconnection notice approved. Choose whether to cut power or keep the account connected.');
    }

    if ($action === 'decline_disconnection_notice') {
        $noticeId = post_int('notice_id');
        if ($noticeId <= 0) {
            erp_redirect('error', 'Invalid disconnection notice.');
        }

        $stmt = $conn->prepare('UPDATE erp_disconnection_notices SET status = "DISMISSED", resolved_at = NOW() WHERE notice_id = ? AND status = "PENDING"');
        $stmt->bind_param('i', $noticeId);
        $stmt->execute();

        if ($stmt->affected_rows <= 0) {
            erp_redirect('error', 'That notice is already handled or not found.');
        }

        erp_redirect('ok', 'Disconnection notice declined.');
    }

    if ($action === 'execute_disconnection') {
        $noticeId = post_int('notice_id');
        if ($noticeId <= 0) {
            erp_redirect('error', 'Invalid disconnection notice.');
        }

        $stmt = $conn->prepare('SELECT notice_id, customer_id, status FROM erp_disconnection_notices WHERE notice_id = ?');
        $stmt->bind_param('i', $noticeId);
        $stmt->execute();
        $noticeRows = db_fetch_all($stmt);
        $notice = $noticeRows[0] ?? null;
        $noticeStatus = strtoupper((string)($notice['status'] ?? ''));
        $customerId = (int)($notice['customer_id'] ?? 0);
        $canDisconnect = $notice && (
            $noticeStatus === 'APPROVED'
            || (in_array($noticeStatus, ['DISCONNECTED', 'RECONNECTED'], true) && plc_customer_has_power_on($conn, $customerId))
        );
        if (!$canDisconnect) {
            erp_redirect('error', 'Approve the notice first, or power is already off.');
        }

        $conn->begin_transaction();
        try {
            $switched = erp_disconnect_customer_power($conn, $customerId);
            if ($noticeStatus === 'APPROVED' || $noticeStatus === 'RECONNECTED') {
                $stmt = $conn->prepare('UPDATE erp_disconnection_notices SET status = "DISCONNECTED", resolved_at = NOW() WHERE notice_id = ?');
                $stmt->bind_param('i', $noticeId);
                $stmt->execute();
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            erp_redirect('error', 'Disconnection failed: ' . $e->getMessage());
        }

        erp_redirect('ok', 'Power disconnected for this customer (' . $switched . ' appliance(s) switched off).');
    }

    if ($action === 'dismiss_disconnection') {
        $noticeId = post_int('notice_id');
        if ($noticeId <= 0) {
            erp_redirect('error', 'Invalid disconnection notice.');
        }

        $stmt = $conn->prepare('UPDATE erp_disconnection_notices SET status = "DISMISSED", resolved_at = NOW() WHERE notice_id = ? AND status = "APPROVED"');
        $stmt->bind_param('i', $noticeId);
        $stmt->execute();

        if ($stmt->affected_rows <= 0) {
            erp_redirect('error', 'Approve the notice first, or it was already resolved.');
        }

        erp_redirect('ok', 'Disconnection skipped. Power stays connected for this account.');
    }

    if ($action === 'execute_reconnection') {
        $noticeId = post_int('notice_id');
        if ($noticeId <= 0) {
            erp_redirect('error', 'Invalid disconnection notice.');
        }

        $stmt = $conn->prepare('SELECT notice_id, customer_id, status FROM erp_disconnection_notices WHERE notice_id = ?');
        $stmt->bind_param('i', $noticeId);
        $stmt->execute();
        $noticeRows = db_fetch_all($stmt);
        $notice = $noticeRows[0] ?? null;
        $noticeStatus = strtoupper((string)($notice['status'] ?? ''));
        $customerId = (int)($notice['customer_id'] ?? 0);
        if (!$notice || $noticeStatus !== 'DISCONNECTED') {
            erp_redirect('error', 'Disconnect power first. Reconnect is only available after a manual disconnect.');
        }
        if (plc_customer_has_power_on($conn, $customerId)) {
            erp_redirect('error', 'Power is already on. Use Disconnect if you need to turn it off.');
        }
        if (!erp_customer_is_fully_paid($conn, $customerId)) {
            erp_redirect('error', 'Post the remaining balance before reconnecting power.');
        }

        try {
            $reconnectResult = erp_reconnect_customer_if_fully_paid($conn, $customerId, $noticeId);
            if (!$reconnectResult['reconnected']) {
                erp_redirect('error', 'This customer is not eligible for reconnection.');
            }
            $switched = (int)$reconnectResult['switched'];
            if ($switched > 0) {
                erp_redirect('ok', 'Power reconnected for this customer (' . $switched . ' appliance(s) switched on).');
            }
            erp_redirect('ok', 'Account marked reconnected.');
        } catch (Throwable $e) {
            erp_redirect('error', 'Reconnection failed: ' . $e->getMessage());
        }
    }

    erp_redirect('error', 'Unknown ERP action.');
}


erp_ensure_bills_for_active_assignments($conn);
erp_refresh_bill_statuses($conn);
erp_cleanup_disconnection_notices($conn);
erp_sync_notice_power_states($conn);

$customers = erp_query_all($conn, "SELECT c.customer_id, c.full_name, c.customer_type, c.contact_no, c.email, c.address, c.registration_status, c.created_at, c.approved_at, COALESCE(rm.room_count, 0) AS room_count, COALESCE(rm.rooms, '') AS rooms, COALESCE(bu.open_bills, 0) AS open_bills, COALESCE(bu.disconnection_bills, 0) AS disconnection_bills FROM erp_customers c LEFT JOIN (SELECT ra.customer_id, COUNT(*) AS room_count, GROUP_CONCAT(CONCAT(r.roomnoname, ' / ', r.bldgno) ORDER BY r.roomnoname SEPARATOR ', ') AS rooms FROM erp_room_assignments ra JOIN roomdeployment r ON r.room_id = ra.room_id WHERE ra.active = 1 GROUP BY ra.customer_id) rm ON rm.customer_id = c.customer_id LEFT JOIN (SELECT customer_id, COUNT(*) AS open_bills, SUM(CASE WHEN status = 'DISCONNECTED' THEN 1 ELSE 0 END) AS disconnection_bills FROM erp_bills WHERE status <> 'PAID' GROUP BY customer_id) bu ON bu.customer_id = c.customer_id ORDER BY c.created_at DESC");

$rooms = erp_query_all($conn, "SELECT r.room_id, r.roomnoname, r.bldgno, r.appliances, r.ipaddress, plc.name AS controller_name, plc.switch_count, COALESCE(c.full_name, '-') AS customer_name, COALESCE(c.registration_status, '-') AS customer_status, COALESCE(ra.assigned_at, '') AS assigned_at FROM roomdeployment r LEFT JOIN PLCdevices plc ON plc.IP_address = r.ipaddress LEFT JOIN erp_room_assignments ra ON ra.room_id = r.room_id AND ra.active = 1 LEFT JOIN erp_customers c ON c.customer_id = ra.customer_id ORDER BY r.room_id");

$bills = erp_query_all($conn, "SELECT b.*, c.full_name, c.customer_type, r.roomnoname, r.bldgno, DATEDIFF(CURDATE(), b.due_date) AS overdue_days FROM erp_bills b JOIN erp_customers c ON c.customer_id = b.customer_id JOIN roomdeployment r ON r.room_id = b.room_id ORDER BY b.created_at DESC");

$disconnectionNotices = erp_query_all($conn, "SELECT dn.notice_id, dn.customer_id, dn.reason, dn.status, dn.created_at, dn.approved_at, dn.resolved_at, c.full_name, COALESCE(rm.rooms, '') AS rooms, COALESCE(ov.bill_count, 0) AS bill_count, COALESCE(ov.max_overdue, 0) AS max_overdue, COALESCE(ov.open_amount, 0) AS open_amount, COALESCE(pw.power_on, 0) AS power_on,
            (SELECT b_pay.bill_id FROM erp_bills b_pay WHERE b_pay.customer_id = dn.customer_id AND b_pay.status <> 'PAID' ORDER BY b_pay.created_at DESC LIMIT 1) AS latest_bill_id
         FROM erp_disconnection_notices dn
         JOIN erp_customers c ON c.customer_id = dn.customer_id
         LEFT JOIN (SELECT ra.customer_id, GROUP_CONCAT(CONCAT(r.roomnoname, ' / ', r.bldgno) ORDER BY r.roomnoname SEPARATOR ', ') AS rooms FROM erp_room_assignments ra JOIN roomdeployment r ON r.room_id = ra.room_id WHERE ra.active = 1 GROUP BY ra.customer_id) rm ON rm.customer_id = dn.customer_id
         LEFT JOIN (SELECT customer_id, COUNT(*) AS bill_count, MAX(CASE WHEN status <> 'PAID' THEN GREATEST(DATEDIFF(CURDATE(), due_date), 0) ELSE 0 END) AS max_overdue, SUM(CASE WHEN status <> 'PAID' THEN GREATEST(amount_due - amount_paid, 0) ELSE 0 END) AS open_amount FROM erp_bills GROUP BY customer_id) ov ON ov.customer_id = dn.customer_id LEFT JOIN (SELECT ra.customer_id, MAX(CASE WHEN UPPER(pd.status) = 'ON' THEN 1 ELSE 0 END) AS power_on FROM erp_room_assignments ra JOIN PLCdeployment pd ON pd.room_id = ra.room_id WHERE ra.active = 1 GROUP BY ra.customer_id) pw ON pw.customer_id = dn.customer_id WHERE dn.status IN ('PENDING', 'APPROVED', 'DISCONNECTED', 'RECONNECTED') ORDER BY FIELD(dn.status, 'PENDING', 'APPROVED', 'DISCONNECTED', 'RECONNECTED'), dn.created_at DESC");

$pendingDisconnectionNotices = array_values(array_filter($disconnectionNotices, static function (array $row): bool {
    return strtoupper((string)$row['status']) === 'PENDING';
}));

$approvedDisconnectionNotices = array_values(array_filter($disconnectionNotices, static function (array $row): bool {
    return strtoupper((string)$row['status']) === 'APPROVED';
}));

$reconnectDisconnectionNotices = array_values(array_filter($disconnectionNotices, static function (array $row): bool {
    return erp_notice_can_reconnect($row);
}));

$payments = erp_query_all($conn, "SELECT p.payment_id, p.bill_id, p.amount_paid, p.cashier_name, p.receipt_no, p.remarks, p.paid_at, b.billing_period, b.amount_due, b.amount_paid AS bill_amount_paid, b.status, c.full_name, r.roomnoname, r.bldgno FROM erp_payments p JOIN erp_bills b ON b.bill_id = p.bill_id JOIN erp_customers c ON c.customer_id = b.customer_id JOIN roomdeployment r ON r.room_id = b.room_id ORDER BY p.paid_at DESC, p.payment_id DESC");

$pendingCustomers = array_values(array_filter($customers, static function (array $row): bool {
    return strtoupper((string)$row['registration_status']) === 'PENDING';
}));

$approvedCustomers = array_values(array_filter($customers, static function (array $row): bool {
    return strtoupper((string)$row['registration_status']) === 'APPROVED';
}));

$unpaid30 = array_values(array_filter($bills, static function (array $row): bool {
    $status = strtoupper((string)$row['status']);
    $days = (int)$row['overdue_days'];
    return $status !== 'PAID' && $days >= 30 && $days < 60;
}));

$disconnectionBills = array_values(array_filter($bills, static function (array $row): bool {
    $status = strtoupper((string)$row['status']);
    $days = (int)$row['overdue_days'];
    return $status === 'DISCONNECTED' || $days >= 60;
}));

$openBills = array_values(array_filter($bills, static function (array $row): bool {
    return strtoupper((string)$row['status']) !== 'PAID';
}));

$totalCustomers = count($customers);
$totalApproved = count($approvedCustomers);
$totalPending = count($pendingCustomers);
$totalActiveRooms = count(array_filter($rooms, static function (array $row): bool {
    return trim((string)$row['customer_name']) !== '-';
}));
$totalOpenBills = count($openBills);
$totalDisconnections = count($disconnectionBills);

$billOptions = erp_get_unpaid_bills($conn);
$preselectBillId = (int)($_GET['pay_bill'] ?? 0);

$availableRooms = array_values(array_filter($rooms, static function (array $row): bool {
    return trim((string)$row['customer_name']) === '-';
}));

$availableCustomers = array_values(array_filter($approvedCustomers, static function (array $row): bool {
    return (int)$row['room_count'] === 0;
}));

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ERP Integration | Building Power Systems Management</title>
    <style>
        :root {
            --bg: #f5efe6;
            --panel: rgba(255, 250, 243, 0.96);
            --panel-2: rgba(248, 241, 231, 0.96);
            --text: #2e261d;
            --muted: #7b6b58;
            --accent: #356f43;
            --accent-2: #8b5e34;
            --line: rgba(121, 105, 86, 0.18);
            --success: #2f7d46;
            --warn: #b5851f;
            --danger: #a23d2f;
            --shadow: 0 10px 30px rgba(46, 38, 29, 0.08);
        }

        * { box-sizing: border-box; }
        html, body { margin: 0; min-height: 100%; }
        body {
            font-family: "Segoe UI", Arial, Helvetica, sans-serif;
            color: var(--text);
            background:
                radial-gradient(circle at top left, rgba(139, 94, 52, 0.12), transparent 30%),
                radial-gradient(circle at top right, rgba(53, 111, 67, 0.10), transparent 32%),
                linear-gradient(180deg, #fbf7ef 0%, #efe4d3 100%);
            line-height: 1.5;
        }

        a { color: inherit; }
        .shell { width: min(1480px, calc(100% - 28px)); margin: 14px auto 32px; }
        .hero {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            padding: 18px 20px;
            border: 1px solid var(--line);
            border-radius: 18px;
            background: linear-gradient(180deg, rgba(255,250,243,.98), rgba(247,240,229,.98));
            box-shadow: var(--shadow);
        }
        .eyebrow { font-size: 12px; letter-spacing: 0.08em; text-transform: uppercase; color: var(--accent-2); font-weight: 700; }
        .hero h1 { margin: 4px 0 8px; font-size: clamp(22px, 4vw, 36px); }
        .hero p { margin: 0; max-width: 860px; color: var(--muted); }
        .hero-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .button, .button-secondary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 42px;
            padding: 0 14px;
            border-radius: 999px;
            border: 1px solid var(--line);
            text-decoration: none;
            cursor: pointer;
            font-weight: 700;
            transition: transform .18s ease, box-shadow .18s ease, background .18s ease;
        }
        .button { background: linear-gradient(180deg, #4b8758, #356f43); color: #fff; }
        .button-secondary { background: rgba(255,255,255,0.7); color: var(--text); }
        .button:hover, .button-secondary:hover { transform: translateY(-1px); box-shadow: 0 8px 18px rgba(46, 38, 29, 0.10); }

        .erp-nav {
            margin-top: 14px;
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            position: sticky;
            top: 12px;
            z-index: 5;
            padding: 10px;
            border: 1px solid var(--line);
            border-radius: 16px;
            background: rgba(255,250,243,0.92);
            box-shadow: var(--shadow);
        }
        .erp-nav a {
            border: 1px solid var(--line);
            background: rgba(255,255,255,0.72);
            color: var(--text);
            border-radius: 999px;
            padding: 10px 14px;
            cursor: pointer;
            font-weight: 700;
            text-decoration: none;
            transition: transform .18s ease, background .18s ease, box-shadow .18s ease;
        }
        .erp-nav a:hover { transform: translateY(-1px); box-shadow: 0 8px 18px rgba(46, 38, 29, 0.08); }
        .erp-nav a.active { background: linear-gradient(180deg, #4b8758, #356f43); color: #fff; border-color: rgba(53, 111, 67, 0.6); }
        html { scroll-behavior: smooth; }
        [id] { scroll-margin-top: 100px; }

        .erp-panel { display: none; margin-top: 14px; }
        .erp-panel.active { display: block; }

        .flash {
            margin-top: 14px;
            padding: 12px 14px;
            border-radius: 14px;
            border: 1px solid var(--line);
            background: var(--panel);
            box-shadow: var(--shadow);
        }
        .flash.ok { border-color: rgba(47, 125, 70, 0.25); color: var(--success); }
        .flash.bad { border-color: rgba(162, 61, 47, 0.25); color: var(--danger); }

        .metrics {
            margin-top: 14px;
            display: grid;
            grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 12px;
        }
        .metric {
            padding: 14px;
            border: 1px solid var(--line);
            border-radius: 16px;
            background: linear-gradient(180deg, rgba(255,250,243,.98), rgba(250,245,236,.98));
            box-shadow: var(--shadow);
        }

        .quick-guide {
            margin-top: 14px;
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
        }
        .guide-item {
            padding: 14px;
            border: 1px solid var(--line);
            border-radius: 16px;
            background: rgba(255, 250, 243, 0.9);
            box-shadow: var(--shadow);
        }
        .guide-step {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 999px;
            background: rgba(53, 111, 67, 0.12);
            color: var(--accent);
            font-weight: 800;
            margin-bottom: 10px;
        }
        .guide-item strong { display: block; margin-bottom: 4px; }
        .guide-item .subtle { line-height: 1.45; }
        .metric .label { font-size: 12px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.05em; }
        .metric .value { font-size: 28px; font-weight: 800; margin-top: 8px; }

        .grid {
            margin-top: 14px;
            display: grid;
            grid-template-columns: 1.1fr 0.9fr;
            gap: 14px;
            align-items: start;
        }
        .stack { display: grid; gap: 14px; }
        .card {
            padding: 16px;
            border: 1px solid var(--line);
            border-radius: 18px;
            background: linear-gradient(180deg, rgba(255,250,243,.98), rgba(248,241,231,.98));
            box-shadow: var(--shadow);
        }
        .card h2 {
            margin: 0 0 12px;
            font-size: 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .subtle { color: var(--muted); font-size: 13px; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .form-grid .full { grid-column: 1 / -1; }
        label { display: block; margin: 0 0 6px; font-size: 12px; font-weight: 700; color: var(--muted); }
        input, select, textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid var(--line);
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.92);
            color: var(--text);
            outline: none;
        }
        textarea { min-height: 98px; resize: vertical; }
        .form-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 12px; flex-wrap: wrap; }

        .table-wrap { overflow: auto; border-radius: 14px; border: 1px solid var(--line); }
        table { width: 100%; border-collapse: collapse; min-width: 860px; background: rgba(255,255,255,0.35); }
        th, td { padding: 11px 12px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); background: rgba(251, 247, 239, 0.9); }
        tr:hover td { background: rgba(53, 111, 67, 0.04); }
        .badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 76px;
            padding: 5px 10px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.04em;
            border: 1px solid transparent;
        }
        .badge.pending { background: rgba(181, 133, 31, 0.15); color: var(--warn); border-color: rgba(181, 133, 31, 0.25); }
        .badge.approved, .badge.green { background: rgba(47, 125, 70, 0.12); color: var(--success); border-color: rgba(47, 125, 70, 0.25); }
        .badge.rejected, .badge.red, .badge.disconnected { background: rgba(162, 61, 47, 0.12); color: var(--danger); border-color: rgba(162, 61, 47, 0.25); }
        .badge.yellow, .badge.partial { background: rgba(181, 133, 31, 0.15); color: var(--warn); border-color: rgba(181, 133, 31, 0.25); }
        .badge.gray { background: rgba(123, 107, 88, 0.10); color: var(--muted); border-color: rgba(123, 107, 88, 0.16); }
        .small-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 7px 11px;
            border-radius: 10px;
            border: 1px solid var(--line);
            background: rgba(255,255,255,0.8);
            cursor: pointer;
            font-weight: 700;
            text-decoration: none;
        }
        .small-btn.danger { background: rgba(162, 61, 47, 0.12); color: var(--danger); border-color: rgba(162, 61, 47, 0.25); }
        .small-btn.safe { background: rgba(47, 125, 70, 0.12); color: var(--success); border-color: rgba(47, 125, 70, 0.25); }
        .row-actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .divider { height: 1px; background: var(--line); margin: 12px 0; }
        .report-grid { margin-top: 14px; display: grid; grid-template-columns: 1fr; gap: 14px; }
        .scroll-box { max-height: 380px; overflow: auto; }
        .room-list { display: grid; gap: 8px; }
        .room-item {
            padding: 10px 12px;
            border: 1px solid var(--line);
            border-radius: 12px;
            background: rgba(255,255,255,0.62);
            display: flex;
            justify-content: space-between;
            gap: 12px;
        }
        .legend {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }
        .legend span {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 999px;
            border: 1px solid var(--line);
            background: rgba(255,255,255,0.75);
            font-size: 12px;
            color: var(--muted);
        }
        .dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
        .dot.green { background: var(--success); }
        .dot.yellow { background: var(--warn); }
        .dot.red { background: var(--danger); }
        .room-item strong { display: block; margin-bottom: 3px; }
        .muted { color: var(--muted); }
        .compact { font-size: 13px; line-height: 1.45; }

        .section-panel { display: none; margin-top: 14px; }
        .section-panel.active { display: block; }

        @media (max-width: 1280px) {
            .metrics { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .grid, .report-grid { grid-template-columns: 1fr; }
            table { min-width: 760px; }
        }
        @media (max-width: 760px) {
            .shell { width: calc(100% - 16px); margin: 8px auto 24px; }
            .hero { flex-direction: column; align-items: flex-start; }
            .form-grid { grid-template-columns: 1fr; }
            .metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
    </style>
</head>
<body>
<div class="shell">
    <header class="hero">
        <div>
            <div class="eyebrow">ERP Integration</div>
            <h1>Building Power Systems Management</h1>
            <p>Customer registration, approval, room assignment, bill generation, cashier payment posting, and overdue notifications are connected to your existing drag-and-drop controller system.</p>
        </div>
        <div class="hero-actions">
            <a class="button-secondary" href="index.php">Back to drag &amp; drop</a>
            <button class="button-secondary" type="button" onclick="location.reload()">Refresh</button>
        </div>
    </header>

    <?php if ($flashMsg !== ''): ?>
        <div class="flash <?= erp_flash_class($flashType) ?>"><?= erp_h($flashMsg) ?></div>
    <?php endif; ?>

    <nav class="erp-nav" aria-label="ERP sections">
        <a class="active" href="#dashboard" data-panel="dashboard">Dashboard</a>
        <a href="#manage" data-panel="manage">Manage</a>
        <a href="#reports" data-panel="reports">Reports</a>
    </nav>

    <section class="erp-panel active" data-panel="dashboard" id="dashboard-panel">
    <section class="metrics" id="dashboard">
        <div class="metric"><div class="label">Customers</div><div class="value"><?= count($customers) ?></div></div>
        <div class="metric"><div class="label">Approved</div><div class="value"><?= $totalApproved ?></div></div>
        <div class="metric"><div class="label">Pending</div><div class="value"><?= $totalPending ?></div></div>
        <div class="metric"><div class="label">Active Rooms</div><div class="value"><?= $totalActiveRooms ?></div></div>
        <div class="metric"><div class="label">Open Bills</div><div class="value"><?= $totalOpenBills ?></div></div>
        <div class="metric"><div class="label">Disconnections</div><div class="value"><?= $totalDisconnections ?></div></div>
    </section>

    <section class="stack" style="margin-top:14px;">
        <article class="card" id="pending-approvals-dashboard">
            <h2>Pending Approvals <span class="badge yellow"><?= count($pendingCustomers) ?></span></h2>
            <p class="subtle compact">These registrations are waiting for approval before room assignment is allowed.</p>
            <div class="scroll-box">
                <table>
                    <thead>
                        <tr><th>Customer</th><th>Type</th><th>Contact</th><th>Status</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($pendingCustomers as $customer): ?>
                        <tr>
                            <td>
                                <strong><?= erp_h($customer['full_name']) ?></strong><br>
                                <span class="subtle"><?= erp_h($customer['address']) ?></span>
                            </td>
                            <td><?= erp_h($customer['customer_type']) ?></td>
                            <td><?= erp_h($customer['contact_no']) ?><br><?= erp_h($customer['email']) ?></td>
                            <td><span class="badge pending">PENDING</span></td>
                            <td>
                                <div class="row-actions">
                                    <form method="post"><input type="hidden" name="action" value="approve_customer"><input type="hidden" name="customer_id" value="<?= (int)$customer['customer_id'] ?>"><button class="small-btn" type="submit">Approve</button></form>
                                    <form method="post"><input type="hidden" name="action" value="reject_customer"><input type="hidden" name="customer_id" value="<?= (int)$customer['customer_id'] ?>"><button class="small-btn" type="submit">Reject</button></form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$pendingCustomers): ?>
                        <tr><td colspan="5" class="subtle">No customers waiting for approval.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </article>

        <article class="card" id="room-summary-dashboard">
            <h2>Room and Controller Summary <span class="badge gray"><?= count($rooms) ?> rooms</span></h2>
            <p class="subtle compact">Each room shows its controller, assigned customer, and whether it is active or still available.</p>
            <div class="room-list scroll-box">
                <?php foreach ($rooms as $room): ?>
                    <?php
                        $assigned = trim((string)$room['customer_name']) !== '-' ? true : false;
                        $statusClass = $assigned ? 'approved' : 'gray';
                    ?>
                    <div class="room-item">
                        <div>
                            <strong><?= erp_h($room['roomnoname']) ?> / <?= erp_h($room['bldgno']) ?></strong>
                            <div class="muted compact">PLC: <?= erp_h($room['ipaddress']) ?> | Model: <?= erp_h($room['controller_name'] ?: '-') ?> | Switches: <?= erp_h($room['switch_count'] ?: '-') ?></div>
                            <div class="muted compact">Assigned: <?= erp_h($room['customer_name']) ?> (<?= erp_h($room['customer_status']) ?>)</div>
                        </div>
                        <div class="row-actions" style="justify-content:flex-end; align-items:flex-start;">
                            <span class="badge <?= $statusClass ?>"><?= $assigned ? 'ASSIGNED' : 'UNASSIGNED' ?></span>
                            <?php if ($assigned): ?>
                                <form method="post" onsubmit="return confirm('Unassign this room?');">
                                    <input type="hidden" name="action" value="unassign_room">
                                    <input type="hidden" name="room_id" value="<?= (int)$room['room_id'] ?>">
                                    <button class="small-btn" type="submit">Unassign</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </article>
    </section>
    </section>

    <section class="erp-panel" data-panel="manage" id="manage-panel">
    <section class="stack" id="manage">
        <article class="card" id="customer-registration">
                <h2>Customer Registration <span class="badge pending">Approval Required</span></h2>
                <p class="subtle compact">Keep it simple: register the customer now, approve later, then assign rooms.</p>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="action" value="register_customer">
                    <div class="form-grid">
                        <div><label>Customer / Home Owner Name</label><input name="full_name" required maxlength="120"></div>
                        <div><label>Customer Type</label><select name="customer_type"><option value="HOMEOWNER">Home Owner</option><option value="ROOM_OWNER">Room Owner</option></select></div>
                        <div><label>Contact No</label><input name="contact_no" maxlength="30"></div>
                        <div><label>Email</label><input name="email" type="email" maxlength="120"></div>
                        <div class="full"><label>Address</label><input name="address" maxlength="255"></div>
                        <div class="full"><label>Notes</label><textarea name="notes" maxlength="255" placeholder="Optional registration note"></textarea></div>
                    </div>
                    <div class="form-actions"><button class="button" type="submit">Register Customer</button></div>
                </form>
        </article>

        <article class="card" id="room-assignment">
                <h2>Room Assignment</h2>
                <p class="subtle compact">Only approved customers can be linked to a room. You can assign more than one room to the same customer.</p>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="action" value="assign_room">
                    <div class="form-grid">
                        <div>
                            <label>Approved Customer</label>
                            <select name="customer_id" required>
                                <option value="">Select customer</option>
                                <?php foreach ($availableCustomers as $customer): ?>
                                    <option value="<?= (int)$customer['customer_id'] ?>"><?= erp_h($customer['full_name']) ?> (<?= erp_h($customer['customer_type']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <div class="subtle compact" style="margin-top:6px;">Only approved customers without an active room are shown here.</div>
                        </div>
                        <div>
                            <label>Room</label>
                            <select name="room_id" required>
                                <option value="">Select room</option>
                                <?php foreach ($availableRooms as $room): ?>
                                    <option value="<?= (int)$room['room_id'] ?>"><?= erp_h($room['roomnoname']) ?> / <?= erp_h($room['bldgno']) ?> (PLC: <?= erp_h($room['ipaddress']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <div class="subtle compact" style="margin-top:6px;">Only unassigned rooms are shown here.</div>
                        </div>
                        <div class="full"><label>Assignment Notes</label><input name="notes" maxlength="255" placeholder="Optional room assignment note"></div>
                    </div>
                    <div class="form-actions"><button class="button" type="submit">Assign Room</button></div>
                </form>
        </article>

        <article class="card" id="billing-generator">
                <h2>Billing Generator <span class="badge green">Power Consumption</span></h2>
                <p class="subtle compact">Use 30 days for a normal cycle or adjust the rate if your site uses a different tariff.</p>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="action" value="generate_bills">
                    <div class="form-grid">
                        <div>
                            <label>Scope</label>
                            <select name="room_id">
                                <option value="0">All assigned rooms</option>
                                <?php foreach ($rooms as $room): ?>
                                    <option value="<?= (int)$room['room_id'] ?>"><?= erp_h($room['roomnoname']) ?> / <?= erp_h($room['bldgno']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div><label>Rate per kWh</label><input name="rate_per_kwh" type="number" min="0" step="0.01" value="12.00"></div>
                        <div><label>Usage Hours per Cycle</label><input name="usage_hours" type="number" min="0" step="0.01" value="240"></div>
                        <div><label>Due in Days</label><input name="due_days" type="number" min="1" step="1" value="30"></div>
                    </div>
                    <div class="form-actions"><button class="button" type="submit">Generate Bills</button></div>
                </form>
        </article>

        <article class="card" id="cashier-payment">
                <h2>Cashier Payment <span class="badge approved">Update Accounts</span></h2>
                <p class="subtle compact">Select a bill, enter the amount (or use Pay full balance), then post payment. Power reconnects automatically when the bill is fully paid.</p>
                <form method="post" autocomplete="off" id="cashierPaymentForm">
                    <input type="hidden" name="action" value="record_payment">
                    <div class="form-grid">
                        <div class="full">
                            <label>Outstanding Bill</label>
                            <select name="bill_id" id="cashierBillSelect" required <?= $billOptions ? '' : 'disabled' ?>>
                                <option value="" data-balance="0"><?= $billOptions ? 'Select a bill' : 'No outstanding bills' ?></option>
                                <?php foreach ($billOptions as $bill): ?>
                                    <?php $balance = max(0, (float)($bill['balance'] ?? ((float)$bill['amount_due'] - (float)$bill['amount_paid']))); ?>
                                    <option value="<?= (int)$bill['bill_id'] ?>" data-balance="<?= erp_h(number_format($balance, 2, '.', '')) ?>" <?= $preselectBillId === (int)$bill['bill_id'] ? 'selected' : '' ?>>
                                        <?= erp_h($bill['full_name']) ?> | <?= erp_h($bill['roomnoname']) ?> / <?= erp_h($bill['bldgno']) ?> | <?= erp_h($bill['billing_period']) ?> | Bal <?= number_format($balance, 2) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (!$billOptions): ?>
                                <div class="subtle compact" style="margin-top:6px;">Assign a customer to a room first — a bill is created automatically.</div>
                            <?php endif; ?>
                        </div>
                        <div>
                            <label>Amount Paid</label>
                            <input name="amount_paid" id="cashierAmountPaid" type="number" min="0.01" step="0.01" required <?= $billOptions ? '' : 'disabled' ?>>
                        </div>
                        <div>
                            <label>Cashier Name</label>
                            <input name="cashier_name" maxlength="120" placeholder="Optional" <?= $billOptions ? '' : 'disabled' ?>>
                        </div>
                        <div class="subtle compact" style="margin-top:6px;">Receipt number is generated automatically.</div>
                    </div>
                    <div class="form-actions">
                        <?php if ($billOptions): ?>
                            <button class="button-secondary" type="button" id="cashierFillBalance" style="margin-right:8px;">Pay full balance</button>
                        <?php endif; ?>
                        <button class="button" type="submit" <?= $billOptions ? '' : 'disabled' ?>>Post Payment</button>
                    </div>
                </form>
        </article>

        <article class="card" id="disconnection-notice-manager">
                <h2>Disconnection Notice Manager <span class="badge yellow">Automatic</span> <span class="badge red"><?= count($pendingDisconnectionNotices) ?> pending</span> <span class="badge green"><?= count($reconnectDisconnectionNotices) ?> ready to reconnect</span></h2>
                <p class="subtle compact">Customers appear here when you assign them to a room. Approve the notice, then disconnect or keep connected. Once disconnected, paying all bills restores power automatically.</p>
                <div class="table-wrap scroll-box">
                    <table>
                        <thead>
                            <tr><th>Customer</th><th>Room</th><th>Status</th><th>Balance</th><th>Overdue</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($disconnectionNotices as $notice): ?>
                            <?php $statusBadge = erp_notice_status_badge($notice); ?>
                            <tr>
                                <td><?= erp_h($notice['full_name']) ?></td>
                                <td><?= erp_h($notice['rooms'] ?: 'No active room') ?></td>
                                <td><span class="badge <?= erp_h($statusBadge['class']) ?>"><?= erp_h($statusBadge['label']) ?></span></td>
                                <td><?= erp_notice_balance_display($notice) ?></td>
                                <td><?= erp_notice_overdue_display($notice) ?></td>
                                <td><?= erp_disconnection_notice_actions($notice) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$disconnectionNotices): ?>
                            <tr><td colspan="6" class="subtle">No disconnection notices yet. Assign an approved customer to a room and they will appear here.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

        </article>
    </section>
    </section>

    <section class="erp-panel" data-panel="reports" id="reports-panel">
    <section class="report-grid" id="reports">
        <article class="card" id="payment-history">
            <h2>Payment History <span class="badge green"><?= count($payments) ?></span></h2>
            <p class="subtle compact">Every posted payment is recorded here with its receipt number so you can audit or reprint it later.</p>
            <div class="table-wrap scroll-box">
                <table>
                    <thead>
                        <tr><th>Receipt</th><th>Customer</th><th>Room</th><th>Amount</th><th>Cashier</th><th>Paid At</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($payments as $payment): ?>
                        <?php $balance = max(0, (float)$payment['amount_due'] - (float)$payment['bill_amount_paid']); ?>
                        <tr>
                            <td>
                                <strong><?= erp_h($payment['receipt_no']) ?></strong><br>
                                <span class="subtle">Bill #<?= (int)$payment['bill_id'] ?></span>
                            </td>
                            <td>
                                <?= erp_h($payment['full_name']) ?><br>
                                <span class="subtle">Period <?= erp_h($payment['billing_period']) ?></span>
                            </td>
                            <td><?= erp_h($payment['roomnoname']) ?> / <?= erp_h($payment['bldgno']) ?></td>
                            <td>
                                <strong>PHP <?= number_format((float)$payment['amount_paid'], 2) ?></strong><br>
                                <span class="subtle">Bal. PHP <?= number_format($balance, 2) ?></span>
                            </td>
                            <td><?= erp_h($payment['cashier_name'] ?: 'Walk-in') ?></td>
                            <td><?= erp_h($payment['paid_at']) ?></td>
                            <td><span class="badge <?= strtolower((string)$payment['status']) ?>"><?= erp_h($payment['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$payments): ?>
                        <tr><td colspan="7" class="subtle">No payment history yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </article>

        <article class="card" id="customer-summary">
            <h2>Customer Summary <span class="badge gray"><?= count($customers) ?></span></h2>
            <div class="legend">
                <span><i class="dot green"></i>Approved</span>
                <span><i class="dot yellow"></i>Pending / 1 month due</span>
                <span><i class="dot red"></i>Disconnection</span>
            </div>
            <div class="table-wrap scroll-box">
                <table>
                    <thead>
                        <tr><th>Customer</th><th>Type</th><th>Status</th><th>Rooms</th><th>Open Bills</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($customers as $customer): ?>
                        <?php $status = strtoupper((string)$customer['registration_status']); ?>
                        <tr>
                            <td>
                                <strong><?= erp_h($customer['full_name']) ?></strong><br>
                                <span class="subtle"><?= erp_h($customer['contact_no']) ?></span><br>
                                <span class="subtle"><?= erp_h($customer['email']) ?></span>
                            </td>
                            <td><?= erp_h($customer['customer_type']) ?></td>
                            <td><span class="badge <?= strtolower($status) ?>"><?= erp_h($status) ?></span></td>
                            <td>
                                <div class="compact"><?= (int)$customer['room_count'] ?> room(s)</div>
                                <div class="subtle compact"><?= erp_h($customer['rooms'] ?: 'No assigned room yet') ?></div>
                            </td>
                            <td>
                                <div class="compact"><?= (int)$customer['open_bills'] ?> open</div>
                                <div class="row-actions" style="margin-top:6px;">
                                    <?php if ((int)$customer['room_count'] === 0 && (int)$customer['open_bills'] === 0): ?>
                                        <form method="post" onsubmit="return confirm('Delete this customer?');">
                                            <input type="hidden" name="action" value="delete_customer">
                                            <input type="hidden" name="customer_id" value="<?= (int)$customer['customer_id'] ?>">
                                            <button class="small-btn" type="submit">Delete</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge gray">Locked</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$customers): ?>
                        <tr><td colspan="5" class="subtle">No customers registered yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </article>

        <article class="card" id="one-month-due">
            <h2>1 Month Due Accounts <span class="badge yellow"><?= count($unpaid30) ?></span></h2>
            <p class="subtle compact">These accounts need a friendly follow-up before they reach the disconnection stage.</p>
            <div class="table-wrap scroll-box">
                <table>
                    <thead>
                        <tr><th>Customer</th><th>Room</th><th>Bill</th><th>Due</th><th>Overdue</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($unpaid30 as $bill): ?>
                        <tr>
                            <td><?= erp_h($bill['full_name']) ?></td>
                            <td><?= erp_h($bill['roomnoname']) ?> / <?= erp_h($bill['bldgno']) ?></td>
                            <td><?= number_format((float)$bill['amount_due'], 2) ?></td>
                            <td><?= erp_h($bill['due_date']) ?></td>
                            <td><span class="badge yellow"><?= (int)$bill['overdue_days'] ?> days</span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$unpaid30): ?>
                        <tr><td colspan="5" class="subtle">No accounts are in the 1 month due range.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </article>

        <article class="card" id="disconnection-notices">
            <h2>Disconnection Notices <span class="badge red"><?= count($pendingDisconnectionNotices) ?> pending</span> <span class="badge yellow"><?= count($approvedDisconnectionNotices) ?> awaiting action</span> <span class="badge green"><?= count($reconnectDisconnectionNotices) ?> ready to reconnect</span></h2>
            <p class="subtle compact">Customers with an assigned room. After a disconnect, paying all outstanding bills turns power back on automatically.</p>
            <div class="table-wrap scroll-box">
                <table>
                    <thead>
                        <tr><th>Customer</th><th>Room</th><th>Balance</th><th>Notice</th><th>Overdue</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($disconnectionNotices as $notice): ?>
                        <?php $statusBadge = erp_notice_status_badge($notice); ?>
                        <tr>
                            <td><?= erp_h($notice['full_name']) ?></td>
                            <td><?= erp_h($notice['rooms'] ?: 'No active room') ?></td>
                            <td><?= erp_notice_balance_display($notice) ?></td>
                            <td><span class="badge <?= erp_h($statusBadge['class']) ?>"><?= erp_h($statusBadge['label']) ?></span></td>
                            <td><?= erp_notice_overdue_display($notice) ?></td>
                            <td><?= erp_disconnection_notice_actions($notice) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$disconnectionNotices): ?>
                        <tr><td colspan="6" class="subtle">No disconnection notices yet. Assign an approved customer to a room and they will appear here.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </article>
    </section>
    </section>
</div>

<script>
(function(){
    const buttons = [...document.querySelectorAll('.erp-nav a[data-panel]')];
    const panels = [...document.querySelectorAll('.erp-panel[data-panel]')];

    function setActive(panelName) {
        const next = panelName || 'dashboard';
        panels.forEach(panel => panel.classList.toggle('active', panel.dataset.panel === next));
        buttons.forEach(button => button.classList.toggle('active', button.dataset.panel === next));
        const target = document.getElementById(next === 'dashboard' ? 'dashboard' : next);
        if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        try { history.replaceState(null, '', '#' + next); } catch (e) {}
    }

    buttons.forEach(button => {
        button.addEventListener('click', event => {
            event.preventDefault();
            setActive(button.dataset.panel);
        });
    });

    const hash = (location.hash || '#dashboard').replace('#', '');
    const initial = panels.some(panel => panel.dataset.panel === hash) ? hash : 'dashboard';
    setActive(initial);

    if (new URLSearchParams(location.search).has('pay_bill')) {
        setActive('manage');
        const cashierCard = document.getElementById('cashier-payment');
        if (cashierCard) {
            setTimeout(() => cashierCard.scrollIntoView({ behavior: 'smooth', block: 'start' }), 120);
        }
    }
})();
</script>

<script>
(function () {
    const billSelect = document.getElementById('cashierBillSelect');
    const amountInput = document.getElementById('cashierAmountPaid');
    const fillButton = document.getElementById('cashierFillBalance');
    if (!billSelect || !amountInput) {
        return;
    }

    function selectedBalance() {
        const option = billSelect.options[billSelect.selectedIndex];
        return parseFloat(option?.dataset.balance || '0') || 0;
    }

    function fillBalance() {
        const balance = selectedBalance();
        if (balance > 0) {
            amountInput.value = balance.toFixed(2);
        }
    }

    billSelect.addEventListener('change', fillBalance);
    if (fillButton) {
        fillButton.addEventListener('click', fillBalance);
    }

    if (billSelect.value) {
        fillBalance();
    }
})();
</script>

<!-- Receipt toast + modal -->
<div id="toastContainer" style="position:fixed;right:18px;top:18px;z-index:9999;display:flex;flex-direction:column;gap:10px;"></div>

<div id="receiptModal" style="position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);background:#fff;border-radius:12px;padding:18px;min-width:300px;box-shadow:0 18px 40px rgba(0,0,0,0.18);display:none;z-index:10000;">
    <h3 style="margin:0 0 8px;color:var(--accent);">Payment Receipt</h3>
    <div style="margin-bottom:12px;">Receipt No: <strong id="receiptNoDisplay"></strong></div>
    <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button id="receiptPrint" class="button-secondary" style="padding:8px 12px;border-radius:8px;">Print</button>
        <button id="receiptClose" class="button" style="padding:8px 12px;border-radius:8px;">Close</button>
    </div>
</div>

<script>
(function(){
    const receiptData = <?= json_encode($receiptData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;

    function showToast(type, msg) {
        const c = document.getElementById('toastContainer');
        const el = document.createElement('div');
        el.textContent = msg;
        el.style.padding = '10px 14px';
        el.style.borderRadius = '10px';
        el.style.minWidth = '180px';
        el.style.boxShadow = '0 8px 18px rgba(0,0,0,0.12)';
        el.style.color = type === 'error' ? '#7a1f16' : '#073b1b';
        el.style.background = type === 'error' ? 'rgba(255,235,230,0.96)' : 'rgba(237,251,241,0.96)';
        c.appendChild(el);
        setTimeout(()=>{ el.style.transition = 'opacity .35s ease'; el.style.opacity = '0'; setTimeout(()=>c.removeChild(el), 360); }, 4500);
    }

    function clearReceiptQueryParams() {
        if (!window.history || !window.history.replaceState) {
            return;
        }

        const url = new URL(window.location.href);
        url.searchParams.delete('type');
        url.searchParams.delete('msg');
        url.searchParams.delete('receipt');
        window.history.replaceState({}, '', url.pathname + url.hash);
    }

    function openReceiptModal(receipt) {
        if (!receipt) return;
        const modal = document.getElementById('receiptModal');
        const disp = document.getElementById('receiptNoDisplay');
        disp.textContent = receipt.receipt_no || receipt;
        modal.style.display = 'block';
        showToast('ok', 'Receipt generated: ' + (receipt.receipt_no || receipt));
        clearReceiptQueryParams();
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function buildReceiptHtml(data) {
        const receiptNo = escapeHtml(data.receipt_no || '');
        const customerName = escapeHtml(data.full_name || '');
        const customerType = escapeHtml(data.customer_type || '');
        const roomLabel = escapeHtml((data.roomnoname || '') + ' / ' + (data.bldgno || ''));
        const billId = escapeHtml(data.bill_id || '');
        const period = escapeHtml(data.billing_period || '');
        const paidAt = escapeHtml(data.paid_at || '');
        const cashier = escapeHtml(data.cashier_name || 'Walk-in');
        const remarks = escapeHtml(data.remarks || '');
        const status = escapeHtml(data.status || '');
        const amountDue = Number(data.amount_due || 0).toFixed(2);
        const paymentAmount = Number(data.payment_amount || 0).toFixed(2);
        const balance = Math.max(0, Number(data.amount_due || 0) - Number(data.bill_amount_paid || 0)).toFixed(2);
        const consumption = Number(data.consumption_kwh || 0).toFixed(2);
        const rate = Number(data.rate_per_kwh || 0).toFixed(2);

        return '<!doctype html><html><head><meta charset="utf-8"><title>Receipt ' + receiptNo + '</title>' +
            '<style>' +
            'body{margin:0;padding:18px;font-family:"Segoe UI",Arial,sans-serif;background:#f4f1ea;color:#171717;}' +
            '.receipt{width:320px;max-width:100%;margin:0 auto;background:#fff;border:1px solid #d8d1c8;border-radius:14px;padding:18px;box-shadow:0 12px 32px rgba(0,0,0,.08);}' +
            '.title{text-align:center;font-size:22px;font-weight:800;letter-spacing:.04em;margin:0;}' +
            '.sub{text-align:center;color:#666;font-size:12px;margin:4px 0;}' +
            '.divider{border-top:1px dashed #c9c0b7;margin:14px 0;}' +
            '.row{display:flex;justify-content:space-between;gap:12px;font-size:13px;line-height:1.5;margin:3px 0;}' +
            '.row strong{font-weight:700;}' +
            '.totals{margin-top:10px;border-top:1px dashed #c9c0b7;padding-top:10px;}' +
            '.total-row{display:flex;justify-content:space-between;gap:12px;font-size:14px;font-weight:700;margin:4px 0;}' +
            '.footer{text-align:center;color:#666;font-size:11px;margin-top:14px;line-height:1.45;}' +
            '</style></head><body>' +
            '<div class="receipt">' +
            '<p class="title">Power Receipt</p>' +
            '<div class="sub">Building Power Systems Management</div>' +
            '<div class="sub">Official Payment Acknowledgment</div>' +
            '<div class="divider"></div>' +
            '<div class="row"><span>Receipt No</span><strong>' + receiptNo + '</strong></div>' +
            '<div class="row"><span>Paid At</span><span>' + paidAt + '</span></div>' +
            '<div class="row"><span>Cashier</span><span>' + cashier + '</span></div>' +
            '<div class="divider"></div>' +
            '<div class="row"><span>Customer</span><span>' + customerName + '</span></div>' +
            '<div class="row"><span>Type</span><span>' + customerType + '</span></div>' +
            '<div class="row"><span>Room</span><span>' + roomLabel + '</span></div>' +
            '<div class="row"><span>Bill ID</span><span>#' + billId + '</span></div>' +
            '<div class="row"><span>Billing Period</span><span>' + period + '</span></div>' +
            '<div class="row"><span>Status</span><span>' + status + '</span></div>' +
            '<div class="divider"></div>' +
            '<div class="row"><span>Consumption</span><span>' + consumption + ' kWh</span></div>' +
            '<div class="row"><span>Rate</span><span>' + rate + ' / kWh</span></div>' +
            '<div class="row"><span>Amount Paid</span><strong>PHP ' + paymentAmount + '</strong></div>' +
            '<div class="row"><span>Amount Due</span><span>PHP ' + amountDue + '</span></div>' +
            '<div class="totals"><div class="total-row"><span>Balance</span><span>PHP ' + balance + '</span></div></div>' +
            (remarks ? '<div class="divider"></div><div class="row"><span>Remarks</span><span>' + remarks + '</span></div>' : '') +
            '<div class="divider"></div>' +
            '<div class="footer">Thank you for your payment.<br>Please keep this receipt for your records.</div>' +
            '</div></body></html>';
    }

    document.getElementById('receiptClose').addEventListener('click', function(){
        document.getElementById('receiptModal').style.display = 'none';
        clearReceiptQueryParams();
    });
    document.getElementById('receiptPrint').addEventListener('click', function(){
        const html = buildReceiptHtml(receiptData || { receipt_no: document.getElementById('receiptNoDisplay').textContent });
        const w = window.open('', '_blank');
        if (w) {
            w.addEventListener('load', function() {
                w.focus();
                w.print();
            }, { once: true });
            w.document.write(html);
            w.document.close();
        } else {
            alert('Popup blocked: please allow popups to print the receipt.');
        }
    });

    // If server provided a receipt via query param, show it
    if (receiptData) {
        openReceiptModal(receiptData);
    } else {
        var serverReceipt = <?= json_encode($receipt) ?> || '';
        if (serverReceipt) {
            openReceiptModal(serverReceipt);
        }
    }
})();
</script>

</body>
</html>
