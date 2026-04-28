<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';
$pageTitle = 'Demand Forecast';
$pdo = getPDO();

$weeklyByProduct = $pdo->query(
    "SELECT hp.name AS product_name,
            YEARWEEK(hr.request_date, 1) AS yw,
            MIN(DATE(hr.request_date)) AS week_start,
            SUM(hr.quantity_requested) AS cnt
     FROM hardware_requests hr
     LEFT JOIN hardware_products hp ON hp.id = hr.product_id
     GROUP BY hr.product_id, hp.name, yw
     ORDER BY product_name, yw"
)->fetchAll();

$weeks = [];
$productWeekData = [];
foreach ($weeklyByProduct as $r) {
    $weeks[$r['yw']] = $r['week_start'];
    $productWeekData[$r['product_name'] ?: 'Unknown Product'][$r['yw']] = $r['cnt'];
}
ksort($weeks);
$weekKeys = array_keys($weeks);
$weekLabels = array_values($weeks);
$allProducts = array_keys($productWeekData);

$dailyAll = $pdo->query(
    "SELECT DATE(request_date) AS day, SUM(quantity_requested) AS cnt FROM hardware_requests GROUP BY day ORDER BY day"
)->fetchAll();

function forecastAverage(array $data, int $window = 3): float {
    if (empty($data)) {
        return 0;
    }
    $slice = array_slice($data, -$window);
    return array_sum($slice) / count($slice);
}

$forecastStats = [];
foreach ($allProducts as $product) {
    $weekCounts = [];
    foreach ($weekKeys as $wk) {
        $weekCounts[] = $productWeekData[$product][$wk] ?? 0;
    }
    $n = count($weekCounts);
    $recentAvg = forecastAverage($weekCounts, 3);
    $overallAvg = $n > 0 ? array_sum($weekCounts) / $n : 0;
    $trend = $overallAvg > 0 ? (($recentAvg - $overallAvg) / $overallAvg) * 100 : 0;
    $forecastWk = (int) round($recentAvg * 1.05);
    $forecastStats[$product] = [
        'recent_avg' => round($recentAvg, 1),
        'trend_pct' => round($trend, 1),
        'forecast_wk' => $forecastWk,
        'forecast_mo' => $forecastWk * 4,
    ];
}

$peakDay = $pdo->query(
    "SELECT DATE(request_date) AS day, SUM(quantity_requested) AS cnt FROM hardware_requests GROUP BY day ORDER BY cnt DESC LIMIT 1"
)->fetch();

$employeeVsContractor = $pdo->query(
    "SELECT employee_type, SUM(quantity_requested) AS cnt FROM hardware_requests GROUP BY employee_type"
)->fetchAll();

// Build forecast week data for chart
$forecastChartData = [];
foreach ($forecastStats as $product => $stat) {
    $w1 = $stat['forecast_wk'];
    $w2 = (int) round($w1 * (1 + $stat['trend_pct'] / 100 * 0.25));
    $w3 = (int) round($w2 * (1 + $stat['trend_pct'] / 100 * 0.25));
    $w4 = (int) round($w3 * (1 + $stat['trend_pct'] / 100 * 0.25));
    $forecastChartData[$product] = [$w1, $w2, $w3, $w4];
}

$colors = ['#0057D9','#3fb950','#d29922','#58a6ff','#f85149','#a371f7'];
include __DIR__ . '/../includes/header.php';
?>

<div class="alert alert-info mb-4" style="font-size:12px">
  <strong>Forecast:</strong> Demand predictions are based on recent request history using a 3-week moving average with light trend adjustment.
</div>

<div class="kpi-grid mb-4">
  <?php foreach ($forecastStats as $product => $stat): ?>
  <div class="kpi-card <?= $stat['trend_pct'] > 10 ? 'warning' : ($stat['trend_pct'] < -10 ? 'danger' : 'accent') ?>">
    <div class="kpi-label"><?= h($product) ?></div>
    <div class="kpi-value"><?= $stat['forecast_wk'] ?><span style="font-size:14px;font-weight:400">/wk</span></div>
    <div class="kpi-sub">
      ~<?= $stat['forecast_mo'] ?>/mo forecast
      <span class="<?= $stat['trend_pct'] > 0 ? 'trend-up' : ($stat['trend_pct'] < 0 ? 'trend-down' : 'trend-flat') ?>">
        <?= $stat['trend_pct'] > 0 ? 'up' : ($stat['trend_pct'] < 0 ? 'down' : 'flat') ?>
        <?= abs($stat['trend_pct']) ?>%
      </span>
    </div>
  </div>
  <?php endforeach; ?>

  <?php if ($peakDay): ?>
  <div class="kpi-card danger">
    <div class="kpi-label">Peak Demand Day</div>
    <div class="kpi-value"><?= $peakDay['cnt'] ?></div>
    <div class="kpi-sub">Requests on <?= date('M j, Y', strtotime($peakDay['day'])) ?></div>
  </div>
  <?php endif; ?>
</div>

<div class="card mb-4">
  <div class="card-title"><span>Trend</span> Weekly Demand Trend by Product</div>
  <div class="chart-container" style="height:280px">
    <canvas id="weeklyChart"></canvas>
  </div>
</div>

<div class="two-col mb-4">
  <div class="card">
    <div class="card-title"><span>Daily</span> Daily Volume (All Products)</div>
    <div class="chart-container" style="height:220px">
      <canvas id="dailyChart"></canvas>
    </div>
  </div>
  <div class="card">
    <div class="card-title"><span>Split</span> Employee vs Contractor Split</div>
    <div class="chart-container" style="height:220px">
      <canvas id="empChart"></canvas>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-title"><span>Plan</span> 4-Week Demand Forecast</div>
  <div class="chart-container" style="height:260px;margin-bottom:16px">
    <canvas id="forecastChart"></canvas>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr><th>Product</th><th>Recent Avg</th><th>Trend</th><th>Wk 1</th><th>Wk 2</th><th>Wk 3</th><th>Wk 4</th><th>Monthly Total</th></tr>
      </thead>
      <tbody>
      <?php foreach ($forecastStats as $product => $stat):
        $w1 = $stat['forecast_wk'];
        $w2 = (int) round($w1 * (1 + $stat['trend_pct'] / 100 * 0.25));
        $w3 = (int) round($w2 * (1 + $stat['trend_pct'] / 100 * 0.25));
        $w4 = (int) round($w3 * (1 + $stat['trend_pct'] / 100 * 0.25));
        $mo = $w1 + $w2 + $w3 + $w4;
      ?>
      <tr>
        <td><strong><?= h($product) ?></strong></td>
        <td><?= $stat['recent_avg'] ?>/wk</td>
        <td><?= $stat['trend_pct'] > 0 ? '+' : '' ?><?= $stat['trend_pct'] ?>%</td>
        <td><?= $w1 ?></td><td><?= $w2 ?></td><td><?= $w3 ?></td><td><?= $w4 ?></td><td><strong><?= $mo ?></strong></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>


<script>
// Chart options defined locally — main.js loads after inline scripts so Chart_defaults isn't available here
const chartOpts = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { labels: { color: '#7d8590', font: { size: 11 } } },
    tooltip: {
      backgroundColor: '#1c2128',
      borderColor: '#30363d',
      borderWidth: 1,
      titleColor: '#e6edf3',
      bodyColor: '#7d8590',
    }
  },
  scales: {
    x: { ticks: { color: '#7d8590', font: { size: 10 } }, grid: { color: '#21262d' } },
    y: { ticks: { color: '#7d8590', font: { size: 10 } }, grid: { color: '#21262d' } }
  }
};

const weekLabels = <?= json_encode(array_map(fn($d) => date('M j', strtotime($d)), $weekLabels)) ?>;
const weekKeys = <?= json_encode($weekKeys) ?>;
const products = <?= json_encode($allProducts) ?>;
const productData = <?= json_encode($productWeekData) ?>;
const palette = <?= json_encode($colors) ?>;

// Weekly demand trend by product
const weeklyDatasets = products.map((p, i) => ({
  label: p,
  data: weekKeys.map(wk => productData[p]?.[wk] ?? 0),
  borderColor: palette[i % palette.length],
  backgroundColor: palette[i % palette.length] + '22',
  tension: 0.4,
  fill: true,
  pointRadius: 3,
}));

new Chart(document.getElementById('weeklyChart'), {
  type: 'line',
  data: { labels: weekLabels, datasets: weeklyDatasets },
  options: chartOpts
});

// Daily volume bar chart
const dailyData = <?= json_encode(array_values($dailyAll)) ?>;
new Chart(document.getElementById('dailyChart'), {
  type: 'bar',
  data: {
    labels: dailyData.map(d => d.day.slice(5)),
    datasets: [{
      data: dailyData.map(d => +d.cnt),
      backgroundColor: 'rgba(0,87,217,0.5)',
      borderColor: '#0057D9',
      borderWidth: 1,
      borderRadius: 2,
    }]
  },
  options: { ...chartOpts, plugins: { ...chartOpts.plugins, legend: { display: false } } }
});

// Employee vs contractor pie chart
const empData = <?= json_encode(array_values($employeeVsContractor)) ?>;
new Chart(document.getElementById('empChart'), {
  type: 'pie',
  data: {
    labels: empData.map(d => d.employee_type === 'E' ? 'Employee' : 'Contractor'),
    datasets: [{
      data: empData.map(d => +d.cnt),
      backgroundColor: ['#58a6ff','#d29922'],
      borderColor: '#1c2128',
      borderWidth: 3,
    }]
  },
  options: {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
      legend: { position: 'bottom', labels: { color: '#7d8590', font: { size: 11 } } },
      tooltip: chartOpts.plugins.tooltip,
    }
  }
});

// 4-week demand forecast grouped bar chart
const forecastProducts = <?= json_encode(array_keys($forecastChartData)) ?>;
const forecastData = <?= json_encode($forecastChartData) ?>;
const weekLabelsShort = ['Week 1', 'Week 2', 'Week 3', 'Week 4'];

const forecastDatasets = forecastProducts.map((p, i) => ({
  label: p,
  data: forecastData[p],
  backgroundColor: palette[i % palette.length] + 'bb',
  borderColor: palette[i % palette.length],
  borderWidth: 1,
  borderRadius: 3,
}));

new Chart(document.getElementById('forecastChart'), {
  type: 'bar',
  data: { labels: weekLabelsShort, datasets: forecastDatasets },
  options: {
    ...chartOpts,
    plugins: {
      ...chartOpts.plugins,
      legend: { position: 'bottom', labels: { color: '#7d8590', font: { size: 11 } } },
    },
    scales: {
      x: { ...chartOpts.scales.x },
      y: { ...chartOpts.scales.y, beginAtZero: true, title: { display: true, text: 'Units', color: '#7d8590', font: { size: 10 } } }
    }
  }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
