<?php
/**
 * Walk-back announcement SMS: distinct registered phones, newest Jalali day first
 * from a ceiling date, daily Melipayamak cap, per-phone ledger.
 */
declare(strict_types=1);

function crm_ann_ensure_schema(mysqli $conn): void
{
    $ok = $conn->query(
        "CREATE TABLE IF NOT EXISTS club_announcements (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL DEFAULT '',
            message TEXT NOT NULL,
            province_filter VARCHAR(64) NOT NULL DEFAULT '',
            city_filter VARCHAR(100) NOT NULL DEFAULT '',
            phone_prefixes TEXT NOT NULL,
            serial_group_ids TEXT DEFAULT NULL,
            test_numbers VARCHAR(2000) NOT NULL DEFAULT '[]',
            ceiling_date_jalali VARCHAR(16) NOT NULL,
            cursor_date_jalali VARCHAR(16) NOT NULL,
            daily_cap INT NOT NULL DEFAULT 300,
            delay_seconds INT NOT NULL DEFAULT 2,
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            status VARCHAR(16) NOT NULL DEFAULT 'idle',
            last_run_at BIGINT DEFAULT NULL,
            last_run_date_jalali VARCHAR(16) DEFAULT NULL,
            last_success_count INT NOT NULL DEFAULT 0,
            last_fail_count INT NOT NULL DEFAULT 0,
            last_error VARCHAR(255) DEFAULT NULL,
            sent_count INT NOT NULL DEFAULT 0,
            fail_count INT NOT NULL DEFAULT 0,
            eligible_count INT NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL DEFAULT 0,
            updated_at BIGINT NOT NULL DEFAULT 0,
            INDEX idx_ann_enabled_status (enabled, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    if ($ok === false) {
        json_error('DB schema error (club_announcements): ' . $conn->error, 500);
    }
    if (!column_exists($conn, 'club_announcements', 'province_filter')) {
        @$conn->query(
            "ALTER TABLE club_announcements
             ADD COLUMN province_filter VARCHAR(64) NOT NULL DEFAULT '' AFTER message"
        );
    }
    if (!column_exists($conn, 'club_announcements', 'city_filter')) {
        @$conn->query(
            "ALTER TABLE club_announcements
             ADD COLUMN city_filter VARCHAR(100) NOT NULL DEFAULT '' AFTER message"
        );
    }
    if (!column_exists($conn, 'club_announcements', 'phone_prefixes')) {
        @$conn->query(
            "ALTER TABLE club_announcements
             ADD COLUMN phone_prefixes TEXT NOT NULL AFTER city_filter"
        );
    }
    if (!column_exists($conn, 'club_announcements', 'serial_group_ids')) {
        @$conn->query(
            "ALTER TABLE club_announcements
             ADD COLUMN serial_group_ids TEXT DEFAULT NULL AFTER phone_prefixes"
        );
    }
    if (!column_exists($conn, 'club_announcements', 'last_error')) {
        @$conn->query('ALTER TABLE club_announcements ADD COLUMN last_error VARCHAR(255) DEFAULT NULL AFTER last_fail_count');
    }
    if (!column_exists($conn, 'club_announcements', 'test_numbers')) {
        @$conn->query("ALTER TABLE club_announcements ADD COLUMN test_numbers VARCHAR(2000) NOT NULL DEFAULT '[]' AFTER serial_group_ids");
    }
    $ok2 = $conn->query(
        "CREATE TABLE IF NOT EXISTS club_announcement_sends (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            announcement_id BIGINT NOT NULL,
            phone VARCHAR(32) NOT NULL,
            serial VARCHAR(64) NOT NULL DEFAULT '',
            sent_at BIGINT NOT NULL,
            sent_date_jalali VARCHAR(16) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'sent',
            UNIQUE KEY uq_ann_phone (announcement_id, phone),
            INDEX idx_ann_send_day (announcement_id, sent_date_jalali)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    if ($ok2 === false) {
        json_error('DB schema error (club_announcement_sends): ' . $conn->error, 500);
    }
    $okExclusions = $conn->query(
        "CREATE TABLE IF NOT EXISTS club_announcement_exclusions (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            announcement_id BIGINT NOT NULL,
            phone VARCHAR(32) NOT NULL,
            created_at BIGINT NOT NULL,
            UNIQUE KEY uq_ann_exclusion_phone (announcement_id, phone),
            INDEX idx_ann_exclusions (announcement_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    if ($okExclusions === false) {
        json_error('DB schema error (club_announcement_exclusions): ' . $conn->error, 500);
    }
    $ok3 = $conn->query(
        "CREATE TABLE IF NOT EXISTS club_announcement_events (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            announcement_id BIGINT NOT NULL,
            event VARCHAR(32) NOT NULL,
            detail VARCHAR(255) NOT NULL DEFAULT '',
            created_at BIGINT NOT NULL,
            INDEX idx_ann_events (announcement_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    if ($ok3 === false) {
        json_error('DB schema error (club_announcement_events): ' . $conn->error, 500);
    }
}

function crm_ann_log(mysqli $conn, int $id, string $event, string $detail = ''): void
{
    $stmt = $conn->prepare(
        'INSERT INTO club_announcement_events (announcement_id, event, detail, created_at) VALUES (?, ?, ?, ?)'
    );
    if (!$stmt) return;
    $now = (int) round(microtime(true) * 1000);
    $detail = substr($detail, 0, 255);
    $stmt->bind_param('issi', $id, $event, $detail, $now);
    $stmt->execute();
    $stmt->close();
}

function crm_ann_prev_jalali(string $date): ?string
{
    $parsed = parse_jalali_date($date);
    if ($parsed === null) {
        return null;
    }
    [$y, $m, $d] = $parsed;
    $d--;
    if ($d < 1) {
        $m--;
        if ($m < 1) {
            $m = 12;
            $y--;
        }
        $d = jalali_days_in_month($y, $m);
    }
    return format_jalali($y, $m, $d);
}

function crm_ann_norm_phone(string $phone): string
{
    $phone = strtr($phone, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    if (function_exists('comms_normalize_phone')) {
        return comms_normalize_phone($phone);
    }
    $digits = preg_replace('/\D/', '', trim($phone)) ?? '';
    if ($digits !== '' && strpos($digits, '98') === 0 && strlen($digits) >= 12) {
        $digits = '0' . substr($digits, 2);
    }
    if ($digits !== '' && strlen($digits) === 10 && isset($digits[0]) && $digits[0] === '9') {
        $digits = '0' . $digits;
    }
    return $digits;
}

function crm_ann_normalize_city(string $city): string
{
    $city = trim(str_replace("\u{200c}", ' ', $city));
    $city = preg_replace('/\s+/u', ' ', $city) ?? $city;
    $city = str_replace(['ي', 'ك', 'ة'], ['ی', 'ک', 'ه'], $city);
    return mb_strtolower($city, 'UTF-8');
}

function crm_ann_city_name_matches(string $stored, string $target): bool
{
    if ($stored === $target) {
        return true;
    }
    // A city can be entered with province or district text, but a short name such
    // as «ری» must not match the middle of «تبریز» or «مریوان».
    return preg_match(
        '/(?:^|[\s,،؛\/\-])' . preg_quote($target, '/') . '(?:$|[\s,،؛\/\-])/u',
        $stored
    ) === 1;
}

function crm_ann_city_matches_location(string $storedCity, string $provinceId, string $cityFilter): bool
{
    $stored = crm_ann_normalize_city($storedCity);
    if ($stored === '') {
        return false;
    }
    $province = null;
    if ($provinceId !== '') {
        require_once __DIR__ . '/iran_locations.php';
        $province = iran_province_by_id($provinceId);
        if ($province === null) {
            return false;
        }
    }
    if ($cityFilter !== '') {
        $target = crm_ann_normalize_city($cityFilter);
        if ($target === '') {
            return false;
        }
        if ($province !== null) {
            $validCity = false;
            foreach ($province['cities'] ?? [] as $provinceCity) {
                if (crm_ann_normalize_city((string) $provinceCity) === $target) {
                    $validCity = true;
                    break;
                }
            }
            if (!$validCity) {
                return false;
            }
        }
        return crm_ann_city_name_matches($stored, $target);
    }
    if ($province === null) {
        return false;
    }
    $locations = $province['cities'] ?? [];
    $locations[] = (string) ($province['name'] ?? '');
    foreach ($locations as $location) {
        $target = crm_ann_normalize_city((string) $location);
        if ($target !== '' && crm_ann_city_name_matches($stored, $target)) {
            return true;
        }
    }
    return false;
}

/** @return list<string> */
function crm_ann_phone_prefixes(array $ann): array
{
    $raw = trim((string) ($ann['phone_prefixes'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }
    $prefixes = [];
    foreach ($decoded as $prefix) {
        $digits = str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'], ['0','1','2','3','4','5','6','7','8','9'], trim((string) $prefix));
        $digits = preg_replace('/\D/', '', $digits) ?? '';
        if (strlen($digits) >= 2) {
            $prefixes[$digits] = true;
        }
    }
    return array_keys($prefixes);
}

function crm_ann_row_day(array $row): string
{
    $jalali = '';
    if (function_exists('serial_date_jalali')) {
        $jalali = (string) (serial_date_jalali($row) ?? '');
    }
    if ($jalali === '' && !empty($row['date_jalali'])) {
        $jalali = trim((string) $row['date_jalali']);
    }
    if (strlen($jalali) >= 10) {
        return substr($jalali, 0, 10);
    }
    return '';
}

/**
 * Distinct phones whose latest registration Jalali day is on or before $ceiling.
 * @return array<string, array{phone:string,serial:string,km:string,date:string}>
 */
function crm_ann_latest_by_phone(
    mysqli $conn,
    string $ceiling,
    string $provinceId = '',
    string $cityFilter = '',
    array $phonePrefixes = [],
    bool $failOnQueryError = false,
    ?array $serialGroupIds = null
): array
{
    if ($serialGroupIds !== null && $serialGroupIds === []) {
        return [];
    }
    $table = serials_table($conn);
    $hasCity = column_exists($conn, $table, 'city');
    $hasDate = column_exists($conn, $table, 'date_jalali');
    $hasTime = column_exists($conn, $table, 'time');
    $hasGroup = column_exists($conn, $table, 'lan_group_id');
    $hasCategory = column_exists($conn, $table, 'category');
    $select = 'SELECT serial, phone, km'
        . ($hasCity ? ', city' : '')
        . ($hasDate ? ', date_jalali' : '')
        . ($hasTime ? ', time' : '')
        . ($hasGroup ? ', lan_group_id' : '')
        . ($hasCategory ? ', category' : '');
    [$dateWhere, $dateTypes, $dateParams] = serial_date_range_filters($conn, $table, '', $ceiling);
    $where = [is_registered_sql(), ...$dateWhere];
    $groupWhere = crm_ann_selected_group_filter_sql($conn, $table, $serialGroupIds);
    if ($groupWhere !== '') {
        $where[] = $groupWhere;
    }
    $sql = $select . " FROM `$table` WHERE " . implode(' AND ', $where);
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        if ($failOnQueryError) {
            json_error('Eligibility query prepare failed: ' . $conn->error, 500);
        }
        return [];
    }
    if ($dateTypes !== '') {
        $bind = [$dateTypes];
        foreach ($dateParams as $index => $_value) {
            $bind[] = &$dateParams[$index];
        }
        call_user_func_array([$stmt, 'bind_param'], $bind);
    }
    if (!$stmt->execute()) {
        $queryError = $stmt->error;
        $stmt->close();
        if ($failOnQueryError) {
            json_error('Eligibility query failed: ' . $queryError, 500);
        }
        return [];
    }
    $res = $stmt->get_result();
    $byPhone = [];
    if (!$res) {
        $resultError = $stmt->error;
        $stmt->close();
        if ($failOnQueryError) {
            json_error('Eligibility result failed: ' . $resultError, 500);
        }
        return [];
    }
    while ($row = $res->fetch_assoc()) {
        $phone = crm_ann_norm_phone((string) ($row['phone'] ?? ''));
        if ($phone === '' || !preg_match('/^09\d{9}$/', $phone)) {
            continue;
        }
        $day = crm_ann_row_day($row);
        if ($day === '' || $day > $ceiling) {
            continue;
        }
        $city = trim((string) ($row['city'] ?? ''));
        $prev = $byPhone[$phone] ?? null;
        if ($prev === null || strcmp($day, (string) $prev['date']) > 0) {
            $km = '';
            if (isset($row['km']) && $row['km'] !== null && $row['km'] !== '') {
                $km = (string) (int) $row['km'];
            }
            $byPhone[$phone] = [
                'phone' => $phone,
                'serial' => (string) ($row['serial'] ?? ''),
                'km' => $km,
                'date' => $day,
                'city' => $city,
            ];
        }
    }
    $stmt->close();
    foreach ($byPhone as $phone => $reg) {
        $matchesPrefix = $phonePrefixes === [];
        if ($phonePrefixes !== []) {
            foreach ($phonePrefixes as $prefix) {
                if (strncmp($phone, $prefix, strlen($prefix)) === 0) {
                    $matchesPrefix = true;
                    break;
                }
            }
        }
        $matchesLocation = ($provinceId === '' && $cityFilter === '')
            || crm_ann_city_matches_location(
                (string) ($reg['city'] ?? ''),
                $provinceId,
                $cityFilter
            );
        if (!$matchesLocation || !$matchesPrefix) {
            unset($byPhone[$phone]);
        }
    }
    return $byPhone;
}

/** Push selected serial-group filtering into SQL so previews do not scan unrelated stock. */
function crm_ann_selected_group_filter_sql(mysqli $conn, string $table, ?array $selectedIds): string
{
    if ($selectedIds === null) return '';
    if ($selectedIds === []) return '0=1';

    $allRealIds = [];
    if (table_exists($conn, 'serial_groups')) {
        $res = $conn->query('SELECT id FROM serial_groups');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $allRealIds[] = (int) $row['id'];
            }
        }
    }
    $selectedRealIds = array_values(array_intersect($selectedIds, $allRealIds));
    $clientGroupId = defined('SW_LEGACY_CLIENT_GROUP_ID') ? SW_LEGACY_CLIENT_GROUP_ID : 900001;
    $sellerGroupId = defined('SW_LEGACY_SELLER_GROUP_ID') ? SW_LEGACY_SELLER_GROUP_ID : 900002;
    $legacyCategories = [];
    if (in_array($clientGroupId, $selectedIds, true)) $legacyCategories[] = 'end_user_client';
    if (in_array($sellerGroupId, $selectedIds, true)) $legacyCategories[] = 'seller_to_end_user';

    $parts = [];
    if (column_exists($conn, $table, 'lan_group_id')) {
        if ($selectedRealIds !== []) {
            $parts[] = 'lan_group_id IN (' . implode(',', array_map('intval', $selectedRealIds)) . ')';
        }
        if ($legacyCategories !== []) {
            $legacyGroupCondition = $allRealIds === []
                ? '1=1'
                : '(lan_group_id IS NULL OR lan_group_id = 0 OR lan_group_id NOT IN ('
                    . implode(',', array_map('intval', $allRealIds)) . '))';
            if (column_exists($conn, $table, 'category')) {
                $categories = array_map(
                    static fn (string $category): string => "'" . $conn->real_escape_string($category) . "'",
                    $legacyCategories
                );
                $parts[] = '(' . $legacyGroupCondition . ' AND COALESCE(NULLIF(category, \'\'), \'end_user_client\') IN ('
                    . implode(',', $categories) . '))';
            } elseif (in_array('end_user_client', $legacyCategories, true)) {
                $parts[] = $legacyGroupCondition;
            }
        }
    } elseif (column_exists($conn, $table, 'category')) {
        $categories = array_map(
            static fn (string $category): string => "'" . $conn->real_escape_string($category) . "'",
            $legacyCategories
        );
        if ($categories !== []) {
            $parts[] = "COALESCE(NULLIF(category, ''), 'end_user_client') IN (" . implode(',', $categories) . ')';
        }
    } elseif (in_array('end_user_client', $legacyCategories, true)) {
        $parts[] = '1=1';
    }
    return $parts === [] ? '0=1' : '(' . implode(' OR ', $parts) . ')';
}

/** Match real serial_groups cards and the two legacy inventory cards exposed by the UI. */
function crm_ann_row_in_selected_group(mysqli $conn, array $row, array $selectedIds): bool
{
    static $groupIds = null;
    if ($groupIds === null) {
        $groupIds = [];
        if (table_exists($conn, 'serial_groups')) {
            $res = $conn->query('SELECT id FROM serial_groups');
            if ($res) {
                while ($group = $res->fetch_assoc()) {
                    $groupIds[(int) $group['id']] = true;
                }
            }
        }
    }

    $rowGroupId = (int) ($row['lan_group_id'] ?? 0);
    if ($rowGroupId > 0 && isset($groupIds[$rowGroupId])) {
        return in_array($rowGroupId, $selectedIds, true);
    }

    $category = (string) ($row['category'] ?? 'end_user_client');
    $legacyId = $category === 'seller_to_end_user'
        ? (defined('SW_LEGACY_SELLER_GROUP_ID') ? SW_LEGACY_SELLER_GROUP_ID : 900002)
        : (defined('SW_LEGACY_CLIENT_GROUP_ID') ? SW_LEGACY_CLIENT_GROUP_ID : 900001);
    return in_array($legacyId, $selectedIds, true);
}

/** @return list<int>|null Null means no group filter (legacy announcements). */
function crm_ann_serial_group_ids(array $ann): ?array
{
    $raw = $ann['serial_group_ids'] ?? null;
    if ($raw === null || trim((string) $raw) === '') {
        return null;
    }
    $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return [];
    }
    $ids = [];
    foreach ($decoded as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    return array_map('intval', array_keys($ids));
}

function crm_ann_count_sent_today(mysqli $conn, int $id): int
{
    $today = today_jalali_date();
    $stmt = $conn->prepare(
        'SELECT COUNT(*) AS c FROM club_announcement_sends
         WHERE announcement_id = ? AND sent_date_jalali = ? AND status = \'sent\''
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('is', $id, $today);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return (int) ($row['c'] ?? 0);
}

/** @return array<string, true> */
function crm_ann_sent_phones(mysqli $conn, int $id): array
{
    $out = [];
    $stmt = $conn->prepare(
        'SELECT phone FROM club_announcement_sends WHERE announcement_id = ?'
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $phone = (string) ($row['phone'] ?? '');
            if ($phone !== '') {
                $out[$phone] = true;
            }
        }
    }
    $stmt->close();
    return $out;
}

/** @return array<string, true> */
function crm_ann_excluded_phones(mysqli $conn, int $id): array
{
    $out = [];
    $stmt = $conn->prepare(
        'SELECT phone FROM club_announcement_exclusions WHERE announcement_id = ?'
    );
    if (!$stmt) return $out;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $phone = (string) ($row['phone'] ?? '');
            if ($phone !== '') $out[$phone] = true;
        }
    }
    $stmt->close();
    return $out;
}

function crm_ann_is_excluded(mysqli $conn, int $id, string $phone): bool
{
    $stmt = $conn->prepare(
        'SELECT id FROM club_announcement_exclusions WHERE announcement_id = ? AND phone = ? LIMIT 1'
    );
    if (!$stmt) return false;
    $stmt->bind_param('is', $id, $phone);
    $stmt->execute();
    $res = $stmt->get_result();
    $excluded = $res && $res->fetch_assoc();
    $stmt->close();
    return (bool) $excluded;
}

function crm_ann_phone_lock_name(int $id, string $phone): string
{
    return 'crm_ann_rcpt_' . substr(hash('sha256', $id . ':' . $phone), 0, 44);
}

function crm_ann_acquire_phone_lock(mysqli $conn, int $id, string $phone, int $wait = 5): bool
{
    $name = crm_ann_phone_lock_name($id, $phone);
    $stmt = $conn->prepare('SELECT GET_LOCK(?, ?) AS acquired');
    if (!$stmt) return false;
    $stmt->bind_param('si', $name, $wait);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return (int) ($row['acquired'] ?? 0) === 1;
}

function crm_ann_release_phone_lock(mysqli $conn, int $id, string $phone): void
{
    $name = crm_ann_phone_lock_name($id, $phone);
    $stmt = $conn->prepare('SELECT RELEASE_LOCK(?)');
    if (!$stmt) return;
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $stmt->close();
}

function crm_ann_already_attempted(mysqli $conn, int $id, string $phone): bool
{
    $stmt = $conn->prepare(
        'SELECT id FROM club_announcement_sends WHERE announcement_id = ? AND phone = ? LIMIT 1'
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('is', $id, $phone);
    $stmt->execute();
    $res = $stmt->get_result();
    $ok = $res && $res->fetch_assoc();
    $stmt->close();
    return (bool) $ok;
}

function crm_ann_record_send(
    mysqli $conn,
    int $id,
    string $phone,
    string $serial,
    string $status
): void {
    $now = (int) round(microtime(true) * 1000);
    $today = today_jalali_date();
    $stmt = $conn->prepare(
        'INSERT INTO club_announcement_sends
            (announcement_id, phone, serial, sent_at, sent_date_jalali, status)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE sent_at = VALUES(sent_at), status = VALUES(status),
            serial = VALUES(serial), sent_date_jalali = VALUES(sent_date_jalali)'
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('ississ', $id, $phone, $serial, $now, $today, $status);
    $stmt->execute();
    $stmt->close();
}

/** Reserve the one allowed panel attempt before making the external request. */
function crm_ann_reserve_phone(mysqli $conn, int $id, string $phone, string $serial): bool
{
    $now = (int) round(microtime(true) * 1000);
    $today = today_jalali_date();
    $stmt = $conn->prepare(
        "INSERT IGNORE INTO club_announcement_sends
            (announcement_id, phone, serial, sent_at, sent_date_jalali, status)
         VALUES (?, ?, ?, ?, ?, 'sending')"
    );
    if (!$stmt) return false;
    $stmt->bind_param('issis', $id, $phone, $serial, $now, $today);
    $ok = $stmt->execute() && $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

function crm_ann_to_api(array $row): array
{
    $dailyCap = max(1, min(10000, (int) ($row['daily_cap'] ?? 300)));
    $sent = (int) ($row['sent_count'] ?? 0);
    $eligible = (int) ($row['eligible_count'] ?? 0);
    $remaining = max(0, $eligible - $sent - (int) ($row['fail_count'] ?? 0));
    $etaDays = $dailyCap > 0 ? (int) ceil($remaining / $dailyCap) : 0;
    return [
        'id' => (int) ($row['id'] ?? 0),
        'title' => (string) ($row['title'] ?? ''),
        'message' => (string) ($row['message'] ?? ''),
        'provinceId' => trim((string) ($row['province_filter'] ?? '')),
        'cityFilter' => trim((string) ($row['city_filter'] ?? '')),
        'phonePrefixes' => crm_ann_phone_prefixes($row),
        'serialGroupIds' => crm_ann_serial_group_ids($row),
        'testNumbers' => crm_ann_test_numbers($row),
        'ceilingDateJalali' => (string) ($row['ceiling_date_jalali'] ?? ''),
        'cursorDateJalali' => (string) ($row['cursor_date_jalali'] ?? ''),
        'dailyCap' => $dailyCap,
        'delaySeconds' => max(0, (int) ($row['delay_seconds'] ?? 0)),
        'enabled' => !empty($row['enabled']),
        'status' => (string) ($row['status'] ?? 'idle'),
        'lastRunAt' => isset($row['last_run_at']) && $row['last_run_at'] !== null ? (int) $row['last_run_at'] : null,
        'lastRunDateJalali' => $row['last_run_date_jalali'] ?? null,
        'lastSuccessCount' => (int) ($row['last_success_count'] ?? 0),
        'lastFailCount' => (int) ($row['last_fail_count'] ?? 0),
        'sentCount' => $sent,
        'failCount' => (int) ($row['fail_count'] ?? 0),
        'eligibleCount' => $eligible,
        'remainingCount' => $remaining,
        'lastError' => $row['last_error'] ?? null,
        'etaDays' => $etaDays,
        'createdAt' => (int) ($row['created_at'] ?? 0),
        'updatedAt' => (int) ($row['updated_at'] ?? 0),
    ];
}

/** @return list<string> */
function crm_ann_test_numbers(array $row): array
{
    $raw = $row['test_numbers'] ?? '[]';
    $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
    if (!is_array($decoded)) return [];
    $numbers = [];
    foreach ($decoded as $value) {
        $phone = crm_ann_norm_phone((string) $value);
        if (preg_match('/^09\d{9}$/', $phone)) $numbers[$phone] = true;
    }
    return array_keys($numbers);
}

/** Return true when a live runner should stop before sending the next SMS. */
function crm_ann_is_paused(mysqli $conn, int $id): bool
{
    $res = $conn->query('SELECT status FROM club_announcements WHERE id = ' . (int) $id . ' LIMIT 1');
    if (!$res) {
        return true;
    }
    $row = $res->fetch_assoc();
    return !$row || (string) ($row['status'] ?? '') === 'paused';
}

/**
 * @return array{ok:bool,sent:int,failed:int,skipped:int,message?:string}
 */
function crm_ann_run_one(mysqli $conn, array $ann, bool $force = false): array
{
    crm_ann_ensure_schema($conn);
    require_once __DIR__ . '/comms_store.php';
    require_once __DIR__ . '/club_auto_runner.php';
    date_default_timezone_set('Asia/Tehran');
    @set_time_limit(0);

    $id = (int) ($ann['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'invalid'];
    }
    $status = (string) ($ann['status'] ?? 'idle');
    if ($status === 'completed' && !$force) {
        return ['ok' => true, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'completed'];
    }
    if (empty($ann['enabled']) && !$force) {
        return ['ok' => true, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'disabled'];
    }

    $ceiling = normalize_jalali_date_param((string) ($ann['ceiling_date_jalali'] ?? ''));
    $cursor = normalize_jalali_date_param((string) ($ann['cursor_date_jalali'] ?? ''));
    if ($ceiling === '') {
        return ['ok' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'bad ceiling'];
    }
    if ($cursor === '' || $cursor > $ceiling) {
        $cursor = $ceiling;
    }

    $dailyCap = max(1, min(10000, (int) ($ann['daily_cap'] ?? 300)));
    $sentToday = crm_ann_count_sent_today($conn, $id);
    $remainingCap = max(0, $dailyCap - $sentToday);
    if ($remainingCap <= 0) {
        crm_ann_log($conn, $id, 'daily_cap', 'Daily cap reached');
        return [
            'ok' => true,
            'sent' => 0,
            'failed' => 0,
            'skipped' => 0,
            'message' => 'daily cap reached',
        ];
    }

    $lockName = 'crm_ann_' . $id;
    $lockWait = $force ? 30 : 0;
    $lockResult = $conn->query("SELECT GET_LOCK('$lockName', $lockWait) AS acquired");
    $lockRow = $lockResult ? $lockResult->fetch_assoc() : null;
    if ((int) ($lockRow['acquired'] ?? 0) !== 1) {
        crm_ann_log($conn, $id, 'skipped', 'Another sender is still active');
        return ['ok' => true, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'already running'];
    }

    try {

    $provinceId = trim((string) ($ann['province_filter'] ?? ''));
    $cityFilter = trim((string) ($ann['city_filter'] ?? ''));
    $phonePrefixes = crm_ann_phone_prefixes($ann);
    $serialGroupIds = crm_ann_serial_group_ids($ann);
    $byPhone = crm_ann_latest_by_phone(
        $conn,
        $ceiling,
        $provinceId,
        $cityFilter,
        $phonePrefixes,
        false,
        $serialGroupIds
    );
    $excludedPhones = crm_ann_excluded_phones($conn, $id);
    foreach ($excludedPhones as $phone => $_excluded) {
        unset($byPhone[$phone]);
    }
    $eligible = count($byPhone);
    $ledger = crm_ann_sent_phones($conn, $id);
    $unsent = [];
    foreach ($byPhone as $phone => $reg) {
        if (!isset($ledger[$phone])) {
            $unsent[$phone] = $reg;
        }
    }
    crm_ann_log($conn, $id, 'audience', "Eligible: $eligible; pending: " . count($unsent) . "; available today: $remainingCap");
    if ($unsent === []) {
        crm_ann_log($conn, $id, 'completed', 'No pending recipients');
        crm_ann_update_progress($conn, $id, [
            'status' => 'completed',
            'eligible_count' => $eligible,
            'cursor_date_jalali' => $cursor,
        ]);
        return ['ok' => true, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'completed'];
    }

    $nowMs = (int) round(microtime(true) * 1000);
    $staleBefore = $nowMs - 300000;
    $claimCondition = " AND status <> 'paused'"
        . " AND (status <> 'running' OR updated_at < $staleBefore)"
        . ($force ? '' : ' AND enabled = 1');
    if (!$conn->query(
        "UPDATE club_announcements SET status = 'running', updated_at = " . $nowMs
        . ', last_run_at = ' . $nowMs
        . ', last_success_count = 0, last_fail_count = 0'
        . ', eligible_count = ' . (int) $eligible . ', last_error = NULL'
        . ' WHERE id = ' . $id . $claimCondition
    )) {
        crm_ann_log($conn, $id, 'error', 'Could not start sender: ' . $conn->error);
        return ['ok' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'claim failed'];
    }
    if ($conn->affected_rows === 0) {
        crm_ann_log($conn, $id, 'skipped', 'Already running, paused, or disabled');
        return [
            'ok' => true, 'sent' => 0, 'failed' => 0, 'skipped' => 0,
            'message' => crm_ann_is_paused($conn, $id) ? 'paused' : 'already running or disabled',
        ];
    }
    crm_ann_log($conn, $id, 'started', 'Melipayamak sender started');

    $template = (string) ($ann['message'] ?? '');
    $delay = max(0, (int) ($ann['delay_seconds'] ?? 0));
    $sent = 0;
    $failed = 0;
    $skipped = 0;
    $panelFailed = false;
    while ($remainingCap > 0 && $cursor !== null && $cursor !== '') {
        $dayBatch = [];
        foreach ($unsent as $phone => $reg) {
            if ((string) $reg['date'] === $cursor) {
                $dayBatch[$phone] = $reg;
            }
        }
        if ($dayBatch === []) {
            $next = null;
            foreach ($unsent as $reg) {
                $day = (string) $reg['date'];
                if ($day !== '' && $day < $cursor && ($next === null || $day > $next)) {
                    $next = $day;
                }
            }
            if ($next === null) {
                break;
            }
            $cursor = $next;
            continue;
        }

        foreach ($dayBatch as $phone => $reg) {
            if ($remainingCap <= 0) {
                break 2;
            }
            if (crm_ann_is_paused($conn, $id)) {
                break 2;
            }
            unset($unsent[$phone]);
            if (!crm_ann_acquire_phone_lock($conn, $id, $phone)) {
                $skipped++;
                crm_ann_log($conn, $id, 'skipped', 'Could not lock ***' . substr($phone, -4));
                continue;
            }
            $body = '';
            $reserved = false;
            try {
                if (crm_ann_is_excluded($conn, $id, $phone)) {
                    $eligible = max(0, $eligible - 1);
                    $skipped++;
                    crm_ann_log($conn, $id, 'skipped', 'Campaign-excluded ***' . substr($phone, -4));
                    continue;
                }
                if (crm_ann_already_attempted($conn, $id, $phone)) {
                    $skipped++;
                    crm_ann_log($conn, $id, 'skipped', 'Already attempted ***' . substr($phone, -4));
                    continue;
                }
                $body = crm_club_apply_placeholders($template, $reg);
                if (trim($body) === '') {
                    $skipped++;
                    continue;
                }
                $reserved = crm_ann_reserve_phone($conn, $id, $phone, (string) $reg['serial']);
            } finally {
                crm_ann_release_phone_lock($conn, $id, $phone);
            }
            if (!$reserved) {
                $skipped++;
                crm_ann_log($conn, $id, 'skipped', 'Could not reserve ***' . substr($phone, -4));
                continue;
            }
            $maskedPhone = '***' . substr($phone, -4);
            crm_ann_log($conn, $id, 'attempt', "Sending to $maskedPhone");
            $result = crm_send_panel_sms($phone, $body);
            if ($result === true) {
                crm_ann_record_send($conn, $id, $phone, (string) $reg['serial'], 'sent');
                comms_insert($conn, $phone, 'outgoing', $body, 'sms', 'sent');
                $sent++;
                $remainingCap--;
                crm_ann_log($conn, $id, 'sent', "Melipayamak accepted $maskedPhone");
            } else {
                crm_ann_record_send($conn, $id, $phone, (string) $reg['serial'], 'failed');
                comms_insert($conn, $phone, 'outgoing', $body, 'sms', 'failed');
                $failed++;
                $remainingCap--;
                $panelFailed = true;
                crm_ann_log($conn, $id, 'failed', "$maskedPhone: " . (string) $result);
                error_log('[announcement] sms fail id=' . $id . ' phone=' . $phone . ' err=' . $result);
            }
            crm_ann_update_progress($conn, $id, [
                'status' => $panelFailed ? 'paused' : 'running',
                'preserve_pause' => true,
                'cursor_date_jalali' => $cursor,
                'eligible_count' => $eligible,
                'last_success_count' => $sent,
                'last_fail_count' => $failed,
                'bump_sent' => $result === true ? 1 : 0,
                'bump_fail' => $result === true ? 0 : 1,
                'last_error' => $result === true ? null : (string) $result,
            ]);
            if ($panelFailed) {
                break 2;
            }
            if ($delay > 0) {
                for ($waited = 0; $waited < $delay; $waited++) {
                    if (crm_ann_is_paused($conn, $id)) {
                        break 3;
                    }
                    sleep(1);
                }
            }
        }

        if ($remainingCap <= 0) {
            break;
        }
        $stillOnDay = false;
        foreach ($unsent as $reg) {
            if ((string) $reg['date'] === $cursor) {
                $stillOnDay = true;
                break;
            }
        }
        if (!$stillOnDay) {
            $prev = crm_ann_prev_jalali($cursor);
            if ($prev === null) {
                break;
            }
            $cursor = $prev;
        }
    }

    $left = 0;
    foreach ($unsent as $_ignored) {
        $left++;
    }
    $livePaused = crm_ann_is_paused($conn, $id);
    $finalStatus = $panelFailed || $livePaused
        ? 'paused'
        : ($left <= 0 ? 'completed' : 'idle');
    crm_ann_update_progress($conn, $id, [
        'status' => $finalStatus,
        'preserve_pause' => true,
        'cursor_date_jalali' => $cursor ?: $ceiling,
        'eligible_count' => $eligible,
        'last_success_count' => $sent,
        'last_fail_count' => $failed,
        'bump_sent' => 0,
        'bump_fail' => 0,
    ]);
    crm_ann_log($conn, $id, 'finished', "Status: $finalStatus; sent: $sent; failed: $failed; skipped: $skipped");

    return [
        'ok' => true,
        'sent' => $sent,
        'failed' => $failed,
        'skipped' => $skipped,
        'message' => $finalStatus,
        'cursor' => $cursor,
        'eligible' => $eligible,
    ];
    } finally {
        $conn->query("DO RELEASE_LOCK('$lockName')");
    }
}

function crm_ann_update_progress(mysqli $conn, int $id, array $fields): void
{
    $now = (int) round(microtime(true) * 1000);
    $today = today_jalali_date();
    $status = $conn->real_escape_string((string) ($fields['status'] ?? 'idle'));
    $statusSql = !empty($fields['preserve_pause'])
        ? "IF(status = 'paused', 'paused', '$status')"
        : "'$status'";
    $lastErrorSql = array_key_exists('last_error', $fields) && $fields['last_error'] !== null
        ? "'" . $conn->real_escape_string(substr((string) $fields['last_error'], 0, 255)) . "'"
        : 'NULL';
    $lastErrorUpdate = array_key_exists('last_error', $fields)
        ? ", last_error = $lastErrorSql"
        : '';
    $cursor = $conn->real_escape_string((string) ($fields['cursor_date_jalali'] ?? ''));
    $eligible = (int) ($fields['eligible_count'] ?? 0);
    $lastOk = (int) ($fields['last_success_count'] ?? 0);
    $lastFail = (int) ($fields['last_fail_count'] ?? 0);
    $bumpSent = (int) ($fields['bump_sent'] ?? 0);
    $bumpFail = (int) ($fields['bump_fail'] ?? 0);
    $sql = "UPDATE club_announcements SET
        status = $statusSql,
        cursor_date_jalali = '$cursor',
        eligible_count = $eligible,
        last_run_at = $now,
        last_run_date_jalali = '$today',
        last_success_count = $lastOk,
        last_fail_count = $lastFail,
        sent_count = COALESCE(sent_count,0) + $bumpSent,
        fail_count = COALESCE(fail_count,0) + $bumpFail,
        updated_at = $now
        $lastErrorUpdate
        WHERE id = " . (int) $id;
    $conn->query($sql);
}
