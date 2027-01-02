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
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Contacts\Queries\FindContact;
use App\Support\Shape;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Money in or out that belongs to no document of the back office: what
 * save_expense and save_income share.
 */
abstract class SaveMovementTool extends Tool
{
    private const array BLANK = ['description' => null, 'amount' => null, 'occurred_on' => null, 'account_id' => null, 'category_id' => null, 'contact_id' => null, 'notes' => null, 'counts_as_revenue' => true, 'is_personal' => false];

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

    abstract protected function direction(): Direction;

    /** The argument that names an existing one. */
    abstract protected function idField(): string;

    /** What to call it in a message: "spesa", "entrata". */
    abstract protected function noun(): string;

    /**
     * What only one of the two has to check.
     *
     * @param  array<array-key, mixed>  $input
     *
     * @throws ValidationException
     */
    protected function checkFurther(array $input, MovementInput $movement): void {}

    /**
     * What only one of the two adds to its answer.
     *
     * @return array<string, mixed>
     */
    protected function details(MovementData $saved): array
    {
        return [];
    }

    public function handle(Request $request): ResponseFactory
    {
        $id = $this->idField();
        $input = $request->validate([
            $id => ['nullable', 'integer'],
            'description' => ["required_without:{$id}", 'nullable', 'string', 'max:200'],
            'amount' => ["required_without:{$id}", 'nullable', 'string', Rules::AMOUNT],
            'occurred_on' => ["required_without:{$id}", 'nullable', Rules::DATE],
            'account_id' => ["required_without:{$id}", 'nullable', 'integer'],
            'category_id' => ['nullable', 'integer', 'prohibits:new_category'],
            'new_category' => ['nullable', 'string', 'max:60'],
            'contact_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'confirm_repeated' => ['nullable', 'boolean'],
            'counts_as_revenue' => ['nullable', 'boolean'],
            'is_personal' => ['nullable', 'boolean'],
            'not_for_invoice' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $existing = isset($input[$id]) ? $this->movement(Shape::int($input, $id)) : null;
        $current = $existing === null ? self::BLANK : self::fields($existing);

        $contactId = Shape::int($input, 'contact_id');
        if ($contactId > 0) {
            $input['contact_id'] = $this->contacts->resolve($contactId)->id ?? throw ValidationException::withMessages(['contact_id' => 'Questo contatto non esiste.']);
        }

        $saved = $this->db->transaction(function () use ($input, $existing, $current): MovementData {
            $newCategory = Shape::nullableString($input, 'new_category');
            if ($newCategory !== null) {
                $input['category_id'] = $this->createCategory->create($newCategory, $this->direction()->categoryKind())->id;
            }

            $movement = MovementInput::fromArray([
                ...Changes::merge($current, Rules::withoutBlank($input, ['amount', 'occurred_on'])),
                'direction' => $this->direction()->value,
                ...self::purpose($input, $existing),
            ]);
            $this->check($movement, $existing, Shape::bool($input, 'confirm_repeated'));
            $this->checkFurther($input, $movement);

            return $existing === null ? $this->record->record($movement) : $this->update->update($existing->id, $movement);
        });
        $account = $this->accounts->find($saved->accountId);

        return Response::structured([
            'created' => $existing === null,
            $this->direction() === Direction::Out ? 'expense' : 'income' => Present::movement($saved, $account?->name, $saved->categoryId === null ? null : $this->categories->find($saved->categoryId)?->name),
            ...$this->details($saved),
            'account_balance' => $account === null ? null : Present::money($account->balance),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    /**
     * Whose money it is. Saying one of the two flags settles the other, so an
     * answer never leaves a personal movement among the business's figures.
     *
     * @param  array<array-key, mixed>  $input
     * @return array{is_personal: bool, is_taxable: bool}
     */
    private static function purpose(array $input, ?MovementData $existing): array
    {
        $counts = isset($input['counts_as_revenue']) ? Shape::bool($input, 'counts_as_revenue') : null;
        $personal = isset($input['is_personal']) ? Shape::bool($input, 'is_personal') : null;

        if ($counts === true && $personal === true) {
            throw ValidationException::withMessages(['is_personal' => 'Il denaro personale non conta nei ricavi: indica solo uno dei due.']);
        }

        $wasPersonal = $existing->isPersonal ?? false;
        $isPersonal = $personal ?? ($counts === true ? false : $wasPersonal);

        return [
            'is_personal' => $isPersonal,
            'is_taxable' => ! $isPersonal && ($counts ?? ($wasPersonal || ($existing->isTaxable ?? true))),
        ];
    }

    private function movement(int $id): MovementData
    {
        $movement = $this->movements->find($id);

        if ($movement === null || $movement->direction !== $this->direction()) {
            throw ValidationException::withMessages([$this->idField() => "Questa {$this->noun()} non esiste."]);
        }
        if ($movement->isAllocated()) {
            throw ValidationException::withMessages([$this->idField() => "Questa {$this->noun()} appartiene a un rinnovo, a una fattura o a un giroconto: si corregge da lì, nel pannello."]);
        }

        return $movement;
    }

    private function check(MovementInput $movement, ?MovementData $existing, bool $confirmed): void
    {
        if ($movement->occurredOn->greaterThan(Date::today())) {
            throw ValidationException::withMessages(['occurred_on' => "Una {$this->noun()} non può avere una data futura: si registra quando il denaro si è mosso."]);
        }

        foreach ($confirmed || $existing !== null ? [] : $this->movements->between($movement->occurredOn, $movement->occurredOn, $this->direction()) as $other) {
            if ($other->accountId === $movement->accountId && $other->amount->equals($movement->amount)) {
                throw ValidationException::withMessages(['amount' => "C'è già una {$this->noun()} con lo stesso importo, lo stesso giorno e lo stesso conto: «{$other->description}» (id {$other->id}). Se è un'altra, conferma con confirm_repeated."]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(MovementData $movement): array
    {
        return [
            'description' => $movement->description,
            'amount' => $movement->amount->toDecimalString(),
            'occurred_on' => $movement->occurredOn->toDateString(),
            'account_id' => $movement->accountId,
            'category_id' => $movement->categoryId,
            'contact_id' => $movement->contactId,
            'notes' => $movement->notes,
            'counts_as_revenue' => $movement->isTaxable,
            'is_personal' => $movement->isPersonal,
        ];
    }
}
