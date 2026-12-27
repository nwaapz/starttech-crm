<?php
/** Read-only WhatsApp recipient API using the CRM's actual serial-card tables. */
declare(strict_types=1);

require_once __DIR__ . '/whatsapp_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_error('Only GET is allowed', 405);
}
whatsapp_require_token();
// Reuse the dashboard's card formatting and legacy IDs without running its schema setup.
require_once __DIR__ . '/serials_write.php';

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

$phoneFilter = "s.phone IS NOT NULL AND s.phone REGEXP '[1-9]'";
$category = column_exists($conn, $table, 'category') ? 's.category' : "'end_user_client'";
if ($action === 'groups') {
    $result = $conn->query('SELECT * FROM serial_groups ORDER BY created_at DESC, id DESC');
    if (!$result) {
        json_error('Could not load CRM groups', 500);
    }
    $cards = iterator_to_array($result, false);
    // Keep the dashboard's inventory counts separate from WhatsApp's phone filter.
    $cacheKey = 'wa_card_counts_' . $table . '_' . md5(json_encode(array_column($cards, 'id')));
    $counts = crm_cache_get($cacheKey, 120);
    if ($counts === null) {
        $result = $conn->query(
            "SELECT g.id AS gid, CASE WHEN g.id IS NULL THEN $category ELSE '' END AS legacy_category,
                    COUNT(*) AS total, SUM(CASE WHEN $phoneFilter THEN 1 ELSE 0 END) AS used
             FROM `$table` s LEFT JOIN serial_groups g ON g.id = s.lan_group_id
             GROUP BY g.id, legacy_category"
        );
        if (!$result) {
            json_error('Could not count registered phones', 500);
        }
        $counts = iterator_to_array($result, false);
        crm_cache_set($cacheKey, $counts);
    }
    $byId = [];
    $legacy = [];
    foreach ($counts as $row) {
        if ($row['gid'] !== null) {
            $byId[(int) $row['gid']] = $row;
        } elseif (in_array($row['legacy_category'], ['end_user_client', 'seller_to_end_user'], true)) {
            $legacy[] = ['category' => $row['legacy_category']] + $row;
        }
    }
    $items = [];
    foreach ($cards as $card) {
        $count = $byId[(int) $card['id']] ?? [];
        $items[] = sw_group_to_api($card, (int) ($count['total'] ?? 0), (int) ($count['used'] ?? 0));
    }
    sw_append_legacy_inventory_cards($conn, $table, $items, $legacy);
    $groups = [];
    foreach ($items as $row) {
        $createdMs = $row['createdAt'];
        $groups[] = [
            'id' => (int) $row['id'],
            'rangeLabel' => $row['rangeLabel'],
            'time' => $createdMs > 0 ? gmdate('Y-m-d H:i:s', (int) floor($createdMs / 1000)) . ' UTC' : '',
            'total' => $row['used'],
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
$legacyCategory = sw_legacy_category_for_group_id($groupId);
if ($legacyCategory !== null) {
    $source = "`$table` s";
    $membership = sw_ungrouped_sql($table) . " AND $category = ?";
    $description = "''";
} else {
    $source = "`$table` s JOIN serial_groups g ON g.id = s.lan_group_id";
    $membership = 'g.id = ?';
    $description = 'g.description';
}
$stmt = $conn->prepare(
    "SELECT s.id, s.serial, s.phone AS phone_number, $description AS description
     FROM $source
     WHERE $membership AND s.id > ? AND $phoneFilter
     ORDER BY s.id LIMIT ?"
);
if (!$stmt) {
    json_error('Could not prepare recipient query', 500);
}
if ($legacyCategory !== null) {
    $stmt->bind_param('sii', $legacyCategory, $afterId, $fetchLimit);
} else {
    $stmt->bind_param('iii', $groupId, $afterId, $fetchLimit);
}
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
