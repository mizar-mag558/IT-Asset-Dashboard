<?php
$host = 'metro.proxy.rlwy.net:43934';
$user = 'root';
$password = 'dOUFLaCZugdmzAEjclznKCyQBNNZwmvb';
$database = 'railway';

$conn = new mysqli($host, $user, $password, $database);
if ($conn->connect_error) die('Connection failed: ' . $conn->connect_error);

echo "HARDWARE_PRODUCTS TABLE STRUCTURE:\n";
echo "===================================\n\n";

$result = $conn->query('SHOW CREATE TABLE hardware_products');
if ($result) {
    $row = $result->fetch_assoc();
    echo $row['Create Table'] . "\n\n";
}

echo "HARDWARE_PRODUCTS COLUMNS:\n";
$sql = 'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = "railway" AND TABLE_NAME = "hardware_products" ORDER BY ORDINAL_POSITION';
$result = $conn->query($sql);

if ($result && $result->num_rows > 0) {
    printf("%-20s | %-30s | Null | Key | Extra\n", 'Column', 'Type');
    echo str_repeat('-', 110) . "\n";
    
    while ($row = $result->fetch_assoc()) {
        printf("%-20s | %-30s | %-4s | %-3s | %s\n",
            $row['COLUMN_NAME'],
            $row['COLUMN_TYPE'],
            $row['IS_NULLABLE'],
            $row['COLUMN_KEY'],
            $row['EXTRA']
        );
    }
}

$conn->close();
?>
