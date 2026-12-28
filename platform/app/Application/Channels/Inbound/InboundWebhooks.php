<?php

declare(strict_types=1);

namespace App\Application\Channels\Inbound;

use App\Application\Channels\Jobs\ProcessInboundEventJob;
use App\Application\Messaging\MessagingSettings;
use App\Application\Messaging\WorkFailed;
use App\Domain\Audit\Models\SystemAuditLog;
use App\Domain\Channels\Inbound\ChannelEvents;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Message;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Saves the events of one webhook, then asks the queue to process them. Saved is safe: when the queue is down, the
 * scheduler hands the events out later. When saving fails, nothing is kept and the channel has to send again.
 */
final class InboundWebhooks
{
    public function __construct(private readonly MessagingSettings $settings) {}

    /**
     * @param  list<ChannelEvents>  $received
     * @return array<string, int> How many events of each kind, for the answer to the channel.
     */
    public function receive(string $channelType, string $rawBody, array $received): array
    {
        $hash = hash('sha256', $rawBody);

        [$counts, $unfinished] = DB::transaction(function () use ($channelType, $hash, $received): array {
            $counts = ['saved' => 0, 'duplicates' => 0, 'ignored' => 0, 'broken' => 0, 'status_updates' => 0, 'dropped_unknown' => 0];
            $unfinished = [];
            foreach ($received as $channelEvents) {
                $channel = $this->activeChannel($channelType, $channelEvents->externalIdentifier);
                if ($channel === null) {
                    $this->auditUnknownChannel($channelType, $channelEvents);
                    $counts['dropped_unknown']++;

                    continue;
                }
                $this->saveAll($channel, $channelEvents, $hash, $counts, $unfinished);
            }

            return [$counts, $unfinished];
        }, 3);

        $this->dispatch(array_values(array_unique($unfinished)));

        return $counts;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<int>  $unfinished
     */
    private function saveAll(Channel $channel, ChannelEvents $channelEvents, string $hash, array &$counts, array &$unfinished): void
    {
        $counts['broken'] += $channelEvents->broken;
        foreach ($channelEvents->events as $event) {
            if (! $event->kind->isHandled()) {
                $counts['ignored']++;

                continue;
            }

            $row = $this->save($channel, $event, $hash);
            $counts[$row->wasRecentlyCreated ? 'saved' : 'duplicates']++;
            if ($row->status === WebhookEvent::RECEIVED) {
                $unfinished[] = (int) $row->id;
            }
        }

        foreach ($channelEvents->deliveryStatuses as $messageId => $status) {
            Message::query()->where('tenant_id', $channel->tenant_id)->where('channel_id', $channel->id)
                ->where('channel_message_id', (string) $messageId)->update(['delivery_status' => $status]);
            $counts['status_updates']++;
        }
    }

    private function save(Channel $channel, InboundEvent $event, string $hash): WebhookEvent
    {
        $identity = ['tenant_id' => $channel->tenant_id, 'channel_id' => $channel->id, 'external_event_id' => $event->key];

        try {
            return WebhookEvent::query()->create($identity + [
                'shop_id' => $channel->shop_id,
                'event_source' => $channel->type,
                'kind' => $event->kind->value,
                'verification_status' => 'verified',
                'status' => WebhookEvent::RECEIVED,
                'payload_hash' => $hash,
                'received_at' => now(),
                'encrypted_content' => $event->receivedAt(now()->getTimestampMs())->toJson(),
                'content_stored_at' => now(),
                'next_attempt_at' => now()->addSeconds($this->settings->retryDelaySeconds(1)),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A locking read, because the row may have been committed after this transaction took its snapshot.
            return WebhookEvent::query()->where($identity)->sharedLock()->firstOrFail();
        }
    }

    private function activeChannel(string $type, string $externalIdentifier): ?Channel
    {
        return Channel::query()->where('type', $type)->where('external_identifier', $externalIdentifier)->where('status', 'active')->first();
    }

    private function auditUnknownChannel(string $type, ChannelEvents $channelEvents): void
    {
        SystemAuditLog::query()->create(['event' => SystemAuditLog::CHANNEL_NOT_ACTIVE, 'metadata' => [
            'channel_type' => $type,
            'external_identifier' => $channelEvents->externalIdentifier,
            'events' => count($channelEvents->events) + $channelEvents->broken,
        ]]);
    }

    /** @param  list<int>  $eventIds */
    private function dispatch(array $eventIds): void
    {
        try {
            foreach ($eventIds as $id) {
                ProcessInboundEventJob::dispatch($id);
            }
        } catch (Throwable $e) {
            // The queue is down. Trying it again for each event would only delay the answer to the channel.
            report(WorkFailed::during('Queueing a saved webhook event (the scheduler will do it)', $e));
        }
    }
}
