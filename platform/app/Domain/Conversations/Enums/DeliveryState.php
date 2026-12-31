<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Enums;

/** What is known about one message on its way to the customer. */
enum DeliveryState: string
{
    case Pending = 'pending';
    /** Claimed: the request to the channel may be on its way. */
    case Sending = 'sending';
    /** The channel clearly did not take it and may take it later. */
    case FailedRetryable = 'failed_retryable';
    /** Nobody knows whether the channel took it. It is never sent again by itself. */
    case Unknown = 'unknown';
    case FailedPermanent = 'failed_permanent';
    case Skipped = 'skipped';
    /** From here on there is evidence: the channel gave the message an ID or showed it to us. */
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';

    /** @return list<self> Still to be sent. */
    public static function waiting(): array
    {
        return [self::Pending, self::FailedRetryable];
    }

    /** Not decided yet: the channel may still get it from us. */
    public function isOnItsWay(): bool
    {
        return in_array($this, [...self::waiting(), self::Sending], true);
    }

    public function isSent(): bool
    {
        return $this->evidence() > 0;
    }

    /** A channel that only accepts a message may report its failure later. Proof of delivery is never taken back. */
    public function mayFailByReport(): bool
    {
        return in_array($this, [self::Sending, self::Sent, self::Unknown], true);
    }

    /**
     * Evidence always wins and never goes back. Everything else can only happen to a message that is not decided yet.
     *
     * @param  bool  $failureReported  The channel said that it failed: "sent" is no evidence against that any more.
     */
    public function mayBecome(self $next, bool $failureReported = false): bool
    {
        if ($next->isSent()) {
            return $next->evidence() > max($this->evidence(), $failureReported ? self::Sent->evidence() : 0);
        }

        return match ($this) {
            self::Pending, self::FailedRetryable => in_array($next, [self::Sending, self::Skipped], true),
            self::Sending => $next !== self::Sending && $next !== self::Skipped,
            default => false,
        };
    }

    private function evidence(): int
    {
        return match ($this) {
            self::Sent => 1,
            self::Delivered => 2,
            self::Read => 3,
            default => 0,
        };
    }
}
