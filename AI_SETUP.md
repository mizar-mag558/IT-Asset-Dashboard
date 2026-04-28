# SmartStockroom Light - Requirements

## Python Dependencies

```bash
pip install requests
```

That's it! The analyzer uses Python's built-in `urllib` (no external dependencies for OpenRouter calls) and standard libraries for statistics and data processing.

## Environment Variables

Set these in your Railway deployment or local `.env`:

```env
OPENROUTER_API_KEY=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
DB_HOST=metro.proxy.rlwy.net
DB_PORT=43934
DB_USER=root
DB_PASS=your-password
DB_NAME=railway
```

The `OPENROUTER_API_KEY` is required for the AI analyzer to work.

## Installation Steps

1. **Update Database Schema**:
   ```sql
   -- Run the updated schema.sql to create analyzer tables:
   -- - ai_evaluations
   -- - ai_forecasts
   -- - ai_analysis_runs
   ```

2. **Move Python Analyzer**:
   - Place `ai/analyzer.py` in your project

3. **Move PHP API**:
   - Place `api/analyzer.php` in your project

4. **Add Dashboard Page**:
   - Place `analyzer.php` in your project root

5. **Verify Python is Accessible**:
   ```bash
   python3 --version
   ```
   The PHP API calls `python3`, so ensure it's in your PATH.

6. **Test Connection**:
   - Navigate to `analyzer.php` in your browser
   - Try evaluating a product from your market_prices table

## How It Works

### Hardware Evaluation
1. User selects a product from `market_prices`
2. PHP fetches the product and current `inventory` context
3. Calls Python analyzer via `ai/analyzer.py evaluate`
4. OpenRouter's reasoning-enabled model analyzes fit, cost, and features
5. Result stored in `ai_evaluations` with reasoning for transparency
6. User sees recommendation (upgrade, maintain, avoid, review)

### Demand Forecasting
1. User selects a product category
2. PHP queries `hardware_requests` for historical demand (last 12 months)
3. Calls Python analyzer via `ai/analyzer.py forecast`
4. Uses simple trend analysis (increasing/decreasing/stable) + AI narrative
5. Result stored in `ai_forecasts`
6. Shows user forecasted demand, trend, and confidence level

### Purchase Order Drafting
1. When evaluation + forecast suggest action (low stock + high demand)
2. Call Python analyzer via `ai/analyzer.py draft_po`
3. AI generates reasoning: "Why now? What if we don't?"
4. Draft PO created in `purchase_orders` table with status='draft'
5. IT manager reviews and approves/rejects

## Reasoning Transparency

All AI responses from OpenRouter are stored in the database:
- `ai_evaluations.reasoning` — Full evaluation reasoning
- `ai_forecasts.narrative` — Forecast explanation
- `reasoning_tokens` — Count of tokens used for reasoning models

This ensures IT teams can understand *why* recommendations are made.

## Security Notes

- API keys stored in environment variables (not code)
- PHP endpoints check `$_SESSION['user_id']` for authentication
- CSV/JSON data passed to Python is JSON-encoded and shell-escaped
- Database uses parameterized queries

## Limitations (By Design)

- Limited historical data initially (uses simple trend analysis, not complex ARIMA)
- Reasoning models are slower and more expensive; run on-demand, not real-time
- Free tier models may have rate limits; consider upgrading for production
- PO drafting is one-click; human approval still required

## Testing with Sample Data

See `sample_data.sql` to load test hardware requests and market prices if you need example data to work with initially.

## Next Steps

- Monitor AI accuracy and adjust prompts
- Add email notifications for PO drafts
- Schedule periodic forecasts (cron job)
- Export reports (CSV) of recommendations
- A/B test different reasoning models
