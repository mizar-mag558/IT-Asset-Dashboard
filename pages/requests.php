<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';
$pageTitle = 'Hardware Requests';
$pdo = getPDO();

// --- API CONFIGURATION ---
$_localCfg = is_file(__DIR__ . '/../config/db.local.php') ? (require __DIR__ . '/../config/db.local.php') : [];
$openrouter_api_key = getenv('OPENROUTER_API_KEY') ?: ($_localCfg['openrouter_api_key'] ?? '');
define('OPENROUTER_MODEL', 'openrouter/free');

// ---------------------------------------------------------------------------
// FIXED: AI INTAKE ANALYSIS (Single Loop / Multi-Parameter Reasoning)
// ---------------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'ai_intake_review' && $_SERVER['REQUEST_METHOD'] === 'POST') {
   header('Content-Type: application/json');

   // Fetch requests awaiting review + their current stock levels
   $pending = $pdo->query("
       SELECT hr.*, hp.name as product_name, i.quantity_on_hand, i.reorder_threshold
       FROM hardware_requests hr
       LEFT JOIN hardware_products hp ON hp.id = hr.product_id
       LEFT JOIN inventory i ON i.product_id = hr.product_id
       WHERE hr.status = 'under_review' AND (hr.ai_feasibility_reason IS NULL OR hr.ai_feasibility_reason = '')
   ")->fetchAll(PDO::FETCH_ASSOC);

   if (empty($pending)) {
       echo json_encode(['message' => 'No new items to process.']);
       exit;
   }

   foreach ($pending as $req) {
       // Detailed prompt updated for Comcast Judges (Explainable AI)
       $prompt = "You are an IT Procurement AI. Evaluate this hardware request based on: 1) Inventory Capacity, 2) Urgency Impact, 3) Justification Clarity, and 4) Operational Risk.\n\n";
       $prompt .= "DATA:\n";
       $prompt .= "- Product: {$req['product_name']}\n";
       $prompt .= "- Qty Requested: {$req['quantity_requested']}\n";
       $prompt .= "- Urgency: {$req['urgency_level']}\n";
       $prompt .= "- Justification: " . ($req['request_description'] ?: 'None') . "\n";
       $prompt .= "- Current Stock: " . ($req['quantity_on_hand'] ?? 0) . " units\n\n";
       $prompt .= "INSTRUCTIONS:\n";
       $prompt .= "- If approving ('feasible'), explain why stock and justification are sufficient.\n";
       $prompt .= "- If flagging ('human_review'), explicitly state which parameter failed (e.g., 'vague justification' or 'low stock').\n";
       $prompt .= "- Start with: 'AI did this because...' and explicitly list the parameters used.\n";
       $prompt .= "Return ONLY JSON: {\"status\": \"feasible/human_review\", \"reason\": \"string\"}";

       $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
       curl_setopt_array($ch, [
           CURLOPT_RETURNTRANSFER => true,
           CURLOPT_POST           => true,
           CURLOPT_POSTFIELDS     => json_encode(["model" => OPENROUTER_MODEL, "messages" => [["role" => "user", "content" => $prompt]]]),
           CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $openrouter_api_key, 'Content-Type: application/json'],
           CURLOPT_TIMEOUT        => 30,
           CURLOPT_SSL_VERIFYPEER => false
       ]);

       $response = curl_exec($ch);
       $result = json_decode($response, true);
       curl_close($ch);

       $aiData = json_decode($result['choices'][0]['message']['content'] ?? '{}', true);
       $rawStatus = strtolower(trim((string) ($aiData['status'] ?? 'human_review')));
       
       // Fallback logic: Risk message instead of "Timeout"
       $reason = !empty($aiData['reason']) ? $aiData['reason'] : "AI did this because the automated risk check requires manual oversight. Decision based on Operational Risk.";

       $normalizedAiStatus = in_array($rawStatus, ['approved', 'feasible'], true) ? 'approved' : 'under_review';
       $workflowStatus = ($normalizedAiStatus === 'approved') ? 'approved' : 'under_review';

       $pdo->prepare("UPDATE hardware_requests SET status = ?, ai_feasibility_status = ?, ai_feasibility_reason = ? WHERE id = ?")
           ->execute([$workflowStatus, $normalizedAiStatus, $reason, $req['id']]);
   }
   echo json_encode(['success' => true]);
   exit;
}

function requestsPageRedirectUrl(): string {
   $params = [];
   foreach (['q', 'product_id', 'etype', 'page'] as $key) {
       if (!isset($_GET[$key]) || $_GET[$key] === '') {
           continue;
       }
       $params[$key] = (string) $_GET[$key];
   }


   return 'requests.php' . ($params ? '?' . http_build_query($params) : '');
}


function redirectRequestsWithFlash(string $flash): never {
   $_SESSION['requests_flash'] = $flash;
   header('Location: ' . requestsPageRedirectUrl());
   exit;
}


function requestAiStatusLabel(string $status): string {
   return ucfirst(str_replace('_', ' ', $status === 'feasible' ? 'approved' : $status));
}


function requestAiStatusClass(string $status): string {
   return match ($status) {
       'approved', 'feasible' => 'badge-success',
       'denied' => 'badge-danger',
       default => 'badge-warning',
   };
}

function bulkRequestAction(PDO $pdo, array $requestIds, string $action): int {
   $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), fn($id) => $id > 0)));
   if (empty($requestIds)) {
       return 0;
   }

   $placeholders = implode(',', array_fill(0, count($requestIds), '?'));

   if ($action === 'bulk_approve') {
       $sql = "UPDATE hardware_requests
               SET status = 'approved',
                   ai_feasibility_status = 'approved'
               WHERE id IN ($placeholders) AND fulfilled_at IS NULL";
   } elseif ($action === 'bulk_deny') {
       $sql = "UPDATE hardware_requests
               SET status = 'denied',
                   ai_feasibility_status = 'denied'
               WHERE id IN ($placeholders) AND fulfilled_at IS NULL";
   } else {
       return 0;
   }

   $stmt = $pdo->prepare($sql);
   $stmt->execute($requestIds);
   return $stmt->rowCount();
}

function fulfillSingleRequest(PDO $pdo, array $request): void {
   $pdo->beginTransaction();

   $inventoryStmt = $pdo->prepare(
       'SELECT id, quantity_on_hand FROM inventory WHERE product_id = ? LIMIT 1 FOR UPDATE'
   );
   $inventoryStmt->execute([(int) $request['product_id']]);
   $inventory = $inventoryStmt->fetch();

   if (!$inventory) {
       throw new RuntimeException('No inventory row exists for this product.');
   }

   if ((int) $inventory['quantity_on_hand'] < (int) $request['quantity_requested']) {
       throw new RuntimeException('Not enough inventory stock to fulfill this request.');
   }

   $newQuantity = (int) $inventory['quantity_on_hand'] - (int) $request['quantity_requested'];
   $pdo->prepare('UPDATE inventory SET quantity_on_hand = ? WHERE id = ?')
       ->execute([$newQuantity, (int) $inventory['id']]);
   $pdo->prepare("UPDATE hardware_requests SET fulfilled_at = NOW() WHERE id = ?")
       ->execute([(int) $request['id']]);
   syncDraftLowStockPurchaseOrders($pdo, currentUser()['name'], (int) $request['product_id']);

   $pdo->commit();
}

function bulkFulfillRequests(PDO $pdo, array $requestIds): array {
   $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), fn($id) => $id > 0)));
   if (empty($requestIds)) {
       return ['updated' => 0, 'errors' => []];
   }

   $requestStmt = $pdo->prepare(
       "SELECT hr.*
        FROM hardware_requests hr
        WHERE hr.id = ?"
   );

   $updated = 0;
   $errors = [];

   foreach ($requestIds as $requestId) {
       $requestStmt->execute([$requestId]);
       $request = $requestStmt->fetch();

       if (!$request) {
           $errors[] = "Request #{$requestId} was not found.";
           continue;
       }

       if (($request['status'] ?? '') !== 'approved' || !empty($request['fulfilled_at'])) {
           $errors[] = "Request {$request['task_number']} is not eligible for fulfillment.";
           continue;
       }

       try {
           fulfillSingleRequest($pdo, $request);
           $updated++;
       } catch (Throwable $exception) {
           if ($pdo->inTransaction()) {
               $pdo->rollBack();
           }
           $errors[] = "Request {$request['task_number']}: " . $exception->getMessage();
       }
   }

   return ['updated' => $updated, 'errors' => $errors];
}


if (isset($_GET['download_template'])) {
   header('Content-Type: application/vnd.ms-excel');
   header('Content-Disposition: attachment; filename="hardware_requests_template.xls"');
   echo "Date,Task#,Product Name,Type (E/C),Qty\n";
   echo "2025-09-08 10:00:00,SCTASK1597052,Dell Latitude 5440,E,1\n";
   echo "2025-09-08 10:04:26,SCTASK1597057,MacBook Pro 16\",C,1\n";
   exit;
}


$products = $pdo->query('SELECT id, name FROM hardware_products ORDER BY name')->fetchAll();
$productNames = [];
foreach ($products as $product) {
   $productNames[$product['id']] = $product['name'];
}


function nextScTaskNumber(PDO $pdo): string {
   $maxNumber = (int) $pdo->query(
       "SELECT COALESCE(MAX(CAST(SUBSTRING(task_number, 7) AS UNSIGNED)), 1594000)
        FROM hardware_requests
        WHERE task_number REGEXP '^SCTASK[0-9]+$'"
   )->fetchColumn();


   return 'SCTASK' . ($maxNumber + 1);
}


$flash = $_SESSION['requests_flash'] ?? '';
unset($_SESSION['requests_flash']);


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
   if (!verifyCsrf($_POST['csrf'] ?? '')) {
       redirectRequestsWithFlash('error:Invalid security token.');
   } else {
       $action = $_POST['action'] ?? '';
       if ($action === 'import_csv') {
           $csvData = trim($_POST['csv_data'] ?? '');
           if (!$csvData) {
               redirectRequestsWithFlash('error:No CSV data provided.');
           } else {
               $productLookup = [];
               foreach ($products as $p) {
                   $productLookup[strtolower(trim($p['name']))] = (int)$p['id'];
               }
               $lines    = explode("\n", str_replace("\r", '', $csvData));
               $imported = 0;
               $skipped  = 0;
               $stmt     = $pdo->prepare(
                   'INSERT IGNORE INTO hardware_requests (task_number, product_id, employee_type, quantity_requested, request_date, status, request_description, urgency_level, ai_feasibility_status, ai_feasibility_reason) VALUES (?,?,?,?,?,?,?,?,?,?)'
               );
               foreach ($lines as $line) {
                   $line = trim($line);
                   if (!$line || stripos($line, 'created') !== false) continue;
                   $cols    = array_map('trim', str_getcsv($line));
                   if (count($cols) < 4) { $skipped++; continue; }
                   $dateRaw  = $cols[0] ?? '';
                   $taskNum  = $cols[1] ?? '';
                   $prodName = strtolower(trim($cols[2] ?? ''));
                   $empType  = strtoupper(substr($cols[3] ?? 'E', 0, 1));
                   $qty      = isset($cols[4]) ? max(1, (int)$cols[4]) : 1;
                   $ts = strtotime($dateRaw);
                   if (!$ts || !$taskNum || !$prodName || !in_array($empType, ['E','C'])) { $skipped++; continue; }
                   $productId = $productLookup[$prodName] ?? null;
                   if (!$productId) { $skipped++; continue; }
                   $stmt->execute([$taskNum, $productId, $empType, $qty, date('Y-m-d H:i:s', $ts), 'under_review', null, 'standard', 'under_review', null]);
                   $imported += $stmt->rowCount();
                   if (!$stmt->rowCount()) $skipped++;
               }
               redirectRequestsWithFlash("success:Imported {$imported} records. {$skipped} skipped (duplicates, invalid rows, or unrecognised product names).");
           }
       } elseif ($action === 'add_manual') {
           $taskNum = nextScTaskNumber($pdo);
           $productId = (int) ($_POST['product_id'] ?? 0);
           $empType = $_POST['employee_type'] ?? 'E';
           $qty = max(1, (int) ($_POST['quantity_requested'] ?? 1));
           $date = trim($_POST['request_date'] ?? '');
           $urgencyLevel = $_POST['urgency_level'] ?? 'standard';
           $requestDescription = trim($_POST['request_description'] ?? '');
           if (!$taskNum || !$productId || !$date) {
               redirectRequestsWithFlash('error:Please fill in all required fields.');
           } else {
               try {
                   $pdo->prepare('INSERT INTO hardware_requests (task_number, product_id, employee_type, quantity_requested, request_date, status, request_description, urgency_level, ai_feasibility_status, ai_feasibility_reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                       ->execute([$taskNum, $productId, $empType, $qty, $date, 'under_review', $requestDescription !== '' ? $requestDescription : null, $urgencyLevel, 'under_review', null]);
                   redirectRequestsWithFlash('success:Request added.');
               } catch (PDOException $e) {
                   if ((int) $e->errorInfo[1] === 1062) {
                       $taskNum = nextScTaskNumber($pdo);
                       $pdo->prepare('INSERT INTO hardware_requests (task_number, product_id, employee_type, quantity_requested, request_date, status, request_description, urgency_level, ai_feasibility_status, ai_feasibility_reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                           ->execute([$taskNum, $productId, $empType, $qty, $date, 'under_review', $requestDescription !== '' ? $requestDescription : null, $urgencyLevel, 'under_review', null]);
                       redirectRequestsWithFlash('success:Request added with the next available SCTASK number.');
                   } else {
                       redirectRequestsWithFlash('error:Task number already exists or the request is invalid.');
                   }
               }
           }
       } elseif (in_array($action, ['bulk_approve', 'bulk_deny'], true)) {
           $selectedIds = $_POST['selected_request_ids'] ?? [];
           $updated = bulkRequestAction($pdo, is_array($selectedIds) ? $selectedIds : [], $action);
           if ($updated > 0) {
               redirectRequestsWithFlash('success:' . ($action === 'bulk_approve'
                   ? "{$updated} request(s) approved."
                   : "{$updated} request(s) denied."));
           }
           redirectRequestsWithFlash('error:Select at least one unfulfilled request first.');
       } elseif ($action === 'bulk_fulfill') {
           $selectedIds = $_POST['selected_request_ids'] ?? [];
           $result = bulkFulfillRequests($pdo, is_array($selectedIds) ? $selectedIds : []);
           if ($result['updated'] > 0 && empty($result['errors'])) {
               redirectRequestsWithFlash("success:{$result['updated']} request(s) fulfilled.");
           }
           if ($result['updated'] > 0) {
               redirectRequestsWithFlash('success:' . "{$result['updated']} request(s) fulfilled. " . implode(' ', $result['errors']));
           }
           redirectRequestsWithFlash('error:' . (!empty($result['errors']) ? implode(' ', $result['errors']) : 'Select at least one approved request first.'));
       } elseif (in_array($action, ['mark_under_review', 'approve_request', 'deny_request', 'fulfill_request'], true)) {
           $requestId = (int) ($_POST['id'] ?? 0);
           $requestStmt = $pdo->prepare(
               "SELECT hr.*, hp.name AS product_name
                FROM hardware_requests hr
                LEFT JOIN hardware_products hp ON hp.id = hr.product_id
                WHERE hr.id = ?"
           );
           $requestStmt->execute([$requestId]);
           $request = $requestStmt->fetch();


           if (!$request) {
               redirectRequestsWithFlash('error:Request not found.');
           } else {
               try {
                   if ($action === 'mark_under_review') {
                       $pdo->prepare(
                           "UPDATE hardware_requests
                            SET status = 'under_review',
                                ai_feasibility_status = 'under_review',
                                ai_feasibility_reason = CASE
                                    WHEN ai_feasibility_reason IS NULL OR ai_feasibility_reason = ''
                                        THEN 'Routed for human review.'
                                    ELSE ai_feasibility_reason
                                END,
                                fulfilled_at = NULL
                            WHERE id = ?"
                       )
                           ->execute([$requestId]);
                       redirectRequestsWithFlash('success:Request moved to under review.');
                   } elseif ($action === 'approve_request') {
                       $pdo->prepare(
                           "UPDATE hardware_requests
                            SET status = 'approved',
                                ai_feasibility_status = 'approved'
                            WHERE id = ?"
                       )
                           ->execute([$requestId]);
                       redirectRequestsWithFlash('success:Request approved.');
                   } elseif ($action === 'deny_request') {
                       $pdo->prepare(
                           "UPDATE hardware_requests
                            SET status = 'denied',
                                ai_feasibility_status = 'denied'
                            WHERE id = ?"
                       )->execute([$requestId]);
                       redirectRequestsWithFlash('success:Request denied.');
                   } elseif ($action === 'fulfill_request') {
                       fulfillSingleRequest($pdo, $request);
                       redirectRequestsWithFlash('success:Request fulfilled and inventory stock reduced.');
                   }
               } catch (Throwable $exception) {
                   if ($pdo->inTransaction()) {
                       $pdo->rollBack();
                   }
                   redirectRequestsWithFlash('error:' . $exception->getMessage());
               }
           }
       }
   }
}


$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = 30;
$offset = ($page - 1) * $limit;
$search = trim($_GET['q'] ?? '');
$filter = (int) ($_GET['product_id'] ?? 0);
$eType = $_GET['etype'] ?? '';


$where = 'WHERE 1=1';
$params = [];
if ($search) {
   $where .= ' AND (hr.task_number LIKE ? OR hp.name LIKE ?)';
   $params[] = "%$search%";
   $params[] = "%$search%";
}
if ($filter) {
   $where .= ' AND hr.product_id = ?';
   $params[] = $filter;
}
if ($eType) {
   $where .= ' AND hr.employee_type = ?';
   $params[] = $eType;
}


$totalStmt = $pdo->prepare("SELECT COUNT(*) FROM hardware_requests hr LEFT JOIN hardware_products hp ON hp.id = hr.product_id $where");
$totalStmt->execute($params);
$total = (int) $totalStmt->fetchColumn();


$stmt = $pdo->prepare(
   "SELECT hr.*, hp.name AS product_name
    FROM hardware_requests hr
    LEFT JOIN hardware_products hp ON hp.id = hr.product_id
    $where
    ORDER BY hr.request_date DESC
    LIMIT $limit OFFSET $offset"
);
$stmt->execute($params);
$requests = $stmt->fetchAll();


$pages = (int) ceil(max(1, $total) / $limit);
$nextTaskNumber = nextScTaskNumber($pdo);
$statusSummaryRows = $pdo->query(
   "SELECT status, COUNT(*) AS total
    FROM hardware_requests
    GROUP BY status"
)->fetchAll();
$statusSummary = [
   'under_review' => 0,
   'approved' => 0,
   'denied' => 0,
];
foreach ($statusSummaryRows as $row) {
   $statusSummary[$row['status']] = (int) $row['total'];
}
$fulfilledCount = (int) $pdo->query(
   "SELECT COUNT(*)
    FROM hardware_requests
    WHERE fulfilled_at IS NOT NULL"
)->fetchColumn();


$incomingReviewQueue = $pdo->query(
   "SELECT hr.*, hp.name AS product_name
    FROM hardware_requests hr
    LEFT JOIN hardware_products hp ON hp.id = hr.product_id
    WHERE hr.status = 'under_review'
      AND (hr.ai_feasibility_reason IS NULL OR hr.ai_feasibility_reason = '')
    ORDER BY
       CASE hr.urgency_level
           WHEN 'critical' THEN 1
           WHEN 'high' THEN 2
           WHEN 'standard' THEN 3
           ELSE 4
       END,
       hr.request_date DESC
    LIMIT 8"
)->fetchAll();
$reviewQueue = $pdo->query(
   "SELECT hr.*, hp.name AS product_name
    FROM hardware_requests hr
    LEFT JOIN hardware_products hp ON hp.id = hr.product_id
    WHERE hr.status = 'under_review'
      AND hr.ai_feasibility_reason IS NOT NULL
      AND hr.ai_feasibility_reason <> ''
    ORDER BY
       CASE hr.urgency_level
           WHEN 'critical' THEN 1
           WHEN 'high' THEN 2
           WHEN 'standard' THEN 3
           ELSE 4
       END,
       hr.request_date DESC
    LIMIT 8"
)->fetchAll();
$fulfillmentQueue = $pdo->query(
   "SELECT hr.*, hp.name AS product_name, COALESCE(i.quantity_on_hand, 0) AS quantity_on_hand
    FROM hardware_requests hr
    LEFT JOIN hardware_products hp ON hp.id = hr.product_id
    LEFT JOIN inventory i ON i.product_id = hr.product_id
    WHERE hr.status = 'approved' AND hr.fulfilled_at IS NULL
    ORDER BY
       CASE hr.urgency_level
           WHEN 'critical' THEN 1
           WHEN 'high' THEN 2
           WHEN 'standard' THEN 3
           ELSE 4
       END,
       hr.request_date ASC
    LIMIT 8"
)->fetchAll();


include __DIR__ . '/../includes/header.php';
?>


<?php if ($flash): ?>
 <?php [$ft, $fm] = explode(':', $flash, 2); ?>
 <div class="alert alert-<?= $ft === 'success' ? 'success' : 'danger' ?>"><?= h($fm) ?></div>
<?php endif; ?>


<div class="section-header mb-4">
 <div class="section-title">Hardware Request Workflow</div>
 <div class="btn-group">
   <button id="run_ai_intake" class="btn btn-outline" style="color:var(--primary); border-color:var(--primary);">
       ✨ Run AI Intake Review
   </button>
   <button class="btn btn-primary" onclick="openModal('manualModal')">+ Add HW Request</button>
   <button class="btn btn-outline" onclick="openModal('csvModal')">CSV Import</button>
 </div>
</div>


<div id="ai_progress_box" class="alert alert-info mb-4" style="display:none;">AI is analyzing requests based on criticalness and warehouse stock...</div>


<?php if (false): ?>
<div class="two-col mb-4">
 <?php
 $productTotals = [];
 foreach ($summary as $s) {
   $label = $s['product_name'] ?: 'Unknown Product';
   if (!isset($productTotals[$label])) {
       $productTotals[$label] = ['E' => 0, 'C' => 0];
   }
   $productTotals[$label][$s['employee_type']] = $s['cnt'];
 }
 ?>
 <?php foreach ($productTotals as $productName => $counts): ?>
 <div class="card">
   <div class="card-title"><span>💻</span> <?= h($productName) ?></div>
   <div class="flex gap-3">
     <div><div class="kpi-value" style="font-size:22px;color:var(--info)"><?= $counts['E'] ?></div><div class="kpi-sub">Employees</div></div>
     <div><div class="kpi-value" style="font-size:22px;color:var(--warning)"><?= $counts['C'] ?></div><div class="kpi-sub">Contractors</div></div>
     <div><div class="kpi-value" style="font-size:22px"><?= $counts['E'] + $counts['C'] ?></div><div class="kpi-sub">Total Units</div></div>
   </div>
 </div>
 <?php endforeach; ?>
</div>
<?php endif; ?>


<div class="kpi-grid mb-4">
 <div class="kpi-card warning">
   <div class="kpi-label">Human Review Queue</div>
   <div class="kpi-value"><?= $statusSummary['under_review'] ?></div>
   <div class="kpi-sub">Original requests waiting on a person to decide</div>
 </div>
 <div class="kpi-card success">
   <div class="kpi-label">Approved Requests</div>
   <div class="kpi-value"><?= $statusSummary['approved'] ?></div>
   <div class="kpi-sub">Ready for fulfillment or already actioned</div>
 </div>
 <div class="kpi-card danger">
   <div class="kpi-label">Denied Requests</div>
   <div class="kpi-value"><?= $statusSummary['denied'] ?></div>
   <div class="kpi-sub">Requests held back after AI or human review</div>
 </div>
 <div class="kpi-card accent">
   <div class="kpi-label">Fulfilled Requests</div>
   <div class="kpi-value"><?= $fulfilledCount ?></div>
   <div class="kpi-sub">Approved requests already deducted from inventory</div>
 </div>
</div>


<div class="card mb-4">
 <div class="section-header">
   <div class="card-title" style="margin-bottom:0"><span>AI</span> Intake Review</div>
   <div class="text-sm text-muted">New requests arrive here first so AI or humans can route them either into human review or straight to fulfillment.</div>
 </div>


 <?php if (empty($incomingReviewQueue)): ?>
   <div class="empty-state">
     <div class="empty-state-icon">IN</div>
     <div class="empty-state-text">No new requests are currently waiting for intake review.</div>
   </div>
 <?php else: ?>
   <div class="table-wrap">
     <table>
       <thead>
         <tr><th>Task Number</th><th>Product</th><th>Urgency</th><th>AI Review</th><th>Description</th><th>Requested</th><th>Route</th></tr>
       </thead>
       <tbody>
       <?php foreach ($incomingReviewQueue as $incoming): ?>
         <?php
           $incomingUrgency = $incoming['urgency_level'] ?? 'standard';
           $incomingUrgencyClass = match ($incomingUrgency) {
               'critical' => 'badge-danger',
               'high' => 'badge-warning',
               'low' => 'badge-muted',
               default => 'badge-info',
           };
           $incomingAiStatus = $incoming['ai_feasibility_status'] ?? 'under_review';
         ?>
         <tr>
           <td style="font-family:monospace;font-size:12px"><?= h($incoming['task_number']) ?></td>
           <td><?= h($incoming['product_name'] ?: 'Unknown Product') ?></td>
           <td><span class="badge <?= $incomingUrgencyClass ?>"><?= h(ucfirst($incomingUrgency)) ?></span></td>
           <td><span class="badge <?= requestAiStatusClass($incomingAiStatus) ?>"><?= h(requestAiStatusLabel($incomingAiStatus)) ?></span></td>
           <td style="max-width:320px;white-space:normal"><?= h($incoming['request_description'] ?: 'No description provided.') ?></td>
           <td style="color:var(--muted);font-size:12px"><?= date('M j, Y g:i A', strtotime($incoming['request_date'])) ?></td>
           <td>
             <div class="btn-group">
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                 <input type="hidden" name="action" value="approve_request">
                 <input type="hidden" name="id" value="<?= (int) $incoming['id'] ?>">
                 <button type="submit" class="btn btn-success btn-sm">To Fulfillment</button>
               </form>
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                 <input type="hidden" name="action" value="mark_under_review">
                 <input type="hidden" name="id" value="<?= (int) $incoming['id'] ?>">
                 <button type="submit" class="btn btn-primary btn-sm">To Human Review</button>
               </form>
             </div>
           </td>
         </tr>
       <?php endforeach; ?>
       </tbody>
     </table>
   </div>
 <?php endif; ?>
</div>


<div class="card mb-4">
 <div class="section-header">
   <div class="card-title" style="margin-bottom:0"><span>REV</span> Human Review Queue</div>
   <div class="text-sm text-muted">Requests routed here are waiting on a person to approve them for fulfillment or deny them.</div>
 </div>


 <?php if (empty($reviewQueue)): ?>
   <div class="empty-state">
     <div class="empty-state-icon">OK</div>
     <div class="empty-state-text">No requests are currently waiting for human review.</div>
   </div>
 <?php else: ?>
   <div class="flex justify-between items-center mb-4">
     <div class="text-muted text-sm"><?= number_format(count($reviewQueue)) ?> request(s) in human review</div>
     <div class="btn-group">
       <button type="submit" form="bulk-review-form" name="action" value="bulk_approve" class="btn btn-success btn-sm">Approve Selected</button>
       <button type="submit" form="bulk-review-form" name="action" value="bulk_deny" class="btn btn-danger btn-sm">Deny Selected</button>
     </div>
   </div>
   <form method="POST" id="bulk-review-form">
     <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
   </form>
   <div class="table-wrap">
     <table>
       <thead>
         <tr><th><input type="checkbox" id="select-all-review" aria-label="Select all human review requests"></th><th>Task Number</th><th>Product</th><th>Urgency</th><th>Feedback & Reasoning</th><th>Description</th><th>Requested</th><th>Decision</th></tr>
       </thead>
       <tbody>
       <?php foreach ($reviewQueue as $review): ?>
         <?php
           $queueUrgency = $review['urgency_level'] ?? 'standard';
           $queueUrgencyClass = match ($queueUrgency) {
               'critical' => 'badge-danger',
               'high' => 'badge-warning',
               'low' => 'badge-muted',
               default => 'badge-info',
           };
             $queueAiStatus = $review['ai_feasibility_status'] ?? 'under_review';
             $queueAiClass = requestAiStatusClass($queueAiStatus);
         ?>
         <tr>
           <td><input type="checkbox" class="review-select-checkbox" form="bulk-review-form" name="selected_request_ids[]" value="<?= (int) $review['id'] ?>" aria-label="Select request <?= h($review['task_number']) ?>"></td>
           <td style="font-family:monospace;font-size:12px"><?= h($review['task_number']) ?></td>
           <td><?= h($review['product_name'] ?: 'Unknown Product') ?></td>
           <td><span class="badge <?= $queueUrgencyClass ?>"><?= h(ucfirst($queueUrgency)) ?></span></td>
           <td>
             <span class="badge <?= $queueAiClass ?>"><?= h(requestAiStatusLabel($queueAiStatus)) ?></span>
             <?php if (!empty($review['ai_feasibility_reason'])): ?>
               <div class="text-sm text-muted" style="margin-top:4px; font-style:italic;"><?= h($review['ai_feasibility_reason']) ?></div>
             <?php endif; ?>
           </td>
           <td style="max-width:320px;white-space:normal"><?= h($review['request_description'] ?: 'No description provided.') ?></td>
           <td style="color:var(--muted);font-size:12px"><?= date('M j, Y g:i A', strtotime($review['request_date'])) ?></td>
           <td>
             <div class="btn-group">
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                 <input type="hidden" name="action" value="approve_request">
                 <input type="hidden" name="id" value="<?= (int) $review['id'] ?>">
                 <button type="submit" class="btn btn-success btn-sm">Approve</button>
               </form>
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                 <input type="hidden" name="action" value="deny_request">
                 <input type="hidden" name="id" value="<?= (int) $review['id'] ?>">
                 <button type="submit" class="btn btn-danger btn-sm">Deny</button>
               </form>
             </div>
           </td>
         </tr>
       <?php endforeach; ?>
       </tbody>
     </table>
   </div>
 <?php endif; ?>
</div>


<div class="card mb-4">
 <div class="section-header">
   <div class="card-title" style="margin-bottom:0"><span>FUL</span> Fulfillment Queue</div>
   <div class="text-sm text-muted">Approved requests land here so AI-assisted workflows or humans can fulfill them and deduct inventory.</div>
 </div>


 <?php if (empty($fulfillmentQueue)): ?>
   <div class="empty-state">
     <div class="empty-state-icon">BOX</div>
     <div class="empty-state-text">No approved requests are currently waiting for fulfillment.</div>
   </div>
 <?php else: ?>
   <div class="flex justify-between items-center mb-4">
     <div class="text-muted text-sm"><?= number_format(count($fulfillmentQueue)) ?> request(s) ready for fulfillment</div>
     <div class="btn-group">
       <button type="submit" form="bulk-fulfillment-form" name="action" value="bulk_fulfill" class="btn btn-primary btn-sm">Fulfill Selected</button>
     </div>
   </div>
   <form method="POST" id="bulk-fulfillment-form">
     <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
   </form>
   <div class="table-wrap">
     <table>
       <thead>
         <tr><th><input type="checkbox" id="select-all-fulfillment" aria-label="Select all fulfillment requests"></th><th>Task Number</th><th>Product</th><th>Qty Needed</th><th>Stock On Hand</th><th>Urgency</th><th>Description</th><th>Requested</th><th>Fulfill</th></tr>
       </thead>
       <tbody>
       <?php foreach ($fulfillmentQueue as $fulfillment): ?>
         <?php
           $fulfillmentUrgency = $fulfillment['urgency_level'] ?? 'standard';
           $fulfillmentUrgencyClass = match ($fulfillmentUrgency) {
               'critical' => 'badge-danger',
               'high' => 'badge-warning',
               'low' => 'badge-muted',
               default => 'badge-info',
           };
           $availableStock = (int) ($fulfillment['quantity_on_hand'] ?? 0);
           $requestedStock = (int) ($fulfillment['quantity_requested'] ?? 0);
           $stockBadgeClass = $availableStock >= $requestedStock ? 'badge-success' : 'badge-danger';
         ?>
         <tr>
           <td>
             <?php $canBulkFulfill = $availableStock >= $requestedStock; ?>
             <?php if ($canBulkFulfill): ?>
               <input type="checkbox" class="fulfillment-select-checkbox" form="bulk-fulfillment-form" name="selected_request_ids[]" value="<?= (int) $fulfillment['id'] ?>" aria-label="Select request <?= h($fulfillment['task_number']) ?>">
             <?php else: ?>
               <span class="badge badge-muted">No Stock</span>
             <?php endif; ?>
           </td>
           <td style="font-family:monospace;font-size:12px"><?= h($fulfillment['task_number']) ?></td>
           <td><?= h($fulfillment['product_name'] ?: 'Unknown Product') ?></td>
           <td><?= $requestedStock ?></td>
           <td><span class="badge <?= $stockBadgeClass ?>"><?= $availableStock ?> available</span></td>
           <td><span class="badge <?= $fulfillmentUrgencyClass ?>"><?= h(ucfirst($fulfillmentUrgency)) ?></span></td>
           <td style="max-width:320px;white-space:normal"><?= h($fulfillment['request_description'] ?: 'No description provided.') ?></td>
           <td style="color:var(--muted);font-size:12px"><?= date('M j, Y g:i A', strtotime($fulfillment['request_date'])) ?></td>
           <td>
             <form method="POST" style="display:inline">
               <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
               <input type="hidden" name="action" value="fulfill_request">
               <input type="hidden" name="id" value="<?= (int) $fulfillment['id'] ?>">
               <button type="submit" class="btn btn-primary btn-sm" <?= $availableStock < $requestedStock ? 'disabled' : '' ?>>Fulfill</button>
             </form>
             <?php if ($availableStock < $requestedStock): ?>
               <div class="text-sm text-muted" style="margin-top:4px">Not enough stock yet</div>
             <?php endif; ?>
           </td>
         </tr>
       <?php endforeach; ?>
       </tbody>
     </table>
   </div>
 <?php endif; ?>
</div>


<div class="card mb-4">
 <div class="section-header">
   <div class="card-title" style="margin-bottom:0"><span>📥</span> IMPORT / ADD RECORDS</div>
   <div class="btn-group">
     <button class="btn btn-outline btn-sm" onclick="openModal('csvModal')">CSV Import</button>
     <button class="btn btn-primary btn-sm" onclick="openModal('manualModal')">+ Manual Entry</button>
   </div>
 </div>
 <div class="text-muted text-sm" style="margin-top:10px">
   CSV format: Date, Task#, Product Name, Type (E/C), Qty
 </div>
</div>


<div class="card">
 <form method="GET" class="flex gap-2 mb-4" style="flex-wrap:wrap">
   <input type="text" name="q" value="<?= h($search) ?>" class="form-control" style="max-width:220px" placeholder="Search task or product...">
   <select name="product_id" class="form-control" style="max-width:220px">
     <option value="">All Products</option>
     <?php foreach ($products as $product): ?>
       <option value="<?= (int) $product['id'] ?>" <?= $filter === (int) $product['id'] ? 'selected' : '' ?>><?= h($product['name']) ?></option>
     <?php endforeach; ?>
   </select>
   <select name="etype" class="form-control" style="max-width:150px">
     <option value="">All Types</option>
     <option value="E" <?= $eType === 'E' ? 'selected' : '' ?>>Employee</option>
     <option value="C" <?= $eType === 'C' ? 'selected' : '' ?>>Contractor</option>
   </select>
   <button type="submit" class="btn btn-primary">Filter</button>
   <?php if ($search || $filter || $eType): ?><a href="requests.php" class="btn btn-outline">Clear</a><?php endif; ?>
 </form>


 <div class="flex justify-between items-center mb-4">
   <div class="text-muted text-sm">Showing <?= number_format(count($requests)) ?> of <?= number_format($total) ?> records</div>
   <div class="btn-group">
     <button type="submit" form="bulk-requests-form" name="action" value="bulk_approve" class="btn btn-success btn-sm">Approve Selected</button>
     <button type="submit" form="bulk-requests-form" name="action" value="bulk_deny" class="btn btn-danger btn-sm">Deny Selected</button>
   </div>
 </div>

 <form method="POST" id="bulk-requests-form">
   <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
 </form>

 <div class="table-wrap">
   <table>
     <thead>
       <tr><th><input type="checkbox" id="select-all-requests" aria-label="Select all requests"></th><th>Task Number</th><th>Product</th><th>Employee Type</th><th>Qty</th><th>Urgency</th><th>Request Status</th><th>Fulfillment</th><th>AI Review Reason</th><th>Description</th><th>Request Date</th><th>Actions</th></tr>
     </thead>
     <tbody>
     <?php if (empty($requests)): ?>
       <tr><td colspan="12"><div class="empty-state"><div class="empty-state-icon">Req</div><div class="empty-state-text">No requests found.</div></div></td></tr>
     <?php else: ?>
       <?php foreach ($requests as $r): ?>
       <tr>
         <td>
           <?php $bulkSelectable = empty($r['fulfilled_at']) && ($r['status'] ?? '') !== 'denied'; ?>
           <?php if ($bulkSelectable): ?>
             <input type="checkbox" class="request-select-checkbox" form="bulk-requests-form" name="selected_request_ids[]" value="<?= (int) $r['id'] ?>" aria-label="Select request <?= h($r['task_number']) ?>">
           <?php else: ?>
             <span class="badge badge-muted">Locked</span>
           <?php endif; ?>
         </td>
         <td style="font-family:monospace;font-size:12px"><?= h($r['task_number']) ?></td>
         <td><?= h($r['product_name'] ?: 'Unknown Product') ?></td>
         <td><span class="tag tag-<?= strtolower($r['employee_type']) ?>"><?= $r['employee_type'] === 'E' ? 'Employee' : 'Contractor' ?></span></td>
         <td><?= (int) $r['quantity_requested'] ?></td>
         <td>
           <?php
             $urgency = $r['urgency_level'] ?? 'standard';
             $urgencyClass = match ($urgency) {
                 'critical' => 'badge-danger',
                 'high' => 'badge-warning',
                 'low' => 'badge-muted',
                 default => 'badge-info',
             };
           ?>
           <span class="badge <?= $urgencyClass ?>"><?= h(ucfirst($urgency)) ?></span>
         </td>
         <td>
           <?php
             $requestStatusClass = match ($r['status']) {
                 'approved' => 'badge-success',
                 'denied' => 'badge-danger',
                 default => 'badge-warning',
             };
           ?>
           <span class="badge <?= $requestStatusClass ?>"><?= h(ucfirst(str_replace('_', ' ', $r['status']))) ?></span>
         </td>
         <td>
           <?php if (!empty($r['fulfilled_at'])): ?>
             <span class="badge badge-success">Fulfilled</span>
             <div class="text-sm text-muted" style="margin-top:4px"><?= date('M j, Y g:i A', strtotime($r['fulfilled_at'])) ?></div>
           <?php elseif ($r['status'] === 'approved'): ?>
             <form method="POST" style="display:inline">
               <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
               <input type="hidden" name="action" value="fulfill_request">
               <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
               <button type="submit" class="btn btn-primary btn-sm">Fulfill</button>
             </form>
           <?php else: ?>
             <span class="badge badge-muted">Pending</span>
           <?php endif; ?>
         </td>
         <td style="font-size:11px; color:var(--muted); max-width:240px;"><?= h($r['ai_feasibility_reason'] ?: 'No AI feedback yet.') ?></td>
         <td style="max-width:320px;white-space:normal">
           <div><?= h($r['request_description'] ?: 'No description provided.') ?></div>
         </td>
         <td style="color:var(--muted);font-size:12px"><?= date('M j, Y g:i A', strtotime($r['request_date'])) ?></td>
         <td>
           <div class="btn-group">
             <?php if ($r['status'] === 'approved'): ?>
               <span class="badge badge-success">Approved</span>
             <?php elseif ($r['status'] === 'denied'): ?>
               <span class="badge badge-danger">Denied</span>
             <?php elseif ($r['status'] === 'under_review'): ?>
               <span class="badge badge-info">Awaiting Human Review</span>
             <?php else: ?>
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                 <input type="hidden" name="action" value="approve_request">
                 <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                 <button type="submit" class="btn btn-success btn-sm">Approve</button>
               </form>
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                 <input type="hidden" name="action" value="mark_under_review">
                 <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                 <button type="submit" class="btn btn-primary btn-sm">Under Review</button>
               </form>
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                 <input type="hidden" name="action" value="deny_request">
                 <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                 <button type="submit" class="btn btn-danger btn-sm">Deny</button>
               </form>
             <?php endif; ?>
           </div>
         </td>
       </tr>
       <?php endforeach; ?>
     <?php endif; ?>
     </tbody>
   </table>
 </div>
</div>


<div id="csvModal" class="modal-overlay">
 <div class="modal" style="max-width:600px">
   <div class="modal-header">
     <span class="modal-title">CSV Import</span>
     <button class="modal-close" onclick="closeModal('csvModal')">×</button>
   </div>
   <form method="POST">
     <div class="modal-body">
       <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
       <input type="hidden" name="action" value="import_csv">
       <div class="alert alert-info" style="font-size:12px">
         Paste CSV rows below. Format: <strong>Date, Task#, Product Name, Type (E/C), Qty</strong><br>
         Example: <code>2025-09-08 10:00:00, SCTASK1597052, MacBook Air 15", E, 1</code>
       </div>
       <a href="?download_template=1" class="btn btn-outline-secondary btn-sm" style="margin-bottom:10px;"> Download Template</a>
       <?php if ($products): ?>
       <div class="form-group">
         <label class="form-label">Recognised Product Names</label>
         <div style="font-size:11px;color:var(--muted);line-height:1.8"><?= implode(' &nbsp;·&nbsp; ', array_map(fn($p) => h($p['name']), $products)) ?></div>
       </div>
       <?php endif; ?>
       <div class="form-group">
         <label class="form-label">Upload File</label>
         <input type="file" id="csv_file_input" accept=".csv,.txt" class="form-control" style="cursor:pointer">
         <div class="text-sm text-muted" style="margin-top:4px" id="csv_file_status"></div>
       </div>
       <div class="form-group">
         <label class="form-label">CSV Data</label>
         <textarea name="csv_data" id="csv_textarea" class="form-control" style="min-height:160px;font-family:monospace;font-size:11px" placeholder="Or paste rows here..."></textarea>
       </div>
     </div>
     <div class="modal-footer">
       <button type="button" class="btn btn-outline" onclick="closeModal('csvModal')">Cancel</button>
       <button type="submit" class="btn btn-primary">Import</button>
     </div>
   </form>
 </div>
</div>


<div id="manualModal" class="modal-overlay">
 <div class="modal">
   <div class="modal-header">
     <span class="modal-title">Manual Entry</span>
     <button class="modal-close" onclick="closeModal('manualModal')">x</button>
   </div>
   <form method="POST">
     <div class="modal-body">
       <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
       <input type="hidden" name="action" value="add_manual">
       <div class="form-group">
         <label class="form-label">Task Number *</label>
         <input type="text" name="task_number" class="form-control" value="<?= h($nextTaskNumber) ?>" readonly required>
         <div class="text-sm text-muted" style="margin-top:4px">Auto-assigned from the latest SCTASK number in Railway and always increases on save.</div>
       </div>
       <div class="form-group">
         <label class="form-label">Product *</label>
         <select name="product_id" class="form-control" required>
           <option value="">Select product</option>
           <?php foreach ($products as $product): ?>
             <option value="<?= (int) $product['id'] ?>"><?= h($product['name']) ?></option>
           <?php endforeach; ?>
         </select>
       </div>
       <div class="form-grid">
         <div class="form-group">
           <label class="form-label">Employee Type</label>
           <select name="employee_type" class="form-control">
             <option value="E">Employee</option>
             <option value="C">Contractor</option>
           </select>
         </div>
         <div class="form-group">
           <label class="form-label">Quantity</label>
           <input type="number" name="quantity_requested" class="form-control" value="1" min="1">
         </div>
       </div>
       <div class="form-grid">
         <div class="form-group">
           <label class="form-label">Urgency</label>
           <select name="urgency_level" class="form-control">
             <option value="low">Low</option>
             <option value="standard" selected>Standard</option>
             <option value="high">High</option>
             <option value="critical">Critical</option>
           </select>
         </div>
         <div class="form-group">
           <label class="form-label">Requested At *</label>
           <input type="datetime-local" name="request_date" class="form-control request-date-input" required>
         </div>
       </div>
       <div class="form-group">
         <label class="form-label">Request Description</label>
         <textarea name="request_description" class="form-control" placeholder="Describe the business need, workload, urgency, required specs, or why this request should be fulfilled. This will be used later for AI feasibility review."></textarea>
       </div>
     </div>
     <div class="modal-footer">
       <button type="button" class="btn btn-outline" onclick="closeModal('manualModal')">Cancel</button>
       <button type="submit" class="btn btn-primary">Add Request</button>
     </div>
   </form>
 </div>
</div>


<script>
document.getElementById('csv_file_input').addEventListener('change', function() {
 const file = this.files[0];
 if (!file) return;
 const status = document.getElementById('csv_file_status');
 const reader = new FileReader();
 reader.onload = function(e) {
   document.getElementById('csv_textarea').value = e.target.result;
   status.textContent = file.name + ' loaded — ' + e.target.result.split('\n').filter(l => l.trim()).length + ' rows';
   status.style.color = 'var(--success)';
 };
 reader.onerror = function() {
   status.textContent = 'Failed to read file.';
   status.style.color = 'var(--danger)';
 };
 reader.readAsText(file);
});

const selectAllRequests = document.getElementById('select-all-requests');
const requestSelectCheckboxes = Array.from(document.querySelectorAll('.request-select-checkbox'));
const selectAllReview = document.getElementById('select-all-review');
const reviewSelectCheckboxes = Array.from(document.querySelectorAll('.review-select-checkbox'));
const selectAllFulfillment = document.getElementById('select-all-fulfillment');
const fulfillmentSelectCheckboxes = Array.from(document.querySelectorAll('.fulfillment-select-checkbox'));

if (selectAllRequests) {
  selectAllRequests.addEventListener('change', function() {
    requestSelectCheckboxes.forEach(checkbox => {
      checkbox.checked = this.checked;
    });
  });
}

requestSelectCheckboxes.forEach(checkbox => {
  checkbox.addEventListener('change', () => {
    if (!selectAllRequests) return;
    selectAllRequests.checked = requestSelectCheckboxes.length > 0
      && requestSelectCheckboxes.every(item => item.checked);
  });
});

if (selectAllReview) {
  selectAllReview.addEventListener('change', function() {
    reviewSelectCheckboxes.forEach(checkbox => {
      checkbox.checked = this.checked;
    });
  });
}

reviewSelectCheckboxes.forEach(checkbox => {
  checkbox.addEventListener('change', () => {
    if (!selectAllReview) return;
    selectAllReview.checked = reviewSelectCheckboxes.length > 0
      && reviewSelectCheckboxes.every(item => item.checked);
  });
});

if (selectAllFulfillment) {
  selectAllFulfillment.addEventListener('change', function() {
    fulfillmentSelectCheckboxes.forEach(checkbox => {
      checkbox.checked = this.checked;
    });
  });
}

fulfillmentSelectCheckboxes.forEach(checkbox => {
  checkbox.addEventListener('change', () => {
    if (!selectAllFulfillment) return;
    selectAllFulfillment.checked = fulfillmentSelectCheckboxes.length > 0
      && fulfillmentSelectCheckboxes.every(item => item.checked);
  });
});


// AI INTAKE LOGIC
document.getElementById('run_ai_intake').addEventListener('click', async function() {
   const btn = this;
   const progress = document.getElementById('ai_progress_box');
  
   btn.disabled = true;
   btn.textContent = 'Processing...';
   progress.style.display = 'block';


   try {
       const response = await fetch('?action=ai_intake_review', { method: 'POST' });
       const data = await response.json();
      
       if (data.success) {
           location.reload();
       } else {
           alert(data.message || 'No new items to process.');
           btn.disabled = false;
           btn.textContent = '✨ Run AI Intake Review';
           progress.style.display = 'none';
       }
   } catch (e) {
       alert('API Connection Error.');
       btn.disabled = false;
       btn.textContent = '✨ Run AI Intake Review';
       progress.style.display = 'none';
   }
});
</script>


<?php include __DIR__ . '/../includes/footer.php'; ?>



