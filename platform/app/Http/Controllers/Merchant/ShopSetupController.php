<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Ai\AiProviders;
use App\Application\Setup\AiKey;
use App\Application\Setup\MoneyAmount;
use App\Application\Setup\PaymentAccounts;
use App\Application\Setup\SecretInput;
use App\Application\Setup\ShopActor;
use App\Application\Setup\ShopPolicySettings;
use App\Application\Setup\ShopSetupQuery;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\AdvanceRule;
use App\Domain\Tenancy\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The setup page of one shop, its policy and its AI key. */
final class ShopSetupController extends Controller
{
    public function __construct(private readonly ContextStore $contextStore) {}

    public function show(Request $request, ShopSetupQuery $setup): JsonResponse
    {
        Gate::authorize(Permission::ManageShop->value, [$this->contextStore->requireShop()->shopId]);

        return response()->json($setup->for($request->attributes->get('active_shop')));
    }

    public function updatePolicy(Request $request, ShopPolicySettings $settings): JsonResponse
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageShopPoliciesAndPricing->value, [$actor->shopId]);

        $data = $request->validate([
            'refund_policy_text' => ['nullable', 'string', 'max:5000'],
            'handoff_timeout_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'cod_enabled' => ['boolean'],
            'cod_fee' => ['nullable', new MoneyAmount],
            // An amount only counts together with the choice it belongs to.
            'free_delivery_enabled' => ['boolean'],
            'free_delivery_threshold' => ['exclude_unless:free_delivery_enabled,true', 'required', new MoneyAmount(mayBeZero: false)],
            'advance_rule' => [Rule::enum(AdvanceRule::class)],
            'advance_amount' => ['exclude_unless:advance_rule,ask,required', 'required', new MoneyAmount(mayBeZero: false)],
        ] + PaymentAccounts::rules(), [
            'free_delivery_threshold.required' => 'Enter the order total from which delivery is free.',
            'advance_amount.required' => 'Enter the advance amount.',
        ]);

        return response()->json($settings->update($actor, $data));
    }

    public function updateAiKey(Request $request, AiKey $aiKey, AiProviders $providers): JsonResponse
    {
        $actor = ShopActor::inShop($this->contextStore);
        Gate::authorize(Permission::ManageSecretsAndChannels->value, [$actor->shopId]);

        $data = $request->validate([
            'provider' => ['required', Rule::in($providers->names())],
            // Sent to the provider as part of the address. An empty field means the default model.
            'model' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/D'],
        ] + SecretInput::rules('api_key'), ['model.regex' => 'Copy the model name as your provider writes it.'] + SecretInput::messages('api_key'));
        $aiKey->update($actor, $data);

        return response()->json($aiKey->preview($actor->tenantId, $actor->shopId, $data['provider']));
    }
}
