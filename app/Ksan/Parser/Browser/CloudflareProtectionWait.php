<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;

/**
 * Read-only observation of a browser security interstitial.
 * Never presses Ignore & Proceed, submits a form, injects click events,
 * or interacts with Turnstile. An operator may resolve it in the open browser.
 */
final class CloudflareProtectionWait
{
    /**
     * @param \Closure():bool $warningVisible Fresh, trusted check of the warning state.
     * @param \Closure(int):void $pause Waits without navigation, clicks or form submits.
     * @param \Closure():void $checkpoint Checks cancellation and current worker lease.
     * @param object|null $browser Optional browser handle, reserved for read-only diagnostics.
     * @param bool $proceedOnFailure true: don't raise a warning-persistence exception;
     *                                    return false instead. It never means that the
     *                                    warning has cleared or that parsing may continue.
     * @return bool true only when warningVisible() confirms the warning is gone.
     */
    public static function untilCleared(
        \Closure $warningVisible,
        \Closure $pause,
        \Closure $checkpoint,
        int $checks = 5,
        int $intervalMs = 3000,
        ?object $browser = null,
        bool $proceedOnFailure = true
    ): bool {
        // $browser is intentionally not used to simulate interaction with an
        // interstitial; the trusted closure supplies the observable state.
        $checks = max(1, min(10, $checks));
        $intervalMs = max(100, min(30000, $intervalMs));
        for ($i = 0; $i < $checks; $i++) {
            $checkpoint();
            $pause($intervalMs);
            $checkpoint();
            if (!$warningVisible()) {
                return true;
            }
        }

        if (!$proceedOnFailure) {
            throw new \App\Ksan\Parser\ParserException(
                'PHISHING_WARNING_PERSISTED',
                'Предупреждение безопасности не исчезло. Сканирование не продолжено.'
            );
        }
        return false;
    }

}
