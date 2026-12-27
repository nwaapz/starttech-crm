<?php
/** Idempotent schema update shared by the CLI and authenticated POST endpoint. */
declare(strict_types=1);

/** @return array{phone_number:string,idx_products_serial:string} */
function whatsapp_ensure_products_schema(mysqli $conn): array
{
    $tableCheck = $conn->query("SHOW TABLES LIKE 'products'");
    if (!$tableCheck || $tableCheck->num_rows === 0) {
        throw new RuntimeException('The products table does not exist. Create/import the CRM schema first.');
    }

    $columnCheck = $conn->query("SHOW COLUMNS FROM `products` LIKE 'serial'");
    if (!$columnCheck || $columnCheck->num_rows === 0) {
        throw new RuntimeException('The products.serial column does not exist.');
    }

    $phoneCheck = $conn->query("SHOW COLUMNS FROM `products` LIKE 'phone_number'");
    if ($phoneCheck === false) {
        throw new RuntimeException('Could not inspect products.phone_number.');
    }
    $addedColumn = $phoneCheck->num_rows === 0;
    if ($addedColumn && !$conn->query('ALTER TABLE `products` ADD COLUMN `phone_number` VARCHAR(32) NULL AFTER `serial`')) {
        throw new RuntimeException('Could not add products.phone_number. Check database ALTER permission.');
    }

    $indexCheck = $conn->query("SHOW INDEX FROM `products` WHERE Key_name = 'idx_products_serial'");
    if ($indexCheck === false) {
        throw new RuntimeException('Could not inspect idx_products_serial.');
    }
    $addedIndex = $indexCheck->num_rows === 0;
    if ($addedIndex && !$conn->query('ALTER TABLE `products` ADD INDEX `idx_products_serial` (`serial`)')) {
        throw new RuntimeException('Could not add idx_products_serial. Check database ALTER permission.');
    }

    return [
        'phone_number' => $addedColumn ? 'added' : 'already present',
        'idx_products_serial' => $addedIndex ? 'added' : 'already present',
    ];
}
