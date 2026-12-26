<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
use App\Ksan\Parser\Browser\ChallengeImage;
interface ImageChallengeSession
{
    /** Only a single loaded IMG associated with a same-form response field/button. */
    public function captureChallenge(string $image,string $input,string $button): ChallengeImage;
    public function assertChallenge(ChallengeImage $capture,string $image,string $input,string $button): void;
}
