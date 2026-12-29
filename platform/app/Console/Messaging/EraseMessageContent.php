<?php

declare(strict_types=1);

namespace App\Console\Messaging;

use App\Application\Messaging\ContentErasure;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

/** Every night. With --tenant it erases at once, for example when a business leaves. */
final class EraseMessageContent extends Command
{
    protected $signature = 'messages:erase-content {--tenant= : Erase everything finished of this tenant ID now}';

    protected $description = 'Erase stored webhook content whose time is over';

    public function handle(ContentErasure $erasure): int
    {
        $tenant = $this->option('tenant');
        if ($tenant === null) {
            $this->info("Erased the content of {$erasure->eraseExpired()} events.");

            return self::SUCCESS;
        }

        if (! ctype_digit((string) $tenant) || Tenant::query()->whereKey((int) $tenant)->doesntExist()) {
            $this->error('There is no tenant with this ID. Nothing was erased.');

            return self::FAILURE;
        }

        $result = $erasure->eraseTenant((int) $tenant);
        $this->info("Erased the content of {$result['erased']} events.");
        if ($result['unfinished'] > 0) {
            $this->warn("{$result['unfinished']} events are not processed yet and keep their content. Run this again when they are.");
        }

        return self::SUCCESS;
    }
}
