<?php
declare(strict_types=1);
// Serves uploaded player avatars (GET ?id=<16hex>, immutable cache) and accepts uploads (POST, CSRF + logged in).
require dirname(__DIR__).'/src/game-bootstrap.php';
ini_set('display_errors','0');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if($method==='GET'){
    $id=$_GET['id']??'';
    $row=is_string($id)?(new MarketSim\Avatars(gameDb()))->readByToken($id):null;
    if(!$row){http_response_code(404);header('Cache-Control: no-store');exit;}
    header('Content-Type: '.$row['mime']);
    header('Content-Length: '.strlen($row['bytes']));
    header('Cache-Control: public, max-age=31536000, immutable');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: inline');
    echo $row['bytes'];exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$reply=static function(int $status,array $body): never {http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;};
if($method!=='POST'){header('Allow: GET, POST');$reply(405,['error'=>'只支援 GET 和 POST。']);}
try{
    session_start(webSessionOptions());
    $csrf=$_SESSION['csrf']??'';
    $userId=isset($_SESSION['user_id'])?(int)$_SESSION['user_id']:null;
    session_write_close();
    if($csrf===''||!hash_equals($csrf,$_SERVER['HTTP_X_CSRF_TOKEN']??''))$reply(403,['error'=>'頁面放太久了，重新整理後再試一次。']);
    $db=gameDb();
    $viewer=$userId?(new MarketSim\Users($db))->get($userId):null;
    if(!$viewer||$viewer['is_demo']||$viewer['username']===null)$reply(401,['error'=>'先按「開始玩」或登入。','code'=>'not_logged_in']);
    $bytes='';
    if(isset($_FILES['avatar'])&&is_array($_FILES['avatar'])){
        $err=(int)($_FILES['avatar']['error']??UPLOAD_ERR_NO_FILE);
        if($err!==UPLOAD_ERR_OK)$reply(422,['error'=>'圖片上傳失敗，再試一次。','code'=>'upload_failed']);
        $tmp=$_FILES['avatar']['tmp_name']??'';
        if(!is_string($tmp)||!is_uploaded_file($tmp))$reply(422,['error'=>'這張圖片不能用。','code'=>'upload_failed']);
        $size=(int)($_FILES['avatar']['size']??0);
        if($size>MarketSim\Avatars::MAX_BYTES)$reply(413,['error'=>'圖片太大，請換一張小一點的圖片。','code'=>'avatar_too_large']);
        $bytes=(string)file_get_contents($tmp);
    }else{
        $bytes=(string)file_get_contents('php://input',false,null,0,MarketSim\Avatars::MAX_BYTES+1);
    }
    $avatar=(new MarketSim\Avatars($db))->saveUpload($userId,$bytes,utcNow());
    $reply(200,['ok'=>true,'avatar'=>$avatar]);
}catch(MarketSim\GameError $e){
    $reply($e->status,['error'=>$e->getMessage(),'code'=>$e->tag]);
}catch(Throwable $e){
    error_log((string)$e);$reply(500,['error'=>'現在沒辦法更新頭像，等一下再試。','code'=>'server_error']);
}
