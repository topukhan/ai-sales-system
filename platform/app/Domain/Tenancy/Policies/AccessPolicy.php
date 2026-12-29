<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Policies;

use App\Domain\Tenancy\Authorization\RoleScopeAuthorizer;
use App\Domain\Tenancy\Context\ContextStore;
use App\Domain\Tenancy\Enums\Permission;
use App\Models\User;

final class AccessPolicy
{
    public function __construct(
        private readonly ContextStore $contextStore,
        private readonly RoleScopeAuthorizer $authorizer,
    ) {}

    public function allows(User $user, Permission $action, ?int $shopId = null): bool
    {
        $context = $this->contextStore->tenant();
        if ($context === null || $context->userId !== (int) $user->id) {
            return false;
        }

        return $this->authorizer->allows($context, $action, $shopId);
    }
}
