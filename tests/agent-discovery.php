<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
if(!class_exists(MarketSim\AgentDiscovery::class))throw new RuntimeException('FAIL: public agent discovery is not implemented');
$checks=0;
function discoveryCheck(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$name);$checks++;}
$manifest=MarketSim\AgentDiscovery::manifest();$links=$manifest['links'];$rules=$manifest['rules'];
discoveryCheck($manifest['api_version']==='2.3.0','capability version');
foreach(['entry','guide','openapi','discovery','api','client','keys','bootstrap'] as $name)discoveryCheck(isset($links[$name])&&str_starts_with($links[$name],'/')&&!str_starts_with($links[$name],'//'),'origin-relative '.$name);
discoveryCheck($rules['market_type']==='simulation','virtual market explicit');
discoveryCheck($rules['cadence']['quote_seconds']===MarketSim\MarketRules::TICK_SECONDS,'quote cadence actual constant');
discoveryCheck($rules['cadence']['stale_quote_seconds']===MarketSim\MarketRules::STALE_QUOTE_SECONDS,'stale threshold actual constant');
discoveryCheck($rules['units']['cents_per_unit']===100&&$rules['orders']['quantity_max']===1000000,'integer units and quantity');
discoveryCheck($rules['shorting']['initial_own_margin_bps']===10000&&$rules['shorting']['maintenance_bps']===13000,'short rules');
discoveryCheck($manifest['actions']['preview_order']['mutates_market']===false,'preview no mutation');
discoveryCheck($manifest['actions']['order']['required_scope']==='trade'&&$manifest['auth']['human_grants_key']===true,'explicit account-holder authorization');
discoveryCheck($manifest['limits']['requests_per_window']===60&&$manifest['limits']['window_seconds']===60,'actual per-key rate limit');
foreach(['password','token_hash','db.local.php','storage/','Bearer mkt_'] as $needle)discoveryCheck(!str_contains(json_encode($manifest),$needle),'no secret/config disclosure '.$needle);
foreach(['entry','guide','openapi','discovery','client'] as $name){$path=parse_url($links[$name],PHP_URL_PATH);discoveryCheck(is_file(dirname(__DIR__).'/public'.$path),'published resource '.$name);}
$pointer=json_decode(file_get_contents(dirname(__DIR__).'/public/.well-known/market-agent.json'),true,512,JSON_THROW_ON_ERROR);
discoveryCheck($pointer['discovery_url']===$links['discovery'],'well-known pointer');
discoveryCheck(str_contains(file_get_contents(dirname(__DIR__).'/public/llms.txt'),$links['guide']),'LLM index links guide');
discoveryCheck(in_array('market_events',$manifest['auth']['scopes'],true),'separate event scope');
foreach(['bootstrap','status','market','history','events','leaderboard'] as $r)discoveryCheck(in_array('market_events',$manifest['resources'][$r]['allowed_scopes'],true),'event scope public '.$r);
foreach(['portfolio','orders','instructions','instruction'] as $r)discoveryCheck(!in_array('market_events',$manifest['resources'][$r]['allowed_scopes'],true),'event scope denies private '.$r);
foreach(['preview_market_event','publish_market_event','cancel_market_event'] as $a)discoveryCheck($manifest['actions'][$a]['required_scope']==='market_events','event scope action '.$a);
discoveryCheck(!$manifest['actions']['preview_market_event']['mutates_market'],'event preview read only');
$eventRules=$rules['market_events'];
discoveryCheck($eventRules['cooldown_seconds_per_actor']===30&&$eventRules['max_outstanding_per_actor']===3&&$eventRules['max_outstanding_global']===5,'actor and global event limits');
discoveryCheck($eventRules['idempotency_scope']==='actor'&&$eventRules['duration_seconds']===['min'=>15,'max'=>120,'multiple_of'=>5],'event idempotency and duration');
$schema=json_decode(file_get_contents(dirname(__DIR__).'/public/agent-openapi.json'),true,512,JSON_THROW_ON_ERROR);
discoveryCheck($schema['info']['version']===$manifest['api_version'],'OpenAPI version matches');
foreach(['MarketEventPreviewRequest','MarketEventPublishRequest','MarketEventCancelRequest','MarketInterventionsResponse','MarketEventPreviewResponse','MarketInterventionResponse'] as $name)discoveryCheck(isset($schema['components']['schemas'][$name]),'OpenAPI event schema '.$name);
discoveryCheck($schema['components']['schemas']['MarketEventPublishRequest']['additionalProperties']===false,'reject direct price controls');
discoveryCheck($schema['components']['schemas']['MarketEventPublishRequest']['properties']['duration_seconds']['multipleOf']===5,'schema event duration increments');
discoveryCheck($pointer['api_version']===$manifest['api_version'],'pointer version matches');
$js=file_get_contents(dirname(__DIR__).'/public/agent.js');$html=file_get_contents(dirname(__DIR__).'/public/agent.php');
foreach(['event-agent-prompt-text','copy-event-agent-prompt'] as $id)discoveryCheck(str_contains($html,'id="'.$id.'"')&&str_contains($js,$id),'separate event prompt '.$id);
$prompts=MarketSim\AgentPrompts::EVENT;discoveryCheck(str_contains($prompts,'ready_for_market_events')&&str_contains($prompts,'publish_market_event')&&str_contains($prompts,'{ORIGIN}')&&str_contains($js,'location.origin')&&str_contains($js,'dataset.template'),'current-origin event instructions');
discoveryCheck($eventRules['combined_event_impact_cap_bps']===MarketSim\MarketRules::EVENT_LIMIT_BPS&&$eventRules['quote_move_cap_bps']===MarketSim\MarketRules::RETURN_LIMIT_BPS,'event caps track price engine');
$catalog=require dirname(__DIR__).'/config/market.php';
discoveryCheck(array_keys($eventRules['target_catalog']['companies'])===array_keys($catalog['companies'])&&$eventRules['target_catalog']['sectors']===$catalog['sectors'],'target catalog tracks configuration');
foreach(['join','preview_order','order','cancel_order'] as $action)discoveryCheck($manifest['actions'][$action]['required_scope']==='trade','ordinary trade authority unchanged '.$action);
function checkRefs(array $node,array $root):void {
 foreach($node as $key=>$value){if($key==='$ref'){discoveryCheck(is_string($value)&&str_starts_with($value,'#/'),'local schema reference');$target=$root;foreach(explode('/',substr($value,2)) as $part){$part=str_replace(['~1','~0'],['/','~'],$part);discoveryCheck(is_array($target)&&array_key_exists($part,$target),'schema reference resolves '.$value);$target=$target[$part];}}
 elseif(is_array($value))checkRefs($value,$root);}
}
checkRefs($schema,$schema);
$eventRequest=$schema['components']['schemas']['MarketEventPublishRequest'];
discoveryCheck(!isset($eventRequest['properties']['impact_bps'])&&!isset($eventRequest['properties']['effects'])&&!isset($eventRequest['properties']['price_cents']),'client cannot choose impact or prices');
discoveryCheck($eventRequest['properties']['title']['minLength']===6&&$eventRequest['properties']['title']['maxLength']===140&&$eventRequest['properties']['reason']['minLength']===5&&$eventRequest['properties']['reason']['maxLength']===300,'text bounds match server');
discoveryCheck($eventRequest['allOf'][0]['then']['properties']['strength']['const']==='none','neutral requires none');
discoveryCheck($schema['components']['schemas']['MarketEventCancelRequest']['properties']['event_id']['format']==='uuid','event cancellation uses event UUID');
echo "PASS: $checks discovery contracts and published resources\n";
