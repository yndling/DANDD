<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$DB_HOST = '127.0.0.1';
$DB_USER = 'root';
$DB_PASS = '';
$DB_NAME = 'plc_system';

try {
    $conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    http_response_code(500);
    echo 'DB connection failed.';
    exit;
}

function db_fetch_all(mysqli_stmt $stmt): array {
    $res = $stmt->get_result();
    if (!$res) return [];
    return $res->fetch_all(MYSQLI_ASSOC) ?: [];
}

function is_valid_ip(string $ip): bool {
    return filter_var($ip, FILTER_VALIDATE_IP) !== false;
}

function post_str(string $key, int $maxLen = 255): string {
    $v = $_POST[$key] ?? '';
    if (!is_string($v)) $v = '';
    $v = trim($v);
    if (strlen($v) > $maxLen) $v = substr($v, 0, $maxLen);
    return $v;
}

function post_int(string $key): int {
    $v = $_POST[$key] ?? 0;
    if (is_string($v) && $v !== '') return (int)$v;
    if (is_int($v)) return $v;
    return (int)$v;
}

function post_float(string $key): float {
    $v = $_POST[$key] ?? 0;
    if (is_string($v) && $v !== '') return (float)$v;
    if (is_float($v) || is_int($v)) return (float)$v;
    return (float)$v;
}

function json_response(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function error_redirect(string $msg): void {
    header('Location: index.php?error=' . urlencode($msg));
    exit;
}

function ok_redirect(string $msg): void {
    header('Location: index.php?success=' . urlencode($msg));
    exit;
}
