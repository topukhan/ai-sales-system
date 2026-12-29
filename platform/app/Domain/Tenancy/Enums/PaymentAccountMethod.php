<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Enums;

/** Where a customer of a shop can send money. */
enum PaymentAccountMethod: string
{
    case Bkash = 'bkash';
    case Nagad = 'nagad';
    case Rocket = 'rocket';
}
