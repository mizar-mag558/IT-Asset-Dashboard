# SmartStockroom Light - AI-Powered IT Asset Management

An intelligent procurement assistant for IT organizations that combines hardware evaluation, demand forecasting, and automated purchase order drafting with transparent AI reasoning.

**"Buy Smarter. Order Earlier. Waste Less."**

## Overview

SmartStockroom Light addresses a real problem: IT teams often struggle to decide **what** hardware to buy, **when** to buy it, and whether **new products** are actually better than existing inventory.

This lightweight prototype uses AI to:
- **🔍 Evaluate new hardware** — Compare products against current inventory
- **📈 Forecast demand** — Identify demand trends from limited historical data  
- **📋 Auto-draft purchase orders** — Create POs with AI-generated reasoning when thresholds are met

All analysis is **transparent** — IT teams see the AI's step-by-step reasoning for every recommendation.

## Architecture

```
┌─────────────────────────────────────────────────────────────┐
│  Analyzer Dashboard (analyzer.php)                          │
│  - Hardware evaluation form                                 │
│  - Demand forecasting interface                             │
│  - PO candidate alerts                                      │
└────────────────┬────────────────────────────────────────────┘
                 │ (AJAX/JSON)
┌────────────────▼────────────────────────────────────────────┐
│  REST API (api/analyzer.php)                                │
│  - /api/analyzer.php?action=evaluate (POST)                │
│  - /api/analyzer.php?action=forecast (GET)                 │
│  - /api/analyzer.php?action=draft_po (POST)                │
└────────────────┬────────────────────────────────────────────┘
                 │ (Python subprocess)
┌────────────────▼────────────────────────────────────────────┐
│  AI Analyzer (ai/analyzer.py)                              │
│  - Hardware comparison via OpenRouter reasoning models     │
│  - Trend analysis + AI narrative generation               │
│  - PO trigger logic & draft reasoning                     │
└────────────────┬────────────────────────────────────────────┘
                 │ (HTTP API calls)
┌────────────────▼────────────────────────────────────────────┐
│  OpenRouter API → Reasoning-enabled models                 │
│  (e.g., GPT-4 Turbo with step-by-step thinking)          │
└─────────────────────────────────────────────────────────────┘
                 │
┌────────────────▼────────────────────────────────────────────┐
│  MySQL Database (Railway)                                   │
│  - inventory, hardware_requests, market_prices             │
│  - ai_evaluations, ai_forecasts, ai_analysis_runs         │
│  - purchase_orders (with AI reasoning)                     │
└─────────────────────────────────────────────────────────────┘
```

## Quick Start

### 1. Set Up Environment

Ensure you have:
- PHP 7.4+ with PDO MySQL
- Python 3.8+
- OpenRouter API key (`sk-or-v1-...`)

Set these environment variables (or in `.env`):
```env
OPENROUTER_API_KEY=sk-or-v1-your-key-here
DB_HOST=metro.proxy.rlwy.net
DB_PORT=43934
DB_USER=root
DB_PASS=your-password
DB_NAME=railway
```

### 2. Update Database Schema

```bash
# Apply the extended schema to your database
mysql -u root -p railway < sql/schema.sql
```

This creates:
- `ai_evaluations` — Hardware comparison results with reasoning
- `ai_forecasts` — Demand forecasts with trends
- `ai_analysis_runs` — Audit log of all AI operations

### 3. Populate with Real Data

The analyzer works with your existing data:
- **`inventory`** — Current hardware stock
- **`market_prices`** — Products to evaluate
- **`hardware_requests`** — Historical demand trends

No sample data needed; analyzer uses your actual IT operations data.

### 4. Deploy Files

Copy to your project:
- `ai/analyzer.py` → Python analyzer
- `api/analyzer.php` → REST API endpoints
- `analyzer.php` → Dashboard UI

### 5. Access the Analyzer

Navigate to: `http://localhost/it-asset-dashboard/analyzer.php`

You should see the dashboard with three sections:
- Hardware Evaluation form
- Demand Forecasting form
- Recent results and alerts

## Features in Detail

### 🔍 Hardware Evaluation

**How It Works:**
1. User selects a new product from `market_prices` table
2. System fetches current inventory for the same category
3. Sends to OpenRouter reasoning model with prompt:
   - "Compare this new product against what we have"
   - "Consider cost, features, and functional fit"
   - "Recommend: upgrade, maintain, avoid, or review"

**What You Get:**
- **Recommendation** — Action to take (with color coding)
- **Similarity Score** — How close to existing products (0-100%)
- **Cost Delta** — Save or premium vs. best match
- **Reasoning** — AI's step-by-step analysis (transparent)
- **Tokens Used** — Provider costs tracked

**Example Output:**
```
Recommendation: UPGRADE
Similarity: 95% (Dell Latitude 5440)
Cost Delta: +$35 (slightly more expensive)

Reasoning:
- New model has same CPU/RAM but 14" OLED display
- Battery slightly better (13h vs 11h current)
- Would improve designer productivity (~+15% per studies)
- Recommend upgrade for next refresh cycle
- Risk: Proprietary connector, 3rd-party repairs harder
```

### 📈 Demand Forecasting

**How It Works:**
1. System aggregates `hardware_requests` by month (last 12)
2. Python calculates simple trend (increasing/decreasing/stable)
3. AI narrates what the trend means in business terms

**Algorithm:**
- Compare first half avg to second half avg demand
- If second half > first half * 1.2 → "increasing"
- If second half < first half * 0.8 → "decreasing"
- Otherwise → "stable"
- Extrapolate next month based on trend

**Why Simple?** Limited data (early stage) + fast analysis < Complex models

**Example Output:**
```
Category: Laptop
Current Monthly Avg: 6.5 units
Forecasted (Next Month): 7.8 units
Trend: INCREASING (↑)
Confidence: 70%

Narrative:
Monthly requests have grown 20% in last 6 months.
Likely drivers:
- 3 new hires in September
- Upcoming MacBook refresh (2 replacements)
- Q4 budget approval driving backlog fulfillment

Stock Warning:
- Currently have 72 units (Lenovo ThinkPad)
- At 7.8/month, 9+ months of inventory
- No immediate action, but monitor closely
```

### 📋 Automated Purchase Order Drafting

**Triggers:**
- Current stock < 0.66 months of forecasted demand (< 3 weeks)
- AND evaluation recommends upgrade/critical_replacement
- AND cost is neutral/negative or urgency is high

**What's Generated:**
1. **Trigger Reason** — Why now? (e.g., "Stock runs out in 2 weeks at current demand")
2. **Recommended Action** — Quantity (3 months supply) and timeline
3. **Risk Note** — What if we wait? (e.g., "Productivity loss if laptops unavailable")

**Example Draft PO:**
```
MODEL: Dell Latitude 5440
QUANTITY: 24 units (3 months @ 8 units/month) 
UNIT PRICE: $950
TOTAL: $22,800

Reason/Trigger:
Current stock: 38 units
Monthly demand: 8 (trending up to 9)
Stock left: 4.75 months → RISKY

Evaluation: Dell Latitude 5440 is 95% match to aging 5430 fleet
Cost: Save $35/unit over extended maintenance

Decision:
- Initiate PO now to buffer for Q1 hiring
- 3-month supply reduces re-order friction
- Extends warranty coverage for consistent lifecycle

Human Review Required: ✓
```

Status: `draft` until IT manager approves/rejects

## Database Schema

### `ai_evaluations` (Hardware Comparison)
```sql
id, new_product_id, new_product_model, new_product_price,
best_match_id, best_match_model, similarity_score,
recommendation, reasoning, reasoning_tokens, created_by, created_at
```

### `ai_forecasts` (Demand Trends)
```sql
id, category, forecast_period, current_monthly_demand,
forecasted_demand, trend, confidence, narrative, reasoning_tokens, created_at
```

### `ai_analysis_runs` (Audit Log)
```sql
id, run_type, status, input_data, output_data,
error_message, tokens_used, executed_by, created_at, completed_at
```

## API Endpoints

### Evaluate Hardware
```http
POST /api/analyzer.php?action=evaluate
Content-Type: application/json

{
  "product_id": 5
}

Response:
{
  "success": true,
  "evaluation_id": 42,
  "analysis": {
    "best_match": "Dell Latitude 5440",
    "similarity_score": 95,
    "recommendation": "upgrade",
    "reasoning": "..."
  },
  "reasoning_tokens": 1200
}
```

### Forecast Demand
```http
GET /api/analyzer.php?action=forecast&category=Laptop

Response:
{
  "success": true,
  "category": "Laptop",
  "trend": "increasing",
  "current_avg_demand": 6.5,
  "forecasted_demand": 7.8,
  "confidence": 0.7,
  "narrative": "..."
}
```

### Draft Purchase Order
```http
POST /api/analyzer.php?action=draft_po
Content-Type: application/json

{
  "evaluation_id": 42,
  "forecast_id": 8
}

Response:
{
  "success": true,
  "po_drafted": true,
  "po_id": 123,
  "po_data": {
    "model": "Dell Latitude 5440",
    "quantity": 24,
    "trigger_type": "auto",
    "rationale": "..."
  }
}
```

## Costs & Limits

### OpenRouter Usage
- **Reasoning tokens** are expensive (~10x slower/more tokens than standard)
- Run analysis **on-demand**, not real-time
- Example cost: 1 evaluation = ~$0.20 (reasoning + context)
- Free tier available for testing

### Optimization Tips
- Cache evaluations (don't re-evaluate same product)
- Batch forecasts (run nightly, not per-request)
- Use cheaper models for simple tasks
- Set `confidence` threshold to skip low-value forecasts

## Security Considerations

✓ API keys in environment variables  
✓ Session authentication required  
✓ Parameterized SQL queries  
✓ Shell input escaping  
✓ JSON validation  
✗ Rate limiting (add if needed)  
✗ Request signing (add if needed)  

## Testing the Analyzer

### 1. Check Existing Data
```bash
# Verify you have data to analyze
SELECT COUNT(*) FROM market_prices;  -- Products to evaluate
SELECT COUNT(*) FROM inventory;  -- Current stock
SELECT COUNT(*) FROM hardware_requests;  -- Demand history
```

### 2. Manually Test Python Analyzer
```bash
# Test evaluations
export OPENROUTER_API_KEY=sk-or-v1-your-key
cd ai/

python3 analyzer.py evaluate \
  '{"id":1,"model":"Dell Latitude 5450","price":985}' \
  '[{"id":1,"model":"Dell Latitude 5440","purchase_price":950}]'

# Test forecasting
python3 analyzer.py forecast \
  '[{"month":"2024-01-01","count":3},{"month":"2024-02-01","count":5}]' \
  "Laptop"
```

### 3. Test via Dashboard
1. Go to `analyzer.php`
2. Click "Evaluate Product" → Select Dell Latitude 5450
3. Should see reasoning within 30 seconds
4. Click "Forecast Demand" → Select Laptop
5. Should see trend analysis

### 4. Check Database
```sql
SELECT * FROM ai_evaluations ORDER BY created_at DESC LIMIT 1;
SELECT * FROM ai_forecasts ORDER BY created_at DESC LIMIT 1;
SELECT * FROM purchase_orders WHERE trigger_type='auto';
```

## Troubleshooting

### "OpenRouter API error"
- Check `OPENROUTER_API_KEY` is set correctly
- Verify key is active on openrouter.ai dashboard
- Check account has credits

### "Failed to execute analyzer"
- Ensure `python3` is in PATH: `which python3`
- Check file permissions: `chmod +x ai/analyzer.py`
- Look for Python errors: `python3 ai/analyzer.py evaluate ...`

### "No rows found in the test table"
- Load sample data: `mysql -u root -p railway < sql/sample_data.sql`
- Or manually insert test products into `market_prices`

### Slow analysis (>60 seconds)
- Normal for reasoning models (thinking time)
- Run forecasts in background (cron)
- Consider switching to faster model if time-sensitive

### Database connection errors
- Check `config/db.php` credentials
- Verify Railway proxy is accessible: `telnet metro.proxy.rlwy.net 43934`
- Check `OPENROUTER_API_KEY` env var is available to PHP

## Next Steps

### Phase 2: Enhancements
- [ ] Email notifications for PO drafts
- [ ] Automatic PO approval workflow (admin settings)
- [ ] Batch evaluation (upload CSV, evaluate 100 products)
- [ ] Supplier comparison (cost + lead time + reputation)
- [ ] Seasonal forecasting (hockey stick in Q4)
- [ ] Integration with procurement systems (SAP, NetSuite)

### Phase 3: Optimization
- [ ] Switch to cheaper models with fine-tuning
- [ ] Offline trend analysis (no AI for stable products)
- [ ] A/B testing different reasoning models
- [ ] Multi-vendor price tracking (real-time)
- [ ] Demand learning (feedback loop: actual vs. forecast)

### Phase 4: Scale
- [ ] Multi-organization support
- [ ] API rate limiting and quotas
- [ ] Advanced analytics dashboard
- [ ] Custom model training on org data
- [ ] Slack/Teams integration

## Competition Notes

This was built for the **Comcast SmartStockroom Light Challenge** with the goal to:

✅ Help IT teams decide **what** to buy (evaluation)  
✅ Help IT teams decide **when** to buy (forecasting)  
✅ Automate procurement (PO drafting + reasoning)  
✅ Be lightweight and transparent (OpenRouter reasoning)  
✅ Work with limited data (simple models, not ML)  
✅ Focus on real IT operations (not theoretical)  

Judge's criteria:
- "Would this help an IT team decide what to order next week?" → **Yes** (evaluation + forecast)
- "Does it automate processes, freeing engineers for higher-value work?" → **Yes** (auto PO drafting)

## License

Open source. Modify and deploy freely.

## Support

- Issues? Check `AI_SETUP.md` for installation steps
- Questions about AI prompts? See `ai/analyzer.py` comments
- Database issues? Check `sql/schema.sql` and `sql/sample_data.sql`

---

**Built with ❤️ using OpenRouter's reasoning-enabled models**

"Buy Smarter. Order Earlier. Waste Less."
