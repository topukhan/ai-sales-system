<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Enums;

enum InboxStatus: string
{
    case Open = 'open';
    case WaitingCustomer = 'waiting_customer';
    case WaitingMerchant = 'waiting_merchant';
    case Closed = 'closed';
}
