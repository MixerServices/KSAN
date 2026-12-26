<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Db;

/** Выбор производится под configuration lock. Lease живёт до закрытия Chrome. */
final class AccountPool
{
    public function __construct(private Db $db) {}

    public static function requested(string $value): ?int
    {
        if ($value === '' || $value === 'random') return null;
        if (!ctype_digit($value) || strlen(ltrim($value, '0')) > 18 || (int) $value < 1) {
            throw new ParserException('IDS_REQUIRED', '--account: положительный ID, random либо отсутствие параметра.');
        }
        return (int) $value;
    }

    /** @return array{account_id:int,lease:Lease,selection:string} */
    public function acquire(array $s, ?int $requested,bool $strict=false): array
    {
        $platform = (int) $s['platform_id'];
        $rows = $requested === null
            ? $this->db->all('SELECT id FROM parser_accounts WHERE platform_id=? AND enabled=1 ORDER BY RANDOM()', [$platform])
            : $this->db->all('SELECT id FROM parser_accounts WHERE platform_id=? AND enabled=1 AND id=?', [$platform, $requested]);
        if (!$rows) throw new ParserException($requested === null ? 'NO_ENABLED_ACCOUNTS' : 'ACCOUNT_UNAVAILABLE', 'Нет подходящего включённого аккаунта этой площадки.');
        if($requested!==null&&!$strict)$rows=array_merge($rows,$this->db->all('SELECT id FROM parser_accounts WHERE platform_id=? AND enabled=1 AND id<>? ORDER BY RANDOM()',[$platform,$requested]));
        foreach ($rows as $row) {
            $account = (int) $row['id'];
            $lease = null;
            try {
                $lease = Lease::acquire($s['root'], 'platform-'.$platform, 'account-'.$account, min(5,(int)$s['max_browsers_per_marketplace']));
                // Чужой/аварийно оставленный Chrome не открывается и не очищается автоматически.
                $lock = (new Profiles($s['root']))->path($platform, $account).'/SingletonLock';
                if (file_exists($lock) || is_link($lock)) throw new ParserException('EXTERNAL_PROFILE_LOCK', 'Профиль занят Chrome или требует проверки оставшегося SingletonLock.');
                return ['account_id'=>$account, 'lease'=>$lease, 'selection'=>$requested === null ? 'random' : ($account===$requested?'explicit':'fallback'),'requested_id'=>$requested];
            } catch (ParserException $e) {
                $lease?->release();
                if (($requested !== null && $strict) || !in_array($e->reason, ['PROFILE_BUSY', 'EXTERNAL_PROFILE_LOCK'], true)) throw $e;
            }
        }
        throw new ParserException('NO_FREE_ACCOUNTS', 'Все включённые аккаунты заняты. Новые профили взамен занятых не создаются.');
    }
}
