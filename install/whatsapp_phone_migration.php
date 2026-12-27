<?php
/**
 * Idempotent CRM migration for the WhatsApp recipient API.
 * CLI: php install/whatsapp_phone_migration.php
 */
declare(strict_types=1);

require_once __DIR__ . '/schema_helpers.php';

header('Content-Type: text/plain; charset=utf-8');
$conn = payamesh_mysqli();
$tableCheck = $conn->query("SHOW TABLES LIKE 'products'");
if (!$tableCheck || $tableCheck->num_rows === 0) {
    throw new RuntimeException('The products table does not exist. Create/import the CRM schema first.');
}

$addedColumn = payamesh_add_column_if_missing(
    $conn,
    'products',
    'phone_number',
    'phone_number VARCHAR(32) NULL AFTER `serial`'
);

$indexCheck = $conn->query("SHOW INDEX FROM `products` WHERE Key_name = 'idx_products_serial'");
$addedIndex = !$indexCheck || $indexCheck->num_rows === 0;
if ($addedIndex && !$conn->query('ALTER TABLE `products` ADD INDEX `idx_products_serial` (`serial`)')) {
    throw new RuntimeException('Could not add idx_products_serial: ' . $conn->error);
}

echo 'phone_number column: ' . ($addedColumn ? 'added' : 'already present') . PHP_EOL;
echo 'idx_products_serial: ' . ($addedIndex ? 'added' : 'already present') . PHP_EOL;
echo 'Populate products.phone_number with international-format numbers before using the client.' . PHP_EOL;
