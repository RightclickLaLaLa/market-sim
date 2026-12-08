<?php
declare(strict_types=1);
/**
 * Agent API 的欄位規格。bin/setup.php 會用它產生 public/agent-openapi.json，MCP 工具的參數格式也取自這裡。
 * 簡寫：'欄位?' 可省略；'string?' 可為 null；'a|b' 列舉；'=x' 固定值；'1..9' 整數範圍；'[X]' 陣列；大寫開頭是另一個規格；[型別, 說明]。
 */
$type = function (mixed $s) use (&$type): mixed {
    if (is_string($s)) {
        $null = str_ends_with($s, '?') ? 1 : 0;
        $s = $null ? substr($s, 0, -1) : $s;
        return match (true) {
            $s[0] === '[' => ['type' => 'array', 'items' => $type(substr($s, 1, -1))],
            $s[0] === '=' => ['const' => substr($s, 1)],
            str_contains($s, '..') => ['type' => 'integer'] + array_combine(array_slice(['minimum', 'maximum'], 0, count($r = array_filter(explode('..', $s), 'strlen'))), array_map('intval', $r)),
            str_contains($s, '|') => ['enum' => explode('|', $s)],
            ctype_upper($s[0]) => ['$ref' => "#/components/schemas/$s"],
            default => ['type' => $null ? [in_array($s, ['date-time'], true) ? 'string' : $s, 'null'] : (in_array($s, ['date-time', 'uuid', 'uri-reference'], true) ? 'string' : $s)]
                + (str_contains($s, '-') || $s === 'uuid' ? ['format' => $s] : []),
        };
    }
    if (is_array($s) && array_is_list($s) && count($s) === 2 && is_string($s[1]) && str_contains($s[1], ' ')) return $type($s[0]) + ['description' => $s[1]];
    foreach (['items', 'if', 'then', 'else'] as $k) if (isset($s[$k])) $s[$k] = $type($s[$k]);
    foreach (['oneOf', 'anyOf', 'allOf', 'prefixItems', 'properties'] as $k) if (isset($s[$k])) $s[$k] = array_map($type, $s[$k]);
    return $s;
};
$object = function (array $fields, array $more = []): array {
    $required = array_values(array_filter(array_keys($fields), fn($k) => !str_ends_with($k, '?')));
    return ['type' => 'object', 'required' => $required, 'properties' => array_combine(array_map(fn($k) => rtrim($k, '?'), array_keys($fields)), $fields)] + $more;
};
$strict = fn(array $fields, array $more = []) => $object($fields, ['additionalProperties' => false] + $more);
$list = fn(mixed $items, int $max) => ['type' => 'array', 'maxItems' => $max, 'items' => $items];
$text = fn(int $min, int $max, string $about) => ['type' => 'string', 'minLength' => $min, 'maxLength' => $max, 'description' => $about];
$key = fn(string $about) => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{8,64}$', 'description' => $about];
$yes = ['const' => true];
$side = 'buy|sell|short|cover';

$order = [
    'symbol' => ['string', 'An exact symbol returned by market'], 'side' => $side, 'quantity' => '1..1000000',
    'idempotency_key' => $key('Unique per membership; reuse only for an identical order retry'),
    'order_type?' => ['enum' => ['market', 'limit'], 'default' => 'market'],
    'time_in_force?' => ['ROD|IOC|FOK', 'TWSE time in force. Default: ROD for limit, IOC for market. ROD rests until filled or the end of the Taipei trading day; a market ROD remainder rests as a market order (priority over limits, cash reserved at limit-up). IOC cancels what does not fill at once. FOK fills completely or is rejected (fok_not_filled).'],
    'limit_price_cents?' => ['100..', 'Required for limit instructions; integer cents on the TWSE tick grid (1 below 1000, 5 below 5000, 10 below 10000, 50 below 50000, 100 below 100000, else 500 cents); other prices are rejected with invalid_tick_size. Buy/cover fills at quote <= limit, sell/short at quote >= limit.'],
];
$limitNeedsPrice = ['allOf' => [['if' => ['properties' => ['order_type' => '=limit'], 'required' => ['order_type']], 'then' => ['required' => ['limit_price_cents']]]]];
$event = [
    'scope' => 'market|sector|company',
    'target_id' => ['string', 'all for market, configured sector code for sector, exact market symbol for company. Catalog in discovery rules.market_events.target_catalog.'],
    'sentiment' => 'positive|negative|neutral', 'strength' => 'none|low|medium|high',
    'title' => $text(6, 140, 'Trimmed Unicode characters; no control characters.'),
    'reason' => $text(5, 300, 'Private administrator audit reason; trimmed, no control characters.'),
    'duration_seconds' => ['type' => 'integer', 'minimum' => 15, 'maximum' => 120, 'multipleOf' => 5],
    'idempotency_key' => $key('Actor-scoped for market events, across API keys. Preserve identical normalized contents for retries.'),
];
$eventRules = ['allOf' => [
    ['if' => ['properties' => ['sentiment' => '=neutral'], 'required' => ['sentiment']], 'then' => ['properties' => ['strength' => '=none']], 'else' => ['properties' => ['strength' => 'low|medium|high']]],
    ['if' => ['properties' => ['scope' => '=market'], 'required' => ['scope']], 'then' => ['properties' => ['target_id' => '=all']]],
]];

$schemas = array_map($type, [
    'Id' => ['type' => 'integer', 'format' => 'int64', 'minimum' => 1],
    'Cents' => ['type' => 'integer', 'format' => 'int64', 'description' => 'Amount in cents'],
    'Time' => 'date-time',
    'Links' => $object(array_fill_keys(['entry', 'guide', 'openapi', 'discovery', 'api', 'client', 'keys', 'bootstrap'], 'uri-reference')),
    'Error' => $object(['error' => ['string', 'Human-readable Chinese message'], 'code' => ['string', 'Stable English machine-readable code'], 'retryable?' => 'boolean', 'recovery_action?' => 'string', 'links?' => 'Links', 'suggested_interval?' => '5..']),
    'User' => $strict(['id' => 'Id', 'name' => 'string']),
    'Competition' => $object([
        'id' => 'Id', 'name' => 'string', 'status' => 'active|closed', 'initial_cash_cents' => 'Cents', 'starts_at' => 'Time', 'ends_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'null 表示不限期市場'],
        'last_tick_at' => 'Time', 'next_tick_at' => 'Time', 'next_event_at' => 'Time', 'tick_seconds?' => '5..', 'event_interval_seconds?' => '5..', 'is_open_ended?' => 'boolean',
    ]),
    'Company' => $object([
        'symbol' => 'string', 'name' => 'string', 'sector' => 'string', 'price_cents' => 'Cents', 'change_bps' => 'integer', 'owned_quantity' => '0..',
        'history' => $list($object(['at' => 'Time', 'price_cents' => 'Cents']), 60), 'rival_symbol?' => 'string?', 'available_quantity?' => '0..', 'cover_quantity?' => '0..',
    ]),
    'Position' => $object(['symbol' => 'string', 'name' => 'string', 'quantity' => '0..', 'cost_basis_cents' => 'Cents', 'market_value_cents' => 'Cents', 'unrealized_cents' => 'Cents']),
    'ShortPosition' => $object(['symbol' => 'string', 'name?' => 'string', 'quantity' => '1..', 'proceeds_cents' => 'Cents', 'collateral_cents' => 'Cents', 'locked_cents' => 'Cents', 'liability_cents' => 'Cents', 'unrealized_cents' => 'Cents', 'maintenance_pct' => 'number', 'risk_error?' => 'string?']),
    'Portfolio' => $object([
        'return_pct' => 'number', 'rank' => 'integer?', 'positions' => '[Position]', 'short_positions' => '[ShortPosition]',
        'short_collateral_cents' => ['Cents', 'Total locked own margin plus short sale proceeds, not only own collateral.'],
    ] + array_fill_keys(['cash_cents', 'holdings_value_cents', 'equity_cents', 'profit_cents', 'initial_cash_cents', 'grants_cents', 'invested_cents', 'available_cash_cents', 'reserved_cash_cents', 'short_liability_cents'], 'Cents')),
    'Order' => $object(['id' => 'Id', 'symbol' => 'string', 'side' => $side, 'quantity' => '1..', 'price_cents' => 'Cents', 'amount_cents' => 'Cents', 'company_name' => 'string', 'created_at' => 'Time', 'source?' => 'user|forced_cover']),
    'Instruction' => $object([
        'id' => 'Id', 'instruction_id' => 'Id', 'symbol' => 'string', 'company_name?' => 'string', 'side' => $side, 'order_type' => 'market|limit', 'time_in_force?' => 'ROD|IOC|FOK', 'quantity' => '1..1000000',
        'limit_price_cents' => 'integer?', 'status' => 'pending|filled|cancelled', 'order_id' => 'integer?', 'created_at' => 'Time', 'completed_at' => 'date-time?', 'reason' => 'string?', 'reserved_cash_cents?' => 'Cents',
        'filled_quantity?' => ['0..', 'Shares traded so far. Pending with filled_quantity>0 = partially filled and still resting; cancelled with filled_quantity>0 = the remainder was cancelled.'],
        'price_cents?' => ['Cents', 'Volume-weighted average fill price (present once filled_quantity>0).'],
        'fee_cents?' => ['Cents', 'Sum of broker fees over all fills (present once filled_quantity>0).'],
        'fills?' => ['1..', 'Number of fills (present once filled_quantity>0).'],
    ]),
    'InstructionResult' => ['allOf' => ['Instruction'], 'properties' => ['price_cents' => 'Cents', 'amount_cents' => 'Cents', 'source' => 'user|forced_cover'], 'description' => 'For filled instructions, id is the execution ID; instruction_id always identifies the instruction. price_cents is the average over fills; amount_cents and fee_cents are totals.'],
    'HistoryBounds' => $object(['from' => 'date-time?', 'to' => 'date-time?']),
    'HistoryPoint' => $object(['at' => 'Time', 'open_cents' => 'Cents', 'high_cents' => 'Cents', 'low_cents' => 'Cents', 'close_cents' => 'Cents', 'count' => '1..', 'first_at' => 'Time', 'last_at' => 'Time', 'gap_before' => 'boolean', 'incomplete' => 'boolean']),
    'HistoryResponse' => $object([
        'symbol' => 'string', 'available' => 'HistoryBounds', 'requested' => 'HistoryBounds', 'interval_seconds' => '5..', 'points' => $list('HistoryPoint', 1200),
        'gaps' => $list($object(['from' => 'Time', 'to' => 'Time']), 1200), 'gap_count' => '0..', 'gaps_truncated' => 'boolean', 'has_partial_bar' => 'boolean', 'server_time' => 'Time',
    ]),
    'StatusResponse' => $strict(['server_time' => 'Time', 'worker_online' => 'boolean', 'competition' => 'Competition', 'user' => 'User', 'clock?' => 'object']),
    'MarketResponse' => $strict(['competition' => 'Competition', 'companies' => '[Company]', 'server_time' => 'Time', 'worker_online' => 'boolean', 'clock?' => 'object', 'quote_batch_id?' => 'Id', 'last_quote_at?' => 'Time']),
    'PortfolioResponse' => $strict(['membership' => ['oneOf' => ['null', $object(['id' => 'Id', 'cash_cents' => 'Cents'])]], 'portfolio' => ['oneOf' => ['null', 'Portfolio']], 'server_time' => 'Time']),
    'OrdersResponse' => $strict(['orders' => $list('Order', 100)]),
    'InstructionsResponse' => $strict(['instructions' => '[Instruction]']),
    'InstructionResponse' => $strict(['instruction' => 'Instruction']),
    'EventsResponse' => $strict(['events' => $list(['object', 'Public event-provider payload'], 100)]),
    'LeaderboardResponse' => $strict(['leaderboard' => ['type' => 'array', 'items' => $object(['rank' => '1..', 'name' => 'string', 'is_me' => 'boolean', 'is_demo' => 'boolean', 'equity_cents' => 'Cents', 'return_pct' => 'number'])]]),
    'Capabilities' => $object(['name' => 'string', 'api_version' => 'string', 'service_kind' => '=simulation_trading_rest_api', 'links' => 'Links', 'onboarding' => '[string]'] + array_fill_keys(['auth', 'limits', 'rules', 'resources', 'actions', 'recovery'], 'object')),
    'BootstrapResponse' => $object([
        'api_version' => '=' . MarketSim\AgentDiscovery::VERSION, 'user' => 'User', 'key' => $strict(['id' => 'Id', 'label' => 'string', 'scope' => 'read|trade|market_events']),
        'permissions' => $object(['read' => $yes, 'trade' => 'boolean', 'funding' => ['const' => false], 'market_events' => 'boolean']),
        'readiness' => $object([
            'ready_for_new_orders' => 'boolean', 'reasons' => '[insufficient_scope|not_joined|competition_closed|competition_not_started|worker_offline|stale_market]', 'ready_for_market_events' => 'boolean',
            'event_reasons' => '[insufficient_scope|admin_required|competition_closed|competition_not_started|worker_offline|stale_market|event_cooldown|actor_event_limit|market_event_limit]',
        ]),
        'market' => $object(['status' => 'active|closed|unavailable', 'worker_online' => 'boolean', 'quote_age_seconds' => 'integer?', 'quote_batch_id' => 'integer?', 'last_quote_at' => 'date-time?']),
        'membership' => ['type' => ['object', 'null'], 'properties' => ['id' => 'Id', 'cash_cents' => 'Cents'], 'description' => 'null for market_events keys; no private cash or trading membership is exposed.'],
        'links' => 'Links', 'server_time' => 'Time',
    ] + array_fill_keys(['rules', 'resources', 'actions', 'limits'], 'object')),
    'JoinRequest' => $object(['action' => '=join']),
    'OrderRequest' => $object(['action' => '=order'] + $order, $limitNeedsPrice),
    'PreviewRequest' => $object(['action' => '=preview_order'] + $order, $limitNeedsPrice),
    'CancelRequest' => $object(['action' => '=cancel_order', 'instruction_id' => 'Id']),
    'Preview' => $object([
        'preview_only' => $yes, 'valid' => $yes, 'warnings' => '[string]', 'existing_instruction?' => 'Instruction',
        'normalized_order' => $object(['limit_price_cents' => 'integer?', 'order_type' => 'market|limit'] + array_slice($order, 0, 4)),
        'quote' => ['type' => ['object', 'null'], 'required' => ['batch_id', 'price_cents', 'at'], 'properties' => ['batch_id' => 'Id', 'price_cents' => 'Cents', 'at' => 'Time']],
        'required_cash_cents' => 'Cents', 'reserved_shares' => '0..', 'estimated_amount_cents' => 'integer?', 'estimated_fee_cents?' => 'Cents',
        'immediate_quantity?' => ['0..', 'Shares that would trade immediately against the current book.'], 'average_price_cents?' => ['type' => ['integer', 'null'], 'description' => 'Average price of the immediate part.'],
        'expected_status' => ['pending|filled|partially_filled|partially_filled_then_resting|cancelled', 'Estimate from the current book: partially_filled = a market order would trade immediate_quantity and cancel the rest; partially_filled_then_resting = a limit order would trade some now and rest the remainder.'],
        'amount_basis' => ['order_book|limit_price|order_book_then_limit_price|order_book_then_limit_up|existing_instruction', 'order_book: immediate part priced from resting orders; limit_price: rests entirely; order_book_then_*: immediate part at book prices, the remainder at the limit (a market ROD at today\'s limit-up); existing_instruction: a replay.'],
    ], ['description' => 'Does not insert instructions/executions/ledger, reserve resources or lock quotes. Replayed key returns existing instruction with quote=null. Submission revalidates.']),
    'MarketEventPreviewRequest' => $strict(['action' => '=preview_market_event'] + $event, $eventRules),
    'MarketEventPublishRequest' => $strict(['action' => '=publish_market_event'] + $event, $eventRules),
    'MarketEventCancelRequest' => $strict(['action' => '=cancel_market_event', 'event_id' => 'uuid', 'reason' => $event['reason']], ['description' => 'Only own actor events. Repeat cancellation returns existing state; stops future price effects without rolling back quotes/trades. Admin web UI may override with session+CSRF.']),
    'NormalizedMarketEvent' => $strict($event),
    'MarketIntervention' => $object($event + [
        'event_id' => 'uuid', 'status' => 'scheduled|active|expired|cancelled', 'actor_name' => 'string', 'key_label' => 'string', 'actor_user_id' => 'Id', 'api_key_id' => 'Id', 'cancelled_by_user_id' => 'integer?', 'cancel_reason' => 'string?', 'impact_bps' => 'integer',
        'event' => ['object', 'Public event payload. source/trigger admin_agent; actor_name, effects, direct_symbols, affected_symbols, rival_impacts and timing. No private reason or key label.'],
        'created_at' => 'Time', 'active_at' => 'Time', 'expires_at' => 'Time', 'cancelled_at' => 'date-time?',
    ], ['description' => 'Private actor-scoped audit. Same actor/key content replays return this event without rerolling impact. Scheduled events count toward quota. Explicit cancellation shortens expires_at; original duration_seconds remains.']),
    'MarketEventPreview' => $object([
        'preview_only' => $yes, 'valid' => $yes, 'normalized_event' => 'NormalizedMarketEvent', 'direct_symbols' => '[string]', 'affected_symbols' => '[string]', 'warnings' => '[string]', 'existing_intervention' => ['anyOf' => ['MarketIntervention', 'null']],
        'impact_range_bps' => ['[integer]', 'Inclusive signed range; negative low [-25,-10], medium [-60,-26], high [-100,-61]; neutral [0,0]. No committed impact allocated.'],
    ]),
    'MarketEventPreviewResponse' => $strict(['ok' => $yes, 'preview' => 'MarketEventPreview']),
    'MarketInterventionResponse' => $strict(['ok' => $yes, 'intervention' => 'MarketIntervention']),
    'MarketInterventionsResponse' => $strict(['interventions' => '[MarketIntervention]']),
]);

$json = fn(mixed $schema) => ['content' => ['application/json' => ['schema' => $type($schema)]]];
$oneOf = fn(string $names) => ['oneOf' => explode(' ', $names)];
$fail = fn(string $about, array $headers = []) => ['description' => $about] + ($headers ? ['headers' => $headers] : []) + $json('Error');
$param = fn(string $name, mixed $schema, string $about, bool $required = false) => ['name' => $name, 'in' => 'query', 'schema' => $type($schema), 'description' => $about] + ($required ? ['required' => true] : []);
$history = [
    $param('symbol', 'string', 'Required when resource=history; simulation stock symbol.'),
    $param('from', 'date-time', 'RFC3339 timestamp with timezone, required unless range=all. Inclusive quote boundary.'),
    $param('to', 'date-time', 'RFC3339 timestamp with timezone, required unless range=all. Inclusive quote boundary.'),
    $param('range', '=all', 'Use all available history instead of from/to; cannot be combined with timestamps.'),
    $param('interval', ['enum' => ['auto', '5', '30', '60', '300', '900', '3600', '86400'], 'default' => 'auto'], 'Bucket seconds aligned to Taipei midnight. Auto can grow above one day. Manual ranges exceeding 1200 buckets return 422 interval_too_fine with suggested_interval.'),
];
$errors = [
    '401' => $fail('Missing, invalid, revoked or ineligible key (invalid_token)', ['WWW-Authenticate' => ['schema' => ['const' => 'Bearer']]]),
    '403' => $fail('insufficient_scope or admin_required: private resources are denied to event keys; event actions and audit need market_events and a current admin role; read/trade keys never inherit event authority.'),
    '404' => $fail('Unknown history symbol, or instruction / event not found or not owned by this account. For uncertain writes, 404 may mean the original request is still in progress.'),
    '422' => $fail('invalid_resource, invalid_action, invalid_body, invalid_symbol, invalid_side, invalid_quantity, invalid_key, invalid_event'),
    '429' => $fail('rate_limited or event_cooldown; no action executed. Honor Retry-After. Event cooldown is 30 seconds per actor across keys.', ['Retry-After' => ['description' => 'Seconds to wait', 'schema' => $type('1..')]]),
    '500' => $fail('server_error. Retry an order with the same idempotency key and contents.'),
];

return [
    'openapi' => '3.1.0',
    'info' => ['title' => 'Market Simulation Agent API', 'version' => MarketSim\AgentDiscovery::VERSION, 'description' => 'Create a read or trade key in registered account settings. Tokens are displayed once. Bearer authentication only. Each key permits 60 requests per 60-second window. All amounts are integer cents and timestamps are UTC ISO 8601. API and browser orders share membership-level idempotency. Limit instructions persist until filled, cancelled or the trading day ends. Shorting locks sale proceeds plus own margin; maintenance below 130% forces cover. Discover via /agent-info.php or /agent-guide.md. Bootstrap separates authorization from readiness. Preview validates without financial mutations. Writes with uncertain outcomes must be looked up or deliberately retried with identical contents and the same key. Administrator-only market_events is a separate scope with no trading, private portfolio or funding access; event impact is selected by the server. Always retain the origin authorized by the owner.'],
    'servers' => [['url' => 'https://rightclickhohoho.dpdns.org', 'description' => '主要公開入口'], ['url' => 'https://market.rightclickhohoho.dpdns.org', 'description' => '相容入口']],
    'security' => [['bearerAuth' => []]],
    'paths' => [
        '/agent-api.php' => [
            'get' => [
                'operationId' => 'readResource', 'summary' => 'Read a market or own-account resource',
                'description' => 'read/trade allow normal public and own trading resources. market_events allows only bootstrap, status, market, history, events, leaderboard and market_interventions (own events: all scheduled/active plus the latest 100).',
                'parameters' => [
                    $param('resource', ['enum' => MarketSim\AgentGateway::READ_RESOURCES, 'default' => 'status'], 'What to read.'), ...$history,
                    $param('instruction_id', '1..', 'For resource=instruction, exactly one of instruction_id or idempotency_key. ID is an instruction ID, not an execution ID.'),
                    $param('idempotency_key', ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{8,64}$'], 'For resource=instruction, finds an own instruction. 404 may mean an original write is still in progress. For resource=market_interventions, an optional actor-scoped filter across keys; an empty list is not proof a concurrent write failed.'),
                ],
                'responses' => ['200' => ['description' => 'Selected resource only. Own instructions include all pending plus the latest 100 completed; executions the latest 100.'] + $json($oneOf('StatusResponse MarketResponse PortfolioResponse OrdersResponse EventsResponse LeaderboardResponse InstructionsResponse HistoryResponse BootstrapResponse InstructionResponse MarketInterventionsResponse'))] + $errors,
            ],
            'post' => [
                'operationId' => 'writeAction', 'summary' => 'Trade actions or separately authorized administrator market-event actions',
                'requestBody' => ['required' => true, 'description' => 'JSON object, maximum 8192 bytes. A repeated order must retain the same idempotency key and contents. Event actions reject unknown fields and direct price/effect inputs. Publication/cancellation require explicit owner authorization.']
                    + $json($oneOf('JoinRequest OrderRequest CancelRequest PreviewRequest MarketEventPreviewRequest MarketEventPublishRequest MarketEventCancelRequest')),
                'responses' => [
                    '200' => ['description' => 'Order response contains instruction status. Only filled instructions contain execution prices. Replays retain the same instruction. Cancellation returns its latest status.']
                        + $json(['oneOf' => [$strict(['ok' => $yes]), $strict(['ok' => $yes, 'order' => 'InstructionResult']), $strict(['ok' => $yes, 'instruction' => 'Instruction']), $strict(['ok' => $yes, 'preview' => 'Preview']), 'MarketEventPreviewResponse', 'MarketInterventionResponse']]),
                    '400' => $fail('Malformed JSON (invalid_json)'), '413' => $fail('payload_too_large'), '415' => $fail('unsupported_media_type'),
                    '409' => $fail('not_joined, key_conflict, insufficient_cash, insufficient_shares, insufficient_short_shares, insufficient_margin, short_risk_error, cover_exceeds_locked_funds, stale_market, competition_closed, competition_not_started, actor_event_limit, market_event_limit. An identical replay is allowed; different content returns key_conflict.'),
                ] + $errors,
            ],
        ],
        '/game-api.php' => ['get' => [
            'operationId' => 'publicQuoteHistory', 'summary' => 'Public read-only bounded simulation quote OHLC; no session or Bearer token required', 'security' => [],
            'description' => 'Exactly resource=history; symbol and either from/to or range=all required. Missing quotes are reported as gaps, never filled in.',
            'parameters' => [$param('resource', '=history', 'Always history.', true), ...$history],
            'responses' => ['200' => ['description' => 'Bounded quote OHLC. Empty ranges have no points. Incomplete may mean a partial candle anywhere, not only the latest.'] + $json('HistoryResponse'), '422' => $fail('invalid_history or interval_too_fine (with integer suggested_interval).')] + $errors,
        ]],
        '/agent-info.php' => ['get' => [
            'operationId' => 'discoverAgentService', 'summary' => 'Public capabilities and onboarding links; no session, key or database access', 'security' => [],
            'responses' => ['200' => ['description' => 'Origin-relative links. Preserve the origin supplied by the owner; discovery is not trading authorization.'] + $json('Capabilities'), '405' => ['description' => 'Only GET supported']],
        ]],
    ],
    'components' => ['securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'mkt_ followed by 64 lowercase hexadecimal characters']], 'schemas' => $schemas],
];
