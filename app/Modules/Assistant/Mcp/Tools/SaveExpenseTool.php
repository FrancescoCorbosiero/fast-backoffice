<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Cash\Enums\Direction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveExpenseTool extends SaveMovementTool
{
    protected string $name = 'save_expense';

    protected string $title = 'Registra o corregge una spesa';

    protected string $description = 'Registra una spesa in cassa, dello studio o personale del titolare, oppure ne corregge una se passi expense_id: cambiano solo i campi indicati. Per il denaro in entrata usa save_income o record_payment. Prima di creare proponi anche: categoria (suggeriscine una), fornitore e note.';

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
            'is_personal' => $schema->boolean()->description('true se è una spesa personale del titolare (bollo, assicurazione dell\'auto): esce dal saldo ma non conta nei costi dell\'attività. false se assente. F24 e contributi sono dell\'attività.'),
            'confirm_repeated' => $schema->boolean()->description('Solo se il titolare conferma due spese distinte con stesso importo, stesso giorno e stesso conto.'),
        ];
    }

    protected function direction(): Direction
    {
        return Direction::Out;
    }

    protected function idField(): string
    {
        return 'expense_id';
    }

    protected function noun(): string
    {
        return 'spesa';
    }
}
