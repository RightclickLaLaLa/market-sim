<?php
declare(strict_types=1);
/* OAuth 第一步：AI 工具（例如 Claude）自動登記自己（RFC 7591）。規則在 src/OAuth.php。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
oauthEndpoint(static function (MarketSim\OAuth $oauth): array {
    $raw = (string)file_get_contents('php://input', false, null, 0, 16385);
    if (strlen($raw) > 16384) throw new MarketSim\OAuthError('invalid_client_metadata', 'Request too large.', 413);
    $body = json_decode($raw, true, 16);
    if (json_last_error()) throw new MarketSim\OAuthError('invalid_client_metadata', 'Invalid JSON.');
    return [201, $oauth->register($body, clientIp(), utcNow())];
});
