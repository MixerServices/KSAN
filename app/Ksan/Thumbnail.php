<?php
declare(strict_types=1);
namespace App\Ksan;

/** Производные файлы на локальном диске. Размеры фиксированы, оригинал никогда не изменяется. */
final class Thumbnail
{
    public const SIZES=[64,320,960];
    public static function build(array $source,int $size): ?array
    {
        if(!in_array($size,self::SIZES,true))return null;
        $path=$source['path'];$info=@getimagesize($path);if(!$info)return null;
        if(max($info[0],$info[1])<=$size)return $source; // Маленький оригинал уже является миниатюрой.
        $root=dirname($path).'/.thumb-cache';
        if(!is_dir($root)&&!@mkdir($root,0775,true)&&!is_dir($root))return null;
        $hash=hash('sha256',$source['uid'].'|'.$source['sha256'].'|'.$size.'|jpeg-82');$out=$root.'/'.$hash.'.jpg';
        if(is_file($out)&&filesize($out)>0)return ['path'=>$out,'mime'=>'image/jpeg','uid'=>$hash.'.jpg'];
        if(!function_exists('imagecreatetruecolor')||!function_exists('imagejpeg'))return null;
        // Не декодируем растровое изображение, которое может исчерпать память рабочего процесса.
        $limit=ini_get('memory_limit');$bytes=(int)$limit;
        if(str_ends_with(strtolower($limit),'g'))$bytes*=1024**3;elseif(str_ends_with(strtolower($limit),'m'))$bytes*=1024**2;elseif(str_ends_with(strtolower($limit),'k'))$bytes*=1024;
        if($bytes>0&&memory_get_usage(true)+$info[0]*$info[1]*7+16*1024*1024>$bytes)return null;
        // Один замок на размер исключает параллельную генерацию одинаковой миниатюры.
        $lock=@fopen($root.'/'.$hash.'.lock','c');if(!$lock)return null;
        if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return is_file($out)?['path'=>$out,'mime'=>'image/jpeg','uid'=>$hash.'.jpg']:null;}
        $image=null;$canvas=null;$temp=null;
        try {
            if(is_file($out))return ['path'=>$out,'mime'=>'image/jpeg','uid'=>$hash.'.jpg'];
            $decoder=match($source['mime']){'image/png'=>'imagecreatefrompng','image/jpeg'=>'imagecreatefromjpeg','image/webp'=>'imagecreatefromwebp',default=>null};
            if(!$decoder||!function_exists($decoder)||!($image=@$decoder($path)))return null;
            $factor=min(1,$size/max($info[0],$info[1]));$w=max(1,(int)round($info[0]*$factor));$h=max(1,(int)round($info[1]*$factor));
            $canvas=imagecreatetruecolor($w,$h);imagefill($canvas,0,0,imagecolorallocate($canvas,255,255,255));
            if(!imagecopyresampled($canvas,$image,0,0,0,0,$w,$h,$info[0],$info[1]))return null;
            $temp=tempnam($root,'build-');if(!$temp||!imagejpeg($canvas,$temp,82))return null;
            @chmod($temp,0664);if(!rename($temp,$out))return null;$temp=null;
            return ['path'=>$out,'mime'=>'image/jpeg','uid'=>$hash.'.jpg'];
        }finally{unset($image,$canvas);if($temp&&is_file($temp))@unlink($temp);flock($lock,LOCK_UN);fclose($lock);}
    }
}
