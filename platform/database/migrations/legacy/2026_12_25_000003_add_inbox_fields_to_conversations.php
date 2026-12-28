<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('conversations', function (Blueprint $t) {
   $t->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
   $t->unsignedBigInteger('last_read_message_id')->nullable();
  });
 }
 public function down(): void {
  Schema::table('conversations', function (Blueprint $t) {
   $t->dropConstrainedForeignId('assigned_user_id');
   $t->dropColumn('last_read_message_id');
  });
 }
};
