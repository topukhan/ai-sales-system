<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Setup\SecretInput;
use App\Application\Setup\ShopActor;
use App\Application\Setup\ShopChannels;
use App\Application\Setup\ShopSetupQuery;
use App\Domain\Channels\Models\Channel;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ChannelController extends Controller
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly ShopChannels $channels,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $actor = $this->authorizedActor();
        $data = $this->validated($request, [
            'type' => ['required', 'in:website,messenger,whatsapp'],
            'name' => ['required', 'string', 'max:191'],
            'external_identifier' => ['required', ...$this->identifierRules((string) $request->string('type'))],
        ]);

        return response()->json(ShopSetupQuery::channel($this->channels->create($actor, $data)), 201);
    }

    public function update(Request $request, int $shop, int $channel): JsonResponse
    {
        $actor = $this->authorizedActor();
        $stored = Channel::query()->where('tenant_id', $actor->tenantId)->where('shop_id', $actor->shopId)->where('id', $channel)->firstOrFail();
        $isUnchanged = $request->input('external_identifier') === $stored->external_identifier;
        $data = $this->validated($request, [
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'external_identifier' => ['sometimes', 'required', ...($isUnchanged ? [] : $this->identifierRules($stored->type))],
            'status' => ['sometimes', 'required', 'in:active,inactive'],
        ]);

        return response()->json(ShopSetupQuery::channel($this->channels->update($actor, $channel, $data)));
    }

    private function authorizedActor(): ShopActor
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$actor->shopId]);

        return $actor;
    }

    /**
     * @param  array<string, list<string>>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        return $request->validate($rules + SecretInput::rules('access_token'), SecretInput::messages('access_token') + [
            'external_identifier.regex' => 'Enter the ID that Meta shows, digits only. It is not the page address or the phone number.',
        ]);
    }

    /** @return list<string> */
    private function identifierRules(string $type): array
    {
        return $type === 'website' ? ['string', 'max:191'] : ['string', 'regex:/^\d{5,32}$/D'];
    }
}
