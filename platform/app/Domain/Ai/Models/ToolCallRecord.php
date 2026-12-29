<?php

declare(strict_types=1);

namespace App\Domain\Ai\Models;

use Illuminate\Database\Eloquent\Model;

/** That a tool ran and how it ended. No text of anybody: no message, phone number, key or search word. */
class ToolCallRecord extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'tool_calls';

    protected $fillable = [
        'tenant_id', 'shop_id', 'conversation_id', 'turn_message_id', 'caller', 'tool', 'code', 'product_ids', 'duration_ms',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['product_ids' => 'array', 'duration_ms' => 'integer'];
    }
}
