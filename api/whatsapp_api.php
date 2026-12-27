<?php
/** Read-only WhatsApp recipient API using the CRM's actual serial-card tables. */
declare(strict_types=1);

require_once __DIR__ . '/whatsapp_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_error('Only GET is allowed', 405);
}
whatsapp_require_token();

$action = trim((string) ($_GET['action'] ?? ''));
if (!in_array($action, ['groups', 'recipients'], true)) {
    json_error('action must be groups or recipients', 400);
}

$conn = payamesh_mysqli();
if (!table_exists($conn, 'serial_groups')) {
    json_error('CRM serial_groups table was not found', 500);
}
$table = serials_table($conn);
foreach (['id', 'serial', 'phone', 'lan_group_id'] as $required) {
    if (!column_exists($conn, $table, $required)) {
        json_error("$table.$required is missing", 500);
    }
}

if ($action === 'groups') {
    $result = $conn->query(
        "SELECT g.id, g.created_at, g.description,
                (SELECT COUNT(*) FROM `$table` s WHERE s.lan_group_id = g.id
                 AND s.phone IS NOT NULL AND s.phone REGEXP '[1-9]') AS total
         FROM serial_groups g ORDER BY g.created_at DESC, g.id DESC"
    );
    if (!$result) {
        json_error('Could not load CRM groups', 500);
    }
    $groups = [];
    while ($row = $result->fetch_assoc()) {
        $createdMs = (int) ($row['created_at'] ?? 0);
        $groups[] = [
            'id' => (int) $row['id'],
            'time' => $createdMs > 0 ? gmdate('Y-m-d H:i:s', (int) floor($createdMs / 1000)) . ' UTC' : '',
            'total' => (int) $row['total'],
            'description' => (string) ($row['description'] ?? ''),
        ];
    }
    json_out(['groups' => $groups]);
}

$rawGroupId = (string) ($_GET['group_id'] ?? '');
if ($rawGroupId === '' || !ctype_digit($rawGroupId) || (int) $rawGroupId < 1) {
    json_error('group_id must be a positive integer', 400);
}
$groupId = (int) $rawGroupId;
$rawAfter = (string) ($_GET['after_id'] ?? '0');
$rawLimit = (string) ($_GET['limit'] ?? '200');
if (!ctype_digit($rawAfter) || !ctype_digit($rawLimit) || (int) $rawLimit < 1 || (int) $rawLimit > 500) {
    json_error('after_id must be nonnegative and limit must be between 1 and 500', 400);
}
$afterId = (int) $rawAfter;
$limit = (int) $rawLimit;
$fetchLimit = $limit + 1;
$stmt = $conn->prepare(
    "SELECT s.id, s.serial, s.phone AS phone_number, g.description
     FROM `$table` s JOIN serial_groups g ON g.id = s.lan_group_id
     WHERE g.id = ? AND s.id > ? AND s.phone IS NOT NULL AND s.phone REGEXP '[1-9]'
     ORDER BY s.id LIMIT ?"
);
if (!$stmt) {
    json_error('Could not prepare recipient query', 500);
}
$stmt->bind_param('iii', $groupId, $afterId, $fetchLimit);
if (!$stmt->execute()) {
    $stmt->close();
    json_error('Could not load CRM recipients', 500);
}
$rows = stmt_fetch_all_assoc($stmt);
$stmt->close();
$hasMore = count($rows) > $limit;
if ($hasMore) {
    array_pop($rows);
}
$nextAfter = $hasMore ? (int) $rows[count($rows) - 1]['id'] : null;
$recipients = [];
foreach ($rows as $row) {
    $recipients[] = [
        'serial' => (string) ($row['serial'] ?? ''),
        'phone_number' => (string) ($row['phone_number'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
    ];
}
json_out(['recipients' => $recipients, 'next_after_id' => $nextAfter]);
