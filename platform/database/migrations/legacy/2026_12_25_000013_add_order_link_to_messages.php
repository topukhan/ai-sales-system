<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Order-linked inbox: system-event messages point at the order they
// describe (order_id) and carry structured metadata
// {event, order_id, status, total, ...} so the inbox can render an
// order card/timeline without parsing the human-readable body.
// order_id is a plain FK (nullOnDelete): a composite (order_id,
// tenant_id) FK with SET NULL would try to null tenant_id too.
// Tenant consistency is enforced in code (OrderEventRecorder guard +
// tenant-scoped inbox queries).
return new class extends Migration {
 public function up(): void {
  Schema::table('messages', function (Blueprint $t) {
   $t->unsignedBigInteger('order_id')->nullable();
   $t->json('metadata')->nullable();
   $t->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
   $t->index(['conversation_id', 'order_id'], 'messages_conversation_order_idx');
  });
 }
 public function down(): void {
  Schema::table('messages', function (Blueprint $t) {
   $t->dropForeign(['order_id']);
   $t->dropIndex('messages_conversation_order_idx');
   $t->dropColumn(['order_id', 'metadata']);
  });
 }
};
