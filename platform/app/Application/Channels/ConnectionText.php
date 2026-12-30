<?php

declare(strict_types=1);

namespace App\Application\Channels;

use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Meta\PageCheck;
use App\Domain\Channels\Models\Channel;

/** Whether a channel works, and what is wrong with it, for the setup page and for messages:check. */
final class ConnectionText
{
    private const WHATSAPP = 'WhatsApp cannot be connected yet. Nothing is received or sent.';

    private const REASONS = [
        'no_token' => 'Enter the access token of the page to connect it.',
        PageCheck::UNREACHABLE => 'Meta could not be asked whether this page is yours, so it is switched off. Save again in a few minutes.',
        'token_invalid' => 'Meta says this access token is not valid. Create a new one.',
        'token_not_for_page' => 'This is not the access token of a page. In Meta, create the token for the page.',
        'token_of_other_app' => 'This access token was made with another Meta app. Create it with the app of this server.',
        'token_of_other_page' => 'This access token belongs to another page than this page ID.',
        'token_cannot_send' => 'This access token has no permission to send messages (pages_messaging).',
        'question_refused' => 'Meta refused to say whether this page is yours. Often META_APP_ID or META_APP_SECRET of this server is wrong.',
        'token_refused' => 'Meta does not accept the access token any more. Messages to customers wait. Enter a new one.',
    ];

    public static function state(Channel $channel): string
    {
        return match (true) {
            $channel->connection === ChannelConnection::Unconfirmed => 'Not connected',
            $channel->connection === ChannelConnection::NeedsReconnect => 'Reconnect needed',
            $channel->status !== 'active' => 'Off',
            default => 'Connected',
        };
    }

    /** @return ?string Null when it works, or is switched off on purpose. */
    public static function problem(Channel $channel): ?string
    {
        return match (true) {
            $channel->type === 'whatsapp' => self::WHATSAPP,
            $channel->connection !== ChannelConnection::Confirmed => self::reason((string) $channel->connection_reason, $channel->connection_code),
            $channel->type === 'website' && $channel->status === 'active' && ($channel->config_json['allowed_addresses'] ?? []) === [] => 'No website may open this chat yet. Enter the address of your website.',
            $channel->type === 'messenger' && $channel->status === 'active' && $channel->subscribed_at === null => 'Meta does not send the messages of this page to this server.'
                .($channel->subscription_code === null ? '' : ' '.MetaCodeText::of($channel->subscription_code))
                .' Save the channel again, or add the page under Messenger > Webhooks in your Meta app.',
            default => null,
        };
    }

    public static function reason(string $reason, ?string $code): string
    {
        return (self::REASONS[$reason] ?? self::REASONS['no_token']).($code === null ? '' : ' '.MetaCodeText::of($code));
    }
}
