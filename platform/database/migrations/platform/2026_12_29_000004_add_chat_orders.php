<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An amount that nobody set is empty, never 0.00, and a shop says how to pay it. */
return new class extends Migration
{
    private const CHECKS = [
        'ck_ord_total_known' => '(grand_total IS NULL) = (delivery_charge IS NULL OR cod_fee IS NULL)',
        'ck_ord_confirmed_total' => "status <> 'confirmed' OR grand_total IS NOT NULL",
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
    }

    /** Fails while an order has an empty amount: there is no honest number to put there. */
    public function down(): void
    {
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
