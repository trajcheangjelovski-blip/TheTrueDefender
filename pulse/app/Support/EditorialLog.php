<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Editorial validation decisions (scorecard, publish-gate result, holds, dropped FAQs, promotions) go to
 * storage/logs/editorial-YYYY-MM-DD.log at info level. The app's LOG_LEVEL is "warning", which silently
 * dropped these lines from laravel.log. The scorecard is also stored on each post (fact_check.scorecard).
 */
final class EditorialLog
{
    public static function write(string $message): void
    {
        try {
            Log::build([
                'driver' => 'daily',
                'path' => storage_path('logs/editorial.log'),
                'level' => 'info',
                'days' => 60,
                'permission' => 0666,     // written by the scheduler/queue (root) and php-fpm (www-data)
            ])->info($message);
        } catch (\Throwable) {
            // Logging must never stop the pipeline.
        }
    }

    /** Write only when $state differs from the last state logged under $key (a held draft is re-checked every 10 minutes). */
    public static function onChange(string $key, string $state, string $message): void
    {
        $cacheKey = "editorial-log:{$key}";
        $hash = md5($state);
        try {
            if (Cache::get($cacheKey) === $hash) {
                return;
            }
            Cache::put($cacheKey, $hash, now()->addDays(3));
        } catch (\Throwable) {
        }
        self::write($message);
    }
}
