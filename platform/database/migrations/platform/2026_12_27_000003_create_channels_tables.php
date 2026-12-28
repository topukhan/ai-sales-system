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
            // What the merchant wants, and what the channel itself says. It works only when both agree.
            $table->string('status', 32)->default('inactive');
            $table->string('connection', 32)->default('unconfirmed');
            $table->string('connection_reason', 64)->nullable();
            $table->string('connection_code', 32)->nullable();
            // Since when the channel sends us its events, and why not.
            $table->timestamp('subscribed_at')->nullable();
            $table->string('subscription_code', 32)->nullable();
            // Only the shop that proved its control can have a page switched on. Entering the ID of somebody else's page takes nothing away.
            $table->string('active_identifier', 191)->nullable()
                ->storedAs("case when status = 'active' and connection <> 'unconfirmed' then external_identifier end");
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_ch_id_tenant');
            $table->unique(['type', 'active_identifier'], 'uq_ch_type_active');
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
            $table->string('kind', 16)->nullable();
            // Binary: the IDs of Meta tell upper and lower case apart.
            $table->string('external_event_id', 191)->collation('utf8mb4_bin');
            $table->string('verification_status', 16);
            $table->string('status', 32)->default('received');
            $table->char('payload_hash', 64);
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->longText('encrypted_content')->nullable();
            // Null again once the content is erased, so the index holds only rows that still have some.
            $table->timestamp('content_stored_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            // When the scheduler looks after this event again. Null: it does not.
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'channel_id', 'external_event_id'], 'uq_we_channel_dedup');
            $table->unique(['tenant_id', 'product_source_id', 'external_event_id'], 'uq_we_source_dedup');
            $table->index(['tenant_id', 'shop_id', 'status'], 'idx_we_tenant_shop_status');
            $table->index('next_attempt_at', 'idx_we_next_attempt');
            $table->index('content_stored_at', 'idx_we_content');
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
