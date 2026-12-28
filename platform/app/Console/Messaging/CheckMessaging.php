<?php

declare(strict_types=1);

namespace App\Console\Messaging;

use App\Application\Messaging\AutoReply;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Audit\Models\SystemAuditLog;
use Illuminate\Console\Command;

/** For the person who runs the server: which settings are in effect, and what is wrong with them. */
final class CheckMessaging extends Command
{
    protected $signature = 'messages:check';

    protected $description = 'Show who answers customers and which messaging settings are wrong or missing';

    public function handle(MessagingSettings $settings): int
    {
        $this->line('Automatic replies: '.match ($settings->autoReply()) {
            AutoReply::Off => 'off. Chats wait for a person.',
            AutoReply::Fixed => 'every customer gets the text in AUTO_REPLY_TEXT.',
            AutoReply::Ai => 'the AI answers.',
        });
        $this->line("Quiet time before a reply: {$settings->quietSeconds()} seconds, at most {$settings->maxWaitSeconds()}.");
        $this->line("Webhook content is erased {$settings->keepProcessedDays()} days after processing, {$settings->keepFailedDays()} days after it failed.");

        $this->listUnknownChannels();

        $problems = $settings->problems();
        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }

    /** The usual reason why a correctly signed message never shows up in an inbox. */
    private function listUnknownChannels(): void
    {
        SystemAuditLog::query()->where('event', SystemAuditLog::CHANNEL_NOT_ACTIVE)->where('created_at', '>=', now()->subDay())
            ->latest('id')->limit(1000)->get()
            ->countBy(static fn (SystemAuditLog $row): string => "{$row->metadata['channel_type']} {$row->metadata['external_identifier']}")
            ->each(fn (int $webhooks, string $channel) => $this->warn("In the last 24 hours, {$webhooks} webhooks came for {$channel}, which no shop has as an active channel. They were not kept."));
    }
}
