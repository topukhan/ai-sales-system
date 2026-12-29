<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** The model asks for a tool. */
final readonly class ToolCall
{
    /**
     * @param  array<array-key, mixed>  $arguments  As the model wrote them: untrusted.
     * @param  ?string  $providerValue  Belongs to the gateway, which gets it back unchanged with the result.
     */
    public function __construct(public string $name, public array $arguments, public ?string $providerValue = null) {}
}
