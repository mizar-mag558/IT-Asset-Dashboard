#!/usr/bin/env python3
"""
SmartStockroom Light - AI Analyzer
Uses OpenRouter for hardware evaluation, demand forecasting, and purchase
order drafting.
"""

import base64
import json
import os
import random
import re
import socket
import ssl
import sys
import urllib.error
import urllib.request
from statistics import mean

try:
    random.seed(os.urandom(32) if hasattr(os, 'urandom') else None)
except Exception:
    pass

OPENROUTER_API_KEY = os.getenv('OPENROUTER_API_KEY', '')
OPENROUTER_BASE_URL = 'https://openrouter.ai/api/v1'
OPENROUTER_HOST = 'openrouter.ai'
MODEL = os.getenv('OPENROUTER_MODEL', 'openai/gpt-oss-20b:free')
MAX_TOKENS = int(os.getenv('OPENROUTER_MAX_TOKENS', '600'))


class OpenRouterAnalyzer:
    def __init__(self, api_key=None):
        self.api_key = api_key or OPENROUTER_API_KEY
        if not self.api_key:
            raise ValueError('OPENROUTER_API_KEY environment variable not set')

    def _call_api(self, messages, reasoning=True):
        headers = {
            'Authorization': f'Bearer {self.api_key}',
            'HTTP-Referer': 'https://smartstockroom-light.local',
            'X-Title': 'SmartStockroom Light',
            'Content-Type': 'application/json',
        }

        payload = {
            'model': MODEL,
            'messages': messages,
            'temperature': 0.3,
            'max_tokens': MAX_TOKENS,
        }

        if reasoning and 'o1' in MODEL:
            payload['reasoning_effort'] = 'medium'

        try:
            data = json.dumps(payload).encode('utf-8')
            req = urllib.request.Request(
                f'{OPENROUTER_BASE_URL}/chat/completions',
                data=data,
                headers=headers,
                method='POST',
            )

            with open_openrouter_request(req) as response:
                result = json.loads(response.read().decode('utf-8'))
                return {
                    'content': result['choices'][0]['message']['content'],
                    'reasoning_tokens': result.get('usage', {}).get('reasoning_tokens', 0),
                    'total_tokens': result.get('usage', {}).get('total_tokens', 0),
                }
        except urllib.error.HTTPError as e:
            try:
                detail = e.read().decode('utf-8')
            except Exception:
                detail = e.reason
            raise RuntimeError(f'OpenRouter API returned HTTP {e.code}: {detail}')
        except urllib.error.URLError as e:
            reason = e.reason
            if isinstance(reason, socket.gaierror):
                raise RuntimeError(
                    'OpenRouter network error: Windows could not resolve openrouter.ai. '
                    'Check internet/DNS, VPN, proxy, firewall, or try a different Python binary.'
                )
            raise RuntimeError(f'OpenRouter network error: {reason}')

    def evaluate_hardware(self, new_product, inventory_context):
        messages = [
            {
                'role': 'user',
                'content': f"""You are an IT procurement analyst. Analyze this new product against existing inventory.

NEW PRODUCT:
{json.dumps(new_product, indent=2)}

CURRENT INVENTORY CONTEXT:
{json.dumps(inventory_context, indent=2)}

Return only valid JSON, with no markdown fence or extra text. Use this exact schema:
{{
  "best_match": "inventory model name or null",
  "similarity_score": 0,
  "cost_comparison": {{"delta": 0, "summary": "short summary"}},
  "recommendation": "upgrade|maintain|avoid|review",
  "reasoning": "brief explanation covering functional fit, ROI, and supply chain risk"
}}""",
            }
        ]

        result = self._call_api(messages)

        try:
            analysis = normalize_evaluation_analysis(parse_ai_json(result['content']))
        except json.JSONDecodeError:
            analysis = {
                'recommendation': 'manual_review_needed',
                'reasoning': strip_markdown_fence(result['content']),
                'confidence': 0.0,
            }

        return {
            'analysis': analysis,
            'reasoning_tokens': result['reasoning_tokens'],
            'total_tokens': result['total_tokens'],
        }

    def forecast_demand(self, historical_data, category='Laptop'):
        historical_data = normalize_historical_data(historical_data)

        if len(historical_data) < 2:
            trend = 'insufficient_data'
            forecast = 0
            confidence = 0.1
        else:
            values = [d['count'] for d in historical_data]
            mean_demand = mean(values)
            mid = len(values) // 2
            first_half = mean(values[:mid]) if mid > 0 else values[0]
            second_half = mean(values[mid:])

            if second_half > first_half * 1.2:
                trend = 'increasing'
                forecast = second_half * 1.2
                confidence = 0.7
            elif second_half < first_half * 0.8:
                trend = 'decreasing'
                forecast = second_half * 0.95
                confidence = 0.7
            else:
                trend = 'stable'
                forecast = mean_demand
                confidence = 0.8

        messages = [
            {
                'role': 'user',
                'content': f"""As an IT procurement analyst, interpret this demand trend:

Category: {category}
Historical monthly demand: {[d.get('count', 0) for d in historical_data[-6:]]}
Detected trend: {trend}
Forecasted demand next month: {forecast:.1f} units
Confidence: {confidence:.0%}

Use plain text with short labeled sections. Put each section on its own line:
Trend: ...
Factors: ...
Recommendation: ...
Keep it under 120 words.""",
            }
        ]

        result = self._call_api(messages)

        return {
            'trend': trend,
            'current_avg': mean([d['count'] for d in historical_data]) if historical_data else 0,
            'forecasted_demand': forecast,
            'confidence': confidence,
            'narrative': result['content'],
            'reasoning_tokens': result['reasoning_tokens'],
            'total_tokens': result['total_tokens'],
        }

    def draft_purchase_order(self, evaluation_result, forecast_result, inventory_status):
        monthly_demand = to_float(forecast_result.get('forecasted_demand', 0))
        current_stock = to_float(inventory_status.get('available_qty', 0))
        stock_months = current_stock / monthly_demand if monthly_demand > 0 else 999

        recommendation = evaluation_result.get('analysis', {}).get('recommendation', 'maintain')
        cost_delta = to_float(
            evaluation_result.get('analysis', {}).get('cost_comparison', {}).get('delta', 0)
        )

        should_draft = (
            stock_months < 0.66
            and recommendation in ['upgrade', 'critical_replacement']
            and (cost_delta <= 0 or recommendation == 'critical_replacement')
        )

        if not should_draft:
            return {
                'should_draft': False,
                'reason': f'Stock level acceptable ({stock_months:.1f} months) or evaluation lacks urgency.',
                'reasoning': None,
                'draft_po': None,
            }

        messages = [
            {
                'role': 'user',
                'content': f"""Generate concise reasoning for a draft purchase order.

Current stock: {current_stock} units
Monthly demand: {monthly_demand:.1f} units
Time to stockout: {stock_months:.1f} months
Evaluation: {recommendation}
Cost impact: ${cost_delta:+.2f}

Hardware analysis:
{json.dumps(evaluation_result.get('analysis', {}), indent=2)}

Use short labeled lines:
Trigger: ...
Action: ...
Risk: ...""",
            }
        ]

        result = self._call_api(messages)
        recommended_qty = max(1, int(monthly_demand * 3))

        return {
            'should_draft': True,
            'reason': 'Auto-triggered: low stock + positive evaluation',
            'reasoning': result['content'],
            'draft_po': {
                'model': inventory_status.get('model', 'Unknown'),
                'quantity': recommended_qty,
                'trigger_type': 'auto',
                'rationale': result['content'],
            },
            'reasoning_tokens': result['reasoning_tokens'],
            'total_tokens': result['total_tokens'],
        }


def analyze_hardware_evaluation(new_product_json, inventory_json):
    analyzer = OpenRouterAnalyzer()
    new_product = json.loads(new_product_json)
    inventory = json.loads(inventory_json)
    print(json.dumps(analyzer.evaluate_hardware(new_product, inventory), default=str))


def analyze_demand_forecast(historical_data_json, category='Laptop'):
    analyzer = OpenRouterAnalyzer()
    historical_data = json.loads(historical_data_json)
    print(json.dumps(analyzer.forecast_demand(historical_data, category), default=str))


def draft_po(evaluation_json, forecast_json, inventory_json):
    analyzer = OpenRouterAnalyzer()
    evaluation = json.loads(evaluation_json)
    forecast = json.loads(forecast_json)
    inventory = json.loads(inventory_json)
    print(json.dumps(analyzer.draft_purchase_order(evaluation, forecast, inventory), default=str))


def decode_cli_arg(value):
    padding = '=' * (-len(value) % 4)
    return base64.urlsafe_b64decode((value + padding).encode('ascii')).decode('utf-8')


def strip_markdown_fence(content):
    content = content.strip()
    match = re.match(r'^```(?:json)?\s*(.*?)\s*```$', content, re.IGNORECASE | re.DOTALL)
    return match.group(1).strip() if match else content


def parse_ai_json(content):
    cleaned = strip_markdown_fence(content)
    try:
        return json.loads(cleaned)
    except json.JSONDecodeError:
        start = cleaned.find('{')
        end = cleaned.rfind('}')
        if start != -1 and end != -1 and end > start:
            return json.loads(cleaned[start:end + 1])
        raise


def get_case_insensitive(data, *keys, default=None):
    if not isinstance(data, dict):
        return default
    normalized = {str(key).lower().replace(' ', '_'): value for key, value in data.items()}
    for key in keys:
        lookup = str(key).lower().replace(' ', '_')
        if lookup in normalized:
            return normalized[lookup]
    return default


def normalize_historical_data(historical_data):
    normalized = []
    for item in historical_data or []:
        try:
            count = float(item.get('count', 0) or 0)
        except (TypeError, ValueError):
            count = 0.0
        normalized.append({
            **item,
            'count': count,
        })
    return normalized


def to_float(value, default=0.0):
    try:
        return float(value)
    except (TypeError, ValueError):
        return default


def normalize_evaluation_analysis(analysis):
    best_match = get_case_insensitive(analysis, 'best_match', 'best_match_in_inventory')
    if isinstance(best_match, str) and best_match.lower() in ('none', 'null', 'n/a'):
        best_match = None

    similarity = get_case_insensitive(analysis, 'similarity_score', 'similarity')
    if isinstance(similarity, str):
        digits = re.findall(r'-?\d+(?:\.\d+)?', similarity)
        similarity = float(digits[0]) if digits else None

    cost_comparison = get_case_insensitive(analysis, 'cost_comparison', 'cost')
    if not isinstance(cost_comparison, dict):
        cost_comparison = {'delta': 0, 'summary': str(cost_comparison or 'N/A')}

    recommendation = str(get_case_insensitive(analysis, 'recommendation', default='review')).lower()
    if recommendation not in {'upgrade', 'maintain', 'avoid', 'review'}:
        recommendation = 'review'

    reasoning = get_case_insensitive(analysis, 'reasoning', 'key_reasoning', default='')
    if isinstance(reasoning, dict):
        reasoning = '; '.join(f'{key}: {value}' for key, value in reasoning.items())

    return {
        'best_match': best_match,
        'similarity_score': similarity,
        'cost_comparison': cost_comparison,
        'recommendation': recommendation,
        'reasoning': str(reasoning or 'Analysis completed.'),
    }


def open_openrouter_request(req):
    try:
        return urllib.request.urlopen(req, timeout=30)
    except urllib.error.URLError as e:
        if not isinstance(e.reason, socket.gaierror):
            raise

        fallback_ips = [
            ip.strip()
            for ip in os.getenv('OPENROUTER_IPS', '104.18.3.115,104.18.2.115').split(',')
            if ip.strip()
        ]
        last_error = e
        for ip in fallback_ips:
            try:
                fallback_url = req.full_url.replace(f'https://{OPENROUTER_HOST}', f'https://{ip}', 1)
                fallback_req = urllib.request.Request(
                    fallback_url,
                    data=req.data,
                    headers=dict(req.header_items()),
                    method=req.get_method(),
                )
                fallback_req.add_header('Host', OPENROUTER_HOST)
                context = ssl.create_default_context()
                context.check_hostname = False
                return urllib.request.urlopen(fallback_req, timeout=30, context=context)
            except urllib.error.URLError as fallback_error:
                last_error = fallback_error
        raise last_error


if __name__ == '__main__':
    try:
        if len(sys.argv) < 2:
            print('Usage: analyzer.py [evaluate|forecast|draft_po] <args>', file=sys.stderr)
            sys.exit(1)

        command = sys.argv[1]
        args = [decode_cli_arg(arg) for arg in sys.argv[2:]]

        if command == 'evaluate' and len(args) == 2:
            analyze_hardware_evaluation(args[0], args[1])
        elif command == 'forecast' and len(args) in (1, 2):
            analyze_demand_forecast(args[0], args[1] if len(args) == 2 else 'Laptop')
        elif command == 'draft_po' and len(args) == 3:
            draft_po(args[0], args[1], args[2])
        else:
            print(f'Unknown command or invalid args: {command}', file=sys.stderr)
            sys.exit(1)
    except Exception as e:
        print(str(e), file=sys.stderr)
        sys.exit(1)
