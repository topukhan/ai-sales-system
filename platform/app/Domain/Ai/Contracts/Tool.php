<?php

declare(strict_types=1);

namespace App\Domain\Ai\Contracts;

use App\Domain\Ai\DTOs\InputRules;
use App\Domain\Ai\DTOs\ToolContext;
use App\Domain\Ai\DTOs\ToolResult;
use App\Domain\Ai\Enums\ToolRisk;

/**
 * Plain code that does one thing for the AI, a person or a schedule. It takes tenant, shop and chat from the context,
 * never from the arguments. ToolRunner checks the arguments against the rules before `run`.
 */
interface Tool
{
    public function name(): string;

    public function description(): string;

    public function rules(): InputRules;

    public function risk(): ToolRisk;

    /** @param  array<string, mixed>  $arguments */
    public function run(ToolContext $context, array $arguments): ToolResult;
}
