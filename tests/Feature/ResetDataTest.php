<?php

declare(strict_types=1);

use App\Console\Commands\ResetData;
use App\Models\User;
use App\Modules\Cash\Database\Seeders\CashCategoriesSeeder;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Websites\Models\Website;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('puts every table in exactly one list', function (): void {
    $listed = [...ResetData::KEPT, ...ResetData::EMPTIED];
    sort($listed);
    $tables = Schema::getTableListing('public', schemaQualified: false);
    sort($tables);

    expect($listed)->toBe($tables);
});

it('only shows what would go when no copy is named', function (): void {
    Contact::factory()->create();

    $this->artisan('data:reset')->expectsOutputToContain('contacts')->assertSuccessful();

    expect(Contact::query()->count())->toBe(1);
});

it('empties the work data and keeps access, settings and categories', function (): void {
    $this->seed(CashCategoriesSeeder::class);
    $owner = User::factory()->create();
    DB::table('settings')->insert(['key' => 'probe', 'value' => '{}', 'updated_at' => now()]);
    $website = Website::factory()->create(['contact_id' => Contact::factory()->create()->id]);
    DB::table('audit_entries')->insert(['actor_id' => $owner->id, 'action' => 'probe.done', 'created_at' => now()]);
    $categories = DB::table('cash_categories')->count();

    $this->artisan('data:reset', ['--copy' => 'backups/x.dump'])->assertSuccessful();

    foreach (ResetData::EMPTIED as $table) {
        expect(DB::table($table)->count())->toBe(0, $table);
    }
    expect($owner->fresh())->not->toBeNull()
        ->and(DB::table('settings')->where('key', 'probe')->exists())->toBeTrue()
        ->and(DB::table('cash_categories')->count())->toBe($categories)
        // Ids go on: checkouts and files from before are named after them.
        ->and(Website::factory()->create(['contact_id' => Contact::factory()->create()->id])->id)->toBeGreaterThan($website->id);
});

it('refuses with a fiscal document, copy or not', function (): void {
    $contact = Contact::factory()->create();
    $invoice = Invoice::factory()->create(['contact_id' => $contact->id]);
    DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'issued']);

    $this->artisan('data:reset')->assertFailed();
    $this->artisan('data:reset', ['--copy' => 'backups/x.dump'])->expectsOutputToContain('kept by law')->assertFailed();

    expect(Contact::query()->count())->toBe(1);
});

it('is not a tool for Claude', function (): void {
    foreach (glob(app_path('Modules/Assistant/Mcp/{,Tools/}*.php'), GLOB_BRACE) ?: [] as $file) {
        expect((string) file_get_contents($file))->not->toContain('data:reset')->not->toContain('ResetData');
    }
});
