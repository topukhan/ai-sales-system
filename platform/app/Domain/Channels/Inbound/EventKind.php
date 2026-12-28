<?php

declare(strict_types=1);

namespace App\Domain\Channels\Inbound;

/** What a channel tells us. */
enum EventKind: string
{
    case Message = 'message';
    case Postback = 'postback';
    case Referral = 'referral';

    /** A message this page sent, from our application or from Facebook's own. */
    case Echo = 'echo';
    /** Our messages have reached the customer's device, or were opened. */
    case Delivery = 'delivery';
    case Read = 'read';
    case Other = 'other';

    /** What we do not know is not kept, because nothing would use it. */
    public function isHandled(): bool
    {
        return $this !== self::Other;
    }

    public function isAboutOurMessages(): bool
    {
        return in_array($this, [self::Echo, self::Delivery, self::Read], true);
    }

    /** The customer said something, so somebody has to answer. */
    public function isCustomerMessage(): bool
    {
        return $this === self::Message || $this === self::Postback;
    }
}
