<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Enums;

/** What the merchant wants to happen with an advance payment. */
enum AdvanceRule: string
{
    case Off = 'off';
    case Ask = 'ask';
    case Required = 'required';
}
