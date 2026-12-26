<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
/** Remove only a Linux Chrome singleton belonging to a provably dead local PID. */
final class ProfileLock
{
    public static function removeStale(string $profile): bool
    {
        if(PHP_OS_FAMILY!=='Linux'||!function_exists('posix_kill')||!function_exists('posix_get_last_error'))return false;
        $lock=$profile.'/SingletonLock';if(!is_link($lock))return false;
        $target=readlink($lock);$host=gethostname();
        if(!is_string($target)||!is_string($host)||!preg_match('/^'.preg_quote($host,'/').'-([1-9][0-9]{0,9})$/D',$target,$m))return false;
        $pid=(int)$m[1];if($pid<=1||$pid>2147483647||@posix_kill($pid,0)||posix_get_last_error()!==3)return false;
        // Recheck identity and liveness immediately before unlink; no files outside this profile.
        clearstatcache(true,$lock);if(!is_link($lock)||readlink($lock)!==$target||@posix_kill($pid,0)||posix_get_last_error()!==3)return false;
        foreach(['SingletonSocket','SingletonCookie']as $name){$path=$profile.'/'.$name;if(is_link($path)&&!@unlink($path))return false;}
        return @unlink($lock);
    }
}
