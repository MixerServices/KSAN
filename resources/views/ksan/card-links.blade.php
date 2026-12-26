<?php
$linkMetrics=app(\App\Ksan\LinkAnalytics::class)->batch(array_column($card['links']??[],'ref'));
$groups=['store'=>[],'contact'=>[]];
$storeLabel=match($card['kind']??'seller'){'platform'=>'Ссылки на маркетплейс','offer'=>'Ссылки на товар',default=>'Ссылки на магазин'};
foreach($card['links']??[]as $link)$groups[str_starts_with($link['ref'],'c:')?'contact':'store'][]=$link;
?>
<div class="card-sections">
<?php foreach($groups as $group=>$links): if(!$links)continue; ?>
<details class="card-disclosure card-<?= e($group) ?>">
<?= view('ksan::disclosure-heading',['label'=>$group==='store'?$storeLabel:'Контакты','count'=>count($links)])->render() ?>
<div class="card-section-body"><div class="links">
<?php foreach($links as $link): ?><?= view('ksan::link-item',['link'=>$link,'showPlatform'=>($card['kind']??'')!=='platform','metrics'=>$linkMetrics[$link['ref']]??\App\Ksan\LinkAnalytics::zero()])->render() ?><?php endforeach; ?>
</div></div></details>
<?php endforeach; ?>
<?php if(($card['links_next']??null)!==null): ?><a class="card-more" href="<?= e(route('ksan.links',['ref'=>$card['ref'],'offset'=>$card['links_next'],'locality'=>$card['link_scope']??'district'])) ?>"><?= e(\App\Ksan\L::t('Следующие ссылки и контакты')) ?></a><?php endif; ?>
</div>
