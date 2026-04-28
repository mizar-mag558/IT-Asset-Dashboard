<?php
/**
 * SmartStockroom Light - AI Analyzer
 * Hardware Evaluation, Demand Forecasting, and Purchase Order Drafting
 */

$pageTitle = 'AI Analyzer';
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../config/db.php';

// Get data for UI
$pdo = getPDO();

// Fetch recent evaluations (no user joins needed)
$evaluations_stmt = $pdo->query('
    SELECT *
    FROM ai_evaluations
    ORDER BY created_at DESC
    LIMIT 10
');
$recent_evaluations = $evaluations_stmt->fetchAll();

// Fetch recent forecasts
$forecasts_stmt = $pdo->query('
    SELECT * FROM ai_forecasts
    ORDER BY created_at DESC
    LIMIT 5
');
$recent_forecasts = $forecasts_stmt->fetchAll();

// Fetch potential PO candidates (inventory candidates)
// Try to fetch, but don't fail if table structure is different
$po_candidates = [];
try {
    $candidates_stmt = $pdo->prepare('
        SELECT *
        FROM inventory
        LIMIT 10
    ');
    $candidates_stmt->execute();
    $po_candidates = $candidates_stmt->fetchAll();
} catch (Exception $e) {
    // Silently fail if query doesn't work - not critical for dashboard
    $po_candidates = [];
}

include __DIR__ . '/../includes/header.php';
?>

<style>
    .analyzer-container {
        display: grid;
        gap: 24px;
        margin-top: 20px;
    }
    
    .analyzer-card {
        background: var(--bg-secondary);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        padding: 20px;
    }
    
    .analyzer-card h2 {
        margin-top: 0;
        font-size: 16px;
        font-weight: 600;
        color: var(--text);
    }
    
    .form-group {
        margin-bottom: 16px;
    }
    
    .form-group label {
        display: block;
        margin-bottom: 6px;
        font-size: 13px;
        font-weight: 500;
        color: var(--text);
    }
    
    .form-group input,
    .form-group select {
        width: 100%;
        padding: 8px 12px;
        border: 1px solid var(--border);
        border-radius: 4px;
        font-size: 13px;
        background: var(--bg);
        color: var(--text);
    }
    
    .result-section {
        margin-top: 16px;
        padding: 12px;
        background: var(--bg);
        border-left: 4px solid var(--accent);
        border-radius: 4px;
        font-size: 13px;
    }
    
    .result-section.loading {
        color: var(--muted);
        text-align: center;
        padding: 24px;
    }
    
    .result-section.error {
        border-left-color: #dc3545;
        color: #dc3545;
    }
    
    .reasoning-box {
        background: var(--bg);
        border: 1px solid var(--border);
        border-radius: 4px;
        padding: 12px;
        margin-top: 8px;
        font-family: monospace;
        font-size: 12px;
        color: var(--muted);
        max-height: 300px;
        overflow-y: auto;
    }
    
    .recommendation {
        display: inline-block;
        padding: 4px 8px;
        border-radius: 3px;
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
    }
    
    .recommendation.upgrade {
        background: #d4edda;
        color: #155724;
    }
    
    .recommendation.maintain {
        background: #e7e7ff;
        color: #3c3c9e;
    }
    
    .recommendation.avoid {
        background: #f8d7da;
        color: #721c24;
    }
    
    .recommendation.review {
        background: #fff3cd;
        color: #856404;
    }
    
    .table-list {
        width: 100%;
        border-collapse: collapse;
        font-size: 12px;
    }
    
    .table-list th, .table-list td {
        padding: 8px;
        text-align: left;
        border-bottom: 1px solid var(--border);
    }
    
    .table-list th {
        font-weight: 600;
        background: var(--bg);
        color: var(--muted);
    }
</style>

<div class="analyzer-container" style="padding: 20px;">
    <div style="margin-bottom: 32px;">
        <h1 style="margin: 0 0 8px 0; font-size: 28px;">🤖 AI Analyzer</h1>
        <p style="margin: 0; color: var(--muted); font-size: 14px;">
            Hardware Evaluation, Demand Forecasting, and Purchase Order Automation
        </p>
    </div>
    
    <div class="analyzer-container">
        <!-- Hardware Evaluation Section -->
        <div class="analyzer-card">
            <h2>🔍 Hardware Evaluation</h2>
            <p style="color: var(--muted); font-size: 13px;">
                Compare new products against your existing inventory. AI analyzes cost, features, and functional fit to provide recommendations.
            </p>
            
            <form id="evaluation-form">
                <div class="form-group">
                    <label for="product-select">Select Product to Evaluate</label>
                    <select id="product-select" required>
                        <option value="">-- Choose a product from market prices --</option>
                        <?php
                        $products_stmt = $pdo->query('SELECT id, model, price, category FROM market_prices ORDER BY category, model');
                        foreach ($products_stmt->fetchAll() as $p) {
                            echo sprintf(
                                '<option value="%d">%s ($%.2f) — %s</option>',
                                $p['id'], h($p['model']), $p['price'], $p['category']
                            );
                        }
                        ?>
                    </select>
                </div>
                <button type="submit" class="btn">Evaluate Product</button>
            </form>
            
            <div id="evaluation-result"></div>
        </div>
        
        <!-- Demand Forecasting Section -->
        <div class="analyzer-card">
            <h2>📈 Demand Forecasting</h2>
            <p style="color: var(--muted); font-size: 13px;">
                Analyze historical hardware requests to identify trends and forecast short-term demand.
            </p>
            
            <form id="forecast-form">
                <div class="form-group">
                    <label for="category-select">Category</label>
                    <select id="category-select" required>
                        <option value="">-- Select a category --</option>
                        <?php
                        $cats_stmt = $pdo->query('SELECT DISTINCT category FROM market_prices ORDER BY category');
                        foreach ($cats_stmt->fetchAll() as $c) {
                            echo sprintf('<option value="%s">%s</option>', h($c['category']), h($c['category']));
                        }
                        ?>
                    </select>
                </div>
                <button type="submit" class="btn">Forecast Demand</button>
            </form>
            
            <div id="forecast-result"></div>
        </div>
    </div>
    
    <!-- Recent Results -->
    <div class="analyzer-card" style="margin-top: 24px;">
        <h2>📊 Recent Evaluations</h2>
        <?php if (empty($recent_evaluations)): ?>
            <p style="color: var(--muted); font-size: 13px;">No evaluations yet. Start by evaluating a product above.</p>
        <?php else: ?>
            <table class="table-list">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Best Match</th>
                        <th>Similarity</th>
                        <th>Recommendation</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_evaluations as $eval): ?>
                        <tr>
                            <td><?= h($eval['new_product_model']) ?></td>
                            <td><?= h($eval['best_match_model'] ?? 'N/A') ?></td>
                            <td><?= isset($eval['similarity_score']) ? sprintf('%.0f%%', $eval['similarity_score']) : '—' ?></td>
                            <td>
                                <?php
                                $rec = $eval['recommendation'] ?? 'review';
                                printf('<span class="recommendation %s">%s</span>', $rec, strtoupper($rec));
                                ?>
                            </td>
                            <td><?= date('M d, Y', strtotime($eval['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    
    <!-- Forecast Results -->
    <div class="analyzer-card" style="margin-top: 24px;">
        <h2>📋 Recent Forecasts</h2>
        <?php if (empty($recent_forecasts)): ?>
            <p style="color: var(--muted); font-size: 13px;">No forecasts yet. Generate one to see demand trends.</p>
        <?php else: ?>
            <table class="table-list">
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Current Avg</th>
                        <th>Forecasted</th>
                        <th>Trend</th>
                        <th>Confidence</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_forecasts as $forecast): ?>
                        <tr>
                            <td><?= h($forecast['category']) ?></td>
                            <td><?= (int)$forecast['current_monthly_demand'] ?> units</td>
                            <td><?= (int)$forecast['forecasted_demand'] ?> units</td>
                            <td><?= ucfirst(str_replace('_', ' ', h($forecast['trend']))) ?></td>
                            <td><?= sprintf('%.0f%%', $forecast['confidence'] * 100) ?></td>
                            <td><?= date('M d, Y', strtotime($forecast['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<script>
    const basePath = '<?= h($basePath) ?>';
    const analyzerRun = {
        evaluationId: null,
        forecastId: null,
        poChecked: false,
    };
    
    // Hardware Evaluation
    document.getElementById('evaluation-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const resultDiv = document.getElementById('evaluation-result');
        const productId = document.getElementById('product-select').value;
        
        if (!productId) {
            resultDiv.innerHTML = '<div class="result-section error">Please select a product.</div>';
            return;
        }
        
        resultDiv.innerHTML = '<div class="result-section loading">⏳ Analyzing product...</div>';
        
        try {
            const response = await fetch(basePath + '/api/analyzer.php?action=evaluate', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ product_id: productId }),
            });
            
            if (!response.ok) {
                throw new Error(await readApiError(response));
            }
            
            const data = await response.json();
            
            if (data.success) {
                analyzerRun.evaluationId = data.evaluation_id;
                analyzerRun.poChecked = false;
                const similarity = data.analysis.similarity_score ?? 'N/A';
                const bestMatch = data.analysis.best_match || 'No match';
                resultDiv.innerHTML = `
                    <div class="result-section">
                        <strong>✓ Analysis Complete</strong><br>
                        Recommendation: <span class="recommendation ${data.recommendation}">${data.recommendation}</span><br>
                        Best match: ${escapeHtml(bestMatch)}<br>
                        Similarity: ${escapeHtml(String(similarity))}${Number.isFinite(Number(similarity)) ? '%' : ''}<br>
                        Reasoning tokens: ${data.reasoning_tokens || 0}
                        <div class="reasoning-box">${formatAnalyzerText(data.analysis.reasoning || 'Analysis stored')}</div>
                    </div>
                `;
                await maybeDraftPurchaseOrder(resultDiv);
            } else {
                throw new Error(data.error);
            }
        } catch (err) {
            resultDiv.innerHTML = `<div class="result-section error">❌ Error: ${escapeHtml(err.message)}</div>`;
        }
    });
    
    // Demand Forecasting
    document.getElementById('forecast-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const resultDiv = document.getElementById('forecast-result');
        const category = document.getElementById('category-select').value;
        
        resultDiv.innerHTML = '<div class="result-section loading">⏳ Generating forecast...</div>';
        
        try {
            const response = await fetch(basePath + '/api/analyzer.php?action=forecast&category=' + encodeURIComponent(category), {
                method: 'GET',
                headers: { 'Content-Type': 'application/json' },
            });
            
            if (!response.ok) {
                throw new Error(await readApiError(response));
            }
            
            const data = await response.json();
            
            if (data.success) {
                analyzerRun.forecastId = data.forecast_id;
                analyzerRun.poChecked = false;
                resultDiv.innerHTML = `
                    <div class="result-section">
                        <strong>✓ Forecast Generated</strong><br>
                        Trend: ${data.trend} | Confidence: ${Math.round(data.confidence * 100)}%<br>
                        Current Avg: ${Math.round(data.current_avg_demand)} units/month<br>
                        Forecasted: ${Math.round(data.forecasted_demand)} units/month<br>
                        <div class="reasoning-box">${formatAnalyzerText(data.narrative)}</div>
                    </div>
                `;
                await maybeDraftPurchaseOrder(resultDiv);
            } else {
                throw new Error(data.error);
            }
        } catch (err) {
            resultDiv.innerHTML = `<div class="result-section error">❌ Error: ${escapeHtml(err.message)}</div>`;
        }
    });
    
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    async function maybeDraftPurchaseOrder(resultDiv) {
        if (!analyzerRun.evaluationId || !analyzerRun.forecastId || analyzerRun.poChecked) {
            return;
        }

        analyzerRun.poChecked = true;
        const poStatus = document.createElement('div');
        poStatus.className = 'result-section loading';
        poStatus.textContent = 'Checking whether a purchase order should be drafted...';
        resultDiv.appendChild(poStatus);

        try {
            const response = await fetch(basePath + '/api/analyzer.php?action=draft_po', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    evaluation_id: analyzerRun.evaluationId,
                    forecast_id: analyzerRun.forecastId,
                }),
            });

            if (!response.ok) {
                throw new Error(await readApiError(response));
            }

            const data = await response.json();
            if (!data.success) {
                throw new Error(data.error || 'Purchase order check failed.');
            }

            if (data.po_drafted) {
                poStatus.className = 'result-section';
                poStatus.innerHTML = `
                    <strong>✓ Draft Purchase Order Created</strong><br>
                    PO #${escapeHtml(String(data.po_id))}<br>
                    Model: ${escapeHtml(data.po_data.model || 'Unknown')}<br>
                    Quantity: ${escapeHtml(String(data.po_data.quantity || 0))}
                    <div class="reasoning-box">${formatAnalyzerText(data.reasoning || data.po_data.rationale || '')}</div>
                `;
            } else {
                poStatus.className = 'result-section';
                poStatus.innerHTML = `
                    <strong>No PO drafted</strong><br>
                    ${formatAnalyzerText(data.reason || 'Inventory and forecast do not require a draft purchase order.')}
                `;
            }
        } catch (err) {
            poStatus.className = 'result-section error';
            poStatus.textContent = 'Purchase order check failed: ' + err.message;
        }
    }

    function formatAnalyzerText(text) {
        return escapeHtml(text || '')
            .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
            .replace(/(?:^|\n)\s*(\d+)\.\s*/g, '<br><strong>$1.</strong> ')
            .replace(/(?:^|\n)\s*-\s*/g, '<br>&bull; ')
            .replace(/\n/g, '<br>')
            .replace(/^<br>/, '');
    }

    async function readApiError(response) {
        const text = await response.text();
        try {
            const data = JSON.parse(text);
            return data.error || text;
        } catch (err) {
            return text;
        }
    }
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
