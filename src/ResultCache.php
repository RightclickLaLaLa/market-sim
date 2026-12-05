<?php
declare(strict_types=1);
namespace MarketSim;
/**
 * Small file cache for public analysis results: many visitors opening the analysis page at once trigger one
 * computation per key and TTL, the others wait on the lock and read the stored JSON.
 */
final class ResultCache {
    public static function remember(string $key,int $ttl,callable $compute): array {
        if(!preg_match('/^[a-z0-9_.-]+$/',$key))throw new \InvalidArgumentException('cache key');
        $dir=dirname(__DIR__).'/storage/cache';if(!is_dir($dir))@mkdir($dir,0775,true);
        $file="$dir/$key.json";$fresh=fn()=>is_file($file)&&filemtime($file)>time()-$ttl;
        if($fresh()&&($v=json_decode((string)file_get_contents($file),true))!==null)return $v;
        $lock=fopen("$file.lock",'c');flock($lock,LOCK_EX);
        try{
            clearstatcache(true,$file);
            if($fresh()&&($v=json_decode((string)file_get_contents($file),true))!==null)return $v;
            $value=$compute();$tmp="$file.".bin2hex(random_bytes(4));file_put_contents($tmp,json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));rename($tmp,$file);
            return $value;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
