<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Actions\SaveAccount;
use App\Modules\Cash\Data\AccountData;
use App\Modules\Cash\Data\AccountInput;
use App\Modules\Cash\Enums\AccountType;
use App\Modules\Cash\Queries\Accounts;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveAccountTool extends Tool
{
    protected string $name = 'save_account';

    protected string $title = 'Crea o corregge un conto';

    protected string $description = 'Crea un conto della cassa, oppure ne corregge uno se passi account_id: cambiano solo i campi indicati. Un conto non si elimina, si disattiva. Prima di creare proponi anche: IBAN.';

    private const array BLANK = ['name' => null, 'type' => null, 'iban' => null, 'currency' => 'EUR', 'opening_balance' => null, 'opened_on' => null, 'is_active' => true];

    public function __construct(
        private readonly SaveAccount $save,
        private readonly Accounts $accounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->integer()->description('Solo per correggere un conto esistente, da list_accounts.'),
            'name' => $schema->string()->description('Es. "Conto Banca". Obbligatorio per un nuovo conto.'),
            'type' => $schema->string()->enum(array_column(AccountType::cases(), 'value'))->description('bank: conto bancario. card: carta. cash: contanti. Obbligatorio per un nuovo conto.'),
            'opening_balance' => $schema->string()->description('Saldo in euro alla data opened_on, es. "1250.00". Chiedilo: da qui parte ogni saldo. Obbligatorio per un nuovo conto.'),
            'opened_on' => $schema->string()->description('Da quando il conto è seguito, YYYY-MM-DD. Nessun movimento può essere precedente. Obbligatorio per un nuovo conto.'),
            'iban' => $schema->string()->description('Facoltativo, ma chiedilo sempre per un conto bancario.'),
            'is_active' => $schema->boolean(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'account_id' => ['nullable', 'integer'],
            'name' => ['required_without:account_id', 'nullable', 'string', 'max:60'],
            'type' => ['required_without:account_id', 'nullable', Rule::enum(AccountType::class)],
            'opening_balance' => ['required_without:account_id', 'nullable', 'string', Rules::SIGNED_AMOUNT],
            'opened_on' => ['required_without:account_id', 'nullable', Rules::DATE],
            'iban' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $existing = isset($input['account_id'])
            ? ($this->accounts->find(Shape::int($input, 'account_id')) ?? throw ValidationException::withMessages(['account_id' => 'Questo conto non esiste.']))
            : null;
        $current = $existing === null ? self::BLANK : self::fields($existing);
        $new = Changes::merge($current, Rules::withoutBlank($input, ['type', 'opening_balance', 'opened_on']));

        foreach ($this->accounts->all() as $account) {
            if ($account->id !== $existing?->id && mb_strtolower($account->name) === mb_strtolower(trim(Shape::string($new, 'name')))) {
                throw ValidationException::withMessages(['name' => "Esiste già un conto con questo nome (id {$account->id})."]);
            }
        }

        $saved = $this->save->save(AccountInput::fromArray($new), $existing?->id);

        return Response::structured([
            'created' => $existing === null,
            'account' => Present::account($saved),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(AccountData $account): array
    {
        return [
            'name' => $account->name,
            'type' => $account->type->value,
            'iban' => $account->iban,
            'currency' => $account->currency,
            'opening_balance' => $account->openingBalance->toDecimalString(),
            'opened_on' => $account->openedOn->toDateString(),
            'is_active' => $account->isActive,
        ];
    }
}
