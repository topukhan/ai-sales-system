<?php

declare(strict_types=1);

namespace App\Application\Ai;

use App\Domain\Ai\Contracts\AiGatewayContract;

/** The AI providers the application can talk to: the list in config/assistant.php. */
final class AiProviders
{
    /** @return list<array{name: string, label: string, default_model: string}> */
    public function all(): array
    {
        $providers = [];
        foreach (config('assistant.providers') as $name => $provider) {
            $providers[] = ['name' => $name, 'label' => $provider['label'], 'default_model' => $provider['model']];
        }

        return $providers;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys(config('assistant.providers'));
    }

    public function has(string $name): bool
    {
        return in_array($name, $this->names(), true);
    }

    public function gateway(string $name): AiGatewayContract
    {
        return app(config("assistant.providers.{$name}.gateway"));
    }

    public function defaultModel(string $name): string
    {
        return (string) config("assistant.providers.{$name}.model");
    }
}
