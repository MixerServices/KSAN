<?php
declare(strict_types=1);
namespace App\Ksan\Middleware;

use App\Ksan\L;
use Closure;
use Illuminate\Http\Request;

/** Public search shows conversational errors; technical details remain in server reports. */
final class PublicErrors
{
    public function handle(Request $request,Closure $next)
    {
        try {
            $original=$next($request);
        } catch(\Throwable $error) {
            $status=$this->status($error);
            if($status>=500)report($error);
            return $this->safeResponse($request,$status);
        }

        // Laravel's routing pipeline can render an exception before returning through
        // middleware. Sanitise those responses too, even when APP_DEBUG is enabled.
        if(!is_object($original)||!method_exists($original,'getStatusCode'))return $original;
        $status=$original->getStatusCode();
        if(($original->exception??null) instanceof \Illuminate\Validation\ValidationException)$status=422;
        if($status<400)return $original;
        if($status===409&&$original instanceof \Illuminate\Http\JsonResponse&&($original->getData(true)['code']??'')==='THREAD_EXPIRED')return $original;
        $safe=$this->safeResponse($request,$status);

        // Outer middleware receives the cookies already added by the web group.
        // Keep them (and throttling/language metadata), never the debug body/headers.
        if(isset($original->headers)&&is_object($original->headers)){
            foreach($original->headers->getCookies()as $cookie)$safe->headers->setCookie($cookie);
            foreach(['Retry-After','Content-Language']as $name){
                $value=$original->headers->get($name);
                if($value!==null)$safe->headers->set($name,$value);
            }
        }
        return $safe;
    }

    private function status(\Throwable $error): int
    {
        if($error instanceof \Illuminate\Validation\ValidationException)return 422;
        if($error instanceof \Illuminate\Session\TokenMismatchException)return 419;
        return $error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface?$error->getStatusCode():500;
    }

    private function safeResponse(Request $request,int $status)
    {
        $message=match($status){
            404=>L::t('Эта страница больше не доступна. Давайте найдём другой вариант.'),
            419=>L::t('Сессия обновилась. Перезагрузите страницу.'),
            422=>L::t('Не получилось отправить сообщение. Обновите страницу и попробуйте ещё раз.'),
            429=>L::t('Давайте сделаем небольшую паузу. Попробуйте отправить запрос чуть позже.'),
            default=>L::t('Не получилось завершить поиск. Попробуйте ещё раз чуть позже.'),
        };
        if($request->expectsJson()||str_contains((string)$request->header('Accept',''),'text/event-stream')){
            return response()->json(['message'=>$message],$status)->header('Cache-Control','private, no-store');
        }
        return response()->view('ksan::unavailable',['message'=>$message],$status)->header('Cache-Control','private, no-store');
    }
}
