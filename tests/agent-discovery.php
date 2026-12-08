<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$manifest=MarketSim\AgentDiscovery::manifest();$links=$manifest['links'];$rules=$manifest['rules'];
ok($manifest['api_version']==='3.0.0','capability version');
foreach(['entry','guide','openapi','discovery','api','client','keys','bootstrap'] as $name)ok(isset($links[$name])&&str_starts_with($links[$name],'/')&&!str_starts_with($links[$name],'//'),'origin-relative '.$name);
ok($rules['market_type']==='simulation','virtual market explicit');
ok($rules['cadence']['quote_seconds']===MarketSim\MarketRules::TICK_SECONDS,'quote cadence actual constant');
ok($rules['cadence']['stale_quote_seconds']===MarketSim\MarketRules::STALE_QUOTE_SECONDS,'stale threshold actual constant');
ok($rules['units']['cents_per_unit']===100&&$rules['orders']['quantity_max']===1000000,'integer units and quantity');
ok($rules['shorting']['initial_own_margin_bps']===10000&&$rules['shorting']['maintenance_bps']===13000,'short rules');
ok($manifest['actions']['preview_order']['mutates_market']===false,'preview no mutation');
ok($manifest['actions']['order']['required_scope']==='trade'&&$manifest['auth']['human_grants_key']===true,'explicit account-holder authorization');
ok($manifest['limits']['requests_per_window']===60&&$manifest['limits']['window_seconds']===60,'actual per-key rate limit');
foreach(['password','token_hash','db.local.php','storage/','Bearer mkt_'] as $needle)ok(!str_contains(json_encode($manifest),$needle),'no secret/config disclosure '.$needle);
foreach(['entry','guide','openapi','discovery','client'] as $name){$path=parse_url($links[$name],PHP_URL_PATH);ok(is_file(dirname(__DIR__).'/public'.$path),'published resource '.$name);}
$pointer=json_decode(file_get_contents(dirname(__DIR__).'/public/.well-known/market-agent.json'),true,512,JSON_THROW_ON_ERROR);
ok($pointer['discovery_url']===$links['discovery'],'well-known pointer');
ok(str_contains(file_get_contents(dirname(__DIR__).'/public/llms.txt'),$links['guide']),'LLM index links guide');
ok(in_array('market_events',$manifest['auth']['scopes'],true),'separate event scope');
foreach(['bootstrap','status','market','history','events','leaderboard'] as $r)ok(in_array('market_events',$manifest['resources'][$r]['allowed_scopes'],true),'event scope public '.$r);
foreach(['portfolio','orders','instructions','instruction'] as $r)ok(!in_array('market_events',$manifest['resources'][$r]['allowed_scopes'],true),'event scope denies private '.$r);
foreach(['preview_market_event','publish_market_event','cancel_market_event'] as $a)ok($manifest['actions'][$a]['required_scope']==='market_events','event scope action '.$a);
ok(!$manifest['actions']['preview_market_event']['mutates_market'],'event preview read only');
$eventRules=$rules['market_events'];
ok($eventRules['cooldown_seconds_per_actor']===30&&$eventRules['max_outstanding_per_actor']===3&&$eventRules['max_outstanding_global']===5,'actor and global event limits');
ok($eventRules['idempotency_scope']==='actor'&&$eventRules['duration_seconds']===['min'=>15,'max'=>120,'multiple_of'=>5],'event idempotency and duration');
$schema=json_decode(file_get_contents(dirname(__DIR__).'/public/agent-openapi.json'),true,512,JSON_THROW_ON_ERROR);
ok($schema['info']['version']===$manifest['api_version'],'OpenAPI version matches');
foreach(['MarketEventPreviewRequest','MarketEventPublishRequest','MarketEventCancelRequest','MarketInterventionsResponse','MarketEventPreviewResponse','MarketInterventionResponse'] as $name)ok(isset($schema['components']['schemas'][$name]),'OpenAPI event schema '.$name);
ok($schema['components']['schemas']['MarketEventPublishRequest']['additionalProperties']===false,'reject direct price controls');
ok($schema['components']['schemas']['MarketEventPublishRequest']['properties']['duration_seconds']['multipleOf']===5,'schema event duration increments');
ok($pointer['api_version']===$manifest['api_version'],'pointer version matches');
$js=file_get_contents(dirname(__DIR__).'/public/agent.js');$html=file_get_contents(dirname(__DIR__).'/public/agent.php');
ok(str_contains($html,'event-agent-prompt-text')&&str_contains($html,'data-copy="event-agent-prompt-text"'),'separate event prompt');
$prompts=MarketSim\AgentPrompts::EVENT;ok(str_contains($prompts,'ready_for_market_events')&&str_contains($prompts,'publish_market_event')&&str_contains($prompts,'{ORIGIN}')&&str_contains($js,'location.origin')&&str_contains($js,'dataset.template'),'current-origin event instructions');
ok($eventRules['combined_event_impact_cap_bps']===MarketSim\MarketRules::EVENT_LIMIT_BPS&&$eventRules['quote_move_cap_bps']===MarketSim\MarketRules::RETURN_LIMIT_BPS,'event caps track price engine');
$catalog=marketConfig();
ok(array_keys($eventRules['target_catalog']['companies'])===array_keys($catalog['companies'])&&$eventRules['target_catalog']['sectors']===$catalog['sectors'],'target catalog tracks configuration');
foreach(['join','preview_order','order','cancel_order'] as $action)ok($manifest['actions'][$action]['required_scope']==='trade','ordinary trade authority unchanged '.$action);
function checkRefs(array $node,array $root):void {
 foreach($node as $key=>$value){if($key==='$ref'){ok(is_string($value)&&str_starts_with($value,'#/'),'local schema reference');$target=$root;foreach(explode('/',substr($value,2)) as $part){$part=str_replace(['~1','~0'],['/','~'],$part);ok(is_array($target)&&array_key_exists($part,$target),'schema reference resolves '.$value);$target=$target[$part];}}
 elseif(is_array($value))checkRefs($value,$root);}
}
checkRefs($schema,$schema);
$eventRequest=$schema['components']['schemas']['MarketEventPublishRequest'];
ok(!isset($eventRequest['properties']['impact_bps'])&&!isset($eventRequest['properties']['effects'])&&!isset($eventRequest['properties']['price_cents']),'client cannot choose impact or prices');
ok($eventRequest['properties']['title']['minLength']===6&&$eventRequest['properties']['title']['maxLength']===140&&$eventRequest['properties']['reason']['minLength']===5&&$eventRequest['properties']['reason']['maxLength']===300,'text bounds match server');
ok($eventRequest['allOf'][0]['then']['properties']['strength']['const']==='none','neutral requires none');
ok($schema['components']['schemas']['MarketEventCancelRequest']['properties']['event_id']['format']==='uuid','event cancellation uses event UUID');
echo "PASS: $checks discovery contracts and published resources\n";
