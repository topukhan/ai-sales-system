<?php

declare(strict_types=1);

namespace App\Domain\Channels\Inbound;

/**
 * One event of a webhook, the same for every channel. Its JSON form is what is stored, encrypted, until it is erased.
 */
final readonly class InboundEvent
{
    private const OLDEST_DAYS = 30;

    /**
     * @param  string  $key  Unique within the channel. The same event sent again has the same key.
     * @param  ?int  $sentAtMs  By the clock of the channel, in milliseconds since 1970.
     * @param  list<array<string, string|float>>  $attachments  See Attachment.
     * @param  ?array<string, string>  $referral  See AdReference.
     * @param  ?string  $messageId  Echo: the channel's ID of the message.
     * @param  ?string  $reference  Echo and reports: what we sent along, so it is our own message. See OutgoingMessage.
     * @param  ?int  $throughMs  Delivery and read: everything sent until this moment.
     * @param  list<string>  $messageIds  Delivery and read: the channel's IDs, when it names them.
     * @param  ?string  $buttonPayload  Message: the payload of the button the customer pressed to write it.
     * @param  ?int  $errorCode  Failed: the channel's number for the reason.
     */
    public function __construct(
        public EventKind $kind,
        public string $key,
        public string $customerId,
        public ?int $sentAtMs = null,
        public string $text = '',
        public array $attachments = [],
        public ?array $referral = null,
        public ?string $messageId = null,
        public ?string $reference = null,
        public ?int $throughMs = null,
        public array $messageIds = [],
        public ?string $buttonPayload = null,
        public ?int $errorCode = null,
    ) {}

    /** The channel's time orders the messages of a chat. One that cannot be true is replaced by when we received it. */
    public function receivedAt(int $nowMs): self
    {
        $isPossible = $this->sentAtMs !== null && $this->sentAtMs <= $nowMs && $this->sentAtMs >= $nowMs - self::OLDEST_DAYS * 86_400_000;

        return new self(...['sentAtMs' => $isPossible ? $this->sentAtMs : $nowMs] + get_object_vars($this));
    }

    public function toJson(): string
    {
        return json_encode(get_object_vars($this), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new self(...['kind' => EventKind::from($data['kind'])] + $data);
    }
}
