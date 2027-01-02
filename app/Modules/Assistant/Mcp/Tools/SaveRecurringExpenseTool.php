<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Dates\Frequency;
use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Actions\CreateCategory;
use App\Modules\Cash\Actions\SaveRecurringExpense;
use App\Modules\Cash\Data\RecurringExpenseData;
use App\Modules\Cash\Data\RecurringExpenseInput;
use App\Modules\Cash\Enums\CategoryKind;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Modules\Cash\Queries\RecurringExpenses;
use App\Modules\Contacts\Queries\FindContact;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveRecurringExpenseTool extends Tool
{
    private const array BLANK = ['name' => null, 'amount' => null, 'frequency' => null, 'first_due_on' => null, 'account_id' => null, 'category_id' => null, 'contact_id' => null, 'is_active' => true, 'notes' => null, 'is_personal' => false, 'auto_log' => true];

    protected string $name = 'save_recurring_expense';

    protected string $title = 'Registra o corregge una spesa ricorrente';

    protected string $description = 'Mette in calendario una spesa che torna a cadenza fissa, oppure ne corregge una se passi recurring_expense_id: cambiano solo i campi indicati. A ogni scadenza il gestionale registra da solo il pagamento, con l\'importo previsto: serve il conto. Anche le scadenze passate ancora aperte. Una spesa non si elimina, si disattiva. I rinnovi di un dominio o di un hosting che hanno già il costo nella loro scheda non vanno ripetuti qui. Prima di creare proponi anche: conto, categoria (suggeriscine una), fornitore e note.';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CreateCategory $createCategory,
        private readonly SaveRecurringExpense $save,
        private readonly RecurringExpenses $expenses,
        private readonly Accounts $accounts,
        private readonly Categories $categories,
        private readonly FindContact $contacts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'recurring_expense_id' => $schema->integer()->description('Solo per correggere una spesa esistente, da list_recurring_expenses.'),
            'name' => $schema->string()->description('Es. "VPS Contabo". Obbligatorio per una nuova spesa.'),
            'amount' => $schema->string()->description('In euro, per ogni scadenza, es. "12.50". Obbligatorio per una nuova spesa.'),
            'frequency' => $schema->string()->enum(array_column(Frequency::cases(), 'value'))->description('Obbligatoria per una nuova spesa. Non cambia più dopo la prima scadenza chiusa.'),
            'first_due_on' => $schema->string()->description('La prossima scadenza ancora da pagare, YYYY-MM-DD, non la data in cui il servizio è iniziato: da qui in poi ogni scadenza, anche passata, viene registrata come pagata. Il suo giorno vale per tutte. Obbligatoria per una nuova spesa. Non cambia più dopo la prima scadenza chiusa.'),
            'account_id' => $schema->integer()->description('Conto da cui esce di solito, da list_accounts. 0 per toglierlo.'),
            'category_id' => $schema->integer()->description('Categoria di spesa, da list_accounts. 0 per toglierla.'),
            'contact_id' => $schema->integer()->description('Fornitore, da search_contacts. 0 per toglierlo.'),
            'is_active' => $schema->boolean()->description('false quando la spesa finisce.'),
            'notes' => $schema->string(),
            'is_personal' => $schema->boolean()->description('true se è una spesa personale del titolare (bollo, assicurazione dell\'auto): resta fuori dai costi dell\'attività. Vale per i pagamenti registrati da qui in poi. false se assente.'),
            'auto_log' => $schema->boolean()->description('true se assente: a ogni scadenza il pagamento si registra da solo, se c\'è il conto. false solo se il titolare vuole confermare ogni volta.'),
            'new_category' => $schema->string()->description('Nome di una categoria di spesa da creare, se nessuna di quelle presenti va bene. In alternativa a category_id.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'recurring_expense_id' => ['nullable', 'integer'],
            'name' => ['required_without:recurring_expense_id', 'nullable', 'string', 'max:100'],
            'amount' => ['required_without:recurring_expense_id', 'nullable', 'string', Rules::AMOUNT],
            'frequency' => ['required_without:recurring_expense_id', 'nullable', Rule::enum(Frequency::class)],
            'first_due_on' => ['required_without:recurring_expense_id', 'nullable', Rules::DATE],
            'account_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer', 'prohibits:new_category'],
            'new_category' => ['nullable', 'string', 'max:60'],
            'is_personal' => ['nullable', 'boolean'],
            'auto_log' => ['nullable', 'boolean'],
            'contact_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], Rules::MESSAGES);

        $existing = isset($input['recurring_expense_id'])
            ? ($this->expenses->find(Shape::int($input, 'recurring_expense_id')) ?? throw ValidationException::withMessages(['recurring_expense_id' => 'Questa spesa ricorrente non esiste.']))
            : null;
        $contactId = Shape::int($input, 'contact_id');
        if ($contactId > 0) {
            $input['contact_id'] = $this->contacts->resolve($contactId)->id ?? throw ValidationException::withMessages(['contact_id' => 'Questo contatto non esiste.']);
        }

        $current = $existing === null ? self::BLANK : self::fields($existing);
        $new = Changes::merge($current, Rules::withoutBlank($input, ['name', 'amount', 'frequency', 'first_due_on']));
        foreach ($this->expenses->active() as $other) {
            if ($other->id !== $existing?->id && mb_strtolower($other->name) === mb_strtolower(trim(Shape::string($new, 'name')))) {
                throw ValidationException::withMessages(['name' => "C'è già una spesa ricorrente attiva con questo nome (id {$other->id}): correggila, oppure usa un nome che le distingua."]);
            }
        }

        $saved = $this->db->transaction(function () use ($input, $new, $existing): RecurringExpenseData {
            $newCategory = Shape::nullableString($input, 'new_category');
            if ($newCategory !== null) {
                $new['category_id'] = $this->createCategory->create($newCategory, CategoryKind::Expense)->id;
            }

            return $this->save->save(RecurringExpenseInput::fromArray([...$new, 'started_on' => $new['first_due_on']]), $existing?->id);
        });

        return Response::structured([
            'created' => $existing === null,
            'recurring_expense' => Present::recurringExpense(
                $saved,
                $saved->accountId === null ? null : $this->accounts->find($saved->accountId)?->name,
                $saved->categoryId === null ? null : $this->categories->find($saved->categoryId)?->name,
                Date::today(),
            ),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(RecurringExpenseData $expense): array
    {
        return [
            'name' => $expense->name,
            'amount' => $expense->amount->toDecimalString(),
            'frequency' => $expense->frequency->value,
            'first_due_on' => $expense->startedOn->toDateString(),
            'account_id' => $expense->accountId,
            'category_id' => $expense->categoryId,
            'contact_id' => $expense->contactId,
            'is_active' => $expense->isActive,
            'notes' => $expense->notes,
            'is_personal' => $expense->isPersonal,
            'auto_log' => $expense->autoLog,
        ];
    }
}
