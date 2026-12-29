<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_sources', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->string('name', 191);
            $table->string('authority_mode', 32)->default('internal');
            $table->string('base_url', 255)->nullable();
            $table->text('encrypted_api_token')->nullable();
            $table->text('encrypted_webhook_secret')->nullable();
            $table->string('status', 32)->default('active');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_ps_id_tenant');
            $table->index(['tenant_id', 'shop_id', 'authority_mode'], 'idx_ps_tenant_shop_mode');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_ps_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_source_id')->nullable();
            $table->string('external_product_id', 191)->nullable();
            $table->string('sku', 128)->nullable();
            // Codes and searches are compared in these, byte by byte, so that both databases agree.
            $table->string('sku_key', 255)->nullable()->collation('utf8mb4_bin');
            $table->text('search_code')->nullable()->collation('utf8mb4_bin');
            $table->string('name', 191);
            $table->text('search_name')->nullable()->collation('utf8mb4_bin');
            $table->text('description')->nullable();
            $table->text('search_description')->nullable()->collation('utf8mb4_bin');
            $table->decimal('price', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_prod_id_tenant');
            $table->unique(['tenant_id', 'shop_id', 'product_source_id', 'external_product_id'], 'uq_prod_ext_id');
            $table->unique(['tenant_id', 'shop_id', 'sku_key'], 'uq_prod_code');
            $table->index(['tenant_id', 'shop_id', 'is_active'], 'idx_prod_tenant_shop_active');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_prod_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['product_source_id', 'tenant_id'], 'fk_prod_source_tenant')
                ->references(['id', 'tenant_id'])->on('product_sources')->restrictOnDelete();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_id');
            $table->string('external_variant_id', 191)->nullable();
            $table->string('sku', 128)->nullable();
            $table->string('name', 191);
            $table->decimal('price', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_pv_id_tenant');
            $table->index(['tenant_id', 'shop_id', 'product_id'], 'idx_pv_tenant_shop_prod');
            $table->foreign(['product_id', 'tenant_id'], 'fk_pv_product_tenant')
                ->references(['id', 'tenant_id'])->on('products')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_pv_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('availability_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('source_type', 16)->default('status');
            $table->string('status', 32)->default('in_stock');
            $table->unsignedInteger('stock_count')->nullable();
            $table->unsignedBigInteger('last_source_version')->nullable();
            $table->timestamp('last_source_occurred_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'shop_id', 'product_id', 'product_variant_id'], 'idx_ar_lookup');
            $table->foreign(['product_id', 'tenant_id'], 'fk_ar_product_tenant')
                ->references(['id', 'tenant_id'])->on('products')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_ar_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['product_variant_id', 'tenant_id'], 'fk_ar_variant_tenant')
                ->references(['id', 'tenant_id'])->on('product_variants')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('availability_records');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
        Schema::dropIfExists('product_sources');
    }
};
