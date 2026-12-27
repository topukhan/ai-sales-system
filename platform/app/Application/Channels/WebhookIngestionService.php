<?php

declare(strict_types=1);

namespace App\Application\Channels;

use App\Application\Channels\Jobs\ProcessChannelWebhookJob;
use App\Application\Channels\Jobs\ProcessMerchantSyncWebhookJob;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Enums\AuthorityMode;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

final class WebhookIngestionService
{
    /** @param array<string, mixed> $payload @return array<string, int> */
    public function ingestMessenger(string $rawBody, array $payload): array
    {
        $stats = ['queued' => 0, 'duplicates' => 0, 'ignored' => 0, 'dropped_unknown' => 0];
        $payloadHash = hash('sha256', $rawBody);

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $pageId = trim((string) ($entry['id'] ?? ''));
            $channel = $this->resolveActiveChannel('messenger', $pageId);
            if ($channel === null) {
                $stats['dropped_unknown']++;

                continue;
            }

            foreach ((array) ($entry['messaging'] ?? []) as $event) {
                if (! is_array($event) || ! empty($event['message']['is_echo']) || isset($event['delivery']) || isset($event['read'])) {
                    $stats['ignored']++;

                    continue;
                }
                $mid = trim((string) ($event['message']['mid'] ?? ''));
                $senderId = trim((string) ($event['sender']['id'] ?? ''));
                $text = trim((string) ($event['message']['text'] ?? ''));
                if ($mid === '' || $senderId === '' || $text === '') {
                    $stats['ignored']++;

                    continue;
                }

                $occurredAt = isset($event['timestamp']) && is_numeric($event['timestamp'])
                    ? CarbonImmutable::createFromTimestampMsUTC((int) $event['timestamp'])
                    : null;

                $result = $this->recordAndDispatchChannelEvent($channel, 'messenger', $mid, $senderId, $text, $occurredAt, $payloadHash);
                $stats[$result === 'queued' ? 'queued' : 'duplicates']++;
            }
        }

        return $stats;
    }

    /** @param array<string, mixed> $payload @return array<string, int> */
    public function ingestWhatsApp(string $rawBody, array $payload): array
    {
        $stats = ['queued' => 0, 'duplicates' => 0, 'status_updates' => 0, 'ignored' => 0, 'dropped_unknown' => 0];
        $payloadHash = hash('sha256', $rawBody);

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = is_array($change) ? ($change['value'] ?? null) : null;
                if (! is_array($value)) {
                    continue;
                }
                $phoneNumberId = trim((string) ($value['metadata']['phone_number_id'] ?? ''));
                $channel = $this->resolveActiveChannel('whatsapp', $phoneNumberId);
                if ($channel === null) {
                    $stats['dropped_unknown']++;

                    continue;
                }

                foreach ((array) ($value['statuses'] ?? []) as $statusRow) {
                    $wamid = is_array($statusRow) ? trim((string) ($statusRow['id'] ?? '')) : '';
                    $delivery = is_array($statusRow) ? trim((string) ($statusRow['status'] ?? '')) : '';
                    if ($wamid !== '' && in_array($delivery, ['sent', 'delivered', 'read', 'failed'], true)) {
                        Message::query()
                            ->where('tenant_id', $channel->tenant_id)
                            ->where('shop_id', $channel->shop_id)
                            ->where('channel_id', $channel->id)
                            ->where('channel_message_id', $wamid)
                            ->update(['delivery_status' => $delivery]);
                        $stats['status_updates']++;
                    }
                }

                foreach ((array) ($value['messages'] ?? []) as $msg) {
                    if (! is_array($msg)) {
                        $stats['ignored']++;

                        continue;
                    }
                    $wamid = trim((string) ($msg['id'] ?? ''));
                    $from = trim((string) ($msg['from'] ?? ''));
                    $text = trim((string) ($msg['text']['body'] ?? ''));
                    if ($wamid === '' || $from === '' || $text === '') {
                        $stats['ignored']++;

                        continue;
                    }

                    $occurredAt = isset($msg['timestamp']) && is_numeric($msg['timestamp'])
                        ? CarbonImmutable::createFromTimestampUTC((int) $msg['timestamp'])
                        : null;

                    $result = $this->recordAndDispatchChannelEvent($channel, 'whatsapp', $wamid, $from, $text, $occurredAt, $payloadHash);
                    $stats[$result === 'queued' ? 'queued' : 'duplicates']++;
                }
            }
        }

        return $stats;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function ingestMerchantSync(ProductSource $source, string $rawBody, array $payload): array
    {
        if ($source->status !== 'active') {
            return ['http_status' => 409, 'status' => 'rejected_inactive_source'];
        }

        if ($source->authority_mode !== AuthorityMode::ExternalApi->value) {
            AuditLog::query()->create([
                'tenant_id' => $source->tenant_id,
                'shop_id' => $source->shop_id,
                'actor_type' => 'system',
                'event' => 'sync.rejected_internal_mode',
                'subject_type' => 'product_source',
                'subject_id' => $source->id,
                'metadata' => ['source' => 'merchant_webhook'],
            ]);

            return ['http_status' => 409, 'status' => 'rejected_internal_mode'];
        }

        $eventId = trim((string) ($payload['external_event_id'] ?? ''));
        if ($eventId === '' || strlen($eventId) > 191) {
            return ['http_status' => 422, 'status' => 'missing_external_event_id'];
        }

        try {
            $event = WebhookEvent::query()->create([
                'tenant_id' => $source->tenant_id,
                'shop_id' => $source->shop_id,
                'product_source_id' => $source->id,
                'event_source' => 'merchant_sync',
                'external_event_id' => $eventId,
                'verification_status' => 'verified',
                'status' => 'received',
                'payload_hash' => hash('sha256', $rawBody),
                'received_at' => now(),
            ]);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ['http_status' => 200, 'status' => 'ignored_duplicate'];
            }
            throw $e;
        }

        // Strip any untrusted tenant/shop keys before passing item payload to worker.
        unset($payload['tenant_id'], $payload['shop_id']);

        ProcessMerchantSyncWebhookJob::dispatch(
            tenantId: (int) $source->tenant_id,
            shopId: (int) $source->shop_id,
            productSourceId: (int) $source->id,
            webhookEventId: (int) $event->id,
            payload: $payload,
            correlationId: (string) Str::uuid(),
        )->onQueue((string) config('webhooks.queue', 'default'));

        return ['http_status' => 202, 'status' => 'queued', 'webhook_event_id' => (int) $event->id];
    }

    private function resolveActiveChannel(string $type, string $externalIdentifier): ?Channel
    {
        if ($externalIdentifier === '') {
            return null;
        }

        return Channel::query()
            ->where('type', $type)
            ->where('external_identifier', $externalIdentifier)
            ->where('status', 'active')
            ->first();
    }

    private function recordAndDispatchChannelEvent(
        Channel $channel,
        string $eventSource,
        string $externalEventId,
        string $externalUserId,
        string $body,
        ?CarbonImmutable $occurredAt,
        string $payloadHash,
    ): string {
        try {
            $event = WebhookEvent::query()->create([
                'tenant_id' => $channel->tenant_id,
                'shop_id' => $channel->shop_id,
                'channel_id' => $channel->id,
                'event_source' => $eventSource,
                'external_event_id' => $externalEventId,
                'verification_status' => 'verified',
                'status' => 'received',
                'payload_hash' => $payloadHash,
                'received_at' => now(),
            ]);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return 'ignored_duplicate';
            }
            throw $e;
        }

        ProcessChannelWebhookJob::dispatch(
            tenantId: (int) $channel->tenant_id,
            shopId: (int) $channel->shop_id,
            channelId: (int) $channel->id,
            webhookEventId: (int) $event->id,
            externalEventId: $externalEventId,
            externalUserId: $externalUserId,
            body: $body,
            occurredAtIso: $occurredAt?->toIso8601String(),
            correlationId: (string) Str::uuid(),
        )->onQueue((string) config('webhooks.queue', 'default'));

        return 'queued';
    }
}
