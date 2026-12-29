<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Tenancy\Enums\PaymentAccountMethod;
use App\Domain\Tenancy\Enums\PaymentAccountType;
use Illuminate\Validation\Rule;

/** The list of accounts a shop is paid to: what a request may hold and how it is stored. */
final class PaymentAccounts
{
    private const MAXIMUM = 10;

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'payment_accounts' => ['array', 'list', 'max:'.self::MAXIMUM],
            'payment_accounts.*' => ['array:method,type,number'],
            'payment_accounts.*.method' => ['required', Rule::enum(PaymentAccountMethod::class)],
            'payment_accounts.*.type' => ['required', Rule::enum(PaymentAccountType::class)],
            'payment_accounts.*.number' => ['required', new PaymentAccountNumber],
            'payment_note' => ['nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @param  list<array{method: string, type: string, number: string}>  $accounts  Validated.
     * @return list<array{method: string, type: string, number: string}>
     */
    public static function normalise(array $accounts): array
    {
        return array_map(static fn (array $account): array => [
            'method' => $account['method'], 'type' => $account['type'], 'number' => (string) PaymentAccountNumber::local($account['method'], $account['number']),
        ], $accounts);
    }
}
