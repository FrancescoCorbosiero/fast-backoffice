<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Cash\Actions\CreateCategory;
use App\Modules\Cash\Actions\RecordMovement;
use App\Modules\Cash\Actions\UpdateMovement;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Data\MovementInput;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Invoicing\Enums\DocumentType;
use App\Modules\Invoicing\Queries\Invoices;
use App\Modules\Invoicing\Queries\PendingInvoices;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveIncomeTool extends SaveMovementTool
{
    protected string $name = 'save_income';

    protected string $title = 'Registra o corregge una entrata';

    protected string $description = 'Registra in cassa una entrata senza fattura nel gestionale, oppure ne corregge una se passi income_id: cambiano solo i campi indicati. Se la fattura c\'è, usa record_payment, altrimenti resta da incassare. Non emette documenti: invoice nella risposta dice entro quando va emessa la fattura sul portale. Prima di creare proponi anche: cliente, categoria (suggeriscine una) e note.';

    public function __construct(
        ConnectionInterface $db,
        RecordMovement $record,
        UpdateMovement $update,
        CreateCategory $createCategory,
        Movements $movements,
        Accounts $accounts,
        Categories $categories,
        FindContact $contacts,
        private readonly Invoices $invoices,
        private readonly PendingInvoices $pending,
    ) {
        parent::__construct($db, $record, $update, $createCategory, $movements, $accounts, $categories, $contacts);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'income_id' => $schema->integer()->description('Solo per correggere una entrata esistente, da list_income.'),
            'description' => $schema->string()->description('Es. "Canone gennaio". Obbligatoria per una nuova entrata.'),
            'amount' => $schema->string()->description('In euro, sempre positivo, es. "49.90". Obbligatorio per una nuova entrata.'),
            'occurred_on' => $schema->string()->description('Giorno in cui è arrivato il denaro, YYYY-MM-DD. Obbligatorio per una nuova entrata.'),
            'account_id' => $schema->integer()->description('Conto su cui è arrivato, da list_accounts. Obbligatorio per una nuova entrata.'),
            'category_id' => $schema->integer()->description('Categoria di entrata, da list_accounts. 0 per toglierla.'),
            'new_category' => $schema->string()->description('Nome di una categoria da creare, se nessuna di quelle presenti va bene. In alternativa a category_id.'),
            'contact_id' => $schema->integer()->description('Cliente o altro contatto, da search_contacts. 0 per toglierlo.'),
            'notes' => $schema->string(),
            'counts_as_revenue' => $schema->boolean()->description('true se assente. false per prestiti, rimborsi o versamenti propri: entra nel saldo ma non nei ricavi.'),
            'is_personal' => $schema->boolean()->description('true per denaro personale del titolare, estraneo all\'attività: non conta nei ricavi e non chiede fattura. false se assente.'),
            'not_for_invoice' => $schema->boolean()->description('Solo se il titolare conferma che non è il pagamento della fattura aperta segnalata.'),
            'confirm_repeated' => $schema->boolean()->description('Solo se il titolare conferma due entrate distinte con stesso importo, stesso giorno e stesso conto.'),
        ];
    }

    protected function direction(): Direction
    {
        return Direction::In;
    }

    protected function idField(): string
    {
        return 'income_id';
    }

    protected function noun(): string
    {
        return 'entrata';
    }

    protected function details(MovementData $saved): array
    {
        return ['invoice' => Present::incomeInvoice($saved, $this->pending->outcomes([$saved->id])[$saved->id] ?? null, Date::today())];
    }

    protected function checkFurther(array $input, MovementInput $movement): void
    {
        if ($movement->contactId === null || Shape::bool($input, 'not_for_invoice')) {
            return;
        }

        foreach ($this->invoices->forContact($movement->contactId) as $invoice) {
            if ($invoice->type === DocumentType::Invoice && $invoice->status->isOutstanding() && $invoice->outstanding()->equals($movement->amount)) {
                throw ValidationException::withMessages(['amount' => "{$invoice->title()} (id {$invoice->id}) è da incassare per lo stesso importo: usa record_payment. Se è altro denaro, conferma con not_for_invoice."]);
            }
        }
    }
}
