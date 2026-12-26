<?php
namespace App\Ai;
use App\Models\Merchant;
/**
 * $history: recent conversation turns, oldest first, each
 * ['role' => 'user'|'model', 'body' => string]. The current customer
 * message is the last user turn. Providers must use it: never re-ask
 * for information the customer already gave.
 * $state: DB-authoritative ConversationState (active order, known
 * slots, pricing policy, handling mode). It outranks history and the
 * model: never contradict it, never invent totals/discounts beyond it.
 */
interface AiProvider {
 public function reply(Merchant $merchant, string $message, array $history = [], array $state = []): string;
}
