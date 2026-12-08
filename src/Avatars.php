<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Player avatars: either a built-in preset under public/avatars/presets/ ("p:<id>")
 * or a validated JPEG/PNG/WebP image stored in MySQL ("u:<16hex>") and served by public/avatar.php.
 */
final class Avatars {
    public const MAX_BYTES = 200_000;
    public const MAX_DIM = 1024;
    /** Preset id => [label, filename] under public/avatars/presets/. */
    public const PRESETS = [
        'classic' => ['經典', 'classic.jpg'],
        'firefly' => ['流螢', 'firefly.jpg'],
        'aha'     => ['啊哈', 'aha.jpg'],
        'aha2'    => ['啊哈★', 'aha2.jpg'],
        'claude'  => ['Claude', 'claude.svg'],
        'bull'    => ['紅盤', 'bull.svg'],
        'rocket'  => ['起飛', 'rocket.svg'],
        'whale'   => ['大戶', 'whale.svg'],
    ];

    public function __construct(private PDO $db) {}

    public static function migrate(PDO $db): void {
        if (!$db->query("SHOW COLUMNS FROM users LIKE 'avatar'")->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN avatar VARCHAR(64) NULL COMMENT 'p:<preset> or u:<token>'");
        }
        $db->exec("CREATE TABLE IF NOT EXISTS user_avatars (
            user_id BIGINT UNSIGNED PRIMARY KEY,
            token CHAR(16) NOT NULL UNIQUE,
            mime VARCHAR(32) NOT NULL,
            bytes MEDIUMBLOB NOT NULL,
            updated_at DATETIME NOT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT avatars_valid_mime CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp')),
            CONSTRAINT avatars_valid_size CHECK (OCTET_LENGTH(bytes) BETWEEN 64 AND 200000)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Atomically switches to a built-in preset (or null for initial letter) and removes any custom blob. */
    public function setPreset(int $userId, ?string $preset): ?string {
        if ($preset !== null && !isset(self::PRESETS[$preset])) {
            throw new GameError('找不到這個預設頭像。', 'invalid_avatar', 422);
        }
        $value = $preset === null ? null : 'p:' . $preset;
        $this->db->beginTransaction();
        try {
            // Canonical lock order: always lock users(id) before user_avatars to prevent AB-BA deadlocks with saveUpload().
            $this->db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
            $this->db->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$value, $userId]);
            $this->db->prepare('DELETE FROM user_avatars WHERE user_id = ?')->execute([$userId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $this->invalidate();
        return $value;
    }

    /** Validates and stores an uploaded JPEG/PNG/WebP image, returning "u:<token>". */
    public function saveUpload(int $userId, string $bytes, DateTimeImmutable $now): string {
        $len = strlen($bytes);
        if ($len < 64) {
            throw new GameError('圖片檔案空白或已損壞。', 'invalid_avatar', 422);
        }
        if ($len > self::MAX_BYTES) {
            throw new GameError('圖片太大，請換一張小一點的圖片。', 'avatar_too_large', 413);
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info) {
            throw new GameError('只支援 JPG、PNG 或 WebP 圖片。', 'invalid_avatar', 422);
        }
        [$width, $height, $type] = $info;
        $mime = match ($type) {
            IMAGETYPE_JPEG => str_starts_with($bytes, "\xFF\xD8\xFF") ? 'image/jpeg' : null,
            IMAGETYPE_PNG  => str_starts_with($bytes, "\x89PNG\r\n\x1A\n") ? 'image/png' : null,
            IMAGETYPE_WEBP => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' ? 'image/webp' : null,
            default        => null,
        };
        if ($mime === null) {
            throw new GameError('只支援 JPG、PNG 或 WebP 圖片。', 'invalid_avatar', 422);
        }
        if ($width < 16 || $height < 16 || $width > self::MAX_DIM || $height > self::MAX_DIM) {
            throw new GameError('圖片尺寸不合規定（需介於 16 至 ' . self::MAX_DIM . ' 像素）。', 'invalid_avatar', 422);
        }

        $token = bin2hex(random_bytes(8));
        $value = 'u:' . $token;
        $at = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $this->db->beginTransaction();
        try {
            // Canonical lock order: users(id) -> user_avatars (matches setPreset()).
            $this->db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
            $this->db->prepare(
                'INSERT INTO user_avatars(user_id, token, mime, bytes, updated_at)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE token = VALUES(token), mime = VALUES(mime), bytes = VALUES(bytes), updated_at = VALUES(updated_at)'
            )->execute([$userId, $token, $mime, $bytes, $at]);
            $this->db->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$value, $userId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $this->invalidate();
        return $value;
    }

    /** Reads a stored custom avatar by opaque 16-hex token, or null when missing. */
    public function readByToken(string $token): ?array {
        if (!preg_match('/^[0-9a-f]{16}$/', $token)) {
            return null;
        }
        $q = $this->db->prepare('SELECT mime, bytes FROM user_avatars WHERE token = ?');
        $q->execute([$token]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function invalidate(): void {
        GameService::publicChanged($this->db);
        ResultCache::forget('players-' . ResultCache::dbName($this->db));
    }
}
