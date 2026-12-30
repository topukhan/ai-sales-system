<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Domain\Channels\Contracts\ChannelSender;
use App\Domain\Channels\Sending\OutgoingMessage;
use App\Domain\Channels\Sending\SendResult;

final class MessengerSender implements ChannelSender
{
    public function __construct(private readonly MetaGraph $graph) {}

    public function send(OutgoingMessage $message): SendResult
    {
        $answer = $this->graph->post(rawurlencode($message->pageId).'/messages', $message->accessToken, [
            'recipient' => ['id' => $message->recipientId],
            // An answer inside the 24 hours. We never use the tags that allow more.
            'messaging_type' => 'RESPONSE',
            'message' => $this->content($message),
        ]);

        return MetaSendResult::of($answer, $answer->data['message_id'] ?? null, $message->reference, 'Messenger');
    }

    /** @return array<string, mixed> */
    private function content(OutgoingMessage $message): array
    {
        $content = ['text' => $message->text, 'metadata' => $message->reference];
        foreach ($message->quickReplies as $button) {
            $content['quick_replies'][] = ['content_type' => 'text'] + $button;
        }

        return $content;
    }
}
