<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/config/db.php';
$pageTitle = 'Dashboard';
$pdo = getPDO();

$totalRequests = (int) $pdo->query('SELECT COUNT(*) FROM hardware_requests')->fetchColumn();
$totalValue = (float) ($pdo->query(
    'SELECT COALESCE(SUM(hp.unit_cost * i.quantity_on_hand), 0)
     FROM inventory i
     INNER JOIN hardware_products hp ON hp.id = i.product_id'
)->fetchColumn() ?? 0);
$pendingOrders = (int) $pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE status IN ('draft','pending_approval')")->fetchColumn();
$lowStock = (int) $pdo->query('SELECT COUNT(*) FROM inventory WHERE quantity_on_hand <= reorder_threshold')->fetchColumn();

$recentRequests = $pdo->query(
    "SELECT hr.task_number,
            hp.name AS product_name,
            hr.employee_type,
            hr.quantity_requested,
            hr.request_date
     FROM hardware_requests hr
     LEFT JOIN hardware_products hp ON hp.id = hr.product_id
     ORDER BY hr.request_date DESC
     LIMIT 10"
)->fetchAll();

$byModel = $pdo->query(
    "SELECT COALESCE(hp.name, CONCAT('Product #', hr.product_id)) AS product_name,
            SUM(hr.quantity_requested) AS cnt
     FROM hardware_requests hr
     LEFT JOIN hardware_products hp ON hp.id = hr.product_id
     GROUP BY hr.product_id, hp.name
     ORDER BY cnt DESC"
)->fetchAll();

$byDay = $pdo->query(
    "SELECT DATE(request_date) AS day,
            SUM(quantity_requested) AS cnt
     FROM hardware_requests
     WHERE request_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
     GROUP BY day
     ORDER BY day"
)->fetchAll();

$alertOrders = $pdo->query(
    "SELECT po.id,
            po.status,
            po.triggered_by,
            po.total_cost,
            GROUP_CONCAT(CONCAT(hp.name, ' x', poi.quantity) ORDER BY hp.name SEPARATOR ', ') AS items
     FROM purchase_orders po
     LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id
     LEFT JOIN hardware_products hp ON hp.id = poi.product_id
     WHERE po.status IN ('draft', 'pending_approval')
     GROUP BY po.id, po.status, po.triggered_by, po.total_cost, po.created_at
     ORDER BY po.created_at DESC
     LIMIT 3"
)->fetchAll();

$inventory = $pdo->query(
    "SELECT hp.name AS model,
            i.quantity_on_hand,
            i.reorder_threshold,
            i.reorder_quantity
     FROM inventory i
     INNER JOIN hardware_products hp ON hp.id = i.product_id
     ORDER BY hp.name"
)->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<?php if (!empty($alertOrders)): ?>
<div class="mb-4">
  <?php foreach ($alertOrders as $o): ?>
  <div class="alert-bar">
    <span>!</span>
    <strong><?= h($o['triggered_by'] === 'manual' ? 'PO:' : 'Auto-Alert:') ?></strong>
    <?= h($o['items'] ?: 'Pending line items') ?> - $<?= number_format((float) $o['total_cost'], 2) ?>
    <a href="pages/orders.php" style="margin-left:auto;font-weight:700">Review -></a>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="kpi-grid">
  <div class="kpi-card accent">
    <div class="kpi-label">Total HW Requests</div>
    <div class="kpi-value"><?= number_format($totalRequests) ?></div>
    <div class="kpi-sub">Live Railway request volume</div>
  </div>
  <div class="kpi-card success">
    <div class="kpi-label">Inventory Value</div>
    <div class="kpi-value">$<?= number_format($totalValue / 1000, 0) ?>K</div>
    <div class="kpi-sub">Current stock on hand</div>
  </div>
  <div class="kpi-card warning">
    <div class="kpi-label">Pending Orders</div>
    <div class="kpi-value"><?= $pendingOrders ?></div>
    <div class="kpi-sub">Awaiting approval</div>
  </div>
  <div class="kpi-card <?= $lowStock > 0 ? 'danger' : 'success' ?>">
    <div class="kpi-label">Low Stock Alerts</div>
    <div class="kpi-value"><?= $lowStock ?></div>
    <div class="kpi-sub"><?= $lowStock > 0 ? 'At or below reorder threshold' : 'All products above threshold' ?></div>
  </div>
</div>

<div class="charts-grid">
  <div class="card">
    <div class="card-title"><span>📈</span> Daily Request Volume (Last 30 Days)</div>
    <div class="chart-container">
      <canvas id="dailyChart"></canvas>
    </div>
  </div>
  <div class="card">
    <div class="card-title"><span>🍩</span> Requests by Product</div>
    <div class="chart-container">
      <canvas id="modelChart"></canvas>
    </div>
  </div>
</div>

<div class="two-col">
  <div class="card">
    <div class="section-header">
      <div class="card-title" style="margin-bottom:0"><span>📋</span> Recent Requests</div>
      <a href="pages/requests.php" class="btn btn-outline btn-sm">View All</a>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>Task #</th><th>Product</th><th>Type</th><th>Date</th></tr>
        </thead>
        <tbody>
        <?php foreach ($recentRequests as $r): ?>
          <tr>
            <td style="font-size:11px;color:var(--muted)"><?= h($r['task_number']) ?></td>
            <td><?= h($r['product_name'] ?: 'Unknown Product') ?></td>
            <td><span class="tag tag-<?= strtolower($r['employee_type']) ?>"><?= $r['employee_type'] === 'E' ? 'Employee' : 'Contractor' ?></span></td>
            <td style="color:var(--muted);font-size:12px"><?= date('M j', strtotime($r['request_date'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="section-header">
      <div class="card-title" style="margin-bottom:0"><span>🗄</span> Stock Levels</div>
      <a href="pages/inventory.php" class="btn btn-outline btn-sm">Manage</a>
    </div>
    <?php foreach ($inventory as $item): ?>
    <?php
      $safeLevel = max(1, (int) $item['reorder_quantity']);
      $pct = min(100, round(((int) $item['quantity_on_hand'] / $safeLevel) * 100));
      $isLow = (int) $item['quantity_on_hand'] <= (int) $item['reorder_threshold'];
    ?>
    <div style="margin-bottom:14px">
      <div class="flex justify-between items-center" style="margin-bottom:4px">
        <span style="font-size:13px;font-weight:600"><?= h($item['model']) ?></span>
        <span style="font-size:12px;color:<?= $isLow ? 'var(--danger)' : 'var(--success)' ?>">
          <?= (int) $item['quantity_on_hand'] ?> on hand
        </span>
      </div>
      <div class="comparison-bar-bg">
        <div class="comparison-bar-fill" style="width:<?= $pct ?>%;background:<?= $isLow ? 'var(--danger)' : 'var(--success)' ?>"></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
const dailyData = <?= json_encode(array_values($byDay)) ?>;
const modelData = <?= json_encode(array_values($byModel)) ?>;

new Chart(document.getElementById('dailyChart'), {
  type: 'bar',
  data: {
    labels: dailyData.map(d => d.day.slice(5)),
    datasets: [{
      label: 'Requests',
      data: dailyData.map(d => +d.cnt),
      backgroundColor: 'rgba(0,87,217,0.6)',
      borderColor: '#0057D9',
      borderWidth: 1,
      borderRadius: 4,
    }]
  },
  options: { ...Chart_defaults, plugins: { ...Chart_defaults.plugins, legend: { display: false } } }
});

new Chart(document.getElementById('modelChart'), {
  type: 'doughnut',
  data: {
    labels: modelData.map(d => d.product_name),
    datasets: [{
      data: modelData.map(d => +d.cnt),
      backgroundColor: ['#0057D9','#3fb950','#d29922','#58a6ff','#f85149'],
      borderColor: '#1c2128',
      borderWidth: 3,
    }]
  },
  options: {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
      legend: { position: 'bottom', labels: { color: '#7d8590', font: { size: 11 }, padding: 14 } },
      tooltip: Chart_defaults.plugins.tooltip,
    }
  }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
