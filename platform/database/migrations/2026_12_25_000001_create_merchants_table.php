<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('merchants', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
  Schema::create('merchant_user', function (Blueprint $t) {
   $t->foreignId('merchant_id')->constrained()->cascadeOnDelete();
   $t->foreignId('user_id')->constrained()->cascadeOnDelete();
   $t->string('role')->default('member'); $t->timestamps();
   $t->unique(['merchant_id','user_id']);
  });
  Schema::create('products', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete()->index();
   $t->string('name'); $t->decimal('price',12,2); $t->timestamps();
  });
 }
 public function down(): void { Schema::dropIfExists('products'); Schema::dropIfExists('merchant_user'); Schema::dropIfExists('merchants'); }
};
