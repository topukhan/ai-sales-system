<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->string('name', 128);
            $table->decimal('charge', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'shop_id', 'name'], 'uq_dz_tenant_shop_name');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_dz_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('idempotency_key', 128);
            $table->string('status', 16)->default('pending');
            $table->string('payment_status', 32)->default('not_required');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('delivery_charge', 12, 2)->default(0);
            $table->decimal('cod_fee', 12, 2)->default(0);
            $table->decimal('grand_total', 12, 2);
            $table->decimal('advance_paid', 12, 2)->default(0);
            $table->decimal('due_amount', 12, 2);
            $table->decimal('cod_collectible', 12, 2)->default(0);
            $table->string('delivery_zone_name', 128)->nullable();
            $table->string('payment_method', 32);
            $table->string('customer_name', 191);
            $table->string('normalized_phone', 32);
            $table->text('delivery_address');
            $table->boolean('duplicate_phone_warning')->default(false);
            $table->timestamp('customer_confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by_type', 16)->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_ord_id_tenant');
            $table->unique(['tenant_id', 'shop_id', 'conversation_id', 'idempotency_key'], 'uq_ord_idem');
            $table->index(['tenant_id', 'normalized_phone'], 'idx_ord_tenant_phone');
            $table->index(['tenant_id', 'shop_id', 'status'], 'idx_ord_shop_status');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_ord_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_ord_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
            $table->foreign(['customer_id', 'tenant_id'], 'fk_ord_customer_tenant')
                ->references(['id', 'tenant_id'])->on('customers')->restrictOnDelete();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('product_name_snapshot', 191);
            $table->decimal('unit_price', 12, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('line_total', 12, 2);
            $table->timestamps();

            $table->index(['tenant_id', 'order_id'], 'idx_oi_tenant_order');
            $table->foreign(['order_id', 'tenant_id'], 'fk_oi_order_tenant')
                ->references(['id', 'tenant_id'])->on('orders')->restrictOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'fk_oi_product_tenant')
                ->references(['id', 'tenant_id'])->on('products')->restrictOnDelete();
            $table->foreign(['product_variant_id', 'tenant_id'], 'fk_oi_variant_tenant')
                ->references(['id', 'tenant_id'])->on('product_variants')->restrictOnDelete();
        });

        Schema::create('order_payment_submissions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('order_id');
            $table->string('method', 32);
            $table->string('reference', 191)->nullable();
            $table->string('attachment_path', 255)->nullable();
            $table->string('status', 16)->default('submitted');
            $table->decimal('submitted_amount', 12, 2)->nullable();
            $table->unsignedBigInteger('verified_by_user_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'shop_id', 'order_id'], 'idx_ops_lookup');
            $table->foreign(['order_id', 'tenant_id'], 'fk_ops_order_tenant')
                ->references(['id', 'tenant_id'])->on('orders')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_ops_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            // History points to the person, not the membership, so it never blocks member removal.
            $table->foreign('verified_by_user_id', 'fk_ops_verifier_user')
                ->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('channel_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('role', 16);
            $table->mediumText('body');
            // Images, voice notes and so on: type and reference only, never the file.
            $table->json('attachments')->nullable();
            // Milliseconds since 1970 by the clock of the channel. Messages are shown in this order, then by ID.
            $table->unsignedBigInteger('sent_at_ms');
            // Automatic replies answer the customer messages after the first ID, up to and including the second.
            $table->unsignedBigInteger('read_after_message_id')->nullable();
            $table->unsignedBigInteger('read_through_message_id')->nullable();
            $table->string('channel_message_id', 191)->collation('utf8mb4_bin')->nullable();
            $table->string('client_message_id', 191)->nullable();
            // Set on the answer of a person to a question of the AI.
            $table->unsignedBigInteger('answers_question_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_msg_id_tenant');
            $table->unique(['tenant_id', 'channel_id', 'channel_message_id'], 'uq_msg_ch_dedup');
            $table->unique(['conversation_id', 'client_message_id'], 'uq_msg_client_dedup');
            $table->unique('answers_question_id', 'uq_msg_answer');
            $table->index(['tenant_id', 'shop_id', 'conversation_id'], 'idx_msg_lookup');
            $table->index(['conversation_id', 'sent_at_ms', 'id'], 'idx_msg_order');
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_msg_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_msg_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['channel_id', 'tenant_id'], 'fk_msg_channel_tenant')
                ->references(['id', 'tenant_id'])->on('channels')->restrictOnDelete();
            $table->foreign(['order_id', 'tenant_id'], 'fk_msg_order_tenant')
                ->references(['id', 'tenant_id'])->on('orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('order_payment_submissions');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('delivery_zones');
    }
};
