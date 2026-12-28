<?php

declare(strict_types=1);

namespace App\Domain\Channels\Sending;

enum SendOutcome
{
    /** The channel took it and gave it an ID. */
    case Accepted;
    /** The channel certainly did not take it, and may take it later. The only one that is sent again. */
    case TryLater;
    /** The channel certainly did not take it and will not. */
    case Refused;
    /** Too long since the customer wrote. */
    case WindowClosed;
    /** The channel does not accept our access at all, so no other message can go out either. */
    case NeedsReconnect;
    /** It may have taken it. Sending again could reach the customer twice. */
    case Unclear;
}
