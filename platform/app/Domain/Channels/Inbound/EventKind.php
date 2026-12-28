<?php

declare(strict_types=1);

namespace App\Domain\Channels\Inbound;

/** What a channel tells us. Every kind is recognised; only the ones something handles are saved. */
enum EventKind: string
{
    case Message = 'message';
    case Postback = 'postback';
    case Referral = 'referral';

    /** A message this page sent, from our application or from Facebook's own. */
    case Echo = 'echo';
    case Delivery = 'delivery';
    case Read = 'read';
    case Other = 'other';

    /** Content of the other kinds is not kept, because nothing would use it. */
    public function isHandled(): bool
    {
        return in_array($this, [self::Message, self::Postback, self::Referral], true);
    }

    /** The customer said something, so somebody has to answer. */
    public function isCustomerMessage(): bool
    {
        return $this === self::Message || $this === self::Postback;
    }
}
