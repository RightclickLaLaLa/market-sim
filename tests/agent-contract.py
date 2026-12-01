"""Validate actual isolated HTTP responses against the published OpenAPI schemas.

Development-only dependency: jsonschema (the downloadable client remains stdlib).
Set MARKET_BASE_URL=http://127.0.0.1:8098 and the private test key in the environment.
"""
from pathlib import Path
import importlib.util
import json
import os
import sys

root=Path(__file__).resolve().parents[1]
if os.environ.get('MARKET_SCHEMA_DEPS'):
    sys.path.insert(0,os.environ['MARKET_SCHEMA_DEPS'])
from jsonschema import Draft202012Validator, FormatChecker

if os.environ.get('MARKET_BASE_URL')!='http://127.0.0.1:8098':
    raise RuntimeError('Schema integration is restricted to isolated8098.')
spec=importlib.util.spec_from_file_location('market_sdk',root/'public/downloads/market_agent.py')
sdk=importlib.util.module_from_spec(spec);spec.loader.exec_module(sdk)
client=sdk.MarketClient()
doc=json.loads((root/'public/agent-openapi.json').read_text(encoding='utf-8'))
for schema in doc['components']['schemas'].values():
    Draft202012Validator.check_schema(schema)
checks=0


def validate(name,data):
    global checks
    validator=Draft202012Validator({'$ref':'#/components/schemas/'+name,'components':doc['components']},format_checker=FormatChecker())
    errors=sorted(validator.iter_errors(data),key=lambda error:str(list(error.path)))
    if errors:
        raise RuntimeError('Schema failure '+name+': '+str(errors[0].message))
    checks+=1


validate('Capabilities',client.discovery())
validate('BootstrapResponse',client.doctor())
validate('MarketResponse',client.market())
validate('PortfolioResponse',client.portfolio())
validate('HistoryResponse',client.history(symbol='NOVA',range='all',interval='auto'))
preview=client.preview(dict(symbol='NOVA',side='buy',quantity=1,order_type='market',idempotency_key='schema-preview-only-0001'))
validate('Preview',preview['preview'])
assert preview['preview']['preview_only'] is True
print(f'PASS: {checks} live isolated response schemas; all schema definitions valid; preview only, no execution')
