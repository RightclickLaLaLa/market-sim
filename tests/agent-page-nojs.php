<?php
declare(strict_types=1);
// HTTP-only agents (no JavaScript) must see both copyable prompts already rendered in agent.php.
require __DIR__.'/common.php';
$site=webServer();$get=fn(array $headers=[])=>http('GET',$site.'/agent.php',null,$headers)[3];
$area=static function(string $html,string $id):string{ok((bool)preg_match('#<textarea id="'.$id.'"[^>]*>(.*?)</textarea>#s',$html,$m),"textarea $id present");return html_entity_decode($m[1],ENT_QUOTES|ENT_HTML5,'UTF-8');};
$html=$get(['Host'=>'market.example.test','X-Forwarded-Proto'=>'https']);
$trade=$area($html,'agent-prompt-text');$event=$area($html,'event-agent-prompt-text');
ok(str_contains($trade,'https://market.example.test/agent-guide.md')&&str_contains($trade,'idempotency_key'),'trade prompt rendered without JS with forwarded https origin');
ok(str_contains($event,'MARKET_BASE_URL=https://market.example.test')&&str_contains($event,'ready_for_market_events')&&str_contains($event,'cancel_market_event'),'event prompt rendered without JS');
ok(!str_contains($event,'{ORIGIN}')&&!str_contains($trade,'{ORIGIN}'),'no unreplaced placeholders');
ok(str_contains($html,'data-template='),'template kept for in-browser origin');
$plain=$area($get(),'event-agent-prompt-text');ok(str_contains($plain,$site.'/agent-info.php'),'plain http origin');
$bad=$get(['Host'=>'evil.test"><script>alert(1)</script>']);ok(!str_contains($bad,'<script>alert(1)')&&!str_contains($area($bad,'event-agent-prompt-text'),'evil.test'),'malformed host rejected and escaped');
echo "PASS: $checks no-JS agent page assertions\n";
