<?php
declare(strict_types=1);
namespace App\Ksan\Middleware;
use Illuminate\Http\Request;
final class OnionLocation
{
    public function handle(Request $request,\Closure $next)
    {
        $response=$next($request);
        if(in_array($request->method(),['GET','HEAD'],true)&&$response->getStatusCode()===200){
            // Query может содержать ID личного диалога; не передаём его в другой origin.
            $url=\App\Ksan\OnionLocation::target((string)config('ksan.onion_url',''),$request->isSecure(),$request->getHost(),$request->getPathInfo());
            if($url)$response->headers->set('Onion-Location',$url);
        }return $response;
    }
}
