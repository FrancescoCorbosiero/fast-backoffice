<?php

declare(strict_types=1);

use App\Modules\Contacts\ClientCodes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table): void {
            $table->string('code', 5)->nullable();
        });

        DB::statement('CREATE UNIQUE INDEX contacts_code_live_unique ON contacts (code) WHERE merged_into_id IS NULL AND code IS NOT NULL');

        // The clients already here get theirs, the oldest first.
        $taken = [];
        $clients = DB::table('contacts')->whereNull('merged_into_id')->whereJsonContains('roles', 'client')->orderBy('id')->pluck('display_name', 'id');

        foreach ($clients as $id => $name) {
            $code = ClientCodes::pick(is_string($name) ? $name : '', $taken);
            DB::table('contacts')->where('id', $id)->update(['code' => $code]);
            $taken[] = $code;
        }
    }

    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('code'));
    }
};
