# SmartStockroom Light

An AI-powered IT asset management system built for the Comcast SmartStockroom Light Challenge. SmartStockroom Light helps organizations make smarter procurement decisions by combining hardware evaluation, demand forecasting, and automated purchase order drafting — all backed by transparent AI reasoning.

**"Buy Smarter. Order Earlier. Waste Less."**

---

## Overview

IT teams often struggle to answer three questions at once: what hardware to buy, when to buy it, and how much to order. SmartStockroom Light addresses all three by layering AI analysis on top of existing inventory and request data — without requiring complex machine learning infrastructure.

The system connects to OpenRouter's reasoning-capable language models to produce step-by-step explanations for every recommendation it makes. All AI outputs are stored with their full reasoning so decisions can be reviewed, audited, and questioned.

---

## Features

**Hardware Evaluation**
- Select a product from the market price catalog and compare it against current inventory
- AI produces a recommendation: UPGRADE, MAINTAIN, AVOID, or REVIEW
- Includes a similarity score, cost delta, and step-by-step reasoning

**Demand Forecasting**
- Aggregates historical hardware requests by month and category
- Calculates trend direction (increasing, decreasing, or stable) using first-half vs. second-half averages
- AI narrates business drivers and projects next-month demand with a confidence score

**Automated Purchase Order Drafting**
- Automatically drafts a purchase order when stock falls below a three-week supply threshold and the evaluation recommends an upgrade
- Calculates recommended quantity (three months of forecasted demand)
- All auto-drafted POs require human approval before procurement

**Inventory and Request Management**
- Track current stock levels, reorder thresholds, and inventory value
- Manage hardware requests through an approval workflow
- Compare prices across market listings

**Dashboard and Reporting**
- Real-time stats: total requests, inventory value, pending orders, low-stock alerts
- Charts for request trends and demand by model (Chart.js)
- Full audit trail for all AI operations

**User Accounts**
- Session-based authentication with bcrypt password hashing
- Role-based access: admins get a full database viewer and schema inspector
- User profiles with avatar upload

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 7.4+, PDO |
| Database | MySQL 5.7+ |
| AI Engine | Python 3.8+, OpenRouter API |
| Frontend | Vanilla JavaScript, HTML5, CSS3 |
| Charts | Chart.js 4.4.0 |
| Local Dev | XAMPP |
| Cloud Deploy | Railway |

---

## Project Structure

```
it-asset-dashboard/
├── ai/
│   └── analyzer.py          # Python AI engine (OpenRouter integration)
├── api/
│   └── analyzer.php         # REST API endpoints for AI features
├── assets/
│   ├── css/style.css        # Dark theme stylesheet
│   └── js/main.js           # Frontend JavaScript
├── auth/                    # Authentication handlers
├── config/
│   ├── db.php               # Database connection and schema bootstrap
│   └── db.example.php       # Example configuration file
├── includes/
│   ├── auth_check.php       # Authentication middleware
│   ├── header.php           # Navigation and layout header
│   └── footer.php           # Footer component
├── pages/
│   ├── analyzer.php         # AI analyzer dashboard
│   ├── forecast.php         # Demand forecasting interface
│   ├── inventory.php        # Inventory management
│   ├── market.php           # Market price comparison
│   ├── orders.php           # Purchase order workflow
│   └── requests.php         # Hardware request tracking
├── SQL/
│   ├── schema.sql           # Database schema
│   └── sample_data.sql      # Sample data for testing
├── analyzer.php             # Main AI analyzer UI
├── dashboard.php            # Main dashboard
└── index.php                # Login and registration
```

---

## Database Schema

| Table | Purpose |
|---|---|
| `users` | User accounts and roles |
| `inventory` | Current stock levels and costs |
| `hardware_requests` | Historical demand data |
| `market_prices` | Products available for purchase |
| `purchase_orders` | PO workflow (draft, pending, approved) |
| `ai_evaluations` | Hardware evaluation results with full reasoning |
| `ai_forecasts` | Demand predictions and narratives |
| `ai_analysis_runs` | Audit log of all AI operations |

---

## Setup

### Prerequisites

- PHP 7.4 or higher (with PDO MySQL extension)
- MySQL 5.7 or higher
- Python 3.8 or higher
- An OpenRouter API key

### Local Development (XAMPP)

1. Clone or download the project into your XAMPP `htdocs` directory.

2. Copy the example database config and fill in your credentials:
   ```bash
   cp config/db.example.php config/db.local.php
   ```
   Edit `config/db.local.php` with your MySQL host, port, database name, username, and password.

3. Import the database schema and sample data:
   ```bash
   mysql -u root -p it_asset_dashboard < SQL/schema.sql
   mysql -u root -p it_asset_dashboard < SQL/sample_data.sql
   ```
   Alternatively, the schema bootstraps automatically on first load if the tables do not exist.

4. Add the following lines to the bottom of your Apache `httpd.conf` file to configure the AI integration:
   ```apache
   SetEnv OPENROUTER_API_KEY "your-api-key-here"
   SetEnv OPENROUTER_MODEL "openai/gpt-oss-20b:free"
   ```

5. Start Apache and MySQL from the XAMPP control panel, then open:
   ```
   http://localhost/Hackathon/it-asset-dashboard/
   ```

### Cloud Deployment (Railway)

1. Push the repository to Railway via Git.
2. Set the following environment variables in the Railway dashboard:
   ```
   OPENROUTER_API_KEY=sk-or-v1-...
   DB_HOST=...
   DB_PORT=3306
   DB_NAME=it_asset_dashboard
   DB_USER=...
   DB_PASS=...
   OPENROUTER_MODEL=openai/gpt-oss-20b:free
   ```
3. Railway auto-detects `MYSQL_URL` / `DATABASE_URL` and the schema bootstraps on first run.

---

## Environment Variables

| Variable | Required | Description |
|---|---|---|
| `OPENROUTER_API_KEY` | Yes | Your OpenRouter API key |
| `OPENROUTER_MODEL` | No | Model to use (default: `openai/gpt-oss-20b:free`) |
| `OPENROUTER_MAX_TOKENS` | No | Token limit per request (default: 600) |
| `DB_HOST` | Yes | Database host |
| `DB_PORT` | No | Database port (default: 3306) |
| `DB_NAME` | Yes | Database name |
| `DB_USER` | Yes | Database username |
| `DB_PASS` | Yes | Database password |

---

## API Reference

The REST API is available at `/api/analyzer.php`.

**Evaluate a product**
```
POST /api/analyzer.php?action=evaluate
Content-Type: application/json

{ "product_id": 5 }
```

**Forecast demand for a category**
```
GET /api/analyzer.php?action=forecast&category=Laptop
```

**Draft a purchase order**
```
POST /api/analyzer.php?action=draft_po
Content-Type: application/json

{ "evaluation_id": 42, "forecast_id": 8 }
```

---

## Testing with Sample Data

The included `SQL/sample_data.sql` file contains:
- 8 inventory items (laptops, desktops, monitors)
- 8 market price products
- 26 hardware requests spanning January through December 2024 with realistic seasonal variation

To verify the AI pipeline end-to-end after setup:

1. Log in and navigate to the Analyzer page
2. Select "Dell Latitude 5450" from the market price list
3. Run the evaluation — you should receive an UPGRADE recommendation within 30 seconds
4. Navigate to Forecast, select the "Laptop" category, and run a forecast
5. Check the Purchase Orders page for any auto-drafted POs triggered by low stock alerts

---

## Security

- Passwords hashed with bcrypt (cost factor 12)
- Parameterized SQL queries via PDO prepared statements
- CSRF token protection on all forms
- Session-based authentication with HTTP-only cookies
- API keys stored as environment variables, never in source code
- Shell arguments base64-encoded before passing to Python subprocess

---

## Team

- MizarM
- HenryD
- JamesK
- HeronL
- JustinC

---

## License

This project was built for the Comcast SmartStockroom Light Hackathon Challenge.















SetEnv OPENROUTER_API_KEY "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"
SetEnv OPENROUTER_MODEL "openai/gpt-oss-20b:free"

# ADD THIS TO THE BOTTOM OF THE HTTPD.CONF FILE
