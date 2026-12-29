<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('orders', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete();
   $t->unsignedBigInteger('conversation_id');
   $t->string('status')->default('pending');
   $t->string('idempotency_key');
   $t->decimal('total',12,2);
   $t->timestamp('customer_confirmed_at')->nullable();
   $t->timestamps();
   $t->unique(['id','tenant_id']);
   $t->unique(['tenant_id','conversation_id','idempotency_key']);
   $t->foreign(['conversation_id','tenant_id'])->references(['id','tenant_id'])
     ->on('conversations')->cascadeOnDelete();
  });
  Schema::create('order_items', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete();
   $t->unsignedBigInteger('order_id');
   $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
   $t->string('name'); $t->decimal('unit_price',12,2);
   $t->unsignedInteger('quantity'); $t->decimal('line_total',12,2);
   $t->timestamps();
   $t->foreign(['order_id','tenant_id'])->references(['id','tenant_id'])
     ->on('orders')->cascadeOnDelete();
  });
 }
 public function down(): void { Schema::dropIfExists('order_items'); Schema::dropIfExists('orders'); }
};
