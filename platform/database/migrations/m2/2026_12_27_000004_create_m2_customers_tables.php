<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('normalized_phone', 32)->nullable();
            $table->string('display_name', 191)->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_cust_id_tenant');
            // Non-unique by design (P05): duplicate phone triggers warning, never rejection.
            $table->index(['tenant_id', 'normalized_phone'], 'idx_cust_tenant_phone');
            $table->foreign('tenant_id', 'fk_cust_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
        });

        Schema::create('channel_identities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('channel_id');
            $table->string('external_user_id', 191);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('link_status', 16)->default('unlinked');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_ci_id_tenant');
            $table->unique(['tenant_id', 'channel_id', 'external_user_id'], 'uq_ci_tenant_ch_ext');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_ci_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['channel_id', 'tenant_id'], 'fk_ci_channel_tenant')
                ->references(['id', 'tenant_id'])->on('channels')->restrictOnDelete();
            $table->foreign(['customer_id', 'tenant_id'], 'fk_ci_customer_tenant')
                ->references(['id', 'tenant_id'])->on('customers')->restrictOnDelete();
        });

        Schema::create('identity_link_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('channel_identity_id');
            $table->unsignedBigInteger('customer_id');
            $table->string('verification_method', 64);
            $table->unsignedBigInteger('linked_by_user_id')->nullable();
            $table->timestamp('linked_at');
            $table->timestamps();

            $table->index(['tenant_id', 'channel_identity_id'], 'idx_ile_tenant_ci');
            $table->foreign(['channel_identity_id', 'tenant_id'], 'fk_ile_ci_tenant')
                ->references(['id', 'tenant_id'])->on('channel_identities')->restrictOnDelete();
            $table->foreign(['customer_id', 'tenant_id'], 'fk_ile_customer_tenant')
                ->references(['id', 'tenant_id'])->on('customers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'linked_by_user_id'], 'fk_ile_linker_tenant')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_link_events');
        Schema::dropIfExists('channel_identities');
        Schema::dropIfExists('customers');
    }
};
