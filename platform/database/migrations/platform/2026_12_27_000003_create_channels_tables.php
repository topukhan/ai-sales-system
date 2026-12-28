<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->string('type', 32);
            $table->string('name', 191);
            $table->string('external_identifier', 191);
            $table->text('encrypted_credentials')->nullable();
            $table->json('config_json')->nullable();
            $table->string('status', 32)->default('active');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_ch_id_tenant');
            $table->unique(['type', 'external_identifier'], 'uq_ch_type_ext');
            $table->index(['tenant_id', 'shop_id', 'type'], 'idx_ch_tenant_shop_type');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_ch_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('channel_id')->nullable();
            $table->unsignedBigInteger('product_source_id')->nullable();
            $table->string('event_source', 32);
            $table->string('external_event_id', 191);
            $table->string('verification_status', 16);
            $table->string('status', 32)->default('received');
            $table->char('payload_hash', 64);
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'channel_id', 'external_event_id'], 'uq_we_channel_dedup');
            $table->unique(['tenant_id', 'product_source_id', 'external_event_id'], 'uq_we_source_dedup');
            $table->index(['tenant_id', 'shop_id', 'status'], 'idx_we_tenant_shop_status');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_we_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['channel_id', 'tenant_id'], 'fk_we_channel_tenant')
                ->references(['id', 'tenant_id'])->on('channels')->restrictOnDelete();
            $table->foreign(['product_source_id', 'tenant_id'], 'fk_we_source_tenant')
                ->references(['id', 'tenant_id'])->on('product_sources')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('channels');
    }
};
