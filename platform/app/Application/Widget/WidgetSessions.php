<?php

declare(strict_types=1);

namespace App\Application\Widget;

use App\Domain\Channels\Models\Channel;
use App\Domain\Customers\Models\ChannelIdentity;
use Carbon\CarbonInterface;

/**
 * A visitor of a shop's website is known by a random token that only their browser keeps. The server keeps its hash,
 * as the customer's ID at this one channel.
 */
final class WidgetSessions
{
    /** @return array{token: string, expires_at: CarbonInterface} */
    public function start(Channel $channel): array
    {
        $token = bin2hex(random_bytes(32));
        $expiresAt = now()->addDays(max(1, (int) config('security.visitor_token_ttl_days')));

        ChannelIdentity::query()->create([
            'tenant_id' => $channel->tenant_id,
            'shop_id' => $channel->shop_id,
            'channel_id' => $channel->id,
            'external_user_id' => $this->hash($token),
            'link_status' => 'unlinked',
            'expires_at' => $expiresAt,
        ]);

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /** Null when the token is missing, belongs to another channel or has ended. */
    public function visitor(Channel $channel, ?string $token): ?ChannelIdentity
    {
        if ($token === null || $token === '') {
            return null;
        }

        return ChannelIdentity::query()->where('tenant_id', $channel->tenant_id)->where('channel_id', $channel->id)
            ->where('external_user_id', $this->hash($token))->where('expires_at', '>', now())->first();
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
