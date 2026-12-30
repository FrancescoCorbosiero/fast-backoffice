<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Actions\CreateCategory;
use App\Modules\Cash\Actions\RecordMovement;
use App\Modules\Cash\Actions\UpdateMovement;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Data\MovementInput;
use App\Modules\Cash\Enums\CategoryKind;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Contacts\Queries\FindContact;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveExpenseTool extends Tool
{
    protected string $name = 'save_expense';

    protected string $title = 'Registra o corregge una spesa';

    protected string $description = 'Registra una spesa dello studio in cassa, oppure ne corregge una se passi expense_id: cambiano solo i campi indicati. Gli incassi delle fatture vanno con record_payment, non qui.';

    private const array BLANK = ['description' => null, 'amount' => null, 'occurred_on' => null, 'account_id' => null, 'category_id' => null, 'contact_id' => null, 'notes' => null];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly RecordMovement $record,
        private readonly UpdateMovement $update,
        private readonly CreateCategory $createCategory,
        private readonly Movements $movements,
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
            'expense_id' => $schema->integer()->description('Solo per correggere una spesa esistente, da list_expenses.'),
            'description' => $schema->string()->description('Es. "Licenza editor". Obbligatoria per una nuova spesa.'),
            'amount' => $schema->string()->description('In euro, sempre positivo, es. "49.90". Obbligatorio per una nuova spesa.'),
            'occurred_on' => $schema->string()->description('Giorno in cui è uscito il denaro, YYYY-MM-DD. Obbligatorio per una nuova spesa.'),
            'account_id' => $schema->integer()->description('Conto da cui è uscito, da list_accounts. Obbligatorio per una nuova spesa.'),
            'category_id' => $schema->integer()->description('Categoria di spesa, da list_accounts. 0 per toglierla.'),
            'new_category' => $schema->string()->description('Nome di una categoria da creare, se nessuna di quelle presenti va bene. In alternativa a category_id.'),
            'contact_id' => $schema->integer()->description('Fornitore, da search_contacts. 0 per toglierlo.'),
            'notes' => $schema->string(),
            'confirm_repeated' => $schema->boolean()->description('Solo se il titolare conferma due spese distinte con stesso importo, stesso giorno e stesso conto.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'expense_id' => ['nullable', 'integer'],
            'description' => ['required_without:expense_id', 'nullable', 'string', 'max:200'],
            'amount' => ['required_without:expense_id', 'nullable', 'string', Rules::AMOUNT],
            'occurred_on' => ['required_without:expense_id', 'nullable', Rules::DATE],
            'account_id' => ['required_without:expense_id', 'nullable', 'integer'],
            'category_id' => ['nullable', 'integer', 'prohibits:new_category'],
            'new_category' => ['nullable', 'string', 'max:60'],
            'contact_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'confirm_repeated' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $existing = isset($input['expense_id']) ? $this->expense(Shape::int($input, 'expense_id')) : null;
        $current = $existing === null ? self::BLANK : self::fields($existing);

        $contactId = Shape::int($input, 'contact_id');
        if ($contactId > 0) {
            $input['contact_id'] = $this->contacts->resolve($contactId)->id ?? throw ValidationException::withMessages(['contact_id' => 'Questo fornitore non esiste.']);
        }

        $saved = $this->db->transaction(function () use ($input, $existing, $current): MovementData {
            $newCategory = Shape::nullableString($input, 'new_category');
            if ($newCategory !== null) {
                $input['category_id'] = $this->createCategory->create($newCategory, CategoryKind::Expense)->id;
            }

            $expense = MovementInput::fromArray([
                ...Changes::merge($current, Rules::withoutBlank($input, ['amount', 'occurred_on'])),
                'direction' => Direction::Out->value,
                'is_taxable' => $existing->isTaxable ?? true,
            ]);
            $this->check($expense, $existing, Shape::bool($input, 'confirm_repeated'));

            return $existing === null ? $this->record->record($expense) : $this->update->update($existing->id, $expense);
        });
        $account = $this->accounts->find($saved->accountId);

        return Response::structured([
            'created' => $existing === null,
            'expense' => Present::expense($saved, $account?->name, $saved->categoryId === null ? null : $this->categories->find($saved->categoryId)?->name),
            'account_balance' => $account === null ? null : Present::money($account->balance),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    private function expense(int $id): MovementData
    {
        $movement = $this->movements->find($id);

        if ($movement === null || $movement->direction !== Direction::Out) {
            throw ValidationException::withMessages(['expense_id' => 'Questa spesa non esiste.']);
        }
        if ($movement->isAllocated()) {
            throw ValidationException::withMessages(['expense_id' => 'Questa spesa appartiene a un rinnovo, a una fattura o a un giroconto: si corregge da lì, nel pannello.']);
        }

        return $movement;
    }

    private function check(MovementInput $expense, ?MovementData $existing, bool $confirmed): void
    {
        if ($expense->occurredOn->greaterThan(Date::today())) {
            throw ValidationException::withMessages(['occurred_on' => 'Una spesa non può avere una data futura.']);
        }

        foreach ($confirmed || $existing !== null ? [] : $this->movements->between($expense->occurredOn, $expense->occurredOn, Direction::Out) as $other) {
            if ($other->accountId === $expense->accountId && $other->amount->equals($expense->amount)) {
                throw ValidationException::withMessages(['amount' => "C'è già una spesa con lo stesso importo, lo stesso giorno e lo stesso conto: «{$other->description}» (id {$other->id}). Se è un'altra, conferma con confirm_repeated."]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(MovementData $expense): array
    {
        return [
            'description' => $expense->description,
            'amount' => $expense->amount->toDecimalString(),
            'occurred_on' => $expense->occurredOn->toDateString(),
            'account_id' => $expense->accountId,
            'category_id' => $expense->categoryId,
            'contact_id' => $expense->contactId,
            'notes' => $expense->notes,
        ];
    }
}
