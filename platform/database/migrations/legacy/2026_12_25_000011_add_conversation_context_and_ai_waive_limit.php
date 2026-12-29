<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Conversation context engineering: who handles the conversation (AI or
// human), slots the customer already gave (never re-ask), and a pending
// action awaiting explicit confirmation (e.g. cancel). Merchant sets how
// much the AI may waive on its own (delivery/discount); 0 = never.
return new class extends Migration {
 public function up(): void {
  Schema::table('conversations', function (Blueprint $t) {
   $t->string('handling_mode')->default('ai');
   $t->json('context_slots')->nullable();
   $t->json('pending_action')->nullable();
  });
  Schema::table('merchants', function (Blueprint $t) {
   $t->decimal('ai_waive_limit', 12, 2)->default(0);
  });
 }
 public function down(): void {
  Schema::table('conversations', function (Blueprint $t) {
   $t->dropColumn(['handling_mode', 'context_slots', 'pending_action']);
  });
  Schema::table('merchants', function (Blueprint $t) {
   $t->dropColumn('ai_waive_limit');
  });
 }
};
