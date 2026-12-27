<?php
/** Shared Bearer authentication for the WhatsApp read API and schema endpoint. */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function whatsapp_api_secret(): string
{
    $fromEnv = getenv('CRM_WHATSAPP_API_TOKEN');
    if (is_string($fromEnv) && trim($fromEnv) !== '') {
        return trim($fromEnv);
    }
    $file = getenv('CRM_WHATSAPP_API_TOKEN_FILE');
    $path = is_string($file) && trim($file) !== ''
        ? trim($file)
        : dirname(__DIR__) . '/config/whatsapp_api_token';
    if (is_file($path) && is_readable($path)) {
        $contents = file_get_contents($path);
        return is_string($contents) ? trim($contents) : '';
    }
    return '';
}

function whatsapp_require_token(): void
{
    $expected = whatsapp_api_secret();
    if ($expected === '' || strlen($expected) < 32) {
        json_error('WhatsApp API token is not configured on the server', 500);
    }
    $provided = bearer_token();
    if ($provided === null || !hash_equals($expected, $provided)) {
        json_error('Invalid credentials', 401);
    }
}
