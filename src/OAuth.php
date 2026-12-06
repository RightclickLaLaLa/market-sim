<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;
use DateTimeImmutable;
use DateTimeZone;

/**
 * OAuth 2.1 authorization for the MCP endpoint (2026-12-07), as the MCP authorization specification asks: a person
 * gives an AI tool only the URL /mcp.php; the tool is told where to sign in (protected resource metadata, RFC 9728),
 * reads this server's metadata (RFC 8414), registers itself (dynamic client registration, RFC 7591), opens the
 * browser at the authorize page where the person signs in and approves read or trade access, and exchanges the
 * returned code for a token (authorization code with PKCE S256, public clients only).
 *
 * The token IS an API key (api_keys row, label "MCP · <tool>"): scopes, the rate window, the audit log and revocation
 * from the API key page are the ones that already exist. market_events keys are never issued here.
 *
 * Codes live 120 seconds and work once; a second use revokes the key the first use produced (RFC 6749 4.1.2).
 */
final class OAuth {
    public const SCOPES=['read','trade'];
    public const CODE_TTL=120;
    public const REGISTRATIONS_PER_HOUR=30;

    public static function migrate(PDO $db): void {
        $db->exec("CREATE TABLE IF NOT EXISTS oauth_clients (
 client_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, client_name VARCHAR(100) NOT NULL,
 redirect_uris JSON NOT NULL, source VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY(source,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS oauth_codes (
 code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, client_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL, redirect_uri VARCHAR(500) NOT NULL, code_challenge CHAR(43) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 scope ENUM('read','trade') NOT NULL, resource VARCHAR(300) NULL, expires_at DATETIME NOT NULL, used_at DATETIME NULL,
 api_key_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY(expires_at), FOREIGN KEY(client_id) REFERENCES oauth_clients(client_id), FOREIGN KEY(user_id) REFERENCES users(id),
 FOREIGN KEY(api_key_id) REFERENCES api_keys(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function __construct(private PDO $db,private string $origin) {}

    public function resource(): string {return $this->origin.'/mcp.php';}
    public function resourceMetadataUrl(): string {return $this->origin.'/.well-known/oauth-protected-resource/mcp.php';}

    /** RFC 9728 protected resource metadata for /mcp.php. */
    public function resourceMetadata(): array {
        return ['resource'=>$this->resource(),'authorization_servers'=>[$this->origin],'scopes_supported'=>self::SCOPES,
            'bearer_methods_supported'=>['header'],'resource_name'=>'潮汐市場 Tide Market MCP','resource_documentation'=>$this->origin.'/agent.php#mcp'];
    }

    /** RFC 8414 authorization server metadata. */
    public function serverMetadata(): array {
        return ['issuer'=>$this->origin,'authorization_endpoint'=>$this->origin.'/oauth-authorize.php','token_endpoint'=>$this->origin.'/oauth-token.php',
            'registration_endpoint'=>$this->origin.'/oauth-register.php','scopes_supported'=>self::SCOPES,'response_types_supported'=>['code'],
            'response_modes_supported'=>['query'],'grant_types_supported'=>['authorization_code'],'token_endpoint_auth_methods_supported'=>['none'],
            'code_challenge_methods_supported'=>['S256'],'authorization_response_iss_parameter_supported'=>true,'service_documentation'=>$this->origin.'/agent.php#mcp'];
    }

    /** Dynamic client registration (RFC 7591), public clients only. */
    public function register(mixed $body,string $source,DateTimeImmutable $now): array {
        if(!is_array($body)||array_is_list($body))throw new OAuthError('invalid_client_metadata','Send a JSON object.');
        $uris=$body['redirect_uris']??null;
        if(!is_array($uris)||!$uris||count($uris)>10||!array_is_list($uris))throw new OAuthError('invalid_redirect_uri','redirect_uris must list 1 to 10 URIs.');
        foreach($uris as $u)if(!is_string($u)||!self::validRedirect($u))throw new OAuthError('invalid_redirect_uri','Redirect URIs must be https, http on localhost / 127.0.0.1 / [::1], or an app scheme, without a fragment.');
        $method=$body['token_endpoint_auth_method']??'none';
        if($method!=='none')throw new OAuthError('invalid_client_metadata','Only public clients (token_endpoint_auth_method "none") with PKCE are supported.');
        foreach(['grant_types'=>['authorization_code','refresh_token'],'response_types'=>['code']] as $field=>$allowed){
            if(isset($body[$field])&&(!is_array($body[$field])||array_diff($body[$field],$allowed)))throw new OAuthError('invalid_client_metadata',"$field may only contain ".implode(', ',$allowed).'.');
        }
        $name=is_string($body['client_name']??null)?trim(preg_replace('/[\x00-\x1f\x7f]+/u',' ',$body['client_name'])??''):'';
        $name=$name===''?'AI 工具':self::cut($name,100);
        $source=substr($source,0,64);
        $q=$this->db->prepare('SELECT COUNT(*) FROM oauth_clients WHERE source=? AND created_at>?');$q->execute([$source,self::sql($now->modify('-1 hour'))]);
        if((int)$q->fetchColumn()>=self::REGISTRATIONS_PER_HOUR)throw new OAuthError('slow_down','Too many registrations from this address; try again later.',429);
        $id=bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO oauth_clients(client_id,client_name,redirect_uris,source,created_at) VALUES(?,?,?,?,?)')->execute([$id,$name,json_encode(array_values($uris),JSON_UNESCAPED_SLASHES),$source,self::sql($now)]);
        return ['client_id'=>$id,'client_id_issued_at'=>$now->getTimestamp(),'client_name'=>$name,'redirect_uris'=>array_values($uris),
            'grant_types'=>['authorization_code'],'response_types'=>['code'],'token_endpoint_auth_method'=>'none'];
    }

    public function client(string $id): ?array {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))return null;
        $q=$this->db->prepare('SELECT client_id,client_name,redirect_uris FROM oauth_clients WHERE client_id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;$row['redirect_uris']=json_decode($row['redirect_uris'],true);return $row;
    }

    /**
     * Checks an authorization request. Problems with the client or redirect URI are shown to the person (never
     * redirected); the others go back to the client as error redirects.
     * @return array{client:array,redirect_uri:string,state:?string,code_challenge:string,scope:string,resource:?string}
     */
    public function checkRequest(array $q): array {
        $client=is_string($q['client_id']??null)?$this->client($q['client_id']):null;
        if(!$client)throw new OAuthPageError('這個 AI 工具尚未在本站登記，或登記資料已失效。請回到 AI 工具重新連線。');
        $redirect=$q['redirect_uri']??null;
        if($redirect===null&&count($client['redirect_uris'])===1)$redirect=$client['redirect_uris'][0];
        if(!is_string($redirect)||!self::matchRedirect($client['redirect_uris'],$redirect))throw new OAuthPageError('回傳網址與這個 AI 工具登記的不符，為了安全已停止授權。');
        $state=isset($q['state'])&&is_string($q['state'])?$q['state']:null;
        $back=fn(string $error,string $description)=>new OAuthRedirect($redirect,$error,$description,$state,$this->origin);
        if(($q['response_type']??null)!=='code')throw $back('unsupported_response_type','Only response_type=code is supported.');
        $challenge=$q['code_challenge']??null;
        if(!is_string($challenge)||!preg_match('/^[A-Za-z0-9_-]{43}$/D',$challenge)||($q['code_challenge_method']??null)!=='S256')throw $back('invalid_request','PKCE with code_challenge_method=S256 is required.');
        $resource=$q['resource']??null;
        if($resource!==null&&(!is_string($resource)||rtrim($resource,'/')!==$this->resource()))throw $back('invalid_target','resource must be '.$this->resource());
        $asked=is_string($q['scope']??null)?preg_split('/\s+/',trim($q['scope']),-1,PREG_SPLIT_NO_EMPTY):[];
        if(array_diff($asked,self::SCOPES))throw $back('invalid_scope','Supported scopes: '.implode(' ',self::SCOPES).'.');
        return ['client'=>$client,'redirect_uri'=>$redirect,'state'=>$state,'code_challenge'=>$challenge,'scope'=>in_array('trade',$asked,true)||!$asked?'trade':'read','resource'=>$resource];
    }

    /** Issues a one-time code after the person approved; returns the redirect URL. */
    public function approve(array $request,int $userId,string $scope,DateTimeImmutable $now): string {
        if(!in_array($scope,self::SCOPES,true))$scope='read';
        $code=bin2hex(random_bytes(32));
        $this->db->prepare('INSERT INTO oauth_codes(code_hash,client_id,user_id,redirect_uri,code_challenge,scope,resource,expires_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([hash('sha256',$code),$request['client']['client_id'],$userId,$request['redirect_uri'],$request['code_challenge'],$scope,$request['resource'],self::sql($now->modify('+'.self::CODE_TTL.' seconds'))]);
        return self::withQuery($request['redirect_uri'],['code'=>$code,'state'=>$request['state'],'iss'=>$this->origin]);
    }

    public function deny(array $request): string {
        return self::withQuery($request['redirect_uri'],['error'=>'access_denied','error_description'=>'The account holder declined.','state'=>$request['state'],'iss'=>$this->origin]);
    }

    /** Token endpoint: authorization_code + PKCE -> a new API key. */
    public function token(array $post,DateTimeImmutable $now): array {
        if(($post['grant_type']??null)!=='authorization_code')throw new OAuthError('unsupported_grant_type','Only authorization_code is supported.');
        foreach(['code','redirect_uri','client_id','code_verifier'] as $f)if(!is_string($post[$f]??null)||$post[$f]==='')throw new OAuthError('invalid_request',"$f is required.");
        if(!preg_match('/^[A-Za-z0-9._~-]{43,128}$/D',$post['code_verifier']))throw new OAuthError('invalid_grant','Malformed code_verifier.');
        $client=$this->client($post['client_id']);if(!$client)throw new OAuthError('invalid_client','Unknown client_id.',401);
        $hash=hash('sha256',$post['code']);
        $q=$this->db->prepare('SELECT * FROM oauth_codes WHERE code_hash=?');$q->execute([$hash]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||$row['client_id']!==$client['client_id'])throw new OAuthError('invalid_grant','Unknown or foreign authorization code.');
        if($row['used_at']!==null){
            // Replay: the code may have been stolen; the key it produced is revoked.
            if($row['api_key_id']!==null)$this->db->prepare('UPDATE api_keys SET revoked_at=COALESCE(revoked_at,UTC_TIMESTAMP()) WHERE id=?')->execute([$row['api_key_id']]);
            throw new OAuthError('invalid_grant','Authorization code already used.');
        }
        if($now>new DateTimeImmutable($row['expires_at'],new DateTimeZone('UTC')))throw new OAuthError('invalid_grant','Authorization code expired.');
        if($row['redirect_uri']!==$post['redirect_uri'])throw new OAuthError('invalid_grant','redirect_uri does not match the authorization request.');
        if(isset($post['resource'])&&rtrim((string)$post['resource'],'/')!==$this->resource())throw new OAuthError('invalid_target','resource must be '.$this->resource());
        $challenge=rtrim(strtr(base64_encode(hash('sha256',$post['code_verifier'],true)),'+/','-_'),'=');
        if(!hash_equals($row['code_challenge'],$challenge))throw new OAuthError('invalid_grant','PKCE verification failed.');
        // Spend the code atomically; a concurrent second exchange loses here.
        $spend=$this->db->prepare('UPDATE oauth_codes SET used_at=? WHERE code_hash=? AND used_at IS NULL');$spend->execute([self::sql($now),$hash]);
        if($spend->rowCount()!==1)throw new OAuthError('invalid_grant','Authorization code already used.');
        $label=self::cut('MCP · '.$client['client_name'],60);
        $key=(new ApiKeys($this->db))->create((int)$row['user_id'],$label,$row['scope']);
        $this->db->prepare('UPDATE oauth_codes SET api_key_id=? WHERE code_hash=?')->execute([$key['key']['id'],$hash]);
        return ['access_token'=>$key['token'],'token_type'=>'Bearer','scope'=>$row['scope']];
    }

    public static function validRedirect(string $uri): bool {
        if(strlen($uri)>500||preg_match('/[\x00-\x20\x7f]/',$uri)||str_contains($uri,'#'))return false;
        $p=parse_url($uri);if(!$p||!isset($p['scheme']))return false;
        $scheme=strtolower($p['scheme']);
        if($scheme==='https')return isset($p['host'])&&$p['host']!==''&&!isset($p['user'])&&!isset($p['pass']);
        if($scheme==='http')return in_array(strtolower(trim($p['host']??'','[]')),['localhost','127.0.0.1','::1'],true)&&!isset($p['user']);
        // Private-use schemes of desktop apps (cursor://, vscode://, com.example.app:/cb).
        return (bool)preg_match('/^[a-z][a-z0-9+.-]*$/D',$scheme)&&!in_array($scheme,['javascript','data','file','vbscript','blob','about','ftp','ws','wss'],true);
    }

    /** Exact match, except that a loopback redirect may use any port (RFC 8252 7.3). */
    public static function matchRedirect(array $registered,string $uri): bool {
        if(in_array($uri,$registered,true))return true;
        $loop=static function(string $u):?string{$p=parse_url($u);if(!$p||strtolower($p['scheme']??'')!=='http'||!in_array(strtolower(trim($p['host']??'','[]')),['localhost','127.0.0.1','::1'],true))return null;
            return strtolower($p['host']).($p['path']??'').(isset($p['query'])?'?'.$p['query']:'');};
        $want=$loop($uri);if($want===null)return false;
        foreach($registered as $r)if($loop($r)===$want)return true;
        return false;
    }

    /** First $n characters (UTF-8) without the mbstring extension. */
    public static function cut(string $s,int $n): string {return preg_match('/^.{0,'.$n.'}/us',$s,$m)?$m[0]:'';}
    private static function withQuery(string $uri,array $params): string {
        $params=array_filter($params,fn($v)=>$v!==null);
        return $uri.(str_contains($uri,'?')?'&':'?').http_build_query($params,'','&',PHP_QUERY_RFC3986);
    }
    private static function sql(DateTimeImmutable $t): string {return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
}

/** An OAuth error answered as JSON ({error, error_description}). */
final class OAuthError extends \RuntimeException {
    public function __construct(public readonly string $error,string $description,public readonly int $status=400){parent::__construct($description);}
}
/** An authorization request that must not redirect (unknown client or redirect URI): shown to the person. */
final class OAuthPageError extends \RuntimeException {}
/** An authorization request error returned to the client's redirect URI. */
final class OAuthRedirect extends \RuntimeException {
    public function __construct(public readonly string $redirectUri,public readonly string $error,string $description,public readonly ?string $state,public readonly string $issuer){parent::__construct($description);}
    public function url(): string {
        $p=array_filter(['error'=>$this->error,'error_description'=>$this->getMessage(),'state'=>$this->state,'iss'=>$this->issuer],fn($v)=>$v!==null);
        return $this->redirectUri.(str_contains($this->redirectUri,'?')?'&':'?').http_build_query($p,'','&',PHP_QUERY_RFC3986);
    }
}
