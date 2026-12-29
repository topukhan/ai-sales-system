<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Ai\Prompt\SalesPrompt;
use App\Domain\Ai\Checks\KnownNumbers;
use App\Domain\Ai\Checks\ReplyCheck;
use App\Domain\Ai\DTOs\ToolExchange;
use App\Domain\Ai\Enums\RefusalReason;
use App\Domain\Ai\Enums\ReplyTopic;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Turns\Turn;

/** Holds the facts of one turn, checks the text of the AI against them and records what was refused. */
final readonly class ReplyReview
{
    /** @param  array<string, mixed>  $facts  The shop's facts of this turn. */
    public function __construct(private Turn $turn, private array $facts, private int $policyVersion, private AgentProfile $profile) {}

    /** @param  list<list<ToolExchange>>  $rounds */
    public function refusal(string $text, array $rounds): ?RefusalReason
    {
        $known = new KnownNumbers;
        $known->addFacts($this->facts);
        foreach (array_merge([], ...$rounds) as $exchange) {
            $known->addFacts($exchange->result->data);
        }
        foreach ($this->turn->customerMessages as $message) {
            $known->addCustomerText($message);
        }

        return ReplyCheck::refusal(
            $text, $known, is_array($this->facts['free_delivery'] ?? null), $this->profile->prompt->instructions(), array_keys($this->profile->tools),
        );
    }

    /** The reason, never the text: it may hold what the customer wrote. */
    public function record(RefusalReason $reason, ?ReplyTopic $topic): void
    {
        AuditLog::record(new AuditEntry(
            tenantId: $this->turn->tenantId,
            event: 'ai.output_rejected_guard',
            subjectType: 'conversation',
            subjectId: $this->turn->conversationId,
            actorUserId: null,
            shopId: $this->turn->shopId,
            metadata: [
                'reason' => $reason->value, 'topic' => $topic?->value,
                'prompt_version' => SalesPrompt::VERSION, 'policy_version' => $this->policyVersion,
            ],
        ));
    }
}
