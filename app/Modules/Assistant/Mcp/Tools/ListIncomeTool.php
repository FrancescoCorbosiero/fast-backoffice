<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Cash\Enums\Direction;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListIncomeTool extends ListMovementsTool
{
    protected string $name = 'list_income';

    protected string $title = 'Entrate';

    protected string $description = 'Il denaro entrato in un periodo, dal più recente, con conto e categoria: incassi di fatture ed entrate semplici. Il mese in corso se non indichi le date. Restituisce al massimo 100 entrate.';

    protected function direction(): Direction
    {
        return Direction::In;
    }
}
