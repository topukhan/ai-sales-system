<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Messaging\MessagingSettings;
use App\Domain\Channels\Meta\FetchedPicture;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Infrastructure\Meta\MetaAttachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Fetches the picture of a claim and keeps it privately, as long as the order. The request runs outside locks. */
final class ClaimImages
{
    public function __construct(private readonly MetaAttachment $attachments, private readonly MessagingSettings $settings) {}

    public function fetch(int $claimId): void
    {
        $claim = $this->startAttempt($claimId);
        if ($claim === null) {
            return;
        }
        $message = Message::query()->where('tenant_id', $claim->tenant_id)->findOrFail($claim->message_id);
        $picture = $this->ask($message);

        if ($picture->bytes !== null) {
            $path = "claims/{$claim->tenant_id}/{$claim->shop_id}/{$claim->id}.{$picture->extension}";
            Storage::disk('local')->put($path, $picture->bytes);
            $this->settle($claimId, ['image_state' => OrderPaymentSubmission::PICTURE_STORED, 'image_path' => $path]);
        } elseif (! $picture->mayWorkLater || $claim->image_attempts >= $this->settings->maxAttempts()) {
            $this->giveUp($claimId);
        }
    }

    private function ask(Message $message): FetchedPicture
    {
        $image = collect($message->attachments ?? [])->firstWhere('type', 'image');
        if (! isset($image['media_id'])) {
            return $this->attachments->picture((string) ($image['url'] ?? ''));
        }
        // Only the token of the number that received it, and of this tenant and shop.
        $number = Channel::query()->where('tenant_id', $message->tenant_id)->where('shop_id', $message->shop_id)
            ->where('type', 'whatsapp')->find($message->channel_id);
        $token = (string) $number?->encrypted_credentials;

        return $token === '' ? FetchedPicture::refused()
            : $this->attachments->whatsAppPicture((string) $image['media_id'], (string) $number->external_identifier, $token);
    }

    public function giveUp(int $claimId): void
    {
        $this->settle($claimId, ['image_state' => OrderPaymentSubmission::PICTURE_UNAVAILABLE]);
    }

    /** Counted before the work starts, so a picture that kills the process every time also ends. */
    private function startAttempt(int $claimId): ?OrderPaymentSubmission
    {
        return DB::transaction(function () use ($claimId): ?OrderPaymentSubmission {
            $claim = OrderPaymentSubmission::query()->whereKey($claimId)->lockForUpdate()->first();
            if ($claim?->image_state !== OrderPaymentSubmission::PICTURE_PENDING || $claim->image_attempts >= $this->settings->maxAttempts()) {
                return null;
            }
            $attempt = $claim->image_attempts + 1;
            $claim->update(['image_attempts' => $attempt, 'image_check_at' => now()->addSeconds($this->settings->retryDelaySeconds($attempt))]);

            return $claim;
        }, 3);
    }

    /** @param  array<string, string>  $values */
    private function settle(int $claimId, array $values): void
    {
        OrderPaymentSubmission::query()->whereKey($claimId)->where('image_state', OrderPaymentSubmission::PICTURE_PENDING)
            ->update($values + ['image_check_at' => null]);
    }
}
