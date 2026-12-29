<?php

declare(strict_types=1);

namespace App\Application\Setup;

use App\Domain\Catalog\SearchText;
use App\Domain\Orders\Exceptions\OrderDomainException;
use App\Domain\Orders\Services\PhoneNormalizer;
use App\Domain\Tenancy\Enums\PaymentAccountMethod;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;

/**
 * The number of an account: a Bangladeshi mobile number, 01XXXXXXXXX. A Rocket account may have one more digit
 * after it, 12 in all.
 */
final class PaymentAccountNumber implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $method = Arr::get($this->data, preg_replace('/number$/', 'method', $attribute));
        if (self::local($method, $value) === null) {
            $fail('Enter a mobile number, such as 01712345678. A Rocket number may have one more digit.');
        }
    }

    /** The number as customers write it, or null when it is none. */
    public static function local(mixed $method, mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $number = self::mobile($value);
        if ($number !== null || $method !== PaymentAccountMethod::Rocket->value) {
            return $number;
        }
        if (preg_match('/^(.+?)[\s\-]*(\d)$/D', trim(SearchText::latinDigits($value)), $parts) !== 1) {
            return null;
        }
        $number = self::mobile($parts[1]);

        return $number === null ? null : $number.$parts[2];
    }

    private static function mobile(string $value): ?string
    {
        try {
            $number = (new PhoneNormalizer)->normalize($value);
        } catch (OrderDomainException) {
            return null;
        }

        return preg_match('/^\+8801[3-9]\d{8}$/', $number) === 1 ? substr($number, 3) : null;
    }
}
