<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Domain\Channels\Contracts\ChannelSender;
use App\Domain\Channels\Sending\OutgoingMessage;
use App\Domain\Channels\Sending\SendResult;

/** The page of an outgoing message is the phone number ID here. */
final class WhatsAppSender implements ChannelSender
{
    /** Meta: the longest text that may carry reply buttons. */
    private const BUTTON_TEXT_LIMIT = 1024;

    public function __construct(private readonly MetaGraph $graph) {}

    public function send(OutgoingMessage $message): SendResult
    {
        $answer = $this->graph->post(rawurlencode($message->pageId).'/messages', $message->accessToken, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            // Comes back in the status reports and proves that Meta took this message.
            'biz_opaque_callback_data' => $message->reference,
        ] + $this->recipient($message->recipientId) + $this->content($message));

        return MetaSendResult::of($answer, $answer->data['messages'][0]['id'] ?? null, $message->reference, 'WhatsApp');
    }

    /** @return array<string, string> A phone number is only digits. A user ID starts with the country and a period. */
    private function recipient(string $customerId): array
    {
        // Without the plus, Meta may put the country code of the shop in front.
        return ctype_digit($customerId) ? ['to' => "+{$customerId}"] : ['recipient' => $customerId];
    }

    /** @return array<string, mixed> A text that is too long for buttons goes without them, never cut. */
    private function content(OutgoingMessage $message): array
    {
        if ($message->quickReplies === [] || mb_strlen($message->text) > self::BUTTON_TEXT_LIMIT) {
            return ['type' => 'text', 'text' => ['body' => $message->text]];
        }
        $buttons = array_map(static fn (array $button): array => [
            'type' => 'reply', 'reply' => ['id' => $button['payload'], 'title' => $button['title']],
        ], $message->quickReplies);

        return ['type' => 'interactive', 'interactive' => [
            'type' => 'button', 'body' => ['text' => $message->text], 'action' => ['buttons' => $buttons],
        ]];
    }
}
