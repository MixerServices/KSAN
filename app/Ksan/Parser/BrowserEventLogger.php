<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/**
 * Structured, privacy-filtered events for queued browser workers.
 * Never writes page HTML, full URLs, cookies, credentials, form values or tokens.
 */
final class BrowserEventLogger
{
    private const SAFE_KEYS = [
        'platform_id','account_id','requested_id','selection','module','step','headless',
        'window_size','attempt','max','reason','seconds','run_id','task_id','kind',
        'target','processed','counts','ok','error_code','status','stage','authentication',
        'phase','provider','source','endpoint_id','origin','cached','pages','seen','field','tag','role','type','name',
        'changed','created','locked','images_saved','images_queued','image_errors',
        'category_conflicts','state','previous','profile','marketplace',
    ];

    public static function write(string $event, array $data = []): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $event)) return;
        $safe = [];
        foreach (self::SAFE_KEYS as $key) {
            if (!array_key_exists($key, $data)) continue;
            $value = $data[$key];
            if ($key === 'origin' && is_string($value)) {
                $parts = parse_url($value);
                $value = is_array($parts) && isset($parts['host'])
                    ? strtolower((string)($parts['scheme'] ?? 'https')).'://'.strtolower((string)$parts['host']).(isset($parts['port'])?':'.(int)$parts['port']:'')
                    : '';
            } elseif ($key === 'counts' && is_array($value)) {
                $value = array_intersect_key($value, array_flip(['queued','running','done','failed','pending','processed','total']));
                foreach ($value as $k => $v) if (!is_int($v) && !is_float($v)) unset($value[$k]);
            } elseif (is_string($value)) {
                $clean=preg_replace('/[\x00-\x1f\x7f]/u', '', $value) ?? '';
                if(preg_match('/^.{0,180}/us',$clean,$match))$value=$match[0];
                else $value=substr($clean,0,180);
            } elseif (!is_scalar($value) && $value !== null) {
                continue;
            }
            $safe[$key] = $value;
        }
        $record = ['time'=>gmdate('c'), 'event'=>$event, 'data'=>$safe];
        try {
            $line = json_encode($record, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
            $path = storage_path('logs/browser-events.log');
            $handle = @fopen($path, 'ab');
            if ($handle === false) return;
            try {
                if (flock($handle, LOCK_EX)) {
                    fwrite($handle, $line);
                    fflush($handle);
                    flock($handle, LOCK_UN);
                }
            } finally { fclose($handle); }
        } catch (\Throwable) {
            // Diagnostics must never break the parser job.
        }
    }
}
