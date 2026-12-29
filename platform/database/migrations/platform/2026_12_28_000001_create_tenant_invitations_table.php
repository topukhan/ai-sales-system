<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_invitations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('email', 255);
            $table->string('role', 16);
            $table->string('scope_type', 16);
            // Checked against the tenant's shops when created and again when accepted.
            $table->json('shop_ids');
            $table->char('token_hash', 64);
            $table->unsignedBigInteger('invited_by_user_id');
            $table->dateTime('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedBigInteger('accepted_by_user_id')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'uq_ti_id_tenant');
            $table->unique(['tenant_id', 'email'], 'uq_ti_tenant_email');
            $table->unique('token_hash', 'uq_ti_token_hash');
            $table->foreign('tenant_id', 'fk_ti_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            // History points to the person, not the membership, so it never blocks member removal.
            $table->foreign('invited_by_user_id', 'fk_ti_inviter_user')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('accepted_by_user_id', 'fk_ti_accepter_user')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_invitations');
    }
};
