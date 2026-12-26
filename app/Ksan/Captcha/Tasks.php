<?php
declare(strict_types=1);
namespace App\Ksan\Captcha;
/** Small explicit task builders; do not send a complete browser screenshot/HTML. */
final class Tasks
{
    public static function image(#[\SensitiveParameter] string $bytes,array $options=[]): array
    {
        if (strlen($bytes)>100000 || $bytes==='') throw new CaptchaException('CAPTCHA_IMAGE_SIZE','Изображение должно быть не больше 100 000 байт.');
        $size=@getimagesizefromstring($bytes);
        if (!$size || !in_array($size[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_GIF],true) || min($size[0],$size[1])<1 || max($size[0],$size[1])>600)
            throw new CaptchaException('CAPTCHA_IMAGE_INVALID','Нужен JPEG/PNG/GIF размером до 600×600 пикселей.');
        $task=['type'=>'ImageToTextTask','body'=>base64_encode($bytes)];
        foreach($options as $key=>$value) {
            $valid=match($key) {
                'phrase','case','math'=>is_bool($value),
                'numeric'=>is_int($value)&&$value>=0&&$value<=4,
                'minLength','maxLength'=>is_int($value)&&$value>=0&&$value<=100,
                'comment'=>is_string($value)&&strlen($value)<=1000&&!preg_match('/[\x00-\x1f\x7f]/',$value),
                default=>false,
            };
            if (!$valid) throw new CaptchaException('CAPTCHA_TASK_INVALID','Недопустимый параметр ImageToTextTask.');
            $task[$key]=$value;
        }
        if (!empty($task['maxLength']) && ($task['minLength']??0)>$task['maxLength']) throw new CaptchaException('CAPTCHA_TASK_INVALID','minLength больше maxLength.');
        return $task;
    }
    public static function text(#[\SensitiveParameter] string $question): array
    {
        if ($question===''||strlen($question)>2000||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$question)) throw new CaptchaException('CAPTCHA_TASK_INVALID','Недопустимый текст задания.');
        return ['type'=>'TextCaptchaTask','comment'=>$question];
    }
    public static function validate(#[\SensitiveParameter] array $task): array
    {
        if (($task['type']??'')==='TextCaptchaTask' && array_diff(array_keys($task),['type','comment'])===[] && is_string($task['comment']??null)) return self::text($task['comment']);
        if (($task['type']??'')==='ImageToTextTask' && is_string($task['body']??null) && strlen($task['body'])<=133336) {
            $bytes=base64_decode($task['body'],true);
            if ($bytes!==false) { unset($task['body'],$task['type']); return self::image($bytes,$task); }
        }
        throw new CaptchaException('CAPTCHA_TASK_UNSUPPORTED','Поддерживаются ImageToTextTask и TextCaptchaTask; другие типы требуют отдельного адаптера.');
    }
}
