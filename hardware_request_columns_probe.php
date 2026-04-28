<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$columns = $pdo->query("SHOW COLUMNS FROM hardware_requests")->fetchAll(PDO::FETCH_ASSOC);
$wanted = ['request_description', 'ai_feasibility_status', 'ai_feasibility_reason'];
$present = [];
foreach ($columns as $column) {
    if (in_array($column['Field'], $wanted, true)) {
        $present[$column['Field']] = $column['Type'];
    }
}
echo json_encode($present, JSON_PRETTY_PRINT);
