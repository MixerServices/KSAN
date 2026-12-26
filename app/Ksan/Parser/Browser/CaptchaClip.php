<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
/** Read-only CSS-pixel bounds; the actual page background is included, not fabricated. */
final class CaptchaClip
{
    public static function script(string $image,int $padding=5): string
    {
        $selector=json_encode($image,JSON_THROW_ON_ERROR);$padding=max(0,min(30,$padding));
        return 'const e=document.querySelector('.$selector.');if(!e)return null;const r=e.getBoundingClientRect(),p='.$padding.',x=Math.max(0,Math.floor(r.x+scrollX-p)),y=Math.max(0,Math.floor(r.y+scrollY-p)),right=Math.min(document.documentElement.scrollWidth,Math.ceil(r.right+scrollX+p)),bottom=Math.min(document.documentElement.scrollHeight,Math.ceil(r.bottom+scrollY+p));return {x,y,width:right-x,height:bottom-y,scale:1};';
    }
}
