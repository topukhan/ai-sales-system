<?php

declare(strict_types=1);

namespace App\Domain\Orders\Enums;

/**
 * Where an order that is being put together stands. It is worked out from the draft, its quote and the orders of the
 * chat every time it is asked, and is never stored, so it cannot disagree with them. A draft is at exactly one stage,
 * the first of these that holds:
 *
 * AwaitingYes: the newest quote is open and is of the draft as it is now.
 * Ordered: the draft holds no product, and the newest quote was accepted into an order that is not cancelled.
 * ReadyForSummary: nothing the server needs for a quote is missing.
 * Collecting: something is missing.
 */
enum DraftStage: string
{
    case Collecting = 'collecting_details';
    case ReadyForSummary = 'ready_for_summary';
    case AwaitingYes = 'waiting_for_yes';
    case Ordered = 'ordered';
}
