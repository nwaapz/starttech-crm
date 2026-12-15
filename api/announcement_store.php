<?php
/**
 * REST for club announcements (web CRM drip SMS).
 */
declare(strict_types=1);

require_once __DIR__ . '/announcement_runner.php';

function crm_ann_parse_body(array $body): array
{
    $ceiling = normalize_jalali_date_param((string) ($body['ceilingDateJalali'] ?? $body['ceiling_date_jalali'] ?? ''));
    if ($ceiling === '') {
        json_error('تاریخ سقف (جلالی) الزامی است', 400);
    }
    $message = trim((string) ($body['message'] ?? ''));
    if ($message === '') {
        json_error('متن اطلاعیه الزامی است', 400);
    }
    $provinceId = trim((string) ($body['provinceId'] ?? $body['province_id'] ?? ''));
    if ($provinceId !== '') {
        require_once __DIR__ . '/iran_locations.php';
        if (iran_province_by_id($provinceId) === null) {
            json_error('استان انتخاب‌شده معتبر نیست', 400);
        }
    }
    $enabled = array_key_exists('enabled', $body) ? (bool) $body['enabled'] : true;
    $status = $enabled ? 'idle' : 'paused';
    $phonePrefixes = [];
    $rawPrefixes = $body['phonePrefixes'] ?? $body['phone_prefixes'] ?? [];
    if (is_string($rawPrefixes)) {
        $decoded = json_decode($rawPrefixes, true);
        $rawPrefixes = is_array($decoded) ? $decoded : [];
    }
    if (is_array($rawPrefixes)) {
        foreach ($rawPrefixes as $prefix) {
            $digits = str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'], ['0','1','2','3','4','5','6','7','8','9'], trim((string) $prefix));
            $digits = preg_replace('/\D/', '', $digits) ?? '';
            if (strlen($digits) >= 2) {
                $phonePrefixes[$digits] = true;
            }
        }
    }
    $serialGroupIds = null;
    if (array_key_exists('serialGroupIds', $body) || array_key_exists('serial_group_ids', $body)) {
        $rawGroupIds = $body['serialGroupIds'] ?? $body['serial_group_ids'] ?? null;
        if (is_string($rawGroupIds)) {
            $decoded = json_decode($rawGroupIds, true);
            $rawGroupIds = is_array($decoded) ? $decoded : [];
        }
        if (is_array($rawGroupIds)) {
            $serialGroupIds = [];
            foreach ($rawGroupIds as $groupId) {
                $groupId = (int) $groupId;
                if ($groupId > 0) {
                    $serialGroupIds[$groupId] = true;
                }
            }
            $serialGroupIds = array_keys($serialGroupIds);
        }
    }
    $testNumbers = [];
    $rawTestNumbers = $body['testNumbers'] ?? $body['test_numbers'] ?? [];
    if (is_string($rawTestNumbers)) {
        $decoded = json_decode($rawTestNumbers, true);
        $rawTestNumbers = is_array($decoded) ? $decoded : preg_split('/[,\s]+/', $rawTestNumbers, -1, PREG_SPLIT_NO_EMPTY);
    }
    if (is_array($rawTestNumbers)) {
        foreach ($rawTestNumbers as $value) {
            $phone = crm_ann_norm_phone((string) $value);
            if ($phone !== '' && !preg_match('/^09\d{9}$/', $phone)) json_error('شماره تست معتبر نیست: ' . (string) $value, 400);
            if ($phone !== '') $testNumbers[$phone] = true;
        }
    }
    return [
        'title' => trim((string) ($body['title'] ?? '')),
        'message' => $message,
        'provinceId' => $provinceId,
        'cityFilter' => trim((string) ($body['cityFilter'] ?? $body['city_filter'] ?? '')),
        'phonePrefixesJson' => json_encode(array_keys($phonePrefixes), JSON_UNESCAPED_UNICODE),
        'serialGroupIdsJson' => $serialGroupIds === null
            ? null
            : json_encode(array_values($serialGroupIds), JSON_UNESCAPED_UNICODE),
        'testNumbersJson' => json_encode(array_keys($testNumbers), JSON_UNESCAPED_UNICODE),
        'ceiling' => $ceiling,
        'dailyCap' => max(1, min(10000, (int) ($body['dailyCap'] ?? $body['daily_cap'] ?? 300))),
        'delaySeconds' => max(0, min(120, (int) ($body['delaySeconds'] ?? $body['delay_seconds'] ?? 2))),
        'enabled' => $enabled ? 1 : 0,
        'status' => $status,
    ];
}

function crm_handle_announcement_routes(mysqli $conn, string $method, string $path): bool
{
    if (!starts_with($path, '/announcements')) {
        return false;
    }
    crm_ann_ensure_schema($conn);

    if ($path === '/announcements' && $method === 'GET') {
        $res = $conn->query('SELECT * FROM club_announcements ORDER BY id DESC');
        $items = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $items[] = crm_ann_to_api($row);
            }
        }
        json_out(['items' => $items]);
    }

    if ($path === '/announcements' && $method === 'POST') {
        $parsed = crm_ann_parse_body(body_json());
        $now = (int) round(microtime(true) * 1000);
        $stmt = $conn->prepare(
            'INSERT INTO club_announcements
                (title, message, province_filter, city_filter, phone_prefixes, serial_group_ids, test_numbers, ceiling_date_jalali, cursor_date_jalali, daily_cap, delay_seconds,
                 enabled, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            json_error('DB prepare failed: ' . $conn->error, 500);
        }
        $stmt->bind_param(
            'sssssssssiiisii',
            $parsed['title'],
            $parsed['message'],
            $parsed['provinceId'],
            $parsed['cityFilter'],
            $parsed['phonePrefixesJson'],
            $parsed['serialGroupIdsJson'],
            $parsed['testNumbersJson'],
            $parsed['ceiling'],
            $parsed['ceiling'],
            $parsed['dailyCap'],
            $parsed['delaySeconds'],
            $parsed['enabled'],
            $parsed['status'],
            $now,
            $now
        );
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            json_error('Insert failed: ' . $err, 500);
        }
        $id = (int) $stmt->insert_id;
        $stmt->close();
        $got = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        json_out(crm_ann_to_api($got ?: []), 201);
    }

    if (preg_match('#^/announcements/(\d+)$#', $path, $m)) {
        $id = (int) $m[1];
        if ($method === 'GET') {
            $got = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
            if (!$got) {
                json_error('Not found', 404);
            }
            json_out(crm_ann_to_api($got));
        }
        if ($method === 'PUT') {
            $existing = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
            if (!$existing) {
                json_error('Not found', 404);
            }
            $parsed = crm_ann_parse_body(body_json());
            $now = (int) round(microtime(true) * 1000);
            $cursor = (string) ($existing['cursor_date_jalali'] ?? $parsed['ceiling']);
            $status = (string) ($existing['status'] ?? 'idle');
            $ceilingChanged = $parsed['ceiling'] !== (string) ($existing['ceiling_date_jalali'] ?? '');
            if ($ceilingChanged) {
                $cursor = $parsed['ceiling'];
                $status = $parsed['enabled'] ? 'idle' : 'paused';
            } elseif ($cursor > $parsed['ceiling']) {
                $cursor = $parsed['ceiling'];
            }
            if ($status !== 'completed') {
                $status = $parsed['enabled'] ? 'idle' : 'paused';
            }
            $stmt = $conn->prepare(
                'UPDATE club_announcements SET
                    title=?, message=?, province_filter=?, city_filter=?, phone_prefixes=?, serial_group_ids=?, test_numbers=?, ceiling_date_jalali=?, cursor_date_jalali=?,
                    daily_cap=?, delay_seconds=?, enabled=?, status=?, updated_at=?
                 WHERE id=?'
            );
            if (!$stmt) {
                json_error('DB prepare failed: ' . $conn->error, 500);
            }
            $stmt->bind_param(
                'sssssssssiiisii',
                $parsed['title'],
                $parsed['message'],
                $parsed['provinceId'],
                $parsed['cityFilter'],
                $parsed['phonePrefixesJson'],
                $parsed['serialGroupIdsJson'],
                $parsed['testNumbersJson'],
                $parsed['ceiling'],
                $cursor,
                $parsed['dailyCap'],
                $parsed['delaySeconds'],
                $parsed['enabled'],
                $status,
                $now,
                $id
            );
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                json_error('Update failed: ' . $err, 500);
            }
            $stmt->close();
            $got = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
            json_out(crm_ann_to_api($got ?: $existing));
        }
        if ($method === 'DELETE') {
            $stmt = $conn->prepare('DELETE FROM club_announcements WHERE id = ?');
            if (!$stmt) {
                json_error('DB prepare failed: ' . $conn->error, 500);
            }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected <= 0) {
                json_error('Not found', 404);
            }
            $conn->query('DELETE FROM club_announcement_sends WHERE announcement_id = ' . $id);
            $conn->query('DELETE FROM club_announcement_exclusions WHERE announcement_id = ' . $id);
            $conn->query('DELETE FROM club_announcement_events WHERE announcement_id = ' . $id);
            http_response_code(204);
            exit;
        }
    }

    if (preg_match('#^/announcements/(\d+)/test-send$#', $path, $m) && $method === 'POST') {
        $id = (int) $m[1];
        $got = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        if (!$got) json_error('Not found', 404);
        $numbers = crm_ann_test_numbers($got);
        if (!$numbers) json_error('برای این اطلاعیه شماره تست تعریف نشده است', 400);
        require_once __DIR__ . '/comms_store.php';
        require_once __DIR__ . '/club_auto_runner.php';
        $today = function_exists('today_jalali_date') ? today_jalali_date() : '';
        $body = crm_club_apply_placeholders((string) $got['message'], [
            'serial' => 'TEST-SERIAL', 'km' => '0', 'date' => $today,
        ]);
        $items = [];
        foreach ($numbers as $phone) {
            $result = crm_send_panel_sms($phone, $body);
            $ok = $result === true;
            comms_insert($conn, $phone, 'outgoing', $body, 'sms', $ok ? 'sent' : 'failed');
            $items[] = ['phone' => $phone, 'status' => $ok ? 'sent' : 'failed'];
            crm_ann_log($conn, $id, $ok ? 'test_sent' : 'test_failed', ($ok ? 'Test SMS sent to ***' : 'Test SMS failed for ***') . substr($phone, -4));
        }
        json_out(['items' => $items]);
    }

    if (preg_match('#^/announcements/(\d+)/run-now$#', $path, $m) && $method === 'POST') {
        $id = (int) $m[1];
        $got = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        if (!$got) {
            json_error('Not found', 404);
        }
        crm_ann_log($conn, $id, 'send_now', 'Send now clicked');
        // Let polling GET requests using this admin session read the progress
        // while the synchronous Melipayamak loop is running.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        crm_ann_run_one($conn, $got, true);
        $fresh = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        json_out(crm_ann_to_api($fresh ?: $got));
    }

    if (preg_match('#^/announcements/(\d+)/events$#', $path, $m) && $method === 'GET') {
        $id = (int) $m[1];
        $res = $conn->query(
            'SELECT id, event, detail, created_at FROM club_announcement_events WHERE announcement_id = '
            . $id . ' ORDER BY id DESC LIMIT 100'
        );
        $items = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $items[] = [
                    'id' => (int) $row['id'],
                    'event' => (string) $row['event'],
                    'detail' => (string) $row['detail'],
                    'createdAt' => (int) $row['created_at'],
                ];
            }
        }
        json_out(['items' => $items]);
    }

    if (preg_match('#^/announcements/(\d+)/pause$#', $path, $m) && $method === 'POST') {
        $id = (int) $m[1];
        $got = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        if (!$got) {
            json_error('Not found', 404);
        }
        if ((string) ($got['status'] ?? '') === 'completed') {
            json_error('Announcement is already completed', 409);
        }
        $body = body_json();
        $paused = !empty($body['paused']);
        $now = (int) round(microtime(true) * 1000);
        $enabled = $paused ? (int) !empty($got['enabled']) : 1;
        $status = $paused ? 'paused' : 'idle';
        $stmt = $conn->prepare(
            'UPDATE club_announcements SET enabled = ?, status = ?, updated_at = ? WHERE id = ?'
        );
        if (!$stmt) {
            json_error('DB prepare failed: ' . $conn->error, 500);
        }
        $stmt->bind_param('isii', $enabled, $status, $now, $id);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            json_error('Pause update failed: ' . $err, 500);
        }
        $stmt->close();
        crm_ann_log($conn, $id, $paused ? 'paused' : 'resumed', $paused ? 'Sending paused by user' : 'Sending resumed by user');
        if (!$paused) {
            $fresh = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
            crm_ann_run_one($conn, $fresh ?: $got, true);
        }
        $fresh = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        json_out(crm_ann_to_api($fresh ?: $got));
    }

    if (preg_match('#^/announcements/(\d+)/exclusions$#', $path, $m) && $method === 'POST') {
        $id = (int) $m[1];
        $got = $conn->query('SELECT id FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        if (!$got) {
            json_error('Not found', 404);
        }
        $body = body_json();
        $phone = crm_ann_norm_phone((string) ($body['phone'] ?? ''));
        if (!preg_match('/^09\d{9}$/', $phone)) {
            json_error('شماره تلفن معتبر نیست', 400);
        }
        $excluded = !empty($body['excluded']);
        if (!crm_ann_acquire_phone_lock($conn, $id, $phone)) {
            json_error('وضعیت ارسال این شماره در حال تغییر است؛ دوباره تلاش کنید', 409);
        }
        try {
            if ($excluded) {
                if (crm_ann_already_attempted($conn, $id, $phone)) {
                    json_error('برای این شماره ارسال شروع شده و دیگر نمی‌توان آن را مستثنا کرد', 409);
                }
                $stmt = $conn->prepare(
                    'INSERT IGNORE INTO club_announcement_exclusions (announcement_id, phone, created_at)
                     VALUES (?, ?, ?)'
                );
                if (!$stmt) {
                    json_error('DB prepare failed: ' . $conn->error, 500);
                }
                $createdAt = (int) round(microtime(true) * 1000);
                $stmt->bind_param('isi', $id, $phone, $createdAt);
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    json_error('Could not exclude recipient: ' . $err, 500);
                }
                $stmt->close();
                crm_ann_log($conn, $id, 'excluded', 'Campaign exclusion for ***' . substr($phone, -4));
            } else {
                $stmt = $conn->prepare(
                    'DELETE FROM club_announcement_exclusions WHERE announcement_id = ? AND phone = ?'
                );
                if (!$stmt) {
                    json_error('DB prepare failed: ' . $conn->error, 500);
                }
                $stmt->bind_param('is', $id, $phone);
                if (!$stmt->execute()) {
                    $err = $stmt->error;
                    $stmt->close();
                    json_error('Could not restore recipient: ' . $err, 500);
                }
                $stmt->close();
                crm_ann_log($conn, $id, 'inclusion_restored', 'Campaign exclusion removed for ***' . substr($phone, -4));
            }
        } finally {
            crm_ann_release_phone_lock($conn, $id, $phone);
        }
        json_out(['ok' => true, 'phone' => $phone, 'excluded' => $excluded]);
    }

    if (preg_match('#^/announcements/(\d+)/eligible$#', $path, $m) && $method === 'GET') {
        $id = (int) $m[1];
        $got = $conn->query('SELECT * FROM club_announcements WHERE id = ' . $id)->fetch_assoc();
        if (!$got) {
            json_error('Not found', 404);
        }
        $ceiling = normalize_jalali_date_param((string) ($got['ceiling_date_jalali'] ?? ''));
        if ($ceiling === '') {
            json_error('Announcement has an invalid ceiling date', 500);
        }
        $provinceId = trim((string) ($got['province_filter'] ?? ''));
        $cityFilter = trim((string) ($got['city_filter'] ?? ''));
        $phonePrefixes = crm_ann_phone_prefixes($got);
        $serialGroupIds = crm_ann_serial_group_ids($got);
        $cacheKey = 'ann_eligible_' . $id . '_' . md5(json_encode([
            $got['updated_at'] ?? 0,
            $ceiling,
            $provinceId,
            $cityFilter,
            $phonePrefixes,
            $serialGroupIds,
        ], JSON_UNESCAPED_UNICODE));
        $eligible = crm_cache_get($cacheKey, 20);
        if (!is_array($eligible)) {
            $eligible = crm_ann_latest_by_phone(
                $conn,
                $ceiling,
                $provinceId,
                $cityFilter,
                $phonePrefixes,
                true,
                $serialGroupIds
            );
            uasort($eligible, static function (array $a, array $b): int {
                $byDate = strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? ''));
                return $byDate !== 0
                    ? $byDate
                    : strcmp((string) ($a['phone'] ?? ''), (string) ($b['phone'] ?? ''));
            });
            crm_cache_set($cacheKey, $eligible);
        }

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $total = count($eligible);
        $pageItems = array_slice(array_values($eligible), ($page - 1) * $limit, $limit);

        $sendStatuses = [];
        $stmt = $conn->prepare(
            'SELECT phone, status FROM club_announcement_sends WHERE announcement_id = ?'
        );
        if (!$stmt) {
            json_error('DB prepare failed: ' . $conn->error, 500);
        }
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            json_error('Eligible send lookup failed: ' . $err, 500);
        }
        $res = $stmt->get_result();
        if (!$res) {
            $err = $stmt->error;
            $stmt->close();
            json_error('Eligible send lookup failed: ' . $err, 500);
        }
        while ($row = $res->fetch_assoc()) {
            $sendStatuses[(string) $row['phone']] = (string) $row['status'];
        }
        $stmt->close();

        $excludedPhones = crm_ann_excluded_phones($conn, $id);
        $availableTotal = 0;
        foreach ($eligible as $eligibleItem) {
            $eligiblePhone = (string) ($eligibleItem['phone'] ?? '');
            if (!isset($excludedPhones[$eligiblePhone]) && !isset($sendStatuses[$eligiblePhone])) {
                $availableTotal++;
            }
        }

        $items = [];
        foreach ($pageItems as $item) {
            $phone = (string) $item['phone'];
            $items[] = [
                'phone' => $phone,
                'serial' => (string) ($item['serial'] ?? ''),
                'city' => (string) ($item['city'] ?? ''),
                'registrationDateJalali' => (string) ($item['date'] ?? ''),
                'status' => isset($excludedPhones[$phone])
                    ? 'excluded'
                    : ($sendStatuses[$phone] ?? 'pending'),
                'excluded' => isset($excludedPhones[$phone]),
            ];
        }
        json_out([
            'items' => $items,
            'total' => $total,
            'availableTotal' => $availableTotal,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    if (preg_match('#^/announcements/(\d+)/sends$#', $path, $m) && $method === 'GET') {
        $id = (int) $m[1];
        $successfulOnly = (($_GET['status'] ?? '') === 'sent');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;
        $total = 0;
        $tr = $conn->query(
            'SELECT COUNT(*) AS c FROM club_announcement_sends WHERE announcement_id = ' . $id
            . ($successfulOnly ? " AND status = 'sent'" : '')
        );
        if ($tr && ($tc = $tr->fetch_assoc())) {
            $total = (int) ($tc['c'] ?? 0);
        }
        $items = [];
        $stmt = $conn->prepare(
            'SELECT id, phone, serial, sent_at, sent_date_jalali, status
             FROM club_announcement_sends
             WHERE announcement_id = ?
             ' . ($successfulOnly ? "AND status = 'sent' " : '') . '
             ORDER BY id DESC
             LIMIT ? OFFSET ?'
        );
        if ($stmt) {
            $stmt->bind_param('iii', $id, $limit, $offset);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $items[] = [
                        'id' => (int) $row['id'],
                        'phone' => (string) $row['phone'],
                        'serial' => (string) ($row['serial'] ?? ''),
                        'sentAt' => (int) ($row['sent_at'] ?? 0),
                        'sentDateJalali' => (string) ($row['sent_date_jalali'] ?? ''),
                        'status' => (string) ($row['status'] ?? 'sent'),
                    ];
                }
            }
            $stmt->close();
        }
        json_out(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    json_error('Not found', 404);
    return false;
}
