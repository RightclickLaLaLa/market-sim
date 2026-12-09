<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/** 帳號：註冊、只填名字就開始、登入。密碼用 Argon2id 雜湊，資料庫裡看不到原文。 */
final class Users {
    public const NO_PASSWORD = '!'; // 只填名字的玩家沒有密碼，永遠不能用密碼登入
    public function __construct(private Db $db) {}

    public function register(string $name, string $username, string $password, bool $demo = false): array {
        $name = trim($name);
        $username = strtolower(trim($username));
        if (!preg_match('/^.{1,40}$/usD', $name)) throw new GameError('名稱要 1–40 個字。', 'invalid_name');
        self::checkUsername($username);
        if (strlen($password) < 8 || strlen($password) > 128) throw new GameError('密碼要 8–128 個字元。', 'invalid_password');
        return $this->create($name, $username, password_hash($password, PASSWORD_ARGON2ID), $demo) ?? throw new GameError('這個名稱有人用了，換一個，或直接登入。', 'username_exists', 409);
    }

    /** 只填名字：已有同名免密碼帳號就直接登入回去，否則新建（撞到密碼帳號才加數字）。 */
    public function quick(string $name): array {
        $name = trim(preg_replace('/[\p{C}\s]+/u', ' ', $name) ?? '');
        if (!preg_match('/^.{0,12}$/usD', $name)) throw new GameError('名字最多 12 個字。', 'invalid_name');
        if ($name !== '') {
            $existing = $this->db->value("SELECT id FROM users WHERE username=? AND password_hash=? AND role='player' AND is_demo=0", [strtolower($name), self::NO_PASSWORD]);
            if ($existing) return $this->get((int)$existing);
        }
        for ($try = 0; $try < 12; $try++) {
            $candidate = match (true) { $name === '' => '玩家' . random_int(1000, 9999), $try === 0 => $name, default => $name . random_int(2, $try < 6 ? 99 : 9999) };
            if ($user = $this->create($candidate, strtolower($candidate), self::NO_PASSWORD)) return $user;
        }
        throw new GameError('這個名字很多人用，換一個試試。', 'username_exists', 409);
    }

    public function login(string $username, string $password): array {
        $user = $this->db->row('SELECT id,password_hash FROM users WHERE username=? AND is_demo=0', [strtolower(trim($username))]);
        // 帳號不存在也照樣比對一次，讓外人無法從回應時間猜出有哪些帳號
        $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $tooLong = str_starts_with($hash, '$2y$') && strlen($password) > 72;
        if (!password_verify($password, $hash) || !$user || $tooLong) throw new GameError('名稱或密碼不正確。', 'bad_login', 401);
        if (password_needs_rehash($hash, PASSWORD_ARGON2ID)) $this->db->run('UPDATE users SET password_hash=? WHERE id=?', [password_hash($password, PASSWORD_ARGON2ID), $user['id']]);
        return $this->get($user['id']);
    }

    public function get(int $id): ?array {
        $user = $this->db->row("SELECT id,name,username,is_demo,role,avatar,password_hash='!' AS quick FROM users WHERE id=?", [$id]);
        return $user ? ['is_demo' => (bool)$user['is_demo'], 'quick' => (bool)$user['quick']] + $user : null;
    }

    public static function checkUsername(string $username): void {
        if (!preg_match('/^\P{Cc}{1,40}$/uD', $username)) throw new GameError('名稱要 1–40 個字，不能有控制字元。', 'invalid_username');
    }

    private function create(string $name, string $username, string $hash, bool $demo = false): ?array {
        try {
            return $this->get($this->db->insert('users', ['name' => $name, 'username' => $username, 'password_hash' => $hash, 'is_demo' => (int)$demo]));
        } catch (\PDOException $e) {
            if ($e->errorInfo[1] === 1062) return null; // 名稱重複
            throw $e;
        }
    }
}

/** 大頭貼：預設圖（p:名稱）或玩家上傳的圖（u:隨機代碼，圖片存在 users 表）。 */
final class Avatars {
    public const MAX_BYTES = 200_000;
    public const MAX_DIM = 1024;
    public const PRESETS = [
        'classic' => ['帥哥', 'classic.jpg'], 'didi' => ['弟弟', 'didi.jpg'], 'gege' => ['哥哥', 'gege.jpg'], 'gushen' => ['股神', 'gushen.jpg'],
        'laoren' => ['老人', 'laoren.jpg'], 'firefly' => ['流螢', 'firefly.jpg'], 'aha2' => ['啊哈★', 'aha2.jpg'], 'claude' => ['Claude', 'claude.svg'],
        'needmoney' => ['我需要錢', 'needmoney.jpg'], 'pray' => ['拜託漲', 'pray.jpg'],
    ];
    private const TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    public function __construct(private Db $db) {}

    public function setPreset(int $userId, ?string $preset): ?string {
        if ($preset !== null && !isset(self::PRESETS[$preset])) throw new GameError('找不到這個預設頭像。', 'invalid_avatar');
        return $this->save($userId, $preset === null ? null : "p:$preset");
    }

    public function saveUpload(int $userId, string $bytes): string {
        if (strlen($bytes) > self::MAX_BYTES) throw new GameError('圖片太大了，換一張小一點的。', 'avatar_too_large', 413);
        [$width, $height, $type] = (strlen($bytes) >= 64 ? @getimagesizefromstring($bytes) : null) ?: [0, 0, 0];
        $mime = self::TYPES[$type] ?? throw new GameError('只支援 JPG、PNG 或 WebP 圖片。', 'invalid_avatar');
        if (min($width, $height) < 16 || max($width, $height) > self::MAX_DIM) throw new GameError('圖片大小不對，邊長要在 16 到 ' . self::MAX_DIM . ' 像素之間。', 'invalid_avatar');
        return $this->save($userId, 'u:' . bin2hex(random_bytes(8)), $mime, $bytes);
    }

    public function readByToken(string $token): ?array {
        return $this->db->row('SELECT avatar_mime mime,avatar_bytes bytes FROM users WHERE avatar=? AND avatar_bytes IS NOT NULL', ["u:$token"]);
    }

    private function save(int $userId, ?string $avatar, ?string $mime = null, ?string $bytes = null): ?string {
        $this->db->run('UPDATE users SET avatar=?,avatar_mime=?,avatar_bytes=? WHERE id=?', [$avatar, $mime, $bytes, $userId]);
        GameService::publicChanged($this->db);
        ResultCache::forget('players-' . ResultCache::dbName($this->db));
        return $avatar;
    }
}

/** 登入次數限制：10 分鐘內同一帳號 10 次、同一來源 300 次（全班共用一個 IP）。存在檔案裡，不佔資料表。 */
final class AuthLimits {
    public int $retryAfter = 600;
    public const ACCOUNT_LIMIT = 10;
    public const SOURCE_LIMIT = 300;
    private string $file;

    public function __construct(Db $db) { $this->file = ResultCache::file('auth-limits-' . ResultCache::dbName($db)); }

    public function attempt(string $username, string $source, DateTimeImmutable $now): void {
        $time = $now->getTimestamp();
        $this->change(function (array $state) use ($username, $source, $time): array {
            $state = array_filter($state, fn($v) => $time - $v['win'] < 600);
            foreach ([self::account($username) => self::ACCOUNT_LIMIT, hash('sha256', "source:$source") => self::SOURCE_LIMIT] as $key => $limit) {
                $state[$key] ??= ['n' => 0, 'win' => $time];
                if (++$state[$key]['n'] > $limit) {
                    $this->retryAfter = max(1, 600 - $time + $state[$key]['win']);
                    throw new GameError('試太多次了，等一下再試。', 'auth_rate_limited', 429);
                }
            }
            return $state;
        });
    }

    public function clearUsername(string $username): void { $this->change(fn(array $state) => array_diff_key($state, [self::account($username) => 1])); }

    public static function resetFile(): void { array_map('unlink', glob(dirname(__DIR__) . '/storage/cache/auth-limits-*.json') ?: []); }

    private static function account(string $username): string { return hash('sha256', 'account:' . strtolower(trim($username))); }

    private function change(callable $update): void {
        $lock = fopen("$this->file.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            file_put_contents($this->file, json($update(json_decode((string)@file_get_contents($this->file), true) ?: [])));
        } finally {
            fclose($lock);
        }
    }
}

/** 登入紀錄與目前在線的玩家。 */
final class LoginLog {
    public const ONLINE_SECONDS = 120;
    public const SEEN_SECONDS = 45;
    public function __construct(private Db $db) {}

    public function record(int $userId, string $kind, string $userAgent, DateTimeImmutable $now): void {
        $this->db->insert('audit_log', ['category' => 'login', 'user_id' => $userId, 'meta' => json(['kind' => $kind, 'device' => self::device($userAgent)]), 'created_at' => stamp($now)]);
        $this->seen($userId, $now);
    }

    public function seen(int $userId, DateTimeImmutable $now): void { $this->db->run('UPDATE users SET last_seen_at=? WHERE id=?', [stamp($now), $userId]); }

    /** 管理員看的登入紀錄。 */
    public function admin(int $userId, DateTimeImmutable $now): array {
        Check::admin($this->db, $userId);
        $rows = $this->db->rows("SELECT u.name,a.meta->>'$.kind' kind,a.meta->>'$.device' device,a.created_at at,u.last_seen_at FROM audit_log a JOIN users u ON u.id=a.user_id WHERE a.category='login' ORDER BY a.id DESC LIMIT 100");
        return [
            'online' => $this->db->value('SELECT COUNT(*) FROM users WHERE last_seen_at>=?', [$this->onlineSince($now)]),
            'today' => $this->db->value("SELECT COUNT(DISTINCT user_id) FROM audit_log WHERE category='login' AND created_at>=?", [stamp(taipeiDay($now))]),
            'logins' => array_map(fn($r) => ['at' => iso($r['at']), 'last_seen_at' => iso($r['last_seen_at'])] + $r, $rows),
        ];
    }

    /** 大家都看得到的在線名單。 */
    public function present(DateTimeImmutable $now): array {
        $rows = $this->db->rows('SELECT u.name,u.avatar FROM users u JOIN memberships m ON m.user_id=u.id AND m.competition_id=1 WHERE u.last_seen_at>=? AND u.is_demo=0 AND u.username IS NOT NULL ORDER BY u.id', [$this->onlineSince($now)]);
        return ['players' => array_column($rows, 'name'), 'avatars' => array_filter(array_column($rows, 'avatar', 'name'))];
    }

    private function onlineSince(DateTimeImmutable $now): string { return stamp($now->modify('-' . self::ONLINE_SECONDS . ' seconds')); }

    public static function device(string $userAgent): string {
        return match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone', str_contains($userAgent, 'iPad') => 'iPad', str_contains($userAgent, 'Android') => 'Android',
            (bool)preg_match('/Windows|Macintosh|X11|CrOS/', $userAgent) => '電腦', default => '其他',
        };
    }
}
