<?php
// Railway auto-detects from env variables: MYSQL_URL, DATABASE_URL, or MYSQLHOST/MYSQLPORT/etc.
// For local development, set values below directly.
if (getenv('MYSQL_URL') !== false || getenv('DATABASE_URL') !== false) {
    $url = parse_url(getenv('MYSQL_URL') ?: getenv('DATABASE_URL'));
    define('DB_HOST', $url['host']);
    define('DB_PORT', $url['port'] ?? 3306);
    define('DB_NAME', ltrim($url['path'], '/'));
    define('DB_USER', $url['user']);
    define('DB_PASS', $url['pass']);
} elseif (getenv('MYSQLHOST') !== false) {
    define('DB_HOST', getenv('MYSQLHOST'));
    define('DB_PORT', getenv('MYSQLPORT') ?: 3306);
    define('DB_NAME', getenv('MYSQLDATABASE') ?: 'it_asset_dashboard');
    define('DB_USER', getenv('MYSQLUSER') ?: 'root');
    define('DB_PASS', getenv('MYSQLPASSWORD') ?: '');
} else {
    // Local dev fallback
    define('DB_HOST', 'localhost');
    define('DB_PORT', 3306);
    define('DB_NAME', 'it_asset_dashboard');
    define('DB_USER', 'root');
    define('DB_PASS', '');
}

define('DB_CHARSET', 'utf8mb4');

function getPDO(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    }
    return $pdo;
}
