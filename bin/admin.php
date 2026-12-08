<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/src/game-bootstrap.php';
$command=$argv[1]??'';$argument=$argv[2]??'';
if(count($argv)!==3||!in_array($command,['promote','demote'],true)||!preg_match('/^--username=(.{1,40})$/usD',$argument,$matches)||preg_match('/\p{Cc}/u',$matches[1]??'')){
    fwrite(STDERR,"Usage: php bin/admin.php promote|demote --username=ACCOUNT\n");exit(2);
}
$username=strtolower(trim($matches[1]));$db=null;
try{
    $db=gameDb();$db->beginTransaction();
    $q=$db->prepare('SELECT id,role FROM users WHERE username=? AND is_demo=0 AND username IS NOT NULL FOR UPDATE');$q->execute([$username]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user)throw new RuntimeException('Registered account not found.');
    $role=$command==='promote'?'admin':'player';
    if($user['role']!==$role){
        $db->prepare('UPDATE users SET role=? WHERE id=?')->execute([$role,$user['id']]);
        $db->prepare("INSERT INTO audit_log(category,user_id,meta) VALUES('role',?,?)")->execute([$user['id'],json_encode(['previous_role'=>$user['role'],'new_role'=>$role,'source'=>'local_cli'],JSON_THROW_ON_ERROR)]);
    }
    $db->commit();fwrite(STDOUT,"Account role: ".$username." -> ".$role."\n");
}catch(Throwable $e){if($db?->inTransaction())$db->rollBack();fwrite(STDERR,"Role update failed. Verify registered username and database setup.\n");exit(1);}
