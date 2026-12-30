<?php

declare(strict_types=1);

namespace App\Domain\Orders\Enums;

/**
 * Where an order that is being put together stands. It is worked out from the draft, its quote and the orders of the
 * chat every time it is asked, and is never stored, so it cannot disagree with them.
 */
enum DraftStage: string
{
    case Collecting = 'collecting_details';
    case ReadyForSummary = 'ready_for_summary';
    case AwaitingYes = 'waiting_for_yes';
    case Ordered = 'ordered';
}
