<?php
// SMS.php loads this path first. lottery-sync.php loads the same library directly.
if (is_file(__DIR__ . '/sms_lib/serial-utils.php')) {
    require_once __DIR__ . '/sms_lib/serial-utils.php';
} else {
    require_once __DIR__ . '/crm-php/crm/serial-utils.php';
}
