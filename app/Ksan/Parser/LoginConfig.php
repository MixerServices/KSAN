<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Admin\FieldError;
final class LoginConfig
{
    public const FIELDS=['login_selector','password_selector','submit_selector','success_selector','error_selector','challenge_selector','prechallenge_selector','guest_selector','blocked_selector','deleted_selector','prechallenge_image_selector','prechallenge_input_selector','prechallenge_submit_selector','captcha_image_selector','captcha_input_selector'];
    public static function validate(array $input): array
    {
        $out=[];
        foreach (self::FIELDS as $f) {
            $v=$input[$f]??'';
            if (!is_string($v) || strlen($v)>500 || preg_match('/[\x00-\x1f\x7f]/',$v)) throw new FieldError(['_parser'=>'Недопустимый CSS-селектор состояния страницы.']);
            $out[$f]=trim($v);
        }
        return $out;
    }
    public static function ready(array $c): bool
    {
        foreach (['login_selector','password_selector','submit_selector','success_selector'] as $f) if (empty($c[$f])) return false;
        return true;
    }
    /** Непустая настройка из админки важнее PHP-шаблона. */
    public static function effective(array $defaults, array $configured): array
    {
        $out=self::validate($defaults);
        foreach (self::validate($configured) as $key=>$value) if ($value!=='') $out[$key]=$value;
        return $out;
    }
}
