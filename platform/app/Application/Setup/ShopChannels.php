<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Channels\ConnectionText;
use App\Domain\Channels\Contracts\PageAccess;
use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Meta\PageCheck;
use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Web\WebsiteAddress;
use App\Domain\Customers\Models\ChannelIdentity;
use App\Domain\Tenancy\Enums\Permission;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Channels and their access tokens. A page is only used after Meta said that the token belongs to it. Meta is asked
 * before the transaction, and the answer counts only for exactly the page and the token it was asked about.
 */
final class ShopChannels
{
    private const FIELDS = [
        'type' => 'type', 'name' => 'name', 'external_identifier' => 'external_identifier', 'status' => 'status',
        'encrypted_credentials' => 'access_token', 'connection' => 'connection', 'connection_reason' => 'connection_reason', 'config_json' => 'allowed_addresses',
    ];

    private const MAX_ADDRESSES = 10;

    public function __construct(
        private readonly SetupChange $change,
        private readonly PageAccess $pages,
        private readonly WebsiteAddress $addresses,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(ShopActor $actor, #[SensitiveParameter] array $data): Channel
    {
        if ($data['type'] === 'website') {
            // The public ID of a website chat is ours to choose, whatever the request says.
            $data['external_identifier'] = bin2hex(random_bytes(16));
        }

        return $this->write($actor, 'channel.created', $data, static fn (): Channel => new Channel([
            'tenant_id' => $actor->tenantId,
            'shop_id' => $actor->shopId,
            'status' => 'inactive',
            'connection' => ChannelConnection::Unconfirmed,
        ]));
    }

    /** @param  array<string, mixed>  $data */
    public function update(ShopActor $actor, int $channelId, #[SensitiveParameter] array $data): Channel
    {
        return $this->write($actor, 'channel.updated', $data, static fn (): Channel => Channel::query()
            ->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)->where('id', $channelId)->firstOrFail());
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(): Channel  $load
     */
    private function write(ShopActor $actor, string $event, #[SensitiveParameter] array $data, Closure $load): Channel
    {
        $attributes = array_intersect_key($data, array_flip(['type', 'name', 'external_identifier', 'status']))
            + SecretInput::change($data, 'access_token', 'encrypted_credentials');

        $stored = $load();
        if ($stored->exists && $stored->type === 'website') {
            unset($attributes['external_identifier']);
        }
        $allowed = ($data['type'] ?? $stored->type) === 'website' && isset($data['allowed_addresses'])
            ? $this->addressList($data['allowed_addresses']) : null;
        $this->keepIdentityOfUsedChannel($stored, $attributes['external_identifier'] ?? $stored->external_identifier);
        $asked = $stored->fill($attributes);
        $check = $this->needsCheck($asked) ? $this->pages->check($asked->external_identifier, (string) $asked->encrypted_credentials) : null;
        if ($check?->isRefused() && $this->isOtherConnection($asked)) {
            throw ValidationException::withMessages(['access_token' => ConnectionText::reason((string) $check->reason, $check->code)]);
        }

        try {
            $channel = $this->change->run($actor, Permission::ManageSecretsAndChannels, function () use ($actor, $event, $attributes, $allowed, $data, $load, $asked, $check): Channel {
                $channel = $load();
                // Again: the first customer may have written while Meta was asked.
                $this->keepIdentityOfUsedChannel($channel, $attributes['external_identifier'] ?? $channel->external_identifier);
                $channel->fill($attributes);
                if ($allowed !== null) {
                    $channel->config_json = ['allowed_addresses' => $allowed] + ($channel->config_json ?? []);
                }
                $this->ensureSameQuestion($asked, $channel);
                $this->applyConnection($channel, $check, $data['status'] ?? null);
                $this->change->save($actor, $event, 'channel', $channel, self::FIELDS);

                return $channel->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            // Only somebody with a valid token of the page can read this.
            throw ValidationException::withMessages(['external_identifier' => 'This page is already connected to another shop. Switch it off there first.']);
        }

        return $this->subscribe($channel, isAsked: $check !== null);
    }

    /**
     * @param  list<string>  $entered
     * @return list<string> Each in the one spelling a browser uses.
     */
    private function addressList(array $entered): array
    {
        if (count($entered) > self::MAX_ADDRESSES) {
            throw ValidationException::withMessages(['allowed_addresses' => 'Enter at most '.self::MAX_ADDRESSES.' addresses.']);
        }

        return array_values(array_unique(array_map(fn (string $address): string => $this->addresses->normalize($address)
            ?? throw ValidationException::withMessages(['allowed_addresses' => "\"{$address}\" is not a website address. Enter it like https://example.com, without a page after it."]), $entered)));
    }

    private function needsCheck(Channel $channel): bool
    {
        return $channel->type === 'messenger' && (string) $channel->encrypted_credentials !== ''
            && ($this->isOtherConnection($channel) || $channel->connection !== ChannelConnection::Confirmed);
    }

    private function isOtherConnection(Channel $channel): bool
    {
        return ! $channel->exists || $channel->isDirty(['external_identifier', 'encrypted_credentials']);
    }

    /** Somebody else may have changed the channel while Meta was asked. */
    private function ensureSameQuestion(Channel $asked, Channel $now): void
    {
        if ($asked->external_identifier !== $now->external_identifier || ! hash_equals((string) $asked->encrypted_credentials, (string) $now->encrypted_credentials)
            || $this->needsCheck($asked) !== $this->needsCheck($now)) {
            throw ValidationException::withMessages(['access_token' => 'Somebody changed this channel at the same moment. Load the page again.']);
        }
    }

    private function applyConnection(Channel $channel, ?PageCheck $check, ?string $wantedStatus): void
    {
        if ($channel->type === 'website') {
            $channel->fill(['connection' => ChannelConnection::Confirmed, 'status' => $wantedStatus ?? ($channel->exists ? $channel->status : 'active')]);

            return;
        }

        if ($check?->isConfirmed()) {
            // Connecting is the wish to use it, unless the merchant says otherwise.
            $isNew = $channel->connection === ChannelConnection::Unconfirmed;
            $channel->fill([
                'connection' => ChannelConnection::Confirmed, 'connection_reason' => null, 'connection_code' => null,
                'status' => $wantedStatus ?? ($isNew ? 'active' : $channel->status),
            ]);
        } elseif ($this->isOtherConnection($channel) || $channel->connection === ChannelConnection::Unconfirmed) {
            $channel->fill([
                'connection' => ChannelConnection::Unconfirmed, 'status' => 'inactive',
                'connection_reason' => $check->reason ?? 'no_token', 'connection_code' => $check?->code,
            ]);
        }
    }

    /** Without this Meta tells us nothing about the page. When it fails, the setup page says so and saving again tries again. */
    private function subscribe(Channel $channel, bool $isAsked): Channel
    {
        if ($channel->type !== 'messenger' || $channel->status !== 'active' || $channel->connection !== ChannelConnection::Confirmed
            || ! $isAsked && $channel->subscribed_at !== null) {
            return $channel;
        }

        $code = $this->pages->subscribe($channel->external_identifier, (string) $channel->encrypted_credentials);
        $channel->update(['subscribed_at' => $code === null ? now() : null, 'subscription_code' => $code]);

        return $channel;
    }

    /** Customers are known by an ID that only counts for this page or number, so their chats cannot move to another one. */
    private function keepIdentityOfUsedChannel(Channel $channel, string $identifier): void
    {
        if ($channel->exists && $identifier !== $channel->external_identifier && ChannelIdentity::query()->where('channel_id', $channel->id)->exists()) {
            throw ValidationException::withMessages(['external_identifier' => 'This channel already has chats. Switch it off and add a new channel instead.']);
        }
    }
}
