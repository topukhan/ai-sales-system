<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Uploaded product files that are not finished yet. The scheduler erases them after a day. */
    public function up(): void
    {
        Schema::create('catalog_imports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shop_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->longText('headers');
            $table->longText('rows');
            $table->longText('columns')->nullable();
            $table->longText('plan')->nullable();
            $table->string('revision', 36)->nullable();
            $table->longText('result')->nullable();
            $table->timestamps();

            $table->index('created_at', 'idx_cimp_created');
            $table->foreign(['shop_id', 'tenant_id'], 'fk_cimp_shop_tenant')
                ->references(['id', 'tenant_id'])->on('shops')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_imports');
    }
};
