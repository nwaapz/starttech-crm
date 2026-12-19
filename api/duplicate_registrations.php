<?php
/** Web registration reads include additional SMS clients. Inventory and device sync stay physical. */
declare(strict_types=1);

/** Fail with the actual SQL error instead of calling bind_param() on false. */
function duplicate_prepare(mysqli $conn, string $sql): mysqli_stmt {
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        $reason = $conn->error ?: 'unknown database error';
        error_log('[duplicate registrations] prepare failed: ' . $reason . ' SQL=' . $sql);
        json_error('Duplicate registrations database query failed: ' . $reason, 500);
    }
    return $stmt;
}

function duplicate_registrations_available(mysqli $conn): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    if (!table_exists($conn, 'sms_duplicate_serial_registrations')) {
        $created = $conn->query("CREATE TABLE IF NOT EXISTS sms_duplicate_serial_registrations (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            serial VARCHAR(50) NOT NULL,
            phone VARCHAR(20) NOT NULL,
            original_phone VARCHAR(20) NOT NULL,
            city VARCHAR(100) DEFAULT NULL,
            km INT DEFAULT NULL,
            is_duplicate TINYINT(1) NOT NULL DEFAULT 1,
            registered_at_ms BIGINT NOT NULL,
            completed_at_ms BIGINT DEFAULT NULL,
            UNIQUE KEY uq_sms_duplicate_serial_phone (serial, phone),
            KEY idx_sms_duplicate_phone_pending (phone, completed_at_ms, registered_at_ms),
            KEY idx_sms_duplicate_serial (serial)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$created) return $ready = false;
    }
    foreach (['date_jalali' => 'VARCHAR(32) NULL', 'completion_reminder_sent_at' => 'BIGINT NULL', 'confirmation_sms_status' => "VARCHAR(16) NOT NULL DEFAULT 'pending'", 'confirmation_sms_sent_at_ms' => 'BIGINT NULL', 'created_by_admin' => 'TINYINT(1) NOT NULL DEFAULT 0'] as $name => $type) {
        if (!column_exists($conn, 'sms_duplicate_serial_registrations', $name)) {
            $conn->query("ALTER TABLE sms_duplicate_serial_registrations ADD COLUMN `$name` $type");
        }
    }
    return $ready = true;
}

function duplicate_serial_collation(mysqli $conn, string $table): string {
    $result = $conn->query("SHOW FULL COLUMNS FROM `$table` LIKE 'serial'");
    $row = $result ? $result->fetch_assoc() : null;
    $collation = (string) ($row['Collation'] ?? '');
    return preg_match('/^utf8mb4_[a-zA-Z0-9_]+$/', $collation) ? $collation : 'utf8mb4_unicode_ci';
}

/** Duplicate rows in the same column shape as the inventory table. */
function registration_duplicate_rows_source(mysqli $conn, string $table): string {
    $columns = $conn->query("SHOW FULL COLUMNS FROM `$table`");
    $duplicate = [];
    $overrides = [
        'id' => '-CAST(d.id AS SIGNED)', 'serial' => 'd.serial', 'phone' => 'd.phone',
        'city' => 'd.city', 'km' => 'd.km', 'date_jalali' => 'd.date_jalali',
        'time' => 'FROM_UNIXTIME(d.registered_at_ms / 1000)',
        'sync_updated_ms' => 'd.registered_at_ms', 'reg_source' => "'sms'", 'score' => '0',
        'completion_reminder_sent_at' => 'd.completion_reminder_sent_at',
    ];
    while ($column = $columns->fetch_assoc()) {
        $name = $column['Field'];
        $expr = $overrides[$name] ?? "o.`$name`";
        if (!empty($column['Collation'])) $expr .= ' COLLATE utf8mb4_unicode_ci';
        $duplicate[] = $expr . " AS `$name`";
    }
    $serialCollation = duplicate_serial_collation($conn, $table);
    return '(SELECT ' . implode(',', $duplicate) . " FROM sms_duplicate_serial_registrations d LEFT JOIN `$table` o ON o.serial = d.serial COLLATE $serialCollation) duplicate_registration_rows";
}

function registration_read_source(mysqli $conn, string $table): string {
    if (!duplicate_registrations_available($conn)) return "`$table`";
    $columns = $conn->query("SHOW FULL COLUMNS FROM `$table`");
    $original = [];
    $duplicate = [];
    $overrides = [
        'id' => '-CAST(d.id AS SIGNED)', 'serial' => 'd.serial', 'phone' => 'd.phone',
        'city' => 'd.city', 'km' => 'd.km', 'date_jalali' => 'd.date_jalali',
        'time' => 'FROM_UNIXTIME(d.registered_at_ms / 1000)',
        'sync_updated_ms' => 'd.registered_at_ms', 'reg_source' => "'sms'", 'score' => '0',
        'completion_reminder_sent_at' => 'd.completion_reminder_sent_at',
    ];
    $serialCollation = 'utf8mb4_unicode_ci';
    while ($column = $columns->fetch_assoc()) {
        $name = $column['Field'];
        if ($name === 'serial' && !empty($column['Collation'])) {
            $serialCollation = (string) $column['Collation'];
        }
        $originalExpr = $name === 'id' ? 'CAST(o.id AS SIGNED)' : "o.`$name`";
        $duplicateExpr = $overrides[$name] ?? "o.`$name`";
        // The inventory and SMS tables can inherit different database collations.
        // Give both sides of each textual UNION column the same explicit collation.
        if (!empty($column['Collation'])) {
            $originalExpr .= ' COLLATE utf8mb4_unicode_ci';
            $duplicateExpr .= ' COLLATE utf8mb4_unicode_ci';
        }
        $original[] = $originalExpr . " AS `$name`";
        $duplicate[] = $duplicateExpr . " AS `$name`";
    }
    return '(SELECT ' . implode(',', $original) . " FROM `$table` o UNION ALL SELECT " .
        implode(',', $duplicate) . " FROM sms_duplicate_serial_registrations d LEFT JOIN `$table` o ON o.serial = d.serial COLLATE $serialCollation) registration_rows";
}

function duplicate_registration_row(mysqli $conn, int $id): ?array {
    $source = registration_read_source($conn, serials_table($conn));
    $result = $conn->query("SELECT * FROM $source WHERE id=" . (-abs($id)));
    return $result ? ($result->fetch_assoc() ?: null) : null;
}

/** Signed web IDs separate duplicate rows from inventory IDs in existing row actions. */
function handle_duplicate_registration_route(mysqli $conn, string $path, string $method): void {
    if ($method === 'POST' && $path === '/duplicate-serials') {
        duplicate_serial_create($conn);
        return;
    }
    if ($method === 'POST' && preg_match('#^/duplicate-serials/registrations/(\d+)/resend-confirmation$#', $path, $resendMatch)) {
        duplicate_serial_send_confirmation($conn, (int) $resendMatch[1]);
        return;
    }
    if ($method === 'POST' && $path === '/duplicate-serials/reviews') {
        duplicate_serial_mark_reviewed($conn);
        return;
    }
    if ($method === 'GET' && $path === '/duplicate-serials') {
        duplicate_serial_groups($conn);
        return;
    }
    if ($method === 'GET' && $path === '/duplicate-serials/registrations') {
        duplicate_serial_group_rows($conn);
        return;
    }
    if (!preg_match('#^/serials/-(\d+)(/send-completion-reminder)?$#', $path, $match)) return;
    $reminder = !empty($match[2]);
    if (($reminder && $method !== 'POST') || (!$reminder && $method !== 'PUT')) return;
    $id = (int) $match[1];
    $row = duplicate_registration_row($conn, $id);
    if (!$row) json_error('Registration not found', 404);
    require_once __DIR__ . '/comms_store.php';
    if ($reminder) {
        if (!serial_needs_completion($row)) json_error('Registration is already complete', 400);
        if (!empty($row['completion_reminder_sent_at'])) json_error('Completion reminder already sent', 409);
        $message = crm_build_completion_reminder_message($conn, $row);
        if (!$message) json_error('Registration is already complete', 400);
    } else {
        $body = body_json();
        $serial = strtoupper(trim((string) ($body['serial'] ?? '')));
        $phone = comms_normalize_phone((string) ($body['phone'] ?? ''));
        $date = trim((string) ($body['date'] ?? ''));
        $city = trim((string) ($body['city'] ?? '')) ?: null;
        $km = isset($body['km']) && $body['km'] !== '' ? (int) $body['km'] : null;
        if (!preg_match('/^09\d{9}$/', $phone) || $serial === '' || !parse_jalali_date(substr($date, 0, 10)) || ($km !== null && $km < 0)) {
            json_error('Invalid registration fields', 400);
        }
        $table = serials_table($conn);
        $stmt = duplicate_prepare($conn, "SELECT * FROM `$table` WHERE serial=? LIMIT 1");
        $stmt->bind_param('s', $serial);
        $stmt->execute();
        $inventory = stmt_fetch_assoc($stmt);
        $stmt->close();
        if (!$inventory) json_error('Serial not found', 400);
        if ($serial !== (string) $row['serial'] && trim((string) ($inventory['phone'] ?? '')) === '') {
            json_error('برای انتقال به سریال استفاده‌نشده، ثبت اصلی باید اصلاح شود.', 409);
        }
        if (comms_normalize_phone((string) ($inventory['phone'] ?? '')) === $phone) json_error('This phone already has the original registration', 409);
        $stmt = duplicate_prepare($conn, 'SELECT id FROM sms_duplicate_serial_registrations WHERE serial=? AND phone=? AND id<>?');
        $stmt->bind_param('ssi', $serial, $phone, $id);
        $stmt->execute();
        $exists = stmt_fetch_assoc($stmt);
        $stmt->close();
        if ($exists) json_error('This phone already has this registration', 409);
        $updated = array_replace($inventory, ['phone' => $phone, 'city' => $city, 'km' => $km]);
        $completed = serial_needs_completion($updated) ? null : (int) round(microtime(true) * 1000);
        $stmt = duplicate_prepare($conn, 'UPDATE sms_duplicate_serial_registrations SET serial=?, phone=?, date_jalali=?, city=?, km=?, completed_at_ms=? WHERE id=?');
        $stmt->bind_param('ssssiii', $serial, $phone, $date, $city, $km, $completed, $id);
        $stmt->execute();
        $stmt->close();
        $row = duplicate_registration_row($conn, $id);
        $message = crm_build_registration_confirmation_message($conn, $row);
    }
    $result = crm_send_panel_sms($row['phone'], $message);
    comms_insert($conn, $row['phone'], 'outgoing', $message, 'sms', $result === true ? 'sent' : 'failed');
    if ($result !== true) json_error(is_string($result) ? $result : 'SMS send failed', 502);
    if ($reminder) {
        $now = (int) round(microtime(true) * 1000);
        $stmt = duplicate_prepare($conn, 'UPDATE sms_duplicate_serial_registrations SET completion_reminder_sent_at=? WHERE id=?');
        $stmt->bind_param('ii', $now, $id);
        $stmt->execute();
        $stmt->close();
    }
    json_out(row_to_serial(duplicate_registration_row($conn, $id)));
}

/** Record a manual registration before asking Melipayamak to send its confirmation. */
function duplicate_serial_create(mysqli $conn): void {
    if (!duplicate_registrations_available($conn)) json_error('Duplicate registration storage is unavailable', 503);
    require_once __DIR__ . '/comms_store.php';
    $body = body_json();
    $serial = strtoupper(trim((string) ($body['serial'] ?? '')));
    $serial = strtr($serial, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $phone = comms_normalize_phone((string) ($body['phone'] ?? ''));
    $city = trim((string) ($body['city'] ?? ''));
    $km = isset($body['km']) && $body['km'] !== '' ? filter_var($body['km'], FILTER_VALIDATE_INT) : null;
    if ($serial === '' || !preg_match('/^09\d{9}$/', $phone) || $city === '' || $km === false || ($km !== null && $km < 0)) {
        json_error('سریال، شماره موبایل، شهر و کیلومتر معتبر لازم است', 400);
    }
    $table = serials_table($conn);
    $stmt = duplicate_prepare($conn, "SELECT * FROM `$table` WHERE serial=? LIMIT 1");
    $stmt->bind_param('s', $serial);
    $stmt->execute();
    $inventory = stmt_fetch_assoc($stmt);
    $stmt->close();
    if (!$inventory) json_error('سریال در موجودی یافت نشد', 404);
    $serial = (string) $inventory['serial'];
    $originalPhone = comms_normalize_phone((string) ($inventory['phone'] ?? ''));
    if (!preg_match('/^09\d{9}$/', $originalPhone)) json_error('این سریال هنوز ثبت اولیه معتبر ندارد', 409);
    if ($originalPhone === $phone) json_error('این شماره صاحب ثبت اولیه این سریال است', 409);
    $isSeller = serial_is_seller($inventory);
    if (!$isSeller && $km === null) json_error('کیلومتر برای این سریال لازم است', 400);
    if ($isSeller) $km = null;
    $stmt = duplicate_prepare($conn, 'SELECT id FROM sms_duplicate_serial_registrations WHERE serial=? AND phone=? LIMIT 1');
    $stmt->bind_param('ss', $serial, $phone);
    $stmt->execute();
    $existing = stmt_fetch_assoc($stmt);
    $stmt->close();
    if ($existing) json_error('این شماره قبلاً برای این سریال ثبت شده است', 409);
    $now = (int) round(microtime(true) * 1000);
    $jalali = today_jalali_date();
    $status = 'pending';
    $stmt = duplicate_prepare($conn, 'INSERT INTO sms_duplicate_serial_registrations (serial, phone, original_phone, city, km, is_duplicate, registered_at_ms, completed_at_ms, date_jalali, confirmation_sms_status, created_by_admin) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, 1)');
    $stmt->bind_param('ssssiiiss', $serial, $phone, $originalPhone, $city, $km, $now, $now, $jalali, $status);
    try {
        $stmt->execute();
    } catch (mysqli_sql_exception $e) {
        $stmt->close();
        if ($e->getCode() === 1062) json_error('این شماره قبلاً برای این سریال ثبت شده است', 409);
        throw $e;
    }
    $id = (int) $conn->insert_id;
    $stmt->close();
    duplicate_serial_send_confirmation($conn, $id);
}

function duplicate_serial_send_confirmation(mysqli $conn, int $id): void {
    if (!duplicate_registrations_available($conn)) json_error('Registration storage unavailable', 503);
    require_once __DIR__ . '/comms_store.php';
    $row = duplicate_registration_row($conn, $id);
    if (!$row) json_error('Registration not found', 404);
    $stmt = duplicate_prepare($conn, "UPDATE sms_duplicate_serial_registrations SET confirmation_sms_status='sending' WHERE id=? AND created_by_admin=1 AND confirmation_sms_status IN ('pending','failed')");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $claimed = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$claimed) json_error('پیام تأیید قبلاً ارسال شده یا در حال ارسال است', 409);
    // Match the confirmation sent by the SMS.php city/km registration flow.
    $messageId = serial_is_seller($row) ? 'seller_reply_valid' : 'client_reply_valid';
    $message = crm_resolve_sms_template($conn, $messageId, []);
    if ($message === '') $message = crm_build_registration_confirmation_message($conn, $row);
    $result = crm_send_panel_sms((string) $row['phone'], $message);
    $sent = $result === true;
    $status = $sent ? 'sent' : 'failed';
    $sentAt = $sent ? (int) round(microtime(true) * 1000) : null;
    $stmt = duplicate_prepare($conn, 'UPDATE sms_duplicate_serial_registrations SET confirmation_sms_status=?, confirmation_sms_sent_at_ms=? WHERE id=?');
    $stmt->bind_param('sii', $status, $sentAt, $id);
    $stmt->execute();
    $stmt->close();
    comms_insert($conn, (string) $row['phone'], 'outgoing', $message, 'sms', $status);
    $mapped = row_to_serial(duplicate_registration_row($conn, $id));
    $mapped['confirmationSmsStatus'] = $status;
    json_out(['registration' => $mapped, 'smsSent' => $sent, 'smsError' => $sent ? null : (is_string($result) ? $result : 'ارسال پیامک تأیید ناموفق بود')]);
}

/** Save review state separately so no existing registration table/index is altered. */
function duplicate_serial_mark_reviewed(mysqli $conn): void {
    if (!table_exists($conn, 'sms_duplicate_serial_registrations')) json_error('Duplicate registrations are unavailable', 503);
    $body = body_json();
    $serial = strtoupper(trim((string) ($body['serial'] ?? '')));
    $phone = trim((string) ($body['phone'] ?? ''));
    if ($serial === '' || $phone === '') json_error('Serial and phone are required', 400);

    $stmt = duplicate_prepare($conn, 'SELECT id FROM sms_duplicate_serial_registrations WHERE serial=? AND phone=? LIMIT 1');
    $stmt->bind_param('ss', $serial, $phone);
    $stmt->execute();
    $valid = stmt_fetch_assoc($stmt) !== null;
    $stmt->close();
    if (!$valid) {
        $inventoryTable = serials_table($conn);
        $stmt = duplicate_prepare($conn, "SELECT id FROM `$inventoryTable` WHERE serial=? AND phone=? LIMIT 1");
        $stmt->bind_param('ss', $serial, $phone);
        $stmt->execute();
        $hasOriginalRow = stmt_fetch_assoc($stmt) !== null;
        $stmt->close();
        if ($hasOriginalRow) {
            $stmt = duplicate_prepare($conn, 'SELECT id FROM sms_duplicate_serial_registrations WHERE serial=? LIMIT 1');
            $stmt->bind_param('s', $serial);
            $stmt->execute();
            $valid = stmt_fetch_assoc($stmt) !== null;
            $stmt->close();
        }
    }
    if (!$valid) {
        $stmt = duplicate_prepare($conn, 'SELECT id FROM sms_duplicate_serial_registrations WHERE serial=? AND original_phone=? LIMIT 1');
        $stmt->bind_param('ss', $serial, $phone);
        $stmt->execute();
        $valid = stmt_fetch_assoc($stmt) !== null;
        $stmt->close();
    }
    if (!$valid) json_error('Registration not found in this duplicate serial group', 404);

    // This small side table keeps review reads/writes isolated from the large
    // registration table. It has only a composite primary key and no scan index.
    if (!table_exists($conn, 'crm_duplicate_serial_reviews')) {
        $created = $conn->query("CREATE TABLE IF NOT EXISTS crm_duplicate_serial_reviews (
            serial VARCHAR(50) NOT NULL,
            phone VARCHAR(20) NOT NULL,
            reviewed_at_ms BIGINT NOT NULL,
            PRIMARY KEY (serial, phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$created) json_error('Could not prepare duplicate review storage: ' . $conn->error, 500);
    }
    $now = (int) round(microtime(true) * 1000);
    $stmt = duplicate_prepare($conn, 'INSERT INTO crm_duplicate_serial_reviews (serial, phone, reviewed_at_ms) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE reviewed_at_ms=VALUES(reviewed_at_ms)');
    $stmt->bind_param('ssi', $serial, $phone, $now);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        json_error('Could not save review status: ' . $error, 500);
    }
    $stmt->close();
    json_out(['ok' => true, 'reviewedAt' => $now]);
}

/** Pagination counts serial groups, never individual registrations. */
function duplicate_serial_groups(mysqli $conn): void {
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $limit = min(100, max(1, (int) ($_GET['limit'] ?? 25)));
    if (!duplicate_registrations_available($conn)) {
        json_out(['items' => [], 'total' => 0, 'page' => $page, 'limit' => $limit]);
    }
    $search = strtoupper(trim((string) ($_GET['search'] ?? '')));
    $search = strtr($search, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $phoneSearch = preg_replace('/^\+?98(?=9)/', '0', $search);
    $serialLike = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    $phoneLike = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phoneSearch) . '%';
    $table = serials_table($conn);
    $offset = ($page - 1) * $limit;
    if ($search === '') {
        $countResult = $conn->query('SELECT COUNT(DISTINCT serial) AS total FROM sms_duplicate_serial_registrations');
        if ($countResult === false) json_error('Duplicate registrations count failed: ' . $conn->error, 500);
        $total = (int) ($countResult->fetch_assoc()['total'] ?? 0);
        $listResult = $conn->query("SELECT serial, COUNT(*) + 1 AS registrations, MAX(registered_at_ms) AS latest
            FROM sms_duplicate_serial_registrations GROUP BY serial
            ORDER BY latest DESC, serial ASC LIMIT $limit OFFSET $offset");
        if ($listResult === false) json_error('Duplicate registrations list failed: ' . $conn->error, 500);
        $items = [];
        while ($row = $listResult->fetch_assoc()) {
            $items[] = ['serial' => $row['serial'], 'registrationCount' => (int) $row['registrations'], 'latestSubmissionAt' => (int) $row['latest']];
        }
        json_out(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }
    $serialCollation = duplicate_serial_collation($conn, $table);
    $where = "(d.serial LIKE ? ESCAPE '!' OR EXISTS (
        SELECT 1 FROM sms_duplicate_serial_registrations s
        WHERE s.serial=d.serial AND (s.phone LIKE ? ESCAPE '!' OR s.original_phone LIKE ? ESCAPE '!')
    ) OR EXISTS (SELECT 1 FROM `$table` o WHERE o.serial = d.serial COLLATE $serialCollation AND o.phone LIKE ? ESCAPE '!'))";
    $stmt = duplicate_prepare($conn, "SELECT COUNT(DISTINCT d.serial) AS total FROM sms_duplicate_serial_registrations d WHERE $where");
    $stmt->bind_param('ssss', $serialLike, $phoneLike, $phoneLike, $phoneLike);
    $stmt->execute();
    $total = (int) (stmt_fetch_assoc($stmt)['total'] ?? 0);
    $stmt->close();
    $stmt = duplicate_prepare($conn, "SELECT d.serial, COUNT(*) + 1 AS registrations, MAX(d.registered_at_ms) AS latest
        FROM sms_duplicate_serial_registrations d WHERE $where
        GROUP BY d.serial ORDER BY latest DESC, d.serial ASC LIMIT ? OFFSET ?");
    $stmt->bind_param('ssssii', $serialLike, $phoneLike, $phoneLike, $phoneLike, $limit, $offset);
    $stmt->execute();
    $result = $stmt->get_result();
    $items = [];
    while ($row = $result->fetch_assoc()) {
        $items[] = ['serial' => $row['serial'], 'registrationCount' => (int) $row['registrations'], 'latestSubmissionAt' => (int) $row['latest']];
    }
    $stmt->close();
    json_out(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
}

function duplicate_serial_group_rows(mysqli $conn): void {
    $serial = strtoupper(trim((string) ($_GET['serial'] ?? '')));
    if ($serial === '' || !duplicate_registrations_available($conn)) json_error('Serial group not found', 404);
    $stmt = duplicate_prepare($conn, 'SELECT original_phone FROM sms_duplicate_serial_registrations WHERE serial=? ORDER BY registered_at_ms ASC, id ASC LIMIT 1');
    $stmt->bind_param('s', $serial);
    $stmt->execute();
    $first = stmt_fetch_assoc($stmt);
    $stmt->close();
    if (!$first) json_error('Serial group not found', 404);
    $table = serials_table($conn);
    $source = registration_read_source($conn, $table);
    // Original row first; submitted timestamps and IDs keep ties stable. Edited dates
    // do not reorder the history of the additional submissions.
    $stmt = duplicate_prepare($conn, "SELECT * FROM $source WHERE serial=? ORDER BY (id > 0) DESC, sync_updated_ms ASC, id DESC");
    $stmt->bind_param('s', $serial);
    $stmt->execute();
    $result = $stmt->get_result();
    $items = [];
    $hasOriginal = false;
    $smsStatuses = [];
    $statusStmt = duplicate_prepare($conn, 'SELECT id, confirmation_sms_status, created_by_admin FROM sms_duplicate_serial_registrations WHERE serial=?');
    $statusStmt->bind_param('s', $serial);
    $statusStmt->execute();
    $statusRows = $statusStmt->get_result();
    while ($statusRow = $statusRows->fetch_assoc()) {
        $smsStatuses[-(int) $statusRow['id']] = !empty($statusRow['created_by_admin']) ? (string) $statusRow['confirmation_sms_status'] : null;
    }
    $statusStmt->close();
    $reviewedPhones = [];
    if (table_exists($conn, 'crm_duplicate_serial_reviews')) {
        $reviewStmt = duplicate_prepare($conn, 'SELECT phone, reviewed_at_ms FROM crm_duplicate_serial_reviews WHERE serial=?');
        $reviewStmt->bind_param('s', $serial);
        $reviewStmt->execute();
        $reviewResult = $reviewStmt->get_result();
        while ($review = $reviewResult->fetch_assoc()) {
            $reviewedPhones[(string) $review['phone']] = (int) $review['reviewed_at_ms'];
        }
        $reviewStmt->close();
    }
    while ($row = $result->fetch_assoc()) {
        if ((int) $row['id'] > 0) $hasOriginal = true;
        $mapped = row_to_serial($row);
        $mapped['isOriginalRegistration'] = (int) $row['id'] > 0;
        $mapped['submittedAt'] = (int) $row['id'] < 0 ? (int) ($row['sync_updated_ms'] ?? 0) : null;
        $mapped['confirmationSmsStatus'] = $smsStatuses[(int) $row['id']] ?? null;
        $mapped['reviewedAt'] = $reviewedPhones[(string) ($row['phone'] ?? '')] ?? null;
        $items[] = $mapped;
    }
    $stmt->close();
    // Preserve the recorded first phone even if its inventory row was removed.
    if (!$hasOriginal) array_unshift($items, [
        'id' => 0, 'serial' => $serial, 'phone' => $first['original_phone'],
        'isOriginalRegistration' => true, 'isDuplicate' => false,
        'needsCompletion' => false, 'missingCity' => false, 'missingKm' => false,
        'historicalOnly' => true,
        'reviewedAt' => $reviewedPhones[(string) $first['original_phone']] ?? null,
    ]);
    json_out(['serial' => $serial, 'items' => $items]);
}
