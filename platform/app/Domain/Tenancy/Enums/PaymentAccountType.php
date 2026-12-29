<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Enums;

/** How the customer has to send the money to a payment account. */
enum PaymentAccountType: string
{
    case SendMoney = 'send_money';
    case Payment = 'payment';
    case CashOut = 'cash_out';
}
