<?php
use App\Ksan\Admin\{Registry,Hierarchy,Forms,Accounts,Guide}; use App\Ksan\{Text,Media};
$forms=$forms??new Forms($editor);
$defaults=$forms->defaults($table,(array)request()->query('filter',[]));
$context=($row??$defaults);
usort($columns,fn($a,$b)=>Guide::section($a['name'])<=>Guide::section($b['name']));
$section=null;
$title=$row['name']??$row['canonical_name']??$row['title']??$row['label']??$spec['title'];
?>
<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>$title])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation','table')+['topics'=>''])->render() ?>

<nav class="breadcrumbs" aria-label="<?= e(\App\Ksan\L::t('Путь к карточке')) ?>"><a href="<?= e(route('ksan.admin.home')) ?>"><?= e(\App\Ksan\L::t('Управление')) ?></a>
<?php foreach(Hierarchy::breadcrumbs($editor->db,$admin,$table,$context)as $crumb):$pr=$crumb['row'];$parentTable=$crumb['table']; ?> / <a href="<?= e(route('ksan.admin.edit',['table'=>$parentTable,'key'=>$editor->key($parentTable,$pr)])) ?>"><?= e($pr['name']??$pr['canonical_name']??$pr['title']??$pr['external_id']??Registry::get($parentTable)['title']) ?></a><?php endforeach; ?>
 / <a href="<?= e(route('ksan.admin.records',['table'=>$table,'filter'=>(array)request()->query('filter',[])])) ?>"><?= e(\App\Ksan\L::t($spec['title'])) ?></a></nav>
<h1><?= e($row?$title:\App\Ksan\L::t('Добавить: ').\App\Ksan\L::t($spec['title'])) ?></h1>
<p class="muted entry-description"><?= e(\App\Ksan\L::t(Guide::description($table))) ?></p>
<?php if($table==='platforms'&&!empty($row['id'])&&!empty($parserView)): ?><?= view('ksan::admin.sync-controls',['admin'=>$admin,'platformId'=>$row['id'],'editable'=>$editable])->render() ?><?php endif; ?>
<?php if($row&&($editable??false)&&in_array($table,['sellers','seller_cards'],true)): ?><?= view('ksan::admin.product-sync-controls',['table'=>$table,'row'=>$row,'admin'=>$admin,'editor'=>$editor])->render() ?><?php endif; ?>
<?php if($row&&in_array($table,['sellers','seller_cards'],true)): ?><?= view('ksan::admin.seller-preview',['table'=>$table,'row'=>$row,'admin'=>$admin,'editor'=>$editor])->render() ?><?php endif; ?>
<?php if(!$editable): ?><p class="notice"><?= e(\App\Ksan\L::t('Режим просмотра. Изменение записи недоступно.')) ?></p><?php endif; ?>
<?php if($row): ?><section class="record-sections" aria-label="<?= e(\App\Ksan\L::t('Разделы карточки')) ?>">
<?php foreach(Hierarchy::childGroups($table)as $groupName=>$children):$visible=array_filter($children,fn($child)=>Accounts::allowed($admin,Registry::get($child[0])['group'].'.view'));if(!$visible)continue; ?>
<div class="record-section"><h2><?= e(\App\Ksan\L::t($groupName)) ?></h2><nav class="child-tabs">
<?php foreach($visible as [$child,$foreign,$caption]):$id=$row[$table==='countries'?'code':($table==='inventory_positions'?'offer_id':'id')]; ?>
<a href="<?= e(route('ksan.admin.records',['table'=>$child,'filter'=>[$foreign=>$id]])) ?>"><?= e(\App\Ksan\L::t($caption)) ?> <?= view('ksan::admin.icon',['name'=>'arrow'])->render() ?></a>
<?php endforeach; ?></nav></div><?php endforeach; ?>
<?php if($table==='platforms'&&!empty($parserView)): ?><div class="record-section"><h2>Сбор данных</h2><nav class="child-tabs"><a href="#parser-sync">Управление синхронизацией ↑</a><a href="#parser-settings">Настройки сканера ↓</a><a href="#parser-accounts">Аккаунты и профили ↓</a></nav></div><?php endif; ?>
</section><?php endif; ?>
<?php if($table==='platform_endpoints'&&$row&&(!empty($row['parser_enabled'])||!empty($row['check_enabled']))&&Accounts::allowed($admin,'parser.view')): ?>
<section class="notice"><?= view('ksan::admin.domain-health',['domain'=>$row,'editor'=>$editor,'admin'=>$admin,'button'=>true])->render() ?></section>
<?php endif; ?>
<?php if($row&&$spec['readonly']): ?><?= view('ksan::admin.record-inspector',compact('admin','table','row','editor','forms'))->render() ?><?php else: ?>
<?php if($row&&$table!=='inventory_positions'): ?><?= view('ksan::admin.record-links',compact('admin','table','row','editor','forms'))->render() ?><?php endif; ?>
<form method="post" enctype="multipart/form-data" action="<?= e(route('ksan.admin.save',['table'=>$table])) ?>" class="editor" data-record-form>
<input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="_record_key" value="<?= e($key??'') ?>"><input type="hidden" name="_etag" value="<?= e($row?Text::hash($row):'') ?>">
<fieldset <?= $editable?'':'disabled' ?>><div class="form-grid">
<?php foreach($columns as $col):
$field=$col['name'];if($table==='inventory_positions'&&$field!=='note_override')continue;if($field==='parser_enabled'&&!Accounts::allowed($admin,'parser.edit'))continue;if(Hierarchy::hidden($table,$field))continue;
if(in_array($field,['confirmed'],true)&&in_array($table,['platform_categories','platform_cities','platform_districts'],true))continue;
$type=strtoupper($col['type']);$default=$col['dflt_value'];if($default!==null)$default=trim((string)$default,"'\"");
$value=function_exists('old')?old($field,$context[$field]??$default):($context[$field]??$default);
if($field==='unit_id'&&($value===null||$value===''))$value=$editor->db->value('SELECT id FROM packaging_units WHERE symbol=? LIMIT 1',[$context['unit']??'шт']);
$opts=Registry::options($field,$table);
if($table==='platform_endpoints'&&$field==='visibility'&&!Accounts::allowed($admin,'parser.edit'))$opts=['public'=>'Публичная'];
if($field==='position'&&!($table==='photos'&&!empty($row['product_id']??$defaults['product_id']??null)))$opts=[0=>'Первое',1=>'Второе',2=>'Третье',3=>'Четвёртое',4=>'Пятое'];
if(in_array($field,['parser_managed','photo_enabled','logo_enabled','check_enabled','parser_enabled','enabled','allowed','blocked','merge_locked','confirmed','build_seller','build_offer','show_platform','sponsored'],true))$opts=['0'=>'Нет','1'=>'Да'];
$long=in_array($field,['description','body','summary','positive','negative','terms'],true)||str_ends_with($field,'_json');
$rel=$forms->relations->relation($table,$field,$context);
$read=($row&&$col['pk'])||($row&&$table==='seller_cards'&&$field==='seller_id')||\App\Ksan\Admin\RecordPolicy::readonly($table,$field,$row!==null);
?>
<?php $nextSection=Guide::section($field);if($section!==$nextSection):$section=$nextSection; ?><h2 class="wide field-section-heading" data-section="<?= e($section) ?>"><?= e(\App\Ksan\L::t(Guide::SECTIONS[$section])) ?></h2><?php endif; ?>
<label class="<?= $long?'wide':'' ?>"><span><?= e(\App\Ksan\L::t(Registry::label($field))) ?></span>
<?php if($read):
$labels=$forms->relations->labels($table,[$row],$admin);?>
<input value="<?= e($labels[$field][$value]??(string)$value) ?>" readonly>
<?php elseif($rel): ?>
<?= view('ksan::admin.choice',compact('forms','admin','table','field','value','context'))->render() ?>
<?php elseif($opts): ?><select name="<?= e($field) ?>"><?php if(!$col['notnull']&&!$col['pk']): ?><option value=""><?= e(\App\Ksan\L::t('Не указано')) ?></option><?php endif; ?><?php foreach($opts as $k=>$label): ?><option value="<?= e($k) ?>" <?= (string)$value===(string)$k?'selected':'' ?>><?= e(\App\Ksan\L::t($label)) ?></option><?php endforeach; ?></select>
<?php elseif($long): ?><textarea name="<?= e($field) ?>" rows="4" maxlength="60000"><?= e((string)$value) ?></textarea>
<?php else: ?><input name="<?= e($field) ?>" value="<?= e((string)$value) ?>" <?= in_array($type,['INTEGER','REAL'],true)?'type="number" step="'.($type==='REAL'?'any':'1').'"':'type="text"' ?> <?= in_array($field,['name','canonical_name','label','symbol'],true)?'required':'' ?> maxlength="60000">
<?php endif; ?>
<small class="field-help"><?= e(\App\Ksan\L::t(Guide::help($table,$field))) ?></small>



<?php if(in_array($field,['logo_uid','photo_uid','thumb_uid','photo_uid_override'],true)):
if(Accounts::allowed($admin,'media.edit')):$uploadField=match($field){'logo_uid'=>'_logo','photo_uid'=>'_photo','photo_uid_override'=>'_seller_logo',default=>'_thumb'}; ?>
<span class="upload-inline"><?= e(\App\Ksan\L::t('Или загрузить новый файл')) ?><input type="file" name="<?= e($uploadField) ?>" accept="image/jpeg,image/png,image/webp"></span><?php endif; ?>
<?php if($value): ?><img class="admin-thumb" src="<?= e(Media::url((string)$value,320)) ?>" alt="" loading="lazy" decoding="async" data-local-logo><?php endif;endif; ?>
<?php if(isset($errors)&&$errors->has($field)): ?><small class="field-error"><?= e($errors->first($field)) ?></small><?php endif; ?>
</label><?php endforeach; ?>
<?php if(false):
$field='_categories';$value=function_exists('old')?old($field,$forms->selectedCategories($table,$row)):$forms->selectedCategories($table,$row); ?>
<label class="wide"><span><?= e(\App\Ksan\L::t('Категории Ksan')) ?></span><?= view('ksan::admin.choice',compact('forms','admin','table','field','value','context')+['multiple'=>true])->render() ?></label>
<?php endif; ?>
<?php if($table==='offers'&&Accounts::allowed($admin,'platforms.view')):$field='_platform_categories';$value=function_exists('old')?old($field,$forms->selectedPlatformCategories($row)):$forms->selectedPlatformCategories($row); ?>
<label class="wide"><span><?= e(\App\Ksan\L::t('Категории маркетплейса')) ?></span><?= view('ksan::admin.choice',compact('forms','admin','table','field','value','context')+['multiple'=>true])->render() ?></label>
<?php endif; ?>
<?php if(in_array($table,['platforms','seller_cards','products','offers'],true)&&Accounts::allowed($admin,'media.edit')): ?>
<label class="wide upload-inline"><span><?= e(\App\Ksan\L::t('Добавить фотографии')) ?></span><input type="file" name="_gallery[]" accept="image/jpeg,image/png,image/webp" multiple><small><?= e(\App\Ksan\L::t($table==='products'?'В галерее до 1000 файлов. PNG, JPEG или WebP, до 5 МБ каждый.':'В галерее до пяти файлов. PNG, JPEG или WebP, до 5 МБ каждый.')) ?></small></label>
<?php endif; ?>
<?php if($table==='platforms'&&!empty($parserView)): ?><?= view('ksan::admin.parser-settings',compact('parserView','admin','row','editable'))->render() ?><?php endif; ?>
</div><?php if($editable): ?><div class="sticky-actions"><small role="status" data-save-state></small><button class="primary" type="submit"><?= e(\App\Ksan\L::t('Сохранить')) ?></button></div><?php endif; ?></fieldset></form>
<?php if($row&&$table==='inventory_positions'): ?><details class="source-data-summary"><summary>Связанные карточки и исходные данные</summary><?= view('ksan::admin.record-inspector',compact('admin','table','row','editor','forms'))->render() ?></details><?php endif; ?>
<?php endif; ?>
<?php if($table==='platforms'&&$row&&!empty($parserView)): ?><?= view('ksan::admin.parser-accounts',compact('parserView','admin','row','editable'))->render() ?><?php endif; ?>
<?php if($row&&$editable&&\App\Ksan\Admin\RecordPolicy::delete($table)): ?><details class="danger-zone"><summary><?= e(\App\Ksan\L::t('Удалить запись')) ?></summary><p><?= e(\App\Ksan\L::t('Связанные данные могут быть удалены. Для временного отключения выберите «Скрыто».')) ?></p><form method="post" action="<?= e(route('ksan.admin.delete',compact('table','key'))) ?>"><input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="_etag" value="<?= e(Text::hash($row)) ?>"><input type="hidden" name="confirm" value="DELETE"><button class="danger" data-confirm="<?= e(\App\Ksan\L::t('Удалить запись? Это действие нельзя отменить.')) ?>"><?= e(\App\Ksan\L::t('Удалить')) ?></button></form></details><?php endif; ?>
<?php if($row&&in_array($table,['sellers','seller_cards','products','offers','platforms'],true)&&Accounts::allowed($admin,'media.view')): ?><section class="panel"><h2><?= e(\App\Ksan\L::t('Управление изображениями карточки')) ?></h2><p><?= e(\App\Ksan\L::t('Посмотреть все привязанные файлы, заменить изображение, временно отключить или убрать его из карточки.')) ?></p><a class="primary" href="<?= e(route('ksan.admin.media',['owner'=>$table,'owner_id'=>$row['id']])) ?>"><?= e(\App\Ksan\L::t('Открыть изображения этой карточки')) ?></a></section><?php endif; ?>
<?php if(!empty($row['id'])&&in_array($table,['platform_endpoints','seller_contacts','offer_links'],true)): $stats=app(\App\Ksan\LinkAnalytics::class)->admin($table,[(int)$row['id']])[$row['id']]??\App\Ksan\LinkAnalytics::zero(); ?><section class="panel"><h2>Статистика ссылки</h2><p>Показы: <?= e($stats['views']??'—') ?> · Переходы: <strong><?= e($stats['clicks']??'—') ?></strong></p><p class="muted">Уникальные показы / переходы: <?= e($stats['unique_views']??'—') ?> / <?= e($stats['unique_clicks']??'—') ?>. Для домена учитываются ссылки площадки, магазинов и товаров на этом домене. Это сумма по адресам, не уникальные люди всего домена.</p></section><?php endif; ?>

<?= view('ksan::admin.footer')->render() ?>
