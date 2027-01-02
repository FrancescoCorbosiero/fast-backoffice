<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's own life beside the business, on the same accounts (design.md
 * §5.4). Nothing already recorded is personal until somebody says so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->boolean('is_personal')->default(false);
        });
        Schema::table('cash_recurring_expenses', function (Blueprint $table): void {
            $table->boolean('is_personal')->default(false);
        });
        DB::statement('alter table cash_movements add constraint cash_movements_personal_is_not_business check (not (is_personal and is_taxable))');
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->dropColumn('is_personal');
        });
        Schema::table('cash_recurring_expenses', function (Blueprint $table): void {
            $table->dropColumn('is_personal');
        });
    }
};
