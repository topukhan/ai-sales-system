<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** A function as the model is told about it. */
final readonly class ToolDefinition
{
    public function __construct(public string $name, public string $description, public InputRules $rules) {}
}
