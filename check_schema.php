<?php
// Database connection details for Railway
$host = 'metro.proxy.rlwy.net:43934';
$user = 'root';
$password = 'dOUFLaCZugdmzAEjclznKCyQBNNZwmvb';
$database = 'railway';

// Create connection
$conn = new mysqli($host, $user, $password, $database);

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

echo "=== RAILWAY DATABASE SCHEMA INSPECTION ===\n\n";

// Get all tables in the database
echo "1. ALL TABLES IN DATABASE 'railway':\n";
echo "=====================================\n";
$sql = "SELECT TABLE_NAME, TABLE_TYPE, TABLE_ROWS FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'railway' ORDER BY TABLE_NAME";
$result = $conn->query($sql);

$tables = [];
if ($result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $tables[] = $row['TABLE_NAME'];
        echo sprintf("%-30s | Type: %-10s | Rows: %s\n", 
            $row['TABLE_NAME'], 
            $row['TABLE_TYPE'], 
            ($row['TABLE_ROWS'] !== null ? $row['TABLE_ROWS'] : 'N/A')
        );
    }
} else {
    echo "No tables found.\n";
}

// Check if market_prices exists
echo "\n2. MARKET_PRICES TABLE EXISTENCE:\n";
echo "==================================\n";
$market_prices_exists = in_array('market_prices', $tables);
echo "market_prices table exists: " . ($market_prices_exists ? "YES\n" : "NO\n");

// Get structure of key tables
$key_tables = ['inventory', 'hardware_requests', 'market_prices'];

foreach ($key_tables as $table) {
    if (in_array($table, $tables)) {
        echo "\n3. COLUMNS IN TABLE '$table':\n";
        echo str_repeat("=", 50) . "\n";
        
        $sql = "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA, COLUMN_DEFAULT
                FROM INFORMATION_SCHEMA.COLUMNS 
                WHERE TABLE_SCHEMA = 'railway' AND TABLE_NAME = '$table' 
                ORDER BY ORDINAL_POSITION";
        
        $result = $conn->query($sql);
        
        if ($result && $result->num_rows > 0) {
            printf("%-20s | %-25s | Null | Key | Extra\n", "Column", "Type");
            echo str_repeat("-", 100) . "\n";
            
            while ($row = $result->fetch_assoc()) {
                printf("%-20s | %-25s | %-4s | %-3s | %s\n",
                    $row['COLUMN_NAME'],
                    $row['COLUMN_TYPE'],
                    $row['IS_NULLABLE'],
                    $row['COLUMN_KEY'],
                    $row['EXTRA']
                );
            }
        }
    }
}

// Get detailed structure for inventory table if it exists
if (in_array('inventory', $tables)) {
    echo "\n4. FULL TABLE DEFINITION FOR 'inventory':\n";
    echo "==========================================\n";
    $result = $conn->query("SHOW CREATE TABLE inventory");
    if ($result) {
        $row = $result->fetch_assoc();
        echo $row['Create Table'] . "\n";
    }
}

// Get detailed structure for hardware_requests table if it exists
if (in_array('hardware_requests', $tables)) {
    echo "\n5. FULL TABLE DEFINITION FOR 'hardware_requests':\n";
    echo "==================================================\n";
    $result = $conn->query("SHOW CREATE TABLE hardware_requests");
    if ($result) {
        $row = $result->fetch_assoc();
        echo $row['Create Table'] . "\n";
    }
}

// Summary
echo "\n6. SUMMARY:\n";
echo "===========\n";
echo "Total tables in database: " . count($tables) . "\n";
echo "Tables: " . implode(", ", $tables) . "\n";
echo "market_prices exists: " . ($market_prices_exists ? "YES" : "NO") . "\n";

$conn->close();
?>
