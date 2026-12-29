<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

use App\Domain\Channels\Contracts\ChannelSender;
use App\Domain\Channels\Meta\MetaErrors;
use App\Domain\Channels\Sending\OutgoingMessage;
use App\Domain\Channels\Sending\SendOutcome;
use App\Domain\Channels\Sending\SendResult;
use Illuminate\Support\Facades\Log;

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

        $messageId = $answer->data['message_id'] ?? null;
        if ($answer->isOk() && is_string($messageId) && $messageId !== '' && strlen($messageId) <= 191) {
            return SendResult::accepted($messageId);
        }

        $outcome = match (true) {
            $answer->error !== null => MetaErrors::outcome($answer->error, (int) $answer->status),
            $answer->neverLeft, $answer->status === 429 => SendOutcome::TryLater,
            // An answer without an error number says no only when it blames the request.
            $answer->status !== null && $answer->status >= 400 && $answer->status < 500 && $answer->status !== 408 => SendOutcome::Refused,
            default => SendOutcome::Unclear,
        };
        $code = $answer->code() ?? 'no_message_id';
        Log::warning('A message was not accepted by Messenger.', ['delivery' => $message->reference, 'outcome' => $outcome->name, 'code' => $code]);

        return SendResult::of($outcome, $code);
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
