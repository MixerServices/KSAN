<?= view('ksan::admin.record-links',compact('admin','table','row','editor','forms'))->render() ?>
<section class="panel"><h2>Данные записи</h2><dl class="record-inspector">
<?php foreach($row as $field=>$value): if(str_starts_with((string)$field,'_'))continue; ?>
<div><dt><?= e(\App\Ksan\Admin\Registry::label($field)) ?><?php if(\App\Ksan\Admin\Registry::label($field)===$field): ?><small>Служебное поле</small><?php endif; ?></dt><dd>
<?php if($value===null||$value===''): ?><span class="muted">Не указано</span>
<?php elseif(str_ends_with($field,'_json')):$decoded=json_decode((string)$value,true); ?><details><summary>Показать содержимое</summary><pre><?= e($decoded!==null?json_encode($decoded,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES):(string)$value) ?></pre></details>
<?php else: $labels=\App\Ksan\Admin\Registry::options($field,$table); ?><?= e($labels[(string)$value]??(string)$value) ?><?php endif; ?>
</dd></div><?php endforeach; ?></dl></section>
