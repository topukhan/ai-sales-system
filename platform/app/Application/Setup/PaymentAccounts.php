<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Services\PhoneNormalizer;
use App\Domain\Tenancy\Enums\PaymentAccountMethod;
use App\Domain\Tenancy\Enums\PaymentAccountType;
use Closure;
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
            'payment_accounts.*.number' => ['required', static function (string $attribute, mixed $value, Closure $fail): void {
                if (self::localNumber($value) === null) {
                    $fail('Enter a mobile number, such as 01712345678.');
                }
            }],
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
            'method' => $account['method'], 'type' => $account['type'], 'number' => (string) self::localNumber($account['number']),
        ], $accounts);
    }

    /** A Bangladeshi mobile number as customers write it, 01XXXXXXXXX, or null. */
    private static function localNumber(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        try {
            $number = (new PhoneNormalizer)->normalize($value);
        } catch (OrderDomainException) {
            return null;
        }

        return preg_match('/^\+8801[3-9]\d{8}$/', $number) === 1 ? substr($number, 3) : null;
    }
}
