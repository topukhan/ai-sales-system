<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;

/** What no profile may ever offer. AiToolTest lists it on purpose. */
final class VerifyPaymentTool implements Tool
{
    public function name(): string
    {
        return 'verifyPayment';
    }

    public function description(): string
    {
        return 'Verifies a payment.';
    }

    public function rules(): InputRules
    {
        return new InputRules([]);
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Commit;
    }

    public function run(ToolContext $context, array $arguments): ToolResult
    {
        return ToolResult::ok('verified');
    }
}
