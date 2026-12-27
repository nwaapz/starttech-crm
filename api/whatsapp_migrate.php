<?php
/** Authenticated one-purpose schema migration; POST only. */
declare(strict_types=1);

require_once __DIR__ . '/whatsapp_auth.php';

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    json_error('Only POST is allowed', 405);
}
whatsapp_require_token();

require_once __DIR__ . '/whatsapp_schema.php';
try {
    $conn = payamesh_mysqli();
    if (table_exists($conn, 'serial_groups') && table_exists($conn, 'old_serials')
        && column_exists($conn, 'old_serials', 'lan_group_id')
        && column_exists($conn, 'old_serials', 'phone')) {
        json_out(['ok' => true, 'changes' => [], 'message' => 'CRM serial cards already use old_serials.phone; no migration is needed.']);
    }
    $changes = whatsapp_ensure_products_schema($conn);
} catch (Throwable $e) {
    error_log('[whatsapp migration] ' . $e->getMessage());
    // The endpoint is already Bearer authenticated. Return the database error
    // so an administrator without shell access can diagnose missing privileges
    // or an unexpected schema without reading the server log.
    json_out([
        'error' => 'WhatsApp migration failed',
        'detail' => substr($e->getMessage(), 0, 300),
    ], 500);
}
json_out(['ok' => true, 'changes' => $changes]);
