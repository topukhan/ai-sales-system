<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An amount that nobody set is empty, never 0.00, and a shop says how to pay it. A chat has a draft and priced
 * quotes, and an order keeps the quote and the customer's yes it came from.
 */
return new class extends Migration
{
    private const CHECKS = [
        'ck_ord_total_known' => '(grand_total IS NULL) = (delivery_charge IS NULL OR cod_fee IS NULL)',
        'ck_ord_confirmed_total' => "status <> 'confirmed' OR grand_total IS NOT NULL",
    ];

    /** A confirmed order holds the quote and the whole evidence of the customer's yes. */
    private const YES_CHECK = "status <> 'confirmed' OR (quote_id IS NOT NULL AND customer_confirmed_at IS NOT NULL"
        ." AND COALESCE((customer_yes_source IN ('button', 'message') AND customer_yes_message_id IS NOT NULL)"
        ." OR (customer_yes_source = 'member' AND customer_yes_member_id IS NOT NULL AND customer_yes_note IS NOT NULL), 0) = 1)";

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

    private function chatColumns(Blueprint $table, string $short): void
    {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('shop_id');
        $table->unsignedBigInteger('conversation_id');
        $table->foreign(['shop_id', 'tenant_id'], "fk_{$short}_shop_tenant")
            ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        $table->foreign(['conversation_id', 'tenant_id'], "fk_{$short}_conv_tenant")
            ->references(['id', 'tenant_id'])->on('conversations')->restrictOnDelete();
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

            $table->unique('quote_id', 'uq_ord_quote');
            $table->foreign(['quote_id', 'tenant_id'], 'fk_ord_quote_tenant')
                ->references(['id', 'tenant_id'])->on('order_quotes')->restrictOnDelete();
            $table->foreign(['customer_yes_message_id', 'tenant_id'], 'fk_ord_yes_message_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
            $table->foreign('customer_yes_member_id', 'fk_ord_yes_member_user')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE orders ADD CONSTRAINT ck_ord_confirmed_yes CHECK ('.self::YES_CHECK.')');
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
                'advance_rule', 'advance_amount',
            ]);
        });
        Schema::dropIfExists('order_quotes');
        Schema::dropIfExists('order_drafts');
    }

    /** Fails while an order has an empty amount: there is no honest number to put there. */
    public function down(): void
    {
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
