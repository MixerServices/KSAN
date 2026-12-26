<?php
declare(strict_types=1);
namespace App\Ksan;
/** Заголовки ограниченного HTTP-кеша; доступ к оригиналу проверяется ДО ETag/304. */
final class MediaCache
{
    public static function headers(array $file,bool $public,int $seconds): array
    {
        $seconds=max(0,min(300,$seconds));$cacheable=$public&&$seconds>0;
        $mtime=(int)(@filemtime($file['path'])?:0);$size=(int)(@filesize($file['path'])?:0);
        $etag=hash('sha256',($file['uid']??'').'|'.basename($file['path']).'|'.($file['sha256']??'').'|'.$mtime.'|'.$size.'|image-v28');
        return ['Content-Type'=>$file['mime'],'Content-Disposition'=>'inline; filename="'.$file['uid'].'"',
            'Cache-Control'=>$cacheable?'public, max-age='.$seconds.', s-maxage='.$seconds.', must-revalidate':'private, no-store',
            'ETag'=>'"'.$etag.'"','Last-Modified'=>gmdate('D, d M Y H:i:s',$mtime).' GMT',
            'X-Ksan-Media-Cacheable'=>$cacheable?'1':'0','X-Accel-Expires'=>$cacheable?(string)$seconds:'0',
            'X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; sandbox"];
    }
}
