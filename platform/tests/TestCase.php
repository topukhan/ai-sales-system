<?php

namespace Tests;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function actingAsMerchant(User $user, Merchant $merchant): static
    {
        return $this->actingAs($user)->withSession(['current_merchant_id' => $merchant->id]);
    }
}
