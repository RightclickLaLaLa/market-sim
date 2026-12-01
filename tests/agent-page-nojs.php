<?php
declare(strict_types=1);
// HTTP-only agents (no JavaScript) must see both copyable prompts already rendered in agent.php.
$checks=0;function pageCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;}
$port=random_int(28001,29999);$pipes=[];
$server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
try{
 for($i=0;$i<40;$i++){$s=@fsockopen('127.0.0.1',$port,$e,$m,.1);if($s){fclose($s);break;}usleep(100000);}
 $get=static function(array $headers)use($port):string{return file_get_contents('http://127.0.0.1:'.$port.'/agent.php',false,stream_context_create(['http'=>['header'=>implode("\r\n",$headers)."\r\n",'ignore_errors'=>true,'timeout'=>5]]));};
 $area=static function(string $html,string $id):string{pageCheck((bool)preg_match('#<textarea id="'.$id.'"[^>]*>(.*?)</textarea>#s',$html,$m),"textarea $id present");return html_entity_decode($m[1],ENT_QUOTES|ENT_HTML5,'UTF-8');};
 $html=$get(['Host: market.example.test','X-Forwarded-Proto: https']);
 $trade=$area($html,'agent-prompt-text');$event=$area($html,'event-agent-prompt-text');
 pageCheck(str_contains($trade,'https://market.example.test/agent-guide.md')&&str_contains($trade,'idempotency_key'),'trade prompt rendered without JS with forwarded https origin');
 pageCheck(str_contains($event,'MARKET_BASE_URL=https://market.example.test')&&str_contains($event,'ready_for_market_events')&&str_contains($event,'cancel_market_event'),'event prompt rendered without JS');
 pageCheck(!str_contains($event,'{ORIGIN}')&&!str_contains($trade,'{ORIGIN}'),'no unreplaced placeholders');
 pageCheck(str_contains($html,'data-template='),'template kept for in-browser origin');
 $plain=$area($get(['Host: 127.0.0.1:'.$port]),'event-agent-prompt-text');pageCheck(str_contains($plain,'http://127.0.0.1:'.$port.'/agent-info.php'),'plain http origin');
 $bad=$get(['Host: evil.test"><script>alert(1)</script>']);pageCheck(!str_contains($bad,'<script>alert(1)')&&!str_contains($area($bad,'event-agent-prompt-text'),'evil.test'),'malformed host rejected and escaped');
 echo "PASS: $checks no-JS agent page assertions\n";
}finally{foreach($pipes as $p)if(is_resource($p))fclose($p);proc_terminate($server);proc_close($server);}
