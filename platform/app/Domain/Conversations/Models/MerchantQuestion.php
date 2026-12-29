<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A question of a customer that the AI could not answer, and the answer of the shop. It counts in its chat only. */
class MerchantQuestion extends Model
{
    public const OPEN = 'open';

    public const ANSWERED = 'answered';

    protected $table = 'merchant_questions';

    protected $fillable = [
        'tenant_id', 'shop_id', 'conversation_id', 'message_id', 'question', 'state', 'notice_message_id', 'interrupted_by',
        'answer', 'answered_by_user_id', 'answered_at', 'not_sent_reason',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['answered_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by_user_id');
    }

    /** @return BelongsTo<Message, $this> The reply that told the customer the shop will answer. */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'notice_message_id');
    }

    /** @return HasOne<Message, $this> The answer as it went to the customer. */
    public function answerMessage(): HasOne
    {
        return $this->hasOne(Message::class, 'answers_question_id');
    }
}
