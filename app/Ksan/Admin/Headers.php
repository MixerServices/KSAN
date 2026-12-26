<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Closure;
use Illuminate\Http\Request;

/** Непубличный адрес не является защитой: нужны HTTPS, авторизация и права на каждом действии. */
final class Headers
{
    public function handle(Request $request,Closure $next)
    {
        if(config('ksan.admin.require_https',true)&&!$request->isSecure())abort(403,\App\Ksan\L::t('Административный вход разрешён только через HTTPS.'));
        $response=$next($request);
        foreach(['Cache-Control'=>'private, no-store','X-Robots-Tag'=>'noindex, nofollow, noarchive','X-Frame-Options'=>'DENY',
            'Referrer-Policy'=>'no-referrer','X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"default-src 'self'; img-src 'self'; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'"]as $k=>$v)$response->headers->set($k,$v);
        return $response;
    }
}
