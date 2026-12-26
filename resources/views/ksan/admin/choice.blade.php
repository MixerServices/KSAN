<?php
/** Переиспользуемый выбор по названию. Без JS остаётся обычный select с первой страницей. */
$fieldName=$fieldName??$field;$multiple=$multiple??false;
$selected=$multiple?(array)$value:[$value];
$relation=$forms->relations->relation($table,$field,$context);
$canSelect=$relation&&\App\Ksan\Admin\Accounts::allowed($admin,($relation['table']==='@site_users'?'advertising.edit':\App\Ksan\Admin\Registry::get($relation['table'])['group'].'.view'));
if(!$canSelect){echo '<span class="muted">'.e(\App\Ksan\L::t('Выбор недоступен: требуется право просмотра справочника.')).'</span>';return;}
$data=$forms->relations->options($admin,$table,$field,'',$context,$selected);
$values=array_map('strval',$selected);
$endpoint=route('ksan.admin.choices',['table'=>$table,'field'=>$field]);
?>
<div class="choice" data-choice data-url="<?= e($endpoint) ?>" data-field="<?= e($field) ?>">
<input class="choice-search" type="search" placeholder="<?= e(\App\Ksan\L::t('Начните вводить название')) ?>" aria-label="<?= e(\App\Ksan\L::t('Поиск по названиям')) ?>" autocomplete="off">
<?php if($multiple): ?><input type="hidden" name="<?= e($fieldName) ?>" value=""><?php endif; ?>
<select name="<?= e($fieldName.($multiple?'[]':'')) ?>" <?= $multiple?'multiple size="5"':'' ?> data-choice-select>
<?php if(!$multiple): ?><option value=""><?= e(\App\Ksan\L::t('Не выбрано')) ?></option><?php endif; ?>
<?php foreach($data['items']as $option): ?><option value="<?= e($option['value']) ?>" <?= in_array((string)$option['value'],$values,true)?'selected':'' ?>><?= e($option['label']) ?></option><?php endforeach; ?>
</select>
<button type="button" class="text-button choice-more" <?= $data['more']?'':'hidden' ?>><?= e(\App\Ksan\L::t('Загрузить ещё')) ?></button>
<small class="choice-state" aria-live="polite"><?= $multiple?e(\App\Ksan\L::t('Можно выбрать несколько значений.')):'' ?></small>
</div>
