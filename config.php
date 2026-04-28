<?php
// Database Configuration for Mental Wellness Website
// This file contains database connection settings

// Database credentials
$databaseUrl = getenv('MYSQL_PUBLIC_URL') ?: getenv('MYSQL_URL') ?: getenv('DATABASE_URL');
if ($databaseUrl !== false) {
    $parts = parse_url($databaseUrl);
    if ($parts && isset($parts['scheme'], $parts['host'], $parts['user'], $parts['pass'], $parts['path']) && $parts['scheme'] === 'mysql') {
        define('DB_HOST', $parts['host']);
        define('DB_PORT', $parts['port'] ?? 3306);
        define('DB_USER', $parts['user']);
        define('DB_PASS', $parts['pass']);
        define('DB_NAME', ltrim($parts['path'], '/'));
    } else {
        die('Invalid or unsupported DATABASE_URL. Expected a MySQL database URL.');
    }
} else {
    define('DB_HOST', getenv('DB_HOST') ?: getenv('MYSQLHOST') ?: getenv('MYSQL_HOST') ?: 'metro.proxy.rlwy.net');
    define('DB_PORT', getenv('DB_PORT') ?: getenv('MYSQL_PORT') ?: 43934);
    define('DB_USER', getenv('DB_USER') ?: getenv('MYSQL_USER') ?: 'root');
    define('DB_PASS', getenv('DB_PASS') ?: getenv('MYSQL_PASSWORD') ?: 'dOUFLaCZugdmzAEjclznKCyQBNNZwmvb');
    define('DB_NAME', getenv('DB_NAME') ?: getenv('MYSQL_DATABASE') ?: 'railway');
}

// Create database connection
function getDBConnection() {
    try {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        
        // Check connection
        if ($conn->connect_error) {
            die("Connection failed: " . $conn->connect_error);
        }
        
        // Set charset to utf8mb4 for proper character support
        $conn->set_charset("utf8mb4");
        
        return $conn;
    } catch (Exception $e) {
        die("Database connection error: " . $e->getMessage());
    }
}

// Session configuration for security
ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
ini_set('session.cookie_secure', 0); // Set to 1 if using HTTPS
ini_set('session.cookie_samesite', 'Strict');

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
?>
