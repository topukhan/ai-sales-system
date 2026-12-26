<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Customer delivery details captured from conversation (Messenger order
// capture). Nullable: widget-proposed orders may not carry them.
return new class extends Migration {
 public function up(): void {
  Schema::table('orders', function (Blueprint $t) {
   $t->string('customer_name')->nullable();
   $t->string('customer_phone', 20)->nullable();
   $t->text('delivery_address')->nullable();
  });
 }
 public function down(): void {
  Schema::table('orders', function (Blueprint $t) {
   $t->dropColumn(['customer_name', 'customer_phone', 'delivery_address']);
  });
 }
};
