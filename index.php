<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);
}
$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/.');
if (!empty($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}


if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function usersTableAvailable(PDO $pdo): bool {
    static $available = null;
    if ($available !== null) {
        return $available;
    }

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $statement->execute(['users']);
    $available = (bool) $statement->fetchColumn();

    return $available;
}

function signInSessionUser(array $user): void {
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['user_avatar'] = $user['avatar_url'] ?? null;
    header('Location: dashboard.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf'])) {
        $error = 'Invalid security token. Please try again.';
    } else {
    require_once __DIR__ . '/config/db.php';
    $action = $_POST['action'];

    if ($action === 'login') {
        $email = trim($_POST['email'] ?? '');
        $pass  = $_POST['password'] ?? '';
        if ($email && $pass) {
            $pdo  = getPDO();
            if (usersTableAvailable($pdo)) {
                $stmt = $pdo->prepare('SELECT id, name, email, password_hash, role, avatar_url FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $user = $stmt->fetch();
                if ($user && $user['password_hash'] && password_verify($pass, $user['password_hash'])) {
                    signInSessionUser($user);
                }
            } else {
                if ($email === 'admin@stockroom.com' && $pass === 'password') {
                    signInSessionUser([
                        'id' => 1,
                        'name' => 'Shared Admin',
                        'email' => 'admin@stockroom.com',
                        'role' => 'admin',
                        'avatar_url' => null,
                    ]);
                }
            }
            $error = 'Invalid email or password.';
        } else {
            $error = 'Please fill in all fields.';
        }
    } elseif ($action === 'register') {
        $name    = trim($_POST['name'] ?? '');
        $email   = trim($_POST['email'] ?? '');
        $pass    = $_POST['password'] ?? '';
        $confirm = $_POST['confirm'] ?? '';
        if (!$name || !$email || !$pass) {
            $error = 'Please fill in all fields.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Invalid email address.';
        } elseif (strlen($pass) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif ($pass !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $pdo  = getPDO();
            if (!usersTableAvailable($pdo)) {
                $error = 'Registration is disabled until the users table exists in Railway.';
            } else {
                $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
                $stmt->execute([$email]);
                if ($stmt->fetch()) {
                    $error = 'An account with that email already exists.';
                } else {
                    $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
                    $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, "user")');
                    $stmt->execute([$name, $email, $hash]);
                    signInSessionUser([
                        'id' => (int) $pdo->lastInsertId(),
                        'name' => $name,
                        'email' => $email,
                        'role' => 'user',
                        'avatar_url' => null,
                    ]);
                }
            }
        }
    }
    }
}

$tab = $_GET['tab'] ?? 'login';

function h($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>IT Asset Dashboard — Sign In</title>
<link rel="icon" type="image/svg+xml" href="<?= h($basePath) ?>/assets/favicon.svg?v=1">
<link rel="stylesheet" href="<?= h($basePath) ?>/assets/css/style.css?v=1">
</head>
<body>
<div class="auth-page">
  <div class="auth-card">
    <div class="auth-logo">
      <img src="assets/img/logo.png" alt="IT Asset Dashboard" style="width:72px;height:72px;object-fit:contain;margin-bottom:8px">
      <div class="auth-logo-name">IT Asset Dashboard</div>
      <div class="auth-logo-sub">IT Asset Intelligence Platform</div>
    </div>

    <?php if ($error): ?>
    <div class="alert alert-danger"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if (isset($_GET['registered'])): ?>
    <div class="alert alert-success">Account created! Please sign in.</div>
    <?php endif; ?>

    <div style="display:flex;gap:0;margin-bottom:20px;border:1px solid var(--border);border-radius:var(--radius);overflow:hidden">
      <a href="?tab=login"
         style="flex:1;text-align:center;padding:9px;font-size:13px;font-weight:600;<?= $tab !== 'register' ? 'background:var(--accent);color:#fff' : 'color:var(--muted)' ?>">
        Sign In</a>
      <a href="?tab=register"
         style="flex:1;text-align:center;padding:9px;font-size:13px;font-weight:600;<?= $tab === 'register' ? 'background:var(--accent);color:#fff' : 'color:var(--muted)' ?>">
        Register</a>
    </div>

    <?php if ($tab !== 'register'): ?>
    <form method="POST">
      <input type="hidden" name="action" value="login">
      <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
      <div class="form-group">
        <label class="form-label">Email</label>
        <input type="email" name="email" class="form-control" placeholder="you@company.com" required>
      </div>
      <div class="form-group">
        <label class="form-label">Password</label>
        <input type="password" name="password" class="form-control" placeholder="••••••••" required>
      </div>
      <button type="submit" class="btn btn-primary w-full">Sign In</button>
    </form>
    <?php else: ?>
    <form method="POST">
      <input type="hidden" name="action" value="register">
      <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
      <div class="form-group">
        <label class="form-label">Full Name</label>
        <input type="text" name="name" class="form-control" placeholder="Jane Smith" required>
      </div>
      <div class="form-group">
        <label class="form-label">Email</label>
        <input type="email" name="email" class="form-control" placeholder="you@company.com" required>
      </div>
      <div class="form-group">
        <label class="form-label">Password</label>
        <input type="password" name="password" class="form-control" placeholder="Min. 8 characters" required>
      </div>
      <div class="form-group">
        <label class="form-label">Confirm Password</label>
        <input type="password" name="confirm" class="form-control" placeholder="••••••••" required>
      </div>
      <button type="submit" class="btn btn-primary w-full">Create Account</button>
    </form>
    <?php endif; ?>

    <div class="auth-footer">
      Shared login: <strong>admin@stockroom.com</strong> / <strong>password</strong>
    </div>
  </div>
</div>
</body>
</html>
