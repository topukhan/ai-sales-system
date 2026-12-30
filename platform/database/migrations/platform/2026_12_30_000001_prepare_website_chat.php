<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A website visitor is a customer ID at a channel that ends, so the chat no longer keeps a token of its own. An order
 * can name the message with which the customer agreed to a total that was filled in later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_identities', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->after('link_status');
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('total_agreed_message_id')->nullable()->after('total_message_id');
            $table->foreign(['total_agreed_message_id', 'tenant_id'], 'fk_ord_total_agreed_tenant')
                ->references(['id', 'tenant_id'])->on('messages')->restrictOnDelete();
        });
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn(['visitor_token_hash', 'visitor_token_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->char('visitor_token_hash', 64)->nullable()->after('assigned_user_id');
            $table->timestamp('visitor_token_expires_at')->nullable()->after('visitor_token_hash');
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign('fk_ord_total_agreed_tenant');
            $table->dropColumn('total_agreed_message_id');
        });
        Schema::table('channel_identities', function (Blueprint $table): void {
            $table->dropColumn('expires_at');
        });
    }
};
