<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use RuntimeException;

/** Белый список разделов: имя произвольной таблицы из URL никогда не попадает в SQL. */
final class Registry
{
    public const GROUPS=['sellers'=>'Продавцы','platforms'=>'Маркетплейсы','products'=>'Товары','reviews'=>'Отзывы','geography'=>'География','search'=>'Поиск и словари','media'=>'Медиатека','advertising'=>'Продвижение','statistics'=>'Статистика','support'=>'Обращения посетителей','parser'=>'Парсер: приватные настройки','inventory'=>'Наличие и источники','system'=>'Служебные данные'];
    public static function tables(): array
    {
        $groups=[
            'sellers'=>['sellers'=>'Профили продавцов','seller_cards'=>'Продавцы на маркетплейсах','seller_platform_rules'=>'Правила площадок продавца','seller_contacts'=>'Контакты продавцов'],
            'platforms'=>['platforms'=>'Маркетплейсы','platform_aliases'=>'Названия площадок для поиска','platform_endpoints'=>'Ссылки маркетплейса','platform_photos'=>'Фотографии маркетплейса','platform_categories'=>'Категории маркетплейсов','platform_packaging_units'=>'Фасовки и единицы площадок','platform_delivery_types'=>'Типы доставки товаров'],
            'products'=>['products'=>'Названия и описания товаров','product_variants'=>'Варианты: вес и упаковка','offers'=>'Товары продавцов','offer_links'=>'Ссылки предложений','photos'=>'Фотографии','packaging_units'=>'Единицы и фасовки','categories'=>'Категории Ksan','product_categories'=>'Категории модели','offer_categories'=>'Категории предложения','offer_platform_categories'=>'Категории площадки для товара','seller_card_categories'=>'Категории продавца'],
            'reviews'=>['seller_reviews'=>'Отзывы о продавцах','product_reviews'=>'Отзывы о товарах'],
            'geography'=>['countries'=>'Страны','cities'=>'Города Ksan','city_aliases'=>'Варианты названий городов','districts'=>'Районы Ksan','district_aliases'=>'Варианты названий районов','platform_cities'=>'Города маркетплейсов','platform_districts'=>'Районы маркетплейсов','offer_coverage'=>'Территории предложений и локальные цены'],
            'search'=>['search_aliases'=>'Синонимы поиска'],
            'media'=>['media_assets'=>'Локальные изображения'],
            'advertising'=>['promotion_rules'=>'Правила продвижения'],
            'inventory'=>['platform_products'=>'Товары из источников','platform_product_categories'=>'Категории исходного товара','inventory_positions'=>'Наличие по городам и районам','inventory_scans'=>'Снимки магазинов','inventory_history'=>'История наличия и цен','inventory_pages'=>'Проверенные страницы','inventory_products'=>'Товары промежуточного снимка','inventory_product_categories'=>'Категории снимка','inventory_stock_pages'=>'Наличие промежуточного снимка','inventory_image_sources'=>'Фотографии из источников'],
            'parser'=>['parser_sync_runs'=>'Запуски синхронизации','parser_sync_tasks'=>'Задания и ошибки работников','inventory_scan_tasks'=>'Задания снимка магазина','inventory_sync_scope'=>'Область синхронизации'],
            'system'=>['meta'=>'Версия каталога','rating_stats'=>'Рассчитанные рейтинги','search_documents'=>'Поисковые документы','dirty'=>'Очередь индексации','imports'=>'Завершённые импорты','merge_audit'=>'Журнал объединений','merge_suggestions'=>'Предложения объединения'],
        ];
        $out=[];foreach($groups as $group=>$tables)foreach($tables as $table=>$title)$out[$table]=['table'=>$table,'group'=>$group,'title'=>$title,'readonly'=>$group==='system'||$group==='parser'||($group==='inventory'&&$table!=='inventory_positions')||$table==='media_assets'];
        foreach(['countries','cities','districts','city_aliases','district_aliases','categories','product_categories','offer_categories','merge_suggestions'] as $legacy)unset($out[$legacy]);
        return $out;
    }
    public static function get(string $table): array{return self::tables()[$table]??throw new RuntimeException('ADMIN_TABLE_NOT_ALLOWED');}
    public static function forUser(array $user): array
    {
        return array_filter(self::tables(),fn($t)=>Accounts::allowed($user,$t['group'].'.view'));
    }
    public static function label(string $column): string
    {
        return ['merge_origin'=>'Источник объединения','identity_key'=>'Ключ идентичности','identity_verified'=>'Идентичность подтверждена','recommendation_count'=>'Рекомендаций','views'=>'Просмотров','legacy_source'=>'Исторический источник','legacy_id'=>'Исторический ID','code'=>'Код раздела','external_key'=>'Ключ источника','imported_at'=>'Импортировано','moderation_status'=>'Модерация','deleted_at'=>'Удалено','group_name'=>'Группа файлов','mime'=>'Формат файла','bytes'=>'Размер в байтах','width'=>'Ширина, пиксели','height'=>'Высота, пиксели','display_name'=>'Название файла','sha256'=>'Контрольная сумма SHA-256','platform_product_id'=>'Исходный товар','store_missing'=>'Магазин отсутствует в источнике','started_at'=>'Начало обработки','completed_at'=>'Завершение обработки','available'=>'Есть в наличии','subcategory_id'=>'Подкатегория площадки','page'=>'Страница','fingerprint'=>'Отпечаток данных','detail_json'=>'Подробности товара','thumbnail_path'=>'Путь исходной миниатюры','city_external_id'=>'ID города в источнике','rows_json'=>'Полученные позиции','photo_id'=>'Фотография','requested_workers'=>'Запрошено работников','target'=>'Цель задания','owner'=>'Владелец задания','lease_until'=>'Срок захвата задания','task_id'=>'Задание','schema_version'=>'Версия схемы','instance_id'=>'Идентификатор базы','revision'=>'Версия данных','indexed_revision'=>'Версия индекса','demo'=>'Учебные данные','entity_id'=>'Карточка','count'=>'Количество','mean'=>'Среднее значение','recent_count'=>'Недавних оценок','recent_mean'=>'Недавняя средняя оценка','negative_count'=>'Негативных оценок','weighted_mean'=>'Взвешенная оценка','action'=>'Действие','target_seller_id'=>'Целевой продавец','snapshot_json'=>'Снимок данных','actor'=>'Исполнитель','note_override'=>'Своё примечание для поиска','platform_delivery_type_id'=>'Тип доставки площадки','source_name'=>'Исходное название','quantity_text'=>'Количество в фасовке','fulfillment_label'=>'Название способа получения','note'=>'Примечание из источника','source_id'=>'Товар на площадке','platform_unit_id'=>'Единица площадки','last_seen_scan_id'=>'Последний снимок с наличием','last_scan_id'=>'Последний снимок','initialized'=>'Подробности собраны','run_id'=>'Синхронизация','scan_id'=>'Снимок магазина','scan_product_id'=>'Товар в снимке','store_external_id'=>'ID магазина на площадке','error_code'=>'Код ошибки','summary_json'=>'Итоги снимка','mode'=>'Режим синхронизации','attempts'=>'Попыток','done_tasks'=>'Завершено задач','failed_tasks'=>'Задач с ошибками','source_key'=>'Имя файла в источнике','sort_position'=>'Место ссылки (1 — первая)','parser_managed'=>'Разрешить сканеру обновлять это фото','photo_card_id'=>'Витрина для общих фотографий','profile_card_id'=>'Витрина для общего описания','description_override'=>'Собственное описание KSAN','photo_uid_override'=>'Общая фотография KSAN','sales_count'=>'Продажи магазина на этом маркетплейсе','sales_checked_at'=>'Дата проверки продаж','external_category_id'=>'ID категории в ссылке площадки','external_subcategory_id'=>'ID подкатегории в ссылке площадки','channel'=>'Тип адреса','kind'=>'Тип контакта','preferred_platform_id'=>'Предпочитаемый маркетплейс','exclusive_platform_id'=>'Единственный разрешённый маркетплейс','sku'=>'Артикул','source'=>'Источник','check_enabled'=>'Проверять доступность','parser_enabled'=>'Использовать для парсера','visibility'=>'Показывать посетителям','parser_role'=>'Назначение ссылки для парсера','parent_id'=>'Родительский раздел','category_id'=>'Категория Ksan','platform_category_id'=>'Категория маркетплейса','unit_id'=>'Единица измерения','dimension'=>'Тип величины','base_multiplier'=>'Количество базовых единиц','symbol'=>'Обозначение','_categories'=>'Категории Ksan','_platform_categories'=>'Категории этого маркетплейса','_new_product_name'=>'Название новой модели товара','logo_enabled'=>'Показывать логотип','photo_enabled'=>'Показывать фотографию профиля','creation_source'=>'Источник создания','created_by_admin_id'=>'Создал администратор (ID)','photo_uid'=>'Фотография','thumb_uid'=>'Миниатюра (необязательно)','uid'=>'UID файла','audience'=>'Аудитория','audience_user_id'=>'Пользователь сайта','target_type'=>'Тип рекламной цели','target_id'=>'Продвигаемая карточка','query_terms'=>'Условия запроса через |','weight'=>'Вес продвижения (0–100)','sponsored'=>'Платное размещение','starts_at'=>'Начало UTC','ends_at'=>'Окончание UTC','id'=>'ID','name'=>'Название','canonical_name'=>'Общее имя продавца','title'=>'Заголовок предложения','description'=>'Описание',
            'price_minor'=>'Цена в минимальных единицах валюты (копейках)','weight_grams'=>'Вес, граммы','stock_quantity'=>'Остаток в единицах продажи','pack_quantity'=>'Единиц в упаковке',
            'min_quantity'=>'Минимальный заказ','currency'=>'Валюта (RUB, USD…)','unit'=>'Единица продажи','status'=>'Публикация','availability_status'=>'Ручное разрешение ссылки',
            'availability'=>'Наличие товара','allowed'=>'Разрешено для территории','fulfillment'=>'Получение: доставка, самовывоз или онлайн','scope'=>'Масштаб территории',
            'is_edit_locked'=>'Запретить дальнейшее веб-редактирование','preferred_platform_id'=>'Предпочитаемая площадка','exclusive_platform_id'=>'Только одна площадка',
            'merge_locked'=>'Запрет автоматического объединения','priority_override'=>'Ручной приоритет','priority'=>'Приоритет адреса','build_seller'=>'Строить адрес продавца','build_offer'=>'Строить адрес товара',
            'show_platform'=>'Показывать адрес самой площадки','verified_at'=>'Когда проверяли ссылку','checked_at'=>'Когда проверяли цену и наличие','created_at'=>'Дата создания / публикации','updated_at'=>'Дата изменения',
            'body'=>'Полный отзыв','summary'=>'Краткий отзыв','positive'=>'Плюсы','negative'=>'Минусы','rating'=>'Оценка 1–5','recommended'=>'Рекомендует','label'=>'Подпись ссылки',
            'seller_id'=>'Объединённый продавец','card_id'=>'Продавец на маркетплейсе','product_id'=>'Модель товара','variant_id'=>'Фасовка / комплектация','offer_id'=>'Товар продавца','platform_id'=>'Маркетплейс',
            'platform_city_id'=>'Город маркетплейса','platform_district_id'=>'Район маркетплейса','city_id'=>'Город Ksan','district_id'=>'Район Ksan',
            'url'=>'Адрес','logo_uid'=>'Логотип','value'=>'Значение контакта','alias'=>'Имя / форма для поиска','phrase'=>'Поисковая фраза','terms'=>'Слова-синонимы через |',
            'external_id'=>'ID во внешней площадке','sku'=>'Артикул варианта','position'=>'Позиция фото (с 0; до 999 у товара, до 4 у витрины)','attributes_json'=>'Дополнительные характеристики JSON','confirmed'=>'Соответствие подтверждено',
            'seller_path'=>'Относительный путь продавца','offer_path'=>'Относительный путь товара','categories_text'=>'Категории продавца','category'=>'Категория товара','enabled'=>'Включено',
            'latitude'=>'Широта','longitude'=>'Долгота','country_code'=>'Страна','region'=>'Регион','author'=>'Автор','alt'=>'Описание фотографии',
        ][$column]??$column;
    }
    public static function options(string $column,string $table): ?array
    {
        if($column==='status'&&in_array($table,['parser_sync_runs','parser_sync_tasks','inventory_scans'],true))return ['pending'=>'Ожидает','running'=>'Выполняется','done'=>'Завершено','failed'=>'Ошибка','cancelled'=>'Отменено','collecting'=>'Сбор данных','committed'=>'Применён','ready'=>'Готово'];
        if($column==='mode'&&$table==='parser_sync_runs')return ['full'=>'Полная синхронизация','cities'=>'Города и районы','districts'=>'Районы','delivery'=>'Типы доставки','categories'=>'Категории','sellers'=>'Магазины','descriptions'=>'Описания','products'=>'Товары и наличие','accounts'=>'Проверка аккаунтов'];
        if(in_array($column,['available','initialized','store_missing','demo'],true))return ['0'=>'Нет','1'=>'Да'];
        return match($column){
            'visibility'=>['public'=>'Да — публичная ссылка','parser'=>'Нет — приватный адрес'],
            'parser_role'=>['entry'=>'Стартовая страница','login'=>'Авторизация','sellers'=>'Продавцы','products'=>'Товары','other'=>'Другое'],
            'dimension'=>['count'=>'Количество','mass'=>'Масса','volume'=>'Объём','length'=>'Длина','other'=>'Другое'],
            'channel'=>['web'=>'Обычный сайт','tor'=>'Tor','messenger'=>'Мессенджер','other'=>'Другое'],
            'audience'=>['all'=>'Все посетители','guest'=>'Гости','authenticated'=>'Вошедшие пользователи','user'=>'Один пользователь'],
            'target_type'=>['platform'=>'Площадка','seller'=>'Продавец','product'=>'Общая модель товара','offer'=>'Предложение'],
            'status'=>['pending'=>'На проверке','published'=>'Опубликовано','hidden'=>'Скрыто'],
            'availability_status'=>$table==='platform_endpoints'?['available'=>'Разрешено использовать','offline'=>'Отключено вручную']:['available'=>'Доступна','offline'=>'Недоступна — не показывать'],
            'availability'=>['unknown'=>'Неизвестно','in_stock'=>'В наличии','preorder'=>'Предзаказ','online'=>'Онлайн','out_of_stock'=>'Нет в наличии'],
            'scope'=>['country'=>'Вся страна','city'=>'Город','district'=>'Район','online'=>'Онлайн'],
            'fulfillment'=>$table==='platform_delivery_types'?['pickup'=>'Самовывоз','delivery'=>'Доставка','online'=>'Онлайн']:['unknown'=>'Без указанного типа','pickup'=>'Самовывоз','delivery'=>'Доставка','online'=>'Онлайн'],
            'merge_origin'=>['manual'=>'Ручное','import'=>'Импорт','ai_confirmed'=>'С подтверждением','ai_inferred'=>'Предположение'],
            'kind'=>$table==='seller_contacts'||$table==='offer_links'?['web'=>'Сайт','telegram'=>'Telegram','email'=>'Email','phone'=>'Телефон','messenger'=>'Мессенджер','other'=>'Другое']:null,
            default=>null,
        };
    }
}
