<?php
// Tiny request/response adapters. No HTTP, middleware or production services.
namespace Illuminate\Routing {class Controller {}}
namespace Illuminate\Http {
    class Request {
        public $attributes;
        public function __construct(public array $actor,public array $params){$this->attributes=$this;}
        public function get($name){return $name==='ksan_admin'?$this->actor:null;}
        public function query($name,$default=null){return $this->params[$name]??$default;}
    }
}
namespace {
use Illuminate\Http\Request;
use App\Ksan\Admin\{DataController,SupportController};
use App\Ksan\Text;
function response(){return new class {function view($name,$data){return $data;}};}
function abort($code){throw new RuntimeException('HTTP '.$code);}
ob_start();require __DIR__.'/admin_redesign_fixture.php';ob_end_clean();
function verifyAdmin($ok,$label){if(!$ok)throw new RuntimeException($label);echo "OK $label\n";}
foreach(['new','in_progress','resolved','rejected'] as $i=>$status){
    $state->insert('support_tickets',['id'=>sprintf('%016x',$i+1),'owner'=>'test','thread_id'=>'t','request_id'=>'r'.$i,'category'=>'correction','status'=>$status,'messages_json'=>'[]','context_json'=>'{}','targets_json'=>'[]','created_at'=>time(),'updated_at'=>time()]);
}
$controller=new SupportController($accounts,$editor);
foreach(['new'=>1,'in_progress'=>1,'all'=>4,'open'=>2] as $status=>$expected){
    $response=$controller->index(new Request($admin,['status'=>$status]));
    verifyAdmin(count($response['rows'])===$expected&&$response['pagination']['total']===$expected,'support '.$status);
}
try{$controller->index(new Request(['permissions_json'=>'[]'],[]));throw new RuntimeException('No denial');}
catch(RuntimeException $e){verifyAdmin($e->getMessage()==='HTTP 403','support denied');}
$data=(new DataController)->index(new Request($admin,['find'=>'атлас']),$editor,$accounts);
verifyAdmin(isset($data['matches']['Маркетплейсы']),'case-insensitive lookup');
$row=$db->one('SELECT * FROM platforms ORDER BY id LIMIT 1');
$key=$editor->key('platforms',$row);
$editor->save($admin,'platforms',$key,['name'=>'Новое название'],Text::hash($row),false);
verifyAdmin($editor->row('platforms',$key)['name']==='Новое название','change saved');
verifyAdmin((int)$state->value("SELECT COUNT(*) FROM admin_audit WHERE action='record_updated'")>0,'audit');
try{$editor->save($admin,'platforms',$key,['name'=>'Не применять'],Text::hash($row),false);throw new RuntimeException('No stale denial');}
catch(RuntimeException $e){verifyAdmin($e->getMessage()==='ADMIN_RECORD_CHANGED'&&$editor->row('platforms',$key)['name']==='Новое название','stale update rejected');}
}
