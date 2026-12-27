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
    $changes = whatsapp_ensure_products_schema(payamesh_mysqli());
} catch (Throwable $e) {
    error_log('[whatsapp migration] ' . $e->getMessage());
    json_error('WhatsApp migration failed. Check the server error log and database ALTER permission.', 500);
}
json_out(['ok' => true, 'changes' => $changes]);
