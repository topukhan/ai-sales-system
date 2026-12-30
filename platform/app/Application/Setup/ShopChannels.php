<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Application\Channels\ConnectionText;
use App\Domain\Channels\Contracts\NumberAccess;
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
 * Channels and their access tokens. A page or number is only used after Meta said that the token controls it. Meta is
 * asked before the transaction, and the answer counts only for exactly what it was asked about.
 */
final class ShopChannels
{
    private const FIELDS = [
        'type' => 'type', 'name' => 'name', 'external_identifier' => 'external_identifier', 'status' => 'status',
        'encrypted_credentials' => 'access_token', 'connection' => 'connection', 'connection_reason' => 'connection_reason', 'config_json' => 'allowed_addresses',
    ];

    private const MAX_ADDRESSES = 10;

    /** Refusals that are about one of the IDs. All others are about the token. */
    private const REFUSED_FIELDS = ['number_of_other_account' => 'external_identifier', 'account_not_reachable' => 'account_id'];

    public function __construct(
        private readonly SetupChange $change,
        private readonly PageAccess $pages,
        private readonly NumberAccess $numbers,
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
        $account = ($data['type'] ?? $stored->type) === 'whatsapp' && isset($data['account_id']) ? (string) $data['account_id'] : null;
        $this->keepIdentityOfUsedChannel($stored, $attributes['external_identifier'] ?? $stored->external_identifier);
        $asked = $this->withAccount($stored->fill($attributes), $account);
        $check = $this->needsCheck($asked) ? $this->ask($asked) : null;
        if ($check?->isRefused() && $this->isOtherConnection($asked)) {
            throw ValidationException::withMessages([self::REFUSED_FIELDS[$check->reason] ?? 'access_token' => ConnectionText::reason((string) $check->reason, $check->code, $asked->type)]);
        }

        try {
            $channel = $this->change->run($actor, Permission::ManageSecretsAndChannels, function () use ($actor, $event, $attributes, $allowed, $account, $data, $load, $asked, $check): Channel {
                $channel = $load();
                // Again: the first customer may have written while Meta was asked.
                $this->keepIdentityOfUsedChannel($channel, $attributes['external_identifier'] ?? $channel->external_identifier);
                $this->withAccount($channel->fill($attributes), $account);
                if ($allowed !== null) {
                    $channel->config_json = ['allowed_addresses' => $allowed] + ($channel->config_json ?? []);
                }
                $this->ensureSameQuestion($asked, $channel);
                $this->applyConnection($channel, $check, $data['status'] ?? null);
                // The same column holds the addresses of a website and the account of a number.
                $fields = $channel->type === 'whatsapp' ? ['config_json' => 'account_id'] + self::FIELDS : self::FIELDS;
                $this->change->save($actor, $event, 'channel', $channel, $fields);

                return $channel->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            // Only somebody with a valid token of the page or number can read this.
            $what = $asked->type === 'whatsapp' ? 'number' : 'page';
            throw ValidationException::withMessages(['external_identifier' => "This {$what} is already connected to another shop. Switch it off there first."]);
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

    private function withAccount(Channel $channel, ?string $account): Channel
    {
        if ($account !== null) {
            $channel->config_json = ['account_id' => $account] + ($channel->config_json ?? []);
        }

        return $channel;
    }

    private function account(Channel $channel): string
    {
        return (string) ($channel->config_json['account_id'] ?? '');
    }

    private function needsCheck(Channel $channel): bool
    {
        return $channel->belongsToMeta() && (string) $channel->encrypted_credentials !== ''
            && ($channel->type !== 'whatsapp' || $this->account($channel) !== '')
            && ($this->isOtherConnection($channel) || $channel->connection !== ChannelConnection::Confirmed);
    }

    private function isOtherConnection(Channel $channel): bool
    {
        return ! $channel->exists || $channel->isDirty(['external_identifier', 'encrypted_credentials'])
            || $channel->type === 'whatsapp' && $channel->isDirty('config_json');
    }

    private function ask(Channel $channel): PageCheck
    {
        $token = (string) $channel->encrypted_credentials;

        return $channel->type === 'whatsapp'
            ? $this->numbers->check($channel->external_identifier, $this->account($channel), $token)
            : $this->pages->check($channel->external_identifier, $token);
    }

    /** Somebody else may have changed the channel while Meta was asked. */
    private function ensureSameQuestion(Channel $asked, Channel $now): void
    {
        if ($asked->external_identifier !== $now->external_identifier || $this->account($asked) !== $this->account($now) || ! hash_equals((string) $asked->encrypted_credentials, (string) $now->encrypted_credentials)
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
                'connection_reason' => $check->reason ?? $this->missingPart($channel), 'connection_code' => $check?->code,
            ]);
        }
    }

    /** Why nothing could be asked. */
    private function missingPart(Channel $channel): string
    {
        return $channel->type === 'whatsapp' && $this->account($channel) === '' ? 'no_account' : 'no_token';
    }

    /** Without this Meta tells us nothing about the page or number. When it fails, the setup page says so and saving again tries again. */
    private function subscribe(Channel $channel, bool $isAsked): Channel
    {
        if (! $channel->belongsToMeta() || $channel->status !== 'active' || $channel->connection !== ChannelConnection::Confirmed
            || ! $isAsked && $channel->subscribed_at !== null) {
            return $channel;
        }

        $token = (string) $channel->encrypted_credentials;
        $code = $channel->type === 'whatsapp'
            ? $this->numbers->subscribe($this->account($channel), $token)
            : $this->pages->subscribe($channel->external_identifier, $token);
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
