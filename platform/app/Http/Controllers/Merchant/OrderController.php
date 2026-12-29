<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Orders\OrderCancellationService;
use App\Application\Orders\OrderQueryService;
use App\Application\Orders\OrderService;
use App\Application\Orders\PaymentService;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class OrderController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly OrderQueryService $queryService,
        private readonly OrderService $orderService,
        private readonly OrderCancellationService $cancellationService,
        private readonly PaymentService $paymentService,
    ) {}

    public function index(Request $request, int $shop): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageOrders->value, [$shopContext->shopId]);

        $status = $request->filled('status') ? (string) $request->query('status') : null;
        $perPage = (int) $request->query('per_page', 20);

        return response()->json($this->queryService->listOrders($shopContext->tenantId, $shopContext->shopId, $status, $perPage));
    }

    public function store(Request $request, int $shop): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageOrders->value, [$shopContext->shopId]);

        $data = $request->validate([
            'conversation_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'customer_name' => ['required', 'string', 'max:191'],
            'phone' => ['required', 'string', 'max:40'],
            'delivery_address' => ['required', 'string', 'max:1000'],
            'delivery_zone_id' => ['nullable', 'integer', 'min:1'],
            'payment_method' => ['required', 'string', 'max:32'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);

        try {
            $order = $this->orderService->createOrder(
                $shopContext->tenantId,
                $shopContext->shopId,
                (int) $data['conversation_id'],
                $data,
                $tenantContext->userId,
            );
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json($order, 201);
    }

    public function show(int $shop, int $order): JsonResponse
    {
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageOrders->value, [$shopContext->shopId]);

        return response()->json($this->queryService->getOrder($shopContext->tenantId, $shopContext->shopId, $order));
    }

    public function confirm(int $shop, int $order): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageOrders->value, [$shopContext->shopId]);

        try {
            $updated = $this->orderService->confirmOrder($shopContext->tenantId, $shopContext->shopId, $order, $tenantContext->userId);
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json($updated);
    }

    public function cancel(Request $request, int $shop, int $order): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageOrders->value, [$shopContext->shopId]);

        $data = $request->validate(['cancellation_reason' => ['required', 'string', 'max:255']]);

        try {
            $updated = $this->cancellationService->cancel(
                $shopContext->tenantId,
                $shopContext->shopId,
                $order,
                (string) $data['cancellation_reason'],
                'merchant',
                $tenantContext->userId,
            );
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json($updated);
    }

    public function submitPaymentProof(Request $request, int $shop, int $order): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        Gate::authorize(Permission::ManageOrders->value, [$shopContext->shopId]);

        $data = $request->validate([
            'method' => ['required', 'string', 'max:32'],
            'reference' => ['nullable', 'string', 'max:191'],
            'attachment_path' => ['nullable', 'string', 'max:255'],
            'submitted_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $submission = $this->paymentService->submitPaymentProof(
                $shopContext->tenantId,
                $shopContext->shopId,
                $order,
                $data,
                'user',
                $tenantContext->userId,
            );
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json($submission, 201);
    }

    public function verifyPayment(Request $request, int $shop, int $order, int $submission): JsonResponse
    {
        $tenantContext = $this->contextStore->requireTenant();
        $shopContext = $this->contextStore->requireShop();
        // P04 / D2: Owner/Admin ONLY; Staff denied 403.
        Gate::authorize(Permission::VerifyPayment->value, [$shopContext->shopId]);

        $data = $request->validate([
            'decision' => ['sometimes', 'string', 'in:verified,rejected'],
            'verified_amount' => ['nullable', 'numeric', 'min:0.01'],
            'rejection_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $verifiedAmount = isset($data['verified_amount'])
            ? number_format((float) $data['verified_amount'], 2, '.', '')
            : null;

        try {
            $updated = $this->paymentService->verifySubmission(
                $shopContext->tenantId,
                $shopContext->shopId,
                $order,
                $submission,
                (string) ($data['decision'] ?? 'verified'),
                $tenantContext->userId,
                $verifiedAmount,
                isset($data['rejection_reason']) ? (string) $data['rejection_reason'] : null,
            );
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json($updated);
    }

    public function destroy(): JsonResponse
    {
        // P07: cancel-only; DELETE is forbidden (405 Method Not Allowed) for every role.
        abort(405, 'Orders cannot be deleted; cancel only.');
    }
}
