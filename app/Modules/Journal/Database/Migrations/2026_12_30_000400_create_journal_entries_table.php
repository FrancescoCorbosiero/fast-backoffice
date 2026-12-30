<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 12);
            $table->date('occurred_on');
            $table->text('text');
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('website_id')->nullable()->constrained('websites')->nullOnDelete();
            $table->timestamps();

            $table->index(['occurred_on', 'id']);
            $table->index('contact_id');
            $table->index('website_id');
        });

        // A monologue is private: with no link it can't show on a client's or a website's page.
        DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_monologue_unlinked CHECK (kind <> 'monologue' OR (contact_id IS NULL AND website_id IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');
    }
};
