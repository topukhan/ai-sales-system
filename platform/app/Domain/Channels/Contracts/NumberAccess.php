<?php

declare(strict_types=1);

namespace App\Domain\Channels\Contracts;

use App\Domain\Channels\Meta\PageCheck;
use SensitiveParameter;

/** Questions to Meta about a WhatsApp number. Never call it while a database transaction is open. */
interface NumberAccess
{
    /** Does this access token reach this number in this WhatsApp account, for our app? */
    public function check(string $numberId, string $accountId, #[SensitiveParameter] string $accessToken): PageCheck;

    /** Asks Meta to send us what happens in the account. @return ?string Null when it does, else the error code. */
    public function subscribe(string $accountId, #[SensitiveParameter] string $accessToken): ?string;
}
