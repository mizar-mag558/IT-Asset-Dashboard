<?php
// Railway auto-detects from env variables: MYSQL_URL, DATABASE_URL, or MYSQLHOST/MYSQLPORT/etc.
// For local development, set values below directly.
$localConfig = [];
$localConfigPath = __DIR__ . '/db.local.php';
if (is_file($localConfigPath)) {
    $loaded = require $localConfigPath;
    if (is_array($loaded)) {
        $localConfig = $loaded;
    }
}

$connectionUrl = $localConfig['connection_url']
    ?? (getenv('MYSQL_URL') ?: (getenv('DATABASE_URL') ?: false));
$usingExternalDatabase = $connectionUrl !== false && $connectionUrl !== null && $connectionUrl !== '';
define('USING_EXTERNAL_DATABASE', $usingExternalDatabase);

if ($usingExternalDatabase) {
    $url = parse_url($connectionUrl);
    define('DB_HOST', $url['host']);
    define('DB_PORT', $url['port'] ?? 3306);
    define('DB_NAME', ltrim($url['path'], '/'));
    define('DB_USER', $url['user']);
    define('DB_PASS', $url['pass']);
} elseif (!empty($localConfig)) {
    define('DB_HOST', $localConfig['host'] ?? 'localhost');
    define('DB_PORT', $localConfig['port'] ?? 3306);
    define('DB_NAME', $localConfig['database'] ?? 'it_asset_dashboard');
    define('DB_USER', $localConfig['username'] ?? 'root');
    define('DB_PASS', $localConfig['password'] ?? '');
} elseif (getenv('MYSQLHOST') !== false) {
    define('DB_HOST', getenv('MYSQLHOST'));
    define('DB_PORT', getenv('MYSQLPORT') ?: 3306);
    define('DB_NAME', getenv('MYSQLDATABASE') ?: 'it_asset_dashboard');
    define('DB_USER', getenv('MYSQLUSER') ?: 'root');
    define('DB_PASS', getenv('MYSQLPASSWORD') ?: '');
} else {
    // Local dev fallback
    define('DB_HOST', 'localhost');
    define('DB_PORT', 3306);
    define('DB_NAME', 'it_asset_dashboard');
    define('DB_USER', 'root');
    define('DB_PASS', '');
}

define('DB_CHARSET', 'utf8mb4');

function bootstrapSchema(PDO $pdo): void {
    $schemaPath = __DIR__ . '/../sql/schema.sql';
    if (!is_file($schemaPath)) {
        return;
    }

    $schemaSql = file_get_contents($schemaPath);
    if ($schemaSql === false) {
        return;
    }

    $statements = preg_split('/;\s*(?:\r?\n|$)/', $schemaSql);
    if (!is_array($statements)) {
        return;
    }

    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }

        try {
            $pdo->exec($statement);
        } catch (PDOException $exception) {
            // Keep bootstrap resilient on partially-initialized databases.
        }
    }
}

function ensureCoreSchema(PDO $pdo): void {
    static $bootstrapped = false;
    if ($bootstrapped) {
        return;
    }

    $requiredTables = ['users', 'inventory', 'hardware_requests', 'market_prices', 'purchase_orders'];
    $missing = false;

    foreach ($requiredTables as $table) {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM information_schema.tables
             WHERE table_schema = :schema_name AND table_name = :table_name'
        );
        $stmt->execute([
            'schema_name' => DB_NAME,
            'table_name' => $table,
        ]);
        if (!$stmt->fetchColumn()) {
            $missing = true;
            break;
        }
    }

    if ($missing) {
        bootstrapSchema($pdo);
    }

    $bootstrapped = true;
}

function ensureDefaultAdmin(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $email = 'admin@stockroom.com';
    $name = 'Admin User';
    $role = 'admin';
    $passwordHash = password_hash('password', PASSWORD_BCRYPT, ['cost' => 12]);

    $statement = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, role)
         VALUES (:name, :email, :password_hash, :role)
         ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            password_hash = VALUES(password_hash),
            role = VALUES(role)'
    );
    $statement->execute([
        'name' => $name,
        'email' => $email,
        'password_hash' => $passwordHash,
        'role' => $role,
    ]);

    $ensured = true;
}

function ensureHardwareRequestAiSchema(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $tableCheck = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = :schema_name AND table_name = :table_name'
    );
    $tableCheck->execute([
        'schema_name' => DB_NAME,
        'table_name' => 'hardware_requests',
    ]);

    if (!(bool) $tableCheck->fetchColumn()) {
        $ensured = true;
        return;
    }

    $columnDefinitions = [
        'request_description' => 'TEXT NULL AFTER `status`',
        'urgency_level' => "VARCHAR(30) NOT NULL DEFAULT 'standard' AFTER `request_description`",
        'ai_feasibility_status' => "VARCHAR(50) NOT NULL DEFAULT 'under_review' AFTER `urgency_level`",
        'ai_feasibility_reason' => 'TEXT NULL AFTER `ai_feasibility_status`',
        'fulfilled_at' => 'DATETIME NULL AFTER `ai_feasibility_reason`',
    ];

    foreach ($columnDefinitions as $column => $definition) {
        $columnCheck = $pdo->prepare(
            'SELECT COUNT(*)
             FROM information_schema.columns
             WHERE table_schema = :schema_name
               AND table_name = :table_name
               AND column_name = :column_name'
        );
        $columnCheck->execute([
            'schema_name' => DB_NAME,
            'table_name' => 'hardware_requests',
            'column_name' => $column,
        ]);

        if (!(bool) $columnCheck->fetchColumn()) {
            $pdo->exec("ALTER TABLE `hardware_requests` ADD COLUMN `{$column}` {$definition}");
        }
    }

    try {
        $pdo->exec(
            "ALTER TABLE `hardware_requests`
             MODIFY COLUMN `status` ENUM('pending','fulfilled','rejected','under_review','approved','denied') NOT NULL DEFAULT 'under_review'"
        );
    } catch (Throwable $exception) {
        // Ignore if the enum is already aligned or the host restricts no-op alters.
    }

    $pdo->exec(
        "UPDATE `hardware_requests`
         SET `fulfilled_at` = COALESCE(`fulfilled_at`, NOW())
         WHERE `status` = 'fulfilled'"
    );

    $pdo->exec(
        "UPDATE `hardware_requests`
         SET `status` = CASE
             WHEN `status` = 'pending' THEN 'under_review'
             WHEN `status` = 'rejected' THEN 'denied'
             WHEN `status` = 'fulfilled' THEN 'approved'
             ELSE `status`
         END
         WHERE `status` IN ('pending', 'rejected', 'fulfilled')"
    );

    try {
        $pdo->exec(
            "ALTER TABLE `hardware_requests`
             MODIFY COLUMN `status` ENUM('under_review','approved','denied') NOT NULL DEFAULT 'under_review'"
        );
    } catch (Throwable $exception) {
        // Ignore if the enum is already aligned or the host restricts no-op alters.
    }

    $pdo->exec(
        "UPDATE `hardware_requests`
         SET `ai_feasibility_status` = CASE
             WHEN `ai_feasibility_status` = 'feasible' THEN 'approved'
             ELSE 'under_review'
         END
         WHERE `ai_feasibility_status` NOT IN ('approved', 'under_review')"
    );

    $ensured = true;
}

function buildLowStockPurchaseOrderReason(array $product): string {
    $productName = (string) ($product['name'] ?? 'Unknown product');
    $quantityOnHand = (int) ($product['quantity_on_hand'] ?? 0);
    $reorderThreshold = (int) ($product['reorder_threshold'] ?? 0);
    $reorderQuantity = max(1, (int) ($product['reorder_quantity'] ?? 1));
    $unitCost = (float) ($product['unit_cost'] ?? 0);
    $estimatedTotal = $reorderQuantity * $unitCost;

    return sprintf(
        'Threshold trigger: %s is at %d units on hand, which is at or below the reorder threshold of %d. Draft PO recommends purchasing %d additional unit(s) at an estimated unit cost of $%0.2f for an estimated total of $%0.2f. Human approval is required before ordering. AI can later expand this note with demand, substitution, and feasibility analysis.',
        $productName,
        $quantityOnHand,
        $reorderThreshold,
        $reorderQuantity,
        $unitCost,
        $estimatedTotal
    );
}

function createDraftLowStockPurchaseOrder(PDO $pdo, int $productId, string $reviewedBy): bool {
    $productStmt = $pdo->prepare(
        "SELECT i.product_id,
                i.quantity_on_hand,
                i.reorder_threshold,
                i.reorder_quantity,
                hp.name,
                hp.unit_cost
         FROM inventory i
         INNER JOIN hardware_products hp ON hp.id = i.product_id
         WHERE i.product_id = ?
         LIMIT 1"
    );
    $productStmt->execute([$productId]);
    $product = $productStmt->fetch();

    if (!$product) {
        return false;
    }

    if ((int) $product['quantity_on_hand'] > (int) $product['reorder_threshold']) {
        return false;
    }

    $existing = $pdo->prepare(
        "SELECT po.id
         FROM purchase_orders po
         INNER JOIN purchase_order_items poi ON poi.purchase_order_id = po.id
         WHERE poi.product_id = ? AND po.status IN ('draft', 'pending_approval')
         LIMIT 1"
    );
    $existing->execute([$productId]);
    if ($existing->fetchColumn()) {
        return false;
    }

    $unitCost = (float) ($product['unit_cost'] ?? 0);
    $orderQuantity = max(1, (int) $product['reorder_quantity']);
    $totalCost = $orderQuantity * $unitCost;
    $reason = buildLowStockPurchaseOrderReason($product);

    $pdo->prepare(
        'INSERT INTO purchase_orders (status, triggered_by, ai_reasoning, total_cost, reviewed_by) VALUES (?, ?, ?, ?, ?)'
    )->execute(['draft', 'low_stock', $reason, $totalCost, $reviewedBy]);

    $purchaseOrderId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO purchase_order_items (purchase_order_id, product_id, quantity, unit_cost) VALUES (?, ?, ?, ?)'
    )->execute([$purchaseOrderId, $productId, $orderQuantity, $unitCost]);

    return true;
}

function syncDraftLowStockPurchaseOrders(PDO $pdo, string $reviewedBy, ?int $productId = null): int {
    if ($productId !== null) {
        return createDraftLowStockPurchaseOrder($pdo, $productId, $reviewedBy) ? 1 : 0;
    }

    $productIds = $pdo->query(
        'SELECT product_id FROM inventory WHERE quantity_on_hand <= reorder_threshold'
    )->fetchAll(PDO::FETCH_COLUMN);

    $created = 0;
    foreach ($productIds as $id) {
        if (createDraftLowStockPurchaseOrder($pdo, (int) $id, $reviewedBy)) {
            $created++;
        }
    }

    return $created;
}

function getPDO(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $exception) {
            if (USING_EXTERNAL_DATABASE || (int) $exception->getCode() !== 1049) {
                throw $exception;
            }

            $bootstrapDsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";charset=" . DB_CHARSET;
            $bootstrapPdo = new PDO($bootstrapDsn, DB_USER, DB_PASS, $options);
            $bootstrapPdo->exec(
                "CREATE DATABASE IF NOT EXISTS `" . str_replace('`', '``', DB_NAME) . "` CHARACTER SET " . DB_CHARSET . " COLLATE utf8mb4_unicode_ci"
            );

            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        }

        // Some hosted MySQL proxies expose multiple schemas and can land on a
        // server default; force the configured schema after connecting.
        $pdo->exec("USE `" . str_replace('`', '``', DB_NAME) . "`");

        ensureHardwareRequestAiSchema($pdo);

        if (!USING_EXTERNAL_DATABASE) {
            ensureCoreSchema($pdo);
            ensureDefaultAdmin($pdo);
        }
    }
    return $pdo;
}
