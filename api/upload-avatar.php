<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';

header('Content-Type: application/json');

function usersTableAvailable(PDO $pdo): bool {
    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $statement->execute(['users']);
    return (bool) $statement->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'msg' => 'Method not allowed']);
    exit;
}

if (!verifyCsrf($_POST['csrf'] ?? '')) {
    echo json_encode(['ok' => false, 'msg' => 'Invalid security token']);
    exit;
}

$err = $_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE;
if ($err !== UPLOAD_ERR_OK) {
    $msg = match($err) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds size limit.',
        UPLOAD_ERR_NO_FILE                         => 'No file selected.',
        default                                    => 'Upload error.',
    };
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
}

$file = $_FILES['avatar'];
if ($file['size'] > 2 * 1024 * 1024) {
    echo json_encode(['ok' => false, 'msg' => 'File too large. Maximum 2 MB.']);
    exit;
}

$finfo  = new finfo(FILEINFO_MIME_TYPE);
$mime   = $finfo->file($file['tmp_name']);
$extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
if (!isset($extMap[$mime])) {
    echo json_encode(['ok' => false, 'msg' => 'Only JPG, PNG, GIF, or WEBP images are allowed.']);
    exit;
}

$user      = currentUser();
$pdo       = getPDO();

if (!usersTableAvailable($pdo)) {
    echo json_encode(['ok' => false, 'msg' => 'Avatar uploads are unavailable until the users table exists in Railway.']);
    exit;
}

$uploadDir = dirname(__DIR__) . '/uploads/avatars/';

if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0775, true);
}

$existing = $pdo->prepare('SELECT avatar_url FROM users WHERE id = ?');
$existing->execute([$user['id']]);
$oldUrl = $existing->fetchColumn();
if ($oldUrl && str_starts_with($oldUrl, '/') && str_contains($oldUrl, '/uploads/avatars/')) {
    $oldPath = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . $oldUrl;
    if (is_file($oldPath)) {
        unlink($oldPath);
    }
}

$filename = 'u' . $user['id'] . '_' . bin2hex(random_bytes(4)) . '.' . $extMap[$mime];
$dest     = $uploadDir . $filename;

if (!move_uploaded_file($file['tmp_name'], $dest)) {
    echo json_encode(['ok' => false, 'msg' => 'Could not save file. Check server write permissions.']);
    exit;
}

$webBase   = rtrim(str_replace($_SERVER['DOCUMENT_ROOT'], '', dirname(__DIR__)), '/');
$avatarUrl = $webBase . '/uploads/avatars/' . $filename;

$pdo->prepare('UPDATE users SET avatar_url = ? WHERE id = ?')->execute([$avatarUrl, $user['id']]);
$_SESSION['user_avatar'] = $avatarUrl;

echo json_encode(['ok' => true, 'url' => $avatarUrl]);
