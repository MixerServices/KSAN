<?php
use App\Ksan\Admin\DataController;
$q='Атлас';
$matches=DataController::search($admin,$editor,$accounts,$q);
if(empty($matches['Маркетплейсы']))throw new Exception('Missing platform');
foreach(['root'=>'Сотрудники','KSAN_'=>'Настройки']as $query=>$section){
    if(!isset(DataController::search($admin,$editor,$accounts,$query)[$section]))throw new Exception($section);
    if(DataController::search(['is_root'=>0,'permissions_json'=>'[]'],$editor,$accounts,$query))throw new Exception('Access');
}
$groups=[];
$html['search']=renderAdmin('data',compact('q','matches','groups'));
