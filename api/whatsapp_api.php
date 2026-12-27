<?php
/**
 * Read-only API for the Windows CRM WhatsApp client.
 *
 * Authentication is deliberately separate from CRM browser sessions. Configure
 * CRM_WHATSAPP_API_TOKEN (or CRM_WHATSAPP_API_TOKEN_FILE) on the server; never
 * commit the token to this repository.
 */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_error('Only GET is allowed', 405);
}

function whatsapp_api_secret(): string
{
    $fromEnv = getenv('CRM_WHATSAPP_API_TOKEN');
    if (is_string($fromEnv) && trim($fromEnv) !== '') {
        return trim($fromEnv);
    }
    $file = getenv('CRM_WHATSAPP_API_TOKEN_FILE');
    $path = is_string($file) && trim($file) !== ''
        ? trim($file)
        : dirname(__DIR__) . '/config/whatsapp_api_token';
    if (is_file($path) && is_readable($path)) {
        $contents = file_get_contents($path);
        return is_string($contents) ? trim($contents) : '';
    }
    return '';
}

$expected = whatsapp_api_secret();
if ($expected === '' || strlen($expected) < 32) {
    json_error('WhatsApp API token is not configured on the server', 500);
}
$provided = bearer_token();
if ($provided === null || !hash_equals($expected, $provided)) {
    json_error('Invalid credentials', 401);
}

$action = trim((string) ($_GET['action'] ?? ''));
if (!in_array($action, ['groups', 'recipients'], true)) {
    json_error('action must be groups or recipients', 400);
}

$conn = payamesh_mysqli();
if (!table_exists($conn, 'products')) {
    json_error('CRM products table was not found', 500);
}
if (!column_exists($conn, 'products', 'phone_number')) {
    json_error('products.phone_number is missing; run install/whatsapp_phone_migration.php', 500);
}
if (!column_exists($conn, 'products', 'serial') || !column_exists($conn, 'products', 'time')) {
    json_error('products.serial and products.time are required', 500);
}
$description = column_exists($conn, 'products', 'description') ? '`description`' : "''";

if ($action === 'groups') {
    $result = $conn->query(
        "SELECT `time`, COUNT(*) AS total, MIN($description) AS description
         FROM `products`
         GROUP BY `time`
         ORDER BY `time` DESC"
    );
    if (!$result) {
        json_error('Could not load CRM groups', 500);
    }
    $groups = [];
    while ($row = $result->fetch_assoc()) {
        $groups[] = [
            'time' => (string) ($row['time'] ?? ''),
            'total' => (int) ($row['total'] ?? 0),
            'description' => (string) ($row['description'] ?? ''),
        ];
    }
    json_out(['groups' => $groups]);
}

$groupTime = trim((string) ($_GET['time'] ?? ''));
if ($groupTime === '') {
    json_error('time is required', 400);
}
$stmt = $conn->prepare(
    "SELECT `serial`, `phone_number`, $description AS `description`
     FROM `products` WHERE `time` = ? ORDER BY `serial`"
);
if (!$stmt) {
    json_error('Could not prepare recipient query', 500);
}
$stmt->bind_param('s', $groupTime);
if (!$stmt->execute()) {
    $stmt->close();
    json_error('Could not load CRM recipients', 500);
}
$rows = stmt_fetch_all_assoc($stmt);
$stmt->close();
$recipients = [];
foreach ($rows as $row) {
    $recipients[] = [
        'serial' => (string) ($row['serial'] ?? ''),
        'phone_number' => (string) ($row['phone_number'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
    ];
}
json_out(['recipients' => $recipients]);
