<?php
declare(strict_types=1);
namespace App\Ksan\Admin;

/** Рабочие разделы отделены от предметных связей. Меню никогда не расширяет права роли. */
final class Navigation
{
    public static function groups(array $actor,array $available): array
    {
        $table=static fn(string $id,string $label,string $hint='')=>isset($available[$id])?['label'=>$label,'route'=>'ksan.admin.records','parameters'=>['table'=>$id],'hint'=>$hint]:null;
        $link=static fn(string $route,string $label,string $right,string $hint='')=>($right==='all'||($right==='root'?!empty($actor['is_root']):Accounts::allowed($actor,$right)))?['label'=>$label,'route'=>'ksan.admin.'.$route,'parameters'=>[],'hint'=>$hint]:null;
        $branch=static fn(string $label,array $items,string $hint='')=>['label'=>$label,'items'=>array_values(array_filter($items)),'hint'=>$hint];
        $monitor=Accounts::allowed($actor,'platforms.view');
        $groups=[
            ['key'=>'catalog','title'=>'Каталог','icon'=>'M3 4h18v16H3z M3 10h18 M10 10v10','description'=>'Площадки, витрины продавцов и товары, которые видят посетители.','items'=>[
                $branch('Площадки и продавцы',[
                    $table('platforms','Площадки','Маркетплейсы, синхронизация, аккаунты'),
                    $table('seller_cards','Магазины на площадках',''),
                    $table('sellers','Профили продавцов',''),
                    $table('seller_contacts','Контакты магазинов',''),
                    $link('merge','Объединить карточки','sellers.edit',''),
                ]),
                $branch('Товары и цены',[
                    $table('products','Описания товаров',''),
                    $table('product_variants','Варианты и упаковка',''),
                    $table('offers','Предложения и цены',''),
                    $table('inventory_positions','Наличие по районам',''),
                    $table('offer_links','Ссылки предложений',''),
                    $table('promotion_rules','Продвижение',''),
                ]),
            ]],
            ['key'=>'sources','title'=>'Справочники','icon'=>'M3 6l9-4 9 4-9 4z M3 11l9 4 9-4 M3 16l9 4 9-4','description'=>'Названия и условия каждой площадки хранятся отдельно.','items'=>[
                $branch('География',[
                    $table('platform_cities','Города',''),
                    $table('platform_districts','Районы',''),
                    $table('offer_coverage','Территории и цены',''),
                ]),
                $branch('Ассортимент',[
                    $table('platform_categories','Категории',''),
                    $table('platform_delivery_types','Типы доставки',''),
                    $table('platform_packaging_units','Фасовки площадок',''),
                    $table('packaging_units','Единицы измерения',''),
                ]),
            ]],
            ['key'=>'operations','title'=>'Обновление данных','icon'=>'M3 10a9 9 0 0 1 16-4l2 3 M21 3v6h-6 M21 14a9 9 0 0 1-16 4l-2-3 M3 21v-6h6','description'=>'Выберите площадку, проверьте ход загрузки или найдите причину ошибки.','items'=>[
                $branch('Источники',[
                    $monitor?$link('scanners','Сканеры и аккаунты','parser.view','Парсер, синхронизация'):null,
                    $table('platform_endpoints','Адреса площадок',''),
                    $monitor?$link('browsers','Работа браузеров','parser.view','Монитор браузеров'):null,
                    $table('platform_products','Исходные товары',''),
                ]),
                $branch('Ход работы',[
                    $table('parser_sync_runs','Запуски обновлений',''),
                    $table('parser_sync_tasks','Задания и ошибки',''),
                    $table('inventory_scans','Снимки магазинов',''),
                    $table('inventory_history','История цен и наличия',''),
                    $link('operations','Фоновые задачи','root',''),
                ]),
            ]],
            ['key'=>'people','title'=>'Посетители','icon'=>'M4 4h16v13H9l-5 4z M8 9h8 M8 13h5','description'=>'Ответы посетителям, отзывы и интерес к карточкам.','items'=>[
                $branch('Обратная связь',[
                    $link('support','Обращения','support.view',''),
                    $table('seller_reviews','Отзывы о магазинах',''),
                    $table('product_reviews','Отзывы о товарах',''),
                    $link('statistics','Просмотры и переходы','statistics.view',''),
                ]),
            ]],
            ['key'=>'vexa','title'=>'Векса и поиск','icon'=>'M12 2l3 7 7 3-7 3-3 7-3-7-7-3 7-3z','description'=>'Задайте правила ответов и проверьте, как работает поиск.','items'=>[
                $branch('Ответы Вексы',[
                    $link('vexa.texts','Тексты и подписи','root',''),
                    $link('prompts','Правила ответов','root','Промпты, характер Вексы'),
                    $table('search_aliases','Синонимы поиска',''),
                    $link('vexa.structure','Как устроен ответ','root',''),
                    $link('ai','Личный ИИ администратора','root',''),
                ]),
            ]],
            ['key'=>'site','title'=>'Сайт и файлы','icon'=>'M3 4h18v16H3z M3 8h18 M7 6h1','description'=>'Изображения, адреса сайта и резервные копии.','items'=>[
                $branch('Материалы',[
                    $link('media','Изображения','media.view',''),
                    $link('project.links','Ссылки и низ страницы','root','Футер, зеркала'),
                    $link('backups','Резервные копии','root','Бекапы, бэкапы, архивы'),
                ]),
            ]],
            ['key'=>'system','title'=>'Настройки и доступ','icon'=>'M5 10h14v11H5z M8 10V7a4 4 0 0 1 8 0v3 M12 14v3','description'=>'Параметры проекта, сотрудники и защита входа.','items'=>[
                $branch('Управление',[
                    $link('settings','Настройки проекта','root','Ключи API, курсы валют, прокси, лимиты, CAPTCHA'),
                    $link('users','Сотрудники и права','root','Администраторы, роли'),
                    $link('audit','Журнал действий','root',''),
                    $link('data','Все разделы данных','all',''),
                ]),
                $branch('Мой профиль',[
                    $link('password','Изменить пароль','all',''),
                    $link('security','Защита входа','all','2FA, двухфакторная защита, резервные коды'),
                ]),
            ]],
        ];
        // Include auxiliary tables only if visible to this account.
        $extra=$available;
        foreach($groups as $group)foreach(self::flatten($group['items'])as $node)unset($extra[$node['parameters']['table']??'']);
        $additional=[];
        foreach($extra as $id=>$spec)$additional[]=$table($id,$spec['title']);
        if($additional)$groups[]=['key'=>'more','title'=>'Другие данные','icon'=>'M4 5h16v14H4z M4 10h16 M4 15h16','description'=>'Служебные записи и дополнительные связи.','items'=>[$branch('Дополнительно',$additional)]];
        foreach($groups as &$g){$g['items']=array_values(array_filter($g['items'],static fn($n)=>$n&&(!isset($n['items'])||count($n['items'])>0)));}unset($g);
        return array_values(array_filter($groups,static fn($g)=>count($g['items'])>0));
    }
    public static function current(): array
    {
        if(!function_exists('request'))return [];$r=request();if(!method_exists($r,'route'))return [];
        $route=$r->route();if(!is_object($route)||!method_exists($route,'getName'))return [];
        return ['route'=>(string)$route->getName(),'table'=>$r->route('table')];
    }
    public static function active(array $node,array $current): bool
    {
        if(isset($node['items'])){foreach($node['items']as $child)if(self::active($child,$current))return true;return false;}
        $route=$current['route']??'';
        if(str_starts_with($route,'ksan.admin.user.'))$route='ksan.admin.users';
        $table=$current['table']??null;
        if($node['route']==='ksan.admin.records'){
            if(!in_array($route,['ksan.admin.records','ksan.admin.edit','ksan.admin.create'],true)||!is_string($table))return false;
            return $node['parameters']['table']===$table;
        }
        if($node['route']==='ksan.admin.ai')return $route===$node['route'];
        return $route===$node['route']||str_starts_with($route,$node['route'].'.');
    }
    public static function flatten(array $items): array
    {
        $out=[];foreach($items as $item){if(isset($item['items']))$out=[...$out,...self::flatten($item['items'])];else $out[]=$item;}return $out;
    }
}
