<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Channels\Enums\ChannelConnection;
use App\Domain\Channels\Models\Channel;
use Illuminate\Support\Facades\DB;

/** The channel refused our token, so everything to be sent waits until the merchant enters a new one. */
final class ChannelHealth
{
    /** @param  Channel  $used  As it was read for the request. A token that was replaced meanwhile is not blamed. */
    public function tokenRefused(Channel $used, ?string $code): void
    {
        DB::transaction(static function () use ($used, $code): void {
            $changed = Channel::query()->whereKey($used->id)->where('connection', ChannelConnection::Confirmed)
                ->where('encrypted_credentials', $used->getRawOriginal('encrypted_credentials'))
                ->update(['connection' => ChannelConnection::NeedsReconnect, 'connection_reason' => 'token_refused', 'connection_code' => $code]);
            if ($changed === 1) {
                AuditLog::record(new AuditEntry(
                    tenantId: (int) $used->tenant_id,
                    event: 'channel.needs_reconnect',
                    subjectType: 'channel',
                    subjectId: (int) $used->id,
                    actorUserId: null,
                    shopId: (int) $used->shop_id,
                    metadata: ['code' => $code],
                ));
            }
        }, 3);
    }
}
