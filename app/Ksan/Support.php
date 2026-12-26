<?php
declare(strict_types=1);
namespace App\Ksan;

/** Conversational intake. A report is an unverified statement, never a catalogue update. */
final class Support
{
    public const CATEGORIES=['broken_link'=>'Ссылка не открывается','correction'=>'Неточность или новая ссылка','fraud'=>'Жалоба на возможное мошенничество','contact'=>'Связь с администрацией'];
    public const STATUSES=['new'=>'Новое','in_progress'=>'В работе','resolved'=>'Обработано','rejected'=>'Отклонено'];
    public function __construct(private State $state,private Catalog $catalog,private array $config) {}
    public static function detects(string $text): bool
    {
        $s=Text::key($text);
        return preg_match('~(?:связ(?:ь|аться).{0,25}админ|позови.{0,20}(?:поддерж|админ)|тех\s*поддерж|служб.{0,5}поддерж|обратн.{0,5}связ|сообщить.{0,25}проблем|хочу.{0,15}пожалов|моше[нйи]+ик|(?:ссылк|телег|карточк|сайт).{0,45}(?:не\s*работ|не\s*откры|измени|неверн|неправиль|ошибк)|(?:не могу|не получается).{0,15}откры|неправильно\s+указ|ошибк.{0,20}(?:описан|цен|город|адрес)|(?:contact|call).{0,20}(?:support|admin)|(?:broken|dead)\s+link|report\s+(?:fraud|problem)|(?:link|website).{0,20}(?:not work|changed))~u',$s)===1;
    }
    private static function category(string $s): string
    {
        $s=Text::key($s);
        return match(true){preg_match('~моше[нйи]+ик|обман|fraud|scam~u',$s)===1=>'fraud',preg_match('~измени|нов.{0,10}ссылк|неправиль|неверн|ошибк|changed|correction~u',$s)===1=>'correction',preg_match('~не\s*работ|не\s*откры|не могу|не получается|broken|dead\s+link~u',$s)===1=>'broken_link',default=>'contact'};
    }
    private function draft(string $owner,string $thread): ?array
    {
        $r=$this->state->db->one('SELECT payload_json FROM support_drafts WHERE owner=? AND thread_id=? AND updated_at>?',[$owner,$thread,time()-86400]);
        return $r?json_decode($r['payload_json'],true,32,JSON_THROW_ON_ERROR):null;
    }
    public function active(string $owner,string $thread): bool {return $this->draft($owner,$thread)!==null;}
    private function put(string $owner,string $thread,array $draft): void
    {
        $this->state->db->run('INSERT INTO support_drafts(owner,thread_id,payload_json,updated_at) VALUES(?,?,?,?) ON CONFLICT(owner,thread_id) DO UPDATE SET payload_json=excluded.payload_json,updated_at=excluded.updated_at',[$owner,$thread,Text::json($draft),time()]);
    }
    private function erase(string $owner,string $thread): void {$this->state->db->run('DELETE FROM support_drafts WHERE owner=? AND thread_id=?',[$owner,$thread]);}
    private function targets(string $message,array $context,?string $ref): array
    {
        $out=[];$refs=$ref?[$ref]:array_values(array_unique(array_merge($context['selected']??[],$context['seen']??[])));
        foreach(array_slice($refs,0,50)as $id){
            if(!is_string($id)||!preg_match('/^(seller|offer|platform):[1-9][0-9]*$/D',$id))continue;
            $card=$this->catalog->details($id,true);if(!$card)continue;
            if($ref||str_contains(Text::key($message),Text::key($card['name'])))$out[]=['ref'=>$id,'name'=>Text::cut($card['name'],200),'platform'=>Text::cut($card['platform']??'',160)];
        }
        return $out; // Ambiguous "that shop" is not silently bound to a random result.
    }
    private function context(string $owner,string $thread,array $context): array
    {
        $cards=[];foreach(array_slice($context['selected']??[],0,20)as $ref){$c=$this->catalog->details($ref,true);if($c)$cards[]=['ref'=>$ref,'name'=>$c['name'],'platform'=>$c['platform']??''];}
        return ['conversation'=>$this->state->conversation($owner,$thread,4),'cards'=>$cards,'captured_at'=>time()];
    }
    private static function urls(array $messages): array
    {
        $out=[];foreach($messages as $s)if(preg_match_all('~(?:https?://|tg://|t\.me/)[^\s<>"\x00-\x1f]+~iu',$s,$m))foreach($m[0]as $u)$out[]=Text::cut(rtrim($u,',.;)'),2000);
        return array_slice(array_values(array_unique($out)),0,15);
    }
    /** $forced is only a validated planner intent; not permission to submit without user confirmation. */
    public function handle(string $owner,string $thread,string $request,string $message,array $context,?string $ref=null,bool $forced=false,?Ai $ai=null): ?array
    {
        $draft=$this->draft($owner,$thread);$s=Text::key(trim($message));$text='';$ticket=null;$stage='';
        if(!$draft&&!$forced&&!$ref&&!self::detects($message))return null;
        if($draft&&preg_match('~^(?:отмена|отменить|не отправляй|назад к поиску|cancel)[.!\s]*$~u',$s)){
            $this->erase($owner,$thread);return $this->result('Обращение отменено. Можно продолжить поиск.','cancelled');
        }
        if(!$draft){
            $draft=['stage'=>'details','category'=>self::category($message),'messages'=>[$message],
                'targets'=>$this->targets($message,$context,$ref),'context'=>$this->context($owner,$thread,$context)];
            $this->put($owner,$thread,$draft);
            $text=match($draft['category']){
                'broken_link'=>'Опишите, какая ссылка и что происходит при открытии. Укажите магазин или товар; рабочий адрес, если он известен, тоже можно прислать.',
                'correction'=>'Расскажите, где неточность и как должно быть правильно. Назовите магазин или товар; новую ссылку можно прислать здесь.',
                'fraud'=>'Опишите, что произошло и с каким магазином. Укажите дату и доступные подтверждения, но не присылайте пароли, коды входа и платёжные реквизиты.',
                default=>'Расскажите своими словами, с чем нужна помощь. Я подготовлю обращение для администрации. Оператор к этому диалогу автоматически не подключается.'};
            // AI can phrase a question, but cannot choose targets, submit, change a status or promise an operator.
            if($ai&&$ai->enabled())try {
                $question=$ai->talk([
                    ['role'=>'system','content'=>'Ты Векса. Помоги оформить обращение администрации каталога. Задай один короткий уточняющий вопрос по проблеме, до 300 символов. Не давай советов по оплате, не проси секретов. Никого не обвиняй как установленный факт. Не утверждай, что ссылки проверены, запись исправлена или оператор подключён. Ответ только обычным текстом.'],
                    ['role'=>'user','content'=>$message]],256,'support_question');
                if(preg_match_all('/./us',$question)<=300&&!PublicText::technical($question))$text=$question.' Перед отправкой я попрошу подтверждение.';
            }catch(\Throwable){} // Intake remains usable during an API outage.
            return $this->result($text,'details');
        }
        $send=preg_match('~^(?:отправить|отправь|передать|передай|подтверждаю|да|send|submit)[.!\s]*$~u',$s)===1;
        if($send&&$draft['stage']==='confirm'){
            $ticket=$this->state->db->transaction(function()use($owner,$thread,$request,$draft){
                $old=$this->state->db->one('SELECT id FROM support_tickets WHERE owner=? AND request_id=?',[$owner,$request]);if($old)return $old['id'];
                $this->state->charge([['support-hour:'.$owner,(int)($this->config['support']['per_hour']??6),3600],['support-day:'.$owner,(int)($this->config['support']['per_day']??20),86400]]);
                $id=bin2hex(random_bytes(8));$this->state->db->insert('support_tickets',['id'=>$id,'owner'=>$owner,'thread_id'=>$thread,'request_id'=>$request,'category'=>$draft['category'],
                    'messages_json'=>Text::json($draft['messages']),'context_json'=>Text::json($draft['context']),'targets_json'=>Text::json($draft['targets']),
                    'urls_json'=>Text::json(self::urls($draft['messages'])),'created_at'=>time(),'updated_at'=>time()]);
                $this->erase($owner,$thread);return $id;
            });
            return $this->result(L::t('Обращение №:ticket передано администрации. Сообщение сохранено для проверки; изменения в карточках появятся только после её решения.',['ticket'=>$ticket]),'sent',$ticket);
        }
        if($send&&$draft['stage']==='details')return $this->result('Сначала опишите проблему: какая карточка, что не работает или что нужно исправить. Рабочая ссылка не обязательна.','details');
        if(count($draft['messages'])>=12)return $this->result('В обращении уже достаточно сообщений. Напишите «Отправить», чтобы передать их администрации, или «Отмена».','confirm');
        $draft['messages'][]=$message;$draft['stage']='confirm';
        $draft['targets']=array_values(array_column(array_merge($draft['targets'],$this->targets($message,$context,$ref)),null,'ref'));
        $this->put($owner,$thread,$draft);
        $text='Добавила описание. Передать обращение администрации? Напишите «Отправить» или добавьте подробности; «Отмена» отменит обращение.';
        return $this->result($text,'confirm');
    }
    private function result(string $text,string $stage,?string $ticket=null): array
    {
        return ['paragraphs'=>[['text'=>L::t($text),'sources'=>[]]],'cards'=>[],'notices'=>[],'has_more'=>false,'mode'=>'offline','mode_reason'=>'local_service','response_source'=>'support',
            'support'=>['stage'=>$stage,'ticket'=>$ticket],'cache'=>['hit'=>false,'scope'=>'private','ai_calls'=>0]];
    }
}
