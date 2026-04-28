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
    'users' => [
        'label' => 'Users',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'name' => ['label' => 'Name', 'type' => 'text', 'required' => true],
            'email' => ['label' => 'Email', 'type' => 'email', 'required' => true],
            'password_hash' => ['label' => 'Password', 'type' => 'password', 'required' => false, 'write_only' => true],
            'avatar_url' => ['label' => 'Avatar URL', 'type' => 'text', 'required' => false],
            'role' => ['label' => 'Role', 'type' => 'select', 'required' => true, 'options' => ['admin' => 'Admin', 'user' => 'User']],
        ],
    ],
    'inventory' => [
        'label' => 'Inventory',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'model' => ['label' => 'Model', 'type' => 'text', 'required' => true],
            'category' => ['label' => 'Category', 'type' => 'text', 'required' => true],
            'total_qty' => ['label' => 'Total Qty', 'type' => 'number', 'required' => true],
            'available_qty' => ['label' => 'Available Qty', 'type' => 'number', 'required' => true],
            'purchase_price' => ['label' => 'Purchase Price', 'type' => 'decimal', 'required' => false],
            'lifecycle_years' => ['label' => 'Lifecycle Years', 'type' => 'number', 'required' => false],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'required' => false],
        ],
    ],
    'hardware_requests' => [
        'label' => 'Hardware Requests',
        'primary_key' => 'id',
        'order_by' => 'requested_at DESC, id DESC',
        'fields' => [
            'task_number' => ['label' => 'Task Number', 'type' => 'text', 'required' => true],
            'laptop_model' => ['label' => 'Laptop Model', 'type' => 'text', 'required' => true],
            'employee_type' => ['label' => 'Employee Type', 'type' => 'select', 'required' => true, 'options' => ['E' => 'Employee', 'C' => 'Contractor']],
            'quantity' => ['label' => 'Quantity', 'type' => 'number', 'required' => true],
            'requested_at' => ['label' => 'Requested At', 'type' => 'datetime-local', 'required' => true],
        ],
    ],
    'market_prices' => [
        'label' => 'Market Prices',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'model' => ['label' => 'Model', 'type' => 'text', 'required' => true],
            'price' => ['label' => 'Price', 'type' => 'decimal', 'required' => true],
            'category' => ['label' => 'Category', 'type' => 'text', 'required' => true],
            'specs' => ['label' => 'Specs', 'type' => 'textarea', 'required' => false],
            'source' => ['label' => 'Source', 'type' => 'text', 'required' => false],
        ],
    ],
    'purchase_orders' => [
        'label' => 'Purchase Orders',
        'primary_key' => 'id',
        'order_by' => 'id DESC',
        'fields' => [
            'model' => ['label' => 'Model', 'type' => 'text', 'required' => true],
            'quantity' => ['label' => 'Quantity', 'type' => 'number', 'required' => true],
            'unit_price' => ['label' => 'Unit Price', 'type' => 'decimal', 'required' => true],
            'reason' => ['label' => 'Reason', 'type' => 'textarea', 'required' => false],
            'trigger_type' => ['label' => 'Trigger Type', 'type' => 'select', 'required' => true, 'options' => ['auto' => 'Auto', 'manual' => 'Manual']],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['draft' => 'Draft', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected']],
            'created_by' => ['label' => 'Created By User ID', 'type' => 'number', 'required' => false],
            'approved_by' => ['label' => 'Approved By User ID', 'type' => 'number', 'required' => false],
        ],
    ],
];

$selectedTable = $_GET['table'] ?? 'users';
if (!isset($tableConfigs[$selectedTable])) {
    $selectedTable = 'users';
}
$selectedConfig = $tableConfigs[$selectedTable];
$primaryKey = $selectedConfig['primary_key'];

function dbViewerValue(array $fieldConfig, array $row, string $field): string
{
    if (!isset($row[$field]) || $row[$field] === null) {
        return '';
    }

    $value = (string) $row[$field];
    if ($fieldConfig['type'] === 'datetime-local' && $value !== '') {
        return date('Y-m-d\TH:i', strtotime($value));
    }

    return $value;
}

function dbViewerNormalizeValue(array $fieldConfig, ?string $rawValue): mixed
{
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
                    $statement = $pdo->prepare("DELETE FROM `{$postTable}` WHERE `{$pk}` = ?");
                    $statement->execute([$id]);
                    header('Location: ' . $basePath . '/pages/database.php?table=' . urlencode($postTable) . '&flash=deleted');
                    exit;
                }

                if ($action === 'create' || $action === 'edit') {
                    $columns = [];
                    $values = [];
                    $assignments = [];

                    foreach ($config['fields'] as $field => $fieldConfig) {
                        $normalized = dbViewerNormalizeValue($fieldConfig, $_POST[$field] ?? null);

                        if (!empty($fieldConfig['write_only']) && $normalized === null && $action === 'edit') {
                            continue;
                        }

                        if ($field === 'password_hash') {
                            if ($normalized === null || $normalized === '') {
                                continue;
                            }
                            $normalized = password_hash((string) $normalized, PASSWORD_BCRYPT, ['cost' => 12]);
                        }

                        $columns[] = $field;
                        $values[] = $normalized;
                        $assignments[] = "`{$field}` = ?";
                    }

                    if ($postTable === 'purchase_orders') {
                        $qtyIndex = array_search('quantity', $columns, true);
                        $priceIndex = array_search('unit_price', $columns, true);
                        if ($qtyIndex !== false && $priceIndex !== false) {
                            $columns[] = 'total_price';
                            $values[] = ((float) $values[$qtyIndex]) * ((float) $values[$priceIndex]);
                            $assignments[] = '`total_price` = ?';
                        }
                    }

                    if ($action === 'create') {
                        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                        $columnSql = implode(', ', array_map(static fn(string $column): string => "`{$column}`", $columns));
                        $statement = $pdo->prepare("INSERT INTO `{$postTable}` ({$columnSql}) VALUES ({$placeholders})");
                        $statement->execute($values);
                        header('Location: ' . $basePath . '/pages/database.php?table=' . urlencode($postTable) . '&flash=created');
                        exit;
                    }

                    $id = (int) ($_POST['id'] ?? 0);
                    $values[] = $id;
                    $statement = $pdo->prepare("UPDATE `{$postTable}` SET " . implode(', ', $assignments) . " WHERE `{$pk}` = ?");
                    $statement->execute($values);
                    header('Location: ' . $basePath . '/pages/database.php?table=' . urlencode($postTable) . '&flash=updated');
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
  <div class="text-sm text-muted">Live CRUD against the Railway tables used by the website.</div>
</div>

<div class="flex gap-2 mb-4" style="flex-wrap:wrap">
  <?php foreach ($tableConfigs as $tableName => $config): ?>
    <a href="?table=<?= urlencode($tableName) ?>" class="btn <?= $selectedTable === $tableName ? 'btn-primary' : 'btn-outline' ?> btn-sm"><?= h($config['label']) ?></a>
  <?php endforeach; ?>
</div>

<div class="two-col">
  <div>
    <div class="card">
      <div class="card-title"><span>âœ</span> <?= $editRow ? 'Edit Record' : 'Create Record' ?>: <?= h($selectedConfig['label']) ?></div>
      <form method="POST">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="table_name" value="<?= h($selectedTable) ?>">
        <input type="hidden" name="action" value="<?= $editRow ? 'edit' : 'create' ?>">
        <?php if ($editRow): ?>
          <input type="hidden" name="id" value="<?= (int) $editRow[$primaryKey] ?>">
        <?php endif; ?>

        <?php foreach ($selectedConfig['fields'] as $field => $fieldConfig): ?>
          <div class="form-group">
            <label class="form-label"><?= h($fieldConfig['label']) ?><?= !empty($fieldConfig['required']) ? ' *' : '' ?></label>
            <?php $value = $editRow ? dbViewerValue($fieldConfig, $editRow, $field) : ''; ?>
            <?php if ($fieldConfig['type'] === 'textarea'): ?>
              <textarea name="<?= h($field) ?>" class="form-control" <?= !empty($fieldConfig['required']) ? 'required' : '' ?>><?= h($value) ?></textarea>
            <?php elseif ($fieldConfig['type'] === 'select'): ?>
              <select name="<?= h($field) ?>" class="form-control" <?= !empty($fieldConfig['required']) ? 'required' : '' ?>>
                <?php if (empty($fieldConfig['required'])): ?><option value="">â€”</option><?php endif; ?>
                <?php foreach ($fieldConfig['options'] as $optionValue => $optionLabel): ?>
                  <option value="<?= h($optionValue) ?>" <?= $value === (string) $optionValue ? 'selected' : '' ?>><?= h($optionLabel) ?></option>
                <?php endforeach; ?>
              </select>
            <?php else: ?>
              <input type="<?= h($fieldConfig['type'] === 'decimal' ? 'number' : $fieldConfig['type']) ?>"
                     name="<?= h($field) ?>"
                     value="<?= h($fieldConfig['type'] === 'password' ? '' : $value) ?>"
                     class="form-control"
                     <?= $fieldConfig['type'] === 'decimal' ? 'step="0.01"' : '' ?>
                     <?= !empty($fieldConfig['required']) && !$editRow ? 'required' : '' ?>>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>

        <div class="form-actions">
          <button type="submit" class="btn btn-primary"><?= $editRow ? 'Save Changes' : 'Create Record' ?></button>
          <?php if ($editRow): ?>
            <a href="?table=<?= urlencode($selectedTable) ?>" class="btn btn-outline">Cancel</a>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>

  <div>
    <div class="card">
      <div class="section-header">
        <div class="card-title" style="margin-bottom:0"><span>ðŸ—‚</span> <?= h($selectedConfig['label']) ?> Records</div>
        <div class="text-sm text-muted"><?= count($rows) ?> rows shown</div>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <?php if (!empty($rows)): ?>
                <?php foreach (array_keys($rows[0]) as $column): ?>
                  <th><?= h($column) ?></th>
                <?php endforeach; ?>
              <?php else: ?>
                <?php foreach (array_keys($selectedConfig['fields']) as $column): ?>
                  <th><?= h($column) ?></th>
                <?php endforeach; ?>
                <th><?= h($primaryKey) ?></th>
              <?php endif; ?>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php if (empty($rows)): ?>
            <tr>
              <td colspan="99">
                <div class="empty-state">
                  <div class="empty-state-icon">ðŸ—ƒ</div>
                  <div class="empty-state-text">No rows found in <?= h($selectedConfig['label']) ?>.</div>
                </div>
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($rows as $row): ?>
              <tr>
                <?php foreach ($row as $column => $value): ?>
                  <td style="max-width:220px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                    <?php $display = ($column === 'password_hash' && $value) ? '••••••••' : (string) $value; ?>
                    <?= h($display) ?>
                  </td>
                <?php endforeach; ?>
                <td>
                  <div class="btn-group">
                    <a href="?table=<?= urlencode($selectedTable) ?>&edit=<?= (int) $row[$primaryKey] ?>" class="btn btn-outline btn-sm">Edit</a>
                    <form method="POST" style="display:inline" onsubmit="return confirm('Delete this record?')">
                      <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                      <input type="hidden" name="table_name" value="<?= h($selectedTable) ?>">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int) $row[$primaryKey] ?>">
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
