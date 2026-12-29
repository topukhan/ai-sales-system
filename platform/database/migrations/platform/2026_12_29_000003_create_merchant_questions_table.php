<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A question the AI could not answer. messages.answers_question_id points at it, once for each question. */
    public function up(): void
    {
        Schema::create('merchant_questions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('conversation_id');
            // The customer message that raised it.
            $table->unsignedBigInteger('message_id');
            $table->string('question', 500);
            $table->string('state', 16)->default('open');
            // The reply that told the customer the shop will answer.
            $table->unsignedBigInteger('notice_message_id')->nullable();
            // Why an answer given now would not be sent: the chat was closed or taken over meanwhile.
            $table->string('interrupted_by', 32)->nullable();
            $table->text('answer')->nullable();
            $table->unsignedBigInteger('answered_by_user_id')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->string('not_sent_reason', 64)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'shop_id', 'state'], 'idx_mq_shop_state');
            $table->index(['conversation_id', 'state'], 'idx_mq_conv_state');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_mq_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_mq_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
            $table->foreign(['message_id', 'tenant_id'], 'fk_mq_message_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
            $table->foreign(['notice_message_id', 'tenant_id'], 'fk_mq_notice_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
            $table->foreign('answered_by_user_id', 'fk_mq_answerer_user')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_questions');
    }
};
