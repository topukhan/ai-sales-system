<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** A message in the log for the person who runs the server. The same one at most once an hour. */
final class SettingWarning
{
    public static function log(string $message): void
    {
        try {
            $isNew = Cache::add('setting-warning:'.hash('sha256', $message), true, 3600);
        } catch (Throwable) {
            // The cache may be in the database that is down. Better twice than never.
            $isNew = true;
        }

        if ($isNew) {
            Log::warning($message);
        }
    }
}
