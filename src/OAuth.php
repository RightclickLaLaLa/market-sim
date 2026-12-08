<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/**
 * 讓 AI 工具用「登入授權」連線（OAuth 2.1），使用者只要貼網址 /mcp.php：
 * 工具自己登記 → 打開瀏覽器讓使用者登入並同意 → 拿一次性授權碼換金鑰（PKCE 防止授權碼被偷走）。
 * 換到的就是一把普通的 API 金鑰，所以權限、次數限制、紀錄、撤銷都跟原本一樣。
 */
final class OAuth {
    public const SCOPES = ['read', 'trade'];
    public const CODE_TTL = 120;
    public const REGISTRATIONS_PER_HOUR = 30;
    private const LOOPBACK = ['localhost', '127.0.0.1', '::1'];
    public function __construct(private Db $db, private string $origin) {}

    public function resource(): string { return $this->origin . '/mcp.php'; }
    public function resourceMetadataUrl(): string { return $this->origin . '/.well-known/oauth-protected-resource/mcp.php'; }

    public function resourceMetadata(): array {
        return ['resource' => $this->resource(), 'authorization_servers' => [$this->origin], 'scopes_supported' => self::SCOPES, 'bearer_methods_supported' => ['header'], 'resource_name' => '潮汐市場 Tide Market MCP', 'resource_documentation' => $this->origin . '/agent.php#mcp'];
    }

    public function serverMetadata(): array {
        return ['issuer' => $this->origin, 'authorization_endpoint' => $this->origin . '/oauth-authorize.php', 'token_endpoint' => $this->origin . '/oauth-token.php', 'registration_endpoint' => $this->origin . '/oauth-register.php',
            'scopes_supported' => self::SCOPES, 'response_types_supported' => ['code'], 'response_modes_supported' => ['query'], 'grant_types_supported' => ['authorization_code'], 'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'], 'authorization_response_iss_parameter_supported' => true, 'service_documentation' => $this->origin . '/agent.php#mcp'];
    }

    /** 第一步：AI 工具登記自己的名字和回傳網址。 */
    public function register(mixed $body, string $source, DateTimeImmutable $now): array {
        if (!is_array($body) || array_is_list($body)) throw new OAuthError('invalid_client_metadata', 'Send a JSON object.');
        $uris = $body['redirect_uris'] ?? null;
        if (!is_array($uris) || !array_is_list($uris) || !$uris || count($uris) > 10) throw new OAuthError('invalid_redirect_uri', 'redirect_uris must list 1 to 10 URIs.');
        foreach ($uris as $uri) if (!is_string($uri) || !self::validRedirect($uri)) throw new OAuthError('invalid_redirect_uri', 'Redirect URIs must be https, http on localhost / 127.0.0.1 / [::1], or an app scheme, without a fragment.');
        if (($body['token_endpoint_auth_method'] ?? 'none') !== 'none') throw new OAuthError('invalid_client_metadata', 'Only public clients (token_endpoint_auth_method "none") with PKCE are supported.');
        foreach (['grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']] as $field => $allowed)
            if (isset($body[$field]) && (!is_array($body[$field]) || array_diff($body[$field], $allowed))) throw new OAuthError('invalid_client_metadata', "$field may only contain " . implode(', ', $allowed) . '.');
        $name = is_string($body['client_name'] ?? null) ? self::cut(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $body['client_name']) ?? ''), 100) : '';
        $source = substr($source, 0, 64);
        if ($this->db->value("SELECT COUNT(*) FROM oauth_store WHERE kind='client' AND source=? AND created_at>?", [$source, stamp($now->modify('-1 hour'))]) >= self::REGISTRATIONS_PER_HOUR) throw new OAuthError('slow_down', 'Too many registrations from this address; try again later.', 429);
        $id = bin2hex(random_bytes(16));
        $client = ['client_name' => $name ?: 'AI 工具', 'redirect_uris' => $uris];
        $this->db->insert('oauth_store', ['id' => $id, 'kind' => 'client', 'client_id' => $id, 'source' => $source, 'payload' => json($client), 'created_at' => stamp($now)]);
        return ['client_id' => $id, 'client_id_issued_at' => $now->getTimestamp()] + $client + ['grant_types' => ['authorization_code'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none'];
    }

    public function client(string $id): ?array {
        $payload = $this->db->value("SELECT payload FROM oauth_store WHERE id=? AND kind='client'", [preg_match('/^[a-f0-9]{32}$/D', $id) ? $id : '']);
        return $payload ? ['client_id' => $id] + json_decode($payload, true) : null;
    }

    /** 第二步：檢查授權請求。工具或回傳網址不對就顯示錯誤頁，其他問題送回給工具。 */
    public function checkRequest(array $q): array {
        $text = fn(string $name) => is_string($q[$name] ?? null) ? $q[$name] : null;
        $client = $this->client($text('client_id') ?? '') ?? throw new OAuthPageError('這個 AI 工具尚未在本站登記，或登記資料已失效。請回到 AI 工具重新連線。');
        $redirect = $q['redirect_uri'] ?? (count($client['redirect_uris']) === 1 ? $client['redirect_uris'][0] : null);
        if (!is_string($redirect) || !self::matchRedirect($client['redirect_uris'], $redirect)) throw new OAuthPageError('回傳網址與這個 AI 工具登記的不符，為了安全已停止授權。');
        $state = $text('state');
        $fail = fn(string $error, string $why) => throw new OAuthRedirect(self::withQuery($redirect, ['error' => $error, 'error_description' => $why, 'state' => $state, 'iss' => $this->origin]), $error, $why);
        if ($text('response_type') !== 'code') $fail('unsupported_response_type', 'Only response_type=code is supported.');
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $text('code_challenge') ?? '') || $text('code_challenge_method') !== 'S256') $fail('invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        if (isset($q['resource']) && rtrim($text('resource') ?? '', '/') !== $this->resource()) $fail('invalid_target', 'resource must be ' . $this->resource());
        $asked = preg_split('/\s+/', trim($text('scope') ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        if (array_diff($asked, self::SCOPES)) $fail('invalid_scope', 'Supported scopes: ' . implode(' ', self::SCOPES) . '.');
        return ['client' => $client, 'redirect_uri' => $redirect, 'state' => $state, 'code_challenge' => $q['code_challenge'], 'scope' => in_array('trade', $asked, true) || !$asked ? 'trade' : 'read', 'resource' => $text('resource')];
    }

    /** 使用者按同意：產生一次性授權碼，回傳要跳轉的網址。 */
    public function approve(array $request, int $userId, string $scope, DateTimeImmutable $now): string {
        $code = bin2hex(random_bytes(32));
        $payload = ['redirect_uri' => $request['redirect_uri'], 'code_challenge' => $request['code_challenge'], 'scope' => in_array($scope, self::SCOPES, true) ? $scope : 'read'];
        $this->db->insert('oauth_store', ['id' => hash('sha256', $code), 'kind' => 'code', 'client_id' => $request['client']['client_id'], 'user_id' => $userId, 'payload' => json($payload), 'expires_at' => stamp($now->modify('+' . self::CODE_TTL . ' seconds'))]);
        return self::withQuery($request['redirect_uri'], ['code' => $code, 'state' => $request['state'], 'iss' => $this->origin]);
    }

    public function deny(array $request): string {
        return self::withQuery($request['redirect_uri'], ['error' => 'access_denied', 'error_description' => 'The account holder declined.', 'state' => $request['state'], 'iss' => $this->origin]);
    }

    /** 第三步：用授權碼換金鑰。授權碼 120 秒內有效，只能用一次；被用第二次就撤銷已發出的金鑰。 */
    public function token(array $post, DateTimeImmutable $now): array {
        if (($post['grant_type'] ?? null) !== 'authorization_code') throw new OAuthError('unsupported_grant_type', 'Only authorization_code is supported.');
        foreach (['code', 'redirect_uri', 'client_id', 'code_verifier'] as $f) if (!is_string($post[$f] ?? null) || $post[$f] === '') throw new OAuthError('invalid_request', "$f is required.");
        $invalid = fn(string $why) => throw new OAuthError('invalid_grant', $why);
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $post['code_verifier'])) $invalid('Malformed code_verifier.');
        $client = $this->client($post['client_id']) ?? throw new OAuthError('invalid_client', 'Unknown client_id.', 401);
        $id = hash('sha256', $post['code']);
        $row = $this->db->row("SELECT * FROM oauth_store WHERE id=? AND kind='code' AND client_id=?", [$id, $post['client_id']]) ?? $invalid('Unknown or foreign authorization code.');
        if ($row['used_at'] !== null) {
            $this->db->run('UPDATE api_keys SET revoked_at=COALESCE(revoked_at,UTC_TIMESTAMP()) WHERE id=?', [$row['api_key_id']]);
            $invalid('Authorization code already used.');
        }
        $grant = json_decode($row['payload'], true);
        if ($now > utc($row['expires_at'])) $invalid('Authorization code expired.');
        if ($grant['redirect_uri'] !== $post['redirect_uri']) $invalid('redirect_uri does not match the authorization request.');
        if (isset($post['resource']) && rtrim((string)$post['resource'], '/') !== $this->resource()) throw new OAuthError('invalid_target', 'resource must be ' . $this->resource());
        if (!hash_equals($grant['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $post['code_verifier'], true)), '+/', '-_'), '='))) $invalid('PKCE verification failed.');
        // 同時來兩個請求時，只有一個能把 used_at 從空的改成有值
        if ($this->db->run('UPDATE oauth_store SET used_at=? WHERE id=? AND used_at IS NULL', [stamp($now), $id]) !== 1) $invalid('Authorization code already used.');
        $key = (new ApiKeys($this->db))->create($row['user_id'], self::cut('MCP · ' . $client['client_name'], 60), $grant['scope']);
        $this->db->run('UPDATE oauth_store SET api_key_id=? WHERE id=?', [$key['key']['id'], $id]);
        return ['access_token' => $key['token'], 'token_type' => 'Bearer', 'scope' => $grant['scope']];
    }

    /** 回傳網址只能是 https、本機的 http，或桌面程式自己的協定（cursor:// 之類）。 */
    public static function validRedirect(string $uri): bool {
        if (strlen($uri) > 500 || preg_match('/[\x00-\x20\x7f#]/', $uri)) return false;
        $p = parse_url($uri) ?: [];
        $scheme = strtolower($p['scheme'] ?? '');
        if ($scheme === 'https') return !empty($p['host']) && !isset($p['user']) && !isset($p['pass']);
        if ($scheme === 'http') return self::isLoopback($p) && !isset($p['user']);
        return preg_match('/^[a-z][a-z0-9+.-]*$/D', $scheme) && !in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'blob', 'about', 'ftp', 'ws', 'wss'], true);
    }

    /** 必須和登記的一模一樣，只有本機網址可以換連接埠。 */
    public static function matchRedirect(array $registered, string $uri): bool {
        $withoutPort = function (string $u): string {
            $p = parse_url($u) ?: [];
            return ($p['scheme'] ?? '') === 'http' && self::isLoopback($p) ? strtolower($p['host']) . ($p['path'] ?? '') . '?' . ($p['query'] ?? '') : $u;
        };
        return in_array($withoutPort($uri), array_map($withoutPort, $registered), true);
    }

    private static function isLoopback(array $url): bool { return in_array(strtolower(trim($url['host'] ?? '', '[]')), self::LOOPBACK, true); }
    /** 取前 $n 個字。 */
    public static function cut(string $s, int $n): string { return preg_match("/^.{0,$n}/us", $s, $m) ? $m[0] : ''; }
    private static function withQuery(string $uri, array $params): string { return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986); }
}

/** 回給 AI 工具的錯誤（JSON）。 */
final class OAuthError extends \RuntimeException {
    public function __construct(public readonly string $error, string $description, public readonly int $status = 400) { parent::__construct($description); }
}
/** 不能跳轉、只能顯示給使用者看的錯誤。 */
final class OAuthPageError extends \RuntimeException {}
/** 要帶著錯誤跳回 AI 工具。 */
final class OAuthRedirect extends \RuntimeException {
    public function __construct(private string $url, public readonly string $error, string $description) { parent::__construct($description); }
    public function url(): string { return $this->url; }
}
