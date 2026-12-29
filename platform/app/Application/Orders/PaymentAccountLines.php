<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Conversations\CustomerLanguage;
use App\Domain\Tenancy\Enums\PaymentAccountMethod;
use App\Domain\Tenancy\Enums\PaymentAccountType;
use App\Domain\Tenancy\Models\ShopPolicy;

/** How to pay, written by the server: one line for each account of the shop, then the shop's note word for word. */
final class PaymentAccountLines
{
    private const BANGLA = ['bkash' => 'বিকাশ', 'nagad' => 'নগদ', 'rocket' => 'রকেট'];

    private const LATIN = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket'];

    private const TYPES = ['send_money' => 'Send Money', 'payment' => 'Payment', 'cash_out' => 'Cash Out'];

    /** @return list<string> Empty when the shop has saved no account. */
    public static function of(?ShopPolicy $policy, CustomerLanguage $language): array
    {
        $lines = array_map(static function (array $account) use ($language): string {
            $method = PaymentAccountMethod::from($account['method'])->value;
            $type = self::TYPES[PaymentAccountType::from($account['type'])->value];
            $name = ($language === CustomerLanguage::Bangla ? self::BANGLA : self::LATIN)[$method];

            return "{$name} ({$type}): {$account['number']}";
        }, $policy?->payment_accounts ?? []);
        if ($lines === []) {
            return [];
        }
        $lines[0] = OrderTexts::get(OrderTexts::HOW_TO_PAY, $language).' '.$lines[0];
        $note = trim((string) $policy?->payment_note);

        return $note === '' ? $lines : [...$lines, $note];
    }
}
