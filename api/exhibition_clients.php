<?php
declare(strict_types=1);

function exhibition_clients_ensure_table(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS exhibition_clients (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        request_id VARCHAR(36) NULL,
        phone VARCHAR(32) NOT NULL,
        name VARCHAR(180) NOT NULL DEFAULT '',
        answers_json MEDIUMTEXT NOT NULL,
        card_image LONGBLOB NULL,
        card_mime VARCHAR(40) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_exhibition_clients_phone (phone),
        INDEX idx_exhibition_clients_created (created_at),
        UNIQUE KEY uq_exhibition_request (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($conn->error !== '') json_error('Unable to prepare exhibition client storage', 500);
    if (!column_exists($conn, 'exhibition_clients', 'request_id')) {
        $conn->query('ALTER TABLE exhibition_clients ADD COLUMN request_id VARCHAR(36) NULL, ADD UNIQUE KEY uq_exhibition_request (request_id)');
    }
}

function crm_handle_exhibition_client_public(mysqli $conn, string $method, string $path): bool
{
    if ($path === '/exhibition-clients' && $method === 'POST') {
        exhibition_clients_ensure_table($conn);
        $body = body_json();
        $answers = $body['answers'] ?? null;
        if (!is_array($answers)) json_error('Survey answers are required', 400);
        $phone = preg_replace('/[^0-9+]/', '', (string) ($answers['شماره تلفن'] ?? '')) ?? '';
        if (strlen(preg_replace('/\D/', '', $phone) ?? '') < 10) json_error('A valid phone number is required', 400);
        $name = trim((string) ($answers['نام و نام خانوادگی'] ?? ''));
        $json = json_encode($answers, JSON_UNESCAPED_UNICODE);
        if ($json === false) json_error('Invalid survey data', 400);
        $requestId = isset($body['requestId']) ? (string) $body['requestId'] : null;
        if ($requestId !== null && !preg_match('/^[a-f0-9-]{36}$/i', $requestId)) json_error('Invalid request ID', 400);
        $stmt = $conn->prepare('INSERT INTO exhibition_clients (phone, name, answers_json, request_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
        if (!$stmt) json_error('Could not save survey', 500);
        $stmt->bind_param('ssss', $phone, $name, $json, $requestId);
        if (!$stmt->execute()) json_error('Could not save survey', 500);
        json_out(['clientId' => (string) $stmt->insert_id]);
    }

    if (preg_match('#^/exhibition-clients/(\d+)/card$#', $path, $match) && $method === 'POST') {
        exhibition_clients_ensure_table($conn);
        $id = (int) $match[1];
        if ($id < 1 || !isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) json_error('Card image is required', 400);
        $file = $_FILES['photo'];
        if ((int) $file['size'] > 8 * 1024 * 1024) json_error('Image must be 8 MB or smaller', 413);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) json_error('Use a JPG, PNG, or WebP image', 400);
        $bytes = file_get_contents($file['tmp_name']);
        $check = $conn->prepare('SELECT id FROM exhibition_clients WHERE id=?');
        $check->bind_param('i', $id);
        $check->execute();
        if (!stmt_fetch_assoc($check)) json_error('Client record not found', 404);
        $check->close();
        $stmt = $conn->prepare('UPDATE exhibition_clients SET card_image=?, card_mime=? WHERE id=?');
        if (!$stmt) json_error('Could not save card image', 500);
        $stmt->bind_param('bsi', $unused, $mime, $id);
        $unused = null;
        $stmt->send_long_data(0, $bytes);
        if (!$stmt->execute()) json_error('Could not save card image', 500);
        json_out(['saved' => true]);
    }
    return false;
}

function crm_handle_exhibition_clients_admin(mysqli $conn, string $method, string $path): bool
{
    if (strpos($path, '/exhibition-clients') !== 0) return false;
    exhibition_clients_ensure_table($conn);
    if ($path === '/exhibition-clients' && $method === 'GET') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 30)));
        $search = '%' . trim((string) ($_GET['search'] ?? '')) . '%';
        $stmt = $conn->prepare('SELECT id, phone, name, answers_json, card_mime, created_at FROM exhibition_clients WHERE (? = "%%" OR CAST(id AS CHAR) LIKE ? OR phone LIKE ? OR name LIKE ? OR answers_json LIKE ?) ORDER BY id DESC LIMIT ? OFFSET ?');
        $offset = ($page - 1) * $limit;
        $stmt->bind_param('sssssii', $search, $search, $search, $search, $search, $limit, $offset);
        $stmt->execute();
        $result = $stmt->get_result();
        $items = [];
        while ($row = $result->fetch_assoc()) {
            $row['answers'] = json_decode((string) $row['answers_json'], true) ?: [];
            unset($row['answers_json']);
            $items[] = $row;
        }
        json_out(['items' => $items, 'page' => $page, 'limit' => $limit]);
    }
    if (preg_match('#^/exhibition-clients/(\d+)/card$#', $path, $match) && $method === 'GET') {
        $stmt = $conn->prepare('SELECT card_image, card_mime FROM exhibition_clients WHERE id=? AND card_image IS NOT NULL');
        $id = (int) $match[1];
        $stmt->bind_param('i', $id); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) json_error('Card image not found', 404);
        header('Content-Type: ' . $row['card_mime']);
        header('Cache-Control: private, max-age=300');
        echo $row['card_image'];
        return true;
    }
    return false;
}
