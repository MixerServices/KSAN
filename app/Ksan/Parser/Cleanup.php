<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/** Один shutdown-handler на PHP-процесс; завершённые jobs не удерживаются в памяти. */
final class Cleanup
{
    private static bool $registered = false;
    private static array $callbacks = [];
    public static function add(string $id, \Closure $callback): void
    {
        if (!self::$registered) {
            register_shutdown_function(static function(): void {
                foreach (self::$callbacks as $fn) { try { $fn(); } catch (\Throwable) {} }
            });
            self::$registered = true;
        }
        self::$callbacks[$id] = $callback;
    }
    public static function remove(string $id): void { unset(self::$callbacks[$id]); }
}
