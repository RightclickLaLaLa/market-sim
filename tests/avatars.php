<?php
declare(strict_types=1);
// Player avatars (presets + custom uploads in MySQL) on the isolated test database.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
use MarketSim\{Avatars,GameError,LoginLog,MarketInsight};

Avatars::migrate($db);
Avatars::migrate($db); // idempotent
$db->exec("UPDATE competitions SET status='active',ends_at=NULL WHERE id=1");
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');
$wall=utcNow();
$av=new Avatars($db);
$deny=function(callable $f,string $tag): void {try{$f();}catch(GameError $e){ok($e->tag===$tag,"expected $tag, got {$e->tag}");return;}ok(false,"expected $tag");};

// All preset files exist on disk under public/avatars/presets/.
foreach(Avatars::PRESETS as $id=>[$label,$file]){
    ok(is_file(dirname(__DIR__).'/public/avatars/presets/'.$file),"preset file exists: $file");
}

$u=$game->quickStart('頭像測試'.random_int(100,999),$now);
$uid=$u['id'];
ok(($u['avatar']??null)===null,'new player starts with no avatar');

// Valid preset & rejection of unknown preset
ok($av->setPreset($uid,'firefly')==='p:firefly','set firefly preset');
$deny(fn()=>$av->setPreset($uid,'nope'),'invalid_avatar');
(new LoginLog($db))->seen($uid,$wall);
$present=(new LoginLog($db))->present($wall);
ok(($present['avatars'][$u['name']]??null)==='p:firefly','preset appears in present()');
$snap=$game->snapshot($uid,$now,true);
ok(($snap['user']['avatar']??null)==='p:firefly','preset appears in user snapshot');
$meRow=array_values(array_filter($snap['leaderboard'],fn($r)=>$r['is_me']))[0]??null;
ok(($meRow['avatar']??null)==='p:firefly','preset appears in leaderboard');

// Custom upload: real JPEG accepted, stored, readable by opaque token; HTML/SVG & oversized rejected
$jpg=file_get_contents(dirname(__DIR__).'/public/avatars/presets/classic.jpg');
$tokenVal=$av->saveUpload($uid,$jpg,$wall);
ok((bool)preg_match('/^u:[0-9a-f]{16}$/',$tokenVal),'upload returns opaque u:<16hex> token');
$stored=$av->readByToken(substr($tokenVal,2));
ok($stored!==null&&$stored['mime']==='image/jpeg'&&$stored['bytes']===$jpg,'stored bytes match upload');
ok($av->readByToken('not-a-valid-token')===null,'invalid token returns null');
$deny(fn()=>$av->saveUpload($uid,'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'.str_repeat(' ',64),$wall),'invalid_avatar');
$deny(fn()=>$av->saveUpload($uid,str_repeat('A',Avatars::MAX_BYTES+1),$wall),'avatar_too_large');
$deny(fn()=>$av->saveUpload($uid,'tiny',$wall),'invalid_avatar');

// Switching back to preset or null removes custom blob row
ok($av->setPreset($uid,'claude')==='p:claude','switch to claude preset');
ok($av->readByToken(substr($tokenVal,2))===null,'old custom upload cleaned up');
ok($av->setPreset($uid,null)===null,'reset to default initial letter');

echo "PASS: avatars presets, uploads, validation and visibility\n";
