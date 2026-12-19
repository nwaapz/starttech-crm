<?php
/** Web registration reads include additional SMS clients. Inventory and device sync stay physical. */
declare(strict_types=1);

function duplicate_registrations_available(mysqli $conn): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    if (!table_exists($conn, 'sms_duplicate_serial_registrations')) return $ready = false;
    foreach (['date_jalali' => 'VARCHAR(32) NULL', 'completion_reminder_sent_at' => 'BIGINT NULL'] as $name => $type) {
        if (!column_exists($conn, 'sms_duplicate_serial_registrations', $name)) {
            $conn->query("ALTER TABLE sms_duplicate_serial_registrations ADD COLUMN `$name` $type");
        }
    }
    return $ready = true;
}

function registration_read_source(mysqli $conn, string $table): string {
    if (!duplicate_registrations_available($conn)) return "`$table`";
    $columns = $conn->query("SHOW COLUMNS FROM `$table`");
    $original = [];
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
        $original[] = $name === 'id' ? 'CAST(o.id AS SIGNED) AS id' : "o.`$name`";
        $duplicate[] = ($overrides[$name] ?? "o.`$name`") . " AS `$name`";
    }
    return '(SELECT ' . implode(',', $original) . " FROM `$table` o UNION ALL SELECT " .
        implode(',', $duplicate) . " FROM sms_duplicate_serial_registrations d LEFT JOIN `$table` o ON o.serial=d.serial) registration_rows";
}

function duplicate_registration_row(mysqli $conn, int $id): ?array {
    $source = registration_read_source($conn, serials_table($conn));
    $result = $conn->query("SELECT * FROM $source WHERE id=" . (-abs($id)));
    return $result ? ($result->fetch_assoc() ?: null) : null;
}

/** Signed web IDs separate duplicate rows from inventory IDs in existing row actions. */
function handle_duplicate_registration_route(mysqli $conn, string $path, string $method): void {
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
        $stmt = $conn->prepare("SELECT * FROM `$table` WHERE serial=? LIMIT 1");
        $stmt->bind_param('s', $serial);
        $stmt->execute();
        $inventory = stmt_fetch_assoc($stmt);
        $stmt->close();
        if (!$inventory) json_error('Serial not found', 400);
        if ($serial !== (string) $row['serial'] && trim((string) ($inventory['phone'] ?? '')) === '') {
            json_error('برای انتقال به سریال استفاده‌نشده، ثبت اصلی باید اصلاح شود.', 409);
        }
        if (comms_normalize_phone((string) ($inventory['phone'] ?? '')) === $phone) json_error('This phone already has the original registration', 409);
        $stmt = $conn->prepare('SELECT id FROM sms_duplicate_serial_registrations WHERE serial=? AND phone=? AND id<>?');
        $stmt->bind_param('ssi', $serial, $phone, $id);
        $stmt->execute();
        $exists = stmt_fetch_assoc($stmt);
        $stmt->close();
        if ($exists) json_error('This phone already has this registration', 409);
        $updated = array_replace($inventory, ['phone' => $phone, 'city' => $city, 'km' => $km]);
        $completed = serial_needs_completion($updated) ? null : (int) round(microtime(true) * 1000);
        $stmt = $conn->prepare('UPDATE sms_duplicate_serial_registrations SET serial=?, phone=?, date_jalali=?, city=?, km=?, completed_at_ms=? WHERE id=?');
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
        $stmt = $conn->prepare('UPDATE sms_duplicate_serial_registrations SET completion_reminder_sent_at=? WHERE id=?');
        $stmt->bind_param('ii', $now, $id);
        $stmt->execute();
        $stmt->close();
    }
    json_out(row_to_serial(duplicate_registration_row($conn, $id)));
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
    $where = "(d.serial LIKE ? ESCAPE '!' OR EXISTS (
        SELECT 1 FROM sms_duplicate_serial_registrations s
        WHERE s.serial=d.serial AND (s.phone LIKE ? ESCAPE '!' OR s.original_phone LIKE ? ESCAPE '!')
    ) OR EXISTS (SELECT 1 FROM `$table` o WHERE o.serial=d.serial AND o.phone LIKE ? ESCAPE '!'))";
    $stmt = $conn->prepare("SELECT COUNT(DISTINCT d.serial) AS total FROM sms_duplicate_serial_registrations d WHERE $where");
    $stmt->bind_param('ssss', $serialLike, $phoneLike, $phoneLike, $phoneLike);
    $stmt->execute();
    $total = (int) (stmt_fetch_assoc($stmt)['total'] ?? 0);
    $stmt->close();
    $offset = ($page - 1) * $limit;
    $stmt = $conn->prepare("SELECT d.serial, COUNT(*) + 1 AS registrations, MAX(d.registered_at_ms) AS latest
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
    $stmt = $conn->prepare('SELECT original_phone FROM sms_duplicate_serial_registrations WHERE serial=? ORDER BY registered_at_ms ASC, id ASC LIMIT 1');
    $stmt->bind_param('s', $serial);
    $stmt->execute();
    $first = stmt_fetch_assoc($stmt);
    $stmt->close();
    if (!$first) json_error('Serial group not found', 404);
    $table = serials_table($conn);
    $source = registration_read_source($conn, $table);
    // Original row first; submitted timestamps and IDs keep ties stable. Edited dates
    // do not reorder the history of the additional submissions.
    $stmt = $conn->prepare("SELECT * FROM $source WHERE serial=? ORDER BY (id > 0) DESC, sync_updated_ms ASC, id DESC");
    $stmt->bind_param('s', $serial);
    $stmt->execute();
    $result = $stmt->get_result();
    $items = [];
    $hasOriginal = false;
    while ($row = $result->fetch_assoc()) {
        if ((int) $row['id'] > 0) $hasOriginal = true;
        $mapped = row_to_serial($row);
        $mapped['isOriginalRegistration'] = (int) $row['id'] > 0;
        $mapped['submittedAt'] = (int) $row['id'] < 0 ? (int) ($row['sync_updated_ms'] ?? 0) : null;
        $items[] = $mapped;
    }
    $stmt->close();
    // Preserve the recorded first phone even if its inventory row was removed.
    if (!$hasOriginal) array_unshift($items, [
        'id' => 0, 'serial' => $serial, 'phone' => $first['original_phone'],
        'isOriginalRegistration' => true, 'isDuplicate' => false,
        'needsCompletion' => false, 'missingCity' => false, 'missingKm' => false,
        'historicalOnly' => true,
    ]);
    json_out(['serial' => $serial, 'items' => $items]);
}
