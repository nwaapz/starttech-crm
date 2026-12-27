<?php
declare(strict_types=1);

require_once __DIR__ . '/share_links_store.php';

function crm_share_links_require_admin(array $user): void
{
    $role = (int) ($user['role'] ?? 0);
    if (!in_array($role, [1, 5], true)) {
        json_error('Administrator access required', 403);
    }
}

function crm_handle_share_links_routes(mysqli $conn, string $method, string $path, array $user): bool
{
    if (!starts_with($path, '/share-links')) {
        return false;
    }
    share_links_ensure_schema($conn);
    crm_share_links_require_admin($user);

    if ($path === '/share-links' && $method === 'GET') {
        $res = $conn->query('SELECT * FROM crm_share_links ORDER BY created_at DESC, id DESC');
        $items = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $items[] = share_links_row_output($row);
            }
        }
        json_out(['items' => $items]);
    }

    if ($path === '/share-links' && $method === 'POST') {
        if (!isset($_FILES['image'])) {
            json_error('Image is required', 400);
        }
        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $requestedSlug = trim((string) ($_POST['slug'] ?? ''));
        $isActive = ($_POST['isActive'] ?? '1') === '1' || ($_POST['isActive'] ?? '1') === 'true';
        if ($title === '' || mb_strlen($title, 'UTF-8') > 100) {
            json_error('Title is required and must be 100 characters or fewer', 400);
        }
        if (mb_strlen($description, 'UTF-8') > 300) {
            json_error('Description must be 300 characters or fewer', 400);
        }
        $slug = share_links_slug($requestedSlug !== '' ? $requestedSlug : $title);
        if ($slug === '') {
            json_error('A valid URL slug is required', 400);
        }
        if ($requestedSlug !== '' && share_links_slug_exists($conn, $slug)) {
            json_error('This URL slug is already in use', 409);
        }
        try {
            $stored = share_links_validate_and_store($_FILES['image']);
            if ($requestedSlug === '') {
                $slug = share_links_unique_slug($conn, $slug);
            }
        } catch (InvalidArgumentException $e) {
            json_error($e->getMessage(), 400);
        } catch (Throwable $e) {
            json_error($e->getMessage(), 500);
        }
        $now = (int) round(microtime(true) * 1000);
        $stmt = $conn->prepare(
            'INSERT INTO crm_share_links
             (slug,title,description,image_path,preview_path,image_width,image_height,preview_width,preview_height,is_active,created_at,updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $isActiveInt = $isActive ? 1 : 0;
        $stmt->bind_param(
            'sssssiiiiiii',
            $slug,
            $title,
            $description,
            $stored['image_path'],
            $stored['preview_path'],
            $stored['image_width'],
            $stored['image_height'],
            $stored['preview_width'],
            $stored['preview_height'],
            $isActiveInt,
            $now,
            $now
        );
        if (!$stmt->execute()) {
            $stmt->close();
            json_error('Could not save share link: ' . $conn->error, 400);
        }
        $id = (int) $stmt->insert_id;
        $stmt->close();
        $stmt = $conn->prepare('SELECT * FROM crm_share_links WHERE id=? LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = stmt_fetch_assoc($stmt);
        $stmt->close();
        json_out(['item' => share_links_row_output($row)], 201);
    }

    if (preg_match('#^/share-links/(\d+)$#', $path, $m)) {
        $id = (int) $m[1];
        $stmt = $conn->prepare('SELECT * FROM crm_share_links WHERE id=? LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = stmt_fetch_assoc($stmt);
        $stmt->close();
        if (!$row) {
            json_error('Share link not found', 404);
        }

        if ($method === 'POST') {
            $title = trim((string) ($_POST['title'] ?? $row['title']));
            $description = trim((string) ($_POST['description'] ?? $row['description']));
            $requestedSlug = trim((string) ($_POST['slug'] ?? $row['slug']));
            $isActive = isset($_POST['isActive']) ? (($_POST['isActive'] === '1' || $_POST['isActive'] === 'true') ? 1 : 0) : (int) $row['is_active'];
            if ($title === '' || mb_strlen($title, 'UTF-8') > 100) {
                json_error('Title is required and must be 100 characters or fewer', 400);
            }
            if (mb_strlen($description, 'UTF-8') > 300) {
                json_error('Description must be 300 characters or fewer', 400);
            }
            $slug = share_links_slug($requestedSlug);
            if ($slug === '') {
                json_error('A valid URL slug is required', 400);
            }
            if (share_links_slug_exists($conn, $slug, $id)) {
                json_error('This URL slug is already in use', 409);
            }
            $slug = share_links_unique_slug($conn, $slug, $id);

            $stored = [
                'image_path' => $row['image_path'],
                'preview_path' => $row['preview_path'],
                'image_width' => $row['image_width'],
                'image_height' => $row['image_height'],
                'preview_width' => $row['preview_width'],
                'preview_height' => $row['preview_height'],
            ];
            $replaceImage = isset($_FILES['image']) && (int) $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE;
            if ($replaceImage) {
                try {
                    $stored = share_links_validate_and_store($_FILES['image']);
                } catch (InvalidArgumentException $e) {
                    json_error($e->getMessage(), 400);
                }
            }
            $now = (int) round(microtime(true) * 1000);
            $stmt = $conn->prepare(
                'UPDATE crm_share_links SET slug=?, title=?, description=?, image_path=?, preview_path=?, image_width=?, image_height=?, preview_width=?, preview_height=?, is_active=?, updated_at=? WHERE id=?'
            );
            $stmt->bind_param(
                'sssssiiiiiii',
                $slug,
                $title,
                $description,
                $stored['image_path'],
                $stored['preview_path'],
                $stored['image_width'],
                $stored['image_height'],
                $stored['preview_width'],
                $stored['preview_height'],
                $isActive,
                $now,
                $id
            );
            if (!$stmt->execute()) {
                $stmt->close();
                json_error('Could not update share link: ' . $conn->error, 400);
            }
            $stmt->close();
            if ($replaceImage) {
                share_links_delete_files($row);
            }
            $stmt = $conn->prepare('SELECT * FROM crm_share_links WHERE id=? LIMIT 1');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $updated = stmt_fetch_assoc($stmt);
            $stmt->close();
            json_out(['item' => share_links_row_output($updated)]);
        }

        if ($method === 'DELETE') {
            share_links_delete_files($row);
            $stmt = $conn->prepare('DELETE FROM crm_share_links WHERE id=?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            json_out(['ok' => true]);
        }
    }

    return false;
}
