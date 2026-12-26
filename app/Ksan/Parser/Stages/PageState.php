<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Stages;
use App\Ksan\Parser\ParserException;
use App\Ksan\Parser\Browser\ProtectionProbe;

/** В PHP передаются только признаки, не HTML страницы и не значения полей. */
final readonly class PageState
{
    public const SIGNALS=['account_review','deleted','blocked','prechallenge','challenge','error','authenticated','guest','login','password','submit',
        'cloudflare','phishing','bumerang_ready','bumerang_currency','bumerang_logout','captcha_rejected','site_notice',...ProtectionProbe::FIELDS];
    public function __construct(public string $state,public array $signals,public array $configured)
    {
        if (!in_array($state,['account_review','deleted','blocked','prechallenge','challenge','login_challenge','cloudflare','phishing','rejected','authenticated','guest','unknown'],true)) throw new ParserException('INVALID_RESULT','Неизвестное состояние страницы.');
        foreach ([$signals,$configured] as $map) foreach ($map as $k=>$v) {
            if (!in_array($k,self::SIGNALS,true) || !is_bool($v)) throw new ParserException('INVALID_RESULT','Допускаются только именованные булевы признаки страницы.');
        }
    }
    public function terminal(): bool { return in_array($this->state,['account_review','deleted','blocked'],true); }
    public function protectionStop(): bool { return in_array($this->state,['cloudflare','phishing'],true); }
    public function requiresChallenge(): bool { return in_array($this->state,['prechallenge','challenge','login_challenge'],true); }
    public function report(bool $confirmed=false): array
    {
        return [
            'state'=>$this->state,
            'stage'=>match($this->state) {
                'account_review'=>'account_review', 'deleted'=>'account_deleted', 'blocked'=>'account_blocked',
                'cloudflare'=>'antibot_detected', 'phishing'=>'security_warning',
                'prechallenge','challenge','login_challenge'=>'challenge_required', 'rejected'=>'auth_rejected',
                'authenticated'=>'authenticated', default=>'auth_unconfirmed',
            },
            'authentication'=>match($this->state) {
                'account_review','deleted','blocked','rejected'=>'rejected',
                'authenticated'=>'authenticated', default=>'unknown',
            },
            'signals'=>$this->signals, 'configured'=>$this->configured,
            'terminal_confirmed'=>$confirmed && $this->terminal(),
            'protection_confirmed'=>$confirmed && $this->state==='cloudflare',
        ];
    }
}
