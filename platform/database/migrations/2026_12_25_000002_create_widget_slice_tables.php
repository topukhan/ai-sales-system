<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('widgets', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete()->index();
   $t->string('public_id')->unique(); $t->json('allowed_origins'); $t->timestamps();
   $t->unique(['id','tenant_id']);
  });
  Schema::create('conversations', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete()->index();
   $t->unsignedBigInteger('widget_id'); $t->string('visitor_token_hash')->index();
   $t->string('status')->default('open'); $t->timestamps();
   $t->unique(['id','tenant_id']);
   $t->foreign(['widget_id','tenant_id'])->references(['id','tenant_id'])->on('widgets')->cascadeOnDelete();
  });
  Schema::create('messages', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->constrained('merchants')->cascadeOnDelete()->index();
   $t->unsignedBigInteger('conversation_id'); $t->string('role'); $t->text('body');
   $t->string('client_message_id')->nullable(); $t->timestamps();
   $t->unique(['conversation_id','client_message_id']);
   $t->foreign(['conversation_id','tenant_id'])->references(['id','tenant_id'])->on('conversations')->cascadeOnDelete();
  });
  Schema::create('audit_logs', function (Blueprint $t) {
   $t->id(); $t->foreignId('tenant_id')->nullable()->constrained('merchants')->nullOnDelete()->index();
   $t->string('event'); $t->string('subject_type')->nullable(); $t->unsignedBigInteger('subject_id')->nullable();
   $t->json('metadata')->nullable(); $t->timestamps();
  });
 }
 public function down(): void {
  Schema::dropIfExists('audit_logs'); Schema::dropIfExists('messages');
  Schema::dropIfExists('conversations'); Schema::dropIfExists('widgets');
 }
};
