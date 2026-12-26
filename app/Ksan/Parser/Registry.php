<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Parser\Contracts\MarketplaceModule;
final class Registry
{
    public function __construct(private array $classes) {}
    public function options(): array
    {
        $out=[''=>'Не выбран'];foreach(array_keys($this->classes)as $key)$out[$key]=$this->get($key)->name();return $out;
    }
    public function defaults(string $key): array
    {
        $module=$this->get($key);
        return $module instanceof \App\Ksan\Parser\Contracts\SelectorDefaults ? LoginConfig::validate($module->selectorDefaults()) : [];
    }
    public function get(string $key): MarketplaceModule
    {
        PrivateFiles::key($key);
        $class = $this->classes[$key] ?? null;
        if (!is_string($class) || !is_subclass_of($class, MarketplaceModule::class)) {
            throw new ParserException('UNKNOWN_MODULE', 'Модуль не зарегистрирован в config/ksan-parser.php.');
        }
        return new $class();
    }
}
