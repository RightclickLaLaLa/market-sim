<?php
declare(strict_types=1);
namespace MarketSim;
/**
 * Small file cache for public results: many visitors asking at once trigger one computation per key and TTL, the
 * others wait on the lock and read the stored JSON. An optional validator rejects a stored value that is still
 * within the TTL but describes an older state (for example an earlier quote batch).
 */
final class ResultCache {
    public static function remember(string $key,int $ttl,callable $compute,?callable $valid=null): array {
        $file=self::file($key);
        $read=function()use($file,$ttl,$valid): ?array {
            if(!is_file($file)||filemtime($file)<=time()-$ttl)return null;
            $v=json_decode((string)@file_get_contents($file),true);
            return is_array($v)&&($valid===null||$valid($v))?$v:null;
        };
        if(($v=$read())!==null)return $v;
        $lock=fopen("$file.lock",'c');flock($lock,LOCK_EX);
        try{
            clearstatcache(true,$file);
            if(($v=$read())!==null)return $v;
            $value=$compute();$tmp="$file.".bin2hex(random_bytes(4));file_put_contents($tmp,json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            // Windows refuses to replace a file another process is reading; the value is still returned, just not stored.
            if(!@rename($tmp,$file))@unlink($tmp);
            return $value;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    /** Drops a stored value; the next remember() computes it again. */
    public static function forget(string $key): void {$file=self::file($key);if(is_file($file))@unlink($file);clearstatcache(true,$file);}
    /** Lowercase active schema name for $db, memoized once per PDO instance so cache keys never repeat SELECT DATABASE(). */
    public static function dbName(\PDO $db): string {
        static $names=new \WeakMap();
        return $names[$db]??=strtolower((string)$db->query('SELECT DATABASE()')->fetchColumn());
    }
    private static function file(string $key): string {
        if(!preg_match('/^[a-z0-9_.-]+$/',$key))throw new \InvalidArgumentException('cache key');
        $dir=dirname(__DIR__).'/storage/cache';if(!is_dir($dir))@mkdir($dir,0775,true);
        return "$dir/$key.json";
    }
}
