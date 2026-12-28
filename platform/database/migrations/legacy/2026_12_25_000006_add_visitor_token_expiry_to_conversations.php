<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('conversations', function (Blueprint $t) {
   $t->timestamp('visitor_token_expires_at')->nullable();
  });
  // Legacy tokens get the same 30-day lifetime from creation, not forever.
  $expr = DB::connection()->getDriverName() === 'mysql'
   ? "DATE_ADD(created_at, INTERVAL 30 DAY)" : "datetime(created_at, '+30 days')";
  DB::table('conversations')->whereNull('visitor_token_expires_at')
   ->update(['visitor_token_expires_at' => DB::raw($expr)]);
 }
 public function down(): void {
  Schema::table('conversations', function (Blueprint $t) {
   $t->dropColumn('visitor_token_expires_at');
  });
 }
};
