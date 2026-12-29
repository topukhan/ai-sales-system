<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Ai\Contracts\AiGatewayContract;
use App\Domain\Ai\DTOs\AiAnswer;
use App\Domain\Ai\DTOs\AiRequest;
use Closure;

/**
 * A second provider that exists only in tests. It is added as a new one would be: one class and one line in the list
 * of providers. The script sees every request, and may do something meanwhile, as a person might.
 */
final class ScriptedGateway implements AiGatewayContract
{
    public const NAME = 'scripted';

    /** @var list<AiRequest> */
    public array $requests = [];

    private function __construct(private readonly Closure $script) {}

    /** @param  ?Closure(AiRequest): AiAnswer  $script */
    public static function install(?Closure $script = null): self
    {
        $gateway = new self($script ?? static fn (): AiAnswer => AiAnswer::reply(['topic' => 'other', 'text' => 'An answer of the second provider.']));
        app()->instance(self::class, $gateway);
        config()->set('assistant.providers.'.self::NAME, ['gateway' => self::class, 'label' => 'Scripted', 'model' => 'scripted-1']);

        return $gateway;
    }

    public function answer(AiRequest $request): AiAnswer
    {
        $this->requests[] = $request;

        return ($this->script)($request);
    }
}
