<?php

declare(strict_types=1);

namespace App\Domain\Ai\Services;

final class AiToolAllowlistValidator
{
    /** @var list<string> */
    public const ALLOWED_TOOLS = [
        'searchCatalog',
        'getProductDetails',
        'quoteDeliveryAndTotal',
        'recordOrderDraftSlot',
        'proposeOrder',
        'submitPaymentProof',
        'requestHumanHandoff',
    ];

    /** @var list<string> */
    private const FORBIDDEN_ARGUMENT_KEYS = [
        'tenant_id',
        'shop_id',
        'price',
        'unit_price',
        'discount',
        'payment_verified',
        'advance_paid',
        'handling_mode',
    ];

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{allowed: bool, reason: ?string}
     */
    public function validate(string $toolName, array $arguments): array
    {
        if (! in_array($toolName, self::ALLOWED_TOOLS, true)) {
            return ['allowed' => false, 'reason' => "forbidden_tool:{$toolName}"];
        }

        foreach (array_keys($arguments) as $key) {
            $normalized = strtolower(trim((string) $key));
            if (in_array($normalized, self::FORBIDDEN_ARGUMENT_KEYS, true)) {
                return ['allowed' => false, 'reason' => "forbidden_argument:{$normalized}"];
            }
        }

        return ['allowed' => true, 'reason' => null];
    }
}
