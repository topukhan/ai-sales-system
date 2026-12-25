<?php
namespace App\Policies;
use App\Models\Conversation;
use App\Models\User;
class ConversationPolicy {
 private function member(User $u, Conversation $c): bool {
  // Tenant context is the server-side current merchant; membership in some
  // other merchant does not grant access through this inbox.
  return $u->currentMerchant()?->id === $c->tenant_id;
 }
 public function viewAny(User $u): bool { return $u->currentMerchant() !== null; }
 public function view(User $u, Conversation $c): bool { return $this->member($u,$c); }
 public function update(User $u, Conversation $c): bool { return $this->member($u,$c); }
}
