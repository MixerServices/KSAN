<?php
declare(strict_types=1);
namespace App\Ksan;

/** Локализация интерфейса без сетевых переводчиков. Исходные названия и отзывы БД не переписываются. */
final class L
{
    private static array $dictionaries=[];
    private static array $overrides=[];
    public static function useOverrides(array $overrides): void { self::$overrides=$overrides; }
    public static function customized(string $output): bool { return in_array($output,self::$overrides[self::locale()==='ru'?'ru':'en']??[],true); }
    public static function locale(): string
    {
        if(function_exists('app')){try{return (string)app()->getLocale();}catch(\Throwable){}}
        return 'en';
    }
    public static function t(string $text,array $replace=[],?string $locale=null): string
    {
        $locale=$locale??self::locale();$ui=$locale==='ru'?'ru':'en';
        if($ui==='ru')$out=$text;
        else{
            if(!isset(self::$dictionaries[$ui]))self::$dictionaries[$ui]=json_decode((string)file_get_contents(resource_path('lang/ksan/'.$ui.'.json')),true)?:[];
            $out=self::$dictionaries[$ui][$text]??$text;
        }
        $out=self::$overrides[$ui][$text]??$out;
        foreach($replace as $key=>$value)$out=str_replace(':'.$key,(string)$value,$out);
        return $out;
    }
    public static function browser(?string $header): string
    {
        $ranked=[];
        foreach(explode(',',substr($header??'',0,2048)) as $i=>$part){
            if(!preg_match('/^\s*([a-z]{2,3})(?:-[a-z0-9-]+)?(?:\s*;\s*q=([01](?:\.\d{1,3})?))?\s*$/i',$part,$m))continue;
            $q=isset($m[2])?(float)$m[2]:1;
            if($q>0&&$q<=1)$ranked[]=['lang'=>strtolower($m[1]),'q'=>$q,'i'=>$i];
        }
        usort($ranked,fn($a,$b)=>($b['q']<=>$a['q'])?:($a['i']<=>$b['i']));
        foreach($ranked as $r)if(in_array($r['lang'],['ru','en'],true))return $r['lang'];
        return 'en';
    }
    /** Короткие числа и имена брендов сохраняют язык диалога; определение языка — эвристика. */
    public static function message(string $text,string $fallback='en'): string
    {
        if(preg_match('/[їєґі]/iu',$text))return 'uk';
        if(preg_match('/[а-яё]/iu',$text))return 'ru';
        if(preg_match('/[ぁ-ゟァ-ヿ]/u',$text))return 'ja';
        if(preg_match('/[가-힣]/u',$text))return 'ko';
        if(preg_match('/\p{Han}/u',$text))return 'zh';
        if(preg_match('/\p{Arabic}/u',$text))return 'ar';
        $words=[
            'en'=>'find|show|need|looking|please|compare|where|seller|sellers|reviews|what|which|cheaper',
            'de'=>'suche|finden|bitte|vergleichen|händler|kaufen|zeigen',
            'fr'=>'cherche|trouve|vendeur|acheter|montre|comparer',
            'es'=>'busca|buscar|necesito|vendedor|comprar|muestra',
            'it'=>'cerco|trova|venditore|comprare|mostra',
            'pt'=>'procuro|encontre|vendedor|comprar|mostre',
            'pl'=>'szukam|znajdź|sprzedawca|kupić|pokaż',
            'tr'=>'bul|arıyorum|satıcı|göster',
        ];
        $best=0;$lang=$fallback;
        foreach($words as $code=>$terms){$n=preg_match_all('/(?<!\p{L})(?:'.$terms.')(?!\p{L})/iu',$text);if($n>$best){$best=$n;$lang=$code;}}
        return preg_match('/^[a-z]{2}$/D',$lang)?$lang:'en';
    }
    public static function languageName(string $code): string
    {
        return ['en'=>'English','ru'=>'Russian','uk'=>'Ukrainian','de'=>'German','fr'=>'French','es'=>'Spanish','it'=>'Italian','pt'=>'Portuguese','pl'=>'Polish','tr'=>'Turkish','ar'=>'Arabic','zh'=>'Chinese','ja'=>'Japanese','ko'=>'Korean'][$code]??'English';
    }
    /** Данные для компактного JS; HTML/исходники не загружают внешние языковые пакеты. */
    public static function client(?string $locale=null): array
    {
        $keys=['Вернуть черновик','Разбираю смысл запроса','Диалог уже закрыт. Новый диалог готов — отправьте сообщение ещё раз.','Вернуть сообщение в поле','Нет соединения','Статус связи неизвестен','Сообщить о проблеме с','Покажи ещё','Загружаю сведения…','Карточка больше не доступна или временно не загрузилась.','Не удалось загрузить историю. Попробуйте ещё раз.','Поиск не завершён.','Сессия обновилась. Перезагрузите страницу.','Не получилось завершить поиск. Попробуйте ещё раз чуть позже.','Ответ не удалось показать. Попробуйте ещё раз.','Соединение прервалось. Попробуйте отправить сообщение ещё раз.','Не удалось открыть карточку. Попробуйте ещё раз.','Не удалось связаться с сервером.'];
        $out=[];foreach($keys as $k)$out[$k]=self::t($k,[],$locale);return $out;
    }
}
