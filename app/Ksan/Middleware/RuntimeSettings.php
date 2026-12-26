<?php
declare(strict_types=1);
namespace App\Ksan\Middleware;
use App\Ksan\Admin\SystemSettings;
use Illuminate\Http\Request;

/** Перечитывание перед разрешением scoped сервисов. Не редактирует .env и config cache. */
final class RuntimeSettings
{
    public function handle(Request $request,\Closure $next): mixed
    {
        app(SystemSettings::class)->apply();
        return $next($request);
    }
}
