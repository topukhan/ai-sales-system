<?php

declare(strict_types=1);

namespace App\Domain\Channels\Contracts;

use App\Domain\Channels\Meta\PageCheck;
use SensitiveParameter;

/** Questions to Meta about a Facebook page. Never call it while a database transaction is open. */
interface PageAccess
{
    /** Does this access token belong to this page, for our app? */
    public function check(string $pageId, #[SensitiveParameter] string $accessToken): PageCheck;

    /** Asks Meta to send us what happens on the page. @return ?string Null when it does, else the error code. */
    public function subscribe(string $pageId, #[SensitiveParameter] string $accessToken): ?string;
}
