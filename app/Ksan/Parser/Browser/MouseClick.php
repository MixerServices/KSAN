<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\ParserException;
use Laravel\Dusk\Browser;
use Facebook\WebDriver\Exception\{InvalidSelectorException,StaleElementReferenceException};

/** Только WebDriver mouse actions. Нет JS click(), submit(), Enter или повторного POST. */
final class MouseClick
{
    public static function perform(Browser $browser,string $selector,float $deadline,\Closure $checkpoint): void
    {
        $last='missing';$position=null;$stableAt=microtime(true);
        do {
            $checkpoint();
            if(microtime(true)>=$deadline)break;
            try {
                $visible=[];
                foreach($browser->elements($selector) as $element)if($element->isDisplayed())$visible[]=$element;
                if(count($visible)>1)throw new ParserException('AUTH_CLICK_AMBIGUOUS','Найдено несколько видимых элементов для клика. Уточните селектор кнопки в расширенных настройках адаптера.');
                if(!$visible){$last='missing';self::pause($deadline);continue;}
                $element=$visible[0];
                if(!$element->isEnabled()){$last='disabled';self::pause($deadline);continue;}
                // Только прокрутка и геометрия; никаких чтений значений полей.
                $rect=$browser->driver->executeScript(<<<'JS'
const e=arguments[0];
e.scrollIntoView({block:'center',inline:'center',behavior:'instant'});
const r=e.getBoundingClientRect(),x=r.left+r.width/2,y=r.top+r.height/2,h=document.elementFromPoint(x,y);
return {x,y,w:r.width,h:r.height,ready:!!(e.isConnected&&r.width>0&&r.height>0&&!e.disabled&&e.getAttribute('aria-disabled')!=='true'&&(h===e||e.contains(h)))};
JS,[$element]);
                if(!is_array($rect)||empty($rect['ready'])){$last='covered';$position=null;self::pause($deadline);continue;}
                $next=json_encode([$rect['x'],$rect['y'],$rect['w'],$rect['h']],JSON_THROW_ON_ERROR);
                if($position!==$next){$position=$next;$stableAt=microtime(true);}
                if(microtime(true)-$stableAt<0.1){$last='moving';self::pause($deadline);continue;}
                // Hover может включить обработчики страницы, поэтому проверяем её ещё раз после него.
                $browser->driver->action()->moveToElement($element)->perform();
                $checkpoint();
                $ready=$browser->driver->executeScript(<<<'JS'
const e=arguments[0],r=e.getBoundingClientRect(),h=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);
return !!(e.isConnected&&r.width>0&&r.height>0&&!e.disabled&&e.getAttribute('aria-disabled')!=='true'&&(h===e||e.contains(h)));
JS,[$element]);
                if($ready!==true){$last='covered';$position=null;self::pause($deadline);continue;}
                if(microtime(true)>=$deadline)break;
            }catch(InvalidSelectorException){throw new ParserException('SELECTOR_INVALID','Некорректный CSS-селектор элемента для клика.');}
            catch(StaleElementReferenceException){$last='replaced';$position=null;self::pause($deadline);continue;}
            catch(ParserException $e){throw $e;}
            catch(\Throwable){throw new ParserException('AUTH_CLICK_PREPARE','Не удалось подготовить клик мышью. Кнопка ещё не нажималась; проверьте связь с браузером.');}
            // После начала отправки action неизвестно, получил ли браузер mouse-down.
            // Никакого второго click: вызывающий этап наблюдает состояние страницы.
            try {$browser->driver->action()->click($element)->perform();return;}
            catch(\Throwable){throw new ParserException('AUTH_SUBMIT_UNCONFIRMED','Команда клика отправлена, но ответ браузера не получен. Проверяем страницу без повторного нажатия.');}
        }while(true);
        $why=match($last){'disabled'=>'элемент отключён','covered'=>'элемент перекрыт другим блоком','moving'=>'элемент ещё перемещается','replaced'=>'элемент пересоздаётся',default=>'видимый элемент не найден'};
        throw new ParserException('AUTH_CLICK_TIMEOUT','Не удалось дождаться клика: '.$why.'. Отправка формы не выполнялась.');
    }
    private static function pause(float $deadline): void { usleep((int)min(100000,max(1,($deadline-microtime(true))*1000000))); }
}
