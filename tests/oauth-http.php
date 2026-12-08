<?php
declare(strict_types=1);
// OAuth for MCP (src/OAuth.php, public/oauth-*.php) over real HTTP: discovery from a bare /mcp.php URL, dynamic
// registration, sign-in and consent, code + PKCE exchange, the token working on MCP with the chosen scope, and the
// security checks (redirect URI, PKCE, single-use codes, CSRF, expiry, scope, resource, registration limits).
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
putenv('MARKET_DB_CONFIG='.realpath(getenv('MARKET_DB_CONFIG')));
require __DIR__.'/game.php';
use MarketSim\{OAuth,ApiKeys};
$db->exec("UPDATE competitions SET status='active',ends_at=NULL WHERE id=1");
$wallNow=utcNow();$game->tick($wallNow);$db->exec("UPDATE competitions SET worker_heartbeat_at=UTC_TIMESTAMP() WHERE id=1");
$user=$game->register('oauth_user','oauth_user','oauth-password-1',$wallNow);$game->join($user['id'],$wallNow);
$port=random_int(27001,28000);$base="http://127.0.0.1:$port";
$server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public',__DIR__.'/oauth-router.php'],[['pipe','r'],['file','NUL','a'],['file','NUL','a']],$pipes,dirname(__DIR__));
try{
for($i=0;$i<30;$i++){$s=@fsockopen('127.0.0.1',$port,$a,$b,.1);if($s){fclose($s);break;}usleep(100000);}
// A tiny browser: cookies, no automatic redirects.
$jar=[];
$http=static function(string $method,string $url,?string $body=null,array $headers=[])use(&$jar,$base):array{
    if(str_starts_with($url,'/'))$url=$base.$url;
    if($jar)$headers['Cookie']=implode('; ',array_map(fn($k,$v)=>"$k=$v",array_keys($jar),$jar));
    $h='';foreach($headers as $k=>$v)$h.="$k: $v\r\n";
    $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>$h,'content'=>$body??'','ignore_errors'=>true,'follow_location'=>0,'timeout'=>10]]);
    $text=file_get_contents($url,false,$ctx);preg_match('/HTTP\/\S+ (\d+)/',$http_response_header[0],$m);
    $out=[];foreach($http_response_header as $line){if(stripos($line,'Set-Cookie:')===0&&preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i',$line,$c))$jar[$c[1]]=$c[2];if(preg_match('/^([^:]+):\s*(.*)$/',$line,$hm))$out[strtolower($hm[1])]=$hm[2];}
    return [(int)$m[1],$text,$out];
};
$json=static fn(array $r)=>json_decode($r[1],true);
$form=static fn(array $fields)=>http_build_query($fields,'','&');
$fhdr=['Content-Type'=>'application/x-www-form-urlencoded'];
$csrfOf=static function(string $html):string{preg_match('/name="csrf" value="([a-f0-9]{64})"/',$html,$m);return $m[1]??'';};

// 1. Discovery from the bare MCP URL.
$r=$http('POST','/mcp.php',json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>['protocolVersion'=>'2025-11-25']]),['Content-Type'=>'application/json']);
ok($r[0]===401&&preg_match('/resource_metadata="([^"]+)"/',$r[2]['www-authenticate']??'',$m)===1,'MCP without credentials: 401 + resource_metadata');
$prm=$json($http('GET',parse_url($m[1],PHP_URL_PATH)));
ok($prm['resource']===$base.'/mcp.php'&&$prm['authorization_servers']===[$base]&&$prm['scopes_supported']===['read','trade'],'protected resource metadata (RFC 9728)');
ok($json($http('GET','/.well-known/oauth-protected-resource'))==$prm,'also at the root well-known path');
$as=$json($http('GET','/.well-known/oauth-authorization-server'));
ok($as['issuer']===$base&&$as['code_challenge_methods_supported']===['S256']&&$as['token_endpoint_auth_methods_supported']===['none']&&str_ends_with($as['registration_endpoint'],'/oauth-register.php'),'authorization server metadata (RFC 8414)');

// 2. Dynamic client registration.
$reg=static fn(array $b)=>$http('POST','/oauth-register.php',json_encode($b),['Content-Type'=>'application/json']);
$cb='http://127.0.0.1:33418/callback';
$r=$reg(['client_name'=>'Test Agent','redirect_uris'=>[$cb,'cursor://anysphere.cursor-retrieval/oauth/callback'],'grant_types'=>['authorization_code','refresh_token'],'response_types'=>['code'],'token_endpoint_auth_method'=>'none']);
$client=$json($r);ok($r[0]===201&&preg_match('/^[a-f0-9]{32}$/',$client['client_id'])===1&&$client['client_name']==='Test Agent','client registered');
foreach(['javascript:alert(1)','http://evil.example/cb','https://x.example/cb#frag','data:text/html,x','file:///c:/x'] as $bad){$r=$reg(['redirect_uris'=>[$bad]]);ok($r[0]===400&&$json($r)['error']==='invalid_redirect_uri',"redirect refused: $bad");}
ok($json($reg(['redirect_uris'=>[$cb],'token_endpoint_auth_method'=>'client_secret_basic']))['error']==='invalid_client_metadata','confidential clients refused');

// 3. Authorization: sign in, then consent.
$verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');$challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
$auth=static fn(array $over=[])=>'/oauth-authorize.php?'.http_build_query($over+['response_type'=>'code','client_id'=>$client['client_id'],'redirect_uri'=>$cb,'code_challenge'=>$challenge,'code_challenge_method'=>'S256','state'=>'st-123','scope'=>'trade','resource'=>$base.'/mcp.php'],'','&',PHP_QUERY_RFC3986);
$r=$http('GET',$auth());ok($r[0]===200&&str_contains($r[1],'Test Agent')&&str_contains($r[1],'name="password"')&&str_contains($r[1],'127.0.0.1'),'not signed in: sign-in form naming the tool and the return host');
ok(str_contains($r[2]['content-security-policy']??'',"frame-ancestors 'none'"),'authorize page cannot be framed');
$csrf=$csrfOf($r[1]);
$r=$http('POST',$auth(),$form(['csrf'=>$csrf,'action'=>'login','name'=>'oauth_user','password'=>'wrong-password']),$fhdr);ok($r[0]===200&&str_contains($r[1],'class="error"'),'wrong password: error on the page');
$r=$http('POST',$auth(),$form(['csrf'=>'0','action'=>'login','name'=>'oauth_user','password'=>'oauth-password-1']),$fhdr);ok($r[0]===403,'missing CSRF token refused');
$r=$http('POST',$auth(),$form(['csrf'=>$csrf,'action'=>'login','name'=>'oauth_user','password'=>'oauth-password-1']),$fhdr);ok($r[0]===302,'sign in redirects back to the request');
$r=$http('GET',$auth());ok(str_contains($r[1],'允許')&&str_contains($r[1],'value="trade" checked'),'consent page, trade preselected as requested');
$csrf=$csrfOf($r[1]);
$r=$http('POST',$auth(),$form(['csrf'=>$csrf,'action'=>'allow','scope'=>'trade']),$fhdr);
parse_str((string)parse_url($r[2]['location']??'',PHP_URL_QUERY),$back);
ok($r[0]===302&&str_starts_with($r[2]['location'],$cb.'?')&&preg_match('/^[a-f0-9]{64}$/',$back['code']??'')===1&&$back['state']==='st-123'&&$back['iss']===$base,'approval: redirect with code, state and iss');

// 4. Token exchange.
$token=static fn(array $f)=>$http('POST','/oauth-token.php',$form($f),$fhdr);
$exchange=['grant_type'=>'authorization_code','code'=>$back['code'],'redirect_uri'=>$cb,'client_id'=>$client['client_id'],'code_verifier'=>$verifier,'resource'=>$base.'/mcp.php'];
$r=$token(['code_verifier'=>str_repeat('a',43)]+$exchange);ok($r[0]===400&&$json($r)['error']==='invalid_grant','wrong PKCE verifier refused');
$r=$token(['redirect_uri'=>'http://127.0.0.1:33418/other']+$exchange);ok($json($r)['error']==='invalid_grant','different redirect_uri refused');
$r=$token($exchange);$t=$json($r);
ok($r[0]===200&&$t['token_type']==='Bearer'&&$t['scope']==='trade'&&preg_match('/^mkt_[a-f0-9]{64}$/',$t['access_token'])===1&&($r[2]['cache-control']??'')==='no-store','access token issued');
$keys=(new ApiKeys($db))->list($user['id']);ok(count($keys)===1&&$keys[0]['label']==='MCP · Test Agent'&&$keys[0]['scope']==='trade'&&$keys[0]['revoked_at']===null,'the token is an API key the account holder can see and revoke');

// 5. The token works on MCP.
$mcp=static fn(string $tok,string $method,array $params=[])=>$http('POST','/mcp.php',json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params?:new stdClass()]),['Content-Type'=>'application/json','Authorization'=>"Bearer $tok"]);
$r=$mcp($t['access_token'],'tools/call',['name'=>'get_portfolio','arguments'=>new stdClass()]);
ok($r[0]===200&&json_decode($r[1],true)['result']['isError']===false,'OAuth token works on MCP');

// 6. Replay of the code: refused, and the key from the first exchange is revoked.
$r=$token($exchange);ok($json($r)['error']==='invalid_grant','used code refused');
ok((new ApiKeys($db))->list($user['id'])[0]['revoked_at']!==null,'code replay revokes the issued key');
ok($mcp($t['access_token'],'ping')[0]===401,'revoked token: 401 on MCP');

// 7. Read scope chosen by the person; cannot trade.
$flow=function(array $over=[],string $scope='read')use($http,$auth,$csrfOf,$form,$fhdr):array{$r=$http('GET',$auth($over));$c=$csrfOf($r[1]);$r=$http('POST',$auth($over),$form(['csrf'=>$c,'action'=>'allow','scope'=>$scope]),$fhdr);parse_str((string)parse_url($r[2]['location']??'',PHP_URL_QUERY),$q);return [$r,$q];};
[,$q]=$flow([],'read');$t2=$json($token(['code'=>$q['code']]+$exchange));ok($t2['scope']==='read','person can lower the scope to read');
$r=$mcp($t2['access_token'],'tools/call',['name'=>'place_order','arguments'=>['symbol'=>'RCAI','side'=>'buy','quantity'=>1,'idempotency_key'=>'oauth-read-0001']]);
ok(json_decode($r[1],true)['result']['structuredContent']['code']==='insufficient_scope','read token cannot trade');
// A tampered scope value falls back to read.
[,$q]=$flow([],'market_events');ok($json($token(['code'=>$q['code']]+$exchange))['scope']==='read','unknown scope value becomes read');

// 8. Deny, and errors that go back to the client.
$r=$http('GET',$auth());$c=$csrfOf($r[1]);$r=$http('POST',$auth(),$form(['csrf'=>$c,'action'=>'deny']),$fhdr);
ok(str_contains($r[2]['location']??'','error=access_denied')&&str_contains($r[2]['location'],'state=st-123'),'deny: access_denied with state');
ok(str_contains($http('GET',$auth(['code_challenge_method'=>'plain']))[2]['location']??'','error=invalid_request'),'plain PKCE refused');
ok(str_contains($http('GET',$auth(['code_challenge'=>null,'code_challenge_method'=>null]))[2]['location']??'','error=invalid_request'),'missing PKCE refused');
ok(str_contains($http('GET',$auth(['scope'=>'admin']))[2]['location']??'','error=invalid_scope'),'unknown scope refused');
ok(str_contains($http('GET',$auth(['resource'=>'https://evil.example/mcp']))[2]['location']??'','error=invalid_target'),'foreign resource refused');
ok(str_contains($http('GET',$auth(['response_type'=>'token']))[2]['location']??'','error=unsupported_response_type'),'implicit flow refused');
// Errors about the client itself are never redirected.
$r=$http('GET',$auth(['redirect_uri'=>'https://evil.example/steal']));ok($r[0]===400&&!isset($r[2]['location']),'unregistered redirect_uri: error page, no redirect');
$r=$http('GET',$auth(['client_id'=>str_repeat('0',32)]));ok($r[0]===400&&!isset($r[2]['location']),'unknown client: error page, no redirect');
// Loopback redirect: any port is accepted (RFC 8252).
[$r,$q]=$flow(['redirect_uri'=>'http://127.0.0.1:50999/callback'],'read');ok(str_starts_with($r[2]['location']??'','http://127.0.0.1:50999/callback?'),'loopback redirect may change port');
ok($json($token(['code'=>$q['code'],'redirect_uri'=>'http://127.0.0.1:50999/callback']+$exchange))['scope']==='read','and exchanges with the same redirect_uri');

// 9. Expired code; codes of another client.
[,$q]=$flow([],'read');$db->exec("UPDATE oauth_store SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE kind='code' AND id='".hash('sha256',$q['code'])."'");
ok($json($token(['code'=>$q['code']]+$exchange))['error']==='invalid_grant','expired code refused');
$other=$json($reg(['client_name'=>'Other','redirect_uris'=>[$cb]]));[,$q]=$flow([],'read');
ok($json($token(['code'=>$q['code'],'client_id'=>$other['client_id']]+$exchange))['error']==='invalid_grant','code of another client refused');
ok($json($token(['grant_type'=>'password']+$exchange))['error']==='unsupported_grant_type','other grant types refused');

// 10. Registration rate limit per source.
$db->exec("UPDATE oauth_store SET source='203.0.113.9' WHERE kind='client'");
$db->exec("INSERT INTO oauth_store(id,kind,client_id,source,payload) SELECT LPAD(HEX(seq),32,'0'),'client',LPAD(HEX(seq),32,'0'),'127.0.0.1','{\"client_name\":\"x\",\"redirect_uris\":[\"http://127.0.0.1/cb\"]}' FROM (WITH RECURSIVE n(seq) AS (SELECT 1 UNION ALL SELECT seq+1 FROM n WHERE seq<".OAuth::REGISTRATIONS_PER_HOUR.") SELECT seq FROM n) t");
ok($reg(['redirect_uris'=>[$cb]])[0]===429,'registration rate limited per address');
ok(array_filter(MarketSim\IntegrityAudit::run($db))===[],'integrity audit clean');
echo "PASS: $checks OAuth assertions\n";
}finally{proc_terminate($server);proc_close($server);}
