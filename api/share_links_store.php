<?php
declare(strict_types=1);

function share_links_storage_dir(): string
{
    return dirname(__DIR__) . '/uploads/share-links';
}

function share_links_public_dir(): string
{
    return '/crm/uploads/share-links';
}

function share_links_public_base(): string
{
    $configured = getenv('CRM_PUBLIC_BASE_URL');
    if (is_string($configured) && preg_match('#^https://[A-Za-z0-9.-]+(?::[0-9]+)?$#', rtrim($configured, '/'))) {
        return rtrim($configured, '/');
    }
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('#[^a-z0-9.-]#', '', $host);
    if ($host !== '') {
        return 'https://' . $host;
    }
    return 'https://startechgroup.ir';
}

function share_links_public_url(string $slug): string
{
    return share_links_public_base() . '/crm/share/' . rawurlencode($slug);
}

function share_links_image_url(string $path): string
{
    return share_links_public_base() . '/crm/' . ltrim($path, '/');
}

function share_links_ensure_schema(mysqli $conn): void
{
    $ok = $conn->query(
        "CREATE TABLE IF NOT EXISTS crm_share_links (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(160) NOT NULL,
            title VARCHAR(100) NOT NULL,
            description VARCHAR(300) NOT NULL DEFAULT '',
            image_path VARCHAR(512) NOT NULL,
            preview_path VARCHAR(512) NOT NULL,
            image_width INT DEFAULT NULL,
            image_height INT DEFAULT NULL,
            preview_width INT NOT NULL DEFAULT 1200,
            preview_height INT NOT NULL DEFAULT 630,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at BIGINT NOT NULL,
            updated_at BIGINT NOT NULL,
            UNIQUE KEY uq_share_slug (slug),
            INDEX idx_share_active_created (is_active, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    if ($ok === false) {
        throw new RuntimeException('Could not create share-link table: ' . $conn->error);
    }

    $dir = share_links_storage_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $denyPhp = $dir . '/.htaccess';
    if (!is_file($denyPhp)) {
        @file_put_contents($denyPhp, "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|cgi|pl)$\">\nRequire all denied\n</FilesMatch>\n");
    }
}

function share_links_slug(string $value): string
{
    $value = trim(mb_strtolower($value, 'UTF-8'));
    $value = strtr($value, [
        'آ' => 'a', 'ا' => 'a', 'ب' => 'b', 'پ' => 'p', 'ت' => 't', 'ث' => 's',
        'ج' => 'j', 'چ' => 'ch', 'ح' => 'h', 'خ' => 'kh', 'د' => 'd', 'ذ' => 'z',
        'ر' => 'r', 'ز' => 'z', 'ژ' => 'zh', 'س' => 's', 'ش' => 'sh', 'ص' => 's',
        'ض' => 'z', 'ط' => 't', 'ظ' => 'z', 'ع' => 'a', 'غ' => 'gh', 'ف' => 'f',
        'ق' => 'q', 'ک' => 'k', 'گ' => 'g', 'ل' => 'l', 'م' => 'm', 'ن' => 'n',
        'و' => 'v', 'ه' => 'h', 'ی' => 'y',
    ]);
    $value = preg_replace('/[^a-z0-9]+/', '-', $value);
    $value = trim((string) $value, '-');
    $value = substr($value, 0, 160);
    return $value;
}

function share_links_unique_slug(mysqli $conn, string $slug, ?int $excludeId = null): string
{
    $base = $slug !== '' ? $slug : 'share-link';
    $candidate = $base;
    $n = 2;
    while (true) {
        if ($excludeId === null) {
            $stmt = $conn->prepare('SELECT id FROM crm_share_links WHERE slug=? LIMIT 1');
            $stmt->bind_param('s', $candidate);
        } else {
            $stmt = $conn->prepare('SELECT id FROM crm_share_links WHERE slug=? AND id<>? LIMIT 1');
            $stmt->bind_param('si', $candidate, $excludeId);
        }

        function share_links_slug_exists(mysqli $conn, string $slug, ?int $excludeId = null): bool
        {
            if ($excludeId === null) {
                $stmt = $conn->prepare('SELECT id FROM crm_share_links WHERE slug=? LIMIT 1');
                $stmt->bind_param('s', $slug);
            } else {
                $stmt = $conn->prepare('SELECT id FROM crm_share_links WHERE slug=? AND id<>? LIMIT 1');
                $stmt->bind_param('si', $slug, $excludeId);
            }
            $stmt->execute();
            $row = stmt_fetch_assoc($stmt);
            $stmt->close();
            return $row !== null;
        }
        $stmt->execute();
        $row = stmt_fetch_assoc($stmt);
        $stmt->close();
        if (!$row) {
            return $candidate;
        }
        $candidate = substr($base, 0, 155) . '-' . $n;
        $n++;
    }
}

function share_links_validate_and_store(array $file): array
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Image upload failed');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Invalid image upload');
    }
    if ($size < 1 || $size > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Image size must be between 1 byte and 10 MB');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmp);
    $allowed = [
        'image/jpeg' => '.jpg',
        'image/png' => '.png',
        'image/webp' => '.webp',
    ];
    if (!isset($allowed[$mime])) {
        throw new InvalidArgumentException('Only JPG, PNG and WebP images are allowed');
    }
    $dimensions = @getimagesize($tmp);
    if (!$dimensions || (int) $dimensions[0] < 1 || (int) $dimensions[1] < 1) {
        throw new InvalidArgumentException('Invalid image dimensions');
    }
    if ((int) $dimensions[0] > 10000 || (int) $dimensions[1] > 10000) {
        throw new InvalidArgumentException('Image dimensions are too large');
    }

    $dir = share_links_storage_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Could not prepare image storage');
    }
    $id = bin2hex(random_bytes(12));
    $originalName = $id . '-original' . $allowed[$mime];
    $previewName = $id . '-preview.jpg';
    $original = $dir . '/' . $originalName;
    $preview = $dir . '/' . $previewName;
    if (!@move_uploaded_file($tmp, $original)) {
        throw new RuntimeException('Could not store uploaded image');
    }

    $previewCreated = false;
    if (function_exists('imagecreatetruecolor')) {
        $source = null;
        if ($mime === 'image/jpeg') {
            $source = @imagecreatefromjpeg($original);
        } elseif ($mime === 'image/png') {
            $source = @imagecreatefrompng($original);
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $source = @imagecreatefromwebp($original);
        }
        if ($source !== false && $source !== null) {
            $srcW = imagesx($source);
            $srcH = imagesy($source);
            $targetW = 1200;
            $targetH = 630;
            $scale = max($targetW / $srcW, $targetH / $srcH);
            $cropW = (int) round($targetW / $scale);
            $cropH = (int) round($targetH / $scale);
            $srcX = (int) round(($srcW - $cropW) / 2);
            $srcY = (int) round(($srcH - $cropH) / 2);
            $canvas = imagecreatetruecolor($targetW, $targetH);
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
            imagecopyresampled($canvas, $source, 0, 0, $srcX, $srcY, $targetW, $targetH, $cropW, $cropH);
            $previewCreated = @imagejpeg($canvas, $preview, 88);
            imagedestroy($canvas);
            imagedestroy($source);
        }
    }
    if (!$previewCreated) {
        $preview = $original;
        $previewName = $originalName;
    }

    return [
        'image_path' => 'uploads/share-links/' . $originalName,
        'preview_path' => 'uploads/share-links/' . $previewName,
        'image_width' => (int) $dimensions[0],
        'image_height' => (int) $dimensions[1],
        'preview_width' => $previewCreated ? 1200 : (int) $dimensions[0],
        'preview_height' => $previewCreated ? 630 : (int) $dimensions[1],
        'mime' => $previewCreated ? 'image/jpeg' : $mime,
    ];
}

function share_links_delete_files(array $row): void
{
    foreach (['image_path', 'preview_path'] as $key) {
        $path = (string) ($row[$key] ?? '');
        if ($path === '') {
            continue;
        }
        $full = dirname(__DIR__) . '/' . ltrim($path, '/');
        if (strpos(realpath(dirname($full)) ?: '', realpath(dirname(__DIR__) . '/uploads/share-links') ?: '') === 0
            && is_file($full)) {
            @unlink($full);
        }
    }
}

function share_links_row_output(array $row): array
{
    $slug = (string) $row['slug'];
    return [
        'id' => (int) $row['id'],
        'slug' => $slug,
        'title' => (string) $row['title'],
        'description' => (string) $row['description'],
        'imagePath' => (string) $row['image_path'],
        'previewPath' => (string) $row['preview_path'],
        'imageUrl' => share_links_image_url((string) $row['preview_path']),
        'originalImageUrl' => share_links_image_url((string) $row['image_path']),
        'url' => share_links_public_url($slug),
        'imageWidth' => (int) $row['image_width'],
        'imageHeight' => (int) $row['image_height'],
        'previewWidth' => (int) $row['preview_width'],
        'previewHeight' => (int) $row['preview_height'],
        'isActive' => (bool) $row['is_active'],
        'createdAt' => (int) $row['created_at'],
        'updatedAt' => (int) $row['updated_at'],
    ];
}
