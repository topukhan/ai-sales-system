<?php

declare(strict_types=1);

namespace App\Infrastructure\Ai;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiCredentials;
use App\Domain\Ai\DTOs\AiGenerationRequest;
use App\Domain\Ai\DTOs\AiGenerationResponse;

final class FakeAiGateway implements AiGatewayContract
{
    public function generate(AiGenerationRequest $request, ?AiCredentials $credentials = null): AiGenerationResponse
    {
        $msg = mb_strtolower($request->customerMessage);

        if (str_contains($msg, 'refund') || str_contains($msg, 'return')) {
            if ($request->refundPolicyText !== null && trim($request->refundPolicyText) !== '') {
                return new AiGenerationResponse(
                    replyText: "Our shop policy (v{$request->policyVersion}): {$request->refundPolicyText}",
                    intent: 'policy_info',
                );
            }

            return new AiGenerationResponse(
                replyText: null,
                intent: 'policy_missing',
                handoffRequested: true,
                handoffReason: 'policy_missing',
            );
        }

        foreach ($request->catalogSnapshot as $item) {
            $name = mb_strtolower((string) ($item['name'] ?? ''));
            if ($name !== '' && str_contains($msg, $name)) {
                $status = (string) ($item['availability_status'] ?? 'out_of_stock');
                $price = (string) ($item['price'] ?? '');
                if ($status === 'out_of_stock') {
                    return new AiGenerationResponse(
                        replyText: "{$item['name']} is currently out of stock.",
                        intent: 'catalog_info',
                    );
                }

                return new AiGenerationResponse(
                    replyText: "{$item['name']} costs {$price} BDT and is available ({$status}).",
                    intent: 'catalog_info',
                );
            }
        }

        return new AiGenerationResponse(
            replyText: null,
            intent: 'unknown',
            handoffRequested: true,
            handoffReason: 'unknown_query',
        );
    }
}
