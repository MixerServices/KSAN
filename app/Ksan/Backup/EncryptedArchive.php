<?php
declare(strict_types=1);
namespace App\Ksan\Backup;
/** Versioned, authenticated streaming envelope. No unauthenticated plaintext is published. */
final class EncryptedArchive
{
    private const MAGIC="KSANENC\x01";
    private const CHUNK=1048576;
    private const OPS=3;
    private const MEMORY=67108864;
    public static function password(#[\SensitiveParameter] string $password): void
    {
        $n=preg_match_all('/./us',$password);
        if($n===false||$n<12||$n>128||preg_match('/[\x00-\x1f\x7f]/',$password))throw new \RuntimeException('BACKUP_PASSWORD_LENGTH');
        if(!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'))throw new \RuntimeException('BACKUP_SODIUM_REQUIRED');
    }
    private static function write($fp,string $data): void
    {for($offset=0,$size=strlen($data);$offset<$size;){$n=fwrite($fp,substr($data,$offset));if(!$n)throw new \RuntimeException('BACKUP_WRITE');$offset+=$n;}}
    private static function read($fp,int $size): string
    {
        $s='';while(strlen($s)<$size){$part=fread($fp,$size-strlen($s));if($part===false||$part==='')throw new \RuntimeException('BACKUP_ENCRYPTED_TRUNCATED');$s.=$part;}return $s;
    }
    private static function key(#[\SensitiveParameter] string $password,string $salt): string
    {return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,$password,$salt,self::OPS,self::MEMORY,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);}
    public function encrypt(string $source,string $destination,#[\SensitiveParameter] string $password,int $limit,?\Closure $check=null): void
    {
        self::password($password);$this->transform($source,$destination,$password,$limit,true,$check);
    }
    public function decrypt(string $source,string $destination,#[\SensitiveParameter] string $password,int $limit,?\Closure $check=null): void
    {
        self::password($password);$this->transform($source,$destination,$password,$limit,false,$check);
    }
    private function transform(string $source,string $destination,#[\SensitiveParameter] string $password,int $limit,bool $encrypt,?\Closure $check): void
    {
        if(is_link($source)||!is_file($source)||file_exists($destination)||is_link($destination))throw new \RuntimeException('BACKUP_UNSAFE_PATH');
        $in=fopen($source,'rb');if(!$in)throw new \RuntimeException('BACKUP_READ');$old=umask(0077);$out=fopen($destination,'xb');umask($old);
        if(!$out){fclose($in);throw new \RuntimeException('BACKUP_WRITE');}chmod($destination,0600);$ok=false;$state=null;$key=null;
        try{
            $bytes=0;
            if($encrypt){
                $salt=random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);$key=self::key($password,$salt);[$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
                $prefix=self::MAGIC.$salt.$header;self::write($out,$prefix);
                while(!feof($in)){
                    if($check)$check();$plain=fread($in,self::CHUNK);if($plain===false)throw new \RuntimeException('BACKUP_READ');if($plain==='')break;
                    $bytes+=strlen($plain);if($bytes>$limit)throw new \RuntimeException('BACKUP_SIZE_LIMIT');
                    $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$plain,$prefix,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                    self::write($out,pack('N',strlen($cipher)).$cipher);
                }
                $final=sodium_crypto_secretstream_xchacha20poly1305_push($state,'',$prefix,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);self::write($out,pack('N',strlen($final)).$final);
            }else{
                $magic=self::read($in,strlen(self::MAGIC));if(!hash_equals(self::MAGIC,$magic))throw new \RuntimeException('BACKUP_ENCRYPTED_FORMAT');
                $salt=self::read($in,SODIUM_CRYPTO_PWHASH_SALTBYTES);$header=self::read($in,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);$prefix=$magic.$salt.$header;
                $key=self::key($password,$salt);$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($header,$key);
                while(true){
                    if($check)$check();$length=unpack('Nlength',self::read($in,4))['length'];
                    if($length<SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES||$length>self::CHUNK+SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)throw new \RuntimeException('BACKUP_ENCRYPTED_FORMAT');
                    $result=sodium_crypto_secretstream_xchacha20poly1305_pull($state,self::read($in,$length),$prefix);
                    if($result===false)throw new \RuntimeException('BACKUP_PASSWORD_OR_CORRUPTION');[$plain,$tag]=$result;
                    if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL){if($plain!==''||fread($in,1)!=='')throw new \RuntimeException('BACKUP_ENCRYPTED_FORMAT');break;}
                    if($tag!==SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE)throw new \RuntimeException('BACKUP_ENCRYPTED_FORMAT');
                    $bytes+=strlen($plain);if($bytes>$limit)throw new \RuntimeException('BACKUP_SIZE_LIMIT');self::write($out,$plain);
                }
            }
            if(!fflush($out))throw new \RuntimeException('BACKUP_WRITE');$ok=true;
        }finally{
            if(is_string($state))sodium_memzero($state);if(is_string($key))sodium_memzero($key);sodium_memzero($password);fclose($in);fclose($out);if(!$ok)@unlink($destination);
        }
    }
}
