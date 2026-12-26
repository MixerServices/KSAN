<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** Необязательная возможность модуля: проверенные селекторы без записи в БД. */
interface SelectorDefaults
{
    public function selectorDefaults(): array;
}
