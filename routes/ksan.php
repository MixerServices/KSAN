<?php
use Illuminate\Support\Facades\Route;
use App\Ksan\Controller;
// The page is always /; a legacy empty prefix must not register a redirect on /.
$ksanApiPrefix=trim((string)config('ksan.prefix','search'),'/')?:'search';

// Стандартный web middleware сохраняет CSRF и сессию. IP-throttle к маршрутам не добавляется.
$prefix=config('ksan.prefix','search');
if(!is_string($prefix)||!preg_match('~^[a-zA-Z0-9/_-]+$~D',$prefix))throw new RuntimeException('Неверный KSAN_PREFIX.');
Route::get($prefix.'/media/{uid}/image',\App\Ksan\MediaController::class)->where('uid','[a-zA-Z0-9_-]+\.(?:png|jpg|jpeg|webp)')->middleware(\App\Ksan\Middleware\PublicErrors::class)->name('ksan.image');
Route::get($prefix.'/media/{uid}',\App\Ksan\MediaController::class)->where('uid','[a-zA-Z0-9_-]+\.(?:png|jpg|jpeg|webp)')->middleware(\App\Ksan\Middleware\PublicErrors::class)->name('ksan.media');
Route::get('/',[Controller::class,'index'])->middleware([\App\Ksan\Middleware\PublicErrors::class,\App\Ksan\Middleware\OnionLocation::class,'web',\App\Ksan\Middleware\Language::class])->name('ksan.index');
Route::get('/api',[Controller::class,'information'])->middleware([\App\Ksan\Middleware\PublicErrors::class,\App\Ksan\Middleware\OnionLocation::class,'web',\App\Ksan\Middleware\Language::class])->name('ksan.api.docs');
Route::middleware([\App\Ksan\Middleware\PublicErrors::class,\App\Ksan\Middleware\OnionLocation::class,'web',\App\Ksan\Middleware\Language::class])->prefix($prefix)->name('ksan.')->group(function(){
    Route::get('/',[Controller::class,'legacyIndex'])->name('legacy');
    Route::get('/ai/status',[Controller::class,'aiStatus'])->name('ai.status');
    Route::post('/ai/probe',[Controller::class,'aiProbe'])->name('ai.probe');
    Route::post('/message',[Controller::class,'message'])->name('message');
    Route::post('/new',[Controller::class,'newThread'])->name('new');
    Route::get('/history',[Controller::class,'history'])->name('history');
    Route::get('/item/{ref}',[Controller::class,'detail'])->where('ref','(?:seller|offer|platform):[1-9][0-9]*')->name('detail');
    Route::get('/activity/{ref}',[Controller::class,'activity'])->where('ref','(?:seller|offer|platform):[1-9][0-9]*')->name('activity');
    Route::get('/reviews/{ref}',[Controller::class,'reviewPage'])->where('ref','(?:seller|offer):[1-9][0-9]*')->name('reviews');
    Route::post('/link-views',[Controller::class,'linkViews'])->name('link.views');
    Route::get('/links/{ref}',[Controller::class,'links'])->where('ref','(?:seller|offer|platform):[1-9][0-9]*')->name('links');
    Route::get('/project-go/{uid}',[Controller::class,'projectGo'])->where('uid','[a-f0-9]{32}')->name('project.go');
    Route::get('/go/{uid}',[Controller::class,'go'])->where('uid','[a-f0-9]{32}')->name('go');

});
