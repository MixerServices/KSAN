<?php
declare(strict_types=1);
namespace App\Ksan;
use Illuminate\Http\Request;
/** Маршрут без web-сессии: общий кеш изображения не должен переносить Set-Cookie между людьми. */
final class MediaController
{
    public function __construct(private Media $media) {}
    public function __invoke(Request $request,string $uid)
    {
        $file=$this->media->file($uid);
        if(!$file)return response()->file(public_path('ksan/no-image.svg'),['Content-Type'=>'image/svg+xml','Cache-Control'=>'no-store','X-Ksan-Media-Cacheable'=>'0','X-Accel-Expires'=>'0','X-Content-Type-Options'=>'nosniff']);
        $size=(int)$request->query('size',0);
        $marked=null;
        try{if((bool)config('ksan.media_watermark.enabled',true))$marked=Watermark::build($file,$size,(string)config('ksan.media_watermark.text','ksan.ai'));}
        catch(\Throwable){ /* A renderer failure must not hide a valid original. */ }
        if($marked)$file=$marked;
        elseif(in_array($size,Thumbnail::SIZES,true))$file=Thumbnail::build($file,$size)??$file;
        $public=$this->media->publiclyReferenced($uid);
        $response=response()->file($file['path'],MediaCache::headers($file,$public,(int)config('ksan.media_http_cache_seconds',60)));
        // Не отправлять большой файл заново, но никогда не отвечать 304 до проверки его текущего состояния.
        if($public)$response->isNotModified($request);
        return $response;
    }
}
