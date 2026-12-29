<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The last sign of life of the scheduler and of the workers. One row for each, however many there are. */
    public function up(): void
    {
        Schema::create('server_heartbeats', function (Blueprint $table): void {
            $table->string('name', 32)->primary();
            $table->timestamp('seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_heartbeats');
    }
};
