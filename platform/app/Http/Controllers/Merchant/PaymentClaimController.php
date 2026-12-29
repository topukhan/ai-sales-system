<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Orders\ClaimActions;
use App\Application\Orders\ClaimViews;
use App\Application\Setup\ShopActor;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\OrderPaymentSubmission;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Claims of payments. Verifying one is under its order. */
final class PaymentClaimController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly ClaimViews $views,
        private readonly ClaimActions $actions,
    ) {}

    public function index(Request $request, int $shop): JsonResponse
    {
        $actor = $this->actor(Permission::ManageOrders);
        $data = $request->validate(['conversation_id' => ['nullable', 'integer', 'min:1']]);

        return response()->json($this->views->list(
            $actor->tenantId, (int) $actor->shopId, isset($data['conversation_id']) ? (int) $data['conversation_id'] : null,
        ));
    }

    /** Marks a message of a customer as a claim. */
    public function store(Request $request, int $shop): JsonResponse
    {
        $actor = $this->actor(Permission::ManageInbox);
        $data = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);

        $mayRestore = Gate::allows(Permission::VerifyPayment->value, [$actor->shopId]);

        return $this->answer(fn (): OrderPaymentSubmission => $this->actions->mark($actor, (int) $data['message_id'], $mayRestore), 201);
    }

    public function link(Request $request, int $shop, int $claim): JsonResponse
    {
        $actor = $this->actor(Permission::ManageOrders);
        $data = $request->validate(['order_id' => ['required', 'integer', 'min:1']]);

        return $this->answer(fn (): OrderPaymentSubmission => $this->actions->link($actor, $claim, (int) $data['order_id']));
    }

    public function remove(Request $request, int $shop, int $claim): JsonResponse
    {
        // Taking a claim away says something about money, like rejecting it: Owner and Admin only.
        $actor = $this->actor(Permission::VerifyPayment);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->answer(fn (): OrderPaymentSubmission => $this->actions->remove($actor, $claim, trim($data['reason'])));
    }

    /** Owner and Admin only. */
    public function picture(int $shop, int $claim): StreamedResponse
    {
        $actor = $this->actor(Permission::VerifyPayment);
        $path = OrderPaymentSubmission::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)
            ->where('image_state', OrderPaymentSubmission::PICTURE_STORED)->findOrFail($claim)->image_path;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    private function actor(Permission $permission): ShopActor
    {
        Gate::authorize($permission->value, [$this->contextStore->requireShop()->shopId]);

        return ShopActor::inShop($this->contextStore);
    }

    /** @param  Closure(): OrderPaymentSubmission  $work */
    private function answer(Closure $work, int $status = 200): JsonResponse
    {
        try {
            return response()->json($this->views->of($work()), $status);
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }
    }
}
