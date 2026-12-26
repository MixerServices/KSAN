<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
/** RFC 6238: SHA-1, 30 секунд, 6 цифр; код привязан к временному шагу. */
final class Totp
{
    public static function secret(): string { return self::base32(random_bytes(20)); }
    public static function base32(string $bytes): string
    {
        $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$buffer=0;$bits=0;$out='';
        foreach(unpack('C*',$bytes) as $b){$buffer=($buffer<<8)|$b;$bits+=8;while($bits>=5){$bits-=5;$out.=$alphabet[($buffer>>$bits)&31];}$buffer&=(1<<$bits)-1;}
        if($bits)$out.=$alphabet[($buffer<<(5-$bits))&31];return $out;
    }
    private static function decode(#[\SensitiveParameter] string $secret): string
    {
        if(!preg_match('/^[A-Z2-7]{16,128}$/D',$secret))throw new \RuntimeException('TOTP_SECRET_INVALID');
        $buffer=0;$bits=0;$out='';
        foreach(str_split($secret) as $c){$buffer=($buffer<<5)|strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',$c);$bits+=5;if($bits>=8){$bits-=8;$out.=chr(($buffer>>$bits)&255);}$buffer&=(1<<$bits)-1;}
        return $out;
    }
    public static function code(#[\SensitiveParameter] string $secret,int $counter,int $digits=6,string $algorithm='sha1'): string
    {
        if($counter<0||!in_array($digits,[6,8],true)||!in_array($algorithm,['sha1','sha256','sha512'],true))throw new \InvalidArgumentException('TOTP_ARGUMENTS');
        $mac=hash_hmac($algorithm,pack('N2',intdiv($counter,4294967296),$counter&0xffffffff),self::decode($secret),true);
        $offset=ord($mac[strlen($mac)-1])&15;$value=unpack('N',substr($mac,$offset,4))[1]&0x7fffffff;
        return str_pad((string)($value%(10**$digits)),$digits,'0',STR_PAD_LEFT);
    }
    public static function match(#[\SensitiveParameter] string $secret,#[\SensitiveParameter] string $code,int $now, int $last=-1): ?int
    {
        if(!preg_match('/^\d{6}$/D',$code))return null;$step=intdiv($now,30);
        foreach([$step,$step-1,$step+1] as $counter)if($counter>=0&&$counter>$last&&hash_equals(self::code($secret,$counter),$code))return $counter;
        return null;
    }
    public static function uri(string $login,#[\SensitiveParameter] string $secret): string
    { return 'otpauth://totp/'.rawurlencode('KSAN:'.$login).'?secret='.rawurlencode($secret).'&issuer=KSAN&algorithm=SHA1&digits=6&period=30'; }
}
