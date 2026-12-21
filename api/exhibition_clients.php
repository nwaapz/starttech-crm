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
        event_id BIGINT UNSIGNED NULL,
        UNIQUE KEY uq_exhibition_request (request_id),
        INDEX idx_exhibition_clients_event (event_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($conn->error !== '') json_error('Unable to prepare exhibition client storage', 500);
    if (!column_exists($conn, 'exhibition_clients', 'request_id')) {
        $conn->query('ALTER TABLE exhibition_clients ADD COLUMN request_id VARCHAR(36) NULL, ADD UNIQUE KEY uq_exhibition_request (request_id)');
    }
    if (!column_exists($conn, 'exhibition_clients', 'event_id')) {
        $conn->query('ALTER TABLE exhibition_clients ADD COLUMN event_id BIGINT UNSIGNED NULL, ADD INDEX idx_exhibition_clients_event (event_id)');
    }
    $conn->query("CREATE TABLE IF NOT EXISTS exhibition_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(180) NOT NULL,
        location VARCHAR(180) NOT NULL DEFAULT '',
        starts_on DATE NULL,
        ends_on DATE NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_exhibition_events_enabled (enabled),
        INDEX idx_exhibition_events_dates (starts_on, ends_on)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($conn->error !== '') json_error('Unable to prepare exhibition event storage', 500);
}

function exhibition_event_row(array $row): array {
    return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'location' => (string)($row['location'] ?? ''), 'startsOn' => $row['starts_on'] ?? null, 'endsOn' => $row['ends_on'] ?? null, 'enabled' => (bool)$row['enabled']];
}

function exhibition_sms_phone(string $phone): string {
    $phone = strtr($phone, array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')));
    $phone = preg_replace('/[^0-9]/', '', $phone);
    if (strpos($phone, '0098') === 0) $phone = '0' . substr($phone, 4);
    elseif (strpos($phone, '98') === 0) $phone = '0' . substr($phone, 2);
    elseif (strlen($phone) === 10 && $phone[0] === '9') $phone = '0' . $phone;
    return preg_match('/^09[0-9]{9}$/', $phone) ? $phone : '';
}

function crm_handle_exhibition_client_public(mysqli $conn, string $method, string $path): bool
{
    if ($path === '/exhibition-events' && $method === 'GET') {
        exhibition_clients_ensure_table($conn);
        $result = $conn->query('SELECT id,name,location,starts_on,ends_on,enabled FROM exhibition_events WHERE enabled=1 ORDER BY starts_on IS NULL, starts_on DESC, id DESC');
        $items = [];
        while ($row = $result->fetch_assoc()) $items[] = exhibition_event_row($row);
        json_out(['items' => $items]);
    }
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
        $eventId = isset($body['eventId']) && $body['eventId'] !== '' ? (int)$body['eventId'] : null;
        if ($eventId !== null) {
            $eventCheck = $conn->prepare('SELECT id FROM exhibition_events WHERE id=? AND enabled=1');
            $eventCheck->bind_param('i', $eventId); $eventCheck->execute();
            if (!stmt_fetch_assoc($eventCheck)) json_error('Selected event is not available', 400);
            $eventCheck->close();
        }
        $stmt = $conn->prepare('INSERT INTO exhibition_clients (phone, name, answers_json, request_id, event_id) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
        if (!$stmt) json_error('Could not save survey', 500);
        $stmt->bind_param('ssssi', $phone, $name, $json, $requestId, $eventId);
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
    if ($path === '/exhibition-events' && $method === 'GET') {
        exhibition_clients_ensure_table($conn);
        $result = $conn->query('SELECT id,name,location,starts_on,ends_on,enabled FROM exhibition_events ORDER BY id DESC');
        $items=[]; while ($row=$result->fetch_assoc()) $items[]=exhibition_event_row($row); json_out(['items'=>$items]);
    }
    if ($path === '/exhibition-events' && $method === 'POST') {
        exhibition_clients_ensure_table($conn); $body=body_json(); $name=trim((string)($body['name']??'')); if ($name==='') json_error('Event name is required',400);
        $location=trim((string)($body['location']??'')); $starts=($body['startsOn']??null) ?: null; $ends=($body['endsOn']??null) ?: null; $enabled=!empty($body['enabled'])?1:0;
        $stmt=$conn->prepare('INSERT INTO exhibition_events (name,location,starts_on,ends_on,enabled) VALUES (?,?,?,?,?)'); $stmt->bind_param('ssssi',$name,$location,$starts,$ends,$enabled); if(!$stmt->execute()) json_error('Could not save event',500); json_out(['event'=>['id'=>(int)$stmt->insert_id,'name'=>$name,'location'=>$location,'startsOn'=>$starts,'endsOn'=>$ends,'enabled'=>(bool)$enabled]],201);
    }
    if (preg_match('#^/exhibition-events/(\d+)$#', $path, $match) && in_array($method,['PUT','DELETE'],true)) {
        exhibition_clients_ensure_table($conn); $id=(int)$match[1];
        if ($method==='DELETE') { $stmt=$conn->prepare('UPDATE exhibition_events SET enabled=0 WHERE id=?'); $stmt->bind_param('i',$id); $stmt->execute(); json_out(['ok'=>true]); }
        $body=body_json(); $name=trim((string)($body['name']??'')); if($name==='') json_error('Event name is required',400); $location=trim((string)($body['location']??'')); $starts=($body['startsOn']??null)?:null; $ends=($body['endsOn']??null)?:null; $enabled=!empty($body['enabled'])?1:0;
        $stmt=$conn->prepare('UPDATE exhibition_events SET name=?,location=?,starts_on=?,ends_on=?,enabled=? WHERE id=?'); $stmt->bind_param('ssssii',$name,$location,$starts,$ends,$enabled,$id); if(!$stmt->execute()) json_error('Could not update event',500); json_out(['ok'=>true]);
    }
    if (strpos($path, '/exhibition-clients') !== 0) return false;
    exhibition_clients_ensure_table($conn);
    if ($path === '/exhibition-clients/sms' && $method === 'POST') {
        $body = body_json();
        $id = (int)($body['clientId'] ?? 0);
        $message = trim((string)($body['message'] ?? ''));
        $requestId = (string)($body['requestId'] ?? '');
        if ($id < 1 || $message === '' || !preg_match('//u', $message) || preg_match_all('/./us', $message) > 1000
            || !preg_match('/^[a-f0-9-]{36}$/i', $requestId)) json_error('Invalid SMS request', 400);
        $stmt = $conn->prepare('SELECT phone FROM exhibition_clients WHERE id=?');
        $stmt->bind_param('i', $id); $stmt->execute();
        $client = stmt_fetch_assoc($stmt); $stmt->close();
        if (!$client) json_error('Client record not found', 404);
        $phone = exhibition_sms_phone((string)$client['phone']);
        if ($phone === '' || $phone !== (string)($body['phone'] ?? '')) json_error('Recipient phone is invalid or has changed; review recipients again', 400);
        $conn->query("CREATE TABLE IF NOT EXISTS exhibition_sms_sends (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            request_id VARCHAR(36) NOT NULL, phone VARCHAR(16) NOT NULL,
            client_id BIGINT UNSIGNED NOT NULL, message TEXT NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_exhibition_sms_request (request_id, phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Claim before contacting the provider: retries must never send a second SMS.
        $stmt = $conn->prepare('INSERT IGNORE INTO exhibition_sms_sends (request_id,phone,client_id,message) VALUES (?,?,?,?)');
        $stmt->bind_param('ssis', $requestId, $phone, $id, $message);
        if (!$stmt->execute()) json_error('Could not record SMS request', 500);
        $claimed = $stmt->affected_rows === 1; $stmt->close();
        if (!$claimed) {
            $stmt = $conn->prepare('SELECT status,message FROM exhibition_sms_sends WHERE request_id=? AND phone=?');
            $stmt->bind_param('ss', $requestId, $phone); $stmt->execute();
            $previous = stmt_fetch_assoc($stmt); $stmt->close();
            if (!$previous || $previous['message'] !== $message) json_error('SMS request conflicts with an earlier message', 409);
            json_out(['status' => $previous['status']]);
        }
        $result = crm_send_panel_sms($phone, $message);
        $status = $result === true ? 'sent' : 'failed';
        $stmt = $conn->prepare('UPDATE exhibition_sms_sends SET status=? WHERE request_id=? AND phone=?');
        $stmt->bind_param('sss', $status, $requestId, $phone);
        if (!$stmt->execute()) json_error('SMS result could not be saved; do not resend', 500);
        $stmt->close();
        json_out(['status' => $status]);
    }
    if (preg_match('#^/exhibition-clients/(\d+)$#', $path, $match) && $method === 'DELETE') {
        $id = (int) $match[1];
        if ($id < 1) json_error('Invalid client record', 400);
        $stmt = $conn->prepare('DELETE FROM exhibition_clients WHERE id=?');
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) json_error('Could not delete client record', 500);
        if ($stmt->affected_rows < 1) json_error('Client record not found', 404);
        json_out(['deleted' => true]);
    }
    if ($path === '/exhibition-clients' && $method === 'GET') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 30)));
        $eventId = max(0, (int) ($_GET['eventId'] ?? 0));
        $search = '%' . trim((string) ($_GET['search'] ?? '')) . '%';
        $stmt = $conn->prepare('SELECT c.id, c.phone, c.name, c.answers_json, c.card_mime, c.created_at, c.event_id, e.name AS event_name, e.starts_on AS event_starts_on, e.ends_on AS event_ends_on FROM exhibition_clients c LEFT JOIN exhibition_events e ON e.id=c.event_id WHERE (? = 0 OR c.event_id = ?) AND (? = "%%" OR CAST(c.id AS CHAR) LIKE ? OR c.phone LIKE ? OR c.name LIKE ? OR c.answers_json LIKE ? OR e.name LIKE ?) ORDER BY c.id DESC LIMIT ? OFFSET ?');
        $offset = ($page - 1) * $limit;
        $stmt->bind_param('iissssssii', $eventId, $eventId, $search, $search, $search, $search, $search, $search, $limit, $offset);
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
