<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Enums;

/** What the merchant wants to happen with an advance payment. */
enum AdvanceRule: string
{
    case Off = 'off';
    case Ask = 'ask';
    case Required = 'required';

    /**
     * The value orders read. Any value but "none" makes an order wait for a verified payment, so only Required may
     * give one: asking for an advance must never hold an order back.
     */
    public function orderMode(): string
    {
        return $this === self::Required ? 'partial' : 'none';
    }
}
