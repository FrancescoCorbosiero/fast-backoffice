<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Cash\Data\AccountData;
use App\Modules\Cash\Queries\Accounts;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListAccountsTool extends Tool
{
    protected string $name = 'list_accounts';

    protected string $title = 'Conti';

    protected string $description = 'I conti attivi con il saldo, per sapere su quale registrare un incasso.';

    public function __construct(private readonly Accounts $accounts) {}

    public function handle(Request $request): ResponseFactory
    {
        return Response::structured(['accounts' => array_map(fn (AccountData $account): array => [
            'id' => $account->id,
            'name' => $account->name,
            'type' => $account->type->value,
            'balance' => Present::money($account->balance),
        ], $this->accounts->all(activeOnly: true))]);
    }
}
