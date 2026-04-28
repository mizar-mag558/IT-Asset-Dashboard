<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$count = syncDraftLowStockPurchaseOrders($pdo, 'Diagnostic');
echo json_encode(['created' => $count], JSON_PRETTY_PRINT);
