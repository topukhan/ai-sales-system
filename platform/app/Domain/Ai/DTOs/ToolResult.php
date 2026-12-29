<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/** What goes back to the model about one call. */
final readonly class ToolResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $productIds  For the record of the call.
     */
    private function __construct(public bool $ok, public string $code, public array $data = [], public array $productIds = []) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $productIds
     */
    public static function ok(string $code, array $data = [], array $productIds = []): self
    {
        return new self(true, $code, $data, $productIds);
    }

    public static function refused(string $code): self
    {
        return new self(false, $code);
    }
}
