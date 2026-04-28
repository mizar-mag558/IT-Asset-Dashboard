<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$inventory = $pdo->query("SELECT id, product_id, quantity_on_hand, reorder_threshold, reorder_quantity FROM inventory ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$products = $pdo->query("SELECT id, name, category, status, is_current_stock FROM hardware_products ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(['inventory' => $inventory, 'products' => $products], JSON_PRETTY_PRINT);
