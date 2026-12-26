<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>\App\Ksan\L::t('Обзор')])->render() ?>
<?php $byTable=array_column($counts,null,'table'); ?>
<div class="overview-heading"><div><h1>Обзор проекта</h1></div>
<?php if(!empty($dashboard)): ?><small><?= view('ksan::admin.icon',['name'=>'clock'])->render() ?>Данные на <?= e(gmdate('H:i',(int)$dashboard['updated_at'])) ?> UTC</small><?php endif; ?></div>
<?php $tasks=[];
foreach($dashboard['catalog']??[] as $metric)if($metric['pending']>0)$tasks[]=[$metric['label'],$metric['pending'],route('ksan.admin.records',['table'=>$metric['table'],'filter'=>['status'=>'pending']])];
if(!empty($dashboard['support_open']))$tasks[]=['Открытые обращения',$dashboard['support_open'],route('ksan.admin.support',['status'=>'open'])];
if(!empty($circuits))$tasks[]=['Проверить связь с Вексой',count($circuits),'#connection'];
?>
<?php if($tasks): ?><section class="attention"><h2><?= view('ksan::admin.icon',['name'=>'alert'])->render() ?>Требуют внимания</h2><div class="task-links"><?php foreach($tasks as [$label,$n,$url]): ?><a href="<?= e($url) ?>"><?= e($label) ?> <b><?= e($n) ?></b><?= view('ksan::admin.icon',['name'=>'arrow'])->render() ?></a><?php endforeach; ?></div></section>
<?php elseif(!empty($dashboard)): ?><p class="notice success">Нет открытых обращений и карточек на проверке.</p><?php endif; ?>
<?php if(empty($dashboard)): ?><section class="quick-start"><h2>С чего начать</h2><p>Выберите раздел ниже. В списках можно искать записи, а в карточках — открывать связанные данные.</p></section><?php endif; ?>
<?php if(!empty($dashboard)): ?>
<section class="dashboard-overview">
<div class="section-heading"><h2>Каталог <small data-help="Каталог">Всего записей, включая скрытые и ожидающие проверки. Нажмите на карточку, чтобы открыть соответствующий список. Счётчики обновляются раз в минуту.</small></h2></div>
<div class="dashboard-metrics">
<?php
$explain=[
    'platforms'=>'Источники каталога. Внутри площадки находятся её адреса, магазины и справочники.',
    'sellers'=>'Общие профили продавцов. Один продавец может вести несколько магазинов на разных площадках.',
    'seller_cards'=>'Магазины на отдельных площадках. Один продавец с магазинами на двух площадках занимает две витрины.',
    'offers'=>'Товары конкретных продавцов. Один и тот же товар у разных продавцов учитывается отдельно.',
];
foreach($dashboard['catalog']as $metric): ?>
<article class="metric-card">
<div class="metric-label"><span class="metric-icon"><?= view('ksan::admin.icon',['name'=>$metric['table']])->render() ?></span>
<a href="<?= e(route('ksan.admin.records',['table'=>$metric['table']])) ?>"><?= e($metric['label']) ?></a>
<small data-help="<?= e($metric['label']) ?>"><?= e($explain[$metric['table']]??'Все записи этого типа.') ?></small></div>
<strong><?= e(number_format($metric['total'],0,',',' ')) ?></strong>
<div class="metric-states"><span>Опубликовано <b><?= e($metric['published']) ?></b></span><span>На проверке <b><?= e($metric['pending']) ?></b></span></div>
</article>
<?php endforeach; ?>
</div>
<div class="section-heading"><h2>Активность</h2><a href="<?= e(route('ksan.admin.statistics')) ?>">Статистика <?= view('ksan::admin.icon',['name'=>'arrow'])->render() ?></a></div>
<div class="dashboard-metrics secondary">
<?php foreach([
    ['views','Просмотры',$dashboard['usage']['views'],'Сумма уникальных просмотров по всем карточкам за весь период. Один человек может открыть несколько разных карточек.'],
    ['clicks','Переходы',$dashboard['usage']['clicks'],'Сумма уникальных переходов по ссылкам за весь период. Переход не означает покупку.'],
    ['messages','Сообщения',$dashboard['messages_24h'],'Запросы к Вексе за последние 24 часа, включая те, для которых ответ ещё не готов.'],
    ['support','Обращения',$dashboard['support_open'],'Новые обращения и те, которые уже взяли в работу. Нажмите на карточку, чтобы открыть список.'],
] as [$key,$caption,$amount,$description]): ?>
<article class="metric-card">
<div class="metric-label"><span class="metric-icon"><?= view('ksan::admin.icon',['name'=>$key])->render() ?></span>
<?php if($key==='support'): ?><a href="<?= e(route('ksan.admin.support',['status'=>'open'])) ?>"><?= e($caption) ?></a><?php else: ?><span><?= e($caption) ?></span><?php endif; ?>
<small data-help="<?= e($caption) ?>"><?= e($description) ?></small></div>
<strong><?= e(number_format((int)$amount,0,',',' ')) ?></strong>
<small><?= e(match($key){'messages'=>'За 24 часа','support'=>'Новые и в работе',default=>'За всё время'}) ?></small>
</article>
<?php endforeach; ?>
</div>
<div class="media-line"><a href="<?= e(route('ksan.admin.media')) ?>"><?= view('ksan::admin.icon',['name'=>'image'])->render() ?>Изображения</a><span>Включено <b><?= e($dashboard['media']['active']??0) ?></b></span><span>Отключено <b><?= e($dashboard['media']['disabled']??0) ?></b></span><span><?= e(number_format((int)$dashboard['media']['bytes']/1048576,1,',',' ')) ?> МБ <small data-help="Размер изображений">Общий размер оригиналов, которые находятся в медиатеке. Это не размер резервной копии.</small></span></div>
</section><?php endif; ?>
<?php if(!empty($admin['is_root'])&&isset($balances)): ?><section class="panel api-balances" data-balances-url="<?= e(route('ksan.admin.balances.refresh')) ?>" data-csrf="<?= e(csrf_token()) ?>"><div class="section-heading"><h2>Балансы сервисов <small data-help="Балансы сервисов">Запрос выполняется в фоне. Суммы в разных валютах и единицах показаны отдельно.</small></h2><span class="muted">Только главный администратор</span></div><div class="balance-grid" data-balance-cards><?= view('ksan::admin.balance-cards',compact('balances'))->render() ?></div><p class="muted" data-balance-note>Проверяем не чаще одного раза в 30 минут. Валюты и кредиты разных сервисов не суммируются.</p><form action="<?= e(route('ksan.admin.balances.refresh')) ?>" method="post"><input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><button>Обновить балансы</button></form></section><?php endif; ?>
<section class="shortcuts"><div class="section-heading"><h2>Разделы проекта</h2><a href="<?= e(route('ksan.admin.data')) ?>">Карта данных <?= view('ksan::admin.icon',['name'=>'arrow'])->render() ?></a></div>
<div class="workspace-grid">
<?php foreach(\App\Ksan\Admin\Navigation::groups($admin,$navigation)as $g): if($g['key']==='more')continue; ?>
<section class="workspace-hub"><h2><?= e($g['title']) ?></h2><p class="muted"><?= e($g['description']) ?></p><div class="hub-links">
<?php foreach(\App\Ksan\Admin\Navigation::flatten($g['items'])as $i=>$link): $count=$byTable[$link['parameters']['table']??'']['count']??null; if($i===3): ?></div><details><summary>Другие действия</summary><div class="hub-links"><?php endif; ?>
<a href="<?= e(route($link['route'],$link['parameters'])) ?>"><span><?= e($link['label']) ?></span><span class="hub-count"><?= $count!==null?e(number_format((int)$count,0,',',' ')):'→' ?></span></a>
<?php endforeach; ?></div><?php if($i>=3): ?></details><?php endif; ?></section><?php endforeach; ?></div></section>
<?php if($admin['is_root']): ?><section class="panel" id="connection"><h2>Подключения и лимиты</h2><p>Ключи ИИ и CAPTCHA, прокси, ожидание страниц и лимиты находятся в одном разделе.</p><a class="primary" href="<?= e(route('ksan.admin.settings')) ?>">Открыть настройки системы</a></section><?php endif; ?>
<?php if($admin['is_root']): ?><section class="panel"><h2><?= e(\App\Ksan\L::t('Состояние подключения ИИ')) ?></h2><p><?= e(\App\Ksan\L::t('Если API недоступен, поиск продолжает работать локально. Отсутствие записи ниже не подтверждает доступность внешнего сервиса.')) ?></p><?php foreach($circuits as $c): ?><p><code><?= e($c['reason']) ?></code> · HTTP <?= e($c['last_status']??'—') ?> <?= e(\App\Ksan\L::t('· пауза до')) ?> <?= e(gmdate('Y-m-d H:i:s',(int)$c['open_until'])) ?> UTC</p><?php endforeach; ?><?php if(!$circuits): ?><p class="muted"><?= e(\App\Ksan\L::t('Активных записей о сбое нет.')) ?></p><?php endif; ?></section><?php endif; ?>
<?php if(!empty($diagnostics)): ?><details class="panel"><summary>Подробности работы Вексы</summary><p><strong><?= e($diagnostics['description']) ?></strong></p><p><?= e($diagnostics['provider']) ?> · <?= e($diagnostics['model']) ?> · <?= e($diagnostics['format']) ?> · <?= e($diagnostics['timeout']) ?> <?= e(\App\Ksan\L::t('сек.')) ?></p>
<p><?= e(\App\Ksan\L::t('Лимиты')) ?>: <?= e($diagnostics['limits']['messages_minute']) ?> <?= e(\App\Ksan\L::t('сообщений/мин')) ?>, <?= e($diagnostics['limits']['user_calls_day']) ?> <?= e(\App\Ksan\L::t('API-вызовов/пользователь/сутки')) ?>, <?= e($diagnostics['limits']['global_calls_day']) ?> <?= e(\App\Ksan\L::t('всего/сутки')) ?>.</p>
<form method="post" action="<?= e(route('ksan.admin.ai.reset')) ?>"><input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><button><?= e(\App\Ksan\L::t('Снять паузу после исправления ключа')) ?></button></form>
<details><summary><?= e(\App\Ksan\L::t('Последние обращения к ИИ')) ?></summary><?php foreach($diagnostics['events'] as $ev): ?><p><time><?= e(gmdate('H:i:s',$ev['created_at'])) ?> UTC</time> · <?= e($ev['task']) ?> · <?= e($ev['description']) ?> · HTTP <?= e($ev['http_status']) ?> · <?= e($ev['elapsed_ms']) ?> мс</p><?php endforeach; ?></details></details><?php endif; ?>
<?= view('ksan::admin.footer')->render() ?>
