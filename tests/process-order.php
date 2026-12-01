<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
try {
    $data=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $result=gameService()->order($data['user_id'],$data['order'],utcNow());
    echo json_encode(['ok'=>true,'order'=>$result],JSON_THROW_ON_ERROR);
} catch(MarketSim\GameError $e) { echo json_encode(['ok'=>false,'code'=>$e->tag],JSON_THROW_ON_ERROR); }
