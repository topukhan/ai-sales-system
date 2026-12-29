<?php

declare(strict_types=1);

namespace App\Application\Conversations;

use App\Domain\Catalog\SearchText;
use App\Domain\Conversations\Enums\DeliveryState;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\MerchantQuestion;
use App\Domain\Conversations\Models\Message;
use Illuminate\Database\Eloquent\Builder;

/** Questions of customers that wait for an answer of the shop. Writing methods need the lock on the conversation. */
final class MerchantQuestions
{
    private const LONGEST = 500;

    /** A model that asks more at once than this is not listening to anybody. */
    private const MOST_AT_ONCE = 3;

    /**
     * Two similar questions are two questions. Only the very same words as an open one are not saved again.
     *
     * @param  int  $messageId  The customer message that raised them.
     * @param  list<string>  $questions
     * @return list<MerchantQuestion> The new ones.
     */
    public function save(Conversation $chat, int $messageId, array $questions): array
    {
        $open = $this->open($chat)->whereNull('interrupted_by')->pluck('question')->map(static fn (string $text): string => SearchText::of($text))->all();
        $saved = [];
        foreach ($questions as $text) {
            $text = mb_substr(trim($text), 0, self::LONGEST);
            $key = SearchText::of($text);
            if ($key === '' || in_array($key, $open, true) || count($saved) === self::MOST_AT_ONCE) {
                continue;
            }
            $open[] = $key;
            $saved[] = MerchantQuestion::query()->create([
                'tenant_id' => $chat->tenant_id, 'shop_id' => $chat->shop_id, 'conversation_id' => $chat->id,
                'message_id' => $messageId, 'question' => $text, 'state' => MerchantQuestion::OPEN,
            ]);
        }
        if ($saved !== []) {
            ConversationAudit::write($chat, 'conversation.question_asked', ['question_ids' => array_column($saved, 'id')]);
        }

        return $saved;
    }

    /** @return list<MerchantQuestion> Open ones whose customer was to be told, but that message was never sent. */
    public function untold(Conversation $chat): array
    {
        return array_values($this->open($chat)->whereNull('interrupted_by')->whereNotNull('notice_message_id')
            ->whereHas('notice.delivery', static fn (Builder $q): Builder => $q->where('state', DeliveryState::Skipped))
            ->orderBy('id')->get()->all());
    }

    /** @param  list<MerchantQuestion>  $questions */
    public function told(array $questions, Message $by): void
    {
        foreach ($questions as $question) {
            $question->update(['notice_message_id' => $by->id]);
        }
    }

    /** The chat was closed or taken over: an answer that comes now is saved and not sent. */
    public function interrupt(Conversation $chat, string $reason): void
    {
        $this->open($chat)->whereNull('interrupted_by')->update(['interrupted_by' => $reason]);
    }

    public function hasOpen(Conversation $chat): bool
    {
        return $this->open($chat)->whereNull('interrupted_by')->exists();
    }

    /** @return Builder<MerchantQuestion> */
    private function open(Conversation $chat): Builder
    {
        return MerchantQuestion::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('state', MerchantQuestion::OPEN);
    }
}
