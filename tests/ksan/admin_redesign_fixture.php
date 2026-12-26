<?php
use App\Ksan\{FileCache,Plan,Text,VexaContent};
use App\Ksan\Admin\{CatalogEditor,Dashboard,Navigation,Pagination,Registry};
ob_start();require __DIR__.'/v37_admin_base_fixture.php';ob_end_clean();
$admin=$state->one('SELECT * FROM admin_users WHERE is_root=1');
$admin['must_change_password']=0;
$navigation=Registry::forUser($admin);
$content=new VexaContent($state);
$settings=$content->settings();
$html['project-links']=renderAdmin('project-links',['page'=>Pagination::slice($state->all('SELECT * FROM project_links'),1,20),'settings'=>$settings,'etag'=>Text::hash($settings)]);
$html['vexa-texts']=renderAdmin('vexa-texts',['page'=>Pagination::slice($content->entries('',''),1,20),'q'=>'','section'=>'']);
$html['structure']=renderAdmin('ai-structure',['schema'=>Plan::schema(),'example'=>Plan::defaults(),'diagnostics'=>['events'=>[]]]);
$html['monitor']=renderAdmin('browser-monitor',['runs'=>[],'events'=>[],'error'=>null]);
$html['merge']=renderAdmin('merge');
$library=new \App\Ksan\Admin\MediaLibrary($db,new \App\Ksan\Media($db,$dir.'/media'));
$uid=$db->value('SELECT uid FROM media_assets LIMIT 1');
if($uid)$html['media-detail']=renderAdmin('media-show',['asset'=>$library->asset($uid),'uses'=>$library->usages($uid),'etag'=>$library->etag($uid),'mediaRoot'=>$dir.'/media','readableOriginal'=>false]);
$db->run("UPDATE platforms SET status='pending' WHERE id=(SELECT MIN(id) FROM platforms)");
$dashboard=(new Dashboard($db,$state,new FileCache($dir.'/cache')))->snapshot($admin);
$html['overview']=renderAdmin('home',compact('counts','dashboard')+['circuits'=>[]]);
foreach($dashboard['catalog'] as $metric){
    $table=$metric['table'];
    $GLOBALS['fixtureQuery']=['filter'=>['status'=>'pending']];
    $page=$editor->page($admin,$table,1,'',$GLOBALS['fixtureQuery']['filter']);
    if($page['pagination']['total']!==$metric['pending'])throw new Exception('Count mismatch '.$table);
    $html['pending-'.$table]=renderAdmin('records',compact('page','table'));
}
foreach([[],['parser.view'],['platforms.view'],['platforms.view','parser.view'],['support.view'],['sellers.view']] as $rights){
    $actor=['is_root'=>0,'permissions_json'=>json_encode($rights)];
    $items=[];
    foreach(Navigation::groups($actor,Registry::forUser($actor)) as $group)array_push($items,...Navigation::flatten($group['items']));
    $routes=array_column($items,'route');
    foreach(['scanners','browsers']as $route)if(in_array('ksan.admin.'.$route,$routes)!==(count($rights)===2))throw new Exception('monitor scope');
    if(array_intersect($routes,['ksan.admin.settings','ksan.admin.users','ksan.admin.backups']))throw new Exception('root menu');
}
foreach($navigation as $id=>$spec){
    $n=0;
    foreach(Navigation::groups($admin,$navigation)as $group)foreach(Navigation::flatten($group['items'])as $node)
        if(Navigation::active($node,['route'=>'ksan.admin.edit','table'=>$id]))$n++;
    if($n!==1)throw new Exception('Navigation mismatch '.$id);
}
require __DIR__."/admin_search_checks.php";
echo Text::json($html);
