<?php
use App\Ksan\Admin\Accounts;
if(Accounts::allowed($admin,'parser.view')&&Accounts::allowed($admin,'platforms.view')):
$compact=$compact??false;$canSync=($editable??true)&&Accounts::allowed($admin,'parser.edit')&&Accounts::allowed($admin,'platforms.edit');
$syncLabels=['queued'=>'В очереди','running'=>'В работе','pending'=>'Ожидают','done'=>'Готово','failed'=>'С ошибкой','cancelled'=>'Остановлено'];
$sync=app(\App\Ksan\Parser\SyncStore::class);$last=$sync->latest((int)$platformId);
$modeLabels=['full'=>'Полная синхронизация','accounts'=>'Проверка аккаунтов','cities'=>'Города и районы','districts'=>'Районы городов','categories'=>'Категории','delivery'=>'Типы доставки','sellers'=>'Список магазинов','descriptions'=>'Описания и продажи','products'=>'Товары и наличие'];
$active=$last&&in_array($last['status'],['queued','running'],true);
$taskCounts=$last?$sync->counts((int)$last['id']):[];
?>
<section class="sync-controls<?= $compact?' sync-compact':'' ?>"<?= $compact?'':' id="parser-sync"' ?> aria-label="Синхронизация каталога">
<header class="sync-heading"><div><h2>Синхронизация каталога <small data-help="Потоки и синхронизация">Число потоков ограничивает количество параллельных задач. Реальное число зависит от доступных аккаунтов и запущенных обработчиков. Можно обновить весь каталог или выбрать отдельный раздел.</small></h2><?php if(!$compact): ?><p>Проверка аккаунтов и отдельные этапы сбора с этой площадки.</p><?php endif; ?></div><span class="sync-state" data-state="<?= e($last['status']??'idle') ?>"><?= e($last?($syncLabels[$last['status']]??$last['status']):'Ещё не запускалась') ?></span></header>
<?php if($canSync): ?><form class="sync-actions" data-submit-once method="post" action="<?= e(route('ksan.admin.parser.sync',['platform'=>$platformId])) ?>">
<input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><label class="sync-worker-select">Потоков <select name="workers" aria-label="Количество потоков"><option>1</option><option>2</option><option>3</option><option>4</option><option selected>5</option></select></label>
<?php if(!$active): ?><button class="primary" type="submit" name="action" value="start">Синхронизировать всё</button><button type="submit" name="action" value="accounts">Проверить авторизацию</button><button type="submit" name="action" value="cities">Города и районы</button><button type="submit" name="action" value="districts">Только районы</button><button type="submit" name="action" value="delivery">Типы доставки</button><button type="submit" name="action" value="categories">Наименования товаров</button><button type="submit" name="action" value="sellers">Список магазинов</button><button type="submit" name="action" value="descriptions">Описания и продажи</button><button type="submit" name="action" value="products">Обновить товары и наличие</button><?php else: ?><button class="primary" type="submit" name="action" value="resume">Продолжить обработку</button><button class="danger" type="submit" name="action" value="cancel" data-confirm="Остановить синхронизацию этой площадки? Уже сохранённые данные останутся.">Остановить</button><?php endif; ?>
</form><?php endif; ?>
<?php if($last): ?><div class="sync-progress"><span>Запуск #<?= e($last['id']) ?> · <?= e($modeLabels[$last['mode']]??$last['mode']) ?></span><?php foreach($taskCounts as $status=>$n): ?><span><?= e($syncLabels[$status]??$status) ?> <b><?= e($n) ?></b></span><?php endforeach; ?></div><?php endif; ?>
<?php if(!$compact): ?>
<p class="sync-note">До пяти работников, в пределах доступных аккаунтов. Кнопки отправляют задания в очередь; обработчики очереди должны быть запущены на сервере. <?= $active?'«Продолжить» добавляет работников к текущему запуску, а не создаёт новый.':'Сначала сохраните изменённые настройки ниже.' ?></p>
<details class="sync-explainer"><summary>Что обновляет каждая кнопка</summary><p class="sync-note">«Проверить авторизацию» проверяет каждый включённый аккаунт и при необходимости входит заново. Отключённые аккаунты не включаются автоматически. «Города и районы» сначала обновляет список городов, затем распределяет города между работниками для сбора районов. «Только районы» использует уже сохранённые города. «Наименования товаров» собирает справочник категорий/подкатегорий. «Обновить товары и наличие» обходит известные магазины, сохраняет фотографии, фасовки, районы, цены и примечания. Ошибка страницы не считается отсутствием товара.</p></details>
<details class="command-guide"><summary>Команды Artisan — что и когда запускать <span class="admin-disclosure-arrow" aria-hidden="true">⌄</span></summary><div class="command-guide-body">
<?php $commands=[
['Проверить очередь','php artisan ksan:parser:queue-check '.(int)$platformId,'Показывает подключение и тайм-ауты. Не открывает браузер и не подтверждает, что работники запущены.'],
['Проверить все включённые аккаунты','php artisan ksan:parser:sync '.(int)$platformId.' --accounts --workers=5','Отдельное уникальное задание для каждого аккаунта. Вход проверяется браузером, при необходимости выполняется CAPTCHA/авторизация. Занятый профиль не считается нерабочим.'],
['Синхронизировать города и районы','php artisan ksan:parser:sync '.(int)$platformId.' --cities --workers=5','Сначала список городов, затем отдельное уникальное задание районов для каждого города.'],
['Обновить только районы','php artisan ksan:parser:sync '.(int)$platformId.' --districts --workers=5','Не загружает список городов заново; обходит все сохранённые незаблокированные города этой площадки.'],
['Синхронизировать наименования товаров','php artisan ksan:parser:sync '.(int)$platformId.' --categories','Справочник категорий и подкатегорий, без карточек товарных предложений.'],
['Типы доставки и получения','php artisan ksan:parser:sync '.(int)$platformId.' --delivery --workers=5','Читает select[name=type] на /products. ID и названия принадлежат этой площадке.'],
['Синхронизировать список магазинов','php artisan ksan:parser:sync '.(int)$platformId.' --sellers --workers=5','Только список магазинов и пагинация; описания отдельным действием.'],
['Проверка с видимым браузером и логом','php artisan ksan:parser:sync '.(int)$platformId.' --accounts --inline --headed --log','Один процесс в текущем терминале, без queue:work. Для окна нужен графический сеанс сервера.'],
['Города с видимым браузером','php artisan ksan:parser:sync '.(int)$platformId.' --cities --inline --headed --log','Для любого другого этапа замените --cities на --districts, --categories, --sellers или --descriptions. --headless скрывает окно; --json даёт журнал NDJSON.'],
['Полная синхронизация','php artisan ksan:parser:sync '.(int)$platformId.' --workers=5','Справочники, магазины, описания, затем товары и наличие. Один успешный снимок применяется целиком для каждого магазина; частичная ошибка не скрывает прежние позиции.'],
['Только описания и продажи','php artisan ksan:parser:sync '.(int)$platformId.' --descriptions --workers=5','Обходит магазины, уже сохранённые в базе. Не запускает новый поиск магазинов.'],
['Продолжить незавершённый запуск','php artisan ksan:parser:sync '.(int)$platformId.' --resume --workers=5','Добавляет работников к существующему активному запуску. Режим текущего запуска сохраняется. При отсутствии активного запуска выводит ошибку, новый сбор не создаёт.'],
['Один процесс без очереди','php artisan ksan:parser:sync '.(int)$platformId.' --descriptions --inline --headless --log','Последовательно обновляет описания и продажи. Не запускайте вместе с другим обходом описаний этой площадки.'],
['Товары всех известных магазинов','php artisan ksan:parser:sync '.(int)$platformId.' --products --workers=5','Категории магазина → страницы → товары → наличие по городам. Районы и категории должны быть уже в справочнике.'],
['Товары одного магазина','php artisan ksan:parser:sync '.(int)$platformId.' --products --store=376 --workers=5','376 — пример внешнего ID магазина на площадке, не ID объединённого продавца KSAN. Замените его реальным ID.'],
['Показать последние запуски','php artisan ksan:parser:runs --limit=20','Диагностика последних запусков всех площадок: шаг, результат, время и код ошибки.'],
];foreach($commands as [$title,$command,$help]): ?>
<div class="command-help"><strong><?= e($title) ?></strong><p><?= e($help) ?></p><div class="command-line"><code><?= e($command) ?></code><button type="button" data-copy-command>Копировать</button></div></div>
<?php endforeach; ?>
<p class="muted">Команды выполняются из корня проекта. Запуск и перезапуск queue:work настраиваются через Supervisor. Остановить текущую синхронизацию можно кнопкой выше; данные не удаляются.</p>
</div></details><?php endif; ?>
</section><?php endif; ?>
