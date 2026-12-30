<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Enums\Direction;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Cash\Queries\Categories;
use App\Modules\Cash\Queries\Movements;
use App\Modules\Invoicing\Queries\PendingInvoices;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListIncomeTool extends ListMovementsTool
{
    protected string $name = 'list_income';

    protected string $title = 'Entrate';

    protected string $description = 'Il denaro entrato in un periodo, dal più recente, con conto e categoria: incassi di fatture ed entrate semplici. Per ogni entrata semplice, invoice dice se la fattura è da emettere, emessa sul portale o non dovuta. Il mese in corso se non indichi le date. Restituisce al massimo 100 entrate.';

    public function __construct(Movements $movements, Accounts $accounts, Categories $categories, private readonly PendingInvoices $pending)
    {
        parent::__construct($movements, $accounts, $categories);
    }

    protected function direction(): Direction
    {
        return Direction::In;
    }

    protected function details(array $movements): array
    {
        $outcomes = $this->pending->outcomes(array_map(fn (MovementData $movement): int => $movement->id, $movements));
        $details = [];
        foreach ($movements as $movement) {
            $details[$movement->id] = ['invoice' => Present::incomeInvoice($movement, $outcomes[$movement->id] ?? null, Date::today())];
        }

        return $details;
    }
}
