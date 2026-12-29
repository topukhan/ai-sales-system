<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 191);
            $table->string('slug', 191)->unique('uq_tenants_slug');
            $table->string('status', 32)->default('active');
            // The person and the form that created it: sending the same form again finds this row instead of adding one.
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->uuid('creation_key')->nullable();
            $table->timestamps();

            $table->unique(['created_by_user_id', 'creation_key'], 'uq_tenants_creator_key');
            $table->foreign('created_by_user_id', 'fk_tenants_creator_user')
                ->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('shops', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 191);
            $table->string('slug', 191);
            $table->char('currency', 3)->default('BDT');
            $table->string('locale', 16)->default('bn');
            $table->string('timezone', 64)->default('Asia/Dhaka');
            $table->string('status', 32)->default('active');
            // The last failure of the shop's AI, as a fixed code, until an answer succeeds or the key is changed.
            $table->string('ai_failure_code', 64)->nullable();
            $table->timestamp('ai_failing_since')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_shops_id_tenant');
            $table->unique(['tenant_id', 'slug'], 'uq_shops_tenant_slug');
            $table->foreign('tenant_id', 'fk_shops_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
        });

        Schema::create('tenant_memberships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role', 16);
            $table->string('scope_type', 16);
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id'], 'uq_tm_tenant_user');
            $table->unique(['id', 'tenant_id'], 'uq_tm_id_tenant');
            $table->foreign('tenant_id', 'fk_tm_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('user_id', 'fk_tm_user')
                ->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('membership_shop_scopes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('shop_id');
            $table->timestamps();

            $table->unique(['membership_id', 'shop_id'], 'uq_mss_membership_shop');
            $table->foreign(['membership_id', 'tenant_id'], 'fk_mss_membership_tenant')
                ->references(['id', 'tenant_id'])->on('tenant_memberships')->cascadeOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_mss_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->cascadeOnDelete();
        });

        Schema::create('shop_policies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedInteger('policy_version')->default(1);
            $table->text('refund_policy_text')->nullable();
            $table->unsignedSmallInteger('handoff_timeout_minutes')->nullable();
            $table->boolean('cod_enabled')->default(true);
            // Null in cod_fee, advance_rule and free_delivery_enabled: the merchant has not chosen yet.
            $table->decimal('cod_fee', 12, 2)->nullable();
            // The merchant's choice. Orders read advance_payment_mode, which AdvanceRule derives from it.
            $table->string('advance_rule', 16)->nullable();
            $table->decimal('advance_amount', 12, 2)->nullable();
            $table->string('advance_payment_mode', 16)->default('none');
            $table->boolean('free_delivery_enabled')->nullable();
            $table->decimal('free_delivery_threshold', 12, 2)->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'shop_id'], 'uq_sp_tenant_shop');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_sp_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->cascadeOnDelete();
            // History points to the person, not the membership, so it never blocks member removal.
            $table->foreign('updated_by_user_id', 'fk_sp_updater_user')
                ->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('ai_provider_configs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->string('provider', 32);
            $table->string('model', 100)->nullable();
            $table->text('encrypted_api_key')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('rotated_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'shop_id', 'provider'], 'idx_apc_tenant_shop_provider');
            $table->foreign('tenant_id', 'fk_apc_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_apc_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_provider_configs');
        Schema::dropIfExists('shop_policies');
        Schema::dropIfExists('membership_shop_scopes');
        Schema::dropIfExists('tenant_memberships');
        Schema::dropIfExists('shops');
        Schema::dropIfExists('tenants');
    }
};
