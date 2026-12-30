<?php

declare(strict_types=1);

namespace App\Console\Messaging;

use App\Application\Channels\ConnectionText;
use App\Application\Messaging\AutoReply;
use App\Application\Messaging\Heartbeats;
use App\Application\Messaging\MessagingSettings;
use App\Domain\Audit\Models\SystemAuditLog;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\MessageDelivery;
use App\Infrastructure\Ai\GeminiAddress;
use App\Infrastructure\Meta\MetaAddress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** For the person who runs the server: which settings are in effect, and what is wrong with them or with a channel. */
final class CheckMessaging extends Command
{
    protected $signature = 'messages:check';

    protected $description = 'Show who answers customers, and which messaging settings and channels do not work';

    public function handle(MessagingSettings $settings, Heartbeats $heartbeats): int
    {
        $problem = $this->databaseProblem();
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $this->line('Automatic replies: '.match ($settings->autoReply()) {
            AutoReply::Off => 'off. Chats wait for a person.',
            AutoReply::Fixed => 'every customer gets the text in AUTO_REPLY_TEXT.',
            AutoReply::Ai => 'the AI answers.',
        });
        $this->line("Quiet time before a reply: {$settings->quietSeconds()} seconds, at most {$settings->maxWaitSeconds()}.");
        $this->line("Webhook content is erased {$settings->keepProcessedDays()} days after processing, {$settings->keepFailedDays()} days after it failed.");
        $this->line('Address for the webhook settings of the Meta app: '.url('/webhooks/messenger').' (made from APP_URL)');
        $this->line('The same for WhatsApp: '.url('/webhooks/whatsapp'));
        $this->line('Trusted proxies: '.((string) config('security.trusted_proxies') ?: 'none. Behind a proxy, set TRUSTED_PROXIES, or all website visitors share its limits.'));
        $silent = $this->listSignsOfLife($heartbeats);
        $this->listUnknownChannels();
        $this->listUnsentMessages();

        $problems = [...$settings->problems(), ...MetaAddress::problems(), ...GeminiAddress::problems(), ...$silent, ...$this->channelProblems()];
        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }

    private function databaseProblem(): ?string
    {
        try {
            return Schema::hasTable('server_heartbeats') ? null : 'The database has no tables yet, or old ones. Run: php artisan migrate';
        } catch (Throwable) {
            return 'The database cannot be reached. Check the DB_ settings, and whether the database server runs.';
        }
    }

    /** @return list<string> What stopped, and how to start it. */
    private function listSignsOfLife(Heartbeats $heartbeats): array
    {
        foreach ($heartbeats->minutesSilent() as $name => $minutes) {
            $this->line(ucfirst($name).': '.match ($minutes) {
                null => 'never seen.',
                0 => 'seen less than a minute ago.',
                default => "last seen {$minutes} minutes ago.",
            });
        }
        $problems = $heartbeats->problems();

        return $problems === [] ? [] : [...$problems, 'Always needed: `php artisan queue:work` as a service, and `php artisan schedule:run` every minute.'];
    }

    /** @return list<string> */
    private function channelProblems(): array
    {
        return Channel::query()->whereIn('type', ['messenger', 'whatsapp'])->orderBy('id')->get()
            ->mapWithKeys(static fn (Channel $channel): array => ["{$channel->type} {$channel->external_identifier} (shop {$channel->shop_id})" => ConnectionText::problem($channel)])
            ->filter()->map(static fn (string $problem, string $channel): string => "{$channel}: {$problem}")->values()->all();
    }

    private function listUnsentMessages(): void
    {
        $counts = MessageDelivery::query()->whereIn('state', [DeliveryState::FailedPermanent, DeliveryState::Unknown])->where('updated_at', '>=', now()->subDay())
            ->toBase()->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state');
        foreach ([DeliveryState::FailedPermanent->value => 'could not be sent', DeliveryState::Unknown->value => 'may or may not have arrived'] as $state => $what) {
            if (isset($counts[$state])) {
                $this->warn("In the last 24 hours, {$counts[$state]} messages to customers {$what}. The chats show why.");
            }
        }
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
