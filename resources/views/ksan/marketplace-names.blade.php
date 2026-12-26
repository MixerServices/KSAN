<?php
$marketNames=[];
foreach($card['platforms']??[] as $market){
    $name=trim((string)($market['platform']??''));$id=(int)($market['platform_id']??0);
    if($name!=='')$marketNames[$id>0?'id:'.$id:'name:'.$name]=['name'=>$name,'id'=>$id];
}
if(!$marketNames&&!empty($card['platform']))$marketNames[]=['name'=>$card['platform'],'id'=>(int)($card['platform_id']??0)];
$i=0;
foreach($marketNames as $market): ?><?php if($i++): ?><span class="marketplace-comma">, </span><?php endif; ?><?php if($market['id']>0): ?><a class="marketplace-question" href="<?= e(route('ksan.detail',['ref'=>'platform:'.$market['id']])) ?>" data-ask-marketplace="<?= e(\App\Ksan\MarketplaceIntent::question($market['name'])) ?>" data-marketplace-ref="<?= e('platform:'.$market['id']) ?>" title="<?= e(\App\Ksan\L::t('Спросить Вексу об этой площадке')) ?>"><?= e($market['name']) ?></a><?php else: ?><?= e($market['name']) ?><?php endif; ?><?php endforeach; ?>
