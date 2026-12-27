<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/api/bootstrap.php';

$conn = payamesh_mysqli();
require_once dirname(__DIR__) . '/api/share_links_store.php';
share_links_ensure_schema($conn);

echo "WhatsApp share links schema is ready.\n";
