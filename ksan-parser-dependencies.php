<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$path=__DIR__.'/composer.json';
try {
    if(!is_file($path)||is_link($path))throw new RuntimeException('Запустите скрипт в корне установленного Laravel, где есть обычный composer.json.');
    $raw=file_get_contents($path);$json=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $json['require']['laravel/dusk']=$json['require']['laravel/dusk']??$json['require-dev']['laravel/dusk']??'^8.0';
    unset($json['require-dev']['laravel/dusk']);
    if(isset($json['require-dev'])&&$json['require-dev']===[])unset($json['require-dev']);
    $skip=$json['extra']['laravel']['dont-discover']??[];
    if(!is_array($skip))throw new RuntimeException('extra.laravel.dont-discover должен быть массивом. Объедините настройки вручную.');
    if(!in_array('*',$skip,true)&&!in_array('laravel/dusk',$skip,true))$skip[]='laravel/dusk';
    $json['extra']['laravel']['dont-discover']=$skip;
    $new=json_encode($json,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    if(!in_array('--apply',$argv,true)){echo "Будет добавлена runtime-зависимость laravel/dusk и отключено автоподключение DuskServiceProvider.\nДля записи: php ksan-parser-dependencies.php --apply\n";exit(0);}
    if($raw!==$new){
        $backup=$path.'.ksan-parser-backup-'.gmdate('YmdHis').'-'.bin2hex(random_bytes(3));
        if(file_put_contents($backup,$raw,LOCK_EX)!==strlen($raw))throw new RuntimeException('Не удалось создать резервную копию composer.json.');
        chmod($backup,0600);$tmp=$path.'.ksan-tmp-'.bin2hex(random_bytes(3));
        if(file_put_contents($tmp,$new,LOCK_EX)!==strlen($new))throw new RuntimeException('Ошибка записи composer.json.');
        chmod($tmp,fileperms($path)&0777);if(!rename($tmp,$path))throw new RuntimeException('Не удалось заменить composer.json.');
    }
    echo "composer.json подготовлен. Дальше выполните composer update laravel/dusk --with-all-dependencies\nРабочие .env, APP_KEY и базы не менялись. DuskServiceProvider не регистрируйте вручную.\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}
