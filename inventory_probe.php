<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$current = $pdo->query("SELECT DATABASE() AS db")->fetch(PDO::FETCH_ASSOC);
$rows = $pdo->query("SELECT id, product_id, quantity_on_hand, reorder_threshold, reorder_quantity, warranty_expiry, last_restocked FROM inventory ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(['database' => $current['db'] ?? null, 'rows' => $rows], JSON_PRETTY_PRINT);
