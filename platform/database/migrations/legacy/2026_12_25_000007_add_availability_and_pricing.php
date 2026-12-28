<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
// Availability (docs/architecture/AVAILABILITY.md) + merchant pricing/COD
// (docs/architecture/PRICING_AND_COD.md). Existing products default to
// status-based in_stock/active; existing orders backfill amount fields
// from total so nothing already stored changes meaning.
return new class extends Migration {
 public function up(): void {
  Schema::table('products', function (Blueprint $t) {
   $t->string('availability_status')->default('in_stock');
   $t->string('availability_source')->default('status');
   $t->integer('stock_count')->nullable();
   $t->boolean('is_active')->default(true);
   $t->timestamp('availability_updated_at')->nullable();
  });
  Schema::table('merchants', function (Blueprint $t) {
   $t->decimal('delivery_charge',12,2)->default(0);
   $t->decimal('free_delivery_threshold',12,2)->nullable();
   $t->boolean('cod_enabled')->default(true);
   $t->decimal('cod_fee',12,2)->default(0);
  });
  Schema::create('delivery_zones', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete();
   $t->string('name'); $t->decimal('charge',12,2); $t->timestamps();
   $t->unique(['id','tenant_id']);
  });
  Schema::table('orders', function (Blueprint $t) {
   $t->decimal('subtotal',12,2)->default(0);
   $t->decimal('discount',12,2)->default(0);
   $t->decimal('delivery_charge',12,2)->default(0);
   $t->decimal('cod_fee',12,2)->default(0);
   $t->decimal('grand_total',12,2)->default(0);
   $t->decimal('advance_paid',12,2)->default(0);
   $t->decimal('due_amount',12,2)->default(0);
   $t->string('delivery_zone_name')->nullable();
   $t->string('payment_method')->nullable();
  });
  DB::statement('UPDATE orders SET subtotal = total, grand_total = total, due_amount = total');
 }
 public function down(): void {
  Schema::table('orders', function (Blueprint $t) {
   $t->dropColumn(['subtotal','discount','delivery_charge','cod_fee','grand_total',
    'advance_paid','due_amount','delivery_zone_name','payment_method']);
  });
  Schema::dropIfExists('delivery_zones');
  Schema::table('merchants', function (Blueprint $t) {
   $t->dropColumn(['delivery_charge','free_delivery_threshold','cod_enabled','cod_fee']);
  });
  Schema::table('products', function (Blueprint $t) {
   $t->dropColumn(['availability_status','availability_source','stock_count',
    'is_active','availability_updated_at']);
  });
 }
};
