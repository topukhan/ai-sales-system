<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('messenger_pages', function (Blueprint $t) {
   $t->id();
   $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete();
   // Public Page identifier only; app secret/page token stay in env.
   $t->string('page_id', 64)->unique();
   $t->boolean('is_active')->default(true);
   $t->timestamps();
   $t->unique(['id', 'tenant_id']);
   $t->index(['tenant_id', 'is_active']);
  });
  Schema::table('conversations', function (Blueprint $t) {
   $t->string('channel', 32)->default('website')->index();
   $t->unsignedBigInteger('messenger_page_id')->nullable();
   $t->string('channel_customer_id', 128)->nullable(); // PSID, hidden in model
   $t->timestamp('last_customer_message_at')->nullable();
   $t->index(['tenant_id', 'channel', 'messenger_page_id', 'channel_customer_id', 'status'],
    'conversations_channel_customer_idx');
   $t->foreign(['messenger_page_id', 'tenant_id'])
    ->references(['id', 'tenant_id'])->on('messenger_pages')->cascadeOnDelete();
  });
  // Messenger conversations have no widget/visitor token.
  Schema::table('conversations', function (Blueprint $t) {
   $t->unsignedBigInteger('widget_id')->nullable()->change();
   $t->string('visitor_token_hash')->nullable()->change();
  });
  Schema::table('messages', function (Blueprint $t) {
   $t->string('channel', 32)->default('website');
   $t->string('channel_message_id', 191)->nullable(); // Messenger mid
   $t->string('delivery_status', 32)->nullable(); // pending|sent|failed
   $t->unique(['tenant_id', 'channel', 'channel_message_id'],
    'messages_channel_mid_unique');
  });
 }
 public function down(): void {
  Schema::table('messages', function (Blueprint $t) {
   $t->dropUnique('messages_channel_mid_unique');
   $t->dropColumn(['channel', 'channel_message_id', 'delivery_status']);
  });
  Schema::table('conversations', function (Blueprint $t) {
   $t->dropForeign(['messenger_page_id', 'tenant_id']);
   $t->dropIndex('conversations_channel_customer_idx');
   $t->dropColumn(['channel', 'messenger_page_id', 'channel_customer_id',
    'last_customer_message_at']);
  });
  Schema::dropIfExists('messenger_pages');
  // widget_id/visitor_token_hash stay nullable on rollback: restoring NOT NULL
  // would fail if Messenger rows exist and is not needed by website code.
 }
};
