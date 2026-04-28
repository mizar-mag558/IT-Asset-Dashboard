<?php
/**
 * SmartStockroom Light - AI Analyzer API
 * RESTful endpoints for hardware evaluation, demand forecasting, and PO drafting
 */

require_once __DIR__ . '/../config/db.php';

// No user authentication needed - assume default admin

$request_method = $_SERVER['REQUEST_METHOD'];
$request_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$action = basename($request_path);

// Get action from query parameter or route
$action = $_GET['action'] ?? basename($request_path);

// Route to appropriate action
switch ($action) {
    case 'evaluate':
        handle_evaluation($request_method);
        break;
    case 'forecast':
        handle_forecast($request_method);
        break;
    case 'draft_po':
        handle_draft_po($request_method);
        break;
    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action. Use: evaluate, forecast, or draft_po']);
}

function handle_evaluation($method) {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        return;
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || empty($input['product_id'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing product_id']);
        return;
    }
    
    try {
        $pdo = getPDO();
        
        // Get the new product to evaluate
        $product_stmt = $pdo->prepare('SELECT * FROM market_prices WHERE id = ?');
        $product_stmt->execute([$input['product_id']]);
        $new_product = $product_stmt->fetch();
        
        if (!$new_product) {
            http_response_code(404);
            echo json_encode(['error' => 'Product not found']);
            return;
        }
        
        // Get current inventory context (same category). Support both the
        // normalized schema and the older direct inventory schema.
        if (uses_product_inventory_schema($pdo)) {
            $inventory_sql = '
                SELECT i.id, i.product_id, hp.model, hp.category, i.quantity_on_hand AS available_qty,
                       hp.unit_cost AS purchase_price, hp.name, hp.brand, NULL AS specs
                FROM inventory i
                JOIN hardware_products hp ON i.product_id = hp.id
                WHERE hp.category = ?
                ORDER BY i.quantity_on_hand DESC
                LIMIT 10
            ';
        } else {
            $inventory_sql = '
                SELECT i.id, NULL AS product_id, i.model, i.category, i.available_qty,
                       i.purchase_price, i.model AS name, NULL AS brand, i.notes AS specs
                FROM inventory i
                WHERE i.category = ?
                ORDER BY i.available_qty DESC
                LIMIT 10
            ';
        }
        $inventory_stmt = $pdo->prepare($inventory_sql);
        $inventory_stmt->execute([$new_product['category']]);
        $inventory = $inventory_stmt->fetchAll();
        
        // Prepare data for Python analyzer
        $new_product_data = [
            'id' => $new_product['id'],
            'model' => $new_product['model'],
            'price' => (float)$new_product['price'],
            'specs' => $new_product['specs'],
            'source' => $new_product['source'] ?? 'Market',
        ];
        
        $inventory_context = array_map(function($item) {
            return [
                'id' => $item['id'],
                'model' => $item['model'],
                'available_qty' => (int)$item['available_qty'],
                'purchase_price' => (float)$item['purchase_price'],
                'specs' => $item['specs'] ?? '',
            ];
        }, $inventory);
        
        // Call Python analyzer
        $analysis_run = run_analyzer('evaluate', [
            json_encode($new_product_data),
            json_encode($inventory_context),
        ]);
        
        if (!$analysis_run['success']) {
            http_response_code(500);
            echo json_encode(['error' => $analysis_run['error']]);
            return;
        }
        
        $result = $analysis_run['result'];
        
        // Store evaluation in database
        $eval_stmt = $pdo->prepare('
            INSERT INTO ai_evaluations
            (new_product_id, new_product_model, new_product_price, new_product_specs,
             best_match_id, best_match_model, similarity_score,
             recommendation, reasoning, reasoning_tokens)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        
        $analysis = $result['analysis'];
        $best_match_id = null;
        foreach ($inventory as $item) {
            if (isset($analysis['best_match']) && $analysis['best_match'] === $item['model']) {
                $best_match_id = $item['id'];
                break;
            }
        }
        
        $eval_stmt->execute([
            $new_product['id'],
            $new_product['model'],
            $new_product['price'],
            $new_product['specs'],
            $best_match_id,
            $analysis['best_match'] ?? null,
            $analysis['similarity_score'] ?? null,
            $analysis['recommendation'] ?? 'manual_review',
            json_encode($result),  // Store full result with reasoning
            $result['reasoning_tokens'] ?? 0,
        ]);
        
        $evaluation_id = $pdo->lastInsertId();
        
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'evaluation_id' => $evaluation_id,
            'analysis' => $analysis,
            'reasoning_tokens' => $result['reasoning_tokens'],
            'recommendation' => $analysis['recommendation'] ?? 'review',
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
}

function handle_forecast($method) {
    if ($method !== 'GET' && $method !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        return;
    }
    
    $category = $_GET['category'] ?? $_POST['category'] ?? 'Laptop';
    
    try {
        $pdo = getPDO();
        
        // Get historical demand data (last 12 months by month). Support both
        // the normalized request schema and the older laptop_model schema.
        if (uses_product_request_schema($pdo)) {
            $history_sql = '
                SELECT DATE_FORMAT(hr.request_date, "%Y-%m-01") AS month,
                       SUM(hr.quantity_requested) AS count
                FROM hardware_requests hr
                JOIN hardware_products hp ON hr.product_id = hp.id
                WHERE hp.category = ?
                GROUP BY DATE_FORMAT(hr.request_date, "%Y-%m-01")
                ORDER BY month DESC
                LIMIT 12
            ';
        } else {
            $history_sql = '
                SELECT DATE_FORMAT(hr.requested_at, "%Y-%m-01") AS month,
                       SUM(hr.quantity) AS count
                FROM hardware_requests hr
                JOIN inventory i ON i.model = hr.laptop_model
                WHERE i.category = ?
                GROUP BY DATE_FORMAT(hr.requested_at, "%Y-%m-01")
                ORDER BY month DESC
                LIMIT 12
            ';
        }
        
        $history_stmt = $pdo->prepare($history_sql);
        $history_stmt->execute([$category]);
        $raw_history = $history_stmt->fetchAll();
        
        $historical_data = array_reverse($raw_history);  // Chronological order
        if (empty($historical_data)) {
            $historical_data = [['month' => date('Y-m-d'), 'count' => 0]];
        }
        
        // Call Python analyzer
        $analysis_run = run_analyzer('forecast', [
            json_encode($historical_data),
            $category,
        ]);
        
        if (!$analysis_run['success']) {
            http_response_code(500);
            echo json_encode(['error' => $analysis_run['error']]);
            return;
        }
        
        $result = $analysis_run['result'];
        
        // Store forecast. Older installs named the narrative column "reasoning".
        $forecast_text_column = table_has_column($pdo, 'ai_forecasts', 'narrative') ? 'narrative' : 'reasoning';
        $forecast_stmt = $pdo->prepare("
            INSERT INTO ai_forecasts
            (category, forecast_period, current_monthly_demand, forecasted_demand,
             trend, confidence, {$forecast_text_column}, reasoning_tokens)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $forecast_stmt->execute([
            $category,
            'next_month',
            $result['current_avg'] ?? 0,
            $result['forecasted_demand'] ?? 0,
            $result['trend'] ?? 'unknown',
            $result['confidence'] ?? 0,
            $result['narrative'] ?? '',
            $result['reasoning_tokens'] ?? 0,
        ]);

        $forecast_id = $pdo->lastInsertId();
        
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'forecast_id' => $forecast_id,
            'category' => $category,
            'trend' => $result['trend'],
            'current_avg_demand' => $result['current_avg'],
            'forecasted_demand' => $result['forecasted_demand'],
            'confidence' => $result['confidence'],
            'narrative' => $result['narrative'],
            'reasoning_tokens' => $result['reasoning_tokens'],
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
}

function handle_draft_po($method) {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        return;
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || empty($input['evaluation_id']) || empty($input['forecast_id'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing evaluation_id or forecast_id']);
        return;
    }
    
    try {
        $pdo = getPDO();
        
        // Get evaluation
        $eval_stmt = $pdo->prepare('SELECT * FROM ai_evaluations WHERE id = ?');
        $eval_stmt->execute([$input['evaluation_id']]);
        $evaluation = $eval_stmt->fetch();

        if (!$evaluation) {
            http_response_code(404);
            echo json_encode(['error' => 'Evaluation not found']);
            return;
        }
        
        // Get forecast
        $forecast_stmt = $pdo->prepare('SELECT * FROM ai_forecasts WHERE id = ?');
        $forecast_stmt->execute([$input['forecast_id']]);
        $forecast = $forecast_stmt->fetch();

        if (!$forecast) {
            http_response_code(404);
            echo json_encode(['error' => 'Forecast not found']);
            return;
        }

        $evaluation_category = get_evaluation_category($pdo, $evaluation);
        if ($evaluation_category !== null && !empty($forecast['category']) && $evaluation_category !== $forecast['category']) {
            http_response_code(200);
            echo json_encode([
                'success' => true,
                'po_drafted' => false,
                'reason' => 'No PO drafted because the evaluation category (' . $evaluation_category . ') does not match the forecast category (' . $forecast['category'] . ').',
            ]);
            return;
        }
        
        // Get inventory status for recommended model.
        $inventory_model = $evaluation['best_match_model'] ?: $evaluation['new_product_model'];
        if (uses_product_inventory_schema($pdo)) {
            $inv_stmt = $pdo->prepare('
                SELECT i.*, hp.model, hp.unit_cost, i.quantity_on_hand AS available_qty
                FROM inventory i
                JOIN hardware_products hp ON hp.id = i.product_id
                WHERE hp.model = ?
                LIMIT 1
            ');
        } else {
            $inv_stmt = $pdo->prepare('SELECT * FROM inventory WHERE model = ? LIMIT 1');
        }
        $inv_stmt->execute([$inventory_model]);
        $inventory_status = $inv_stmt->fetch() ?: [
            'model' => $inventory_model,
            'available_qty' => 0,
        ];
        
        // Prepare data for Python analyzer
        $evaluation_data = json_decode($evaluation['reasoning'], true) ?: [
            'analysis' => [
                'recommendation' => 'review',
                'similarity_score' => $evaluation['similarity_score'],
                'cost_comparison' => ['delta' => 0],
            ],
        ];
        
        $forecast_data = [
            'forecasted_demand' => $forecast['forecasted_demand'],
            'trend' => $forecast['trend'],
            'confidence' => $forecast['confidence'],
        ];
        
        // Call Python analyzer
        $analysis_run = run_analyzer('draft_po', [
            json_encode($evaluation_data),
            json_encode($forecast_data),
            json_encode($inventory_status),
        ]);
        
        if (!$analysis_run['success']) {
            http_response_code(500);
            echo json_encode(['error' => $analysis_run['error']]);
            return;
        }
        
        $result = $analysis_run['result'];
        
        // If PO should be drafted, create it
        if ($result['should_draft'] && !empty($result['draft_po'])) {
            $po_data = $result['draft_po'];
            $unit_price = $evaluation['new_product_price'] ?? 0;
            $po_model = $evaluation['new_product_model'] ?: ($po_data['model'] ?? 'Unknown');
            $po_data['model'] = $po_model;
            $total_price = $po_data['quantity'] * $unit_price;

            if (table_has_column($pdo, 'purchase_orders', 'model')) {
                $po_stmt = $pdo->prepare('
                    INSERT INTO purchase_orders
                    (model, quantity, unit_price, total_price, reason, trigger_type, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ');
                $po_stmt->execute([
                    $po_model,
                    $po_data['quantity'],
                    $unit_price,
                    $total_price,
                    $po_data['rationale'] ?? $result['reasoning'],
                    'auto',
                    'draft',
                ]);
                $po_id = $pdo->lastInsertId();
            } else {
                $po_stmt = $pdo->prepare('
                    INSERT INTO purchase_orders (status, triggered_by, ai_reasoning, total_cost, reviewed_by)
                    VALUES (?, ?, ?, ?, ?)
                ');
                $po_stmt->execute([
                    'draft',
                    'demand_forecast',
                    $po_data['rationale'] ?? $result['reasoning'],
                    $total_price,
                    'AI Analyzer',
                ]);
                $po_id = $pdo->lastInsertId();
                if (uses_product_inventory_schema($pdo) && table_exists($pdo, 'purchase_order_items')) {
                    $product_id = ensure_catalog_product_for_evaluation($pdo, $evaluation);
                    if ($product_id) {
                        $item_stmt = $pdo->prepare('
                            INSERT INTO purchase_order_items
                            (purchase_order_id, product_id, quantity, unit_cost)
                            VALUES (?, ?, ?, ?)
                        ');
                        $item_stmt->execute([$po_id, $product_id, $po_data['quantity'], $unit_price]);
                    }
                }
            }
            
            http_response_code(200);
            echo json_encode([
                'success' => true,
                'po_drafted' => true,
                'po_id' => $po_id,
                'po_data' => $po_data,
                'reasoning' => $result['reasoning'],
                'reasoning_tokens' => $result['reasoning_tokens'],
            ]);
        } else {
            http_response_code(200);
            echo json_encode([
                'success' => true,
                'po_drafted' => false,
                'reason' => $result['reason'],
            ]);
        }
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
}

function run_analyzer($command, $args) {
    /**
     * Execute Python analyzer script and return results.
     * Returns: ['success' => bool, 'result' => array, 'error' => string]
     */
    $script_path = __DIR__ . '/../ai/analyzer.py';

    if (!file_exists($script_path)) {
        return [
            'success' => false,
            'error' => 'Analyzer script not found',
        ];
    }

    $openrouter_key = getenv('OPENROUTER_API_KEY');
    if (empty($openrouter_key)) {
        return maybe_run_mock_analyzer($command, $args, 'AI is not configured. Set OPENROUTER_API_KEY for Apache/XAMPP, then restart Apache.');
    }

    $python = find_python_binary();
    if ($python === null) {
        return maybe_run_mock_analyzer($command, $args, 'Python was not found. Install Python or set PYTHON_BINARY to python.exe.');
    }

    // Build command with encoded arguments so Windows shell quoting cannot
    // strip JSON quotes before Python receives them.
    $cmd_parts = [$python, $script_path, $command];
    foreach ($args as $arg) {
        $cmd_parts[] = encode_analyzer_arg($arg);
    }
    $cmd = implode(' ', array_map('escapeshellarg', $cmd_parts));

    $env = build_analyzer_env($openrouter_key);

    // Execute (suppress output from shell, capture via return)
    $proc_spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($cmd, $proc_spec, $pipes, null, $env);

    if (!is_resource($process)) {
        return maybe_run_mock_analyzer($command, $args, 'Unable to start the Python analyzer process.');
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    $return_code = proc_close($process);

    if ($return_code !== 0) {
        $message = trim($error) ?: trim($output);
        $json_error = json_decode(trim($output), true);
        if (json_last_error() === JSON_ERROR_NONE && isset($json_error['error'])) {
            $message = $json_error['error'];
        }
        return maybe_run_mock_analyzer(
            $command,
            $args,
            'Python analyzer failed' . ($message !== '' ? ': ' . $message : '.')
        );
    }

    $result = json_decode($output, true);
    if (json_last_error() !== JSON_ERROR_NONE || !$result) {
        return maybe_run_mock_analyzer($command, $args, 'Python analyzer returned invalid JSON.');
    }

    return [
        'success' => true,
        'result' => $result,
    ];
}

function maybe_run_mock_analyzer($command, $args, $error) {
    if (env_flag_enabled('ANALYZER_ALLOW_MOCK')) {
        $mock = run_mock_analyzer($command, $args);
        if ($mock['success']) {
            $mock['mock'] = true;
            $mock['warning'] = $error;
        }
        return $mock;
    }

    return [
        'success' => false,
        'error' => $error . ' Mock analyzer is disabled by default; set ANALYZER_ALLOW_MOCK=1 only for demos.',
    ];
}

function env_flag_enabled($name) {
    $value = strtolower((string)getenv($name));
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function encode_analyzer_arg($value) {
    return rtrim(strtr(base64_encode((string)$value), '+/', '-_'), '=');
}

function build_analyzer_env($openrouter_key) {
    $env = getenv();
    if (!is_array($env)) {
        $env = $_ENV;
    }

    foreach (['SystemRoot', 'WINDIR', 'PATH', 'TEMP', 'TMP', 'USERPROFILE', 'LOCALAPPDATA', 'APPDATA'] as $name) {
        $value = getenv($name);
        if ($value !== false && $value !== '') {
            $env[$name] = $value;
        }
    }

    $env['OPENROUTER_API_KEY'] = $openrouter_key;
    $env['PYTHONIOENCODING'] = 'utf-8';
    $env['PYTHONUNBUFFERED'] = '1';

    unset($env['PYTHONHOME'], $env['PYTHONPATH']);

    return $env;
}

function run_mock_analyzer($command, $args) {
    /**
     * Mock analyzer for testing UI when Python is not available.
     * Returns realistic fake data to demonstrate the interface.
     */

    switch ($command) {
        case 'evaluate':
            $new_product = json_decode($args[0] ?? '{}', true);
            $inventory = json_decode($args[1] ?? '[]', true);

            $recommendations = ['upgrade', 'maintain', 'avoid', 'review'];
            $rec = $recommendations[array_rand($recommendations)];

            return [
                'success' => true,
                'result' => [
                    'analysis' => [
                        'best_match' => !empty($inventory) ? $inventory[0]['model'] : 'No similar products',
                        'similarity_score' => rand(65, 95),
                        'recommendation' => $rec,
                        'reasoning' => "Mock analysis: This product appears to be a " . ($rec === 'upgrade' ? 'good upgrade' : ($rec === 'maintain' ? 'reasonable alternative' : 'questionable choice')) . " based on current inventory. Consider the total cost of ownership and compatibility requirements.",
                        'cost_comparison' => [
                            'delta' => rand(-500, 300),
                        ],
                    ],
                    'reasoning_tokens' => rand(150, 300),
                    'total_tokens' => rand(200, 400),
                ],
            ];

        case 'forecast':
            $historical_data = json_decode($args[0] ?? '[]', true);
            $category = $args[1] ?? 'Laptop';

            $trends = ['increasing', 'decreasing', 'stable'];
            $trend = $trends[array_rand($trends)];

            $current_avg = count($historical_data) > 0 ? array_sum(array_column($historical_data, 'count')) / count($historical_data) : rand(5, 20);
            $forecast = $current_avg * (1 + (rand(-20, 30) / 100)); // +/- 20-30% variation

            return [
                'success' => true,
                'result' => [
                    'trend' => $trend,
                    'current_avg' => round($current_avg, 1),
                    'forecasted_demand' => round($forecast, 1),
                    'confidence' => rand(70, 95) / 100,
                    'narrative' => "Mock forecast: Demand for $category category shows a $trend trend. Current monthly average is " . round($current_avg, 1) . " units. Expected next month demand: " . round($forecast, 1) . " units. This suggests " . ($forecast > $current_avg ? 'increasing procurement needs' : 'stable inventory levels') . ".",
                    'reasoning_tokens' => rand(120, 250),
                    'total_tokens' => rand(180, 350),
                ],
            ];

        case 'draft_po':
            return [
                'success' => true,
                'result' => [
                    'should_draft' => rand(0, 1),
                    'reason' => rand(0, 1) ?
                        'Mock: Stock levels are adequate, no PO needed at this time.' :
                        'Mock: Low stock detected, PO recommended for replenishment.',
                    'reasoning' => 'Mock PO analysis completed. This is a demonstration of the automated PO drafting feature.',
                    'draft_po' => rand(0, 1) ? [
                        'model' => 'Mock Product Model',
                        'quantity' => rand(5, 25),
                        'rationale' => 'Mock: Automated PO based on demand forecasting and inventory analysis.',
                    ] : null,
                    'reasoning_tokens' => rand(80, 150),
                ],
            ];

        default:
            return [
                'success' => false,
                'error' => 'Unknown command: ' . $command,
            ];
    }
}

function find_python_binary() {
    $envPath = getenv('PYTHON_BINARY') ?: getenv('PYTHON_PATH');
    if (!empty($envPath) && validate_python_binary($envPath)) {
        return $envPath;
    }

    $candidates = ['python', 'python3'];

    foreach ($candidates as $candidate) {
        $path = find_executable_path($candidate);
        if ($path !== null && validate_python_binary($path)) {
            return $path;
        }
    }

    if (stripos(PHP_OS, 'WIN') === 0) {
        $paths = find_common_windows_python_paths();
        foreach ($paths as $path) {
            if (validate_python_binary($path)) {
                return $path;
            }
        }
    }

    return null;
}

function uses_product_inventory_schema($pdo) {
    return table_exists($pdo, 'hardware_products')
        && table_has_column($pdo, 'inventory', 'product_id')
        && table_has_column($pdo, 'inventory', 'quantity_on_hand');
}

function uses_product_request_schema($pdo) {
    return table_exists($pdo, 'hardware_products')
        && table_has_column($pdo, 'hardware_requests', 'product_id')
        && table_has_column($pdo, 'hardware_requests', 'request_date')
        && table_has_column($pdo, 'hardware_requests', 'quantity_requested');
}

function ensure_catalog_product_for_evaluation($pdo, $evaluation) {
    if (!table_exists($pdo, 'hardware_products') || empty($evaluation['new_product_model'])) {
        return null;
    }

    $existing = $pdo->prepare('SELECT id FROM hardware_products WHERE model = ? LIMIT 1');
    $existing->execute([$evaluation['new_product_model']]);
    $product_id = $existing->fetchColumn();
    if ($product_id) {
        return (int)$product_id;
    }

    $category = 'Laptop';
    if (!empty($evaluation['new_product_id']) && table_exists($pdo, 'market_prices')) {
        $market_stmt = $pdo->prepare('SELECT category FROM market_prices WHERE id = ? LIMIT 1');
        $market_stmt->execute([$evaluation['new_product_id']]);
        $market_category = $market_stmt->fetchColumn();
        if ($market_category) {
            $category = $market_category;
        }
    }

    $insert = $pdo->prepare('
        INSERT INTO hardware_products (name, category, brand, model, unit_cost, is_current_stock, status)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');
    $insert->execute([
        $evaluation['new_product_model'],
        $category,
        '',
        $evaluation['new_product_model'],
        (float)($evaluation['new_product_price'] ?? 0),
        0,
        'eval',
    ]);

    return (int)$pdo->lastInsertId();
}

function get_evaluation_category($pdo, $evaluation) {
    if (!empty($evaluation['new_product_id']) && table_exists($pdo, 'market_prices')) {
        $stmt = $pdo->prepare('SELECT category FROM market_prices WHERE id = ? LIMIT 1');
        $stmt->execute([$evaluation['new_product_id']]);
        $category = $stmt->fetchColumn();
        if ($category) {
            return $category;
        }
    }

    if (!empty($evaluation['best_match_model']) && table_exists($pdo, 'hardware_products')) {
        $stmt = $pdo->prepare('SELECT category FROM hardware_products WHERE model = ? LIMIT 1');
        $stmt->execute([$evaluation['best_match_model']]);
        $category = $stmt->fetchColumn();
        if ($category) {
            return $category;
        }
    }

    return null;
}

function table_exists($pdo, $table) {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

function table_has_column($pdo, $table, $column) {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}

function validate_python_binary($path) {
    $cmd = escapeshellarg($path) . ' --version';
    $proc = proc_open(
        $cmd,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );

    if (!is_resource($proc)) {
        return false;
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $return_code = proc_close($proc);
    if ($return_code !== 0) {
        return false;
    }

    $output = trim($stdout . "\n" . $stderr);
    return stripos($output, 'python') !== false;
}

function find_common_windows_python_paths() {
    $paths = [];
    $localAppData = getenv('LOCALAPPDATA');
    $programFiles = getenv('ProgramFiles');
    $programFilesX86 = getenv('ProgramFiles(x86)');

    if ($localAppData) {
        $paths[] = $localAppData . '\\Programs\\Thonny\\python.exe';
        $paths[] = $localAppData . '\\Programs\\Python\\Python39\\python.exe';
        $paths[] = $localAppData . '\\Programs\\Python\\Python310\\python.exe';
        $paths[] = $localAppData . '\\Programs\\Python\\Python311\\python.exe';
        $paths[] = $localAppData . '\\Programs\\Python\\Python312\\python.exe';
    }

    if ($programFiles) {
        $paths[] = $programFiles . '\\Python39\\python.exe';
        $paths[] = $programFiles . '\\Python310\\python.exe';
        $paths[] = $programFiles . '\\Python311\\python.exe';
        $paths[] = $programFiles . '\\Python312\\python.exe';
    }

    if ($programFilesX86) {
        $paths[] = $programFilesX86 . '\\Python39\\python.exe';
        $paths[] = $programFilesX86 . '\\Python310\\python.exe';
        $paths[] = $programFilesX86 . '\\Python311\\python.exe';
        $paths[] = $programFilesX86 . '\\Python312\\python.exe';
    }

    $valid = [];
    foreach ($paths as $path) {
        if (is_file($path)) {
            $valid[] = $path;
        }
    }

    return $valid;
}

function find_executable_path($candidate) {
    if (stripos(PHP_OS, 'WIN') === 0) {
        $cmd = 'where.exe ' . escapeshellarg($candidate);
    } else {
        $cmd = 'which ' . escapeshellarg($candidate);
    }

    $proc = proc_open(
        $cmd,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );

    if (!is_resource($proc)) {
        return null;
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $return_code = proc_close($proc);
    if ($return_code !== 0) {
        return null;
    }

    $output = trim($output);
    if ($output === '') {
        return null;
    }

    return strtok($output, "\r\n");
}


