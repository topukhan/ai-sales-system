<?php

declare(strict_types=1);

namespace App\Domain\Ai\Services;

/** What no AI may ever do, in any profile, and what it may never say in a call (ADR 0008). */
final class ForbiddenTools
{
    public const NAMES = [
        'approveRefund', 'verifyPayment', 'confirmOrderAsMerchant', 'deleteOrder', 'mutatePolicy', 'mutatePriceOrStock',
        'toggleHandlingModeToAI', 'readSecrets', 'crossShopQuery',
    ];

    /** Compared without case, underscores and hyphens, so that tenantId and tenant_id are the same. */
    private const ARGUMENTS = [
        'tenantid', 'tenant', 'shopid', 'shop', 'conversationid', 'userid', 'customerid', 'price', 'unitprice', 'total',
        'discount', 'paymentverified', 'advancepaid', 'handlingmode',
    ];

    /** @param  array<array-key, mixed>  $arguments */
    public static function hasForbiddenArgument(array $arguments): bool
    {
        $names = array_map(static fn (int|string $key): string => str_replace(['_', '-'], '', strtolower(trim((string) $key))), array_keys($arguments));

        return array_intersect($names, self::ARGUMENTS) !== [];
    }
}
