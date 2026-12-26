<?php
declare(strict_types=1);
namespace App\Ksan\Admin;

/** Ошибки предметных полей возвращаются форме без SQL, ключей API и приватных данных. */
final class FieldError extends \RuntimeException
{
    public function __construct(public readonly array $errors) {parent::__construct('ADMIN_FIELDS_INVALID');}
}
