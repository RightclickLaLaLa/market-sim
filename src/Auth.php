<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Accounts: registration, quick-join by name, Argon2id login and profile reads. */
final class Users {
    public const NO_PASSWORD = '!';
    public function __construct(private PDO $db) {}

    public function register(string $name, string $username, string $password, bool $demo = false): array {
        $name = trim($name);
        $username = strtolower(trim($username));
        $length = preg_match_all('/./us', $name);
        if ($length === false || $length < 1 || $length > 40) throw new GameError('名稱請填寫 1–40 個字。', 'invalid_name');
        if (!preg_match('/^.{1,40}$/usD', $username) || preg_match('/\p{Cc}/u', $username)) throw new GameError('名稱請填寫 1–40 個字，且不可包含控制字元。', 'invalid_username');
        if (strlen($password) < 8 || strlen($password) > 128) throw new GameError('密碼請使用 8–128 個字元。', 'invalid_password');
        try {
            $this->db->prepare('INSERT INTO users(name,username,password_hash,is_demo) VALUES(?,?,?,?)')
                ->execute([$name, $username, password_hash($password, PASSWORD_ARGON2ID), (int)$demo]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) throw new GameError('此名稱已被使用，名稱不可重複；請改用其他名稱或登入。', 'username_exists', 409);
            throw $e;
        }
        return $this->get((int)$this->db->lastInsertId());
    }

    public function quick(string $name): array {
        $name = trim(preg_replace('/[\p{C}\s]+/u', ' ', $name) ?? '');
        if (!preg_match('/^.{0,12}$/usD', $name)) throw new GameError('名字最多 12 個字。', 'invalid_name');
        for ($try = 0; $try < 12; $try++) {
            $candidate = $name === '' ? '玩家' . random_int(1000, 9999) : ($try === 0 ? $name : $name . random_int(2, $try < 6 ? 99 : 9999));
            try {
                $this->db->prepare('INSERT INTO users(name,username,password_hash) VALUES(?,?,?)')->execute([$candidate, strtolower($candidate), self::NO_PASSWORD]);
                return $this->get((int)$this->db->lastInsertId());
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
            }
        }
        throw new GameError('這個名字很多人用，換一個試試。', 'username_exists', 409);
    }

    public function login(string $username, string $password): array {
        $q = $this->db->prepare('SELECT id, password_hash, is_demo, username FROM users WHERE username=?');
        $q->execute([strtolower(trim($username))]);
        $user = $q->fetch(PDO::FETCH_ASSOC);
        $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $legacyTooLong = str_starts_with($hash, '$2y$') && strlen($password) > 72;
        if (!password_verify($password, $hash) || !$user || $legacyTooLong || $user['is_demo'] || $user['username'] === null) {
            throw new GameError('名稱或密碼不正確。', 'bad_login', 401);
        }
        if (password_needs_rehash($hash, PASSWORD_ARGON2ID)) {
            $this->db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_ARGON2ID), $user['id']]);
        }
        return $this->get((int)$user['id']);
    }

    public function get(int $id): ?array {
        $q = $this->db->prepare("SELECT id,name,username,is_demo,role,avatar,password_hash='!' AS quick FROM users WHERE id=?");
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $row['id'] = (int)$row['id'];
        $row['is_demo'] = (bool)$row['is_demo'];
        $row['quick'] = (bool)$row['quick'];
        return $row;
    }
}

/**
 * Player avatars stored directly on the users row (single-row atomic UPDATE; no separate user_avatars table or multi-table lock).
 */
final class Avatars {
    public const MAX_BYTES = 200_000;
    public const MAX_DIM = 1024;
    public const PRESETS = [
        'classic' => ['經典', 'classic.jpg'], 'firefly' => ['流螢', 'firefly.jpg'],
        'aha' => ['啊哈', 'aha.jpg'], 'aha2' => ['啊哈★', 'aha2.jpg'],
        'claude' => ['Claude', 'claude.svg'], 'bull' => ['紅盤', 'bull.svg'],
        'rocket' => ['起飛', 'rocket.svg'], 'whale' => ['大戶', 'whale.svg'],
    ];

    public function __construct(private PDO $db) {}
    public static function migrate(PDO $db): void { Schema::migrate($db); }

    public function setPreset(int $userId, ?string $preset): ?string {
        if ($preset !== null && !isset(self::PRESETS[$preset])) {
            throw new GameError('找不到這個預設頭像。', 'invalid_avatar', 422);
        }
        $value = $preset === null ? null : 'p:' . $preset;
        $this->db->prepare('UPDATE users SET avatar=?, avatar_token=NULL, avatar_mime=NULL, avatar_bytes=NULL, avatar_updated_at=NULL WHERE id=?')
            ->execute([$value, $userId]);
        $this->invalidate();
        return $value;
    }

    public function saveUpload(int $userId, string $bytes, DateTimeImmutable $now): string {
        $len = strlen($bytes);
        if ($len < 64) throw new GameError('圖片檔案空白或已損壞。', 'invalid_avatar', 422);
        if ($len > self::MAX_BYTES) throw new GameError('圖片太大，請換一張小一點的圖片。', 'avatar_too_large', 413);
        $info = @getimagesizefromstring($bytes);
        if (!$info) throw new GameError('只支援 JPG、PNG 或 WebP 圖片。', 'invalid_avatar', 422);
        [$width, $height, $type] = $info;
        $mime = match ($type) {
            IMAGETYPE_JPEG => str_starts_with($bytes, "\xFF\xD8\xFF") ? 'image/jpeg' : null,
            IMAGETYPE_PNG => str_starts_with($bytes, "\x89PNG\r\n\x1A\n") ? 'image/png' : null,
            IMAGETYPE_WEBP => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' ? 'image/webp' : null,
            default => null,
        };
        if ($mime === null) throw new GameError('只支援 JPG、PNG 或 WebP 圖片。', 'invalid_avatar', 422);
        if ($width < 16 || $height < 16 || $width > self::MAX_DIM || $height > self::MAX_DIM) {
            throw new GameError('圖片尺寸不合規定（需介於 16 至 ' . self::MAX_DIM . ' 像素）。', 'invalid_avatar', 422);
        }
        $token = bin2hex(random_bytes(8));
        $value = 'u:' . $token;
        $at = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->db->prepare('UPDATE users SET avatar=?, avatar_token=?, avatar_mime=?, avatar_bytes=?, avatar_updated_at=? WHERE id=?')
            ->execute([$value, $token, $mime, $bytes, $at, $userId]);
        $this->invalidate();
        return $value;
    }

    public function readByToken(string $token): ?array {
        if (!preg_match('/^[0-9a-f]{16}$/', $token)) return null;
        $q = $this->db->prepare('SELECT avatar_mime AS mime, avatar_bytes AS bytes FROM users WHERE avatar_token=?');
        $q->execute([$token]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return ($row && $row['mime'] !== null && $row['bytes'] !== null) ? $row : null;
    }

    private function invalidate(): void {
        GameService::publicChanged($this->db);
        ResultCache::forget('players-' . ResultCache::dbName($this->db));
    }
}

/**
 * Persistent login/registration throttle backed by an atomic flock() JSON file (zero DB table overhead).
 */
final class AuthLimits {
    public int $retryAfter = 600;
    public const ACCOUNT_LIMIT = 10;
    public const SOURCE_LIMIT = 300;
    private string $file;

    public function __construct(PDO $db) {
        $dir = dirname(__DIR__) . '/storage/cache';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $this->file = $dir . '/auth-limits-' . ResultCache::dbName($db) . '.json';
    }

    public function attempt(string $username, string $source, DateTimeImmutable $now): void {
        $ts = $now->getTimestamp();
        $limits = [
            hash('sha256', 'account:' . strtolower(trim($username))) => self::ACCOUNT_LIMIT,
            hash('sha256', 'source:' . $source) => self::SOURCE_LIMIT,
        ];
        $this->mutate(function (array &$state) use ($limits, $ts): void {
            foreach ($state as $k => $v) if ($ts - ($v['at'] ?? 0) > 3600) unset($state[$k]);
            $next = [];
            foreach ($limits as $hash => $limit) {
                $row = $state[$hash] ?? null;
                $elapsed = $row ? ($ts - (int)$row['win']) : 600;
                $count = $elapsed >= 600 ? 0 : (int)$row['n'];
                if ($count >= $limit) {
                    $this->retryAfter = max(1, 600 - $elapsed);
                    throw new GameError('登入或註冊嘗試過於頻繁，請稍後再試。', 'auth_rate_limited', 429);
                }
                $next[$hash] = ['n' => $count + 1, 'win' => $elapsed >= 600 ? $ts : (int)$row['win'], 'at' => $ts];
            }
            foreach ($next as $hash => $entry) $state[$hash] = $entry;
        });
    }

    public function clearUsername(string $username): void {
        $this->clearKeys([hash('sha256', 'account:' . strtolower(trim($username)))]);
    }

    public function clearKeys(array $hashes): void {
        $this->mutate(function (array &$state) use ($hashes): void {
            foreach ($hashes as $h) unset($state[$h]);
        });
    }

    public static function resetFile(?string $dbName = null): void {
        $dir = dirname(__DIR__) . '/storage/cache';
        foreach (glob($dir . '/auth-limits-' . ($dbName ?? '*') . '.json') ?: [] as $f) @unlink($f);
    }

    private function mutate(callable $fn): void {
        $lock = fopen($this->file . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $state = is_file($this->file) ? (json_decode((string)@file_get_contents($this->file), true) ?: []) : [];
            $fn($state);
            file_put_contents($this->file, json_encode($state, JSON_THROW_ON_ERROR));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** Sign-in history & online player presence backed by the unified audit_log table (category='login'). */
final class LoginLog {
    public const KINDS = ['quick', 'register', 'login'];
    public const ONLINE_SECONDS = 120;
    public const SEEN_SECONDS = 45;

    public function __construct(private PDO $db) {}
    public static function migrate(PDO $db): void { Schema::migrate($db); }

    public function record(int $userId, string $kind, string $userAgent, DateTimeImmutable $now): void {
        $meta = json_encode(['kind' => $kind, 'device' => self::device($userAgent)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->db->prepare("INSERT INTO audit_log(category,user_id,meta,created_at) VALUES('login',?,?,?)")
            ->execute([$userId, $meta, $this->stamp($now)]);
        $this->seen($userId, $now);
    }

    public function seen(int $userId, DateTimeImmutable $now): void {
        $this->db->prepare('UPDATE users SET last_seen_at=? WHERE id=?')->execute([$this->stamp($now), $userId]);
    }

    public function admin(int $userId, DateTimeImmutable $now): array {
        if (((new Users($this->db))->get($userId)['role'] ?? '') !== 'admin') {
            throw new GameError('只有管理員可以使用此功能。', 'admin_required', 403);
        }
        $today = $now->setTimezone(new DateTimeZone('Asia/Taipei'))->setTime(0, 0);
        $count = function (string $sql, DateTimeImmutable $at): int {
            $q = $this->db->prepare($sql);
            $q->execute([$this->stamp($at)]);
            return (int)$q->fetchColumn();
        };
        $rows = $this->db->query("SELECT a.meta, a.created_at, u.name, u.last_seen_at FROM audit_log a JOIN users u ON u.id=a.user_id WHERE a.category='login' ORDER BY a.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        $iso = fn(?string $t) => $t === null ? null : (new DateTimeImmutable(substr($t, 0, 19), new DateTimeZone('UTC')))->format(DATE_ATOM);
        return [
            'online' => $count('SELECT COUNT(*) FROM users WHERE last_seen_at>=?', $now->modify('-' . self::ONLINE_SECONDS . ' seconds')),
            'today' => $count("SELECT COUNT(DISTINCT user_id) FROM audit_log WHERE category='login' AND created_at>=?", $today),
            'logins' => array_map(function (array $r) use ($iso): array {
                $m = json_decode($r['meta'], true) ?: [];
                return ['name' => $r['name'], 'kind' => $m['kind'] ?? 'login', 'device' => $m['device'] ?? '其他', 'at' => $iso($r['created_at']), 'last_seen_at' => $iso($r['last_seen_at'])];
            }, $rows),
        ];
    }

    public function present(DateTimeImmutable $now): array {
        $q = $this->db->prepare('SELECT u.name, u.avatar FROM users u JOIN memberships m ON m.user_id=u.id AND m.competition_id=1 WHERE u.last_seen_at>=? AND u.is_demo=0 AND u.username IS NOT NULL ORDER BY u.id');
        $q->execute([$this->stamp($now->modify('-' . self::ONLINE_SECONDS . ' seconds'))]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $avatars = [];
        foreach ($rows as $r) if ($r['avatar'] !== null) $avatars[$r['name']] = $r['avatar'];
        return ['players' => array_column($rows, 'name'), 'avatars' => $avatars];
    }

    public static function device(string $userAgent): string {
        return match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone', str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'Android') => 'Android',
            (bool)preg_match('/Windows|Macintosh|X11|CrOS/', $userAgent) => '電腦', default => '其他',
        };
    }

    private function stamp(DateTimeImmutable $t): string { return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
}
