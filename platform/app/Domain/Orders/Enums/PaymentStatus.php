<?php

declare(strict_types=1);

namespace App\Domain\Orders\Enums;

enum PaymentStatus: string
{
    case NotRequired = 'not_required';
    case AwaitingPayment = 'awaiting_payment';
    case ProofSubmitted = 'proof_submitted';
    case Verified = 'verified';
}
