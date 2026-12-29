<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Conversations\InboxActionService;
use App\Application\Conversations\InboxQueryService;
use App\Application\Deliveries\DeliveryText;
use App\Domain\Conversations\Exceptions\DomainTransitionException;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Domain\Tenancy\Models\Shop;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class InboxController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly InboxQueryService $queryService,
        private readonly InboxActionService $actionService,
    ) {}

    public function page(int $shop): View
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $record = Shop::query()
            ->where('id', $shopContext->shopId)
            ->where('tenant_id', $shopContext->tenantId)
            ->firstOrFail();

        return view('merchant.inbox', ['shopName' => (string) $record->name, 'props' => [
            'shopId' => (int) $record->id,
            'shopName' => (string) $record->name,
            'currency' => (string) $record->currency,
            'isOwnerOrAdmin' => Gate::allows(Permission::VerifyPayment->value, [$shopContext->shopId]),
        ]]);
    }

    public function index(Request $request, int $shop): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $filters = $request->only(['status', 'handling_mode', 'assigned_user_id']);
        $perPage = (int) $request->query('per_page', 20);

        return response()->json(
            $this->queryService->listConversations($shopContext->tenantId, $shopContext->shopId, $filters, $tenantContext->userId, $perPage),
        );
    }

    public function show(Request $request, int $shop, int $conversation): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $limit = (int) $request->query('limit', 50);
        $beforeId = $request->filled('before_id') ? (int) $request->query('before_id') : null;

        return response()->json(
            $this->queryService->getConversationDetail($shopContext->tenantId, $shopContext->shopId, $conversation, $limit, $beforeId),
        );
    }

    public function assign(Request $request, int $shop, int $conversation): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $data = $request->validate(['assigned_user_id' => ['nullable', 'integer', 'min:1']]);
        $targetUserId = array_key_exists('assigned_user_id', $data) && $data['assigned_user_id'] !== null
            ? (int) $data['assigned_user_id']
            : null;

        try {
            $updated = $this->actionService->assign($shopContext->tenantId, $shopContext->shopId, $conversation, $targetUserId, $tenantContext->userId);
        } catch (DomainTransitionException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json(['id' => $updated->id, 'assigned_user_id' => $updated->assigned_user_id]);
    }

    public function updateStatus(Request $request, int $shop, int $conversation): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $data = $request->validate(['status' => ['required', 'string', 'in:open,human,closed,ai']]);

        try {
            $updated = $this->actionService->updateStatus($shopContext->tenantId, $shopContext->shopId, $conversation, (string) $data['status'], $tenantContext->userId);
        } catch (DomainTransitionException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json([
            'id' => $updated->id,
            'inbox_status' => $updated->inbox_status,
            'handling_mode' => $updated->handling_mode,
            'conversation_mode' => $updated->conversation_mode,
        ]);
    }

    public function reply(Request $request, int $shop, int $conversation): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageInbox->value, [$shopContext->shopId]);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'client_message_id' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $message = $this->actionService->sendManualReply(
                $shopContext->tenantId,
                $shopContext->shopId,
                $conversation,
                (string) $data['body'],
                $tenantContext->userId,
                isset($data['client_message_id']) ? (string) $data['client_message_id'] : null,
            );
        } catch (DomainTransitionException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json([
            'id' => $message->id,
            'role' => $message->role,
            'body' => $message->body,
            'delivery' => DeliveryText::of($message->delivery, $message->channel),
            'created_at' => $message->created_at?->toIso8601String(),
        ], 201);
    }
}
