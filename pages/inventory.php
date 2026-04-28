<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';
$pageTitle = 'Stock Inventory';
$pdo = getPDO();
$user = currentUser();

$productOptions = $pdo->query("SELECT id, name, category, unit_cost FROM hardware_products WHERE status <> 'discontinued' ORDER BY name")->fetchAll();
$productMap = [];
foreach ($productOptions as $product) {
    $productMap[$product['id']] = $product;
}

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        $flash = 'error:Invalid security token.';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'add' || $action === 'edit') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            $quantityOnHand = max(0, (int) ($_POST['quantity_on_hand'] ?? 0));
            $reorderThreshold = max(0, (int) ($_POST['reorder_threshold'] ?? 0));
            $reorderQuantity = max(1, (int) ($_POST['reorder_quantity'] ?? 1));
            $warrantyExpiry = trim($_POST['warranty_expiry'] ?? '');
            $lastRestocked = trim($_POST['last_restocked'] ?? '');

            if (!$productId) {
                $flash = 'error:Please choose a product.';
            } else {
                $payload = [
                    $productId,
                    $quantityOnHand,
                    $reorderThreshold,
                    $reorderQuantity,
                    $warrantyExpiry !== '' ? $warrantyExpiry : null,
                    $lastRestocked !== '' ? $lastRestocked : null,
                ];

                if ($action === 'add') {
                    $existing = $pdo->prepare('SELECT id FROM inventory WHERE product_id = ? LIMIT 1');
                    $existing->execute([$productId]);
                    $existingId = $existing->fetchColumn();
                    $purchaseOrderCreated = false;

                    if ($existingId) {
                        $pdo->prepare('UPDATE inventory SET quantity_on_hand = ?, reorder_threshold = ?, reorder_quantity = ?, warranty_expiry = ?, last_restocked = ? WHERE id = ?')
                            ->execute([
                                $quantityOnHand,
                                $reorderThreshold,
                                $reorderQuantity,
                                $warrantyExpiry !== '' ? $warrantyExpiry : null,
                                $lastRestocked !== '' ? $lastRestocked : null,
                                $existingId,
                            ]);
                        $purchaseOrderCreated = syncDraftLowStockPurchaseOrders($pdo, $user['name'], $productId) > 0;
                        $flash = $purchaseOrderCreated
                            ? 'success:Existing inventory row updated and a draft purchase order was added.'
                            : 'success:Existing inventory row updated for that product.';
                    } else {
                        $pdo->prepare('INSERT INTO inventory (product_id, quantity_on_hand, reorder_threshold, reorder_quantity, warranty_expiry, last_restocked) VALUES (?, ?, ?, ?, ?, ?)')->execute($payload);
                        $purchaseOrderCreated = syncDraftLowStockPurchaseOrders($pdo, $user['name'], $productId) > 0;
                        $flash = $purchaseOrderCreated
                            ? 'success:Item added to inventory and a draft purchase order was created.'
                            : 'success:Item added to inventory.';
                    }
                } else {
                    $id = (int) ($_POST['id'] ?? 0);
                    $payload[] = $id;
                    $pdo->prepare('UPDATE inventory SET product_id = ?, quantity_on_hand = ?, reorder_threshold = ?, reorder_quantity = ?, warranty_expiry = ?, last_restocked = ? WHERE id = ?')->execute($payload);
                    $purchaseOrderCreated = false;
                    $purchaseOrderCreated = syncDraftLowStockPurchaseOrders($pdo, $user['name'], $productId) > 0;
                    $flash = $purchaseOrderCreated
                        ? 'success:Inventory updated and a draft purchase order was created.'
                        : 'success:Inventory updated.';
                }
            }
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            $pdo->prepare('DELETE FROM inventory WHERE id = ?')->execute([$id]);
            $flash = 'success:Item removed.';
        }
    }
}

$items = $pdo->query(
    "SELECT i.id,
            i.product_id,
            i.quantity_on_hand,
            i.reorder_threshold,
            i.reorder_quantity,
            i.warranty_expiry,
            i.last_restocked,
            hp.id AS hardware_product_id,
            hp.name AS product_name,
            hp.category,
            hp.brand,
            hp.model,
            hp.unit_cost,
            hp.status,
            hp.is_current_stock
     FROM hardware_products hp
     LEFT JOIN inventory i ON i.product_id = hp.id
     WHERE hp.is_current_stock = 1 OR i.id IS NOT NULL
     ORDER BY hp.category, hp.name"
)->fetchAll();
include __DIR__ . '/../includes/header.php';
?>

<?php if ($flash): ?>
  <?php [$type, $msg] = explode(':', $flash, 2); ?>
  <div class="alert alert-<?= $type === 'success' ? 'success' : 'danger' ?>"><?= h($msg) ?></div>
<?php endif; ?>

<div class="section-header mb-4">
  <div class="section-title">Current Hardware Stock</div>
  <button class="btn btn-primary" onclick="openModal('addModal')">+ Add Item</button>
</div>

<div class="card">
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Product</th><th>Category</th><th>On Hand</th><th>Reorder Threshold</th>
          <th>Reorder Qty</th><th>Unit Cost</th><th>Warranty</th><th>Status</th><th>Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($items)): ?>
        <tr><td colspan="9"><div class="empty-state"><div class="empty-state-icon">DB</div><div class="empty-state-text">No inventory items yet.</div></div></td></tr>
      <?php else: ?>
        <?php foreach ($items as $item):
          $quantityOnHand = (int) ($item['quantity_on_hand'] ?? 0);
          $reorderThreshold = (int) ($item['reorder_threshold'] ?? 0);
          $reorderQuantity = (int) ($item['reorder_quantity'] ?? 0);
          $hasInventoryRow = !empty($item['id']);
          $isLow = $hasInventoryRow && $quantityOnHand <= $reorderThreshold;
          $statusClass = !$hasInventoryRow ? 'warning' : ($isLow ? 'danger' : 'success');
          $statusLabel = !$hasInventoryRow ? 'Not Stocked' : ($isLow ? 'Reorder' : 'Healthy');
        ?>
        <tr>
          <td><strong><?= h($item['product_name']) ?></strong><div class="text-sm text-muted"><?= h($item['brand']) ?> <?= h($item['model']) ?></div></td>
          <td><?= h($item['category']) ?></td>
          <td><?= $quantityOnHand ?></td>
          <td><?= $reorderThreshold ?></td>
          <td><?= $reorderQuantity ?></td>
          <td>$<?= number_format((float) $item['unit_cost'], 2) ?></td>
          <td><?= $item['warranty_expiry'] ? h($item['warranty_expiry']) : '-' ?></td>
          <td><span class="badge badge-<?= $statusClass ?>"><?= $statusLabel ?></span></td>
          <td>
            <button class="btn btn-outline btn-sm" onclick="openEdit(<?= htmlspecialchars(json_encode($item), ENT_QUOTES) ?>)"><?= $hasInventoryRow ? 'Edit' : 'Add Stock' ?></button>
            <?php if ($hasInventoryRow): ?>
            <form method="POST" style="display:inline" onsubmit="return confirmDeleteInventoryItem('<?= h(addslashes($item['product_name'])) ?>')">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <button type="submit" class="btn btn-danger btn-sm">Del</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div id="addModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-header">
      <span class="modal-title">Add Inventory Item</span>
      <button class="modal-close" onclick="closeModal('addModal')">x</button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Product *</label>
            <select name="product_id" class="form-control" required>
              <option value="">Select product</option>
              <?php foreach ($productOptions as $product): ?>
                <option value="<?= (int) $product['id'] ?>"><?= h($product['name']) ?> (<?= h($product['category']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Quantity On Hand *</label>
            <input type="number" name="quantity_on_hand" class="form-control" min="0" required>
          </div>
          <div class="form-group">
            <label class="form-label">Reorder Threshold *</label>
            <input type="number" name="reorder_threshold" class="form-control" min="0" required>
          </div>
          <div class="form-group">
            <label class="form-label">Reorder Quantity *</label>
            <input type="number" name="reorder_quantity" class="form-control" min="1" required>
          </div>
          <div class="form-group">
            <label class="form-label">Warranty Expiry</label>
            <input type="date" name="warranty_expiry" class="form-control">
          </div>
          <div class="form-group">
            <label class="form-label">Last Restocked</label>
            <input type="date" name="last_restocked" class="form-control">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('addModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Add Item</button>
      </div>
    </form>
  </div>
</div>

<div id="editModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-header">
      <span class="modal-title">Edit Inventory Item</span>
      <button class="modal-close" onclick="closeModal('editModal')">x</button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" id="edit_action" value="edit">
        <input type="hidden" name="id" id="edit_id">
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Product *</label>
            <select name="product_id" id="edit_product_id" class="form-control" required>
              <option value="">Select product</option>
              <?php foreach ($productOptions as $product): ?>
                <option value="<?= (int) $product['id'] ?>"><?= h($product['name']) ?> (<?= h($product['category']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Quantity On Hand *</label>
            <input type="number" name="quantity_on_hand" id="edit_quantity_on_hand" class="form-control" min="0" required>
          </div>
          <div class="form-group">
            <label class="form-label">Reorder Threshold *</label>
            <input type="number" name="reorder_threshold" id="edit_reorder_threshold" class="form-control" min="0" required>
          </div>
          <div class="form-group">
            <label class="form-label">Reorder Quantity *</label>
            <input type="number" name="reorder_quantity" id="edit_reorder_quantity" class="form-control" min="1" required>
          </div>
          <div class="form-group">
            <label class="form-label">Warranty Expiry</label>
            <input type="date" name="warranty_expiry" id="edit_warranty_expiry" class="form-control">
          </div>
          <div class="form-group">
            <label class="form-label">Last Restocked</label>
            <input type="date" name="last_restocked" id="edit_last_restocked" class="form-control">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('editModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script>
function confirmDeleteInventoryItem(productName) {
  return confirm('Are you sure you want to delete the inventory row for "' + productName + '"?');
}

function openEdit(item) {
  const hasInventoryRow = !!item.id;
  document.getElementById('edit_action').value = hasInventoryRow ? 'edit' : 'add';
  document.getElementById('edit_id').value = hasInventoryRow ? item.id : '';
  document.getElementById('edit_product_id').value = item.product_id || item.hardware_product_id;
  document.getElementById('edit_quantity_on_hand').value = item.quantity_on_hand || 0;
  document.getElementById('edit_reorder_threshold').value = item.reorder_threshold || 0;
  document.getElementById('edit_reorder_quantity').value = item.reorder_quantity || 1;
  document.getElementById('edit_warranty_expiry').value = item.warranty_expiry || '';
  document.getElementById('edit_last_restocked').value = item.last_restocked || '';
  openModal('editModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
