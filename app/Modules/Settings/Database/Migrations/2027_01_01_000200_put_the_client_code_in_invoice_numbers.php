<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * From 2027 invoice numbers carry the client's code (design.md §5.2). A
 * studio that saved its series keeps them, with the new format on the
 * invoices' one; otherwise the new default applies by itself. Documents
 * already issued hold their number as text and don't change.
 */
return new class extends Migration
{
    public function up(): void
    {
        $stored = DB::table('settings')->where('key', 'numbering_series')->value('value');
        $value = is_string($stored) ? json_decode($stored, true) : null;

        if (! is_array($value) || ! is_array($value['series'] ?? null)) {
            return;
        }

        foreach ($value['series'] as $index => $series) {
            if (is_array($series) && ($series['code'] ?? null) === 'invoices') {
                $series['format'] = '{year}/{number:3}-{client}';
                $value['series'][$index] = $series;
            }
        }

        DB::table('settings')->where('key', 'numbering_series')->update(['value' => json_encode($value, JSON_THROW_ON_ERROR)]);
    }

    public function down(): void
    {
        // The format before is not known: Impostazioni › Numerazione sets it.
    }
};
