<?php
namespace App\Policies;
use App\Models\Order;
use App\Models\User;
class OrderPolicy {
 private function member(User $u, Order $o): bool {
  return $u->currentMerchant()?->id === $o->tenant_id;
 }
 public function viewAny(User $u): bool { return $u->currentMerchant() !== null; }
 public function view(User $u, Order $o): bool { return $this->member($u,$o); }
 public function update(User $u, Order $o): bool { return $this->member($u,$o); }
}
