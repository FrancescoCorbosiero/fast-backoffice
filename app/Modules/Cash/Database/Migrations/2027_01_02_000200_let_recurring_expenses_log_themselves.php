<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A planned cost is paid whether or not anybody says so: it logs itself on
 * its due date, the ones already on a schedule included (design.md §5.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_recurring_expenses', function (Blueprint $table): void {
            $table->boolean('auto_log')->default(true);
            // The occurrence the owner reopened, which the job leaves alone.
            $table->date('held_due_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cash_recurring_expenses', function (Blueprint $table): void {
            $table->dropColumn(['auto_log', 'held_due_on']);
        });
    }
};
