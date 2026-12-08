<?php
declare(strict_types=1);
namespace MarketSim;

/** 檔案快取：很多人同時問一樣的東西時只算一次，其他人等鎖、讀結果。 */
final class ResultCache {
    public static function remember(string $key, int $ttl, callable $compute, ?callable $valid = null): array {
        $file = self::file($key);
        $read = function () use ($file, $ttl, $valid): ?array {
            clearstatcache(true, $file);
            if (!is_file($file) || filemtime($file) <= time() - $ttl) return null;
            $value = json_decode((string)@file_get_contents($file), true);
            return is_array($value) && (!$valid || $valid($value)) ? $value : null;
        };
        if ($value = $read()) return $value;
        $lock = fopen("$file.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            if ($value = $read()) return $value;
            $value = $compute();
            $temp = "$file." . bin2hex(random_bytes(4));
            file_put_contents($temp, json($value));
            if (!@rename($temp, $file)) @unlink($temp); // Windows 不能換掉別人正在讀的檔案，這次就不存
            return $value;
        } finally {
            fclose($lock);
        }
    }

    public static function forget(string $key): void { @unlink(self::file($key)); }

    /** 資料庫名稱（放進快取的檔名，測試庫和正式庫才不會混在一起）。 */
    public static function dbName(Db $db): string {
        static $names = new \WeakMap();
        return $names[$db] ??= strtolower((string)$db->value('SELECT DATABASE()'));
    }

    public static function file(string $key): string {
        if (!preg_match('/^[a-z0-9_.-]+$/', $key)) throw new \InvalidArgumentException('cache key');
        $dir = dirname(__DIR__) . '/storage/cache';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        return "$dir/$key.json";
    }
}
