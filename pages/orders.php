<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';
$pageTitle = 'Purchase Orders';
$pdo = getPDO();
$user = currentUser();

// Force the screen to show exact errors instead of a blank 500 page
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- API CONFIGURATION ---
$_localCfg = is_file(__DIR__ . '/../config/db.local.php') ? (require __DIR__ . '/../config/db.local.php') : [];
$openrouter_api_key = getenv('OPENROUTER_API_KEY') ?: ($_localCfg['openrouter_api_key'] ?? '');
define('OPENROUTER_MODEL', 'openrouter/free');

$products = $pdo->query("SELECT id, name, unit_cost FROM hardware_products WHERE status <> 'discontinued' ORDER BY name")->fetchAll();
$productCostMap = [];
foreach ($products as $product) {
   $productCostMap[$product['id']] = $product;
}

function applyApprovedPurchaseOrderToInventory(PDO $pdo, int $purchaseOrderId): void {
   $orderStmt = $pdo->prepare('SELECT id, status FROM purchase_orders WHERE id = ? LIMIT 1 FOR UPDATE');
   $orderStmt->execute([$purchaseOrderId]);
   $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

   if (!$order) {
       throw new RuntimeException('Purchase order not found.');
   }

   if (($order['status'] ?? '') === 'approved') {
       return;
   }

   if (!in_array($order['status'] ?? '', ['draft', 'pending', 'pending_approval'], true)) {
       throw new RuntimeException('Only draft or pending purchase orders can be approved.');
   }

   $itemsStmt = $pdo->prepare(
       'SELECT product_id, quantity
        FROM purchase_order_items
        WHERE purchase_order_id = ?'
   );
   $itemsStmt->execute([$purchaseOrderId]);
   $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

   if (empty($items)) {
       throw new RuntimeException('Purchase order has no line items to receive into inventory.');
   }

   $inventoryLookup = $pdo->prepare(
       'SELECT id, quantity_on_hand
        FROM inventory
        WHERE product_id = ?
        LIMIT 1
        FOR UPDATE'
   );
   $inventoryUpdate = $pdo->prepare('UPDATE inventory SET quantity_on_hand = ?, last_restocked = CURDATE() WHERE id = ?');
   $inventoryInsert = $pdo->prepare(
       'INSERT INTO inventory (product_id, quantity_on_hand, reorder_threshold, reorder_quantity, last_restocked)
        VALUES (?, ?, ?, ?, CURDATE())'
   );

   foreach ($items as $item) {
       $productId = (int) ($item['product_id'] ?? 0);
       $quantity = max(0, (int) ($item['quantity'] ?? 0));

       if ($productId <= 0 || $quantity <= 0) {
           continue;
       }

       $inventoryLookup->execute([$productId]);
       $inventoryRow = $inventoryLookup->fetch(PDO::FETCH_ASSOC);

       if ($inventoryRow) {
           $newQuantity = (int) $inventoryRow['quantity_on_hand'] + $quantity;
           $inventoryUpdate->execute([$newQuantity, (int) $inventoryRow['id']]);
           continue;
       }

       $productStmt = $pdo->prepare('SELECT id FROM hardware_products WHERE id = ? LIMIT 1');
       $productStmt->execute([$productId]);
       if (!$productStmt->fetchColumn()) {
           throw new RuntimeException('A purchase order item references an unknown product.');
       }

       $inventoryInsert->execute([$productId, $quantity, 0, max(1, $quantity)]);
   }
}

// ---------------------------------------------------------------------------
// SECURE AJAX PROXY for the "Draft Reason with AI" Modal Button
// ---------------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'ai_reason' && $_SERVER['REQUEST_METHOD'] === 'POST') {
   header('Content-Type: application/json');

   $productName = trim($_POST['product_name'] ?? '');
   $qty         = max(1, (int) ($_POST['quantity'] ?? 1));

   if (!$productName || $qty <= 0) {
       echo json_encode(['error' => 'Missing product_name or quantity.']);
       exit;
   }

   $prompt = "You are an IT Procurement assistant. Write a professional 1-sentence justification for ordering {$qty} units of {$productName}. No intro, just the sentence.";

   $data = [
       "model"    => OPENROUTER_MODEL,
       "messages" => [["role" => "user", "content" => $prompt]]
   ];

   $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
   curl_setopt_array($ch, [
       CURLOPT_RETURNTRANSFER => true,
       CURLOPT_POST           => true,
       CURLOPT_POSTFIELDS     => json_encode($data),
       CURLOPT_HTTPHEADER     => [
           'Authorization: Bearer ' . $openrouter_api_key,
           'HTTP-Referer: http://localhost',
           'X-Title: SmartStockroom',
           'Content-Type: application/json'
       ],
       CURLOPT_TIMEOUT => 15,
       CURLOPT_SSL_VERIFYPEER => false,
       CURLOPT_SSL_VERIFYHOST => false
   ]);

   $response = curl_exec($ch);
   $curlError = curl_error($ch);
   curl_close($ch);

   if ($curlError) {
       echo json_encode(['error' => 'cURL error: ' . $curlError]);
       exit;
   }

   $result = json_decode($response, true);
   $text   = $result['choices'][0]['message']['content'] ?? null;

   if ($text) {
       echo json_encode(['reason' => trim($text)]);
   } else {
       $apiError = $result['error']['message'] ?? 'Unknown API error.';
       echo json_encode(['error' => $apiError]);
   }
   exit;
}

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
   if (!verifyCsrf($_POST['csrf'] ?? '')) {
       $flash = 'error:Invalid security token.';
   } else {
       $action = $_POST['action'] ?? '';

       if ($action === 'create') {
           $productId = (int) ($_POST['product_id'] ?? 0);
           $qty = max(1, (int) ($_POST['quantity'] ?? 0));
           $price = max(0, (float) ($_POST['unit_cost'] ?? 0));
           $reason = trim($_POST['reason'] ?? '');
           $triggeredBy = $_POST['triggered_by'] ?? 'manual';
           if (!$productId || $qty <= 0 || $price <= 0) {
               $flash = 'error:Please fill in all required fields.';
           } else {
               $total = $qty * $price;
               $pdo->prepare('INSERT INTO purchase_orders (status, triggered_by, ai_reasoning, total_cost, reviewed_by) VALUES (?, ?, ?, ?, ?)')
                   ->execute(['pending_approval', $triggeredBy, $reason, $total, $user['name']]);
               $poId = (int) $pdo->lastInsertId();
               
               $pdo->prepare('INSERT INTO purchase_order_items (purchase_order_id, product_id, quantity, unit_cost) VALUES (?, ?, ?, ?)')
                   ->execute([$poId, $productId, $qty, $price]);
               $flash = 'success:Purchase order created.';
           }
       } elseif ($action === 'approve') {
           $poId = (int) ($_POST['id'] ?? 0);

           try {
               $pdo->beginTransaction();
               applyApprovedPurchaseOrderToInventory($pdo, $poId);
               $pdo->prepare("UPDATE purchase_orders SET status = 'approved', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
                   ->execute([$user['name'], $poId]);
               syncDraftLowStockPurchaseOrders($pdo, $user['name']);
               $pdo->commit();
               $flash = 'success:Purchase order approved and inventory restocked.';
           } catch (Throwable $exception) {
               if ($pdo->inTransaction()) {
                   $pdo->rollBack();
               }
               $flash = 'error:' . $exception->getMessage();
           }
       } elseif ($action === 'reject') {
           $pdo->prepare("UPDATE purchase_orders SET status = 'rejected', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
               ->execute([$user['name'], (int) ($_POST['id'] ?? 0)]);
           $flash = 'success:Purchase order rejected.';
       } elseif ($action === 'delete') {
           $id = (int) ($_POST['id'] ?? 0);
           $pdo->prepare('DELETE FROM purchase_order_items WHERE purchase_order_id = ?')->execute([$id]);
           $pdo->prepare('DELETE FROM purchase_orders WHERE id = ?')->execute([$id]);
           $flash = 'success:Order deleted.';
       } elseif ($action === 'auto_generate') {
           set_time_limit(120);

           // 1. Fetch live Inventory
           $inventory = $pdo->query("
               SELECT i.product_id, hp.name, i.quantity_on_hand, i.reorder_threshold, hp.unit_cost 
               FROM inventory i 
               JOIN hardware_products hp ON hp.id = i.product_id
           ")->fetchAll(PDO::FETCH_ASSOC);

           // 2. Fetch live Hardware Requests (Safely catching column naming variations)
           $requestsMap = [];
           try {
               // Try looking for 'quantity' first
               $reqStmt = $pdo->query("SELECT product_id, SUM(quantity) as pending_qty FROM hardware_requests WHERE LOWER(status) != 'fulfilled' GROUP BY product_id");
               if ($reqStmt) {
                   foreach ($reqStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                       $requestsMap[$r['product_id']] = (int)$r['pending_qty'];
                   }
               }
           } catch (PDOException $e) {
               try {
                   // Fallback if Mizar named the column 'qty' in the database
                   $reqStmt2 = $pdo->query("SELECT product_id, SUM(qty) as pending_qty FROM hardware_requests WHERE LOWER(status) != 'fulfilled' GROUP BY product_id");
                   if ($reqStmt2) {
                       foreach ($reqStmt2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                           $requestsMap[$r['product_id']] = (int)$r['pending_qty'];
                       }
                   }
               } catch (PDOException $e2) {
                   // If table doesn't exist yet, we just gracefully proceed with 0 requests
               }
           }

           // 3. Build the Ultimate Smart Prompt
           $prompt = "You are an expert IT Procurement AI. Review this current inventory and pending hardware requests:\n";
           foreach ($inventory as $item) {
               $pid = $item['product_id'];
               $pendingReqs = $requestsMap[$pid] ?? 0;
               $prompt .= "- ID: {$pid} | Name: {$item['name']} | In Stock: {$item['quantity_on_hand']} | Pending Requests: {$pendingReqs} | Threshold: {$item['reorder_threshold']} | Cost: {$item['unit_cost']}\n";
           }
           
           $prompt .= "\nDetermine which items critically need to be ordered based on actual employee demand. Calculate the 'Effective Stock' by subtracting 'Pending Requests' from 'In Stock'. An item must be ordered if its 'Effective Stock' falls to or below its 'Threshold'.\n";
           $prompt .= "Return ONLY a valid JSON array of objects representing the items to order. Do not include markdown formatting or backticks. Format exactly like this:\n";
           $prompt .= "[{\"product_id\": 1, \"quantity\": 10, \"justification\": \"With 5 in stock and 3 pending employee requests, effective stock is 2, which is below the threshold of 4. Replenishing 10 units.\"}]";

           $data = [
               "model" => OPENROUTER_MODEL,
               "messages" => [["role" => "user", "content" => $prompt]]
           ];

           $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
           curl_setopt_array($ch, [
               CURLOPT_RETURNTRANSFER => true,
               CURLOPT_POST => true,
               CURLOPT_POSTFIELDS => json_encode($data),
               CURLOPT_HTTPHEADER => [
                   'Authorization: Bearer ' . $openrouter_api_key,
                   'HTTP-Referer: http://localhost',
                   'X-Title: SmartStockroom',
                   'Content-Type: application/json'
               ],
               CURLOPT_TIMEOUT => 45,
               CURLOPT_SSL_VERIFYPEER => false,
               CURLOPT_SSL_VERIFYHOST => false
           ]);

           $response = curl_exec($ch);
           $curlError = curl_error($ch);
           curl_close($ch);

           if ($curlError) {
               $flash = "error:API cURL Error: $curlError";
           } else {
               $result = json_decode($response, true);
               
               if (isset($result['error'])) {
                   $flash = "error:OpenRouter Error: " . ($result['error']['message'] ?? 'Unknown Error');
               } else {
                   $aiText = $result['choices'][0]['message']['content'] ?? '';
                   
                   $start = strpos($aiText, '[');
                   $end = strrpos($aiText, ']');
                   
                   $recommendations = null;
                   if ($start !== false && $end !== false) {
                       $cleanJson = substr($aiText, $start, $end - $start + 1);
                       $recommendations = json_decode($cleanJson, true);
                   }

                   if (is_array($recommendations)) {
                       if (count($recommendations) > 0) {
                           $generated = 0;
                           foreach ($recommendations as $rec) {
                               $pid = (int) ($rec['product_id'] ?? 0);
                               $qty = (int) ($rec['quantity'] ?? 0);
                               $reason = trim($rec['justification'] ?? 'Recommended by AI Inventory Sweep.');
                               
                               if ($pid > 0 && $qty > 0) {
                                   $existing = $pdo->prepare("SELECT po.id FROM purchase_orders po INNER JOIN purchase_order_items poi ON poi.purchase_order_id = po.id WHERE poi.product_id = ? AND po.status IN ('draft', 'pending_approval') LIMIT 1");
                                   $existing->execute([$pid]);
                                   if ($existing->fetch()) continue; 

                                   $prodStmt = $pdo->prepare("SELECT unit_cost FROM hardware_products WHERE id = ?");
                                   $prodStmt->execute([$pid]);
                                   $cost = (float) $prodStmt->fetchColumn();
                                   $total = $qty * $cost;

                                   $pdo->prepare('INSERT INTO purchase_orders (status, triggered_by, ai_reasoning, total_cost, reviewed_by) VALUES (?, ?, ?, ?, ?)')
                                       ->execute(['pending_approval', 'low_stock', $reason, $total, $user['name']]);
                                   $poId = (int) $pdo->lastInsertId();
                                   
                                   $pdo->prepare('INSERT INTO purchase_order_items (purchase_order_id, product_id, quantity, unit_cost) VALUES (?, ?, ?, ?)')
                                       ->execute([$poId, $pid, $qty, $cost]);
                                   $generated++;
                               }
                           }
                           $flash = $generated > 0 ? "success:AI successfully generated {$generated} necessary orders based on current demand." : 'info:AI evaluated the inventory. Items are already pending approval.';
                       } else {
                           $flash = 'info:AI evaluated stock vs. pending requests. No critical orders are needed right now.';
                       }
                   } else {
                       $flash = 'error:AI response format failed. Raw response: ' . htmlspecialchars(substr($aiText, 0, 100));
                   }
               }
           }
       }
   }
}

$statusFilter = $_GET['status'] ?? '';
$where = $statusFilter ? 'WHERE po.status = ?' : '';
$params = $statusFilter ? [$statusFilter] : [];
$ordersStmt = $pdo->prepare("SELECT po.id, po.status, po.triggered_by, po.ai_reasoning, po.total_cost, po.created_at, po.reviewed_at, po.reviewed_by, GROUP_CONCAT(CONCAT(hp.name, ' x', poi.quantity) ORDER BY hp.name SEPARATOR ', ') AS items FROM purchase_orders po LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id LEFT JOIN hardware_products hp ON hp.id = poi.product_id $where GROUP BY po.id, po.status, po.triggered_by, po.ai_reasoning, po.total_cost, po.created_at, po.reviewed_at, po.reviewed_by ORDER BY po.created_at DESC");
$ordersStmt->execute($params);
$orders = $ordersStmt->fetchAll();

$totals = $pdo->query('SELECT status, COUNT(*) AS cnt, SUM(total_cost) AS val FROM purchase_orders GROUP BY status')->fetchAll();
$totMap = []; foreach ($totals as $t) { $totMap[$t['status']] = $t; }

include __DIR__ . '/../includes/header.php';
?>

<?php if ($flash): ?>
 <?php [$ft, $fm] = explode(':', $flash, 2); ?>
 <div class="alert alert-<?= $ft === 'success' ? 'success' : ($ft === 'warning' ? 'warning' : ($ft === 'info' ? 'info' : 'danger')) ?>"><?= h($fm) ?></div>
<?php endif; ?>

<div class="kpi-grid mb-4">
 <?php foreach (['draft'=>['Draft','muted'],'pending_approval'=>['Pending','warning'],'approved'=>['Approved','success'],'rejected'=>['Rejected','danger']] as $s => [$label, $cls]): ?>
 <div class="kpi-card <?= $cls ?>">
   <div class="kpi-label"><?= $label ?></div>
   <div class="kpi-value"><?= $totMap[$s]['cnt'] ?? 0 ?></div>
   <div class="kpi-sub">$<?= number_format($totMap[$s]['val'] ?? 0, 0) ?> total</div>
 </div>
 <?php endforeach; ?>
</div>

<div class="section-header mb-4">
 <div class="section-title">Purchase Orders</div>
 <div class="btn-group">
   <form method="POST" style="display:inline">
     <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
     <input type="hidden" name="action" value="auto_generate">
     <button type="submit" class="btn btn-outline" onclick="this.innerHTML='Evaluating Demand...'; this.style.opacity='0.7';">Auto-Generate</button>
   </form>
   <button class="btn btn-primary" onclick="openModal('createModal')">+ Create PO</button>
 </div>
</div>

<div class="card">
 <div class="flex gap-2 mb-4" style="flex-wrap:wrap">
   <?php foreach ([''=>'All','draft'=>'Draft','pending_approval'=>'Pending','approved'=>'Approved','rejected'=>'Rejected'] as $s => $l): ?>
     <a href="?status=<?= urlencode($s) ?>" class="btn <?= $statusFilter === $s ? 'btn-primary' : 'btn-outline' ?> btn-sm"><?= $l ?></a>
   <?php endforeach; ?>
 </div>

 <div class="table-wrap">
   <table>
     <thead>
       <tr><th>ID</th><th>Items</th><th>Total</th><th>Trigger</th><th>Status</th><th>Reviewer</th><th>Date</th><th>Actions</th></tr>
     </thead>
     <tbody>
     <?php if (empty($orders)): ?>
       <tr><td colspan="8"><div class="empty-state"><div class="empty-state-icon">PO</div><div class="empty-state-text">No purchase orders found.</div></div></td></tr>
     <?php else: ?>
       <?php foreach ($orders as $o): ?>
       <tr>
         <td>#<?= (int) $o['id'] ?></td>
         <td><strong><?= h($o['items'] ?: 'Pending line items') ?></strong></td>
         <td><strong>$<?= number_format((float) $o['total_cost'], 2) ?></strong></td>
         <td><span class="badge badge-info"><?= h(str_replace('_', ' ', $o['triggered_by'])) ?></span></td>
         <td><span class="badge po-status-<?= h($o['status']) ?>"><?= h(ucfirst(str_replace('_', ' ', $o['status']))) ?></span></td>
         <td><?= h($o['reviewed_by'] ?: '-') ?></td>
         <td><?= date('M j, Y', strtotime($o['created_at'])) ?></td>
         <td>
           <div class="flex gap-2">
             <button class="btn btn-outline btn-sm" onclick="showReason(<?= htmlspecialchars(json_encode($o['ai_reasoning']), ENT_QUOTES) ?>)">Details</button>
             <?php if (in_array($o['status'], ['draft', 'pending_approval'], true)): ?>
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                 <button type="submit" class="btn btn-success btn-sm">Approve</button>
               </form>
               <form method="POST" style="display:inline">
                 <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                 <button type="submit" class="btn btn-danger btn-sm">Reject</button>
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

<form method="POST" id="bulk-orders-form" style="display:none">
  <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
  <input type="hidden" name="action" id="bulk-orders-action" value="">
  <div id="bulk-orders-selected"></div>
</form>

<div id="createModal" class="modal-overlay">
 <div class="modal">
   <div class="modal-header"><span class="modal-title">Create Purchase Order</span><button class="modal-close" onclick="closeModal('createModal')">x</button></div>
   <form method="POST">
     <div class="modal-body">
       <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="create">
       <div class="form-group">
         <label class="form-label">Product *</label>
         <select name="product_id" id="po_product_id" class="form-control" onchange="prefillPrice(this.value)" required>
           <option value="">Select product</option>
           <?php foreach ($products as $product): ?>
             <option value="<?= (int) $product['id'] ?>"><?= h($product['name']) ?></option>
           <?php endforeach; ?>
         </select>
       </div>
       <div class="form-grid">
         <div class="form-group"><label class="form-label">Quantity *</label><input type="number" name="quantity" id="po_qty" class="form-control" min="1" required></div>
         <div class="form-group"><label class="form-label">Unit Cost ($) *</label><input type="number" name="unit_cost" id="po_price" class="form-control" step="0.01" min="0" required></div>
       </div>
       <div class="form-group">
         <label class="form-label">Estimated Total</label>
         <div id="po_total" style="font-weight:bold; color:#007bff;">$0.00</div>
       </div>
       <div class="form-group">
         <label class="form-label">Justification / Reason</label>
         <textarea name="reason" id="po_reason" class="form-control" placeholder="Why is this order needed?"></textarea>
         <button type="button" id="btn_ai_reason" class="btn btn-outline btn-sm" style="margin-top:8px; width:100%">✨ Draft Reason with AI</button>
       </div>
     </div>
     <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('createModal')">Cancel</button><button type="submit" class="btn btn-primary">Submit for Approval</button></div>
   </form>
 </div>
</div>

<div id="reasonModal" class="modal-overlay">
 <div class="modal">
   <div class="modal-header"><span class="modal-title">Order Details / Reasoning</span><button class="modal-close" onclick="closeModal('reasonModal')">x</button></div>
   <div class="modal-body"><p id="reason_text" style="font-size:13px;line-height:1.7;color:var(--text)"></p></div>
   <div class="modal-footer"><button class="btn btn-outline" onclick="closeModal('reasonModal')">Close</button></div>
 </div>
</div>

<script>
const productPrices = <?= json_encode(array_map(fn($p) => (float) $p['unit_cost'], array_column($products, null, 'id'))) ?>;

function prefillPrice(productId) { 
    if (productPrices[productId]) { 
        document.getElementById('po_price').value = productPrices[productId]; 
        updateTotal(); 
    } 
}

function updateTotal() { 
    const qty = parseFloat(document.getElementById('po_qty').value) || 0; 
    const price = parseFloat(document.getElementById('po_price').value) || 0; 
    const totalEl = document.getElementById('po_total');
    if (totalEl) {
        totalEl.textContent = '$' + (qty * price).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}); 
    }
}

document.getElementById('po_qty').addEventListener('input', updateTotal);
document.getElementById('po_price').addEventListener('input', updateTotal);

function showReason(reason) { 
    document.getElementById('reason_text').textContent = reason || 'No reason provided.'; 
    openModal('reasonModal'); 
}

// SECURE AI PROXY WRAPPER
document.getElementById('btn_ai_reason').addEventListener('click', async function () {
 const btn = this;
 const productSelect = document.getElementById('po_product_id');
 const productName = productSelect.options[productSelect.selectedIndex]?.text || '';
 const qty = document.getElementById('po_qty').value;
 const reasonField = document.getElementById('po_reason');

 if (!productSelect.value || !qty || qty <= 0) {
   alert('Please select a product and quantity first.');
   return;
 }

 btn.disabled = true;
 btn.textContent = '✨ AI is thinking...';

 try {
   const formData = new FormData();
   formData.append('product_name', productName);
   formData.append('quantity', qty);

   const response = await fetch('?action=ai_reason', {
     method: 'POST',
     body: formData
   });

   const data = await response.json();

   if (data.error) {
     alert('AI Error: ' + data.error);
   } else {
     reasonField.value = data.reason;
   }
 } catch (e) {
   alert('Connection Error: Check your console log.');
 } finally {
   btn.disabled = false;
   btn.textContent = '✨ Draft Reason with AI';
 }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
