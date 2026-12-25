<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Per-merchant secrets, encrypted at rest with APP_KEY (Laravel Crypt via
// the `encrypted` cast). Platform secrets stay in env; see
// docs/architecture/SECRETS_AND_TENANCY.md.
return new class extends Migration {
 public function up(): void {
  Schema::table('messenger_pages', function (Blueprint $t) {
   $t->text('page_access_token')->nullable(); // ciphertext only
   $t->timestamp('token_updated_at')->nullable();
  });
  Schema::table('merchants', function (Blueprint $t) {
   $t->text('gemini_api_key')->nullable(); // ciphertext only, BYOK
   $t->timestamp('gemini_key_updated_at')->nullable();
  });
 }
 public function down(): void {
  Schema::table('messenger_pages', function (Blueprint $t) {
   $t->dropColumn(['page_access_token', 'token_updated_at']);
  });
  Schema::table('merchants', function (Blueprint $t) {
   $t->dropColumn(['gemini_api_key', 'gemini_key_updated_at']);
  });
 }
};
