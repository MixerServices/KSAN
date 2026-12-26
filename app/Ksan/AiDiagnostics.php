<?php
declare(strict_types=1);
namespace App\Ksan;

/** Доступно только root/CLI: показывает причины, но не ключ, прокси-пароль или содержимое диалога. */
final class AiDiagnostics
{
    public static function describe(string $reason): string
    {
        return match($reason){
            'retry_network'=>'Сетевая ошибка; выполняется повтор', 'retry_timeout'=>'Истёк срок попытки; выполняется повтор',
            'retry_provider_unavailable'=>'Временная ошибка сервиса; выполняется повтор','retry_rate_limit'=>'Повтор после ограничения сервиса',
            'image_not_configured'=>'Выберите модель редактирования изображений Venice в настройках',
            'image_size'=>'Для редактирования файл должен быть меньше 25 МиБ',
            'image_dimensions'=>'Изображение: не менее 64 px по стороне и 65 536 пикселей суммарно',
            'response_too_large'=>'Ответ превысил допустимый размер',
            'success'=>'Модель ответила успешно', 'forced_offline'=>'В конфигурации включён OFFLINE или выключен KSAN_AI_ENABLED',
            'missing_key'=>'Ключ API не задан', 'missing_model'=>'Модель не задана или недоступна',
            'authentication'=>'API отклонил ключ или доступ к модели (401)', 'balance'=>'Недостаточно баланса или достигнут бюджет ключа (402)',
            'access_denied'=>'API запретил доступ (403)', 'rate_limit'=>'Лимит провайдера или перегрузка модели (429)',
            'timeout'=>'Истёк срок ожидания модели', 'network'=>'Не удалось установить соединение с API',
            'invalid_request'=>'API отклонил параметры запроса', 'invalid_response'=>'Ответ API не является ожидаемым JSON',
            'response_truncated'=>'Модель исчерпала лимит вывода до окончания ответа', 'schema_fallback'=>'Схема отклонена; используется совместимый JSON-формат',
            'context_length'=>'Превышен размер контекста модели', 'local_budget'=>'Достигнут внутренний бюджет Ksan',
            'provider_unavailable'=>'Провайдер временно недоступен', 'proxy_configuration'=>'Ошибка настройки прокси или отсутствует cURL',
            'provider_configuration'=>'Некорректный адрес или тип провайдера', 'unsupported_facts'=>'Проверка не подтвердила текст фактами каталога',
            'retry_structure'=>'JSON не соответствует схеме; повтор с уточнением полей', 'retry_truncated'=>'JSON оборван по лимиту; повтор с отдельным бюджетом',
            'internal_validation'=>'Ответ не прошёл проверку структуры', 'local_service'=>'Служебный ответ сформирован без API',
            'no_results'=>'Нет фактов для обращения к модели', 'busy'=>'Заняты разрешённые процессы поиска',
            default=>'Требуется проверка настроек и журнала',
        };
    }
    public static function snapshot(array $config,State $state): array
    {
        $ai=new Ai($config,$state,'cli:diagnostic');
        $events=$state->db->all('SELECT id,task,reason,http_status,elapsed_ms,created_at FROM ai_events ORDER BY id DESC LIMIT 30');
        foreach($events as &$event){
            $event['description']=self::describe($event['reason']);
            try {$raw=$state->db->value('SELECT details_json FROM ai_event_details WHERE event_id=?',[$event['id']]);$d=json_decode((string)$raw,true)?:[];}catch(\Throwable){$d=[];}
            $event['details']=$d;
            if(!empty($d['errors']))$event['description'].=' · '.implode(', ',$d['errors']);
            if(isset($d['output_limit']))$event['description'].=' · лимит '.$d['output_limit'];
            if(isset($d['completion_tokens']))$event['description'].=' · вывод '.$d['completion_tokens'];
            if(isset($d['next_output_limit']))$event['description'].=' · следующий лимит '.$d['next_output_limit'];
            if(isset($d['visible_tokens']))$event['description'].=' · без рассуждений '.$d['visible_tokens'];
            if(isset($d['reasoning_tokens']))$event['description'].=' · рассуждения '.$d['reasoning_tokens'];
        }unset($event);
        return ['provider'=>$config['ai']['provider'],'model'=>$config['ai']['model'],
            'key_present'=>trim((string)$config['ai']['key'])!=='','proxy_present'=>trim((string)$config['ai']['proxy'])!=='',
            'reason'=>$ai->reason(),'description'=>$ai->reason()?self::describe($ai->reason()):'Локальных препятствий нет. Это ещё не сетевой тест.',
            'timeout'=>$config['ai']['timeout'],'format'=>$config['ai']['json_mode'],'events'=>$events,
            'limits'=>['messages_minute'=>$config['requests_per_minute'],'user_calls_day'=>$config['ai_calls_per_user_day'],'global_calls_day'=>$config['ai_calls_global_day']]];
    }
}
