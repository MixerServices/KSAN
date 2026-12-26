<?php
use App\Ksan\Admin\Navigation;
if(!empty($admin['must_change_password']))return;
$topics=explode(' ',$topics);
if(isset($table)){
    $topics=match($table){
        'platforms','platform_endpoints','parser_sync_tasks','parser_sync_runs'=>['scanners','browsers','parser_sync_runs','parser_sync_tasks'],
        'products','offers','inventory_positions','platform_products'=>['products','offers','inventory_positions','inventory_history'],
        'seller_cards','sellers'=>['sellers','seller_cards','seller_reviews'],
        'seller_reviews','product_reviews'=>['support','seller_reviews','product_reviews'],
        'platform_cities','platform_districts'=>['platform_cities','platform_districts'],
        default=>['data']
    };
}
$links=[];
foreach(Navigation::groups($admin,$navigation) as $group){
    foreach(Navigation::flatten($group['items']) as $node){
        $id=$node['parameters']['table']??substr($node['route'],11);
        if($id!==($table??null)&&in_array($id,$topics,true))$links[]=$node;
    }
}
?>
<?php if($links): ?><details class="context-nav"><summary>Связанные разделы</summary><nav class="related" aria-label="Связанные разделы">
<?php foreach($links as $node): ?><a href="<?= e(route($node['route'],$node['parameters'])) ?>"><?= e($node['label']) ?> <?= view('ksan::admin.icon',['name'=>'arrow'])->render() ?></a><?php endforeach; ?>
</nav></details><?php endif; ?>
