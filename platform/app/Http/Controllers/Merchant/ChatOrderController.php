<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Deliveries\DeliveryText;
use App\Application\Orders\ChatOrderChoices;
use App\Application\Orders\DraftStages;
use App\Application\Orders\OrderAcceptance;
use App\Application\Orders\OrderDrafts;
use App\Application\Orders\OrderQuotes;
use App\Application\Orders\QuotePresses;
use App\Application\Setup\ShopActor;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Models\OrderDraft;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Orders\QuoteButton;
use App\Domain\Orders\Services\OrderAmounts;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The order form of a chat: draft, quote, order. */
final class ChatOrderController extends Controller
{
    private const REFUSALS = [
        'unknown_quote' => 'This chat has no such quote.',
        'old_quote' => 'This quote is not current any more. Make a new one.',
        'facts_changed' => 'Prices, charges or settings changed. Check the new quote with the customer.',
        'unavailable' => 'Something in this quote cannot be ordered any more. Change the order and make a new quote.',
        'order_not_pending' => 'The order this quote would replace is not pending any more. Save the order again to make a separate one.',
        'order_has_payment' => 'The order this quote would replace has a payment. Save the order again to make a separate one.',
    ];

    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly OrderDrafts $drafts,
        private readonly OrderQuotes $quotes,
        private readonly OrderAcceptance $acceptance,
        private readonly QuotePresses $presses,
        private readonly ChatOrderChoices $choices,
    ) {}

    public function show(int $shop, int $conversation): JsonResponse
    {
        $actor = $this->actor();
        $chat = Conversation::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)->findOrFail($conversation);
        $quote = $this->quotes->newest($chat);

        $draft = $this->drafts->of($chat);

        return response()->json([
            ...$this->draft($draft),
            'quote' => $quote === null ? null : $this->quote($quote),
            ...$this->choices->of($chat, $draft),
        ]);
    }

    public function saveDraft(Request $request, int $shop, int $conversation): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([
            'drop_change' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array', 'list', 'max:'.OrderDrafts::MOST_PRODUCTS],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'customer_name' => ['nullable', 'string', 'max:191'],
            'phone' => ['nullable', 'string', 'max:40'],
            'delivery_address' => ['nullable', 'string', 'max:1000'],
            'area' => ['nullable', 'string', 'max:191'],
            'delivery_zone_id' => ['nullable', 'integer', 'min:1'],
            'payment_method' => ['nullable', 'string', Rule::in(OrderAmounts::PAYMENT_METHODS)],
        ]);

        return $this->answer(fn (): JsonResponse => response()->json($this->draft($this->drafts->save($actor, $conversation, $data))));
    }

    public function quoteDraft(Request $request, int $shop, int $conversation): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate(['send' => ['required', 'boolean']]);

        return $this->answer(function () use ($actor, $conversation, $data): JsonResponse {
            $made = $this->quotes->forMember($actor, $conversation, (bool) $data['send']);

            return response()->json([...$this->quote($made['quote']), 'not_sent' => $made['not_sent']], 201);
        });
    }

    public function order(Request $request, int $shop, int $conversation): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([
            'quote_id' => ['required', 'integer', 'min:1'],
            'customer_yes' => ['required', 'string', 'max:500'],
        ]);

        return $this->answer(function () use ($actor, $conversation, $data): JsonResponse {
            $result = $this->acceptance->byMember($actor, $conversation, (int) $data['quote_id'], trim($data['customer_yes']));
            if ($result->order !== null) {
                return response()->json($result->order, 201);
            }

            return response()->json([
                'error' => self::REFUSALS[$result->refused],
                'quote' => $result->quote === null ? null : $this->quote($result->quote),
            ], 422);
        });
    }

    private function actor(): ShopActor
    {
        Gate::authorize(Permission::ManageOrders->value, [$this->contextStore->requireShop()->shopId]);

        return ShopActor::inShop($this->contextStore);
    }

    /** @param  Closure(): JsonResponse  $work */
    private function answer(Closure $work): JsonResponse
    {
        try {
            return $work();
        } catch (OrderDomainException $e) {
            return response()->json(['error' => $e->getMessage()], $e->httpStatus);
        }
    }

    /** @return array<string, mixed> */
    private function draft(OrderDraft $draft): array
    {
        return [
            'draft' => [
                'version' => $draft->version, 'items' => $draft->items ?? [], 'customer_name' => $draft->customer_name,
                'phone' => $draft->normalized_phone, 'delivery_address' => $draft->delivery_address, 'area' => $draft->area,
                'delivery_zone_id' => $draft->delivery_zone_id, 'payment_method' => $draft->payment_method,
                'replaces_order_id' => $draft->replaces_order_id,
            ],
            'missing' => $draft->missing(),
            'stage' => app(DraftStages::class)->of($draft)->value,
        ];
    }

    /** @return array<string, mixed> */
    private function quote(OrderQuote $quote): array
    {
        $delivery = $this->quotes->delivery($quote);

        return [
            'id' => $quote->id, 'draft_version' => $quote->draft_version, 'result' => $quote->result, 'reason' => $quote->reason,
            'facts' => $quote->facts,
            'pressed' => $this->pressed($quote),
            'delivery' => $delivery === null ? null : DeliveryText::of($delivery, $delivery->channel),
        ];
    }

    /** @return ?array{button: string, message_id: int} What the customer last pressed under the quote. */
    private function pressed(OrderQuote $quote): ?array
    {
        $press = $this->presses->latest($quote);
        $button = QuoteButton::pressedIn($press);

        return $button === null ? null : ['button' => $button->action, 'message_id' => (int) $press->id];
    }
}
