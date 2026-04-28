<?php
require_once __DIR__ . '/../includes/auth_check.php';
header('Location: forecast.php');
exit;
require_once __DIR__ . '/../config/db.php';
$pageTitle = 'Product Catalog';
$pdo = getPDO();

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        $flash = 'error:Invalid security token.';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'add' || $action === 'edit') {
            $name = trim($_POST['name'] ?? '');
            $category = trim($_POST['category'] ?? 'Laptop');
            $brand = trim($_POST['brand'] ?? '');
            $model = trim($_POST['model'] ?? '');
            $unitCost = (float) ($_POST['unit_cost'] ?? 0);
            $isCurrentStock = isset($_POST['is_current_stock']) ? 1 : 0;
            $status = $_POST['status'] ?? 'active';
            if (!$name || $unitCost <= 0) {
                $flash = 'error:Name and unit cost are required.';
            } else {
                if ($action === 'add') {
                    $pdo->prepare('INSERT INTO hardware_products (name, category, brand, model, unit_cost, is_current_stock, status) VALUES (?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$name, $category, $brand, $model, $unitCost, $isCurrentStock, $status]);
                    $flash = 'success:Product added.';
                } else {
                    $pdo->prepare('UPDATE hardware_products SET name = ?, category = ?, brand = ?, model = ?, unit_cost = ?, is_current_stock = ?, status = ? WHERE id = ?')
                        ->execute([$name, $category, $brand, $model, $unitCost, $isCurrentStock, $status, (int) ($_POST['id'] ?? 0)]);
                    $flash = 'success:Product updated.';
                }
            }
        } elseif ($action === 'delete') {
            $pdo->prepare('DELETE FROM hardware_products WHERE id = ?')->execute([(int) ($_POST['id'] ?? 0)]);
            $flash = 'success:Product removed.';
        }
    }
}

$products = $pdo->query(
    "SELECT hp.*, i.quantity_on_hand, i.reorder_threshold
     FROM hardware_products hp
     LEFT JOIN inventory i ON i.product_id = hp.id
     ORDER BY hp.category, hp.name"
)->fetchAll();
include __DIR__ . '/../includes/header.php';
?>

<?php if ($flash): ?>
  <?php [$ft, $fm] = explode(':', $flash, 2); ?>
  <div class="alert alert-<?= $ft === 'success' ? 'success' : 'danger' ?>"><?= h($fm) ?></div>
<?php endif; ?>

<div class="section-header mb-4">
  <div class="section-title">Hardware Product Catalog</div>
  <button class="btn btn-primary" onclick="openModal('addProductModal')">+ Add Product</button>
</div>

<div class="card">
  <div class="table-wrap">
    <table>
      <thead>
        <tr><th>Name</th><th>Category</th><th>Brand</th><th>Model</th><th>Unit Cost</th><th>Stock Flag</th><th>Status</th><th>Actions</th></tr>
      </thead>
      <tbody>
      <?php if (empty($products)): ?>
        <tr><td colspan="8"><div class="empty-state"><div class="empty-state-icon">HW</div><div class="empty-state-text">No products found.</div></div></td></tr>
      <?php else: ?>
        <?php foreach ($products as $product): ?>
        <tr>
          <td><strong><?= h($product['name']) ?></strong></td>
          <td><?= h($product['category']) ?></td>
          <td><?= h($product['brand']) ?></td>
          <td><?= h($product['model']) ?></td>
          <td>$<?= number_format((float) $product['unit_cost'], 2) ?></td>
          <td><?= (int) $product['is_current_stock'] ? 'Tracked' : 'Catalog only' ?></td>
          <td><span class="badge badge-info"><?= h(ucfirst($product['status'])) ?></span></td>
          <td>
            <button class="btn btn-outline btn-sm" onclick="openEditProduct(<?= htmlspecialchars(json_encode($product), ENT_QUOTES) ?>)">Edit</button>
            <form method="POST" style="display:inline" onsubmit="return confirm('Delete this product?')">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
              <button type="submit" class="btn btn-danger btn-sm">Remove</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div id="addProductModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-header"><span class="modal-title">Add Product</span><button class="modal-close" onclick="closeModal('addProductModal')">x</button></div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="add">
        <div class="form-grid">
          <div class="form-group"><label class="form-label">Name *</label><input type="text" name="name" class="form-control" required></div>
          <div class="form-group"><label class="form-label">Category</label><input type="text" name="category" class="form-control" value="Laptop"></div>
          <div class="form-group"><label class="form-label">Brand</label><input type="text" name="brand" class="form-control"></div>
          <div class="form-group"><label class="form-label">Model</label><input type="text" name="model" class="form-control"></div>
          <div class="form-group"><label class="form-label">Unit Cost *</label><input type="number" step="0.01" min="0" name="unit_cost" class="form-control" required></div>
          <div class="form-group"><label class="form-label">Status</label><select name="status" class="form-control"><option value="active">Active</option><option value="eval">Eval</option><option value="discontinued">Discontinued</option></select></div>
        </div>
        <div class="form-group"><label><input type="checkbox" name="is_current_stock" value="1" checked> Included in current stock</label></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('addProductModal')">Cancel</button><button type="submit" class="btn btn-primary">Add</button></div>
    </form>
  </div>
</div>

<div id="editProductModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-header"><span class="modal-title">Edit Product</span><button class="modal-close" onclick="closeModal('editProductModal')">x</button></div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="edit"><input type="hidden" name="id" id="ep_id">
        <div class="form-grid">
          <div class="form-group"><label class="form-label">Name *</label><input type="text" name="name" id="ep_name" class="form-control" required></div>
          <div class="form-group"><label class="form-label">Category</label><input type="text" name="category" id="ep_category" class="form-control"></div>
          <div class="form-group"><label class="form-label">Brand</label><input type="text" name="brand" id="ep_brand" class="form-control"></div>
          <div class="form-group"><label class="form-label">Model</label><input type="text" name="model" id="ep_model" class="form-control"></div>
          <div class="form-group"><label class="form-label">Unit Cost *</label><input type="number" step="0.01" min="0" name="unit_cost" id="ep_unit_cost" class="form-control" required></div>
          <div class="form-group"><label class="form-label">Status</label><select name="status" id="ep_status" class="form-control"><option value="active">Active</option><option value="eval">Eval</option><option value="discontinued">Discontinued</option></select></div>
        </div>
        <div class="form-group"><label><input type="checkbox" name="is_current_stock" id="ep_current_stock" value="1"> Included in current stock</label></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('editProductModal')">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
    </form>
  </div>
</div>

<script>
function openEditProduct(item) {
  document.getElementById('ep_id').value = item.id;
  document.getElementById('ep_name').value = item.name;
  document.getElementById('ep_category').value = item.category;
  document.getElementById('ep_brand').value = item.brand;
  document.getElementById('ep_model').value = item.model;
  document.getElementById('ep_unit_cost').value = item.unit_cost;
  document.getElementById('ep_status').value = item.status;
  document.getElementById('ep_current_stock').checked = !!parseInt(item.is_current_stock, 10);
  openModal('editProductModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
