<?php

declare(strict_types=1);

namespace App\Application\Ai\Tools;

use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\ClaimReference;
use App\Domain\Orders\Models\OrderPaymentSubmission;

/** The server has made the claim already. This only adds the reference the customer wrote; it verifies nothing. */
final class SubmitPaymentProof implements Tool
{
    private const LOOKED_AT = 50;

    public function __construct(private readonly TurnOrder $turn) {}

    public function name(): string
    {
        return 'submitPaymentProof';
    }

    public function description(): string
    {
        return 'When the customer wrote the transaction ID of a payment: saves it with their claim for our team to check. '
            .'Copy it exactly. It does not mean that any money arrived, and you never say that it did.';
    }

    public function rules(): InputRules
    {
        return new InputRules(['reference' => ['type' => 'text', 'description' => 'The transaction ID, as the customer wrote it.']]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Commit;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        return $this->turn->run($context, fn (Conversation $chat): ToolResult => $this->save($chat, trim($arguments['reference'])));
    }

    private function save(Conversation $chat, string $reference): ToolResult
    {
        $key = ClaimReference::key($reference);
        if ($key === null || ! ClaimReference::isPlausible($key) || ! $this->wasWritten($chat, $key)) {
            return ToolResult::refused('not_written_by_customer');
        }
        $claims = OrderPaymentSubmission::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('status', OrderPaymentSubmission::SUBMITTED)->orderByDesc('id')->lockForUpdate()->get();
        if ($claims->contains('reference_key', $key)) {
            return ToolResult::ok('reference_saved');
        }
        $claim = $claims->firstWhere('reference_key', null);
        if ($claim === null) {
            return ToolResult::refused('no_claim');
        }
        $claim->update(['reference' => mb_substr($reference, 0, 191), 'reference_key' => $key]);
        AuditLog::record(new AuditEntry(
            tenantId: (int) $chat->tenant_id, event: 'payment.reference_added', subjectType: 'conversation', subjectId: (int) $chat->id,
            actorUserId: null, shopId: (int) $chat->shop_id, metadata: ['submission_id' => (int) $claim->id], actorType: 'customer',
        ));

        return ToolResult::ok('reference_saved');
    }

    private function wasWritten(Conversation $chat, string $key): bool
    {
        $written = Message::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)->where('role', 'customer');

        return Message::withoutTotalPresses($written)->orderByDesc('id')->limit(self::LOOKED_AT)->pluck('body')
            ->contains(static fn (?string $body): bool => ClaimReference::isWrittenIn($key, (string) $body));
    }
}
