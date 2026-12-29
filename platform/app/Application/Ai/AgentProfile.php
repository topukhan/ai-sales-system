<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Application\Ai\Prompt\SalesPrompt;
use App\Domain\Ai\Contracts\Tool;
use App\Domain\Ai\DTOs\ToolDefinition;

/** A prompt and the tools that go with it. Both are listed by hand in config/assistant.php. */
final readonly class AgentProfile
{
    /** @param  array<string, Tool>  $tools  By their names. */
    private function __construct(public SalesPrompt $prompt, public array $tools) {}

    public static function sales(): self
    {
        $tools = [];
        foreach (config('assistant.profiles.sales.tools') as $class) {
            $tool = app($class);
            $tools[$tool->name()] = $tool;
        }

        return new self(app(SalesPrompt::class), $tools);
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        return array_values(array_map(
            static fn (Tool $tool): ToolDefinition => new ToolDefinition($tool->name(), $tool->description(), $tool->rules()),
            $this->tools,
        ));
    }
}
