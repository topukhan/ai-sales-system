<?php

declare(strict_types=1);

namespace App\Domain\Ai\Words;

/** What a customer asks for that the server decides itself. The value of the first three is the handover reason. */
enum CustomerIntent: string
{
    case Person = 'asked_for_person';
    case Complaint = 'complaint';
    case RefundDemand = 'refund_ambiguous';
    case RefundQuestion = 'refund_question';
}
