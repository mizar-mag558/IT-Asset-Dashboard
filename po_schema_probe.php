<?php
require __DIR__ . '/config/db.php';
$pdo = getPDO();
$tables = ['purchase_orders','purchase_order_items'];
foreach ($tables as $table) {
  echo "TABLE:$table\n";
  foreach ($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    echo $c['Field'] . '|' . $c['Type'] . "\n";
  }
}
