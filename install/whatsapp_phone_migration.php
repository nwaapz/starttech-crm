<?php
/**
 * Idempotent CRM migration for the WhatsApp recipient API.
 * CLI: php install/whatsapp_phone_migration.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/api/whatsapp_schema.php';

header('Content-Type: text/plain; charset=utf-8');
$conn = payamesh_mysqli();
$changes = whatsapp_ensure_products_schema($conn);

echo 'phone_number column: ' . $changes['phone_number'] . PHP_EOL;
echo 'idx_products_serial: ' . $changes['idx_products_serial'] . PHP_EOL;
echo 'Populate products.phone_number with international-format numbers before using the client.' . PHP_EOL;
