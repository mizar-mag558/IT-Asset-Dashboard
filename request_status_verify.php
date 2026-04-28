<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$col = $pdo->query("SHOW COLUMNS FROM hardware_requests LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
$sample = $pdo->query("SELECT id, task_number, status FROM hardware_requests ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(['status_column' => $col, 'sample' => $sample], JSON_PRETTY_PRINT);
