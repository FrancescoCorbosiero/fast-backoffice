<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Contacts\Actions\UpdateContact;
use App\Modules\Contacts\Data\ContactData;
use App\Modules\Contacts\Data\ContactInput;
use App\Modules\Contacts\Enums\ContactRole;
use App\Modules\Contacts\Queries\FindContact;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class UpdateClientTool extends Tool
{
    protected string $name = 'update_client';

    protected string $title = 'Corregge un cliente';

    protected string $description = 'Cambia i dati di un cliente già presente: solo i campi indicati, una stringa vuota ne svuota uno. Per aggiungergli un sito o un dominio usa register_client, per un repository save_repository.';

    private const array TEXTS = ['code', 'business_name', 'first_name', 'last_name', 'email', 'phone', 'vat_number', 'tax_code', 'sdi_code', 'pec', 'street', 'street_number', 'postcode', 'city', 'province', 'country', 'notes'];

    public function __construct(
        private readonly UpdateContact $update,
        private readonly FindContact $contacts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->description('Id del cliente, da search_contacts.')->required(),
            'kind' => $schema->string()->enum(['company', 'individual'])->description('company: azienda, con business_name. individual: persona, con first_name e last_name.'),
            'code' => $schema->string()->description('Codice cliente nel numero delle fatture (2027/001-ABC), da 2 a 5 lettere. Vale per le fatture future, non si può svuotare.'),
            'business_name' => $schema->string()->description('Ragione sociale.'),
            'first_name' => $schema->string(),
            'last_name' => $schema->string(),
            'email' => $schema->string(),
            'phone' => $schema->string(),
            'vat_number' => $schema->string()->description('Partita IVA.'),
            'tax_code' => $schema->string()->description('Codice fiscale.'),
            'sdi_code' => $schema->string()->description('Codice destinatario SdI, 7 caratteri.'),
            'pec' => $schema->string(),
            'street' => $schema->string()->description('Via o piazza, senza numero civico.'),
            'street_number' => $schema->string(),
            'postcode' => $schema->string()->description('CAP.'),
            'city' => $schema->string(),
            'province' => $schema->string()->description('Sigla, es. MI.'),
            'country' => $schema->string()->description('Codice a due lettere.'),
            'notes' => $schema->string()->description('Sostituisce le note presenti: per aggiungere, riportale e poi aggiungi.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'contact_id' => ['required', 'integer'],
            'kind' => ['nullable', 'in:company,individual'],
            ...array_fill_keys(self::TEXTS, ['nullable', 'string', 'max:2000']),
        ], Rules::MESSAGES);

        $contact = $this->contacts->resolve(Shape::int($input, 'contact_id'))
            ?? throw ValidationException::withMessages(['contact_id' => 'Questo cliente non esiste.']);
        $current = self::fields($contact);
        $new = ContactInput::fromArray([
            ...Changes::merge($current, Rules::withoutBlank($input, ['kind', 'country', 'code'])),
            'roles' => array_map(fn (ContactRole $role): string => $role->value, $contact->roles),
            'vat_country' => $contact->vatNumber->country ?? 'IT',
            'email_consent' => $contact->emailConsent,
        ]);

        // ContactInput drops a number it can't read: here nobody would see it go.
        if (Shape::nullableString($input, 'vat_number') !== null && $new->vatNumber === null) {
            throw ValidationException::withMessages(['vat_number' => 'La partita IVA non è leggibile.']);
        }

        $updated = $this->update->update($contact->id, $new);

        return Response::structured([
            'contact' => Present::contact($updated),
            'changes' => Changes::between($current, self::fields($updated)),
            'missing_for_invoicing' => Present::missingForInvoicing($updated),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(ContactData $contact): array
    {
        return [
            'kind' => $contact->kind->value,
            'code' => $contact->code,
            'business_name' => $contact->businessName,
            'first_name' => $contact->firstName,
            'last_name' => $contact->lastName,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'vat_number' => $contact->vatNumber?->number,
            'tax_code' => $contact->taxCode,
            'sdi_code' => $contact->sdiCode,
            'pec' => $contact->pec,
            ...$contact->address->toArray(),
            'notes' => $contact->notes,
        ];
    }
}
