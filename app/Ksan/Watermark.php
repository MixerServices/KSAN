<?php
declare(strict_types=1);
namespace App\Ksan;

/** PHP-only presentation derivative. The downloaded original is never modified. */
final class Watermark
{
    public static function available(): bool {return function_exists('imagecreatefromstring')&&function_exists('imagepng');}
    public static function font(): ?string
    {
        foreach(['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf','/usr/share/fonts/dejavu-sans-fonts/DejaVuSans.ttf','/usr/share/fonts/TTF/DejaVuSans.ttf']as $path)if(is_readable($path))return $path;
        return null;
    }
    public static function build(array $source,int $size,string $text): ?array
    {
        $text=Text::cut(trim(preg_replace('/[\x00-\x1f\x7f]/u','',$text)??''),80);
        if(strtolower($text)==='ksan.ai')$text='KSAN.AI';
        if($text===''||!self::available())return null;
        $info=@getimagesize($source['path']);if(!$info||$info[0]*$info[1]>24000000)return null;
        $size=in_array($size,Thumbnail::SIZES,true)?$size:960;
        $limit=ini_get('memory_limit');$bytes=(int)$limit;
        $bytes*=match(strtolower(substr($limit,-1))){'g'=>1024**3,'m'=>1024**2,'k'=>1024,default=>1};
        if($bytes>0&&memory_get_usage(true)+$info[0]*$info[1]*8+24*1024*1024>$bytes)return null;
        $font=self::font();$hash=hash('sha256',$source['uid'].'|'.$source['sha256'].'|'.$size.'|'.$text.'|'.$font.'|wm-v29-diagonal');
        $base=dirname($source['path']).'/.render-cache';
        if(is_link($base)||(!is_dir($base)&&!@mkdir($base,0775)&&!is_dir($base)))return null;
        $root=$base.'/'.$source['uid'];
        if(is_link($root)||(!is_dir($root)&&!@mkdir($root,0775)&&!is_dir($root)))return null;
        $out=$root.'/'.$hash.'.png';$result=['path'=>$out,'uid'=>$hash.'.png','mime'=>'image/png'];
        if(is_file($out)&&is_readable($out)&&!is_link($out)&&filesize($out)>0)return $result;
        if(is_link($root.'/'.$hash.'.lock')||is_link($out))return null;
        $lock=@fopen($root.'/'.$hash.'.lock','c');if(!$lock)return null;@chmod($root.'/'.$hash.'.lock',0664);
        if(!flock($lock,LOCK_EX)){fclose($lock);return null;}
        $image=$canvas=null;$temp=null;
        try{
            if(is_file($out)&&is_readable($out)&&!is_link($out)&&filesize($out)>0)return $result;
            $raw=@file_get_contents($source['path']);if($raw===false)return null;
            $image=@imagecreatefromstring($raw);if(!$image)return null;
            $ratio=min(1,$size/max($info[0],$info[1]));$w=max(1,(int)round($info[0]*$ratio));$h=max(1,(int)round($info[1]*$ratio));
            $canvas=imagecreatetruecolor($w,$h);imagealphablending($canvas,false);imagesavealpha($canvas,true);
            imagefill($canvas,0,0,imagecolorallocatealpha($canvas,0,0,0,127));
            imagecopyresampled($canvas,$image,0,0,0,0,$w,$h,$info[0],$info[1]);imagealphablending($canvas,true);
            $angle=rad2deg(atan2($h,$w));$fontSize=max(4,min($w,$h)*.22);
            if($font!==null&&function_exists('imagettftext')&&function_exists('imagettfbbox')){
                for($i=0;$i<8;$i++){
                    $box=imagettfbbox($fontSize,$angle,$font,$text);if(!$box)return null;
                    $xs=[$box[0],$box[2],$box[4],$box[6]];$ys=[$box[1],$box[3],$box[5],$box[7]];
                    $tw=max($xs)-min($xs);$th=max($ys)-min($ys);$scale=min($w*.86/max(1,$tw),$h*.86/max(1,$th));
                    if(abs($scale-1)<.03)break;$fontSize=max(3,$fontSize*$scale);
                }
                $box=imagettfbbox($fontSize,$angle,$font,$text);$xs=[$box[0],$box[2],$box[4],$box[6]];$ys=[$box[1],$box[3],$box[5],$box[7]];
                $x=(int)round(($w-max($xs)-min($xs))/2);$y=(int)round(($h-max($ys)-min($ys))/2);
                // Two faint strokes keep it detectable on light/dark logos, no backdrop.
                imagettftext($canvas,$fontSize,$angle,$x+1,$y+1,imagecolorallocatealpha($canvas,0,0,0,113),$font,$text);
                imagettftext($canvas,$fontSize,$angle,$x,$y,imagecolorallocatealpha($canvas,255,255,255,105),$font,$text);
            }else{
                if(preg_match('/[^\x20-\x7e]/',$text)||!function_exists('imagerotate'))return null;
                $lw=imagefontwidth(5)*strlen($text)+4;$lh=imagefontheight(5)+4;
                $layer=imagecreatetruecolor($lw,$lh);imagealphablending($layer,false);imagesavealpha($layer,true);
                imagefill($layer,0,0,imagecolorallocatealpha($layer,0,0,0,127));
                imagestring($layer,5,3,3,$text,imagecolorallocatealpha($layer,0,0,0,113));
                imagestring($layer,5,2,2,$text,imagecolorallocatealpha($layer,255,255,255,105));
                $rotated=imagerotate($layer,$angle,imagecolorallocatealpha($layer,0,0,0,127));unset($layer);if(!$rotated)return null;
                imagesavealpha($rotated,true);$rw=imagesx($rotated);$rh=imagesy($rotated);$ratio=min($w*.86/$rw,$h*.86/$rh);
                $dw=max(1,(int)round($rw*$ratio));$dh=max(1,(int)round($rh*$ratio));
                imagecopyresampled($canvas,$rotated,(int)(($w-$dw)/2),(int)(($h-$dh)/2),0,0,$dw,$dh,$rw,$rh);unset($rotated);
            }
            $temp=tempnam($root,'wm-');if(!$temp||!imagepng($canvas,$temp,6))return null;
            @chmod($temp,0664);if(!@rename($temp,$out))return null;$temp=null;return $result;
        }finally{unset($image,$canvas);if($temp&&is_file($temp))@unlink($temp);flock($lock,LOCK_UN);fclose($lock);}
    }
}
