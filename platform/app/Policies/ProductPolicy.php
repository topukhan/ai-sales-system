<?php
namespace App\Policies;
use App\Models\Product;
use App\Models\User;
class ProductPolicy {
 private function member(User $u, Product $p): bool { return $u->merchants()->whereKey($p->tenant_id)->exists(); }
 public function viewAny(User $u): bool { return $u->currentMerchant() !== null; }
 public function view(User $u, Product $p): bool { return $this->member($u,$p); }
 public function create(User $u): bool { return $u->currentMerchant() !== null; }
 public function update(User $u, Product $p): bool { return $this->member($u,$p); }
 public function delete(User $u, Product $p): bool { return $this->member($u,$p); }
}
