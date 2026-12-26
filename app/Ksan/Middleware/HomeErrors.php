<?php
declare(strict_types=1);
namespace App\Ksan\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Redirect page navigations, never JSON/SSE, image loads or protected API operations. */
final class HomeErrors
{
    public static function navigation(Request $request): bool
    {
        $path=$request->getPathInfo();
        // A broken home page must not redirect to itself forever; an invalid thread query may be removed.
        if($path==='/'&&!$request->getQueryString())return false;
        if($request->expectsJson()||$request->header('X-Ksan-Fragment')||$request->header('X-Requested-With'))return false;
        $accept=(string)$request->header('Accept','');
        if(str_contains($accept,'text/event-stream')||str_contains($accept,'application/json'))return false;
        if(preg_match('~/(?:media|attachments|files)/|\.(?:css|js|png|jpe?g|webp|svg|ico|woff2?|map)$~i',$path))return false;
        $dest=(string)$request->header('Sec-Fetch-Dest','');
        return $dest==='document'||($dest===''&&str_contains($accept,'text/html'));
    }
    public function handle(Request $request,Closure $next)
    {
        try {$response=$next($request);}
        catch(\Throwable $error){
            $status=$error instanceof HttpExceptionInterface?$error->getStatusCode():
                ($error instanceof \Illuminate\Auth\Access\AuthorizationException?403:
                ($error instanceof \Illuminate\Database\Eloquent\ModelNotFoundException?404:0));
            if(!in_array($status,[403,404],true)||!self::navigation($request))throw $error;
            return $this->redirect($request);
        }
        if(!in_array($response->getStatusCode(),[403,404],true)||!self::navigation($request))return $response;
        $redirect=$this->redirect($request);
        foreach($response->headers->getCookies()as $cookie)$redirect->headers->setCookie($cookie);
        return $redirect;
    }
    private function redirect(Request $request): RedirectResponse
    {
        return new RedirectResponse('/',in_array($request->method(),['GET','HEAD'],true)?302:303,['Cache-Control'=>'private, no-store']);
    }
}
