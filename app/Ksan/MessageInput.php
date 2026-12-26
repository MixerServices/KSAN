<?php
declare(strict_types=1);
namespace App\Ksan;

/** Shared HTTP validation contract, independently testable with Illuminate Validator. */
final class MessageInput
{
    public static function rules(int $maxChars): array
    {
        return [
            'marketplace_ref'=>['bail','nullable','string','regex:/^platform:[1-9][0-9]{0,17}$/D','prohibits:report_ref'],
            'report_ref'=>['bail','nullable','string','regex:/^(seller|offer|platform):[1-9][0-9]*$/D','prohibits:marketplace_ref'],
            'message'=>['required','string','max:'.max(1,$maxChars)],
            'thread'=>['required','string','regex:/^[a-f0-9]{32}$/D'],
            'request_id'=>['required','string','regex:/^[a-f0-9]{32}$/D'],
        ];
    }
}
