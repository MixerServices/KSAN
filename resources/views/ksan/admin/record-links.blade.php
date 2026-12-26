<?php
$links=[];
foreach($editor->db->all('PRAGMA foreign_key_list('.$table.')') as $fk){
 $field=$fk['from'];$target=$fk['table'];$specLink=\App\Ksan\Admin\Registry::tables()[$target]??null;
 if(!$specLink||empty($row[$field])||!\App\Ksan\Admin\Accounts::allowed($admin,$specLink['group'].'.view'))continue;
 if(in_array($target,['countries','cities','districts','categories'],true))continue;
 $linked=$editor->db->one('SELECT * FROM '.$target.' WHERE '.$fk['to'].'=?',[$row[$field]]);if(!$linked)continue;
 $links[]=['title'=>\App\Ksan\Admin\Registry::label($field),'name'=>$linked['name']??$linked['canonical_name']??$linked['title']??$linked['external_id']??('#'.$row[$field]),'table'=>$target,'key'=>$editor->key($target,$linked)];
}
?>
<?php if($links): ?><section class="record-context"><h2>Связанные карточки</h2><div class="record-context-links"><?php foreach($links as $link): ?><a href="<?= e(route('ksan.admin.edit',['table'=>$link['table'],'key'=>$link['key']])) ?>"><small><?= e($link['title']) ?></small><strong><?= e($link['name']) ?> ↗</strong></a><?php endforeach; ?></div></section><?php endif; ?>
