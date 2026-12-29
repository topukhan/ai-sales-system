<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Conversations\QuestionAnswers;
use App\Application\Conversations\QuestionView;
use App\Application\Conversations\TurnRetry;
use App\Domain\Conversations\Exceptions\DomainTransitionException;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** What the inbox does about an AI that could not answer. */
final class InboxQuestionController extends Controller
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function answer(Request $request, QuestionAnswers $answers, int $shop, int $conversation, int $question): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $data = $request->validate(['answer' => ['required', 'string', 'max:2000']]);

        try {
            $saved = $answers->answer($shopContext->tenantId, $shopContext->shopId, $conversation, $question, (string) $data['answer'], $tenantContext->userId);
        } catch (DomainTransitionException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }
        $chat = Conversation::query()->where('tenant_id', $shopContext->tenantId)->findOrFail($conversation);

        return response()->json(QuestionView::of($saved->refresh(), $chat));
    }

    public function retry(TurnRetry $retries, int $shop, int $conversation): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        return response()->json(['retrying' => $retries->retry($shopContext->tenantId, $shopContext->shopId, $conversation, $tenantContext->userId)]);
    }
}
