<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Ai\Prompt\ChatHistory;
use App\Application\Ai\Prompt\ShopFacts;
use App\Application\Conversations\ServerTexts;
use App\Application\Orders\ReplaceableOrders;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\Enums\ReplyTopic;
use App\Domain\Ai\Enums\ToolCaller;
use App\Domain\Ai\Exceptions\AiFailedException;
use App\Domain\Ai\Words\CustomerIntent;
use App\Domain\Ai\Words\CustomerWords;
use App\Domain\Ai\Words\OrderChangeWish;
use App\Domain\Conversations\Contracts\TurnResponder;
use App\Domain\Conversations\Turns\Turn;
use App\Domain\Conversations\Turns\TurnResult;
use App\Domain\Tenancy\Models\ShopPolicy;

/**
 * AUTO_REPLY=ai. Decides with the rules of the shop and the AI what the customer gets. ConversationTurns commits it.
 */
final class SalesTurnResponder implements TurnResponder
{
    public function __construct(
        private readonly AiConnections $connections,
        private readonly AssistantLoop $loop,
        private readonly ShopFacts $facts,
        private readonly ChatHistory $history,
        private readonly ServerReplies $replies,
        private readonly ShopAiHealth $health,
        private readonly PressReplies $presses,
        private readonly OrderReplies $orders,
        private readonly ReplaceableOrders $changeable,
    ) {}

    public function respond(Turn $turn): TurnResult
    {
        // A pressed button says what it means: no AI is asked for it, and it works while the AI is down.
        $pressed = $this->presses->for($turn);
        if ($pressed !== null) {
            return $pressed;
        }
        // What the customer wrote decides first, whatever a model would make of it.
        $read = $this->withoutChangeWishes($turn);
        $intent = CustomerWords::intentOfAll($read);
        if ($intent !== null && $intent !== CustomerIntent::RefundQuestion) {
            return TurnResult::handoff($intent->value, $intent === CustomerIntent::RefundDemand ? 'ai.refund_ambiguous_handoff' : 'handoff.triggered');
        }
        $policy = ShopPolicy::query()->where('tenant_id', $turn->tenantId)->where('shop_id', $turn->shopId)->first();
        if ($intent === CustomerIntent::RefundQuestion && ! $this->replies->hasRefundText($policy)) {
            return TurnResult::handoff('policy_missing', 'ai.policy_missing_handoff');
        }

        $credentials = $this->connections->for($turn->tenantId, $turn->shopId);
        if ($credentials === null) {
            return TurnResult::nothing('ai_key_missing');
        }
        if ($intent === CustomerIntent::RefundQuestion && $this->asksOnlyAboutRefunds($read)) {
            // The AI is not asked: the merchant's words are the answer, also while the AI is down.
            return TurnResult::reply($this->replies->refundText($turn, $policy), $this->replies->metadata($policy, ReplyTopic::Refund));
        }

        return $this->ask($turn, $credentials, $policy, $intent === CustomerIntent::RefundQuestion);
    }

    /**
     * While a quote or an order can still be changed, the wish to change is about that, not about goods to exchange.
     *
     * @return list<string>
     */
    private function withoutChangeWishes(Turn $turn): array
    {
        $messages = $turn->customerMessages;
        $without = array_map(OrderChangeWish::removedFrom(...), $messages);
        $isAsked = $without !== $messages && $this->changeable->hasChangeable($turn->tenantId, $turn->conversationId);

        return $isAsked ? $without : $messages;
    }

    /**
     * Else something else waits for an answer too, and it must not count as answered by the policy text.
     *
     * @param  list<string>  $messages
     */
    private function asksOnlyAboutRefunds(array $messages): bool
    {
        return array_filter($messages, static fn (string $text): bool => CustomerWords::intentOf($text) !== CustomerIntent::RefundQuestion) === [];
    }

    private function ask(Turn $turn, AiCredentials $credentials, ?ShopPolicy $policy, bool $withRefundText): TurnResult
    {
        $profile = AgentProfile::sales();
        $facts = $this->facts->for($turn->tenantId, $turn->shopId, $turn->conversationId);
        $context = new ToolContext($turn->tenantId, $turn->shopId, $turn->conversationId, ToolCaller::Ai, $turn->throughMessageId);
        $review = new ReplyReview($turn, $facts, (int) $policy?->policy_version, $profile);

        try {
            $answer = $this->loop->run($profile, $profile->prompt->system($facts, ServerTexts::languageOf($turn->tenantId, $turn->conversationId)), $this->history->for($turn), $credentials, $context, $review);
        } catch (AiFailedException $e) {
            $this->health->failed($turn->tenantId, $turn->shopId, $credentials, $e->reason);

            return $this->orders->storedBy($turn, isAnswered: false)->orFailure($e->reason, $this->replies->metadata($policy, null));
        }
        $this->health->clear($turn->tenantId, $turn->shopId);

        return $this->replies->for($turn, $answer, $policy, $withRefundText, $this->orders->storedBy($turn));
    }
}
