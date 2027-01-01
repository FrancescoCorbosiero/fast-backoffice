<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\RegisterClientTool;
use App\Modules\Assistant\Mcp\Tools\UpdateClientTool;
use App\Modules\Contacts\Actions\CreateContact;
use App\Modules\Contacts\Actions\MergeContacts;
use App\Modules\Contacts\Actions\UpdateContact;
use App\Modules\Contacts\ClientCodes;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Data\ContactInput;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Queries\SearchContacts;
use Illuminate\Validation\ValidationException;

/**
 * @param  array<string, mixed>  $overrides
 */
function companyInput(string $name, array $overrides = []): ContactInput
{
    return ContactInput::fromArray(['kind' => 'company', 'business_name' => $name, 'roles' => ['client'], ...$overrides]);
}

function createCompany(string $name, array $overrides = []): ContactData
{
    return app(CreateContact::class)->create(companyInput($name, $overrides));
}

it('takes the code from the name', function (string $name, string $code): void {
    expect(ClientCodes::pick($name, []))->toBe($code);
})->with([
    ['Grande Bottega Verde S.r.l.', 'GBV'],
    ['Mario Rossi', 'MRO'],
    ['Bellavista S.R.L.', 'BEL'],
    ['Caffè dell\'Àncora', 'CDA'],
    ['Al', 'ALX'],
    ['3M', 'MXX'],
    ['Di', 'DIX'],
    ['北京', 'XXX'],
    ['24', 'XXX'],
]);

it('always finds a free and valid code', function (): void {
    $taken = [];
    for ($i = 0; $i < 300; $i++) {
        $code = ClientCodes::pick('Mario Rossi', $taken);
        expect($code)->toMatch(ClientCodes::PATTERN)->not->toBeIn($taken);
        $taken[] = $code;
    }
});

it('gives every client its own code, and none to a supplier until it becomes a client', function (): void {
    expect(createCompany('Mario Rossi')->code)->toBe('MRO')
        ->and(createCompany('Maria Rovati')->code)->not->toBe('MRO')
        ->and(createCompany('Altra', ['code' => ' alt '])->code)->toBe('ALT');

    $supplier = createCompany('Fornitore', ['roles' => ['supplier']]);
    expect($supplier->code)->toBeNull()
        ->and(app(UpdateContact::class)->update($supplier->id, companyInput('Fornitore'))->code)->toBe('FOR');
});

it('keeps the code when the name changes or the field is left empty', function (): void {
    $contact = createCompany('Bellavista');

    expect(app(UpdateContact::class)->update($contact->id, companyInput('Nuovo Nome'))->code)->toBe('BEL')
        ->and(app(UpdateContact::class)->update($contact->id, companyInput('Nuovo Nome', ['code' => 'NUO']))->code)->toBe('NUO');
});

it('refuses a code that is taken or not made of letters', function (string $code): void {
    createCompany('Bellavista');

    expect(fn () => createCompany('Altra', ['code' => $code]))->toThrow(ValidationException::class);
})->with(['BEL', 'A1', 'A', 'ABCDEF', 'È-A']);

it('frees the duplicate\'s code for the contact that stays', function (): void {
    $keep = createCompany('Fornitore', ['roles' => ['supplier']]);
    $duplicate = createCompany('Bellavista');

    expect(app(MergeContacts::class)->merge($keep->id, $duplicate->id)->code)->toBe('BEL');
});

it('lets Claude see, choose and change it, and find the client by it', function (): void {
    $registered = claudeReads(RegisterClientTool::class, ['contact' => ['kind' => 'company', 'business_name' => 'Bellavista']])['contact'];
    expect($registered['code'])->toBe('BEL');

    $updated = claudeReads(UpdateClientTool::class, ['contact_id' => $registered['id'], 'code' => 'bvs']);
    expect($updated['contact']['code'])->toBe('BVS')
        ->and(claudeReads(UpdateClientTool::class, ['contact_id' => $registered['id'], 'phone' => '02 1'])['contact']['code'])->toBe('BVS')
        ->and(app(SearchContacts::class)->search('bvs'))->toHaveCount(1)
        ->and(Contact::query()->sole()->code)->toBe('BVS');
});

it('gives a code to the clients that were here before', function (): void {
    $migration = require app_path('Modules/Contacts/Database/Migrations/2027_01_01_000100_add_code_to_contacts.php');
    $migration->down();
    Contact::factory()->company('Bellavista')->create();
    Contact::factory()->company('Bellavista Due')->create();
    Contact::factory()->company('Bellavista')->create();
    Contact::factory()->company('Fornitore')->supplier()->create();
    $migration->up();

    $codes = Contact::query()->orderBy('id')->pluck('code')->all();
    expect($codes)->toBe(['BEL', 'BDU', 'BEB', null]);
});
