<?php
declare(strict_types=1);
namespace App\Ksan\Middleware;
use App\Ksan\L;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;

/** Сначала браузер, затем явный выбор и язык нового запроса; неопределённый язык — английский. */
final class Language
{
    public function handle(Request $request,Closure $next)
    {
        $base=$request->session()->get('ksan_locale')?:$request->cookie('ksan_language')?:L::browser($request->header('Accept-Language'));
        if(!preg_match('/^[a-z]{2}$/D',(string)$base))$base='en';
        if(in_array($request->query('lang'),['en','ru'],true))$base=$request->query('lang');
        if($request->isMethod('POST')&&is_string($request->input('message')))$base=L::message($request->input('message'),$base);
        App::setLocale($base);
        L::useOverrides([]); // No cross-request leak in a persistent worker.
        try {L::useOverrides((new \App\Ksan\VexaContent(app(\App\Ksan\State::class)->db))->overrides());}catch(\Throwable){}
        $request->attributes->set('ksan_response_language',$base);
        $request->session()->put('ksan_locale',$base);
        Cookie::queue(cookie('ksan_language',$base,43200,'/',null,$request->isSecure(),true,false,'lax'));
        $response=$next($request);
        $response->headers->set('Content-Language',in_array($base,['en','ru'],true)?$base:'en');
        // Персональные страницы и так no-store; media-заглушка не содержит текст, зависящий от языка.
        return $response;
    }
}
