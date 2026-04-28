<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$row = $pdo->query("SELECT task_number FROM hardware_requests WHERE task_number LIKE 'SCTASK%' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
echo json_encode($row, JSON_PRETTY_PRINT);
