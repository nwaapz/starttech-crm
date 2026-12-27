<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$conn = payamesh_mysqli();
require_once __DIR__ . '/share_links_store.php';
share_links_ensure_schema($conn);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!preg_match('#/share/([^/]+)$#', $path, $m)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

$slug = rawurldecode($m[1]);
$stmt = $conn->prepare('SELECT * FROM crm_share_links WHERE slug=? AND is_active=1 LIMIT 1');
$stmt->bind_param('s', $slug);
$stmt->execute();
$row = stmt_fetch_assoc($stmt);
$stmt->close();
if (!$row) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

$title = (string) $row['title'];
$description = (string) $row['description'];
$previewPath = (string) $row['preview_path'];
$imageUrl = share_links_image_url($previewPath);
$pageUrl = share_links_public_url($slug);
$extension = strtolower(pathinfo($previewPath, PATHINFO_EXTENSION));
$mime = $extension === 'webp' ? 'image/webp' : ($extension === 'png' ? 'image/png' : 'image/jpeg');
$width = (int) $row['preview_width'];
$height = (int) $row['preview_height'];
$escape = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: public, max-age=300');
header('X-Robots-Tag: index, follow');
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?php echo $escape($title); ?></title>
  <meta name="description" content="<?php echo $escape($description); ?>">
  <meta property="og:type" content="website">
  <meta property="og:title" content="<?php echo $escape($title); ?>">
  <meta property="og:description" content="<?php echo $escape($description); ?>">
  <meta property="og:image" content="<?php echo $escape($imageUrl); ?>">
  <meta property="og:image:secure_url" content="<?php echo $escape($imageUrl); ?>">
  <meta property="og:image:type" content="<?php echo $escape($mime); ?>">
  <meta property="og:image:width" content="<?php echo $width; ?>">
  <meta property="og:image:height" content="<?php echo $height; ?>">
  <meta property="og:url" content="<?php echo $escape($pageUrl); ?>">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?php echo $escape($title); ?>">
  <meta name="twitter:description" content="<?php echo $escape($description); ?>">
  <meta name="twitter:image" content="<?php echo $escape($imageUrl); ?>">
  <link rel="canonical" href="<?php echo $escape($pageUrl); ?>">
  <style>
    *{box-sizing:border-box}body{margin:0;font-family:Tahoma,Arial,sans-serif;background:#f5f7fb;color:#172033}
    main{max-width:900px;margin:24px auto;padding:0 16px}article{background:#fff;border-radius:18px;overflow:hidden;box-shadow:0 12px 35px rgba(27,40,72,.12)}
    img{display:block;width:100%;height:auto;max-height:520px;object-fit:contain;background:#eef1f6}.content{padding:28px}
    h1{margin:0 0 12px;font-size:28px;line-height:1.4}p{margin:0 0 22px;color:#596176;line-height:1.8}
    a{display:inline-block;padding:12px 18px;border-radius:10px;background:#1f5eff;color:#fff;text-decoration:none;font-weight:700}
  </style>
</head>
<body>
  <main><article>
    <img src="<?php echo $escape($imageUrl); ?>" alt="<?php echo $escape($title); ?>">
    <div class="content">
      <h1><?php echo $escape($title); ?></h1>
      <?php if ($description !== ''): ?><p><?php echo nl2br($escape($description)); ?></p><?php endif; ?>
      <a href="<?php echo $escape(share_links_public_base() . '/crm/'); ?>">بازگشت به وب‌سایت</a>
    </div>
  </article></main>
</body>
</html>
