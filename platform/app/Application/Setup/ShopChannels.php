<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Channels\Models\Channel;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Tenancy\Enums\Permission;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/** Channels and their access tokens. A token is only stored here, never tried out. */
final class ShopChannels
{
    private const FIELDS = [
        'type' => 'type', 'name' => 'name', 'external_identifier' => 'external_identifier', 'status' => 'status',
        'encrypted_credentials' => 'access_token',
    ];

    public function __construct(private readonly SetupChange $change) {}

    /** @param  array<string, mixed>  $data */
    public function create(ShopActor $actor, array $data): Channel
    {
        return $this->write($actor, 'channel.created', $data, fn (): Channel => new Channel([
            'tenant_id' => $actor->tenantId, 'shop_id' => $actor->shopId,
        ]));
    }

    /** @param  array<string, mixed>  $data */
    public function update(ShopActor $actor, int $channelId, array $data): Channel
    {
        return $this->write($actor, 'channel.updated', $data, function () use ($actor, $channelId, $data): Channel {
            $channel = Channel::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)->where('id', $channelId)->firstOrFail();
            $this->keepIdentityOfUsedChannel($channel, $data['external_identifier'] ?? $channel->external_identifier);

            return $channel;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(): Channel  $load
     */
    private function write(ShopActor $actor, string $event, array $data, Closure $load): Channel
    {
        $attributes = array_intersect_key($data, self::FIELDS) + SecretInput::change($data, 'access_token', 'encrypted_credentials');

        try {
            return $this->change->run($actor, Permission::ManageSecretsAndChannels, function () use ($actor, $event, $attributes, $load): Channel {
                $channel = $load()->fill($attributes);
                $this->change->save($actor, $event, 'channel', $channel, self::FIELDS);

                return $channel->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            // The same words whoever has it, because it may be another business.
            throw ValidationException::withMessages(['external_identifier' => 'This ID cannot be used. Check that you copied the right one.']);
        }
    }

    /** Customers are known by an ID that only counts for this page or number, so their chats cannot move to another one. */
    private function keepIdentityOfUsedChannel(Channel $channel, string $identifier): void
    {
        if ($identifier !== $channel->external_identifier && ChannelIdentity::query()->where('channel_id', $channel->id)->exists()) {
            throw ValidationException::withMessages(['external_identifier' => 'This channel already has chats. Switch it off and add a new channel instead.']);
        }
    }
}
