<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every message to a customer has one row here, and only this row says whether it was sent.
        Schema::create('message_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('message_id');
            $table->unsignedBigInteger('channel_id');
            // Goes to the channel and comes back in its echo. Random, because another installation may use the same page.
            $table->char('reference', 36);
            $table->string('origin', 16);
            $table->string('state', 32)->default('pending');
            $table->string('reason', 64)->nullable();
            // The error number of the channel, for example 190/463.
            $table->string('provider_code', 32)->nullable();
            $table->string('provider_message_id', 191)->collation('utf8mb4_bin')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->char('claim', 36)->nullable();
            $table->timestamp('claimed_at')->nullable();
            // After an attempt that was refused for now: the time of the next one.
            $table->timestamp('not_before')->nullable();
            // When the scheduler looks after this delivery. Null: it does not.
            $table->timestamp('next_check_at')->nullable();
            // Milliseconds since 1970 by the clock of the channel, or ours until the channel tells its own.
            $table->unsignedBigInteger('sent_at_ms')->nullable();
            $table->timestamps();

            $table->unique('message_id', 'uq_md_message');
            $table->unique('reference', 'uq_md_reference');
            $table->unique(['channel_id', 'provider_message_id'], 'uq_md_provider_message');
            $table->index(['conversation_id', 'state', 'id'], 'idx_md_order');
            $table->index('next_check_at', 'idx_md_next_check');
            $table->index(['tenant_id', 'shop_id'], 'idx_md_tenant_shop');
            $table->foreign(['message_id', 'tenant_id'], 'fk_md_message_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_md_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_md_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['channel_id', 'tenant_id'], 'fk_md_channel_tenant')
                ->references(['id', 'tenant_id'])->on('channels')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_deliveries');
    }
};
