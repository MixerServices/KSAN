<?php
declare(strict_types=1);
namespace App\Ksan;

/** Decorative text, never a health indicator or an AI call. IDs persist in turn JSON. */
final class VexaSignature
{
    public const PHRASES=[
        "Я ваш личный помощник",
        "Всегда готова помочь",
        "Кто ищет, тот всегда найдёт",
        "Найдём без лишней суеты",
        "На вашей стороне поиска",
        "Меньше шума — больше находок",
        "Спросите — разберёмся",
        "Ваша проводница по каталогу",
        "С характером, но по делу",
        "Ищем умнее, а не дольше",
        "Хороший вопрос — уже полдела",
        "Вы задаёте курс — я ищу",
        "Здесь начинается ваш поиск",
        "Давайте ближе к находкам",
        "Люблю конкретику и хорошие находки",
        "Разложим варианты по полочкам",
        "Поиск любит любопытных",
        "От вопроса к вариантам",
        "Подскажу, где искать дальше",
        "Без магии — по данным каталога",
        "Ваш запрос — мой ориентир",
        "Немного дерзости, много пользы",
        "Давайте найдём подходящее",
        "Сначала факты, потом выводы",
        "Вопросы приветствуются",
        "Разберёмся без лишних слов",
        "Терпение есть. Варианты проверим",
        "Нужное начинается с вопроса",
        "Держу фокус на вашем запросе",
        "Каталог большой? Пойдём по порядку",
        "По делу, без лишних церемоний",
        "Найдём точку старта",
        "За хороший поиск — обеими руками",
        "Покажу варианты, выбор за вами",
        "Любопытство здесь к месту",
        "Коротко, ясно, с характером",
        "Я рядом, пока вы ищете",
        "Не гадаю — смотрю каталог",
        "Всё начинается с «найди»",
        "Работаем с тем, что известно",
        "Есть вопрос? Уже интересно",
        "Не теряемся — уточняем",
        "У каждого поиска есть начало",
        "Настроена на полезный ответ",
        "Ищем спокойно, выбираем сами",
        "Вежливо — не значит скучно",
        "Ваш навигатор по находкам",
        "Векса на связи. Поиск по делу",
    ];
    public static function valid(mixed $id): bool {return is_int($id)&&isset(self::PHRASES[$id]);}
    public static function attach(Db $db,int $turn,array $result): array
    {
        $current=$db->one('SELECT owner,thread_id,result_json FROM turns WHERE id=?',[$turn]);
        if(!$current)return $result;
        $saved=json_decode($current['result_json']??'{}',true);
        if(self::valid($saved['_vexa_signature']??null)){
            $result['_vexa_signature']=$saved['_vexa_signature'];return $result;
        }
        $recent=[];
        foreach($db->all("SELECT result_json FROM turns WHERE owner=? AND thread_id=? AND id<? AND state='done' ORDER BY id DESC LIMIT 8",[$current['owner'],$current['thread_id'],$turn])as $row){
            $prior=json_decode($row['result_json']??'{}',true);
            if(self::valid($prior['_vexa_signature']??null))$recent[]=$prior['_vexa_signature'];
        }
        $available=array_values(array_diff(array_keys(self::PHRASES),$recent));
        // Ignore a signature carried by a shared answer cache: this is a new reply.
        $result['_vexa_signature']=$available[random_int(0,count($available)-1)];
        return $result;
    }
    public static function text(array $result,int $turn=0): string
    {
        $id=$result['_vexa_signature']??null;
        // Stable fallback for historical turns, without a database write or timer.
        if(!self::valid($id))$id=(int)(hexdec(substr(hash('sha256','ksan-signature:'.$turn),0,7))%count(self::PHRASES));
        return L::t(self::PHRASES[$id]);
    }
}
