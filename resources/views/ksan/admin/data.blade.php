<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>'Все разделы данных'])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation')+['topics'=>'settings'])->render() ?>

<div class="eyebrow">КАРТА ПРОЕКТА</div><h1>Все разделы данных</h1><p class="muted">Обычные карточки можно изменять с учётом ваших прав. История, промежуточные снимки и состояние работников доступны только для просмотра: их редактирование нарушило бы целостность сбора.</p>
<form class="filter" method="get"><input type="search" aria-label="Поиск по данным" name="find" value="<?= e($q??'') ?>" maxlength="80" required placeholder="Название, имя или настройка"><button class="primary">Искать в данных</button></form>
<?php if(($q??'')!==''): ?><section class="panel"><div class="section-heading"><h2>Результаты по запросу «<?= e($q) ?>»</h2><a href="<?= e(route('ksan.admin.data')) ?>">Сбросить</a></div>
<?php if(empty($matches)): ?><p>Совпадений нет. Попробуйте часть названия или откройте нужный раздел ниже.</p>
<?php else: ?><small>До восьми совпадений в каждой группе. Уточните запрос, если нужного результата нет.</small>
<div class="workspace-grid"><?php foreach($matches as $caption=>$hits): ?><section><h3><?= e($caption) ?></h3><div class="hub-links"><?php foreach($hits as $hit): ?><a href="<?= e($hit['url']) ?>"><?= e($hit['label']) ?></a><?php endforeach; ?></div></section><?php endforeach; ?></div><?php endif; ?></section><?php endif; ?>
<label class="data-search">Найти раздел<input type="search" data-map-search placeholder="Например: доставка, районы, наличие" autocomplete="off"></label>
<div class="workspace-grid"><?php foreach($groups as $group=>$items): ?><section class="workspace-hub" data-map-group><h2><?= e(\App\Ksan\Admin\Registry::GROUPS[$group]??$group) ?></h2><div class="hub-links"><?php foreach($items as $item): ?><a data-map-item href="<?= e(route('ksan.admin.records',['table'=>$item['table']])) ?>"><span><?= e($item['title']) ?><small><?= $item['readonly']?'Просмотр':(\App\Ksan\Admin\Accounts::allowed($admin,$item['group'].'.edit')?'Просмотр и изменение':'Просмотр по вашей роли') ?></small></span><span class="hub-count"><?= number_format($item['count'],0,',',' ') ?></span></a><?php endforeach; ?></div></section><?php endforeach; ?></div>
<?= view('ksan::admin.footer')->render() ?>
