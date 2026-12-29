<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Ai\Prompt\SalesPrompt;
use App\Application\Conversations\ServerTexts;
use App\Application\Orders\PaymentAccountLines;
use App\Application\Orders\PaymentClaims;
use App\Domain\Ai\DTOs\LoopAnswer;
use App\Domain\Ai\Enums\ReplyTopic;
use App\Domain\Ai\Words\PaidWords;
use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;

/** By its topic, what the customer gets: the words of the AI, the words of the server or the merchant, or a person. */
final class ServerReplies
{
    public function __construct(private readonly OrderStatusReply $status, private readonly PaymentClaims $claims) {}

    /**
     * @param  bool  $withRefundText  The customer asked about the refund rules besides something else.
     * @param  StoredOrderReply  $order  A quote or questions that the order tools of this turn stored.
     */
    public function for(Turn $turn, LoopAnswer $answer, ?ShopPolicy $policy, bool $withRefundText, StoredOrderReply $order): TurnResult
    {
        if ($answer->handoffReason !== null) {
            return TurnResult::handoff($answer->handoffReason);
        }
        if ($order->replaces($answer)) {
            $refund = $withRefundText ? $this->refundText($turn, $policy) : '';

            return $order->into(TurnResult::answered($refund, $this->metadata($policy, $answer->topic), $answer->questions));
        }

        return $order->into($this->byTopic($turn, $answer, $policy, $withRefundText));
    }

    private function byTopic(Turn $turn, LoopAnswer $answer, ?ShopPolicy $policy, bool $withRefundText): TurnResult
    {
        // A claim can also be a picture without a word.
        if (array_filter($turn->customerMessages, PaidWords::saysPaid(...)) !== [] || $this->claims->isInTurn($turn)) {
            // Only the shop can know whether money arrived: it is asked, and nothing of the AI is sent.
            return TurnResult::answered(
                $this->text($turn, ServerTexts::PAID_CLAIM), $this->metadata($policy, ReplyTopic::Payment),
                $answer->questions ?: [$turn->text()], announce: false,
            );
        }

        // The merchant's words come first, whatever became of the rest. A refund topic is that text already.
        $refund = $withRefundText && $answer->topic !== ReplyTopic::Refund ? $this->refundText($turn, $policy) : null;
        if ($answer->isRefused) {
            // Refused twice: the shop answers. Without a question of the AI's own, the words of the customer are it.
            return TurnResult::answered($refund, $this->metadata($policy, null), $answer->questions ?: [$turn->text()]);
        }
        $metadata = $this->metadata($policy, $answer->topic);
        $result = match ($answer->topic) {
            ReplyTopic::Refund => $this->hasRefundText($policy)
                ? TurnResult::answered($this->refundText($turn, $policy), $metadata, $answer->questions)
                : TurnResult::handoff('policy_missing', 'ai.policy_missing_handoff'),
            ReplyTopic::Payment => $this->payment($turn, $policy, $answer->questions, $metadata),
            ReplyTopic::Discount => TurnResult::answered($this->discount($turn, $policy), $metadata, $answer->questions),
            ReplyTopic::OrderStatus => $this->status->for($turn, $answer->questions, $metadata),
            default => TurnResult::answered($answer->text, $metadata, $answer->questions),
        };

        return $refund === null ? $result : $result->after($refund);
    }

    public function hasRefundText(?ShopPolicy $policy): bool
    {
        return trim((string) $policy?->refund_policy_text) !== '';
    }

    /** The merchant's words as they are saved, after a short introduction. No check can hold them back. */
    public function refundText(Turn $turn, ShopPolicy $policy): string
    {
        return $this->text($turn, ServerTexts::REFUND_INTRO)."\n\n".trim((string) $policy->refund_policy_text);
    }

    /** @return array<string, mixed> Stored with the reply. */
    public function metadata(?ShopPolicy $policy, ?ReplyTopic $topic): array
    {
        return ['policy_version' => (int) $policy?->policy_version, 'prompt_version' => SalesPrompt::VERSION, 'topic' => $topic?->value];
    }

    /** No discount, and after it the one offer the merchant has set up, if there is one. */
    private function discount(Turn $turn, ?ShopPolicy $policy): string
    {
        $text = $this->text($turn, ServerTexts::DISCOUNT);
        if (! $policy?->free_delivery_enabled || $policy->free_delivery_threshold === null) {
            return $text;
        }

        return $text.' '.str_replace(':amount', $this->money($turn, (string) $policy->free_delivery_threshold), $this->text($turn, ServerTexts::FREE_DELIVERY_OFFER));
    }

    /**
     * From the settings only. It never says that money arrived. Where the text says the shop will tell, the shop is
     * asked, or nobody would (ADR 0008: an unknown fact goes to the merchant).
     *
     * @param  list<string>  $questions
     * @param  array<string, mixed>  $metadata
     */
    private function payment(Turn $turn, ?ShopPolicy $policy, array $questions, array $metadata): TurnResult
    {
        [$key, $isOpen] = match (true) {
            $policy === null => [ServerTexts::COD_NOT_SET, true],
            ! $policy->cod_enabled => [ServerTexts::COD_NOT_OFFERED, true],
            $policy->cod_fee === null => [ServerTexts::COD_FEE_NOT_SET, true],
            bccomp((string) $policy->cod_fee, '0', 2) === 0 => [ServerTexts::COD_NO_FEE, false],
            default => [ServerTexts::COD_WITH_FEE, false],
        };
        $accounts = PaymentAccountLines::of($policy, $this->language($turn));
        // With accounts to pay to, nobody has to tell how to pay.
        if ($accounts !== [] && $key === ServerTexts::COD_NOT_OFFERED) {
            [$key, $isOpen] = [ServerTexts::COD_NOT_OFFERED_ALONE, false];
        }
        $text = str_replace(':fee', $this->money($turn, (string) $policy?->cod_fee), $this->text($turn, $key))
            .' '.$this->text($turn, ServerTexts::PAYMENT_CHECK);
        $text = implode("\n", [$text, ...$accounts]);
        if ($questions !== []) {
            return TurnResult::answered($text, $metadata, $questions);
        }

        return TurnResult::answered($text, $metadata, $isOpen ? [$turn->text()] : [], announce: false);
    }

    private function money(Turn $turn, string $amount): string
    {
        $amount = (string) preg_replace('/\.00$/', '', $amount);
        $currency = (string) Shop::query()->where('tenant_id', $turn->tenantId)->whereKey($turn->shopId)->value('currency');
        if ($currency !== 'BDT') {
            return "{$amount} {$currency}";
        }

        return match ($this->language($turn)) {
            CustomerLanguage::Bangla => "{$amount} টাকা",
            CustomerLanguage::Banglish => "{$amount} taka",
            CustomerLanguage::English => "{$amount} BDT",
        };
    }

    /** @param  ServerTexts::*  $text */
    private function text(Turn $turn, string $text): string
    {
        return ServerTexts::get($text, $this->language($turn));
    }

    private function language(Turn $turn): CustomerLanguage
    {
        return ServerTexts::languageOf($turn->tenantId, $turn->conversationId);
    }
}
