<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$col = $pdo->query("SHOW COLUMNS FROM hardware_requests LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
echo json_encode($col, JSON_PRETTY_PRINT);
