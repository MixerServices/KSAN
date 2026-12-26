<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** One read-only snapshot: selectors, origin, browser health and adapter evidence. */
interface PageSignalsSession
{
    public function pageSignals(array $selectors,bool $protection,bool $bumerang): array;
}
