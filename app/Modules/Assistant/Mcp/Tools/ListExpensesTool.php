<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Cash\Enums\Direction;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListExpensesTool extends ListMovementsTool
{
    protected string $name = 'list_expenses';

    protected string $title = 'Spese';

    protected string $description = 'Le spese di un periodo, dalla più recente, con conto e categoria. Il mese in corso se non indichi le date. Restituisce al massimo 100 spese.';

    protected function direction(): Direction
    {
        return Direction::Out;
    }
}
