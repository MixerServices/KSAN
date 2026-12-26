<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** Единственное место, которое превращает UID изображения в локальный путь. Удалённых загрузок нет. */
final class Media
{
    public const MIME=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
    public function __construct(private Db $db, private string $root, private int $maxBytes=5242880) {}

    public static function validUid(?string $uid): bool
    {
        return is_string($uid) && preg_match('/^[a-zA-Z0-9_-]{8,90}\.(?:png|jpe?g|webp)$/D',$uid)===1;
    }
    public static function placeholder(): string { return '/ksan/no-image.svg'; }
    public static function url(?string $uid,?int $size=null): string
    {
        if(!self::validUid($uid))return self::placeholder();
        // Контроллер при каждом чтении проверяет реальный файл и при исчезновении отдаёт заглушку.
        $prefix=function_exists('config')?trim((string)config('ksan.prefix','search'),'/'):'search';
        return '/'.$prefix.'/media/'.rawurlencode($uid).'/image'.(in_array($size,Thumbnail::SIZES,true)?'?size='.$size:'');
    }
    public static function picture(?string $uid=null,?string $thumb=null,string $alt=''): array
    {
        return ['url'=>self::url($uid),'thumb_url'=>self::url($thumb?:$uid,320),'alt'=>$alt];
    }
    public function file(string $uid,bool $includeDisabled=false): ?array
    {
        if(!self::validUid($uid))return null;
        $row=$this->db->one('SELECT uid,mime,bytes,sha256,enabled,deleted_at,moderation_status FROM media_assets WHERE uid=?',[$uid]);
        if(!$row||$row['deleted_at']!==null||(!$includeDisabled&&(!(int)$row['enabled']||$row['moderation_status']!=='published')))return null;
        clearstatcache(true,$this->root.'/'.$uid);
        $root=realpath($this->root);$path=$root?realpath($root.DIRECTORY_SEPARATOR.$uid):false;
        if(!$path||dirname($path)!==$root||!is_file($path)||!is_readable($path))return null;
        if(!isset(self::MIME[$row['mime']]))return null;
        return ['path'=>$path,'mime'=>$row['mime'],'uid'=>$uid,'sha256'=>$row['sha256']];
    }
    /** Только опубликованная активная связь разрешает общий кеш. UID без публичного владельца не кешируется. */
    public function publiclyReferenced(string $uid): bool
    {
        if(!self::validUid($uid)||!$this->file($uid))return false;
        return (bool)$this->db->value("SELECT (
            EXISTS(SELECT 1 FROM platforms WHERE status='published' AND logo_enabled=1 AND logo_uid=?)
            OR EXISTS(SELECT 1 FROM platform_photos f JOIN platforms p ON p.id=f.platform_id WHERE f.photo_uid=? AND f.enabled=1 AND p.status='published')
            OR EXISTS(SELECT 1 FROM sellers s WHERE s.photo_uid_override=? AND s.photo_enabled=1 AND s.status='published' AND EXISTS(SELECT 1 FROM visible_cards c WHERE c.seller_id=s.id))
            OR EXISTS(SELECT 1 FROM photos f JOIN media_assets source ON source.uid=f.photo_uid AND source.enabled=1 AND source.deleted_at IS NULL
                WHERE (f.photo_uid=? OR f.thumb_uid=?) AND f.enabled=1 AND (
                    EXISTS(SELECT 1 FROM visible_cards c WHERE c.id=f.card_id)
                    OR EXISTS(SELECT 1 FROM visible_offers o WHERE o.id=f.offer_id)
                    OR EXISTS(SELECT 1 FROM visible_offers o WHERE o.product_id=f.product_id)
                ))
            )",[$uid,$uid,$uid,$uid,$uid]);
    }
    /** Delete only this known local original and its fixed-size derivatives. No user paths. */
    public function erase(array $asset): bool
    {
        $uid=(string)($asset['uid']??'');if(!self::validUid($uid))throw new RuntimeException('MEDIA_UID');
        $root=realpath($this->root);if(!$root)return true;
        $path=$root.'/'.$uid;
        if(is_link($path))throw new RuntimeException('MEDIA_PATH');
        $ok=!is_file($path)||@unlink($path);
        if(is_link($root.'/.thumb-cache'))return false;
        foreach(Thumbnail::SIZES as $size){
            $hash=hash('sha256',$uid.'|'.$asset['sha256'].'|'.$size.'|jpeg-82');$thumb=$root.'/.thumb-cache/'.$hash.'.jpg';
            if(is_file($thumb)&&!is_link($thumb)&&!@unlink($thumb))$ok=false;
        }
        $derived=$root.'/.render-cache';
        if(is_link($derived)||is_link($derived.'/'.$uid))return false;
        $derived.='/'.$uid;
        if(is_dir($derived)){
            foreach(scandir($derived)?:[] as $name){
                if($name==='.'||$name==='..')continue;
                // All generated variants live under the known UID. Do not follow links.
                $file=$derived.'/'.$name;
                if(is_link($file)||!is_file($file)||!preg_match('/^[a-f0-9]{64}\.(?:png|lock)$/D',$name)||!@unlink($file))$ok=false;
            }
            if(!@rmdir($derived))$ok=false;
        }
        return $ok;
    }
    /** Принимается местный файл оператора; расширение и UID назначает сервер, не имя клиента. */
    public function import(string $source,?int $actor=null,?string $requestedUid=null,?string $displayName=null): array
    {
        if(!is_file($source)||!is_readable($source))throw new RuntimeException('MEDIA_FILE');
        $size=filesize($source);
        if(!$size||$size>$this->maxBytes)throw new RuntimeException('MEDIA_SIZE');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $info=@getimagesize($source);
        if(!isset(self::MIME[$mime])||!$info||($info['mime']??'')!==$mime)throw new RuntimeException('MEDIA_TYPE');
        [$w,$h]=$info;
        if($w<1||$h<1||$w>12000||$h>12000||$w*$h>24000000)throw new RuntimeException('MEDIA_DIMENSIONS');
        $uid=$requestedUid??bin2hex(random_bytes(16)).'.'.self::MIME[$mime];
        if(!self::validUid($uid)||!in_array(strtolower(pathinfo($uid,PATHINFO_EXTENSION)), $mime==='image/jpeg'?['jpg','jpeg']:[self::MIME[$mime]],true))throw new RuntimeException('MEDIA_UID');
        if(!is_dir($this->root)&&!@mkdir($this->root,0775,true)&&!is_dir($this->root))throw new RuntimeException('MEDIA_DIRECTORY');
        $dest=$this->root.'/'.$uid;
        if(file_exists($dest)||$this->db->value('SELECT 1 FROM media_assets WHERE uid=?',[$uid]))throw new RuntimeException('MEDIA_EXISTS');
        // Создание без перезаписи исключает подмену уже используемого изображения.
        $in=fopen($source,'rb');$out=@fopen($dest,'x+b');
        if(!$in||!$out){if(is_resource($in))fclose($in);throw new RuntimeException('MEDIA_WRITE');}
        try{if(stream_copy_to_stream($in,$out)!==$size)throw new RuntimeException('MEDIA_WRITE');}
        catch(\Throwable $e){fclose($in);fclose($out);@unlink($dest);throw $e;}
        fclose($in);fclose($out);@chmod($dest,0664);
        $displayName=Text::cut(basename(str_replace('\\','/',trim($displayName?:basename($source)))),180);
        $data=['display_name'=>$displayName,'uid'=>$uid,'mime'=>$mime,'bytes'=>$size,'width'=>$w,'height'=>$h,'sha256'=>hash_file('sha256',$dest),'created_by_admin_id'=>$actor,'created_at'=>gmdate('Y-m-d H:i:s')];
        try{$id=$this->db->insert('media_assets',$data);}catch(\Throwable $e){@unlink($dest);throw $e;}
        return ['id'=>$id]+$data;
    }
}
