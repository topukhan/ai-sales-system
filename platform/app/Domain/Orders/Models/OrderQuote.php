<?php

declare(strict_types=1);

namespace App\Domain\Orders\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A fixed copy of what was offered for one version of a draft. Only its result is written later.
 *
 * @property array<string, mixed> $facts
 */
class OrderQuote extends Model
{
    public const OPEN = 'open';

    public const ACCEPTED = 'accepted';

    /** The draft changed. */
    public const REPLACED = 'replaced';

    /** Prices, charges, advance or availability changed. */
    public const OUTDATED = 'outdated';

    protected $table = 'order_quotes';

    protected $fillable = [
        'tenant_id', 'shop_id', 'conversation_id', 'draft_version', 'turn_message_id', 'member_user_id', 'message_id',
        'facts', 'result', 'reason', 'result_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['facts' => 'array', 'draft_version' => 'integer', 'result_at' => 'datetime'];
    }

    public function close(string $result, ?string $reason = null): void
    {
        $this->update(['result' => $result, 'reason' => $reason, 'result_at' => now()]);
    }
}
