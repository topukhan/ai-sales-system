<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('channel_id');
            $table->unsignedBigInteger('channel_identity_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('inbox_status', 32)->default('open');
            $table->string('handling_mode', 16)->default('ai');
            $table->string('conversation_mode', 16)->default('browsing');
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->char('visitor_token_hash', 64)->nullable();
            $table->timestamp('visitor_token_expires_at')->nullable();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->timestamp('last_customer_message_at')->nullable();
            // Why the chat waits for a person, when no handoff says so.
            $table->string('waiting_reason', 64)->nullable();
            // Customer messages up to this one are done: answered automatically, or handled by a person.
            $table->unsignedBigInteger('answered_through_message_id')->default(0);
            // An automatic reply is wanted: since when, not before when, and who prepares it right now.
            $table->timestamp('needs_reply_since')->nullable();
            $table->timestamp('reply_due_at')->nullable();
            $table->char('turn_claim', 36)->nullable();
            $table->timestamp('turn_claimed_until')->nullable();
            $table->unsignedSmallInteger('turn_attempts')->default(0);
            // When the scheduler looks after this turn. Null: there is none.
            $table->timestamp('turn_next_check_at')->nullable();
            // The AI cannot answer this chat: since when, why, and how often it failed. The ID names the one notice.
            $table->char('ai_outage_id', 36)->nullable();
            $table->string('ai_outage_reason', 64)->nullable();
            $table->timestamp('ai_outage_since')->nullable();
            $table->unsignedSmallInteger('ai_outage_failures')->default(0);
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_conv_id_tenant');
            $table->index(['tenant_id', 'shop_id', 'handling_mode', 'inbox_status'], 'idx_conv_inbox');
            $table->index('turn_next_check_at', 'idx_conv_turn_check');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_conv_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['channel_id', 'tenant_id'], 'fk_conv_channel_tenant')
                ->references(['id', 'tenant_id'])->on('channels')->restrictOnDelete();
            $table->foreign(['channel_identity_id', 'tenant_id'], 'fk_conv_ci_tenant')
                ->references(['id', 'tenant_id'])->on('channel_identities')->restrictOnDelete();
            $table->foreign(['customer_id', 'tenant_id'], 'fk_conv_customer_tenant')
                ->references(['id', 'tenant_id'])->on('customers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'assigned_user_id'], 'fk_conv_assignee_tenant')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete();
        });

        Schema::create('conversation_slots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('conversation_id');
            $table->string('slot_key', 64);
            $table->json('slot_value')->nullable();
            $table->string('provenance', 32);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'slot_key'], 'uq_cs_conv_key');
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_cs_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->cascadeOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_cs_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('handoff_episodes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('conversation_id');
            $table->char('episode_id', 36);
            $table->string('reason', 128);
            $table->string('triggered_by', 32);
            $table->timestamp('started_at');
            $table->timestamp('timeout_at')->nullable();
            // When the scheduler looks whether an apology is due. Null: there is none to write any more.
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('first_human_reply_at')->nullable();
            $table->timestamp('apology_sent_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'episode_id'], 'uq_he_conv_episode');
            $table->index('next_check_at', 'idx_he_next_check');
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_he_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
            $table->foreign(['shop_id', 'tenant_id'], 'fk_he_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });

        Schema::create('ad_attributions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('conversation_id');
            $table->string('channel_type', 32);
            $table->string('source', 64)->nullable();
            $table->string('campaign_id', 128)->nullable();
            $table->string('ad_id', 128)->nullable();
            $table->json('referral_payload')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();

            $table->index(['tenant_id', 'shop_id', 'conversation_id'], 'idx_aa_lookup');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_aa_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_aa_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_attributions');
        Schema::dropIfExists('handoff_episodes');
        Schema::dropIfExists('conversation_slots');
        Schema::dropIfExists('conversations');
    }
};
