<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Cash\Data\AccountData;
use App\Modules\Cash\Data\CategoryData;
use App\Modules\Cash\Enums\CategoryKind;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListAccountsTool extends Tool
{
    protected string $name = 'list_accounts';

    protected string $title = 'Conti e categorie';

    protected string $description = 'I conti con il saldo e le categorie di entrata e di spesa, per sapere dove registrare un incasso, una entrata o una spesa.';

    public function __construct(
        private readonly Accounts $accounts,
        private readonly Categories $categories,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['include_inactive' => $schema->boolean()->description('Anche i conti disattivati.')];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['include_inactive' => ['nullable', 'boolean']]);
        $accounts = $this->accounts->all(activeOnly: ! Shape::bool($input, 'include_inactive'));

        return Response::structured([
            'accounts' => array_map(fn (AccountData $account): array => Present::account($account), $accounts),
            'expense_categories' => array_map(fn (CategoryData $category): array => ['id' => $category->id, 'name' => $category->name], $this->categories->active(CategoryKind::Expense)),
            'income_categories' => array_map(fn (CategoryData $category): array => ['id' => $category->id, 'name' => $category->name], $this->categories->active(CategoryKind::Income)),
        ]);
    }
}
