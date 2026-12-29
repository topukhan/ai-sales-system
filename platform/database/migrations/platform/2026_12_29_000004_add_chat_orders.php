<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An amount that nobody set is empty, never 0.00, and a shop says how to pay it. A chat has a draft and priced
 * quotes, and an order keeps the quote and the customer's yes it came from. The draft takes the place of the slots
 * and the mode of a chat.
 */
return new class extends Migration
{
    private const CHECKS = [
        'ck_ord_total_known' => '(grand_total IS NULL) = (delivery_charge IS NULL OR cod_fee IS NULL)',
        'ck_ord_confirmed_total' => "status <> 'confirmed' OR grand_total IS NOT NULL",
    ];

    /**
     * A confirmed order holds the quote and the whole evidence of the customer's yes. Only one that was confirmed before
     * this was kept is excused; nothing is made up for it.
     */
    private const YES_CHECK = "status <> 'confirmed' OR predates_customer_yes = 1 OR (quote_id IS NOT NULL AND customer_confirmed_at IS NOT NULL"
        ." AND COALESCE((customer_yes_source IN ('button', 'message') AND customer_yes_message_id IS NOT NULL)"
        ." OR (customer_yes_source = 'member' AND customer_yes_member_id IS NOT NULL AND customer_yes_note IS NOT NULL), 0) = 1)";

    private const MEMBER_COLUMNS = [
        'charges_set_by_user_id' => 'fk_ord_charges_member_user',
        'total_told_by_user_id' => 'fk_ord_told_member_user',
        'approved_by_user_id' => 'fk_ord_approver_user',
        'cancelled_by_user_id' => 'fk_ord_canceller_user',
    ];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            foreach (['delivery_charge', 'cod_fee', 'grand_total', 'due_amount', 'cod_collectible'] as $column) {
                $table->decimal($column, 12, 2)->nullable()->change();
            }
        });
        foreach (self::CHECKS as $name => $condition) {
            DB::statement("ALTER TABLE orders ADD CONSTRAINT {$name} CHECK ({$condition})");
        }
        Schema::table('shop_policies', function (Blueprint $table): void {
            // A list of method, type and number.
            $table->json('payment_accounts')->nullable()->after('advance_amount');
            $table->string('payment_note', 300)->nullable()->after('payment_accounts');
            $table->dropColumn('advance_payment_mode');
        });
        $this->createDraftsAndQuotes();
        $this->addEvidenceToOrders();
        $this->addApprovalToOrders();
        $this->addChangeAndCancelToOrders();
        $this->addClaimsOfChats();
        Schema::drop('conversation_slots');
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn('conversation_mode');
        });
    }

    /** A claim can arrive by chat before anyone knows its order, and may carry a picture. */
    private function addClaimsOfChats(): void
    {
        Schema::table('order_payment_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->unsignedBigInteger('conversation_id')->nullable()->after('order_id');
            $table->unsignedBigInteger('message_id')->nullable()->after('conversation_id');
            // The reference without spaces and marks, so that two ways of writing it compare equal.
            $table->string('reference_key', 191)->nullable()->after('reference');
            $table->string('flag', 24)->nullable()->after('status');
            $table->string('image_state', 16)->nullable()->after('attachment_path');
            // Written by the server only; `attachment_path` can come from a request.
            $table->string('image_path', 255)->nullable()->after('image_state');
            $table->unsignedSmallInteger('image_attempts')->default(0)->after('image_path');
            $table->timestamp('image_check_at')->nullable()->after('image_attempts');

            $table->unique('message_id', 'uq_ops_message');
            $table->index(['tenant_id', 'shop_id', 'reference_key'], 'idx_ops_reference');
            $table->index(['image_state', 'image_check_at'], 'idx_ops_image');
            $table->foreign(['conversation_id', 'tenant_id'], 'fk_ops_conv_tenant')
                ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
            $table->foreign(['message_id', 'tenant_id'], 'fk_ops_message_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
        });
    }

    /** Fails while a claim has no order. */
    private function removeClaimsOfChats(): void
    {
        Schema::table('order_payment_submissions', function (Blueprint $table): void {
            $table->dropForeign('fk_ops_conv_tenant');
            $table->dropForeign('fk_ops_message_tenant');
            $table->dropUnique('uq_ops_message');
            $table->dropIndex('idx_ops_reference');
            $table->dropIndex('idx_ops_image');
            $table->dropColumn([
                'conversation_id', 'message_id', 'reference_key', 'flag', 'image_state', 'image_path', 'image_attempts', 'image_check_at',
            ]);
            $table->unsignedBigInteger('order_id')->nullable(false)->change();
        });
    }

    private function createDraftsAndQuotes(): void
    {
        Schema::create('order_drafts', function (Blueprint $table): void {
            $this->chatColumns($table, 'od');
            $table->unsignedInteger('version')->default(0);
            // Product IDs and quantities, never prices.
            $table->json('items')->nullable();
            $table->string('customer_name', 191)->nullable();
            $table->string('normalized_phone', 32)->nullable();
            $table->text('delivery_address')->nullable();
            $table->string('area', 191)->nullable();
            // No foreign key: a delivery area may be removed, and the draft then has none.
            $table->unsignedBigInteger('delivery_zone_id')->nullable();
            $table->string('payment_method', 16)->nullable();
            $table->unsignedBigInteger('replaces_order_id')->nullable();
            $table->timestamps();

            $table->unique('conversation_id', 'uq_od_conversation');
            $table->foreign(['replaces_order_id', 'tenant_id'], 'fk_od_order_tenant')
                ->references(['id', 'tenant_id'])->on('orders')->restrictOnDelete();
        });

        Schema::create('order_quotes', function (Blueprint $table): void {
            $this->chatColumns($table, 'oq');
            $table->unsignedInteger('draft_version');
            // Who asked for it: a turn of the AI, or a member.
            $table->unsignedBigInteger('turn_message_id')->nullable();
            $table->unsignedBigInteger('member_user_id')->nullable();
            // The message it was last sent in.
            $table->unsignedBigInteger('message_id')->nullable();
            // Lines, charges, total, advance, name, phone and address. Never changed.
            $table->json('facts');
            $table->string('result', 16)->default('open');
            $table->string('reason', 64)->nullable();
            $table->timestamp('result_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_oq_id_tenant');
            $table->index(['conversation_id', 'id'], 'idx_oq_conversation');
            $table->foreign('member_user_id', 'fk_oq_member_user')->references('id')->on('users')->restrictOnDelete();
            foreach (['turn_message_id' => 'fk_oq_turn_tenant', 'message_id' => 'fk_oq_message_tenant'] as $column => $name) {
                $table->foreign([$column, 'tenant_id'], $name)->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
            }
        });
    }

    private function chatColumns(Blueprint $table, string $short, bool $cascades = false): void
    {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('shop_id');
        $table->unsignedBigInteger('conversation_id');
        $table->foreign(['shop_id', 'tenant_id'], "fk_{$short}_shop_tenant")
            ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        $table->foreign(['conversation_id', 'tenant_id'], "fk_{$short}_conv_tenant")
            ->references(['id', 'tenant_id'])->on('conversations')->onDelete($cascades ? 'cascade' : 'restrict');
    }

    private function addEvidenceToOrders(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('quote_id')->nullable()->after('customer_id');
            $table->string('customer_yes_source', 8)->nullable()->after('duplicate_phone_warning');
            $table->unsignedBigInteger('customer_yes_message_id')->nullable()->after('customer_yes_source');
            $table->string('customer_yes_note', 500)->nullable()->after('customer_yes_message_id');
            $table->unsignedBigInteger('customer_yes_member_id')->nullable()->after('customer_yes_note');
            $table->string('advance_rule', 16)->nullable()->after('payment_method');
            $table->decimal('advance_amount', 12, 2)->nullable()->after('advance_rule');
            $table->boolean('predates_customer_yes')->default(false)->after('customer_yes_member_id');

            $table->unique('quote_id', 'uq_ord_quote');
            $table->foreign(['quote_id', 'tenant_id'], 'fk_ord_quote_tenant')
                ->references(['id', 'tenant_id'])->on('order_quotes')->restrictOnDelete();
            $table->foreign(['customer_yes_message_id', 'tenant_id'], 'fk_ord_yes_message_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
            $table->foreign('customer_yes_member_id', 'fk_ord_yes_member_user')->references('id')->on('users')->restrictOnDelete();
        });
        DB::table('orders')->where('status', 'confirmed')->update(['predates_customer_yes' => true]);
        DB::statement('ALTER TABLE orders ADD CONSTRAINT ck_ord_confirmed_yes CHECK ('.self::YES_CHECK.')');
    }

    /** The version a member has seen, what was done with it, and the verified amount of each payment. */
    private function addApprovalToOrders(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1)->after('status');
            $table->unsignedBigInteger('charges_set_by_user_id')->nullable()->after('cod_collectible');
            $table->unsignedBigInteger('total_message_id')->nullable()->after('charges_set_by_user_id');
            $table->unsignedBigInteger('total_told_by_user_id')->nullable()->after('total_message_id');
            $table->timestamp('total_told_at')->nullable()->after('total_told_by_user_id');
            $table->string('total_told_note', 500)->nullable()->after('total_told_at');
            $table->unsignedBigInteger('approved_by_user_id')->nullable()->after('total_told_note');
            $table->timestamp('approved_at')->nullable()->after('approved_by_user_id');
            $table->string('approval_note', 500)->nullable()->after('approved_at');
            $table->string('advance_at_approval', 16)->nullable()->after('advance_amount');
            $table->decimal('advance_received_at_approval', 12, 2)->nullable()->after('advance_at_approval');
            $table->string('cancellation_code', 16)->nullable()->after('cancelled_by_type');
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable()->after('cancellation_code');

            $table->foreign(['total_message_id', 'tenant_id'], 'fk_ord_total_message_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
            foreach (self::MEMBER_COLUMNS as $column => $name) {
                $table->foreign($column, $name)->references('id')->on('users')->restrictOnDelete();
            }
        });
        Schema::table('order_payment_submissions', function (Blueprint $table): void {
            $table->decimal('verified_amount', 12, 2)->nullable()->after('submitted_amount');
        });
    }

    /** The order this one replaced, and the customer message with which they asked to cancel. */
    private function addChangeAndCancelToOrders(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('replaces_order_id')->nullable()->after('quote_id');
            $table->unsignedBigInteger('cancel_requested_message_id')->nullable()->after('cancelled_by_user_id');

            $table->foreign(['replaces_order_id', 'tenant_id'], 'fk_ord_replaced_tenant')
                ->references(['id', 'tenant_id'])->on('orders')->restrictOnDelete();
            $table->foreign(['cancel_requested_message_id', 'tenant_id'], 'fk_ord_cancel_message_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
        });
    }

    private function removeChangeAndCancelFromOrders(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign('fk_ord_replaced_tenant');
            $table->dropForeign('fk_ord_cancel_message_tenant');
            $table->dropColumn(['replaces_order_id', 'cancel_requested_message_id']);
        });
    }

    private function removeApprovalFromOrders(): void
    {
        Schema::table('order_payment_submissions', function (Blueprint $table): void {
            $table->dropColumn('verified_amount');
        });
        Schema::table('orders', function (Blueprint $table): void {
            foreach (['fk_ord_total_message_tenant', ...array_values(self::MEMBER_COLUMNS)] as $foreign) {
                $table->dropForeign($foreign);
            }
            $table->dropColumn([
                'version', 'total_message_id', 'total_told_at', 'total_told_note', 'approved_at', 'approval_note',
                'advance_at_approval', 'advance_received_at_approval', 'cancellation_code', ...array_keys(self::MEMBER_COLUMNS),
            ]);
        });
    }

    private function removeDraftsAndQuotes(): void
    {
        DB::statement('ALTER TABLE orders DROP CONSTRAINT ck_ord_confirmed_yes');
        Schema::table('orders', function (Blueprint $table): void {
            foreach (['fk_ord_quote_tenant', 'fk_ord_yes_message_tenant', 'fk_ord_yes_member_user'] as $foreign) {
                $table->dropForeign($foreign);
            }
            $table->dropUnique('uq_ord_quote');
            $table->dropColumn([
                'quote_id', 'customer_yes_source', 'customer_yes_message_id', 'customer_yes_note', 'customer_yes_member_id',
                'advance_rule', 'advance_amount', 'predates_customer_yes',
            ]);
        });
        Schema::dropIfExists('order_quotes');
        Schema::dropIfExists('order_drafts');
    }

    /** The table and the column as they were. What they held is not brought back. */
    private function restoreSlotsAndMode(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->string('conversation_mode', 16)->default('browsing')->after('handling_mode');
        });
        Schema::create('conversation_slots', function (Blueprint $table): void {
            $this->chatColumns($table, 'cs', cascades: true);
            $table->string('slot_key', 64);
            $table->json('slot_value')->nullable();
            $table->string('provenance', 32);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'slot_key'], 'uq_cs_conv_key');
        });
    }

    /** Fails while an order has an empty amount: there is no honest number to put there. */
    public function down(): void
    {
        $this->restoreSlotsAndMode();
        $this->removeClaimsOfChats();
        $this->removeChangeAndCancelFromOrders();
        $this->removeApprovalFromOrders();
        $this->removeDraftsAndQuotes();
        foreach (array_keys(self::CHECKS) as $name) {
            DB::statement("ALTER TABLE orders DROP CONSTRAINT {$name}");
        }
        Schema::table('orders', function (Blueprint $table): void {
            $table->decimal('delivery_charge', 12, 2)->default(0)->change();
            $table->decimal('cod_fee', 12, 2)->default(0)->change();
            $table->decimal('grand_total', 12, 2)->change();
            $table->decimal('due_amount', 12, 2)->change();
            $table->decimal('cod_collectible', 12, 2)->default(0)->change();
        });
        Schema::table('shop_policies', function (Blueprint $table): void {
            $table->string('advance_payment_mode', 16)->default('none')->after('advance_amount');
            $table->dropColumn(['payment_accounts', 'payment_note']);
        });
        DB::table('shop_policies')->where('advance_rule', 'required')->update(['advance_payment_mode' => 'partial']);
    }
};
