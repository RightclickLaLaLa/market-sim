<?php
declare(strict_types=1);
/* OAuth 最後一步：AI 工具用一次性的授權碼換 API 金鑰。規則在 src/OAuth.php。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
oauthEndpoint(static function (MarketSim\OAuth $oauth): array {
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/x-www-form-urlencoded') throw new MarketSim\OAuthError('invalid_request', 'Use application/x-www-form-urlencoded.');
    return [200, $oauth->token($_POST, utcNow())];
});
