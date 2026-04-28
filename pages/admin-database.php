<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';

$pageTitle = 'Database Viewer';
$pdo = getPDO();
$user = currentUser();
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'], 2), '/');

if (($user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    include __DIR__ . '/../includes/header.php';
    ?>
    <div class="alert alert-danger">Only administrators can access the database viewer.</div>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

$tableConfigs = [
    'employee_types' => [
        'label' => 'Employee Types',
        'primary_key' => 'id',
        'order_by' => 'id ASC',
        'fields' => [
            'code' => ['label' => 'Code', 'type' => 'text', 'required' => true],
            'label' => ['label' => 'Label', 'type' => 'text', 'required' => true],
        ],
    ],
    'hardware_products' => [
        'label' => 'Hardware Products',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'name' => ['label' => 'Name', 'type' => 'text', 'required' => true],
            'category' => ['label' => 'Category', 'type' => 'text', 'required' => true],
            'brand' => ['label' => 'Brand', 'type' => 'text', 'required' => false],
            'model' => ['label' => 'Model', 'type' => 'text', 'required' => false],
            'unit_cost' => ['label' => 'Unit Cost', 'type' => 'decimal', 'required' => true],
            'is_current_stock' => ['label' => 'Current Stock Flag', 'type' => 'select', 'required' => true, 'options' => ['1' => 'Yes', '0' => 'No']],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['active' => 'Active', 'eval' => 'Eval', 'discontinued' => 'Discontinued']],
        ],
    ],
    'hardware_requests' => [
        'label' => 'Hardware Requests',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'task_number' => ['label' => 'Task Number', 'type' => 'text', 'required' => true],
            'product_id' => ['label' => 'Product ID', 'type' => 'number', 'required' => true],
            'employee_type' => ['label' => 'Employee Type', 'type' => 'select', 'required' => true, 'options' => ['E' => 'Employee', 'C' => 'Contractor']],
            'quantity_requested' => ['label' => 'Quantity Requested', 'type' => 'number', 'required' => true],
            'request_date' => ['label' => 'Request Date', 'type' => 'datetime-local', 'required' => true],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['under_review' => 'Under Review', 'approved' => 'Approved', 'denied' => 'Denied']],
            'request_description' => ['label' => 'Request Description', 'type' => 'textarea', 'required' => false],
            'urgency_level' => ['label' => 'Urgency', 'type' => 'select', 'required' => true, 'options' => ['low' => 'Low', 'standard' => 'Standard', 'high' => 'High', 'critical' => 'Critical']],
            'ai_feasibility_status' => ['label' => 'AI Review Status', 'type' => 'select', 'required' => true, 'options' => ['under_review' => 'Under Review', 'approved' => 'Approved']],
            'ai_feasibility_reason' => ['label' => 'AI Feasibility Reason', 'type' => 'textarea', 'required' => false],
            'fulfilled_at' => ['label' => 'Fulfilled At', 'type' => 'datetime-local', 'required' => false],
        ],
    ],
    'inventory' => [
        'label' => 'Inventory',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'product_id' => ['label' => 'Product ID', 'type' => 'number', 'required' => true],
            'quantity_on_hand' => ['label' => 'Quantity On Hand', 'type' => 'number', 'required' => true],
            'reorder_threshold' => ['label' => 'Reorder Threshold', 'type' => 'number', 'required' => true],
            'reorder_quantity' => ['label' => 'Reorder Quantity', 'type' => 'number', 'required' => true],
            'warranty_expiry' => ['label' => 'Warranty Expiry', 'type' => 'date', 'required' => false],
            'last_restocked' => ['label' => 'Last Restocked', 'type' => 'date', 'required' => false],
        ],
    ],
    'purchase_orders' => [
        'label' => 'Purchase Orders',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['draft' => 'Draft', 'pending_approval' => 'Pending Approval', 'approved' => 'Approved', 'rejected' => 'Rejected']],
            'triggered_by' => ['label' => 'Triggered By', 'type' => 'select', 'required' => true, 'options' => ['low_stock' => 'Low Stock', 'warranty_expiry' => 'Warranty Expiry', 'demand_forecast' => 'Demand Forecast', 'manual' => 'Manual']],
            'ai_reasoning' => ['label' => 'Trigger Description / AI Reasoning', 'type' => 'textarea', 'required' => false],
            'total_cost' => ['label' => 'Total Cost', 'type' => 'decimal', 'required' => true],
            'reviewed_at' => ['label' => 'Reviewed At', 'type' => 'datetime-local', 'required' => false],
            'reviewed_by' => ['label' => 'Reviewed By', 'type' => 'text', 'required' => false],
        ],
    ],
    'purchase_order_items' => [
        'label' => 'Purchase Order Items',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'purchase_order_id' => ['label' => 'Purchase Order ID', 'type' => 'number', 'required' => true],
            'product_id' => ['label' => 'Product ID', 'type' => 'number', 'required' => true],
            'quantity' => ['label' => 'Quantity', 'type' => 'number', 'required' => true],
            'unit_cost' => ['label' => 'Unit Cost', 'type' => 'decimal', 'required' => true],
            'line_total' => ['label' => 'Line Total', 'type' => 'decimal', 'required' => true],
        ],
    ],
];

$selectedTable = $_GET['table'] ?? 'hardware_products';
if (!isset($tableConfigs[$selectedTable])) {
    $selectedTable = 'hardware_products';
}
$selectedConfig = $tableConfigs[$selectedTable];
$primaryKey = $selectedConfig['primary_key'];

function adminDbValue(array $fieldConfig, array $row, string $field): string {
    if (!isset($row[$field]) || $row[$field] === null) {
        return '';
    }
    $value = (string) $row[$field];
    if ($fieldConfig['type'] === 'datetime-local' && $value !== '') {
        return date('Y-m-d\TH:i', strtotime($value));
    }
    return $value;
}

function adminDbNormalize(array $fieldConfig, ?string $rawValue): mixed {
    $value = trim((string) ($rawValue ?? ''));
    if ($value === '' && empty($fieldConfig['required'])) {
        return null;
    }
    return match ($fieldConfig['type']) {
        'number' => (int) $value,
        'decimal' => (float) $value,
        'datetime-local' => $value !== '' ? date('Y-m-d H:i:s', strtotime($value)) : null,
        default => $value,
    };
}

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf'] ?? '')) {
        $flash = 'error:Invalid security token.';
    } else {
        $postTable = $_POST['table_name'] ?? $selectedTable;
        if (!isset($tableConfigs[$postTable])) {
            $flash = 'error:Unknown table.';
        } else {
            $config = $tableConfigs[$postTable];
            $pk = $config['primary_key'];
            $action = $_POST['action'] ?? '';
            try {
                if ($action === 'delete') {
                    $id = (int) ($_POST['id'] ?? 0);
                    $pdo->prepare("DELETE FROM `{$postTable}` WHERE `{$pk}` = ?")->execute([$id]);
                    header('Location: ' . $basePath . '/pages/admin-database.php?table=' . urlencode($postTable) . '&flash=deleted');
                    exit;
                }
                if ($action === 'create' || $action === 'edit') {
                    $columns = [];
                    $values = [];
                    $assignments = [];
                    foreach ($config['fields'] as $field => $fieldConfig) {
                        $normalized = adminDbNormalize($fieldConfig, $_POST[$field] ?? null);
                        $columns[] = $field;
                        $values[] = $normalized;
                        $assignments[] = "`{$field}` = ?";
                    }
                    if ($action === 'create') {
                        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                        $columnSql = implode(', ', array_map(static fn(string $column): string => "`{$column}`", $columns));
                        $statement = $pdo->prepare("INSERT INTO `{$postTable}` ({$columnSql}) VALUES ({$placeholders})");
                        $statement->execute($values);
                        header('Location: ' . $basePath . '/pages/admin-database.php?table=' . urlencode($postTable) . '&flash=created');
                        exit;
                    }
                    $id = (int) ($_POST['id'] ?? 0);
                    $values[] = $id;
                    $statement = $pdo->prepare("UPDATE `{$postTable}` SET " . implode(', ', $assignments) . " WHERE `{$pk}` = ?");
                    $statement->execute($values);
                    header('Location: ' . $basePath . '/pages/admin-database.php?table=' . urlencode($postTable) . '&flash=updated');
                    exit;
                }
            } catch (Throwable $exception) {
                $flash = 'error:' . $exception->getMessage();
            }
        }
    }
}

if (isset($_GET['flash']) && $flash === '') {
    $flash = match ($_GET['flash']) {
        'created' => 'success:Record created.',
        'updated' => 'success:Record updated.',
        'deleted' => 'success:Record deleted.',
        default => '',
    };
}

$rows = $pdo->query("SELECT * FROM `{$selectedTable}` ORDER BY {$selectedConfig['order_by']} LIMIT 200")->fetchAll();
$editRow = null;
if (isset($_GET['edit'])) {
    $editId = (int) $_GET['edit'];
    $statement = $pdo->prepare("SELECT * FROM `{$selectedTable}` WHERE `{$primaryKey}` = ?");
    $statement->execute([$editId]);
    $editRow = $statement->fetch() ?: null;
}

include __DIR__ . '/../includes/header.php';
?>

<?php if ($flash): ?>
  <?php [$type, $message] = explode(':', $flash, 2); ?>
  <div class="alert alert-<?= $type === 'success' ? 'success' : 'danger' ?>"><?= h($message) ?></div>
<?php endif; ?>

<div class="section-header mb-4">
  <div class="section-title">Railway Database Viewer</div>
  <div class="text-sm text-muted">Live create, edit, and delete access for the active Railway tables.</div>
</div>

<div class="flex gap-2 mb-4" style="flex-wrap:wrap">
  <?php foreach ($tableConfigs as $tableName => $config): ?>
    <a href="?table=<?= urlencode($tableName) ?>" class="btn <?= $selectedTable === $tableName ? 'btn-primary' : 'btn-outline' ?> btn-sm"><?= h($config['label']) ?></a>
  <?php endforeach; ?>
</div>

<div class="two-col">
  <div>
    <div class="card">
      <div class="card-title"><?= $editRow ? 'Edit Record' : 'Create Record' ?>: <?= h($selectedConfig['label']) ?></div>
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="table_name" value="<?= h($selectedTable) ?>">
        <input type="hidden" name="action" value="<?= $editRow ? 'edit' : 'create' ?>">
        <?php if ($editRow): ?><input type="hidden" name="id" value="<?= (int) $editRow[$primaryKey] ?>"><?php endif; ?>

        <?php foreach ($selectedConfig['fields'] as $field => $fieldConfig): ?>
          <div class="form-group">
            <label class="form-label"><?= h($fieldConfig['label']) ?><?= !empty($fieldConfig['required']) ? ' *' : '' ?></label>
            <?php $value = $editRow ? adminDbValue($fieldConfig, $editRow, $field) : ''; ?>
            <?php if ($fieldConfig['type'] === 'textarea'): ?>
              <textarea name="<?= h($field) ?>" class="form-control" <?= !empty($fieldConfig['required']) ? 'required' : '' ?>><?= h($value) ?></textarea>
            <?php elseif ($fieldConfig['type'] === 'select'): ?>
              <select name="<?= h($field) ?>" class="form-control" <?= !empty($fieldConfig['required']) ? 'required' : '' ?>>
                <?php foreach ($fieldConfig['options'] as $optionValue => $optionLabel): ?>
                  <option value="<?= h($optionValue) ?>" <?= $value === (string) $optionValue ? 'selected' : '' ?>><?= h($optionLabel) ?></option>
                <?php endforeach; ?>
              </select>
            <?php else: ?>
              <input type="<?= h($fieldConfig['type'] === 'decimal' ? 'number' : $fieldConfig['type']) ?>" name="<?= h($field) ?>" value="<?= h($value) ?>" class="form-control" <?= $fieldConfig['type'] === 'decimal' ? 'step="0.01"' : '' ?> <?= !empty($fieldConfig['required']) ? 'required' : '' ?>>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>

        <div class="form-actions">
          <button type="submit" class="btn btn-primary"><?= $editRow ? 'Save Changes' : 'Create Record' ?></button>
          <?php if ($editRow): ?><a href="?table=<?= urlencode($selectedTable) ?>" class="btn btn-outline">Cancel</a><?php endif; ?>
        </div>
      </form>
    </div>
  </div>

  <div>
    <div class="card">
      <div class="section-header">
        <div class="card-title" style="margin-bottom:0"><?= h($selectedConfig['label']) ?> Records</div>
        <div class="text-sm text-muted"><?= count($rows) ?> rows shown</div>
      </div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <?php if (!empty($rows)): ?>
                <?php foreach (array_keys($rows[0]) as $column): ?><th><?= h($column) ?></th><?php endforeach; ?>
              <?php endif; ?>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php if (empty($rows)): ?>
            <tr><td colspan="99"><div class="empty-state"><div class="empty-state-icon">DB</div><div class="empty-state-text">No rows found.</div></div></td></tr>
          <?php else: ?>
            <?php foreach ($rows as $row): ?>
              <tr>
                <?php foreach ($row as $value): ?><td style="max-width:220px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= h((string) $value) ?></td><?php endforeach; ?>
                <td>
                  <div class="btn-group">
                    <a href="?table=<?= urlencode($selectedTable) ?>&edit=<?= (int) $row[$primaryKey] ?>" class="btn btn-outline btn-sm">Edit</a>
                    <form method="POST" style="display:inline" onsubmit="return confirm('Delete this record?')">
                      <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="table_name" value="<?= h($selectedTable) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $row[$primaryKey] ?>">
                      <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
