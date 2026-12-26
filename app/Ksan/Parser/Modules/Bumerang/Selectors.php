<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;

/** Образцы пользователя от 2026-10-28. Непустые поля админки имеют приоритет. */
final class Selectors
{
    public static function defaults(): array
    {
        // Не завязываемся на домен/токены/курс валют. Формы различаются по контейнеру.
        $form='form[method="post" i][action$="/login"]';
        return [
            'login_selector'=>$form.' input[name="login"]',
            'password_selector'=>$form.' input[name="password"]',
            'submit_selector'=>$form.' button[type="submit"].btn--primary',
            'guest_selector'=>$form.' input[name="login"]',
            // Оставлено для совместимости старых сохранённых CSS-настроек.
            // Дефолт проверяется по тексту курса / ссылке выхода; явный иной селектор админки тоже учитывается.
            'success_selector'=>'span.ml-auto.header__currency',
            'prechallenge_selector'=>'form#elem img#captcha-img',
            'prechallenge_image_selector'=>'form#elem img#captcha-img',
            'prechallenge_input_selector'=>'form#elem input[name="captcha"]',
            'prechallenge_submit_selector'=>'form#elem button[type="submit"]',
            'captcha_image_selector'=>$form.' img#captcha-img',
            'captcha_input_selector'=>$form.' input[name="captcha"]',
            'challenge_selector'=>$form.' img#captcha-img, '.$form.' input[name="captcha"]',
            // Образцы именно этих состояний не предоставлены. Не использовать .error/403.
            'error_selector'=>'', 'blocked_selector'=>'', 'deleted_selector'=>'',
        ];
    }
}
