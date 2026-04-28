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

$data = json_decode(file_get_contents('php://input'), true);
if (!verifyCsrf($data['csrf'] ?? '')) {
    echo json_encode(['ok' => false, 'msg' => 'Invalid CSRF token']);
    exit;
}

$user   = currentUser();
$pdo    = getPDO();
$usersAvailable = usersTableAvailable($pdo);

if (!$usersAvailable) {
    echo json_encode(['ok' => false, 'msg' => 'Password changes are unavailable until the users table exists in Railway.']);
    exit;
}

$stmt   = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$row    = $stmt->fetch();

$current = $data['current'] ?? '';
$newPass = $data['new'] ?? '';
$confirm = $data['confirm'] ?? '';

if (strlen($newPass) < 8) {
    echo json_encode(['ok' => false, 'msg' => 'New password must be at least 8 characters.']);
    exit;
}
if ($newPass !== $confirm) {
    echo json_encode(['ok' => false, 'msg' => 'New passwords do not match.']);
    exit;
}
if ($row['password_hash'] && !password_verify($current, $row['password_hash'])) {
    echo json_encode(['ok' => false, 'msg' => 'Current password is incorrect.']);
    exit;
}

$hash = password_hash($newPass, PASSWORD_BCRYPT, ['cost' => 12]);
$pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $user['id']]);

echo json_encode(['ok' => true, 'msg' => 'Password updated successfully.']);
