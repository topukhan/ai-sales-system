<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Conversations\ServerTexts;
use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderQuote;
use App\Domain\Tenancy\Enums\AdvanceRule;
use App\Domain\Tenancy\Enums\PaymentAccountMethod;
use App\Domain\Tenancy\Enums\PaymentAccountType;
use App\Domain\Tenancy\Models\Shop;
use App\Domain\Tenancy\Models\ShopPolicy;

/** A quote as one message of Messenger. Every amount and every account number is written by the server. */
final class QuoteText
{
    /** Messenger takes so many characters in one message. */
    private const LIMIT = 2000;

    /** Longest product name and address, tried in this order until the message fits. The order keeps them whole. */
    private const CUTS = [[191, 1000], [80, 1000], [40, 1000], [40, 200], [28, 200], [16, 120]];

    public function of(Conversation $chat, OrderQuote $quote): string
    {
        $language = ServerTexts::languageOf((int) $chat->tenant_id, (int) $chat->id);
        foreach (self::CUTS as [$name, $address]) {
            $text = implode("\n", $this->lines($chat, $quote, $language, $name, $address));
            if (mb_strlen($text) < self::LIMIT) {
                break;
            }
        }

        return $text;
    }

    /** @return list<string> */
    private function lines(Conversation $chat, OrderQuote $quote, CustomerLanguage $language, int $nameLength, int $addressLength): array
    {
        $facts = $quote->facts;
        $currency = (string) Shop::query()->where('tenant_id', $chat->tenant_id)->whereKey($chat->shop_id)->value('currency');
        $money = static fn (string $amount): string => OrderTexts::money($amount, $currency, $language);
        $amount = static fn (?string $value): string => $value === null ? OrderTexts::get(OrderTexts::NOT_SET, $language) : $money($value);
        $zone = $facts['delivery_zone_name'] === null ? '' : " ({$this->short($facts['delivery_zone_name'], 40)})";

        $lines = [OrderTexts::get($this->followsChange($quote) ? OrderTexts::FACTS_CHANGED : OrderTexts::QUOTE_FIRST_LINE, $language)];
        array_push($lines, ...$this->otherOrder($chat, $facts, $language));
        foreach ($facts['items'] as $item) {
            $lines[] = "{$this->short($item['name'], $nameLength)}: {$item['quantity']} x {$money($item['unit_price'])} = {$money($item['line_total'])}";
        }
        $lines[] = OrderTexts::get(OrderTexts::PRODUCTS, $language).': '.$money($facts['subtotal']);
        $lines[] = OrderTexts::get(OrderTexts::DELIVERY, $language).$zone.': '.$amount($facts['delivery_charge']);
        if ($facts['payment_method'] === 'cod') {
            $lines[] = OrderTexts::get(OrderTexts::COD_FEE, $language).': '.$amount($facts['cod_fee']);
        }
        $lines[] = OrderTexts::get(OrderTexts::TOTAL, $language).': '.$amount($facts['grand_total']);
        $phone = (string) preg_replace('/^\+88(?=01)/', '', $facts['phone']);
        $lines[] = "{$this->short($facts['customer_name'], 60)}, {$phone}, {$this->short($facts['delivery_address'], $addressLength)}";
        array_push($lines, ...$this->payment($chat, $facts, $language, $money));
        $lines[] = OrderTexts::get(OrderTexts::ASK_FOR_YES, $language);

        return $lines;
    }

    /** The quote of the same draft before this one no longer held. */
    private function followsChange(OrderQuote $quote): bool
    {
        $before = OrderQuote::query()->where('conversation_id', $quote->conversation_id)->where('id', '<', $quote->id)
            ->orderByDesc('id')->first();

        return $before?->result === OrderQuote::OUTDATED && $before->draft_version === $quote->draft_version;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    private function otherOrder(Conversation $chat, array $facts, CustomerLanguage $language): array
    {
        if ($facts['replaces_order_id'] !== null) {
            return [OrderTexts::get(OrderTexts::REPLACES, $language, [':order' => (string) $facts['replaces_order_id']])];
        }
        $other = Order::query()->where('tenant_id', $chat->tenant_id)->where('conversation_id', $chat->id)
            ->where('status', '!=', OrderStatus::Cancelled->value)->max('id');

        return $other === null ? [] : [OrderTexts::get(OrderTexts::SECOND_ORDER, $language, [':order' => (string) $other])];
    }

    /**
     * Only with an advance or prepayment: what is asked, and the accounts of the shop.
     *
     * @param  array<string, mixed>  $facts
     * @param  \Closure(string): string  $money
     * @return list<string>
     */
    private function payment(Conversation $chat, array $facts, CustomerLanguage $language, \Closure $money): array
    {
        $isPrepaid = $facts['payment_method'] === 'prepaid';
        if (! $isPrepaid && $facts['advance_amount'] === null) {
            return [];
        }
        $asked = $facts['advance_rule'] === AdvanceRule::Required->value ? OrderTexts::ADVANCE_REQUIRED : OrderTexts::ADVANCE_ASK;
        $first = $isPrepaid ? OrderTexts::get(OrderTexts::PREPAID, $language)
            : OrderTexts::get($asked, $language, [':amount' => $money($facts['advance_amount'])]);

        return [$first, ...$this->accounts($chat, $language)];
    }

    /** @return list<string> */
    private function accounts(Conversation $chat, CustomerLanguage $language): array
    {
        $policy = ShopPolicy::query()->where('tenant_id', $chat->tenant_id)->where('shop_id', $chat->shop_id)->first();
        $lines = array_map(static function (array $account) use ($language): string {
            $method = PaymentAccountMethod::from($account['method']);
            $bangla = ['bkash' => 'বিকাশ', 'nagad' => 'নগদ', 'rocket' => 'রকেট'];
            $latin = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket'];
            $type = ['send_money' => 'Send Money', 'payment' => 'Payment', 'cash_out' => 'Cash Out'][PaymentAccountType::from($account['type'])->value];
            $name = ($language === CustomerLanguage::Bangla ? $bangla : $latin)[$method->value];

            return "{$name} ({$type}): {$account['number']}";
        }, $policy?->payment_accounts ?? []);
        if ($lines === []) {
            return [OrderTexts::get(OrderTexts::HOW_TO_PAY_NOT_SET, $language)];
        }
        $lines[0] = OrderTexts::get(OrderTexts::HOW_TO_PAY, $language).' '.$lines[0];
        $note = trim((string) $policy?->payment_note);

        return $note === '' ? $lines : [...$lines, $note];
    }

    private function short(string $text, int $length): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) <= $length ? $text : mb_substr($text, 0, $length - 1).'…';
    }
}
