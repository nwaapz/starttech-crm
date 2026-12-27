<?php
declare(strict_types=1);

require_once __DIR__ . '/api/bootstrap.php';

$conn = payamesh_mysqli();
require_once __DIR__ . '/api/share_links_store.php';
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
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

$title = (string) $row['title'];
$description = (string) $row['description'];
$imagePath = (string) $row['preview_path'];
$imageUrl = share_links_image_url($imagePath);
$pageUrl = share_links_public_url($slug);
$mime = pathinfo($imagePath, PATHINFO_EXTENSION) === '.webp' ? 'image/webp'
    : (pathinfo($imagePath, PATHINFO_EXTENSION) === '.png' ? 'image/png' : 'image/jpeg');
$width = (int) $row['preview_width'];
$height = (int) $row['preview_height'];

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Robots-Tag: index, follow');

$e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$mainUrl = share_links_public_base() . '/crm/';
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($title) ?></title>
  <meta name="description" content="<?= $e($description) ?>">
  <meta property="og:type" content="website">
  <meta property="og:title" content="<?= $e($title) ?>">
  <meta property="og:description" content="<?= $e($description) ?>">
  <meta property="og:image" content="<?= $e($imageUrl) ?>">
  <meta property="og:image:secure_url" content="<?= $e($imageUrl) ?>">
  <meta property="og:image:type" content="<?= $e($mime) ?>">
  <meta property="og:image:width" content="<?= $width ?>">
  <meta property="og:image:height" content="<?= $height ?>">
  <meta property="og:url" content="<?= $e($pageUrl) ?>">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?= $e($title) ?>">
  <meta name="twitter:description" content="<?= $e($description) ?>">
  <meta name="twitter:image" content="<?= $e($imageUrl) ?>">
  <link rel="canonical" href="<?= $e($pageUrl) ?>">
  <style>
    *{box-sizing:border-box}body{margin:0;font-family:Tahoma,Arial,sans-serif;background:#f5f7fb;color:#172033}
    main{max-width:900px;margin:0 auto;padding:24px}article{background:#fff;border-radius:18px;overflow:hidden;box-shadow:0 12px 35px rgba(27,40,72,.12)}
    img{display:block;width:100%;height:auto;max-height:520px;object-fit:contain;background:#eef1f6}
    .content{padding:28px}.content h1{margin:0 0 12px;font-size:28px;line-height:1.4}.content p{margin:0 0 22px;color:#596176;line-height:1.8}
    .site-link{display:inline-block;padding:12px 18px;border-radius:10px;background:#1f5eff;color:#fff;text-decoration:none;font-weight:700}
    @media(max-width:600px){main{padding:12px}.content{padding:20px}.content h1{font-size:22px}}
  </style>
</head>
<body>
  <main>
    <article>
      <img src="<?= $e($imageUrl) ?>" alt="<?= $e($title) ?>">
      <div class="content">
        <h1><?= $e($title) ?></h1>
        <?php if ($description !== ''): ?><p><?= nl2br($e($description)) ?></p><?php endif; ?>
        <a class="site-link" href="<?= $e($mainUrl) ?>">بازگشت به وب‌سایت</a>
      </div>
    </article>
  </main>
</body>
</html>
