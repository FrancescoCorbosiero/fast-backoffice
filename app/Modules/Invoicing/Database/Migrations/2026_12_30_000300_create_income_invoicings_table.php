<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('income_invoicings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('movement_id')->unique()->constrained('cash_movements')->cascadeOnDelete();
            $table->string('outcome', 10);
            $table->string('number', 20)->nullable();
            $table->date('issued_on')->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestamps();

            $table->index('number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('income_invoicings');
    }
};
