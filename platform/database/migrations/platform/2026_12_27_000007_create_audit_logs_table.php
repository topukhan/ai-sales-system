<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('event', 128);
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'shop_id', 'event', 'created_at'], 'idx_al_tenant_event');
            $table->foreign('tenant_id', 'fk_al_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_al_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });

        // What happens on the server but belongs to no tenant, for its operator. No screen or API shows it.
        Schema::create('system_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('event', 128);
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event', 'created_at'], 'idx_sal_event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_audit_logs');
        Schema::dropIfExists('audit_logs');
    }
};
