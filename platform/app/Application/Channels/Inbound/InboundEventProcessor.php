<?php

declare(strict_types=1);

namespace App\Application\Channels\Inbound;

use App\Application\Conversations\Turns\TurnQueue;
use App\Application\Deliveries\ChannelEvidence;
use App\Application\Messaging\MessagingSettings;
use App\Application\Messaging\WorkFailed;
use App\Application\Tenancy\TenantLock;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Inbound\EventKind;
use App\Domain\Channels\Inbound\InboundEvent;
use App\Domain\Channels\Models\WebhookEvent;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns one saved event into a message of a chat, or into what it says about a message we sent. The message, the finished event and the wish for a reply are one
 * transaction, so a crash leaves either all of it or an event that is still to be processed.
 *
 * It never throws because of the event: the error is recorded, and the scheduler tries again until the last attempt.
 */
final class InboundEventProcessor
{
    private const TOO_EARLY_SECONDS = 15;

    public function __construct(
        private readonly MessagingSettings $settings,
        private readonly TenantLock $tenantLock,
        private readonly CustomerConversations $conversations,
        private readonly ChannelEvidence $evidence,
        private readonly TurnQueue $turns,
    ) {}

    public function process(int $eventId): void
    {
        $event = $this->startAttempt($eventId);
        if ($event === null) {
            return;
        }

        try {
            $content = InboundEvent::fromJson((string) $event->encrypted_content);
            // A report about a customer we have never written to creates none.
            if ($content->kind === EventKind::Echo || ! $content->kind->isAboutOurMessages()) {
                $this->conversations->ensureIdentity($event, $content->customerId);
            }
            $waiting = DB::transaction(fn (): ?Conversation => $this->store($event, $content), 3);
        } catch (Throwable $e) {
            $this->attemptFailed($event, $e);

            return;
        }

        if ($waiting !== null) {
            $this->turns->push($waiting);
        }
    }

    /** After the last attempt. Null-safe against a second sweeper: only one of them changes the row. */
    public function giveUp(WebhookEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $changed = WebhookEvent::query()->whereKey($event->id)->where('status', WebhookEvent::RECEIVED)
                ->update(['status' => WebhookEvent::FAILED_PERMANENT, 'processed_at' => now(), 'next_attempt_at' => null]);
            if ($changed === 1) {
                AuditLog::record(new AuditEntry(
                    tenantId: (int) $event->tenant_id,
                    event: 'webhook.event_failed',
                    subjectType: 'webhook_event',
                    subjectId: (int) $event->id,
                    actorUserId: null,
                    shopId: (int) $event->shop_id,
                    metadata: ['attempts' => (int) $event->attempts, 'error_code' => $event->error_code],
                ));
            }
        });
    }

    /** Counted before the work starts, so an event that kills the process every time also ends. */
    private function startAttempt(int $eventId): ?WebhookEvent
    {
        return DB::transaction(function () use ($eventId): ?WebhookEvent {
            $event = WebhookEvent::query()->whereKey($eventId)->lockForUpdate()->first();
            if ($event === null || $event->status !== WebhookEvent::RECEIVED || $event->kind === null || $event->attempts >= $this->settings->maxAttempts()) {
                return null;
            }

            $attempt = $event->attempts + 1;
            $event->update(['attempts' => $attempt, 'next_attempt_at' => now()->addSeconds($this->settings->retryDelaySeconds($attempt))]);

            return $event;
        }, 3);
    }

    /** @return ?Conversation The chat that now waits for a reply. */
    private function store(WebhookEvent $event, InboundEvent $content): ?Conversation
    {
        $this->tenantLock->shared((int) $event->tenant_id);
        $row = WebhookEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
        if ($row->status !== WebhookEvent::RECEIVED) {
            return null;
        }

        if ($content->kind->isAboutOurMessages()) {
            return $this->storeEvidence($row, $content);
        }

        $conversation = $this->conversations->lockOpenOne($row, $content->customerId);
        $this->conversations->keepAdReference($row, $conversation, $content->referral);
        $needsReply = $content->kind->isCustomerMessage() && $this->conversations->addMessage($row, $conversation, $content);
        $this->finish($row);

        return $needsReply ? $conversation : null;
    }

    private function storeEvidence(WebhookEvent $row, InboundEvent $content): null
    {
        if ($this->evidence->record($row, $content)) {
            $this->finish($row);
        } else {
            // Not a failed attempt: it waits until the message that is on its way now has its answer.
            $row->update(['attempts' => $row->attempts - 1, 'next_attempt_at' => now()->addSeconds(self::TOO_EARLY_SECONDS)]);
        }

        return null;
    }

    private function finish(WebhookEvent $row): void
    {
        $row->update(['status' => WebhookEvent::PROCESSED, 'processed_at' => now(), 'next_attempt_at' => null, 'error_code' => null]);
    }

    private function attemptFailed(WebhookEvent $event, Throwable $error): void
    {
        report(WorkFailed::during("Processing webhook event {$event->id}", $error));
        $event->error_code = mb_substr(class_basename($error), 0, 64);
        WebhookEvent::query()->whereKey($event->id)->where('status', WebhookEvent::RECEIVED)->update(['error_code' => $event->error_code]);

        if ($event->attempts >= $this->settings->maxAttempts()) {
            $this->giveUp($event);
        }
    }
}
