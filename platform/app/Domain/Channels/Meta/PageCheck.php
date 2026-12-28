<?php

declare(strict_types=1);

namespace App\Domain\Channels\Meta;

final readonly class PageCheck
{
    /** Meta did not answer, so nothing is known. */
    public const UNREACHABLE = 'unreachable';

    /** @param  ?string  $reason  Null: the token belongs to the page. */
    public function __construct(public ?string $reason, public ?string $code = null) {}

    public function isConfirmed(): bool
    {
        return $this->reason === null;
    }

    public function isRefused(): bool
    {
        return ! $this->isConfirmed() && $this->reason !== self::UNREACHABLE;
    }
}
