<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Optional merchant-written product description. CSV import can fill it and
// the AI may answer from it; it never affects price or availability.
return new class extends Migration {
 public function up(): void {
  Schema::table('products', function (Blueprint $t) {
   $t->text('description')->nullable();
  });
 }
 public function down(): void {
  Schema::table('products', function (Blueprint $t) {
   $t->dropColumn('description');
  });
 }
};
