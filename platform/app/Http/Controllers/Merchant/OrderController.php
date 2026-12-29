<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Orders\OrderApproval;
use App\Application\Orders\OrderCancellationService;
use App\Application\Orders\OrderCharges;
use App\Application\Orders\OrderQueryService;
use App\Application\Orders\OrderView;
use App\Application\Orders\OrderWarnings;
use App\Application\Orders\PaymentService;
use App\Application\Setup\MoneyAmount;
use App\Application\Setup\ShopActor;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class OrderController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly OrderQueryService $queryService,
        private readonly OrderApproval $approval,
        private readonly OrderCharges $charges,
        private readonly OrderCancellationService $cancellationService,
        private readonly PaymentService $paymentService,
        private readonly OrderWarnings $warnings,
        private readonly OrderView $view,
    ) {}

    public function page(Request $request): View
    {
        $actor = $this->actor();
        $shop = $request->attributes->get('active_shop');

        return view('merchant.orders', ['shopName' => (string) $shop->name, 'props' => [
            'shopId' => (int) $actor->shopId,
            'shopName' => (string) $shop->name,
            'currency' => (string) $shop->currency,
            'isOwnerOrAdmin' => Gate::allows(Permission::VerifyPayment->value, [$actor->shopId]),
        ]]);
    }

    public function index(Request $request, int $shop): JsonResponse
    {
        $actor = $this->actor();
        $status = $request->filled('status') ? (string) $request->query('status') : null;
        $list = $this->queryService->listOrders($actor->tenantId, (int) $actor->shopId, $status, (int) $request->query('per_page', 20));
        $this->warnings->add($list['data']);

        return response()->json($list);
    }

    public function show(int $shop, int $order): JsonResponse
    {
        $actor = $this->actor();
        $found = $this->queryService->getOrder($actor->tenantId, (int) $actor->shopId, $order);
        $this->warnings->add([$found]);

        return response()->json($this->view->of($found));
    }

    public function confirm(Request $request, int $shop, int $order): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([
            ...$this->seen(),
            'note' => ['nullable', 'string', 'max:500'],
            'total_told_note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->answer(fn () => $this->approval->approve(
            $actor, $order, (int) $data['version'], $data['note'] ?? null, $data['total_told_note'] ?? null,
        ));
    }

    public function cancel(Request $request, int $shop, int $order): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([...$this->seen(), 'cancellation_reason' => ['required', 'string', 'max:255']]);

        return $this->answer(fn () => $this->cancellationService->cancel($actor, $order, (int) $data['version'], (string) $data['cancellation_reason']));
    }

    public function setCharges(Request $request, int $shop, int $order): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([
            ...$this->seen(),
            'delivery_charge' => ['nullable', new MoneyAmount],
            'cod_fee' => ['nullable', new MoneyAmount],
        ]);

        return $this->answer(fn () => $this->charges->set($actor, $order, (int) $data['version'], [
            'delivery_charge' => MoneyAmount::normalise($data['delivery_charge'] ?? null),
            'cod_fee' => MoneyAmount::normalise($data['cod_fee'] ?? null),
        ]));
    }

    public function submitPaymentProof(Request $request, int $shop, int $order): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([
            'method' => ['required', 'string', 'max:32'],
            'reference' => ['nullable', 'string', 'max:191'],
            'attachment_path' => ['nullable', 'string', 'max:255'],
            'submitted_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        return $this->answer(fn () => $this->paymentService->submitPaymentProof(
            $actor->tenantId, (int) $actor->shopId, $order, $data, 'user', $actor->userId,
        ), 201);
    }

    public function verifyPayment(Request $request, int $shop, int $order, int $submission): JsonResponse
    {
        // Owner and Admin only.
        $actor = $this->actor(Permission::VerifyPayment);
        $data = $request->validate([
            'decision' => ['sometimes', 'string', 'in:verified,rejected'],
            'verified_amount' => ['nullable', new MoneyAmount(mayBeZero: false)],
            'rejection_reason' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->answer(fn () => $this->paymentService->verifySubmission(
            $actor->tenantId, (int) $actor->shopId, $order, $submission, $data['decision'] ?? 'verified', $actor->userId,
            MoneyAmount::normalise($data['verified_amount'] ?? null), $data['rejection_reason'] ?? null,
        ));
    }

    public function destroy(): JsonResponse
    {
        // Cancel only: DELETE is forbidden (405) for every role.
        abort(405, 'Orders cannot be deleted; cancel only.');
    }

    private function actor(Permission $permission = Permission::ManageOrders): ShopActor
    {
        Gate::authorize($permission->value, [$this->contextStore->requireShop()->shopId]);

        return ShopActor::inShop($this->contextStore);
    }

    /** @return array<string, list<string>> The version of the order the member has seen. */
    private function seen(): array
    {
        return ['version' => ['required', 'integer', 'min:1']];
    }

    private function answer(Closure $work, int $status = 200): JsonResponse
    {
        try {
            return response()->json($work(), $status);
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }
    }
}
