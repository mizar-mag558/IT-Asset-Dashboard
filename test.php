<?php
// test.php
// Uses shared config.php database connection to update the first row in the `test` table.

require_once __DIR__ . '/config.php';

try {
    $conn = getDBConnection();
    echo "✅ Connection successful!\n";

    $testAmount = 2;
    if (isset($_GET['x'])) {
        $testAmount = intval($_GET['x']);
    } elseif (getenv('TEST_AMOUNT') !== false) {
        $testAmount = intval(getenv('TEST_AMOUNT'));
    }

    if ($testAmount !== null) {
        $firstRowResult = $conn->query('SELECT id FROM `test` ORDER BY id ASC LIMIT 1');
        if ($firstRowResult === false) {
            throw new Exception('Failed to query test table: ' . $conn->error);
        }

        $firstRow = $firstRowResult->fetch_assoc();
        if ($firstRow && isset($firstRow['id'])) {
            $oldId = intval($firstRow['id']);
            $stmt = $conn->prepare('UPDATE `test` SET id = ? WHERE id = ?');
            if ($stmt === false) {
                throw new Exception('Failed to prepare update statement: ' . $conn->error);
            }

            $stmt->bind_param('ii', $testAmount, $oldId);
            $stmt->execute();
            if ($stmt->error) {
                throw new Exception('Failed to execute update: ' . $stmt->error);
            }

            echo "✅ Updated first row id from {$oldId} to {$testAmount}.\n";
            $stmt->close();
        } else {
            echo "⚠️ No rows found in the `test` table to update.\n";
        }
    } else {
        echo "ℹ️ No update amount provided. Use ?x=1 or ?x=2 to update the first row.\n";
    }
} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
}
