<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row for each call of a tool. It holds no text of anybody. */
    public function up(): void
    {
        Schema::create('tool_calls', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            // Null when a person or a schedule called the tool outside a chat.
            $table->unsignedBigInteger('conversation_id')->nullable();
            // The newest customer message of the turn in which the AI called it.
            $table->unsignedBigInteger('turn_message_id')->nullable();
            $table->string('caller', 16);
            $table->string('tool', 64);
            $table->string('code', 32);
            $table->json('product_ids')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'shop_id', 'created_at'], 'idx_tc_shop_created');
            $table->index(['conversation_id', 'turn_message_id'], 'idx_tc_turn');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_tc_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_tc_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_calls');
    }
};
