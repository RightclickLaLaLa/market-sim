<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
$users=new MarketSim\Users($db);$ids=[];try{
    $name='名稱測試'.bin2hex(random_bytes(5));
    $u=$users->register($name,$name,'test-password');$ids[]=$u['id'];
    ok($u['name']===$name&&$u['username']===$name&&$u['role']==='player','Chinese name is login identifier and remains player');
    ok($users->login($name,'test-password')['id']===$u['id'],'Chinese name login');
    foreach(['promote'=>'admin','demote'=>'player'] as $command=>$role){
        $process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/admin.php',$command,'--username='.$name],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot run CLI test');
        fclose($pipes[0]);foreach([1,2] as $stream){stream_get_contents($pipes[$stream]);fclose($pipes[$stream]);}
        ok(proc_close($process)===0&&$users->get($u['id'])['role']===$role,'Unicode admin CLI '.$command);
    }

    denied(fn()=>$users->register($name,$name,'test-password'),'username_exists');
    $short=$users->register('甲','甲','test-password');$ids[]=$short['id'];
    ok($users->login('甲','test-password')['id']===$short['id'],'one character name');
    $long=str_repeat('名',40);$u=$users->register($long,$long,'test-password');$ids[]=$u['id'];
    ok($users->login($long,'test-password')['id']===$u['id'],'40 Unicode characters');
    foreach([str_repeat('名',41),"名\n稱","名\u{0085}稱",''] as $invalid)denied(fn()=>$users->register('有效名稱',$invalid,'test-password'),'invalid_username');
    $legacy='legacy_'.bin2hex(random_bytes(5));$u=$users->register('舊顯示名稱',$legacy,'test-password');$ids[]=$u['id'];
    ok($users->login(strtoupper($legacy),'test-password')['id']===$u['id'],'legacy Latin identifier still works');
    echo "PASS: $checks simple auth assertions\n";
}finally{deleteUsers($db,$ids);}
